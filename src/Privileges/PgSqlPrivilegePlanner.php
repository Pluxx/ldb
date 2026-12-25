<?php

declare(strict_types=1);

namespace Ldb\Privileges;

use Ldb\Http\ApiException;

/**
 * PostgreSQL role attributes, memberships and object privileges. Schema / table / column /
 * sequence statements carry the database they must run in.
 */
final class PgSqlPrivilegePlanner extends AbstractPrivilegePlanner
{
    public const DATABASE = ['CONNECT' => 'admin', 'CREATE' => 'structure', 'TEMPORARY' => 'structure'];
    public const SCHEMA = ['USAGE' => 'data', 'CREATE' => 'structure'];
    private const TABLE = [
        'SELECT' => 'data', 'INSERT' => 'data', 'UPDATE' => 'data', 'DELETE' => 'data', 'TRUNCATE' => 'data',
        'REFERENCES' => 'structure', 'TRIGGER' => 'structure',
    ];
    public const SEQUENCE = ['USAGE' => 'data', 'SELECT' => 'data', 'UPDATE' => 'data'];
    public const COLUMN = ['SELECT', 'INSERT', 'UPDATE', 'REFERENCES'];
    public const ATTRIBUTES = ['superuser', 'createdb', 'createrole', 'login', 'replication', 'bypassrls', 'inherit'];
    private const ALIASES = ['TEMP' => 'TEMPORARY'];

    private int $version;

    /** @param int $version server_version_num, e.g. 170002 */
    public function __construct(int $version)
    {
        $this->version = $version;
    }

    public function atLeast(int $version): bool
    {
        return $this->version >= $version;
    }

    private function table(): array
    {
        $t = self::TABLE;
        if ($this->version >= 170000) {
            $t['MAINTAIN'] = 'structure';
        }
        return $t;
    }

    public function catalog(): array
    {
        return [
            'global' => [],
            'database' => self::catalogLevel(self::DATABASE),
            'schema' => self::catalogLevel(self::SCHEMA),
            'table' => self::catalogLevel($this->table()),
            'sequence' => self::catalogLevel(self::SEQUENCE),
            'column' => self::catalogLevel(array_fill_keys(self::COLUMN, 'data')),
        ];
    }

    protected function allowedKeys(): array
    {
        return ['attributes', 'databases', 'schemas', 'tables', 'columns', 'roles', 'rename', 'account'];
    }

    public function ident(string $name, string $what = 'name'): string
    {
        $this->assertName($name, $what, 63);
        if (strlen($name) > 63) {
            throw ApiException::badRequest('Invalid ' . $what . ' (longer than 63 bytes)');
        }
        return '"' . str_replace('"', '""', $name) . '"';
    }

    private function rel(array $e): array
    {
        $schema = isset($e['schema']) && is_string($e['schema']) && $e['schema'] !== '' ? $e['schema'] : 'public';
        $table = $this->nameField($e, 'table', 63);
        return [$schema, $table, $this->ident($schema, 'schema name') . '.' . $this->ident($table, 'table name')];
    }

    public function plan(string $user, ?string $host, array $changes, ?array $current = null): array
    {
        $this->checkKeys($changes);
        $plan = new PrivilegePlan($this->ident($user, 'role name'), $current);
        $this->planAttributes($plan, $this->requestedAttributes($changes));
        $this->planMemberships($plan, $user, $this->section($changes, 'roles'));
        $this->planDatabases($plan, $this->entries($changes, 'databases'));
        $this->planSchemas($plan, $this->entries($changes, 'schemas'));
        $revoked = $this->planTables($plan, $this->entries($changes, 'tables'));
        $this->planColumns($plan, $this->entries($changes, 'columns'), $revoked);
        $this->planRename($plan, $user, $this->section($changes, 'rename'));
        return $plan->toArray();
    }

    /** The attributes section with account lock/unlock turned into NOLOGIN/LOGIN. */
    private function requestedAttributes(array $changes): array
    {
        $attrs = $this->section($changes, 'attributes');
        $account = $this->section($changes, 'account');
        self::checkOptions($account, ['lock', 'unlock'], 'account');
        if ($this->optBool($account, 'lock') === true) {
            $attrs['login'] = false;
        } elseif ($this->optBool($account, 'unlock') === true) {
            $attrs['login'] = true;
        }
        return $attrs;
    }

    /** One ALTER ROLE with every changed attribute. */
    private function planAttributes(PrivilegePlan $plan, array $attrs): void
    {
        $opts = [];
        foreach (array_keys($attrs) as $k) {
            if (in_array($k, self::ATTRIBUTES, true)) {
                $opts[] = $this->flagOption($plan, $attrs, $k);
            } elseif ($k === 'connection_limit') {
                $opts[] = $this->connectionLimitOption($plan, $attrs);
            } elseif ($k === 'valid_until') {
                $opts[] = $this->validUntilOption($plan, $attrs[$k]);
            } else {
                throw ApiException::badRequest('Unknown role attribute: ' . $k);
            }
        }
        $opts = array_filter($opts);
        if ($opts) {
            $plan->add('ALTER ROLE ' . $plan->grantee . ' WITH ' . implode(' ', $opts));
        }
    }

    /** SUPERUSER / NOSUPERUSER …; null when unchanged. */
    private function flagOption(PrivilegePlan $plan, array $attrs, string $k): ?string
    {
        $on = $this->optBool($attrs, $k);
        $now = $plan->current['account']['attributes'] ?? null;
        if ($on === null || ($now !== null && array_key_exists($k, $now) && (bool) $now[$k] === $on)) {
            return null;
        }
        if (!$on && in_array($k, ['superuser', 'createrole', 'login'], true)) {
            $plan->lockoutRisk('revoke_' . $k);
        }
        return ($on ? '' : 'NO') . strtoupper($k);
    }

    private function connectionLimitOption(PrivilegePlan $plan, array $attrs): ?string
    {
        $n = $this->optInt($attrs, 'connection_limit', -1, 2147483647);
        $now = $plan->current['account']['attributes'] ?? null;
        if ($n === null || ($now !== null && (int) ($now['connection_limit'] ?? -2) === $n)) {
            return null;
        }
        if ($n >= 0 && $n < 2) {
            $plan->lockoutRisk('limit_self');
        }
        return 'CONNECTION LIMIT ' . $n;
    }

    /** @param mixed $v date/time string; null and '' = no expiry */
    private function validUntilOption(PrivilegePlan $plan, $v): ?string
    {
        $v = $v === null || $v === '' ? 'infinity' : $v;
        if (!is_string($v) || !preg_match('/^(infinity|\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?)?( ?(Z|[+-]\d{2}(:?\d{2})?))?)$/i', $v)) {
            throw ApiException::badRequest('valid_until must be a date/time (YYYY-MM-DD[ HH:MM[:SS]][±TZ]) or empty');
        }
        $never = strtolower($v) === 'infinity';
        $attrs = $plan->current['account']['attributes'] ?? null;
        $now = $attrs['valid_until'] ?? null;
        if ($attrs !== null && (($now === null && $never) || (string) $now === $v)) {
            return null;
        }
        if (!$never) {
            $plan->lockoutRisk('expire_self');
        }
        // validated above: digits, '-', ':', '.', ' ', 'T', 'Z', '+' only → a plain literal is safe
        return "VALID UNTIL '" . $v . "'";
    }

    private function planMemberships(PrivilegePlan $plan, string $user, array $roles): void
    {
        self::checkOptions($roles, ['add', 'remove'], 'roles');
        $available = $plan->current['roles']['available'] ?? null;
        $granted = $plan->current['roles']['granted'] ?? null;
        $add = [];
        foreach ((array) ($roles['add'] ?? []) as $r) {
            $ref = $this->roleRef($r, false);
            if ($ref['name'] === $user) {
                throw ApiException::badRequest('A role cannot be a member of itself');
            }
            if ($available !== null && !self::hasRole($available, $ref)) {
                throw ApiException::badRequest('Unknown role: ' . $ref['name']);
            }
            if ($granted === null || !self::hasRole($granted, $ref)) {
                $add[self::membershipOptions($r)][] = $this->ident($ref['name'], 'role name');
            }
        }
        foreach ((array) ($roles['remove'] ?? []) as $r) {
            $ref = $this->roleRef($r, false);
            if ($granted === null || self::hasRole($granted, $ref)) {
                $this->revokeMembership($plan, $ref['name'], self::findState($granted, ['name' => $ref['name']]));
            }
        }
        foreach ($add as $options => $names) {
            $plan->add('GRANT ' . implode(', ', array_unique($names)) . ' TO ' . $plan->grantee . $options);
        }
    }

    /** One REVOKE per grantor (PostgreSQL 16+ keeps one membership for each of them). */
    private function revokeMembership(PrivilegePlan $plan, string $role, array $state): void
    {
        $cascade = !empty($state['passed_on']);
        if ($cascade) {
            $plan->warn('cascade', ['privs' => [$role], 'object' => $plan->current['account']['user'], 'accounts' => $state['passed_on']]);
        }
        foreach ($state['grantors'] ?? [null] as $grantor) {
            $plan->add('REVOKE ' . $this->ident($role, 'role name') . ' FROM ' . $plan->grantee
                . ($grantor === null ? '' : ' GRANTED BY ' . $this->ident($grantor, 'role name'))
                . ($cascade ? ' CASCADE' : ''));
        }
    }

    /**
     * Options of a copied membership that the source may use only in part (PostgreSQL 16+).
     * @param mixed $role
     */
    private static function membershipOptions($role): string
    {
        $off = [];
        foreach (['inherit', 'set'] as $option) {
            if (is_array($role) && ($role[$option] ?? true) === false) {
                $off[] = strtoupper($option) . ' FALSE';
            }
        }
        return $off ? ' WITH ' . implode(', ', $off) : '';
    }

    /** Database privileges live in the cluster-wide catalog: the statements run anywhere. */
    private function planDatabases(PrivilegePlan $plan, array $entries): void
    {
        $whitelist = $this->whitelist('database');
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db', 63);
            $ar = $this->addRemove($e, $whitelist, 'database ' . $db, self::ALIASES);
            $row = self::findState($plan->current['databases'] ?? null, ['db' => $db]);
            $ar = self::effective($ar, self::findPrivs($plan->current['databases'] ?? null, ['db' => $db]));
            if (in_array('CONNECT', $ar['remove'], true)) {
                $plan->lockoutRisk('revoke_connect');
            }
            $this->grantRevoke($plan, 'DATABASE ' . $this->ident($db, 'database name'), $ar, null, $row, $db);
        }
    }

    private function planSchemas(PrivilegePlan $plan, array $entries): void
    {
        $whitelist = $this->whitelist('schema');
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db', 63);
            $schema = $this->nameField($e, 'schema', 63);
            $ar = $this->addRemove($e, $whitelist, 'schema ' . $schema, self::ALIASES);
            $match = ['db' => $db, 'schema' => $schema];
            $row = self::findState($plan->current['schemas'] ?? null, $match);
            $ar = self::effective($ar, self::findPrivs($plan->current['schemas'] ?? null, $match));
            if (in_array('USAGE', $ar['remove'], true)) {
                $plan->lockoutRisk('revoke_usage');
            }
            $this->grantRevoke($plan, 'SCHEMA ' . $this->ident($schema, 'schema name'), $ar, $db, $row, $schema);
        }
    }

    /** Tables, views and sequences. @return array<string,string[]> table (objectKey) => revoked privileges */
    private function planTables(PrivilegePlan $plan, array $entries): array
    {
        $revoked = [];
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db', 63);
            [$schema, $table, $q] = $this->rel($e);
            $kind = ($e['kind'] ?? 'table') === 'sequence' ? 'sequence' : 'table';
            $ar = $this->addRemove($e, $this->whitelist($kind), $kind . ' ' . $table, self::ALIASES);
            $match = ['db' => $db, 'schema' => $schema, 'table' => $table];
            $row = self::findState($plan->current['tables'] ?? null, $match);
            $ar = self::effective($ar, self::findPrivs($plan->current['tables'] ?? null, $match));
            $this->grantRevoke($plan, strtoupper($kind) . ' ' . $q, $ar, $db, $row, $schema . '.' . $table);
            $revoked[self::objectKey($match, array_keys($match))] = $ar['remove'];
        }
        return $revoked;
    }

    /** @param array<string,string[]> $revoked of planTables */
    private function planColumns(PrivilegePlan $plan, array $entries, array $revoked): void
    {
        $fields = ['db', 'schema', 'table'];
        $byTable = [];
        $changed = [];
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db', 63);
            [$schema, $table, $q] = $this->rel($e);
            $col = $this->nameField($e, 'column', 63);
            $this->ident($col, 'column name');
            $ar = $this->addRemove($e, self::COLUMN, 'column ' . $col, self::ALIASES);
            $match = ['db' => $db, 'schema' => $schema, 'table' => $table, 'column' => $col];
            $row = self::findState($plan->current['columns'] ?? null, $match);
            $ar = self::effective($ar, self::findPrivs($plan->current['columns'] ?? null, $match));
            $key = self::objectKey($match, $fields);
            $byTable[$key]['db'] = $db;
            $byTable[$key]['on'] = 'TABLE ' . $q;
            foreach (array_merge($ar['add'], $ar['remove']) as $p) {
                $changed[$key . "\0" . $col . "\0" . $p] = true;
            }
            foreach ($ar['add'] as $p) {
                $byTable[$key]['add'][$p][] = $col;
            }
            $cascade = self::warnPassedOn($plan, $ar['remove'], $row, $schema . '.' . $table . '.' . $col);
            if ($cascade || isset($row['grantors'])) {
                $this->revoke($plan, 'TABLE ' . $q, $ar['remove'], $db, $row, $cascade, ' (' . $this->ident($col) . ')');
                continue;
            }
            foreach ($ar['remove'] as $p) {
                $byTable[$key]['remove'][$p][] = $col;
            }
        }
        foreach (self::keptColumns($plan->current['columns'] ?? null, $revoked, $changed, $fields) as $kept) {
            $row = $kept['row'];
            $key = self::objectKey($row, $fields);
            $byTable[$key] = ($byTable[$key] ?? []) + ['on' => 'TABLE ' . $this->rel($row)[2], 'db' => $row['db']];
            foreach ($kept['privileges'] as $p) {
                if (in_array($p, $row['grantable'] ?? [], true)) {
                    $plan->add('GRANT ' . $p . ' (' . $this->ident($row['column']) . ') ON ' . $byTable[$key]['on'] . ' TO ' . $plan->grantee . ' WITH GRANT OPTION', $row['db']);
                } else {
                    $byTable[$key]['add'][$p][] = $row['column'];
                }
            }
        }
        $this->planColumnGrants($plan, $byTable, self::COLUMN);
    }

    private function planRename(PrivilegePlan $plan, string $user, array $rename): void
    {
        $new = isset($rename['user']) && is_string($rename['user']) ? $rename['user'] : '';
        if ($new !== '' && $new !== $user) {
            $plan->add('ALTER ROLE ' . $plan->grantee . ' RENAME TO ' . $this->ident($new, 'role name'));
            $plan->warn('pg_rename_md5');
            $plan->lockoutRisk('rename_self');
        }
    }

    /** @param array $row state row of the object, $label its name in warnings */
    private function grantRevoke(PrivilegePlan $plan, string $on, array $ar, ?string $db, array $row, string $label): void
    {
        $this->revoke($plan, $on, $ar['remove'], $db, $row, self::warnPassedOn($plan, $ar['remove'], $row, $label));
        if ($ar['add']) {
            $plan->add('GRANT ' . implode(', ', $ar['add']) . ' ON ' . $on . ' TO ' . $plan->grantee, $db);
        }
    }

    /**
     * REVOKE works as the owner of the object and silently skips what others granted, so these are revoked
     * as the role that granted them.
     * @param string $columns " (col)" for column privileges
     */
    private function revoke(PrivilegePlan $plan, string $on, array $privileges, ?string $db, array $row, bool $cascade, string $columns = ''): void
    {
        foreach (self::byGrantor($privileges, $row) as $grantor => $names) {
            $sql = 'REVOKE ' . implode(', ', array_map(static fn($p) => $p . $columns, $names)) . ' ON ' . $on . ' FROM ' . $plan->grantee
                . ($cascade ? ' CASCADE' : '');
            if ((string) $grantor !== '') {
                $sql = 'SET ROLE ' . $this->ident((string) $grantor, 'role name') . '; ' . $sql . '; RESET ROLE';
            }
            $plan->add($sql, $db);
        }
    }

    public function createRole(string $name, bool $login = false): array
    {
        return [self::stmt('CREATE ROLE ' . $this->ident($name, 'role name') . ($login ? ' WITH LOGIN' : ''))];
    }

    public function dropRole(string $name): array
    {
        return [self::stmt('DROP ROLE ' . $this->ident($name, 'role name'))];
    }
}
