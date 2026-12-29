<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;
use Ldb\Privileges\MySqlGrantParser;

/**
 * Copies a database: CREATE DATABASE (same defaults) → every base table via SHOW CREATE TABLE
 * (keeps indexes, foreign keys, AUTO_INCREMENT) + INSERT … SELECT (generated columns left out)
 * with FOREIGN_KEY_CHECKS=0 → views (database qualifier rewritten, retried for dependencies)
 * → routines, triggers, events (events disabled while the source stays, so they do not run twice).
 * Tables and data are copied under MySqlDriver::COPY_SQL_MODE, objects created under their own sql_mode.
 * Objects that fail (e.g. DEFINER of another account without SET_USER_ID / SUPER) are
 * retried without DEFINER, then reported in `skipped`. A failure while copying tables or
 * data drops the half-created target again. $dropSource drops the source afterwards
 * ("rename" = move), but only when nothing was skipped. Grants are not moved.
 *
 * Call plan(), then (unless previewing) execute(), both under COPY_SQL_MODE. The connection changes its
 * current database and sql_mode on the way; MySqlDriver::copyDatabase() sets them right again.
 */
final class MySqlDatabaseCopy
{
    private const FK_CHECKS_OFF = 'SET FOREIGN_KEY_CHECKS = 0';
    private const FK_CHECKS_ON = 'SET FOREIGN_KEY_CHECKS = 1';

    /** The server hides objects of these types without an error from accounts that have none of the privileges. */
    private const VISIBLE_WITH = [
        'trigger' => ['TRIGGER'],
        'event' => ['EVENT'],
        'routine' => ['EXECUTE', 'CREATE ROUTINE', 'ALTER ROUTINE', 'SHOW CREATE ROUTINE', 'SHOW_ROUTINE'],
    ];

    /** Rounds of creating the objects that failed before (views may depend on each other). */
    private const MAX_OBJECT_ROUNDS = 10;

    private MySqlDriver $db;
    private string $source;
    private string $target;
    private bool $dropSource;
    private string $sessionSqlMode;
    private string $quotedSource;
    private string $quotedTarget;

    /**
     * Statements in execution order. Kinds: session, core (a failure aborts the copy), mode (sql_mode of
     * the next object), object (best effort), drop. `group` is the counter in $copied the statement belongs to.
     * @var array<int,array{kind:string,name:string,sql:string,group?:string,type?:string,mode?:string}>
     */
    private array $plan = [];
    /** @var array<int,array{type:string,name:string,error:string}> */
    private array $skipped = [];
    /** @var array<string,int> */
    private array $copied = ['tables' => 0, 'views' => 0, 'routines' => 0, 'triggers' => 0, 'events' => 0];

    public function __construct(MySqlDriver $db, string $source, string $target, bool $dropSource, string $sessionSqlMode)
    {
        if ($target === '' || $target === $source) {
            throw ApiException::badRequest('Choose a different name for the new database');
        }
        if (mb_strlen($target, 'UTF-8') > 64) {
            throw ApiException::badRequest('Database names are limited to 64 characters');
        }
        $this->db = $db;
        $this->source = $source;
        $this->target = $target;
        $this->dropSource = $dropSource;
        $this->sessionSqlMode = $sessionSqlMode;
    }

    /** Collect the statements without changing anything; selects the source database. @return array copyDatabase() result */
    public function plan(): array
    {
        $defaults = $this->db->schemaDefaults($this->source);
        if ($this->db->fetchValue('SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$this->target]) !== null) {
            throw new ApiException('Database ' . $this->target . ' already exists', 'bad_request', 409);
        }
        $this->quotedSource = $this->db->quoteIdentifier($this->source);
        $this->quotedTarget = $this->db->quoteIdentifier($this->target);
        $this->db->select($this->source);

        $this->add('core', $this->target, 'CREATE DATABASE ' . $this->quotedTarget
            . ' CHARACTER SET ' . $this->db->assertWord($defaults['charset'], 'charset')
            . ' COLLATE ' . $this->db->assertWord($defaults['collation'], 'collation'));
        $this->add('session', '', $this->db->setSqlModeSql(MySqlDriver::COPY_SQL_MODE));
        $this->add('session', '', self::FK_CHECKS_OFF);
        $this->add('session', '', 'USE ' . $this->quotedTarget);
        $this->skipHiddenObjects();
        $views = $this->planTables();
        $objects = $this->objects($views);
        foreach ($objects as [$group, $type, $name]) {
            $this->planObject($group, $type, $name);
        }
        $this->add('session', '', self::FK_CHECKS_ON);
        $this->add('mode', '', $this->db->setSqlModeSql($this->sessionSqlMode));
        $dropsSource = $this->dropSource && $this->skipped === [];
        if ($dropsSource) {
            $this->add('drop', $this->source, 'DROP DATABASE ' . $this->quotedSource);
        }

        $warnings = ['copy_grants_not_copied'];
        if ($dropsSource) {
            $warnings[] = 'move_drops_source';
        }
        if ($objects !== []) {
            $warnings[] = 'copy_objects_best_effort';
        }
        return [
            'sql' => array_column($this->plan, 'sql'),
            'warnings' => $warnings,
            'executed' => false,
            'copied' => $this->copied,
            'skipped' => $this->skipped,
            'dropped' => false,
        ];
    }

    /** Run the statements of plan(). @return array{executed:bool,copied:array,skipped:array,dropped:bool} */
    public function execute(): array
    {
        $this->copyTables();
        $this->createObjects();
        $dropped = false;
        if ($this->dropSource && $this->skipped === []) {
            try {
                $this->db->exec('DROP DATABASE ' . $this->quotedSource);
            } catch (\PDOException $e) {
                $this->disableEvents();
                throw $e;
            }
            $dropped = true;
        } elseif ($this->dropSource) {
            $this->disableEvents();
        }
        return ['executed' => true, 'copied' => $this->copied, 'skipped' => $this->skipped, 'dropped' => $dropped];
    }

    // ------------------------------------------------------------------ planning

    /** A move would delete what the account cannot see, so it then keeps the source (see execute()). */
    private function skipHiddenObjects(): void
    {
        $held = $this->heldPrivileges();
        foreach (self::VISIBLE_WITH as $type => $privileges) {
            if (array_intersect(array_merge(['ALL PRIVILEGES', 'ALL'], $privileges), $held) === []) {
                $this->skip($type, '*', 'the account has no ' . $privileges[0] . ' privilege for the whole database and may not see all of them');
            }
        }
    }

    /** @return string[] privileges of the account for the whole source database */
    private function heldPrivileges(): array
    {
        $global = [];
        $onDatabase = null; // only what all matching grants contain, as the server applies the most specific one
        $revoked = [];
        foreach ($this->db->ownGrants() as $line) {
            if (strncmp($line, 'REVOKE ', 7) === 0) { // partial revoke of a global privilege
                $grant = MySqlGrantParser::parse('GRANT ' . str_replace(' FROM ', ' TO ', substr($line, 7)));
                $isHere = ($grant['on']['db'] ?? null) === $this->source;
                $revoked = $isHere ? array_merge($revoked, array_column($grant['privileges'], 'name')) : $revoked;
                continue;
            }
            $grant = MySqlGrantParser::parse($line);
            $level = $grant['on']['level'] ?? null;
            $names = array_column($grant['privileges'] ?? [], 'name');
            if ($level === 'global') {
                $global = array_merge($global, $names);
            } elseif ($level === 'database' && $this->matchesSource((string) $grant['on']['db'])) {
                $onDatabase = $onDatabase === null ? $names : array_intersect($onDatabase, $names);
            }
        }
        return array_merge(array_diff($global, $revoked), $onDatabase ?? []);
    }

    /** @param string $pattern database name of a grant, with the wildcards % and _ */
    private function matchesSource(string $pattern): bool
    {
        return (int) $this->db->fetchValue('SELECT CAST(? AS BINARY) LIKE CAST(? AS BINARY)', [$this->source, $pattern]) === 1;
    }

    /** @param array{group?:string,type?:string,mode?:string} $extra */
    private function add(string $kind, string $name, string $sql, array $extra = []): void
    {
        $this->plan[] = ['kind' => $kind, 'name' => $name, 'sql' => $sql] + $extra;
    }

    /** Structure and data of every base table. @return string[] names of the views */
    private function planTables(): array
    {
        $columns = $this->insertableColumns();
        $views = [];
        foreach ($this->db->fetchAll('SELECT TABLE_NAME AS name, TABLE_TYPE AS type FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME', [$this->source]) as $r) {
            $name = (string) $r['name'];
            $type = strtoupper((string) $r['type']);
            if (strpos($type, 'VIEW') !== false) {
                $views[] = $name;
                continue;
            }
            if (!in_array($type, MySqlDriver::BASE_TABLE_TYPES, true)) {
                $this->skip(strtolower($type), $name, 'not supported');
                continue;
            }
            $this->add('core', $name, $this->definition($name, 'table'), ['group' => 'tables']);
            if ($type === 'SYSTEM VERSIONED') {
                $this->skip('row history', $name, 'only the current rows are copied');
            }
            if (!empty($columns[$name])) {
                $list = implode(', ', $columns[$name]);
                $quoted = $this->db->quoteIdentifier($name);
                $this->add('core', $name, 'INSERT INTO ' . $this->quotedTarget . '.' . $quoted . ' (' . $list . ') SELECT ' . $list
                    . ' FROM ' . $this->quotedSource . '.' . $quoted);
            }
        }
        return $views;
    }

    /** @return array<string,string[]> table => quoted names of its columns that are not generated */
    private function insertableColumns(): array
    {
        $columns = [];
        foreach ($this->db->fetchAll(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c, GENERATION_EXPRESSION AS g FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION',
            [$this->source],
        ) as $r) {
            if ($r['g'] === null || $r['g'] === '') {
                $columns[(string) $r['t']][] = $this->db->quoteIdentifier((string) $r['c']);
            }
        }
        return $columns;
    }

    /**
     * @param string[] $views
     * @return array<int,array{0:string,1:string,2:string}> [group in $copied, object type, name] in creation order
     */
    private function objects(array $views): array
    {
        $objects = [];
        foreach ($views as $view) {
            $objects[] = ['views', 'view', $view];
        }
        foreach ($this->db->listRoutines() as $r) {
            $objects[] = ['routines', strtolower((string) $r['type']) === 'procedure' ? 'procedure' : 'function', (string) $r['name']];
        }
        foreach ($this->db->listTriggers() as $r) {
            $objects[] = ['triggers', 'trigger', (string) $r['name']];
        }
        try {
            foreach ($this->db->listEvents() as $r) {
                $objects[] = ['events', 'event', (string) $r['name']];
            }
        } catch (\PDOException $e) {
            $this->skip('event', '*', $e->getMessage());
        }
        return $objects;
    }

    private function planObject(string $group, string $type, string $name): void
    {
        try {
            $ddl = $this->definition($name, $type);
            $mode = $this->db->setSqlModeSql($type === 'view' ? MySqlDriver::COPY_SQL_MODE : $this->db->objectSqlMode($name, $type));
        } catch (\Throwable $e) {
            $this->skip($type, $name, $e->getMessage());
            return;
        }
        if ($type === 'view') {
            $ddl = MySqlDriver::retargetView($ddl, $this->quotedSource, $this->quotedTarget);
        } else {
            // MariaDB keeps the original text ("CREATE TRIGGER `src`.t … ON `src`.books"):
            // retarget the object head only, never the body.
            $ddl = MySqlDriver::retargetHead($ddl, $type, $this->quotedSource, $this->quotedTarget);
        }
        if ($type === 'event' && (!$this->dropSource || $this->skipped !== [])) {
            $ddl = self::disabledEvent($ddl);
        }
        if ($type !== 'view') {
            $this->add('mode', '', $mode);
        }
        $this->add('object', $name, $ddl, ['group' => $group, 'type' => $type, 'mode' => $mode]);
    }

    /** The first match is the clause itself: a comment or the body with the same words comes after it. */
    private static function disabledEvent(string $ddl): string
    {
        return (string) preg_replace('/( ON COMPLETION (?:NOT )?PRESERVE) (?:ENABLE|DISABLE(?: ON (?:SLAVE|REPLICA))?)\b/', '$1 DISABLE', $ddl, 1);
    }

    private function definition(string $name, string $type): string
    {
        return rtrim($this->db->createStatement($name, $type), "; \t\r\n");
    }

    private function skip(string $type, string $name, string $error): void
    {
        $this->skipped[] = ['type' => $type, 'name' => $name, 'error' => $error];
    }

    // ------------------------------------------------------------------ execution

    /** Create the target with its tables and data; a failure drops the half-created target again. */
    private function copyTables(): void
    {
        $created = false;
        $fkChecksOff = false;
        try {
            foreach ($this->plan as $step) {
                if (!in_array($step['kind'], ['session', 'core'], true)) {
                    continue;
                }
                try {
                    $this->db->exec($step['sql']);
                } catch (\PDOException $e) {
                    throw ApiException::dbError($e->getMessage(), $step['sql'], $e);
                }
                $created = true;
                if ($step['sql'] === self::FK_CHECKS_OFF) {
                    $fkChecksOff = true;
                } elseif ($step['sql'] === self::FK_CHECKS_ON) {
                    $fkChecksOff = false;
                }
                if (isset($step['group'])) {
                    $this->copied['tables']++;
                }
            }
        } catch (ApiException $e) {
            if ($fkChecksOff) {
                $this->quietly(self::FK_CHECKS_ON);
            }
            if ($created) {
                $this->quietly('DROP DATABASE ' . $this->quotedTarget);
            }
            $this->quietly('USE ' . $this->quotedSource);
            throw $e;
        }
    }

    /** Views / routines / triggers / events: after the data; retried for view dependencies. */
    private function createObjects(): void
    {
        $pending = array_filter($this->plan, static function (array $step): bool {
            return $step['kind'] === 'object';
        });
        $this->quietly('USE ' . $this->quotedTarget);
        for ($round = 0; $pending !== [] && $round < self::MAX_OBJECT_ROUNDS; $round++) {
            $failed = [];
            foreach ($pending as $step) {
                $this->db->exec($step['mode']);
                $error = $this->tryObjectDdl($step['sql']);
                if ($error !== null) {
                    $failed[] = ['error' => $error] + $step; // the error of the last round is reported
                } else {
                    $this->copied[$step['group']]++;
                }
            }
            $progress = count($failed) < count($pending);
            $pending = $failed;
            if (!$progress) {
                break;
            }
        }
        foreach ($pending as $step) {
            $this->skip($step['type'], $step['name'], $step['error']);
        }
    }

    /** After a move that keeps the source. Created again, because ALTER EVENT would change the definer. */
    private function disableEvents(): void
    {
        foreach ($this->plan as $step) {
            $sql = self::disabledEvent($step['sql']);
            if (($step['type'] ?? '') === 'event' && $sql !== $step['sql']) {
                $this->db->exec($step['mode']);
                $this->quietly('DROP EVENT IF EXISTS ' . $this->quotedTarget . '.' . $this->db->quoteIdentifier($step['name']));
                $this->tryObjectDdl($sql);
            }
        }
    }

    /** Run an object DDL; on failure retry once without DEFINER. Returns the error or null. */
    private function tryObjectDdl(string $sql): ?string
    {
        try {
            $this->db->exec($sql);
            return null;
        } catch (\PDOException $e) {
            $plain = preg_replace('/\sDEFINER\s*=\s*(?:`(?:[^`]|``)*`|\'(?:[^\']|\'\')*\'|[^\s@]+)(?:@(?:`(?:[^`]|``)*`|\'(?:[^\']|\'\')*\'|[^\s]+))?/i', '', $sql, 1);
            if ($plain === null || $plain === $sql) {
                return $e->getMessage();
            }
            try {
                $this->db->exec($plain);
                return null;
            } catch (\PDOException $e2) {
                return $e2->getMessage();
            }
        }
    }

    private function quietly(string $sql): void
    {
        try {
            $this->db->exec($sql);
        } catch (\PDOException $e) {
        }
    }
}
