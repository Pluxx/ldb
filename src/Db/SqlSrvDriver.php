<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;
use PDO;
use PDOStatement;

/**
 * Microsoft SQL Server driver via pdo_sqlsrv (preferred) or pdo_dblib (FreeTDS fallback). Officially
 * supported: SQL Server 2019 (15.x)+ (see ServerVersion); 2016/2017 work with reduced features.
 *
 * Schemas are supported (default: the user's default schema, usually dbo); metadata comes from
 * the sys.* catalog views. Paging uses OFFSET … FETCH which requires an ORDER BY.
 */
class SqlSrvDriver extends AbstractPdoDriver
{
    /** 'sqlsrv' or 'dblib' — the PDO driver actually used. */
    private string $pdoDriver = 'sqlsrv';

    /** SERVERPROPERTY('ProductVersion'), e.g. "15.0.4415.2" (cached per connection). */
    private ?string $productVersion = null;

    public static function id(): string
    {
        return 'sqlsrv';
    }

    public static function label(): string
    {
        return 'SQL Server';
    }

    public static function isAvailable(): bool
    {
        return extension_loaded('pdo_sqlsrv') || extension_loaded('pdo_dblib');
    }

    public static function defaultPort(): ?int
    {
        return 1433;
    }

    // ------------------------------------------------------------------ connection

    private static function usesSqlsrvExtension(array $params): bool
    {
        $o = isset($params['options']) && is_array($params['options']) ? $params['options'] : [];
        if (isset($o['pdo_driver']) && $o['pdo_driver'] === 'dblib' && extension_loaded('pdo_dblib')) {
            return false;
        }
        return extension_loaded('pdo_sqlsrv') || !extension_loaded('pdo_dblib');
    }

    private function dsnValue(string $v): string
    {
        if (preg_match('/[;{}\x00-\x1F\x7F]/', $v) === 1) {
            throw ApiException::badRequest('Invalid character in connection parameter');
        }
        return $v;
    }

    protected function buildDsn(array $params): string
    {
        $host = isset($params['host']) && $params['host'] !== '' ? $this->dsnValue((string) $params['host']) : 'localhost';
        $port = isset($params['port']) && $params['port'] !== '' && $params['port'] !== null ? (int) $params['port'] : 1433;
        $db = isset($params['database']) && $params['database'] !== '' ? $this->dsnValue((string) $params['database']) : null;
        $o = isset($params['options']) && is_array($params['options']) ? $params['options'] : [];
        if (self::usesSqlsrvExtension($params)) {
            $dsn = 'sqlsrv:Server=' . $host . ',' . $port;
            if ($db !== null) {
                $dsn .= ';Database=' . $db;
            }
            $trust = !array_key_exists('trust_server_certificate', $o) || !empty($o['trust_server_certificate']);
            $dsn .= ';TrustServerCertificate=' . ($trust ? '1' : '0');
            if (array_key_exists('encrypt', $o)) {
                $dsn .= ';Encrypt=' . (!empty($o['encrypt']) ? '1' : '0');
            }
            // With MARS a transaction cannot outlive the statement that started it (BEGIN TRAN; …; COMMIT).
            $dsn .= ';MultipleActiveResultSets=0';
            $dsn .= ';LoginTimeout=' . $this->connectTimeout();
            return $dsn;
        }
        // From TDS 7.3 on, FreeTDS formats date and time as "Jan  2 1970 12:00:00:AM" and drops time zones;
        // for 7.2 the server itself sends them as ISO text.
        $dsn = 'dblib:host=' . $host . ':' . $port . ';charset=UTF-8;version=7.2';
        if ($db !== null) {
            $dsn .= ';dbname=' . $db;
        }
        return $dsn;
    }

    /**
     * Overridden because the base class passes PDO::ATTR_TIMEOUT to the constructor, which
     * pdo_sqlsrv rejects ("unsupported attribute"); the login timeout is part of the DSN instead.
     */
    public function connect(array $params): void
    {
        $this->params = $params;
        $this->readOnly = !empty($params['read_only']);
        $this->productVersion = null;
        $this->pdoDriver = self::usesSqlsrvExtension($params) ? 'sqlsrv' : 'dblib';
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];
        if ($this->pdoDriver === 'sqlsrv') {
            if (defined('PDO::SQLSRV_ATTR_ENCODING')) {
                $options[constant('PDO::SQLSRV_ATTR_ENCODING')] = constant('PDO::SQLSRV_ENCODING_UTF8');
            }
            if (defined('PDO::SQLSRV_ATTR_FETCHES_NUMERIC_TYPE')) {
                $options[constant('PDO::SQLSRV_ATTR_FETCHES_NUMERIC_TYPE')] = true;
            }
        } else {
            $options[PDO::ATTR_TIMEOUT] = $this->connectTimeout();
            $stringify = PdoAttr::get('Dblib', 'ATTR_STRINGIFY_UNIQUEIDENTIFIER');
            if ($stringify !== null) {
                $options[$stringify] = true;
            }
        }
        $this->pdo = new PDO(
            $this->buildDsn($params),
            isset($params['user']) ? (string) $params['user'] : null,
            isset($params['password']) ? (string) $params['password'] : null,
            $options,
        );
        $this->afterConnect($params);
    }

    /**
     * The login as the server spells it: it also accepts "SA", "sa " and full-width letters for "sa".
     * @return array{account?:string,case_sensitive?:bool}
     */
    public function loginAccount(): array
    {
        $row = $this->fetchOne("SELECT SUSER_SNAME() AS login, CAST(SERVERPROPERTY('Collation') AS nvarchar(128)) AS collation") ?? [];
        $login = (string) ($row['login'] ?? '');
        if ($login === '') {
            return [];
        }
        return ['account' => $login, 'case_sensitive' => preg_match('/_(CS|BIN2?)(_|$)/', (string) $row['collation']) === 1];
    }

    protected function afterConnect(array $params): void
    {
        $pdo = $this->pdo();
        if ($this->pdoDriver === 'dblib') {
            // FreeTDS defaults differ from SSMS/ODBC; indexed views, computed columns etc. need these.
            // ANSI_NULL_DFLT_ON: columns created without NULL / NOT NULL are nullable, as with ODBC.
            $pdo->exec('SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_WARNINGS ON; SET ANSI_PADDING ON; '
                . 'SET CONCAT_NULL_YIELDS_NULL ON; SET ARITHABORT ON; SET ANSI_NULL_DFLT_ON ON; SET TEXTSIZE 2147483647');
        }
        if ($this->pdoDriver === 'sqlsrv' && defined('PDO::SQLSRV_ATTR_DIRECT_QUERY')) {
            // PDO::query()/exec() via SQLExecDirect: keeps #temp tables and SET options of SQL editor
            // statements in the session (prepared execution would scope them to sp_prepexec) and is
            // required for SET SHOWPLAN_TEXT.
            $pdo->setAttribute(constant('PDO::SQLSRV_ATTR_DIRECT_QUERY'), true);
        }
        $t = $this->queryTimeout();
        if ($t > 0) {
            if ($this->pdoDriver === 'sqlsrv' && defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
                try {
                    $pdo->setAttribute(constant('PDO::SQLSRV_ATTR_QUERY_TIMEOUT'), $t);
                } catch (\Throwable $e) {
                }
            } else {
                $pdo->exec('SET LOCK_TIMEOUT ' . ($t * 1000));
            }
        }
        $row = $this->fetchOne('SELECT DB_NAME() AS db, SCHEMA_NAME() AS sch');
        $this->database = $row['db'] ?? null;
        $this->schema = !empty($row['sch']) ? (string) $row['sch'] : 'dbo';
        $this->forgetTableInfo();
    }

    public function select(?string $database, ?string $schema = null): void
    {
        if ($database !== null && $database !== '' && $database !== $this->database) {
            $this->pdo()->exec('USE ' . $this->quoteIdentifier($database));
            $this->database = $database;
        }
        if ($schema !== null && $schema !== '') {
            $this->schema = $schema;
        } else {
            $s = $this->fetchValue('SELECT SCHEMA_NAME()');
            $this->schema = $s ? (string) $s : 'dbo';
        }
        $this->forgetTableInfo();
    }

    public function schemaName(): string
    {
        return $this->schema !== null && $this->schema !== '' ? $this->schema : 'dbo';
    }

    public function quoteIdentifier(string $name): string
    {
        $this->assertIdentifier($name);
        return '[' . str_replace(']', ']]', $name) . ']';
    }

    public function quoteTable(string $table): string
    {
        return $this->quoteIdentifier($this->schemaName()) . '.' . $this->quoteIdentifier($table);
    }

    /** Unicode string literal N'…' (T-SQL has no backslash escapes). */
    public function nLiteral(string $value): string
    {
        return "N'" . str_replace("'", "''", $value) . "'";
    }

    // ------------------------------------------------------------------ server

    public function capabilities(): array
    {
        return [
            'schemas' => true,
            'users' => true,
            'processes' => true,
            'variables' => true,
            'status' => true,
            'engines' => false,
            'collations' => true,
            'charsets' => false,
            'routines' => true,
            'triggers' => true,
            'events' => false,
            'foreign_keys' => true,
            'alter_column' => true,
            'drop_column' => true,
            'rename_table' => true,
            'copy_table' => true,
            'unsigned' => false,
            'auto_increment' => true,
            'comments' => true,
            'maintenance' => true,
            'explain' => true,
            'create_database' => true,
            'kill' => true,
            'cancel' => true,
            'db_alter' => true,
            'db_copy' => false,
            'db_rename' => true,
            'monitor' => true,
            'index_usage' => true,
            // version dependent (SQL Server 2019 = 15.x is the supported minimum)
            'check_constraints' => true,
            'generated_columns' => true, // computed columns
            'rename_column' => true,      // sp_rename
            'roles' => true,
            'sequences' => true,
            'create_or_alter' => $this->versionAtLeast('13.0.4001'), // 2016 SP1
            'string_agg' => $this->versionAtLeast('14.0'),           // 2017
            'utf8_collations' => $this->versionAtLeast('15.0'),      // 2019
        ];
    }

    protected function rawServerVersion(): string
    {
        if ($this->productVersion === null) {
            $this->productVersion = (string) $this->fetchValue("SELECT CAST(SERVERPROPERTY('ProductVersion') AS nvarchar(128))");
        }
        return $this->productVersion;
    }

    public function serverInfo(): array
    {
        $r = $this->fetchOne(
            "SELECT CAST(SERVERPROPERTY('ProductVersion') AS nvarchar(128)) AS version,
                    CAST(SERVERPROPERTY('Edition') AS nvarchar(128)) AS edition,
                    @@VERSION AS full_version, SUSER_SNAME() AS usr,
                    CAST(SERVERPROPERTY('Collation') AS nvarchar(128)) AS collation",
        ) ?? [];
        $uptime = null;
        try {
            $uptime = $this->fetchValue('SELECT DATEDIFF(SECOND, sqlserver_start_time, SYSDATETIME()) FROM sys.dm_os_sys_info');
        } catch (\PDOException $e) {
            $uptime = null; // needs VIEW SERVER STATE
        }
        return [
            'name' => 'SQL Server',
            'version' => (string) ($r['version'] ?? ''),
            'version_comment' => trim((string) ($r['edition'] ?? '') . ' — ' . strtok((string) ($r['full_version'] ?? ''), "\n")),
            'host' => isset($this->params['host']) && $this->params['host'] !== '' ? (string) $this->params['host'] : 'localhost',
            'user' => (string) ($r['usr'] ?? ''),
            'charset' => $r['collation'] ?? null,
            'uptime' => $uptime === null ? null : (int) $uptime,
            // must be exactly the driver id: the frontend picks its driver profile (types, quoting) from it
            'driver' => self::id(),
            'pdo_extension' => 'pdo_' . $this->pdoDriver,
        ] + ServerVersion::support('sqlsrv', $this->simulatedVersion ?? (string) ($r['version'] ?? ''));
    }

    public function listDatabases(): array
    {
        $rows = $this->fetchAll(
            'SELECT d.name, d.collation_name AS collation, d.database_id
             FROM sys.databases d WHERE HAS_DBACCESS(d.name) = 1 ORDER BY d.name',
        );
        $sizes = [];
        try {
            foreach ($this->fetchAll('SELECT database_id, SUM(CAST(size AS bigint)) * 8192 AS size FROM sys.master_files GROUP BY database_id') as $s) {
                $sizes[(int) $s['database_id']] = (int) $s['size'];
            }
        } catch (\PDOException $e) {
            // no permission
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'name' => $r['name'],
                'collation' => $r['collation'],
                'tables' => null,
                'size' => $sizes[(int) $r['database_id']] ?? null,
            ];
        }
        return $out;
    }

    public function createDatabase(string $name, ?string $collation = null): void
    {
        $sql = 'CREATE DATABASE ' . $this->quoteIdentifier($name);
        if ($collation !== null && $collation !== '') {
            $sql .= ' COLLATE ' . $this->assertWord($collation, 'collation');
        }
        $this->exec($sql);
    }

    public function dropDatabase(string $name): void
    {
        if ($name === $this->database) {
            $this->exec('USE [master]');
            $this->database = 'master';
        }
        $this->exec('DROP DATABASE ' . $this->quoteIdentifier($name));
    }

    // ------------------------------------------------------------------ database settings

    public function databaseInfo(string $name): array
    {
        $row = $this->fetchOne(
            'SELECT d.name, d.collation_name AS collation, d.recovery_model_desc AS recovery_model,
                    d.compatibility_level, d.state_desc AS state, d.user_access_desc AS user_access,
                    d.is_read_only, CONVERT(varchar(19), d.create_date, 126) AS created, d.database_id
             FROM sys.databases d WHERE d.name = ?',
            [$name],
        );
        if ($row === null) {
            throw $this->notFound('Database ' . $name);
        }
        $size = null;
        try {
            $v = $this->fetchValue('SELECT SUM(CAST(size AS bigint)) * 8192 FROM sys.master_files WHERE database_id = ?', [(int) $row['database_id']]);
            $size = $v === null ? null : (int) $v;
        } catch (\PDOException $e) {
        }
        return [
            'driver' => 'sqlsrv',
            'name' => $name,
            'settings' => [
                'collation' => $row['collation'],
                'recovery_model' => $row['recovery_model'],
                'compatibility_level' => $row['compatibility_level'] === null ? null : (int) $row['compatibility_level'],
                'state' => $row['state'],
                'user_access' => $row['user_access'],
                'read_only' => (bool) $row['is_read_only'],
                'created' => $row['created'],
            ],
            'size' => $size,
            'other_connections' => $this->otherSessions($name),
        ];
    }

    /** Sessions (other than ours) using $name; null without VIEW SERVER STATE. */
    private function otherSessions(string $name): ?int
    {
        try {
            $v = $this->fetchValue('SELECT COUNT(*) FROM sys.dm_exec_sessions WHERE database_id = DB_ID(?) AND session_id <> @@SPID', [$name]);
            return $v === null ? null : (int) $v;
        } catch (\PDOException $e) {
            return null;
        }
    }

    public function buildAlterDatabase(string $name, array $changes): array
    {
        $collations = isset($changes['collation']) && $changes['collation'] !== '' ? array_column($this->collations(), 'name') : [];
        return $this->planAlterDatabase($name, $changes, $collations);
    }

    /**
     * Pure SQL generation: COLLATE (validated against sys.fn_helpcollations()) then MODIFY NAME.
     * @param string[] $collations
     * @return array{sql:string[],warnings:string[]}
     */
    public function planAlterDatabase(string $name, array $changes, array $collations): array
    {
        $values = new DatabaseChanges($changes, ['collation', 'rename']);
        $q = $this->quoteIdentifier($name);
        $sql = [];
        $coll = $values->string('collation');
        if ($coll !== null) {
            $this->assertWord($coll, 'collation');
            if (!in_array(strtolower($coll), array_map('strtolower', $collations), true)) {
                throw ApiException::badRequest('Unknown collation: ' . $coll);
            }
            $sql[] = 'ALTER DATABASE ' . $q . ' COLLATE ' . $coll;
        }
        $rename = $values->string('rename');
        if ($rename !== null && $rename !== $name) {
            if (mb_strlen($rename, 'UTF-8') > 128) {
                throw ApiException::badRequest('SQL Server database names are limited to 128 characters');
            }
            $sql[] = 'ALTER DATABASE ' . $q . ' MODIFY NAME = ' . $this->quoteIdentifier($rename);
        }
        return ['sql' => $sql, 'warnings' => $sql === [] ? [] : ['sqlsrv_exclusive']];
    }

    /**
     * Both COLLATE and MODIFY NAME need the database to be free of other sessions (otherwise
     * SQL Server fails with "could not be exclusively locked"). We refuse up front instead of
     * forcing SINGLE_USER WITH ROLLBACK IMMEDIATE, which would kill other users' work.
     */
    public function alterDatabase(string $name, array $changes): array
    {
        $plan = $this->buildAlterDatabase($name, $changes);
        if ($plan['sql'] === []) {
            return $plan;
        }
        if ($this->database !== 'master') {
            $this->exec('USE [master]');
            $this->database = 'master';
        }
        $others = $this->otherSessions($name);
        if ($others !== null && $others > 0) {
            throw new ApiException(
                'Database "' . $name . '" is used by ' . $others . ' other session(s). Changing its collation or name needs exclusive access: '
                . 'close those connections (Server → Processes) and try again.',
                'in_use',
                409,
            );
        }
        $this->runDatabaseStatements($plan['sql']);
        $this->forgetTableInfo();
        return $plan;
    }

    public function listSchemas(): array
    {
        $rows = $this->fetchAll(
            "SELECT name FROM sys.schemas
             WHERE schema_id < 16384 AND name NOT IN ('sys', 'INFORMATION_SCHEMA', 'guest')
             ORDER BY CASE WHEN name = 'dbo' THEN 0 ELSE 1 END, name",
        );
        return array_map(static function (array $r): string {
            return (string) $r['name'];
        }, $rows);
    }

    // ------------------------------------------------------------------ objects

    /** Not kept: a reference back to the driver would delay closing the connection until garbage collection. */
    private function catalog(): SqlSrvCatalog
    {
        return new SqlSrvCatalog($this);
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

    public function tableInfo(string $table): array
    {
        return $this->catalog()->tableInfo($table);
    }

    // ------------------------------------------------------------------ DDL

    private function ddl(): SqlSrvTableDdl
    {
        return new SqlSrvTableDdl($this, $this->catalog());
    }

    public function buildCreateTable(array $definition): array
    {
        return $this->ddl()->buildCreateTable($definition);
    }

    public function buildAlterTable(string $table, array $spec): array
    {
        return $this->ddl()->buildAlterTable($table, $spec);
    }

    public function createStatement(string $name, string $type = 'table'): string
    {
        return $this->ddl()->createStatement($name, $type);
    }

    public function renameTable(string $table, string $newName): void
    {
        // consume all results: sp_rename emits a caution message; dblib would otherwise mix it
        // into the next statement's result sets
        $stmt = $this->run('EXEC sp_rename ?, ?', [$this->quoteTable($table), $newName]);
        while ($stmt->nextRowset()) {
        }
        $stmt->closeCursor();
        $this->forgetTableInfo();
    }

    /** $targetDb: a schema of the current database, as for PostgreSQL. */
    public function copyTable(string $table, string $newName, bool $withData, ?string $targetDb = null): void
    {
        $columns = $this->tableInfo($table)['columns'];
        $schema = $targetDb !== null && $targetDb !== '' && $targetDb !== $this->database ? $this->existingSchema($targetDb) : $this->schemaName();
        $copy = $this->quoteIdentifier($schema) . '.' . $this->quoteIdentifier($newName);
        $statements = $this->ddl()->copyStatements($table, $schema, $newName);
        if ($withData) {
            $list = $this->columnList(array_column(array_filter($columns, static fn(array $c): bool => ColumnKind::isWritable('sqlsrv', $c)), 'name'));
            $insert = 'INSERT INTO ' . $copy . ' (' . $list . ') SELECT ' . $list . ' FROM ' . $this->quoteTable($table);
            if (in_array(true, array_column($columns, 'auto_increment'), true)) {
                // one batch, so that the setting cannot outlive a failed INSERT
                $insert = 'SET IDENTITY_INSERT ' . $copy . ' ON; ' . $insert . '; SET IDENTITY_INSERT ' . $copy . ' OFF';
            }
            if ($list !== '') {
                array_splice($statements, 1, 0, [$insert]);
            }
        }
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            foreach ($statements as $sql) {
                $this->exec($sql);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function existingSchema(string $name): string
    {
        if ($this->fetchValue('SELECT SCHEMA_ID(?)', [$name]) === null) {
            throw ApiException::unsupported('SQL Server cannot copy tables between databases here; pass a schema of the current database instead');
        }
        return $name;
    }

    public function copyOmissions(string $table): array
    {
        return array_merge(parent::copyOmissions($table), $this->catalog()->specialFeatures($this->catalog()->objectId($table)));
    }

    /** Keeps everything except permissions granted on the table itself: the server drops those. */
    public function moveTable(string $table, string $target): void
    {
        $this->exec('ALTER SCHEMA ' . $this->quoteIdentifier($target) . ' TRANSFER OBJECT::' . $this->quoteTable($table));
        $this->forgetTableInfo();
    }

    public function maintenance(array $tables, string $op): array
    {
        $op = strtolower($op);
        $map = [
            'analyze' => 'UPDATE STATISTICS %s',
            'optimize' => 'ALTER INDEX ALL ON %s REBUILD',
            'rebuild' => 'ALTER INDEX ALL ON %s REBUILD',
            'reorganize' => 'ALTER INDEX ALL ON %s REORGANIZE',
            'check' => 'DBCC CHECKTABLE (%s) WITH NO_INFOMSGS',
        ];
        if (!isset($map[$op])) {
            throw $this->unsupported('Maintenance operation ' . $op);
        }
        $rows = [];
        foreach ($tables as $t) {
            $target = $op === 'check' ? $this->nLiteral($this->quoteTable((string) $t)) : $this->quoteTable((string) $t);
            try {
                $this->exec(sprintf($map[$op], $target));
                $rows[] = [(string) $t, $op, 'status', 'OK'];
            } catch (\PDOException $e) {
                $rows[] = [(string) $t, $op, 'error', $e->getMessage()];
            }
        }
        return ['columns' => ['Table', 'Op', 'Msg_type', 'Msg_text'], 'rows' => $rows];
    }

    // ------------------------------------------------------------------ browse / editing hooks

    protected function limitClause(int $limit, int $offset): string
    {
        return ' OFFSET ' . $offset . ' ROWS FETCH NEXT ' . $limit . ' ROWS ONLY';
    }

    protected function buildPagedSelect(string $quotedTable, string $where, string $orderBy, int $limit, int $offset, array $info): string
    {
        if ($orderBy === '') {
            $pk = [];
            foreach ($info['indexes'] ?? [] as $ix) {
                if (!empty($ix['primary'])) {
                    $pk = $ix['columns'];
                }
            }
            $orderBy = ' ORDER BY ' . ($pk ? $this->columnList($pk) : '(SELECT NULL)');
        }
        return 'SELECT * FROM ' . $quotedTable . $where . $orderBy . $this->limitClause($limit, $offset);
    }

    /** Indexes contain the clustered key, which need not be the primary key: see PgSqlDriver. */
    protected function breaksTies(bool $isLarge): bool
    {
        return !$isLarge;
    }

    /** '[' starts a character class in T-SQL LIKE patterns. */
    protected function likeSpecialChars(): array
    {
        return [self::LIKE_ESCAPE, '%', '_', '['];
    }

    public function isTextType(string $type): bool
    {
        return (bool) preg_match('/^(n?varchar|n?char|n?text|sysname|uniqueidentifier)\b/i', trim($type));
    }

    public function isNumericType(string $type): bool
    {
        return (bool) preg_match('/^(tinyint|smallint|int|bigint|decimal|numeric|float|real|money|smallmoney|bit)\b/i', trim($type));
    }

    public function canCompareNumber(array $col, string $number): bool
    {
        return NumberRange::holds((string) $col['type'], $col['length'] ?? null, $number);
    }

    public function castToText(string $quotedColumn, array $col): ?string
    {
        if (preg_match('/^(binary|varbinary|image|timestamp|rowversion|geography|geometry|hierarchyid|sql_variant)\b/i', (string) ($col['type'] ?? ''))) {
            return null;
        }
        return 'CAST(' . $quotedColumn . ' AS nvarchar(max))';
    }

    protected function estimateBrowseTotal(string $table): ?int
    {
        $n = $this->fetchValue(
            'SELECT SUM(rows) FROM sys.partitions WHERE object_id = OBJECT_ID(?) AND index_id IN (0, 1)',
            [$this->quoteTable($table)],
        );
        return ($n !== null && (int) $n > 500000) ? (int) $n : null;
    }

    /** Display literal: N'' keeps non-ASCII text intact in NVARCHAR columns. */
    protected function displayStringLiteral(string $s): string
    {
        return preg_match('/[^\x00-\x7F]/', $s) ? 'N' . parent::displayStringLiteral($s) : parent::displayStringLiteral($s);
    }

    protected function displayBinaryLiteral(string $hex): string
    {
        return '0x' . $hex;
    }

    public function insertRow(string $table, array $values): array
    {
        $qt = $this->quoteTable($table);
        $info = $this->cachedTableInfo($table);
        $identity = null;
        foreach ($info['columns'] as $c) {
            if ($c['auto_increment']) {
                $identity = $c['name'];
            }
        }
        $explicitIdentity = $identity !== null && array_key_exists($identity, $values)
            && $values[$identity] !== null && $values[$identity] !== '';
        if ($identity !== null && !$explicitIdentity) {
            unset($values[$identity]);
        }
        [$sql, $params] = $this->buildInsertSql($table, $values);
        [$affected, $id] = $this->writeResult($sql, $params, $explicitIdentity ? 'SET IDENTITY_INSERT ' . $qt : null);
        $this->forgetTableInfo();
        return ['affected' => $affected, 'insert_id' => $explicitIdentity ? (string) $values[$identity] : $id];
    }

    public function runWrite(string $sql, array $params): int
    {
        return $this->writeResult($sql, $params)[0];
    }

    /**
     * Run one INSERT, UPDATE or DELETE. PDO's rowCount() is that of the first statement, which can be one in a trigger;
     * @@ROWCOUNT right after the write is the write's own. SCOPE_IDENTITY() needs the same batch, too.
     * @param ?string $option SET statement (without ON) that the write needs
     * @return array{0:int,1:?string} [rows, identity value]
     */
    private function writeResult(string $sql, array $params, ?string $option = null): array
    {
        $result = 'SELECT @@ROWCOUNT, CAST(SCOPE_IDENTITY() AS varchar(40))';
        if ($this->pdoDriver === 'dblib') {
            $row = $this->writeAlone($sql, $params, $result, $option);
        } else {
            $row = $this->lastResult($this->run(
                'SET NOCOUNT ON; ' . ($option === null ? '' : $option . ' ON; ') . $sql . '; ' . $result
                    . ($option === null ? '' : '; ' . $option . ' OFF') . '; SET NOCOUNT OFF',
                $params,
            ));
        }
        $row = $row ?? [0, null];
        return [(int) $row[0], isset($row[1]) ? (string) $row[1] : null];
    }

    /** FreeTDS hides the error message of a write that shares its batch with other statements. */
    private function writeAlone(string $sql, array $params, string $result, ?string $option): ?array
    {
        if ($option !== null) {
            $this->exec($option . ' ON');
        }
        try {
            $this->lastResult($this->run($sql, $params));
            return $this->lastResult($this->run($result));
        } finally {
            if ($option !== null) {
                $this->exec($option . ' OFF');
            }
        }
    }

    /** First row of the last result set (triggers may return rows before); reads all results, so that a late error is thrown. */
    private function lastResult(PDOStatement $stmt): ?array
    {
        $row = null;
        try {
            do {
                if ($stmt->columnCount() > 0) {
                    $row = $stmt->fetch(PDO::FETCH_NUM) ?: null;
                }
            } while ($stmt->nextRowset());
        } finally {
            $stmt->closeCursor(); // also after an error: pending results would block the rollback
        }
        return $row;
    }

    /** A selected schema only counts for LDB: the server looks into the default schema of the user, then into dbo. */
    public function readsCurrentTable(string $table): bool
    {
        return (bool) $this->fetchValue(
            'SELECT CASE WHEN DB_ID() = DB_ID(?) AND COALESCE(OBJECT_ID(QUOTENAME(SCHEMA_NAME()) + N\'.\' + QUOTENAME(?)), OBJECT_ID(N\'dbo.\' + QUOTENAME(?)))
                = OBJECT_ID(?) THEN 1 ELSE 0 END',
            [$this->database, $table, $table, $this->quoteTable($table)],
        );
    }

    public function explain(string $sql): array
    {
        // SHOWPLAN_TEXT returns one result set with the statement text and one with the plan;
        // both are merged into a single QueryResult.
        $this->exec('SET SHOWPLAN_TEXT ON');
        try {
            $stmt = $this->executeRaw($sql);
            $rows = [];
            do {
                if ($stmt->columnCount() > 0) {
                    foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $r) {
                        $rows[] = [$this->normalizeValue($r[0])];
                    }
                }
            } while ($stmt->nextRowset());
            $stmt->closeCursor();
        } finally {
            $this->exec('SET SHOWPLAN_TEXT OFF');
        }
        return [
            'is_result_set' => true,
            'columns' => [['name' => 'StmtText']],
            'rows' => $rows,
            'affected' => null,
            'insert_id' => null,
            'truncated' => false,
            'error' => null,
            'editable' => null,
        ];
    }

    public function normalizeValue($value, ?string $type = null)
    {
        if (is_string($value) && $type !== null && preg_match('/^(timestamp|rowversion)$/i', $type)) {
            return '0x' . strtoupper(bin2hex($value));
        }
        return parent::normalizeValue($value, $type);
    }

    // ------------------------------------------------------------------ server admin

    public function variables(?string $filter = null): array
    {
        $list = [];
        foreach ($this->fetchAll('SELECT name, CAST(value_in_use AS nvarchar(256)) AS value FROM sys.configurations ORDER BY name') as $r) {
            $list[] = ['name' => $r['name'], 'value' => $r['value']];
        }
        $props = ['BuildClrVersion', 'Collation', 'Edition', 'EngineEdition', 'HadrManagerStatus', 'InstanceName',
            'IsClustered', 'IsFullTextInstalled', 'IsHadrEnabled', 'IsIntegratedSecurityOnly', 'MachineName',
            'ProductLevel', 'ProductUpdateLevel', 'ProductVersion', 'ServerName'];
        foreach ($props as $p) {
            $v = $this->fetchValue('SELECT CAST(SERVERPROPERTY(?) AS nvarchar(256))', [$p]);
            $list[] = ['name' => 'SERVERPROPERTY.' . $p, 'value' => $v];
        }
        return $this->filterNameValue($list, $filter);
    }

    public function status(): array
    {
        $r = $this->fetchOne(
            'SELECT @@CONNECTIONS AS connections, @@CPU_BUSY AS cpu_busy, @@IO_BUSY AS io_busy, @@IDLE AS idle,
                    @@PACK_RECEIVED AS packets_received, @@PACK_SENT AS packets_sent, @@PACKET_ERRORS AS packet_errors,
                    @@TOTAL_READ AS total_read, @@TOTAL_WRITE AS total_write, @@TOTAL_ERRORS AS total_errors,
                    @@MAX_CONNECTIONS AS max_connections, @@SPID AS current_spid',
        ) ?? [];
        $out = [];
        foreach ($r as $k => $v) {
            $out[] = ['name' => $k, 'value' => (string) $v];
        }
        try {
            foreach ($this->fetchAll(
                "SELECT RTRIM(counter_name) AS name, cntr_value AS value FROM sys.dm_os_performance_counters
                 WHERE counter_name IN ('User Connections', 'Batch Requests/sec', 'SQL Compilations/sec',
                       'Page life expectancy', 'Buffer cache hit ratio', 'Lock Waits/sec', 'Processes blocked',
                       'Transactions/sec', 'Number of Deadlocks/sec') AND (instance_name = '' OR instance_name = '_Total')",
            ) as $c) {
                $out[] = ['name' => $c['name'], 'value' => (string) $c['value']];
            }
        } catch (\PDOException $e) {
            // needs VIEW SERVER STATE
        }
        return $out;
    }

    public function processes(): array
    {
        $stmt = $this->run(
            'SELECT s.session_id AS id, s.login_name AS [user], s.host_name AS host, DB_NAME(s.database_id) AS db,
                    s.program_name, s.status, r.command, r.wait_type, r.total_elapsed_time AS elapsed_ms,
                    CONVERT(varchar(19), s.login_time, 120) AS login_time, t.text AS query
             FROM sys.dm_exec_sessions s
             LEFT JOIN sys.dm_exec_requests r ON r.session_id = s.session_id
             OUTER APPLY sys.dm_exec_sql_text(r.sql_handle) t
             WHERE s.is_user_process = 1
             ORDER BY s.session_id',
        );
        $columns = [];
        for ($i = 0, $n = $stmt->columnCount(); $i < $n; $i++) {
            $m = $stmt->getColumnMeta($i);
            $columns[] = (string) ($m['name'] ?? ('col' . $i));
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
        return (string) $this->fetchValue('SELECT @@SPID');
    }

    /**
     * T-SQL cannot cancel just the running statement of another session: KILL ends the whole
     * session (its open transaction is rolled back). Requires ALTER ANY CONNECTION. With VIEW
     * SERVER STATE the session is only killed while it runs a request, so a cancel that arrives
     * after the run finished neither breaks an idle session nor hits a reused session id.
     */
    public function cancelBackend(string $id): bool
    {
        if (!ctype_digit($id) || strlen($id) > 9) {
            return false;
        }
        try {
            if ((int) $this->fetchValue("SELECT HAS_PERMS_BY_NAME(NULL, NULL, 'VIEW SERVER STATE')") === 1
                && (int) $this->fetchValue('SELECT COUNT(*) FROM sys.dm_exec_requests WHERE session_id = ?', [(int) $id]) === 0) {
                return false;
            }
            $this->exec('KILL ' . (int) $id);
            return true;
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function users(): array
    {
        $rows = $this->fetchAll(
            "SELECT p.name, p.type_desc, p.is_disabled, p.default_database_name, CONVERT(varchar(19), p.create_date, 120) AS created,
                    dp.name AS db_user
             FROM sys.server_principals p
             LEFT JOIN sys.database_principals dp ON dp.sid = p.sid
             WHERE p.type IN ('S', 'U', 'G') AND p.name NOT LIKE '##%'
             ORDER BY p.name",
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'user' => $r['name'],
                'host' => null,
                'type' => $r['type_desc'],
                'disabled' => (bool) $r['is_disabled'],
                'default_database' => $r['default_database_name'],
                'created' => $r['created'],
                'database_user' => $r['db_user'],
            ];
        }
        return $out;
    }

    public function userGrants(string $user, ?string $host): array
    {
        $login = $this->fetchOne('SELECT principal_id, sid, is_disabled FROM sys.server_principals WHERE name = ?', [$user]);
        if ($login === null) {
            throw $this->notFound('Login "' . $user . '"');
        }
        $ql = $this->quoteIdentifier($user);
        $out = [];
        if ($login['is_disabled']) {
            $out[] = 'ALTER LOGIN ' . $ql . ' DISABLE;';
        }
        foreach ($this->fetchAll(
            'SELECT r.name FROM sys.server_role_members m JOIN sys.server_principals r ON r.principal_id = m.role_principal_id
             WHERE m.member_principal_id = ? ORDER BY r.name',
            [(int) $login['principal_id']],
        ) as $r) {
            $out[] = 'ALTER SERVER ROLE ' . $this->quoteIdentifier((string) $r['name']) . ' ADD MEMBER ' . $ql . ';';
        }
        foreach ($this->fetchAll(
            "SELECT state_desc, permission_name FROM sys.server_permissions WHERE grantee_principal_id = ?
             AND permission_name <> 'CONNECT SQL' ORDER BY permission_name",
            [(int) $login['principal_id']],
        ) as $p) {
            $out[] = $this->permissionSql((string) $p['state_desc'], (string) $p['permission_name'], '', $ql);
        }
        // database user mapped to this login in the current database
        $dbUser = $this->fetchOne(
            'SELECT dp.principal_id, dp.name FROM sys.database_principals dp JOIN sys.server_principals sp ON sp.sid = dp.sid WHERE sp.name = ?',
            [$user],
        );
        return $dbUser === null ? $out : array_merge($out, $this->databaseUserGrants((int) $dbUser['principal_id'], (string) $dbUser['name']));
    }

    /** Role memberships and permissions of a user of the current database. @return string[] */
    private function databaseUserGrants(int $principalId, string $name): array
    {
        $qu = $this->quoteIdentifier($name);
        $out = [];
        foreach ($this->fetchAll(
            'SELECT r.name FROM sys.database_role_members m JOIN sys.database_principals r ON r.principal_id = m.role_principal_id
             WHERE m.member_principal_id = ? ORDER BY r.name',
            [$principalId],
        ) as $r) {
            $out[] = 'ALTER ROLE ' . $this->quoteIdentifier((string) $r['name']) . ' ADD MEMBER ' . $qu . ';';
        }
        foreach ($this->fetchAll(
            "SELECT p.state_desc, p.permission_name, p.class, p.class_desc, p.major_id, OBJECT_SCHEMA_NAME(p.major_id) AS sch,
                    target.name AS target, target.type AS target_type, ty.name AS type_name, SCHEMA_NAME(ty.schema_id) AS type_schema,
                    OBJECT_NAME(p.major_id) AS obj, SCHEMA_NAME(p.major_id) AS schema_name,
                    CASE WHEN p.class = 1 AND p.minor_id > 0 THEN COL_NAME(p.major_id, p.minor_id) END AS col
             FROM sys.database_permissions p
             LEFT JOIN sys.database_principals target ON p.class = 4 AND target.principal_id = p.major_id
             LEFT JOIN sys.types ty ON p.class = 6 AND ty.user_type_id = p.major_id
             WHERE p.grantee_principal_id = ? AND NOT (p.class = 0 AND p.permission_name = 'CONNECT')
             ORDER BY p.class, sch, obj, col, p.permission_name",
            [$principalId],
        ) as $p) {
            $on = '';
            $perm = (string) $p['permission_name'];
            if ((int) $p['class'] === 1 && $p['obj'] !== null) {
                $on = ' ON ' . $this->quoteIdentifier((string) $p['sch']) . '.' . $this->quoteIdentifier((string) $p['obj']);
                if ($p['col'] !== null) { // column permission (minor_id): GRANT UPDATE ([col]) ON …
                    $perm .= ' (' . $this->quoteIdentifier((string) $p['col']) . ')';
                }
            } elseif ((int) $p['class'] === 3 && $p['schema_name'] !== null) {
                $on = ' ON SCHEMA::' . $this->quoteIdentifier((string) $p['schema_name']);
            } elseif ($p['target'] !== null) {
                $on = ' ON ' . (['R' => 'ROLE', 'A' => 'APPLICATION ROLE'][trim((string) $p['target_type'])] ?? 'USER') . '::' . $this->quoteIdentifier((string) $p['target']);
            } elseif ($p['type_name'] !== null) {
                $on = ' ON TYPE::' . $this->quoteIdentifier((string) $p['type_schema']) . '.' . $this->quoteIdentifier((string) $p['type_name']);
            } elseif ((int) $p['class'] !== 0) {
                // without its target the statement would mean the whole database
                $out[] = '-- ' . $p['state_desc'] . ' ' . $perm . ' on ' . strtolower((string) $p['class_desc']) . ' #' . $p['major_id'] . ';';
                continue;
            }
            $out[] = $this->permissionSql((string) $p['state_desc'], $perm, $on, $qu);
        }
        return $out;
    }

    private function permissionSql(string $state, string $perm, string $on, string $grantee): string
    {
        if ($state === 'GRANT_WITH_GRANT_OPTION') {
            return 'GRANT ' . $perm . $on . ' TO ' . $grantee . ' WITH GRANT OPTION;';
        }
        // REVOKE: a column left out of a permission on the whole table
        return $state . ' ' . $perm . $on . ($state === 'REVOKE' ? ' FROM ' : ' TO ') . $grantee . ';';
    }

    /** Creates/updates a SQL login; a new login also gets a user in the current (non-master) database. */
    public function saveUser(string $user, ?string $host, ?string $password, array $grants, bool $isNew): void
    {
        $ql = $this->quoteIdentifier($user);
        if ($isNew) {
            if ($password === null || $password === '') {
                throw new ApiException('A password is required for new SQL Server logins', 'bad_request', 400);
            }
            $this->exec('CREATE LOGIN ' . $ql . ' WITH PASSWORD = ' . $this->nLiteral($password));
            try {
                if ($this->database !== null && strtolower($this->database) !== 'master') {
                    $this->assertNoOrphanedUser($user);
                    $this->exec('CREATE USER ' . $ql . ' FOR LOGIN ' . $ql);
                }
                $this->runGrants($grants);
            } catch (\Throwable $e) {
                $this->dropUser($user, null); // no half-made account
                throw $e;
            }
            return;
        }
        if ($password !== null && $password !== '') {
            $this->exec('ALTER LOGIN ' . $ql . ' WITH PASSWORD = ' . $this->nLiteral($password));
        }
        $this->runGrants($grants);
    }

    /** A user left behind by a dropped login still has its privileges: a new login must not inherit them unnoticed. */
    private function assertNoOrphanedUser(string $user): void
    {
        $orphan = $this->fetchValue(
            "SELECT dp.name FROM sys.database_principals dp LEFT JOIN sys.server_principals sp ON sp.sid = dp.sid
             WHERE dp.name = ? AND dp.type = 'S' AND dp.principal_id > 4 AND sp.sid IS NULL",
            [$user],
        );
        if ($orphan !== null) {
            throw new ApiException('Database "' . $this->database . '" still has a user "' . $orphan . '" without login, whose privileges the new login would get. Drop it first: DROP USER '
                . $this->quoteIdentifier((string) $orphan), 'in_use', 409);
        }
    }

    private function runGrants(array $grants): void
    {
        foreach ($grants as $g) {
            $g = trim((string) $g);
            if ($g !== '') {
                $this->exec($g);
            }
        }
    }

    /** Drops the login and its users in all databases that are online and accessible. */
    public function dropUser(string $user, ?string $host): void
    {
        if ($this->fetchValue('SELECT 1 FROM sys.server_principals WHERE name = ? AND name = SUSER_SNAME()', [$user]) !== null) {
            throw ApiException::badRequest('Cannot drop the login you are logged in with');
        }
        $blocking = array_map(
            static fn($r) => 'database ' . $r['name'],
            $this->fetchAll('SELECT name FROM sys.databases WHERE owner_sid = (SELECT sid FROM sys.server_principals WHERE name = ?)', [$user]),
        );
        $users = [];
        foreach ($this->fetchAll('SELECT name FROM sys.databases WHERE state = 0 AND is_read_only = 0 AND HAS_DBACCESS(name) = 1') as $r) {
            $db = $this->quoteIdentifier((string) $r['name']);
            $dbUser = $this->fetchOne(
                "SELECT dp.principal_id, dp.name FROM $db.sys.database_principals dp JOIN sys.server_principals sp ON sp.sid = dp.sid
                 WHERE sp.name = ? AND dp.principal_id > 4",
                [$user],
            );
            if ($dbUser === null) {
                continue;
            }
            $users[$db] = $this->quoteIdentifier((string) $dbUser['name']);
            foreach ($this->fetchAll(
                "SELECT 'schema ' + name AS name FROM $db.sys.schemas WHERE principal_id = ?
                 UNION ALL SELECT 'role ' + name FROM $db.sys.database_principals WHERE owning_principal_id = ?
                 UNION ALL SELECT 'object ' + name FROM $db.sys.objects WHERE principal_id = ?
                 UNION ALL SELECT DISTINCT 'permissions granted to ' + g.name FROM $db.sys.database_permissions p
                    JOIN $db.sys.database_principals g ON g.principal_id = p.grantee_principal_id WHERE p.grantor_principal_id = ?",
                array_fill(0, 4, (int) $dbUser['principal_id']),
            ) as $o) {
                $blocking[] = $r['name'] . ': ' . $o['name'];
            }
        }
        if ($blocking) { // before anything is dropped
            throw new ApiException('Login "' . $user . '" cannot be dropped: ' . implode(', ', $blocking)
                . '. Give what it owns to another owner (ALTER AUTHORIZATION ON … TO …) and revoke what it granted first.', 'in_use', 409);
        }
        $this->guardedWrite(function () use ($users, $user): int { // the server can still refuse, e.g. for an owned server role
            foreach ($users as $db => $name) {
                // sp_executesql of a database runs in it, without switching the connection
                $this->exec('EXEC ' . $db . '.sys.sp_executesql ' . $this->nLiteral('DROP USER ' . $name));
            }
            $this->exec('DROP LOGIN ' . $this->quoteIdentifier($user));
            return 0;
        });
    }

    public function collations(): array
    {
        $default = $this->fetchValue("SELECT CAST(SERVERPROPERTY('Collation') AS nvarchar(128))");
        $out = [];
        foreach ($this->fetchAll('SELECT name FROM sys.fn_helpcollations() ORDER BY name') as $r) {
            $out[] = ['name' => $r['name'], 'charset' => null, 'default' => $r['name'] === $default];
        }
        return $out;
    }

    public function engines(): array
    {
        throw $this->unsupported('Storage engines');
    }

    public function dataTypes(): array
    {
        return [
            'Numeric' => ['tinyint', 'smallint', 'int', 'bigint', 'decimal', 'numeric', 'float', 'real', 'money', 'smallmoney', 'bit'],
            'String' => ['varchar', 'nvarchar', 'char', 'nchar', 'text', 'ntext', 'sysname'],
            'Date/Time' => ['date', 'time', 'datetime2', 'datetimeoffset', 'datetime', 'smalldatetime'],
            'Binary' => ['varbinary', 'binary', 'image', 'rowversion'],
            'Other' => ['uniqueidentifier', 'xml', 'sql_variant', 'hierarchyid', 'geography', 'geometry'],
        ];
    }

    public function completionWords(): array
    {
        $keywords = ['TOP', 'OFFSET', 'FETCH NEXT', 'ROWS ONLY', 'OUTPUT', 'INSERTED', 'DELETED', 'MERGE', 'MATCHED',
            'IDENTITY', 'NVARCHAR', 'GO', 'EXEC', 'EXECUTE', 'DECLARE', 'PRINT', 'RAISERROR', 'THROW', 'TRY', 'CATCH',
            'NOLOCK', 'WITH (NOLOCK)', 'CROSS APPLY', 'OUTER APPLY', 'PIVOT', 'UNPIVOT', 'PROCEDURE', 'FUNCTION',
            'SCHEMA', 'USE', 'SET NOCOUNT ON', 'IDENTITY_INSERT', 'CLUSTERED', 'NONCLUSTERED', 'INCLUDE', 'PERSISTED'];
        $functions = ['GETDATE', 'GETUTCDATE', 'SYSDATETIME', 'SYSUTCDATETIME', 'DATEADD', 'DATEDIFF', 'DATEPART',
            'DATENAME', 'EOMONTH', 'FORMAT', 'CONVERT', 'TRY_CONVERT', 'TRY_CAST', 'ISNULL', 'IIF', 'CHOOSE', 'LEN',
            'DATALENGTH', 'CHARINDEX', 'PATINDEX', 'STUFF', 'LEFT', 'RIGHT', 'CONCAT', 'CONCAT_WS', 'STRING_AGG',
            'STRING_SPLIT', 'REPLICATE', 'REVERSE', 'NEWID', 'NEWSEQUENTIALID', 'SCOPE_IDENTITY', 'IDENT_CURRENT',
            'OBJECT_ID', 'OBJECT_NAME', 'DB_NAME', 'SCHEMA_NAME', 'SUSER_SNAME', 'JSON_VALUE', 'JSON_QUERY',
            'OPENJSON', 'ISJSON', 'ROW_NUMBER', 'NTILE', 'COUNT_BIG', 'STDEV', 'VAR'];
        return $this->mergeWords(parent::completionWords(), $keywords, $functions);
    }
}
