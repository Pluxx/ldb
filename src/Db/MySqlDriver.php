<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;
use PDO;
use PDOStatement;

/**
 * MySQL 8.0.11+ / MariaDB 10.3+ (officially supported, see ServerVersion), Percona; older servers
 * work with reduced features (capabilities()).
 *
 * Extras beyond DriverInterface:
 *  - isMariaDb(): bool
 *  - explainFormat(string $sql, string $format = 'traditional'|'json'|'tree'|'analyze'): QueryResult
 *  - BrowseResult may contain total_estimated:true (InnoDB estimate > 500k rows, no filters)
 *  - ColumnDefinition accepts optional keys: on_update (e.g. "CURRENT_TIMESTAMP"), generated
 *    (expression) + stored (bool) or extra (as returned by tableInfo, e.g. "on update
 *    current_timestamp()", "STORED GENERATED"), after/first in AlterSpec.modify definitions,
 *    and index column entries like "col(10)" (prefix length). add_index accepts type FULLTEXT|SPATIAL.
 */
class MySqlDriver extends AbstractPdoDriver
{
    /** Above this InnoDB estimate an unfiltered browse returns the estimate instead of COUNT(*). */
    public const ESTIMATE_THRESHOLD = 500000;

    /**
     * For taking over definitions and rows of the same server unchanged: keeps id 0, zero dates and other
     * values that the default (strict) mode refuses or changes.
     */
    public const COPY_SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO,ALLOW_INVALID_DATES,NO_ENGINE_SUBSTITUTION';

    private bool $mariaDb = false;
    private string $version = '';
    private string $versionComment = '';
    /** Last "query()" switched to unbuffered mode */
    private bool $unbuffered = false;
    /** @var array<string,string[]> names of the BIT columns per table */
    private array $bitColumns = [];

    public static function id(): string
    {
        return 'mysql';
    }

    public static function label(): string
    {
        return 'MySQL / MariaDB';
    }

    public static function isAvailable(): bool
    {
        return extension_loaded('pdo_mysql');
    }

    public static function defaultPort(): ?int
    {
        return 3306;
    }

    protected function buildDsn(array $params): string
    {
        $host = (string) ($params['host'] ?? 'localhost');
        if ($host === '') {
            $host = 'localhost';
        }
        if ($host[0] === '/' || !empty($params['socket'])) {
            $dsn = 'mysql:unix_socket=' . self::dsnValue(!empty($params['socket']) ? (string) $params['socket'] : $host);
        } else {
            $dsn = 'mysql:host=' . self::dsnValue($host);
            if (!empty($params['port'])) {
                $dsn .= ';port=' . (int) $params['port'];
            }
        }
        if (isset($params['database']) && $params['database'] !== '') {
            $dsn .= ';dbname=' . self::dsnValue((string) $params['database']);
        }
        return $dsn . ';charset=utf8mb4';
    }

    /**
     * PDO DSN values cannot be quoted: a ';' would start a new key (e.g. a database name
     * "x;host=10.0.0.1" would override the configured server).
     */
    public static function dsnValue(string $v): string
    {
        if (preg_match('/[;\x00-\x1F\x7F]/', $v)) {
            throw ApiException::badRequest('Invalid character in connection parameter');
        }
        return $v;
    }

    protected function pdoOptions(array $params): array
    {
        $o = [];
        $multi = PdoAttr::mysql('ATTR_MULTI_STATEMENTS');
        if ($multi !== null) {
            $o[$multi] = false;
        }
        // Never let a (possibly hostile) server read client files via LOAD DATA LOCAL INFILE.
        $o[(int) PdoAttr::mysql('ATTR_LOCAL_INFILE')] = false;
        $opts = $params['options'] ?? [];
        if (!empty($opts['ssl_ca'])) {
            $o[(int) PdoAttr::mysql('ATTR_SSL_CA')] = (string) $opts['ssl_ca'];
        }
        $verify = PdoAttr::mysql('ATTR_SSL_VERIFY_SERVER_CERT');
        if (isset($opts['ssl_verify']) && $verify !== null) {
            $o[$verify] = (bool) $opts['ssl_verify'];
        }
        return $o;
    }

    protected function applyReadOnly(bool $readOnly): void
    {
        // Every following transaction (autocommit statements included) rejects writes with
        // ER_CANT_EXECUTE_IN_READ_ONLY_TRANSACTION; DDL is refused as well.
        $this->exec('SET SESSION TRANSACTION ' . ($readOnly ? 'READ ONLY' : 'READ WRITE'));
    }

    protected function afterConnect(array $params): void
    {
        $row = $this->executeRaw('SELECT VERSION() AS v, @@version_comment AS c')->fetch(PDO::FETCH_ASSOC);
        $this->version = (string) ($row['v'] ?? '');
        $this->versionComment = (string) ($row['c'] ?? '');
        $this->mariaDb = stripos($this->version, 'mariadb') !== false || stripos($this->versionComment, 'mariadb') !== false;
        $this->exec("SET NAMES utf8mb4");
        if (!$this->mariaDb && version_compare($this->numericVersion(), '8.0.3', '>=')) {
            // always fresh TABLE_ROWS / AUTO_INCREMENT in information_schema
            try {
                $this->exec('SET SESSION information_schema_stats_expiry = 0');
            } catch (\PDOException $e) {
            }
        }
        $t = $this->queryTimeout();
        if ($t > 0) {
            try {
                if ($this->mariaDb) {
                    $this->exec('SET SESSION max_statement_time = ' . $t);
                } else {
                    $this->exec('SET SESSION max_execution_time = ' . ($t * 1000));
                }
            } catch (\PDOException $e) {
            }
        }
    }

    public function isMariaDb(): bool
    {
        return $this->mariaDb;
    }

    protected function rawServerVersion(): string
    {
        return $this->version;
    }

    public function versionFlavor(): string
    {
        return $this->mariaDb ? 'mariadb' : 'mysql';
    }

    public function simulateServerVersion(?string $version): void
    {
        parent::simulateServerVersion($version);
        $this->mariaDb = stripos($version ?? $this->version, 'mariadb') !== false
            || ($version === null && stripos($this->versionComment, 'mariadb') !== false);
    }

    /** "8.0.36" / "11.4.2" without suffixes. */
    private function numericVersion(): string
    {
        $v = $this->serverVersion();
        return $v === '' ? '0.0.0' : $v;
    }

    /** Version check against the MySQL or the MariaDB release line, whichever this server is. */
    public function since(string $mysql, ?string $mariadb): bool
    {
        if ($this->mariaDb) {
            return $mariadb !== null && $this->versionAtLeast($mariadb);
        }
        return $this->versionAtLeast($mysql);
    }

    public function select(?string $database, ?string $schema = null): void
    {
        if ($database !== null && $database !== '' && $database !== $this->database) {
            $this->exec('USE ' . $this->quoteIdentifier($database));
        }
        parent::select($database === '' ? null : $database, null);
    }

    public function sqlMode(): string
    {
        return (string) $this->fetchValue('SELECT @@SESSION.sql_mode');
    }

    /** Name the server logged this connection in with. Behind a proxy it can be another one than was sent. */
    public function loginName(): string
    {
        $user = (string) $this->fetchValue('SELECT USER()');
        return substr($user, 0, (int) strrpos($user, '@'));
    }

    /** Whether changes of the table can be undone (not with MyISAM, Aria, MEMORY …). */
    public function isTransactional(string $table): bool
    {
        return $this->fetchValue(
            'SELECT e.TRANSACTIONS FROM information_schema.TABLES t JOIN information_schema.ENGINES e ON e.ENGINE = t.ENGINE'
                . ' WHERE t.TABLE_SCHEMA = ? AND t.TABLE_NAME = ?',
            [$this->requireDb(), $table],
        ) === 'YES';
    }

    /** Whether the ROLLBACK that just ran could not undo everything (tables without transactions, e.g. MyISAM). */
    public function isRollbackIncomplete(): bool
    {
        $warnings = $this->executeRaw('SHOW WARNINGS')->fetchAll(PDO::FETCH_ASSOC);
        return in_array('1196', array_map('strval', array_column($warnings, 'Code')), true);
    }

    /** Statement that sets the session's sql_mode; the value may come from a stored object. */
    public function setSqlModeSql(string $mode): string
    {
        if (!preg_match('/^[A-Z0-9_,]*$/i', $mode)) {
            throw ApiException::badRequest('Invalid sql_mode');
        }
        return "SET SESSION sql_mode = '" . $mode . "'";
    }

    /**
     * Runs $work under another sql_mode. Routines, triggers and events created meanwhile would keep that mode.
     * @template T
     * @param callable():T $work
     * @return T
     */
    public function withSqlMode(string $mode, callable $work)
    {
        $original = $this->sqlMode();
        $this->exec($this->setSqlModeSql($mode));
        try {
            return $work();
        } finally {
            try {
                $this->exec($this->setSqlModeSql($original));
            } catch (\PDOException $e) { // connection lost: the error of $work says so
            }
        }
    }

    /** sql_mode a routine, trigger or event was created with. */
    public function objectSqlMode(string $name, string $type): string
    {
        return $this->catalog()->objectSqlMode($name, $type);
    }

    public function quoteIdentifier(string $name): string
    {
        $this->assertIdentifier($name);
        return '`' . str_replace('`', '``', $name) . '`';
    }

    public function quoteTable(string $table): string
    {
        if ($this->database !== null && $this->database !== '') {
            return $this->quoteIdentifier($this->database) . '.' . $this->quoteIdentifier($table);
        }
        return $this->quoteIdentifier($table);
    }

    /** Selected database, or bad_request. */
    public function requireDb(): string
    {
        if ($this->database === null || $this->database === '') {
            throw new ApiException('No database selected', 'bad_request', 400);
        }
        return $this->database;
    }

    public function capabilities(): array
    {
        return [
            'schemas' => false,
            'users' => true,
            'processes' => true,
            'variables' => true,
            'status' => true,
            'engines' => true,
            'collations' => true,
            'charsets' => true,
            'routines' => true,
            'triggers' => true,
            'events' => true,
            'foreign_keys' => true,
            'alter_column' => true,
            'drop_column' => true,
            'rename_table' => true,
            'copy_table' => true,
            'unsigned' => true,
            'auto_increment' => true,
            'comments' => true,
            'maintenance' => true,
            'explain' => true,
            'create_database' => true,
            'kill' => true,
            'cancel' => true,
            'db_alter' => true,
            'db_copy' => true,
            'db_rename' => true,
            'monitor' => true,
            'index_usage' => true,
            // version dependent (MySQL line / MariaDB line)
            'check_constraints' => $this->since('8.0.16', '10.2.1'),
            'generated_columns' => true,
            'functional_indexes' => $this->since('8.0.13', null),
            'default_expressions' => $this->since('8.0.13', '10.2.1'),
            'invisible_columns' => $this->since('8.0.23', '10.3.3'),
            'rename_column' => $this->since('8.0.0', '10.5.2'), // LDB itself uses CHANGE COLUMN
            'explain_tree' => $this->since('8.0.16', null),
            'explain_analyze' => $this->since('8.0.18', '10.1.0'),
            'roles' => $this->since('8.0.0', '10.0.5'),
            'account_lock' => $this->since('5.7.6', '10.4.2'),
            'password_expire' => $this->since('5.7.4', '10.4.3'),
            'sequences' => $this->mariaDb && $this->versionAtLeast('10.3.0'),
            'create_or_replace_trigger' => $this->mariaDb && $this->versionAtLeast('10.1.4'),
        ];
    }

    public function serverInfo(): array
    {
        $row = $this->fetchOne('SELECT @@hostname AS host, CURRENT_USER() AS user, @@character_set_server AS charset');
        $uptime = null;
        try {
            $u = $this->executeRaw("SHOW GLOBAL STATUS LIKE 'Uptime'")->fetch(PDO::FETCH_NUM);
            $uptime = $u ? (int) $u[1] : null;
        } catch (\PDOException $e) {
        }
        $name = $this->mariaDb ? 'MariaDB' : (stripos($this->versionComment, 'percona') !== false ? 'Percona Server' : 'MySQL');
        return [
            'name' => $name,
            'version' => $this->version,
            'version_comment' => $this->versionComment,
            'host' => $row['host'] ?? null,
            'user' => $row['user'] ?? null,
            'charset' => $row['charset'] ?? null,
            'uptime' => $uptime,
            'driver' => 'mysql',
        ] + $this->versionSupport();
    }

    // ------------------------------------------------------------------ databases

    public function listDatabases(): array
    {
        $dbs = $this->fetchAll('SELECT SCHEMA_NAME AS name, DEFAULT_COLLATION_NAME AS collation FROM information_schema.SCHEMATA ORDER BY SCHEMA_NAME');
        $stats = [];
        try {
            foreach ($this->fetchAll('SELECT TABLE_SCHEMA AS db, COUNT(*) AS n, SUM(COALESCE(DATA_LENGTH,0) + COALESCE(INDEX_LENGTH,0)) AS size FROM information_schema.TABLES GROUP BY TABLE_SCHEMA') as $r) {
                $stats[$r['db']] = $r;
            }
        } catch (\PDOException $e) {
        }
        $out = [];
        foreach ($dbs as $d) {
            $s = $stats[$d['name']] ?? null;
            $out[] = [
                'name' => $d['name'],
                'collation' => $d['collation'],
                'tables' => $s ? (int) $s['n'] : 0,
                'size' => $s ? (int) $s['size'] : 0,
            ];
        }
        return $out;
    }

    public function createDatabase(string $name, ?string $collation = null): void
    {
        $sql = 'CREATE DATABASE ' . $this->quoteIdentifier($name);
        if ($collation !== null && $collation !== '') {
            $sql .= ' COLLATE ' . $this->assertWord($collation, 'collation');
        } else {
            $sql .= ' CHARACTER SET utf8mb4';
        }
        $this->exec($sql);
    }

    public function dropDatabase(string $name): void
    {
        $this->exec('DROP DATABASE ' . $this->quoteIdentifier($name));
        if ($this->database === $name) {
            $this->database = null;
        }
    }

    // ------------------------------------------------------------------ database settings

    /** information_schema.TABLES types handled as base tables (copied with data / converted). */
    public const BASE_TABLE_TYPES = ['BASE TABLE', 'SYSTEM VERSIONED'];

    /** {charset, collation} defaults of a database (information_schema.SCHEMATA). */
    public function schemaDefaults(string $name): array
    {
        $row = $this->fetchOne(
            'SELECT DEFAULT_CHARACTER_SET_NAME AS cs, DEFAULT_COLLATION_NAME AS coll FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?',
            [$name],
        );
        if ($row === null) {
            throw $this->notFound('Database ' . $name);
        }
        return ['charset' => (string) $row['cs'], 'collation' => (string) $row['coll']];
    }

    /** Base-table names of a database (views and sequences excluded). @return string[] */
    protected function baseTableNames(string $db): array
    {
        $out = [];
        foreach ($this->fetchAll('SELECT TABLE_NAME AS name, TABLE_TYPE AS type FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME', [$db]) as $r) {
            if (in_array(strtoupper((string) $r['type']), self::BASE_TABLE_TYPES, true)) {
                $out[] = (string) $r['name'];
            }
        }
        return $out;
    }

    public function databaseInfo(string $name): array
    {
        $defaults = $this->schemaDefaults($name);
        $differing = [];
        foreach ($this->fetchAll(
            'SELECT TABLE_NAME AS t, COUNT(*) AS n FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND COLLATION_NAME IS NOT NULL AND COLLATION_NAME <> ? GROUP BY TABLE_NAME',
            [$name, $defaults['collation']],
        ) as $r) {
            $differing[(string) $r['t']] = (int) $r['n'];
        }
        $tables = [];
        $size = 0;
        $counts = ['tables' => 0, 'views' => 0, 'other' => 0];
        $diffTables = 0;
        $diffColumns = 0;
        foreach ($this->fetchAll(
            'SELECT TABLE_NAME AS name, TABLE_TYPE AS type, ENGINE AS engine, TABLE_COLLATION AS collation,
                    COALESCE(DATA_LENGTH,0) + COALESCE(INDEX_LENGTH,0) AS size, TABLE_ROWS AS row_count
             FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME',
            [$name],
        ) as $r) {
            $type = strtoupper((string) $r['type']);
            $kind = in_array($type, self::BASE_TABLE_TYPES, true) ? 'table' : (strpos($type, 'VIEW') !== false ? 'view' : 'other');
            $counts[$kind === 'table' ? 'tables' : ($kind === 'view' ? 'views' : 'other')]++;
            $cols = $kind === 'table' ? ($differing[(string) $r['name']] ?? 0) : 0;
            $differs = $kind === 'table' && (($r['collation'] !== null && $r['collation'] !== $defaults['collation']) || $cols > 0);
            if ($differs) {
                $diffTables++;
                $diffColumns += $cols;
            }
            $size += $kind === 'table' ? (int) $r['size'] : 0;
            $tables[] = [
                'name' => (string) $r['name'],
                'type' => $kind,
                'engine' => $r['engine'],
                'collation' => $r['collation'],
                'rows' => $kind === 'table' && $r['row_count'] !== null ? (int) $r['row_count'] : null,
                'size' => $kind === 'table' ? (int) $r['size'] : null,
                'columns_differing' => $cols,
                'differs' => $differs,
            ];
        }
        return [
            'driver' => 'mysql',
            'name' => $name,
            'settings' => $defaults,
            'size' => $size,
            'table_count' => $counts['tables'],
            'view_count' => $counts['views'],
            'other_count' => $counts['other'],
            'objects' => $this->objectCounts($name),
            'tables' => $tables,
            'differing_tables' => $diffTables,
            'differing_columns' => $diffColumns,
            'system' => in_array(strtolower($name), ['information_schema', 'performance_schema', 'mysql', 'sys'], true),
        ];
    }

    /** @return array{routines:int,triggers:int,events:int} */
    private function objectCounts(string $name): array
    {
        $objects = ['routines' => 0, 'triggers' => 0, 'events' => 0];
        foreach ([
            'routines' => 'SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ?',
            'triggers' => 'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?',
            'events' => 'SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA = ?',
        ] as $k => $sql) {
            try {
                $objects[$k] = (int) $this->fetchValue($sql, [$name]);
            } catch (\PDOException $e) {
            }
        }
        return $objects;
    }

    public function buildAlterDatabase(string $name, array $changes): array
    {
        $current = $this->schemaDefaults($name);
        $tables = !empty($changes['convert_tables']) ? $this->baseTableNames($name) : [];
        return $this->planAlterDatabase($name, $changes, $current, $this->collations(), $this->charsets(), $tables);
    }

    /**
     * Pure SQL generation for db.alter (unit-tested): validates charset/collation against the
     * server lists and the table selection against the base tables.
     * @param array{charset:string,collation:string} $current
     * @param array<int,array{name:string,charset:string,default?:bool}> $collations  collations()
     * @param array<int,array{name:string,default_collation?:string}> $charsets       charsets()
     * @param string[] $baseTables
     * @return array{sql:string[],warnings:string[]}
     */
    public function planAlterDatabase(string $name, array $changes, array $current, array $collations, array $charsets, array $baseTables): array
    {
        $values = new DatabaseChanges($changes, ['charset', 'collation', 'convert_tables', 'tables']);
        [$cs, $coll] = self::resolveCharsetCollation(
            $values->string('charset'),
            $values->string('collation'),
            $current,
            $collations,
            $charsets,
        );
        $sql = [];
        $warnings = [];
        $qdb = $this->quoteIdentifier($name);
        if ($cs !== $current['charset'] || $coll !== $current['collation']) {
            $sql[] = 'ALTER DATABASE ' . $qdb . ' CHARACTER SET ' . $cs . ' COLLATE ' . $coll;
        }
        if ($values->bool('convert_tables')) {
            $selected = self::selectedTables($changes['tables'] ?? null, $baseTables, $name);
            foreach ($selected as $t) {
                $sql[] = 'ALTER TABLE ' . $qdb . '.' . $this->quoteIdentifier($t) . ' CONVERT TO CHARACTER SET ' . $cs . ' COLLATE ' . $coll;
            }
            if ($selected !== []) {
                $warnings[] = 'convert_rewrites_tables';
            }
        }
        return ['sql' => $sql, 'warnings' => $warnings];
    }

    /**
     * @param mixed $tables requested table names, null = all
     * @param string[] $baseTables
     * @return string[]
     */
    private static function selectedTables($tables, array $baseTables, string $database): array
    {
        if ($tables === null) {
            return $baseTables;
        }
        if (!is_array($tables)) {
            throw ApiException::badRequest('Invalid value for tables');
        }
        $selected = [];
        foreach ($tables as $t) {
            $t = is_string($t) ? $t : '';
            if (!in_array($t, $baseTables, true)) {
                throw ApiException::badRequest('Not a base table of ' . $database . ': ' . $t);
            }
            $selected[] = $t;
        }
        return array_values(array_unique($selected));
    }

    /**
     * Validate a charset / collation pair (either may be omitted) against SHOW COLLATION /
     * SHOW CHARACTER SET data. Omitted charset → the collation's charset; omitted collation →
     * the charset's default collation (or the current one when the charset is unchanged).
     * @return array{0:string,1:string}
     */
    public static function resolveCharsetCollation(?string $charset, ?string $collation, array $current, array $collations, array $charsets): array
    {
        $byCharset = [];
        foreach ($charsets as $c) {
            $byCharset[strtolower((string) $c['name'])] = $c;
        }
        $pairs = [];
        foreach ($collations as $c) {
            $pairs[strtolower((string) $c['name'])][] = strtolower((string) $c['charset']);
        }
        if ($charset !== null && !isset($byCharset[strtolower($charset)])) {
            throw ApiException::badRequest('Unknown character set: ' . $charset);
        }
        if ($collation !== null && !isset($pairs[strtolower($collation)])) {
            throw ApiException::badRequest('Unknown collation: ' . $collation);
        }
        if ($charset === null && $collation === null) {
            return [$current['charset'], $current['collation']];
        }
        if ($collation === null) {
            $cs = strtolower((string) $charset);
            if ($cs === strtolower($current['charset'])) {
                return [$cs, $current['collation']];
            }
            $def = (string) ($byCharset[$cs]['default_collation'] ?? '');
            if ($def === '') {
                foreach ($collations as $c) {
                    if (strtolower((string) $c['charset']) === $cs && !empty($c['default'])) {
                        $def = (string) $c['name'];
                    }
                }
            }
            if ($def === '') {
                throw ApiException::badRequest('No default collation for character set ' . $charset);
            }
            return [$cs, strtolower($def)];
        }
        $coll = strtolower($collation);
        $owners = $pairs[$coll];
        if ($charset === null) {
            // MariaDB UCA-14 collations may belong to several charsets: prefer the current one.
            $cs = in_array(strtolower($current['charset']), $owners, true) ? strtolower($current['charset']) : $owners[0];
            return [$cs, $coll];
        }
        $cs = strtolower($charset);
        if (!in_array($cs, $owners, true)) {
            throw ApiException::badRequest('Collation ' . $collation . ' does not belong to character set ' . $charset);
        }
        return [$cs, $coll];
    }

    public function alterDatabase(string $name, array $changes): array
    {
        $plan = $this->buildAlterDatabase($name, $changes);
        $this->runDatabaseStatements($plan['sql']);
        $this->forgetTableInfo();
        return $plan;
    }

    /** Copy, or with drop_source move, a database (see MySqlDatabaseCopy). */
    public function copyDatabase(string $source, string $target, array $opts = []): array
    {
        $previous = $this->database;
        $copy = new MySqlDatabaseCopy($this, $source, $target, !empty($opts['drop_source']), $this->sqlMode());
        // SHOW CREATE writes a definition in the form of the current mode, so planning needs it too
        $result = $this->withSqlMode(self::COPY_SQL_MODE, static function () use ($copy, $opts): array {
            $plan = $copy->plan();
            return empty($opts['preview']) ? array_merge($plan, $copy->execute()) : $plan;
        });
        if (!$result['executed']) {
            return $result;
        }
        if ($result['dropped']) {
            $this->database = $target; // already in use
        } else {
            $this->database = $previous !== null && $previous !== '' ? $previous : $source;
            try {
                $this->exec('USE ' . $this->quoteIdentifier($this->database));
            } catch (\PDOException $e) {
            }
        }
        $this->forgetTableInfo();
        return $result;
    }

    /**
     * Replace the `src`. qualifier in the head of a routine/trigger/event DDL (up to the
     * parameter list, FOR EACH ROW or ON SCHEDULE) with the target database, or remove it ('').
     */
    public static function retargetHead(string $ddl, string $type, string $quotedSource, string $quotedTarget): string
    {
        $stops = ['trigger' => '/\bFOR\s+EACH\s+ROW\b/i', 'event' => '/\bON\s+SCHEDULE\b/i'];
        $pos = false;
        if (isset($stops[$type]) && preg_match($stops[$type], $ddl, $m, PREG_OFFSET_CAPTURE)) {
            $pos = (int) $m[0][1];
        } elseif (!isset($stops[$type])) {
            $pos = preg_match('/^(?:`(?:[^`]|``)*`|[^`(])*+/', $ddl, $m) && strlen($m[0]) < strlen($ddl) ? strlen($m[0]) : false; // "(" outside of names
        }
        if ($pos === false) {
            return $ddl;
        }
        $qualifier = $quotedTarget === '' ? '' : $quotedTarget . '.';
        $head = str_replace($quotedSource . '.', $qualifier, substr($ddl, 0, $pos));
        $bare = str_replace('``', '`', substr($quotedSource, 1, -1));
        if (preg_match('/^[A-Za-z0-9_$]+$/', $bare)) {
            // unquoted qualifier as typed by the user (CREATE TRIGGER src.t … ON src.books)
            $head = (string) preg_replace('/(?<![\w`$.])' . preg_quote($bare, '/') . '\./', $qualifier, $head);
        }
        return $head . substr($ddl, $pos);
    }

    /**
     * SHOW CREATE VIEW names the selected database only before stored functions and sequences. Elsewhere the
     * same name is a table or alias.
     */
    public static function retargetView(string $ddl, string $quotedSource, string $quotedTarget): string
    {
        $source = preg_quote($quotedSource, '/') . '\.';
        return (string) preg_replace_callback(
            "/'(?:[^'\\\\]|''|\\\\.)*'|(?<=nextval\(|lastval\()$source|$source(?=`(?:[^`]|``)+`\()/is",
            static fn(array $m): string => $m[0][0] === "'" ? $m[0] : ($quotedTarget === '' ? '' : $quotedTarget . '.'),
            $ddl,
        );
    }

    // ------------------------------------------------------------------ objects

    /** Not kept: a reference back to the driver would delay closing the connection until garbage collection. */
    private function catalog(): MySqlCatalog
    {
        return new MySqlCatalog($this);
    }

    public function listTables(): array
    {
        return $this->catalog()->listTables();
    }

    public function indexCatalog(): array
    {
        return $this->catalog()->indexCatalog();
    }

    public function indexUsage(): array
    {
        return $this->catalog()->indexUsage();
    }

    public function listRoutines(): array
    {
        return $this->catalog()->listRoutines();
    }

    public function listTriggers(): array
    {
        return $this->catalog()->listTriggers();
    }

    public function listEvents(): array
    {
        return $this->catalog()->listEvents();
    }

    public function tableInfo(string $table): array
    {
        return $this->catalog()->tableInfo($table);
    }

    public function createStatement(string $name, string $type = 'table'): string
    {
        return $this->catalog()->createStatement($name, $type);
    }

    /**
     * information_schema.EVENTS.INTERVAL_VALUE of a compound unit in its usual notation. Early
     * MySQL 8.0 releases (e.g. 8.0.11) report the value in the smallest unit ("90" for
     * EVERY '1:30' HOUR_MINUTE); newer servers already report '1:30' (quotes are stripped).
     */
    public static function eventIntervalValue(string $value, string $field): string
    {
        $value = trim($value, "'");
        $field = strtoupper($field);
        if (!ctype_digit($value)) {
            return $value;
        }
        $n = (int) $value;
        switch ($field) {
            case 'YEAR_MONTH':
                return intdiv($n, 12) . '-' . ($n % 12);
            case 'DAY_HOUR':
                return intdiv($n, 24) . ' ' . ($n % 24);
            case 'DAY_MINUTE':
                return intdiv($n, 1440) . ' ' . intdiv($n % 1440, 60) . ':' . ($n % 60);
            case 'DAY_SECOND':
                return intdiv($n, 86400) . ' ' . intdiv($n % 86400, 3600) . ':' . intdiv($n % 3600, 60) . ':' . ($n % 60);
            case 'HOUR_MINUTE':
                return intdiv($n, 60) . ':' . ($n % 60);
            case 'HOUR_SECOND':
                return intdiv($n, 3600) . ':' . intdiv($n % 3600, 60) . ':' . ($n % 60);
            case 'MINUTE_SECOND':
                return intdiv($n, 60) . ':' . ($n % 60);
        }
        return $value;
    }

    // ------------------------------------------------------------------ browse / edit

    protected function estimateBrowseTotal(string $table): ?int
    {
        $r = $this->fetchOne(
            'SELECT ENGINE AS engine, TABLE_ROWS AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [$this->requireDb(), $table],
        );
        if ($r && strcasecmp((string) $r['engine'], 'InnoDB') === 0 && (int) $r['n'] > self::ESTIMATE_THRESHOLD) {
            return (int) $r['n'];
        }
        return null;
    }

    public function castToText(string $quotedColumn, array $col): ?string
    {
        $t = strtolower((string) ($col['type'] ?? ''));
        if (preg_match('/blob|binary|geometry|point|polygon|linestring|bit/', $t)) {
            return null;
        }
        return 'CAST(' . $quotedColumn . ' AS CHAR)';
    }

    /** Display literal: MySQL treats backslash as an escape character (unless NO_BACKSLASH_ESCAPES). */
    protected function displayStringLiteral(string $s): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "''"], $s) . "'";
    }

    /** BIT columns are shown as numbers, but the server takes a string as bytes: '5' would be stored as 53. */
    public function cellValues(string $table, array $cells): array
    {
        foreach (array_intersect($this->bitColumns($table), array_map('strval', array_keys($cells))) as $column) {
            if ($cells[$column] !== null) {
                $cells[$column] = self::bitNumber($cells[$column], $column);
            }
        }
        return $cells;
    }

    /** @return string[] kept apart from cachedTableInfo(), which every insert forgets */
    private function bitColumns(string $table): array
    {
        $key = $this->requireDb() . "\0" . $table;
        if (!isset($this->bitColumns[$key])) {
            $this->bitColumns[$key] = array_column($this->fetchAll(
                "SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND DATA_TYPE = 'bit'",
                [$this->requireDb(), $table],
            ), 'name');
        }
        return $this->bitColumns[$key];
    }

    /** @param mixed $value */
    private static function bitNumber($value, string $column): int
    {
        if (is_int($value) || is_bool($value)) {
            return (int) $value;
        }
        $text = is_scalar($value) ? trim((string) $value) : '';
        if (preg_match('/^-\d+$/', $text) && (string) (int) $text === $text) {
            return (int) $text; // how a BIT(64) above the range of int is shown
        }
        $digits = str_pad(ltrim($text, '0'), 20, '0', STR_PAD_LEFT);
        if ($text === '' || !ctype_digit($text) || strlen($digits) > 20 || strcmp($digits, '18446744073709551615') > 0) {
            throw new ApiException('Invalid value for column ' . $column . ' (BIT: a whole number is expected)', 'bad_request', 400);
        }
        if (strcmp($digits, '09223372036854775807') <= 0) {
            return (int) $digits;
        }
        // BIT(64) above the range of int: the negative number with the same bits, i.e. minus 2^64, in steps that don't overflow
        return ((int) substr($digits, 0, 11) - 18446744072) * 1000000000 + ((int) substr($digits, 11) - 1709551616);
    }

    protected function singleRowSuffix(string $verb): string
    {
        return ' LIMIT 1';
    }

    public function updateRow(string $table, array $key, array $values): int
    {
        $this->assertSingleRow($table, $key);
        return parent::updateRow($table, $key, $values);
    }

    public function deleteRows(string $table, array $keys): int
    {
        foreach ($keys as $key) {
            if (is_array($key)) {
                $this->assertSingleRow($table, $key);
            }
        }
        return parent::deleteRows($table, $keys);
    }

    /** LIMIT 1 hides an ambiguous key from the caller's check; without it a MyISAM table could not be rolled back. */
    private function assertSingleRow(string $table, array $key): void
    {
        $params = [];
        $where = $this->keyWhere($this->cellValues($table, $key), $params);
        $matches = $this->fetchValue('SELECT COUNT(*) FROM (SELECT 1 FROM ' . $this->quoteTable($table) . $where . ' LIMIT 2) AS matches', $params);
        if ((int) $matches > 1) {
            throw new ApiException('Row key matches more than one row; nothing was changed', 'bad_request', 400);
        }
    }

    protected function emptyInsertSql(string $quotedTable): string
    {
        return 'INSERT INTO ' . $quotedTable . ' () VALUES ()';
    }

    public function normalizeValue($value, ?string $type = null)
    {
        // BIT columns arrive as raw bytes; show as a number
        if (is_string($value) && $type !== null && ($type === 'bit' || $type === 'BIT') && strlen($value) <= 8) {
            $n = 0;
            for ($i = 0, $l = strlen($value); $i < $l; $i++) {
                $n = ($n << 8) | ord($value[$i]);
            }
            return parent::normalizeValue($n);
        }
        return parent::normalizeValue($value, $type);
    }

    // ------------------------------------------------------------------ query

    protected function beforeQuery(): void
    {
        // stream big result sets instead of buffering them in PHP memory
        $this->pdo()->setAttribute((int) PdoAttr::mysql('ATTR_USE_BUFFERED_QUERY'), false);
        $this->unbuffered = true;
    }

    protected function afterQuery(): void
    {
        if ($this->unbuffered) {
            $this->pdo()->setAttribute((int) PdoAttr::mysql('ATTR_USE_BUFFERED_QUERY'), true);
            $this->unbuffered = false;
        }
    }

    /**
     * pdo_mysql (PHP 8, native prepared statements) keeps the previous columnCount() for the trailing OK
     * packet of a CALL while getColumnMeta() returns false: such a rowset is not a result set.
     */
    protected function isGhostRowset(PDOStatement $stmt): bool
    {
        return $stmt->getColumnMeta(0) === false;
    }

    /**
     * Unread rows of an unbuffered rowset put the connection out of sync when a further rowset follows.
     * Plain queries have none, so their remaining rows are not fetched one by one.
     */
    protected function mustDrainRowset(string $sql): bool
    {
        return !preg_match('/^(?:\s|\(|#[^\n]*(?:\n|$)|--\s[^\n]*(?:\n|$)|\/\*(?!M?!).*?\*\/)*+(?:SELECT|WITH|TABLE|VALUES|SHOW|EXPLAIN|DESCRIBE|DESC)\b/is', $sql);
    }

    public function executeRaw(string $sql): PDOStatement
    {
        // MySQL cannot prepare SHOW WARNINGS or SHOW ERRORS, and the attempt would replace what they show.
        if (!preg_match('/^\s*SHOW\s+(?:COUNT\s*\(\s*\*\s*\)\s+)?(?:WARNINGS|ERRORS)\b/i', $sql)) {
            try {
                return parent::executeRaw($sql);
            } catch (\PDOException $e) {
                // 1295: "This command is not supported in the prepared statement protocol yet"
                if ((int) ($e->errorInfo[1] ?? 0) !== 1295) {
                    throw $e;
                }
            }
        }
        $pdo = $this->pdo();
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
        try {
            return parent::executeRaw($sql);
        } finally {
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        }
    }

    protected function metaType(array $meta): ?string
    {
        // pdo_mysql native_type: LONG, VAR_STRING, BLOB (also for TEXT!), NEWDECIMAL …
        $t = isset($meta['native_type']) ? strtolower((string) $meta['native_type']) : null;
        // TEXT and BLOB share these types (MEDIUM_BLOB: also text expressions): report "lob" so normalizeValue decides by UTF-8 validity
        return in_array($t, ['blob', 'tiny_blob', 'medium_blob', 'long_blob'], true) ? 'lob' : $t;
    }

    public function readsCurrentTable(string $table): bool
    {
        $isCurrent = $this->fetchValue(
            'SELECT IF(@@lower_case_table_names = 0, CAST(DATABASE() AS BINARY) = CAST(? AS BINARY), LOWER(DATABASE()) = LOWER(?))',
            [$this->database, $this->database],
        );
        return $isCurrent && strncmp((string) ($this->fetchOne('SHOW CREATE TABLE ' . $this->quoteIdentifier($table))['Create Table'] ?? ''), 'CREATE TEMPORARY', 16) !== 0;
    }

    /**
     * The FORMAT leaves no room for an ANALYZE in $sql, which would run the statement. The transaction undoes
     * what functions change: MariaDB calls those in a derived table already for the plan. It cannot be
     * read-only for UPDATE and the like, as even their EXPLAIN is refused then.
     */
    public function explain(string $sql): array
    {
        return $this->explainAs('TRADITIONAL', $sql);
    }

    private function explainAs(string $format, string $sql): array
    {
        $mayWrite = preg_match('/^[\s(]*(?:SELECT|TABLE|VALUES)\b/i', $sql) !== 1
            && preg_match('/\b(?:INSERT|REPLACE|UPDATE|DELETE)\b/i', $sql) === 1;
        return $this->queryAndUndo('EXPLAIN FORMAT=' . $format . ' ' . $sql, 'START TRANSACTION' . ($mayWrite ? '' : ' READ ONLY'));
    }

    /** EXPLAIN with FORMAT=JSON / TREE (MySQL 8) / ANALYZE. JSON on MariaDB: EXPLAIN FORMAT=JSON works too. */
    public function explainFormat(string $sql, string $format = 'traditional'): array
    {
        switch (strtolower($format)) {
            case 'json':
                return $this->explainAs('JSON', $sql);
            case 'tree':
                if (!$this->since('8.0.16', null)) {
                    throw $this->mariaDb ? $this->unsupported('EXPLAIN FORMAT=TREE') : $this->needsVersion('EXPLAIN FORMAT=TREE', 'MySQL 8.0.16');
                }
                return $this->explainAs('TREE', $sql);
            case 'analyze':
                if (!$this->since('8.0.18', '10.1.0')) {
                    throw $this->needsVersion('EXPLAIN ANALYZE', 'MySQL 8.0.18');
                }
                return $this->queryAndUndo(($this->mariaDb ? 'ANALYZE ' : 'EXPLAIN ANALYZE ') . $sql, 'START TRANSACTION READ ONLY'); // runs $sql
        }
        return $this->explain($sql);
    }

    // ------------------------------------------------------------------ DDL

    public function buildCreateTable(array $definition): array
    {
        return (new MySqlTableDdl($this))->buildCreateTable($definition);
    }

    public function buildAlterTable(string $table, array $spec): array
    {
        return (new MySqlTableDdl($this))->buildAlterTable($table, $spec);
    }

    public function renameTable(string $table, string $newName): void
    {
        $this->exec('RENAME TABLE ' . $this->quoteTable($table) . ' TO ' . $this->quoteTable($newName));
        $this->forgetTableInfo();
    }

    /** RENAME TABLE keeps everything, also the foreign keys of other tables pointing here. */
    public function moveTable(string $table, string $target): void
    {
        if ($this->cachedTableInfo($table)['type'] === 'view') {
            throw $this->unsupported('Moving views');
        }
        try {
            $this->exec('RENAME TABLE ' . $this->quoteTable($table) . ' TO ' . $this->quoteIdentifier($target) . '.' . $this->quoteIdentifier($table));
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1435) { // ER_TRG_IN_WRONG_SCHEMA
                throw $e;
            }
            throw new ApiException('The table has triggers. The server cannot move them to another database; drop them first and create them again after the move.', 'bad_request', 409, null, $e);
        }
        $this->forgetTableInfo();
    }

    public function copyTable(string $table, string $newName, bool $withData, ?string $targetDb = null): void
    {
        $dstDb = ($targetDb !== null && $targetDb !== '') ? $targetDb : $this->requireDb();
        $dst = $this->quoteIdentifier($dstDb) . '.' . $this->quoteIdentifier($newName);
        $info = $this->cachedTableInfo($table);
        if ($info['type'] === 'view') {
            throw $this->unsupported('Copying views');
        }
        $this->withSqlMode(self::COPY_SQL_MODE, function () use ($table, $dst, $info, $withData): void {
            $this->exec('CREATE TABLE ' . $dst . ' LIKE ' . $this->quoteTable($table));
            try {
                $this->addForeignKeys($dst, $table, $info['foreign_keys']);
                if ($withData) {
                    $this->copyRows($table, $dst, $info['columns']);
                }
            } catch (\Throwable $e) {
                try {
                    $this->exec('DROP TABLE ' . $dst);
                } catch (\PDOException $ignored) {
                }
                throw $e;
            }
        });
    }

    /** CREATE TABLE … LIKE leaves them out. Unnamed, because a name may exist only once per database. */
    private function addForeignKeys(string $copy, string $table, array $foreignKeys): void
    {
        if ($foreignKeys === []) {
            return;
        }
        $ddl = new MySqlTableDdl($this);
        $clauses = array_map(function (array $fk) use ($ddl, $copy, $table): string {
            $isSelf = $fk['ref_table'] === $table && $fk['ref_schema'] === $this->database;
            return 'ADD ' . $ddl->foreignKeyBody($fk, $isSelf ? $copy : null);
        }, $foreignKeys);
        $this->exec('ALTER TABLE ' . $copy . ' ' . implode(', ', $clauses));
    }

    private function copyRows(string $table, string $copy, array $columns): void
    {
        $writable = array_filter($columns, static fn(array $c): bool => $c['generated'] === null);
        if ($writable === []) {
            return;
        }
        $list = $this->columnList(array_column($writable, 'name'));
        $checks = (int) $this->fetchValue('SELECT @@SESSION.foreign_key_checks');
        $this->exec('SET SESSION foreign_key_checks = 0'); // a row may point to a later one of the same table
        try {
            $this->exec('INSERT INTO ' . $copy . ' (' . $list . ') SELECT ' . $list . ' FROM ' . $this->quoteTable($table));
        } finally {
            $this->exec('SET SESSION foreign_key_checks = ' . $checks);
        }
    }

    /** The server refuses to truncate a referenced table, even when the tables pointing to it are emptied as well. */
    public function truncateTables(array $tables): void
    {
        // these the server refuses, before anything else is emptied
        parent::truncateTables(array_filter($tables, fn(string $table): bool => $this->isReferencedFromOutside($table, $tables)));
        $checks = (int) $this->fetchValue('SELECT @@SESSION.foreign_key_checks');
        $this->exec('SET SESSION foreign_key_checks = 0');
        try {
            parent::truncateTables($tables);
        } finally {
            $this->exec('SET SESSION foreign_key_checks = ' . $checks);
        }
    }

    /** @param string[] $tables */
    private function isReferencedFromOutside(string $table, array $tables): bool
    {
        foreach ($this->tableInfo($table)['referenced_by'] as $fk) {
            if ($fk['schema'] !== $this->database || !in_array($fk['table'], $tables, true)) {
                return true;
            }
        }
        return false;
    }

    public function maintenance(array $tables, string $op): array
    {
        $op = strtoupper($op);
        if (!in_array($op, ['OPTIMIZE', 'ANALYZE', 'CHECK', 'REPAIR'], true)) {
            throw $this->unsupported('Maintenance operation ' . strtolower($op));
        }
        if (!$tables) {
            throw new ApiException('No tables given', 'bad_request', 400);
        }
        $q = [];
        foreach ($tables as $t) {
            $q[] = $this->quoteTable((string) $t);
        }
        $stmt = $this->executeRaw($op . ' TABLE ' . implode(', ', $q));
        $columns = [];
        for ($i = 0, $n = $stmt->columnCount(); $i < $n; $i++) {
            $m = $stmt->getColumnMeta($i);
            $columns[] = $m['name'] ?? ('col' . $i);
        }
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        return ['columns' => $columns, 'rows' => $rows];
    }

    // ------------------------------------------------------------------ server

    private function nameValueList(string $sql): array
    {
        $out = [];
        foreach ($this->executeRaw($sql)->fetchAll(PDO::FETCH_NUM) as $r) {
            $out[] = ['name' => $r[0], 'value' => $r[1]];
        }
        return $out;
    }

    public function variables(?string $filter = null): array
    {
        return $this->filterNameValue($this->nameValueList('SHOW GLOBAL VARIABLES'), $filter);
    }

    public function status(): array
    {
        return $this->nameValueList('SHOW GLOBAL STATUS');
    }

    public function processes(): array
    {
        $stmt = $this->executeRaw('SHOW FULL PROCESSLIST');
        $columns = [];
        for ($i = 0, $n = $stmt->columnCount(); $i < $n; $i++) {
            $m = $stmt->getColumnMeta($i);
            $name = (string) ($m['name'] ?? ('col' . $i));
            $columns[] = strtolower($name) === 'id' ? 'id' : $name;
        }
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $r) {
            foreach ($r as $i => $v) {
                $r[$i] = $this->normalizeValue($v);
            }
            $rows[] = $r;
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    public function kill(string $id): void
    {
        if (!ctype_digit($id)) {
            throw new ApiException('Invalid process id', 'bad_request', 400);
        }
        $this->exec('KILL ' . $id);
    }

    public function backendId(): ?string
    {
        return (string) $this->fetchValue('SELECT CONNECTION_ID()');
    }

    /** KILL QUERY: aborts only the running statement; the target connection stays open. */
    public function cancelBackend(string $id): bool
    {
        if (!ctype_digit($id)) {
            return false;
        }
        try {
            $this->exec('KILL QUERY ' . $id);
            return true;
        } catch (\PDOException $e) {
            return false; // 1094 unknown thread id, 1095 not your thread …
        }
    }

    private function account(string $user, ?string $host): string
    {
        return $this->quoteLiteral($user) . '@' . $this->quoteLiteral($host === null || $host === '' ? '%' : $host);
    }

    public function users(): array
    {
        try {
            $rows = $this->executeRaw('SELECT * FROM mysql.user')->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1142) { // ER_TABLEACCESS_DENIED_ERROR: an ordinary account
                throw new ApiException('This account may not read the list of users', 'forbidden', 403, null, $e);
            }
            throw $e;
        }
        $locked = $this->mariaDb ? $this->mariaDbAccountLocks() : [];
        $grantedRoles = $this->mariaDb ? [] : $this->mySqlGrantedRoles();
        $out = [];
        foreach ($rows as $r) {
            $r = array_change_key_case($r, CASE_LOWER);
            $isRole = isset($r['is_role'])
                ? strtoupper((string) $r['is_role']) === 'Y'
                : isset($grantedRoles[$r['user'] . '@' . $r['host']])
                    || (strtoupper((string) ($r['account_locked'] ?? 'N')) === 'Y' && (string) ($r['authentication_string'] ?? 'x') === '');
            $privs = 0;
            $total = 0;
            foreach ($r as $k => $v) {
                if (substr($k, -5) === '_priv') {
                    $total++;
                    if (strtoupper((string) $v) === 'Y') {
                        $privs++;
                    }
                }
            }
            $out[] = [
                'user' => $r['user'],
                'host' => $isRole && $this->mariaDb ? null : $r['host'],
                'is_role' => $isRole,
                'plugin' => $r['plugin'] ?? null,
                'account_locked' => isset($r['account_locked']) ? strtoupper((string) $r['account_locked']) === 'Y' : ($locked[$r['user'] . '@' . $r['host']] ?? null),
                'password_expired' => isset($r['password_expired']) ? strtoupper((string) $r['password_expired']) === 'Y' : null,
                'global_privileges' => $total > 0 ? ($privs === $total ? 'ALL' : ($privs === 0 ? 'USAGE' : $privs . '/' . $total)) : null,
            ];
        }
        usort($out, function ($a, $b) {
            return strcmp($a['user'] . '@' . $a['host'], $b['user'] . '@' . $b['host']);
        });
        return $out;
    }

    /** MariaDB 10.4+ keeps the lock state only in the mysql.global_priv JSON. @return array<string,bool> keyed by user@host */
    private function mariaDbAccountLocks(): array
    {
        $locked = [];
        try {
            foreach ($this->executeRaw("SELECT User AS u, Host AS h, JSON_VALUE(Priv, '$.account_locked') AS l FROM mysql.global_priv")->fetchAll(PDO::FETCH_ASSOC) as $l) {
                $locked[$l['u'] . '@' . $l['h']] = $l['l'] === 'true' || $l['l'] === '1';
            }
        } catch (\PDOException $e) {
        }
        return $locked;
    }

    /** MySQL 8 roles are ordinary (locked) accounts; those granted to someone are roles. @return array<string,bool> keyed by user@host */
    private function mySqlGrantedRoles(): array
    {
        $roles = [];
        try {
            foreach ($this->executeRaw('SELECT DISTINCT FROM_USER AS u, FROM_HOST AS h FROM mysql.role_edges')->fetchAll(PDO::FETCH_ASSOC) as $e) {
                $roles[$e['u'] . '@' . $e['h']] = true;
            }
        } catch (\PDOException $e) {
        }
        return $roles;
    }

    /** @return string[] grants of the current account, including those of its active roles */
    public function ownGrants(): array
    {
        $using = '';
        if (!$this->mariaDb && version_compare($this->numericVersion(), '8.0.0', '>=')) { // MariaDB lists them anyway
            $roles = (string) $this->fetchValue('SELECT CURRENT_ROLE()');
            $using = $roles === '' || $roles === 'NONE' ? '' : ' FOR CURRENT_USER() USING ' . $roles;
        }
        return array_map('strval', $this->executeRaw('SHOW GRANTS' . $using)->fetchAll(PDO::FETCH_COLUMN));
    }

    public function userGrants(string $user, ?string $host): array
    {
        $out = [];
        foreach ($this->executeRaw('SHOW GRANTS FOR ' . $this->account($user, $host))->fetchAll(PDO::FETCH_NUM) as $r) {
            $out[] = (string) $r[0];
        }
        return $out;
    }

    /**
     * Create or update a user. For existing users a non-empty $grants list REPLACES the current
     * privileges (REVOKE ALL first), except for the account we are logged in as (grants are then
     * only added, to avoid locking ourselves out). Empty $grants leaves privileges untouched.
     */
    public function saveUser(string $user, ?string $host, ?string $password, array $grants, bool $isNew): void
    {
        $acct = $this->account($user, $host);
        $clean = [];
        foreach ($grants as $g) {
            $g = rtrim(trim((string) $g), "; \t\n\r");
            if ($g === '') {
                continue;
            }
            if (!preg_match('/^GRANT\s/i', $g)) {
                throw new ApiException('Only GRANT statements are allowed: ' . $g, 'bad_request', 400);
            }
            $clean[] = $g;
        }
        if ($isNew) {
            $sql = 'CREATE USER ' . $acct;
            if ($password !== null && $password !== '') {
                $sql .= ' IDENTIFIED BY ' . $this->quoteLiteral($password);
            }
            $this->exec($sql);
        } else {
            if ($password !== null && $password !== '') {
                try {
                    $this->exec('ALTER USER ' . $acct . ' IDENTIFIED BY ' . $this->quoteLiteral($password));
                } catch (\PDOException $e) {
                    $this->exec('SET PASSWORD FOR ' . $acct . ' = PASSWORD(' . $this->quoteLiteral($password) . ')');
                }
            }
            if ($clean && !$this->isCurrentAccount($user, $host)) {
                $this->exec('REVOKE ALL PRIVILEGES, GRANT OPTION FROM ' . $acct);
            }
        }
        try {
            foreach ($clean as $g) {
                $this->exec($g);
            }
        } catch (\PDOException $e) {
            if ($isNew) { // no half-made account: it could log in, perhaps without a password
                $this->exec('DROP USER ' . $acct);
            }
            throw $e;
        }
    }

    private function isCurrentAccount(string $user, ?string $host): bool
    {
        $cur = (string) $this->fetchValue('SELECT CURRENT_USER()');
        $pos = strrpos($cur, '@');
        $cu = $pos === false ? $cur : substr($cur, 0, $pos);
        $ch = $pos === false ? '%' : substr($cur, $pos + 1);
        return $cu === $user && $ch === ($host === null || $host === '' ? '%' : $host);
    }

    public function dropUser(string $user, ?string $host): void
    {
        $this->exec('DROP USER ' . $this->account($user, $host));
    }

    public function collations(): array
    {
        $out = [];
        foreach ($this->fetchAll('SELECT COLLATION_NAME AS name, CHARACTER_SET_NAME AS charset, IS_DEFAULT AS dflt FROM information_schema.COLLATIONS ORDER BY COLLATION_NAME') as $r) {
            if ($r['charset'] === null) {
                continue;
            }
            $out[$r['name']] = ['name' => $r['name'], 'charset' => $r['charset'], 'default' => strtoupper((string) $r['dflt']) === 'YES'];
        }
        if ($this->mariaDb) {
            // MariaDB 10.10+: UCA-14 collations shared by several charsets
            try {
                foreach ($this->fetchAll('SELECT FULL_COLLATION_NAME AS name, CHARACTER_SET_NAME AS charset, IS_DEFAULT AS dflt FROM information_schema.COLLATION_CHARACTER_SET_APPLICABILITY') as $r) {
                    if (!isset($out[$r['name']])) {
                        $out[$r['name']] = ['name' => $r['name'], 'charset' => $r['charset'], 'default' => strtoupper((string) $r['dflt']) === 'YES'];
                    } elseif (strtoupper((string) $r['dflt']) === 'YES') {
                        $out[$r['name']]['default'] = true;
                    }
                }
            } catch (\PDOException $e) {
            }
        }
        ksort($out);
        return array_values($out);
    }

    public function charsets(): array
    {
        return $this->fetchAll('SELECT CHARACTER_SET_NAME AS name, DESCRIPTION AS description, DEFAULT_COLLATE_NAME AS default_collation FROM information_schema.CHARACTER_SETS ORDER BY CHARACTER_SET_NAME');
    }

    public function engines(): array
    {
        $out = [];
        foreach ($this->executeRaw('SHOW ENGINES')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['name' => $r['Engine'], 'support' => $r['Support'], 'comment' => $r['Comment']];
        }
        return $out;
    }

    public function dataTypes(): array
    {
        $string = ['CHAR', 'VARCHAR', 'TINYTEXT', 'TEXT', 'MEDIUMTEXT', 'LONGTEXT', 'BINARY', 'VARBINARY',
            'TINYBLOB', 'BLOB', 'MEDIUMBLOB', 'LONGBLOB', 'ENUM', 'SET'];
        $other = ['JSON'];
        if ($this->mariaDb) {
            $v = $this->numericVersion();
            if (version_compare($v, '10.5.0', '>=')) {
                $other[] = 'INET6';
            }
            if (version_compare($v, '10.7.0', '>=')) {
                $other[] = 'UUID';
            }
            if (version_compare($v, '10.10.0', '>=')) {
                $other[] = 'INET4';
            }
        }
        return [
            'Numeric' => ['TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', 'BIGINT', 'DECIMAL', 'FLOAT', 'DOUBLE', 'BIT', 'BOOLEAN'],
            'Date and time' => ['DATE', 'DATETIME', 'TIMESTAMP', 'TIME', 'YEAR'],
            'String' => $string,
            'Spatial' => ['GEOMETRY', 'POINT', 'LINESTRING', 'POLYGON', 'MULTIPOINT', 'MULTILINESTRING', 'MULTIPOLYGON', 'GEOMETRYCOLLECTION'],
            'Other' => $other,
        ];
    }

    public function completionWords(): array
    {
        return $this->mergeWords(parent::completionWords(), [
            'SHOW', 'DATABASES', 'TABLES', 'COLUMNS', 'PROCESSLIST', 'VARIABLES', 'STATUS', 'GRANTS', 'USE',
            'DESCRIBE', 'DESC', 'ENGINE', 'CHARSET', 'CHARACTER', 'COLLATE', 'AUTO_INCREMENT', 'UNSIGNED',
            'ZEROFILL', 'COMMENT', 'AFTER', 'FIRST', 'MODIFY', 'CHANGE', 'REPLACE', 'IGNORE', 'DUPLICATE',
            'LOW_PRIORITY', 'HIGH_PRIORITY', 'DELAYED', 'STRAIGHT_JOIN', 'SQL_CALC_FOUND_ROWS', 'FORCE',
            'LOCK', 'UNLOCK', 'TABLES', 'PROCEDURE', 'FUNCTION', 'EVENT', 'SCHEDULE', 'EVERY', 'DEFINER',
            'DELIMITER', 'CALL', 'DECLARE', 'HANDLER', 'CURSOR', 'LOOP', 'WHILE', 'REPEAT', 'LEAVE',
            'ITERATE', 'RETURNS', 'RETURN', 'DETERMINISTIC', 'OPTIMIZE', 'ANALYZE', 'CHECK', 'REPAIR',
            'FULLTEXT', 'SPATIAL', 'MATCH', 'AGAINST', 'REGEXP', 'RLIKE', 'XOR', 'DIV', 'MOD', 'INTERVAL',
            'KILL', 'FLUSH', 'PRIVILEGES', 'IDENTIFIED', 'USER', 'ROLE', 'GENERATED', 'ALWAYS', 'VIRTUAL',
            'STORED', 'TEMPORARY', 'DATABASE', 'SCHEMA', 'PARTITION', 'ROLLUP',
        ], [
            'CONCAT', 'CONCAT_WS', 'GROUP_CONCAT', 'IFNULL', 'IF', 'NOW', 'CURDATE', 'CURTIME', 'SYSDATE',
            'UNIX_TIMESTAMP', 'FROM_UNIXTIME', 'DATE_FORMAT', 'STR_TO_DATE', 'DATE_ADD', 'DATE_SUB',
            'DATEDIFF', 'TIMESTAMPDIFF', 'TIMESTAMPADD', 'YEAR', 'MONTH', 'DAY', 'HOUR', 'MINUTE', 'SECOND',
            'WEEK', 'WEEKDAY', 'DAYOFWEEK', 'DAYNAME', 'MONTHNAME', 'LAST_DAY', 'EXTRACT', 'CONVERT',
            'CONVERT_TZ', 'CHAR_LENGTH', 'LEFT', 'RIGHT', 'LPAD', 'RPAD', 'LOCATE', 'INSTR', 'SUBSTRING_INDEX',
            'REVERSE', 'REPEAT', 'FORMAT', 'HEX', 'UNHEX', 'MD5', 'SHA1', 'SHA2', 'UUID', 'RAND', 'MOD',
            'POW', 'POWER', 'SQRT', 'GREATEST', 'LEAST', 'FIND_IN_SET', 'FIELD', 'ELT', 'JSON_EXTRACT',
            'JSON_UNQUOTE', 'JSON_OBJECT', 'JSON_ARRAY', 'JSON_CONTAINS', 'JSON_SET', 'JSON_REMOVE',
            'JSON_KEYS', 'JSON_LENGTH', 'JSON_VALID', 'JSON_TABLE', 'JSON_ARRAYAGG', 'JSON_OBJECTAGG',
            'LAST_INSERT_ID', 'ROW_COUNT', 'FOUND_ROWS', 'DATABASE', 'USER', 'CURRENT_USER', 'VERSION',
            'CONNECTION_ID', 'INET_ATON', 'INET_NTOA', 'REGEXP_REPLACE', 'REGEXP_SUBSTR', 'REGEXP_LIKE',
            'BIT_LENGTH', 'OCT', 'BIN', 'TO_BASE64', 'FROM_BASE64', 'COMPRESS', 'UNCOMPRESS', 'SLEEP',
            'BENCHMARK', 'ANY_VALUE', 'NTILE', 'PERCENT_RANK', 'CUME_DIST', 'NTH_VALUE', 'ST_ASTEXT',
            'ST_GEOMFROMTEXT', 'ST_DISTANCE',
        ]);
    }
}
