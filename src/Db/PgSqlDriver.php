<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;
use PDO;
use PDOStatement;

/**
 * PostgreSQL driver (pdo_pgsql). Officially supported: 11+ (see ServerVersion); 10 works with reduced
 * features. Version-dependent SQL is chosen with pgVersion() (server_version_num).
 *
 * A PostgreSQL connection is bound to one database, so select() reconnects when the database
 * changes; the schema is applied through search_path and used to qualify every identifier.
 */
class PgSqlDriver extends AbstractPdoDriver
{
    private ?int $pgVersionNum = null;

    public static function id(): string
    {
        return 'pgsql';
    }

    public static function label(): string
    {
        return 'PostgreSQL';
    }

    public static function isAvailable(): bool
    {
        return extension_loaded('pdo_pgsql');
    }

    public static function defaultPort(): ?int
    {
        return 5432;
    }

    // ------------------------------------------------------------------ connection

    protected function buildDsn(array $params): string
    {
        $host = isset($params['host']) && $params['host'] !== '' ? (string) $params['host'] : 'localhost';
        $port = isset($params['port']) && $params['port'] !== '' && $params['port'] !== null ? (int) $params['port'] : 5432;
        $db = isset($params['database']) && $params['database'] !== '' ? (string) $params['database'] : 'postgres';
        $dsn = 'pgsql:host=' . self::pgDsnValue($host) . ';port=' . $port . ';dbname=' . self::pgDsnValue($db);
        $opts = isset($params['options']) && is_array($params['options']) ? $params['options'] : [];
        if (!empty($opts['sslmode'])) {
            $dsn .= ';sslmode=' . self::pgDsnValue((string) $opts['sslmode']);
        }
        return $dsn;
    }

    /**
     * Quote a libpq conninfo value. pdo_pgsql turns every ';' of the DSN into a space and hands
     * the string to libpq, so an unquoted value containing a space ("db host=10.0.0.1") would
     * inject further keywords and bypass the configured server. ';' cannot be quoted at all.
     */
    public static function pgDsnValue(string $v): string
    {
        if (preg_match('/[;\x00-\x1F\x7F]/', $v)) {
            throw ApiException::badRequest('Invalid character in connection parameter');
        }
        return "'" . strtr($v, ['\\' => '\\\\', "'" => "\\'"]) . "'";
    }

    /**
     * Lazy: the PDO connection is opened on first use (see pdo()), so that select() can still
     * switch the target database without a throw-away connection to the default one.
     */
    public function connect(array $params): void
    {
        $this->params = $params;
        $this->pdo = null;
        $this->pgVersionNum = null;
        $this->database = isset($params['database']) && $params['database'] !== '' ? (string) $params['database'] : 'postgres';
        $this->schema = 'public';
        $this->forgetTableInfo();
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            if ($this->params === []) {
                throw new ApiException('Not connected', 'internal', 500);
            }
            parent::connect($this->params);
        }
        return $this->pdo;
    }

    protected function applyReadOnly(bool $readOnly): void
    {
        // Session default for all following transactions; also blocks nextval()/setval() and
        // writes inside functions. (SET is rejected by ReadOnlyGuard, so users cannot undo it.)
        $mode = $readOnly ? 'READ ONLY' : 'READ WRITE';
        $this->pdo()->exec('SET SESSION CHARACTERISTICS AS TRANSACTION ' . $mode);
        $this->pdo()->exec('SET default_transaction_read_only = ' . ($readOnly ? 'on' : 'off'));
    }

    protected function afterConnect(array $params): void
    {
        $this->pdo()->exec("SET client_encoding TO 'UTF8'");
        $t = $this->queryTimeout();
        if ($t > 0) {
            $this->pdo()->exec('SET statement_timeout TO ' . ($t * 1000));
        }
        $this->pgVersionNum = null;
        if ($this->sendsLongFloats()) {
            $this->pdo()->exec('SET extra_float_digits = 3');
        }
        // pg always has a current database (default "postgres") and schema (default "public").
        $this->database = (string) $this->fetchValue('SELECT current_database()');
        $this->schema = 'public';
        $this->forgetTableInfo();
    }

    public function select(?string $database, ?string $schema = null): void
    {
        if ($database !== null && $database !== '' && $database !== $this->database) {
            $p = $this->params;
            $p['database'] = $database;
            $this->connect($p); // lazy: connects to the new database on the next pdo() call
        }
        $schema = $schema !== null && $schema !== '' ? $schema : 'public';
        $this->pdo()->exec('SET search_path TO ' . $this->quoteIdentifier($schema));
        $this->schema = $schema;
        $this->forgetTableInfo();
    }

    public function schemaName(): string
    {
        return $this->schema !== null && $this->schema !== '' ? $this->schema : 'public';
    }

    public function quoteTable(string $table): string
    {
        return $this->quoteIdentifier($this->schemaName()) . '.' . $this->quoteIdentifier($table);
    }

    public function pgVersion(): int
    {
        if ($this->simulatedVersion !== null) {
            $p = array_map('intval', explode('.', ServerVersion::normalize($this->simulatedVersion) . '.0.0'));
            return $p[0] >= 10 ? $p[0] * 10000 + $p[1] : $p[0] * 10000 + $p[1] * 100 + $p[2];
        }
        if ($this->pgVersionNum === null) {
            $this->pgVersionNum = (int) $this->fetchValue('SHOW server_version_num');
        }
        return $this->pgVersionNum;
    }

    // ------------------------------------------------------------------ server

    public function capabilities(): array
    {
        // not connected (e.g. unit tests): unknown version counts as new
        $v = $this->simulatedVersion === null && $this->pdo === null && $this->params === [] ? PHP_INT_MAX : $this->pgVersion();
        return [
            'schemas' => true,
            'users' => true,
            'processes' => true,
            'variables' => true,
            'status' => true,
            'engines' => false,
            'collations' => true,
            'charsets' => true,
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
            'db_copy' => true,
            'db_rename' => true,
            'monitor' => true,
            'index_usage' => true,
            // version dependent
            'check_constraints' => true,
            'generated_columns' => $v >= 120000,
            'rename_column' => true,
            'explain_analyze' => true,
            'roles' => true,
            'sequences' => true,
            'procedures' => $v >= 110000,
            'reindex_concurrently' => $v >= 120000,
            'create_or_replace_trigger' => $v >= 140000,
            'maintain_privilege' => $v >= 170000,
        ];
    }

    protected function rawServerVersion(): string
    {
        return (string) $this->fetchValue('SHOW server_version');
    }

    public function serverInfo(): array
    {
        $row = $this->fetchOne(
            "SELECT current_setting('server_version') AS version, version() AS full_version, current_user AS usr,
                    current_setting('server_encoding') AS enc,
                    EXTRACT(EPOCH FROM (now() - pg_postmaster_start_time()))::bigint AS uptime",
        ) ?? [];
        $host = isset($this->params['host']) && $this->params['host'] !== '' ? (string) $this->params['host'] : 'localhost';
        return [
            'name' => 'PostgreSQL',
            'version' => (string) ($row['version'] ?? ''),
            'version_comment' => (string) ($row['full_version'] ?? ''),
            'host' => $host,
            'user' => (string) ($row['usr'] ?? ''),
            'charset' => $row['enc'] ?? null,
            'uptime' => isset($row['uptime']) ? (int) $row['uptime'] : null,
            'driver' => self::id(),
        ] + ServerVersion::support('pgsql', $this->simulatedVersion ?? (string) ($row['version'] ?? ''));
    }

    public function listDatabases(): array
    {
        $rows = $this->fetchAll(
            "SELECT d.datname AS name, d.datcollate AS collation,
                    CASE WHEN has_database_privilege(d.datname, 'CONNECT') THEN pg_database_size(d.oid) END AS size
             FROM pg_database d
             WHERE NOT d.datistemplate
             ORDER BY d.datname",
        );
        // Table counts are only visible for the database we are connected to.
        $current = (int) $this->fetchValue(
            "SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE c.relkind IN ('r','p','v','m','f') AND NOT c.relispartition
               AND n.nspname NOT LIKE 'pg\\_%' AND n.nspname <> 'information_schema'",
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'name' => $r['name'],
                'collation' => $r['collation'],
                'tables' => $r['name'] === $this->database ? $current : null,
                'size' => $r['size'] === null ? null : (int) $r['size'],
            ];
        }
        return $out;
    }

    public function createDatabase(string $name, ?string $collation = null): void
    {
        $sql = 'CREATE DATABASE ' . $this->quoteIdentifier($name) . " TEMPLATE template0 ENCODING 'UTF8'";
        if ($collation !== null && $collation !== '') {
            $sql .= $this->localeClause($collation);
        }
        $this->pdo()->exec($sql);
    }

    /** Locale of a new database: the name of a collation in pg_collation, or an OS locale ("en_US.utf8"). */
    private function localeClause(string $collation): string
    {
        if ($collation === 'default') {
            return '';
        }
        $version = $this->pgVersion();
        $locale = $version >= 170000 ? 'colllocale' : ($version >= 150000 ? 'colliculocale' : 'NULL');
        $row = $this->fetchOne(
            "SELECT collprovider AS provider, COALESCE($locale, collcollate) AS locale FROM pg_collation
             WHERE collname = ? AND collencoding IN (-1, pg_char_to_encoding('UTF8'))
             ORDER BY collnamespace = 'pg_catalog'::regnamespace DESC LIMIT 1",
            [$collation],
        ) ?? ['provider' => 'c', 'locale' => $collation];
        $locale = $this->quoteLiteral((string) $row['locale']);
        if ($row['provider'] === 'i') {
            if ($version < 150000) {
                throw ApiException::unsupported('ICU collations can be used for a whole database from PostgreSQL 15 on');
            }
            return ' LOCALE_PROVIDER icu ICU_LOCALE ' . $locale;
        }
        if ($row['provider'] === 'b') {
            return ' LOCALE_PROVIDER builtin BUILTIN_LOCALE ' . $locale;
        }
        return ' LC_COLLATE ' . $locale . ' LC_CTYPE ' . $locale;
    }

    public function dropDatabase(string $name): void
    {
        if ($name === $this->database) {
            // Cannot drop the database we are connected to: move to the maintenance db first.
            $p = $this->params;
            $p['database'] = $name === 'postgres' ? 'template1' : 'postgres';
            $this->connect($p);
        }
        $this->pdo()->exec('DROP DATABASE ' . $this->quoteIdentifier($name));
    }

    // ------------------------------------------------------------------ database settings

    public function databaseInfo(string $name): array
    {
        $row = $this->fetchOne(
            "SELECT d.datname AS name, pg_get_userbyid(d.datdba) AS owner, pg_encoding_to_char(d.encoding) AS encoding,
                    d.datcollate AS lc_collate, d.datctype AS lc_ctype, d.datconnlimit AS connection_limit,
                    t.spcname AS tablespace, shobj_description(d.oid, 'pg_database') AS comment,
                    d.datallowconn AS allow_connections, d.datistemplate AS is_template,
                    CASE WHEN has_database_privilege(d.datname, 'CONNECT') THEN pg_database_size(d.oid) END AS size
             FROM pg_database d LEFT JOIN pg_tablespace t ON t.oid = d.dattablespace
             WHERE d.datname = ?",
            [$name],
        );
        if ($row === null) {
            throw $this->notFound('Database ' . $name);
        }
        $others = null;
        try {
            $others = (int) $this->fetchValue('SELECT count(*) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()', [$name]);
        } catch (\PDOException $e) {
        }
        $roles = [];
        try {
            foreach ($this->fetchAll("SELECT rolname FROM pg_roles WHERE rolname !~ '^pg_' ORDER BY rolname") as $r) {
                $roles[] = (string) $r['rolname'];
            }
        } catch (\PDOException $e) {
        }
        $tables = null;
        if ($name === $this->database) {
            $tables = (int) $this->fetchValue(
                "SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE c.relkind IN ('r','p') AND NOT c.relispartition
                   AND n.nspname NOT LIKE 'pg\\_%' AND n.nspname <> 'information_schema'",
            );
        }
        return [
            'driver' => 'pgsql',
            'name' => $name,
            'settings' => [
                'owner' => $row['owner'],
                'encoding' => $row['encoding'],
                'lc_collate' => $row['lc_collate'],
                'lc_ctype' => $row['lc_ctype'],
                'connection_limit' => (int) $row['connection_limit'],
                'tablespace' => $row['tablespace'],
                'comment' => $row['comment'],
                'allow_connections' => (bool) $row['allow_connections'],
                'is_template' => (bool) $row['is_template'],
            ],
            'size' => $row['size'] === null ? null : (int) $row['size'],
            'table_count' => $tables,
            'other_connections' => $others,
            'roles' => $roles,
            'current_user' => (string) $this->fetchValue('SELECT current_user'),
        ];
    }

    public function buildAlterDatabase(string $name, array $changes): array
    {
        return $this->planAlterDatabase($name, $changes);
    }

    /**
     * Pure SQL generation for db.alter: owner, comment, connection limit, then rename (last, so
     * the other statements still use the old name).
     * @return array{sql:string[],warnings:string[]}
     */
    public function planAlterDatabase(string $name, array $changes): array
    {
        $values = new DatabaseChanges($changes, ['owner', 'comment', 'connection_limit', 'rename']);
        $q = $this->quoteIdentifier($name);
        $sql = [];
        $warnings = [];
        $owner = $values->string('owner');
        if ($owner !== null) {
            $sql[] = 'ALTER DATABASE ' . $q . ' OWNER TO ' . $this->quoteIdentifier($owner);
        }
        if (array_key_exists('comment', $changes)) {
            $c = $changes['comment'];
            if ($c !== null && !is_string($c)) {
                throw ApiException::badRequest('Invalid value for comment');
            }
            $sql[] = 'COMMENT ON DATABASE ' . $q . ' IS ' . ($c === null || $c === '' ? 'NULL' : $this->quoteLiteral($c));
        }
        $limit = $values->int('connection_limit', -1, 2147483647);
        if ($limit !== null) {
            $sql[] = 'ALTER DATABASE ' . $q . ' WITH CONNECTION LIMIT ' . $limit;
        }
        $rename = $values->string('rename');
        if ($rename !== null && $rename !== $name) {
            if (strlen($rename) > 63) {
                throw ApiException::badRequest('PostgreSQL database names are limited to 63 bytes');
            }
            $sql[] = 'ALTER DATABASE ' . $q . ' RENAME TO ' . $this->quoteIdentifier($rename);
            $warnings[] = 'pg_rename_exclusive';
        }
        return ['sql' => $sql, 'warnings' => $warnings];
    }

    public function alterDatabase(string $name, array $changes): array
    {
        $plan = $this->planAlterDatabase($name, $changes);
        if (in_array('pg_rename_exclusive', $plan['warnings'], true)) {
            // A database cannot be renamed while anyone (this session included) is connected to it.
            $this->connectMaintenance($name);
        }
        try {
            $this->runDatabaseStatements($plan['sql']);
        } catch (ApiException $e) {
            throw $this->pgInUse($e, $name);
        }
        return $plan;
    }

    /**
     * CREATE DATABASE new TEMPLATE old (run from a maintenance database). PostgreSQL refuses
     * while other sessions are connected to the template database; that error is explained.
     */
    public function copyDatabase(string $source, string $target, array $opts = []): array
    {
        if (!empty($opts['drop_source'])) {
            throw ApiException::badRequest('PostgreSQL renames databases natively: use rename instead of copy + drop');
        }
        if ($target === '' || $target === $source) {
            throw ApiException::badRequest('Choose a different name for the new database');
        }
        if (strlen($target) > 63) {
            throw ApiException::badRequest('PostgreSQL database names are limited to 63 bytes');
        }
        $sql = 'CREATE DATABASE ' . $this->quoteIdentifier($target) . ' TEMPLATE ' . $this->quoteIdentifier($source);
        $result = ['sql' => [$sql], 'warnings' => ['pg_template_exclusive', 'copy_grants_not_copied'], 'executed' => false, 'copied' => [], 'skipped' => [], 'dropped' => false];
        if (!empty($opts['preview'])) {
            return $result;
        }
        if ($this->fetchValue('SELECT 1 FROM pg_database WHERE datname = ?', [$target]) !== null) {
            throw new ApiException('Database ' . $target . ' already exists', 'bad_request', 409);
        }
        $this->connectMaintenance($source);
        try {
            $this->runDatabaseStatements([$sql]);
        } catch (ApiException $e) {
            throw $this->pgInUse($e, $source);
        }
        $result['executed'] = true;
        return $result;
    }

    /** Reconnect to "postgres" (or template1) so that $avoid has no session of ours. */
    private function connectMaintenance(string $avoid): void
    {
        $candidates = $avoid === 'postgres' ? ['template1'] : ['postgres', 'template1'];
        $last = null;
        foreach ($candidates as $db) {
            $p = $this->params;
            $p['database'] = $db;
            $this->connect($p);
            try {
                $this->pdo();
                return;
            } catch (\PDOException $e) {
                $last = $e;
            }
        }
        throw ApiException::dbError('Cannot connect to a maintenance database (postgres/template1): ' . ($last ? $last->getMessage() : ''), null, $last);
    }

    /** SQLSTATE 55006 (object in use) → an explanation instead of the raw message. */
    private function pgInUse(ApiException $e, string $name): ApiException
    {
        $prev = $e->getPrevious();
        if ($prev instanceof \PDOException && (string) $prev->getCode() === '55006') {
            return new ApiException(
                'Database "' . $name . '" is being used by other sessions. PostgreSQL needs it to be idle for this: '
                . 'close other connections (Server → Processes, other tools or browser tabs) and try again.',
                'in_use',
                409,
                $e->getSql(),
                $prev,
            );
        }
        return $e;
    }

    public function listSchemas(): array
    {
        $rows = $this->fetchAll(
            "SELECT nspname FROM pg_namespace
             WHERE nspname NOT LIKE 'pg\\_%' AND nspname <> 'information_schema'
             ORDER BY nspname = 'public' DESC, nspname",
        );
        return array_map(static function (array $r): string {
            return (string) $r['nspname'];
        }, $rows);
    }

    // ------------------------------------------------------------------ objects

    /** Not kept: a reference back to the driver would delay closing the connection until garbage collection. */
    private function catalog(): PgSqlCatalog
    {
        return new PgSqlCatalog($this);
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

    public function createStatement(string $name, string $type = 'table'): string
    {
        return (new PgSqlShowCreate($this, $this->catalog()))->createStatement($name, $type);
    }

    // ------------------------------------------------------------------ DDL

    public function buildCreateTable(array $definition): array
    {
        return (new PgSqlTableDdl($this, $this->catalog()))->buildCreateTable($definition);
    }

    public function buildAlterTable(string $table, array $spec): array
    {
        return (new PgSqlTableDdl($this, $this->catalog()))->buildAlterTable($table, $spec);
    }

    public function dropTable(string $table, bool $isView = false): void
    {
        $relkind = $this->catalog()->relation($table)['relkind'];
        $kind = $isView
            ? ($relkind === 'm' ? 'MATERIALIZED VIEW' : 'VIEW')
            : ($relkind === 'f' ? 'FOREIGN TABLE' : 'TABLE');
        $this->pdo()->exec('DROP ' . $kind . ' ' . $this->quoteTable($table));
        $this->forgetTableInfo();
    }

    public function truncateTable(string $table, bool $restartIdentity = true): void
    {
        $this->pdo()->exec('TRUNCATE TABLE ' . $this->quoteTable($table) . ($restartIdentity ? ' RESTART IDENTITY' : ''));
    }

    /** One statement: a referenced table can only be truncated together with those that refer to it. */
    public function truncateTables(array $tables): void
    {
        $this->pdo()->exec('TRUNCATE TABLE ' . implode(', ', array_map([$this, 'quoteTable'], $tables)) . ' RESTART IDENTITY');
    }

    public function renameTable(string $table, string $newName): void
    {
        $this->pdo()->exec('ALTER ' . $this->alterKind($table) . ' ' . $this->quoteTable($table) . ' RENAME TO ' . $this->quoteIdentifier($newName));
        $this->forgetTableInfo();
    }

    private function alterKind(string $table): string
    {
        $rel = $this->catalog()->relation($table);
        return ['v' => 'VIEW', 'm' => 'MATERIALIZED VIEW', 'f' => 'FOREIGN TABLE'][$rel['relkind']] ?? 'TABLE';
    }

    /** Takes indexes, constraints, triggers and owned sequences along; partitions stay in their schema, still attached. */
    public function moveTable(string $table, string $target): void
    {
        $this->pdo()->exec('ALTER ' . $this->alterKind($table) . ' ' . $this->quoteTable($table) . ' SET SCHEMA ' . $this->quoteIdentifier($target));
        $this->forgetTableInfo();
    }

    /**
     * PostgreSQL cannot copy across databases; $targetDb is therefore interpreted as a target
     * schema of the current database (if such a schema exists).
     */
    public function copyTable(string $table, string $newName, bool $withData, ?string $targetDb = null): void
    {
        $rel = $this->catalog()->relation($table);
        $targetSchema = $this->schemaName();
        if ($targetDb !== null && $targetDb !== '' && $targetDb !== $this->database) {
            $exists = $this->fetchValue('SELECT 1 FROM pg_namespace WHERE nspname = ?', [$targetDb]);
            if (!$exists) {
                throw ApiException::unsupported('PostgreSQL cannot copy tables between databases; pass a schema of the current database instead');
            }
            $targetSchema = $targetDb;
        }
        $src = $this->quoteTable($table);
        $dst = $this->quoteIdentifier($targetSchema) . '.' . $this->quoteIdentifier($newName);
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->exec('CREATE TABLE ' . $dst . ' (LIKE ' . $src . ' INCLUDING ALL)');
            $columns = $this->catalog()->rawColumns($rel['oid']);
            $this->createOwnSequences($dst, $targetSchema, $newName, $columns);
            if ($withData) {
                $this->copyRows($src, $dst, $columns);
            }
            $this->copyForeignKeys($rel['oid'], $dst);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** LIKE leaves them out. A reference of the table to itself becomes one of the copy to itself. */
    private function copyForeignKeys(int $sourceOid, string $quotedCopy): void
    {
        foreach ($this->fetchAll(
            "SELECT conname, pg_get_constraintdef(oid) AS def, confrelid = conrelid AS is_self, confrelid::regclass::text AS ref
             FROM pg_constraint c WHERE conrelid = ? AND contype = 'f' AND " . PgSqlCatalog::IS_OWN_CONSTRAINT . ' ORDER BY conname',
            [$sourceOid],
        ) as $fk) {
            $definition = $fk['is_self']
                ? preg_replace('/\) REFERENCES ' . preg_quote($fk['ref'], '/') . '\(/', ') REFERENCES ' . addcslashes($quotedCopy, '\\$') . '(', $fk['def'], 1)
                : $fk['def'];
            $this->exec('ALTER TABLE ' . $quotedCopy . ' ADD CONSTRAINT ' . $this->quoteIdentifier($fk['conname']) . ' ' . $definition);
        }
    }

    public function copyOmissions(string $table): array
    {
        $rel = $this->catalog()->relation($table);
        $omissions = parent::copyOmissions($table);
        if ($rel['relkind'] === 'p') {
            $omissions[] = ['type' => 'partitioning', 'name' => $table];
        }
        return array_merge($omissions, $this->fetchAll(
            "SELECT 'policy' AS type, polname::text AS name FROM pg_policy WHERE polrelid = ?::oid
             UNION ALL SELECT 'row security', relname::text FROM pg_class WHERE oid = ?::oid AND relrowsecurity
             UNION ALL SELECT 'rule', rulename::text FROM pg_rewrite WHERE ev_class = ?::oid AND rulename <> '_RETURN'
             UNION ALL SELECT 'inheritance', inhparent::regclass::text FROM pg_inherits WHERE inhrelid = ?::oid
             ORDER BY 1, 2",
            array_fill(0, 4, $rel['oid']),
        ));
    }

    /** Serial columns copied with LIKE still share the source sequence: give them their own. */
    private function createOwnSequences(string $quotedTable, string $schema, string $table, array $columns): void
    {
        foreach ($columns as $c) {
            if (!PgSqlCatalog::isSerialDefault($c['default_expr']) || $c['identity'] !== '') {
                continue;
            }
            $column = $this->quoteIdentifier($c['name']);
            $sequence = $this->quoteIdentifier($schema) . '.' . $this->quoteIdentifier(mb_strcut($table . '_' . $c['name'], 0, 59, 'UTF-8') . '_seq');
            $type = ['int2' => 'smallint', 'int4' => 'integer', 'int8' => 'bigint'][$c['typname']] ?? 'bigint';
            $this->exec('CREATE SEQUENCE ' . $sequence . ' AS ' . $type . ' OWNED BY ' . $quotedTable . '.' . $column);
            $this->exec('ALTER TABLE ' . $quotedTable . ' ALTER COLUMN ' . $column
                . ' SET DEFAULT nextval(' . $this->quoteLiteral($sequence) . '::regclass)');
        }
    }

    /** Copy all rows (generated columns are computed again) and let the sequences continue after the largest value. */
    private function copyRows(string $source, string $target, array $sourceColumns): void
    {
        $list = [];
        foreach ($sourceColumns as $c) {
            if ($c['generated'] === '') {
                $list[] = $this->quoteIdentifier($c['name']);
            }
        }
        $l = implode(', ', $list);
        $this->exec('INSERT INTO ' . $target . ' (' . $l . ') OVERRIDING SYSTEM VALUE SELECT ' . $l . ' FROM ' . $source);
        $targetOid = (int) $this->fetchValue('SELECT ?::regclass::oid', [$target]);
        foreach ($this->catalog()->rawColumns($targetOid) as $c) {
            if ($c['identity'] !== '' || PgSqlCatalog::isSerialDefault($c['default_expr'])) {
                $qc = $this->quoteIdentifier($c['name']);
                $this->fetchValue(
                    'SELECT setval(pg_get_serial_sequence(?, ?), COALESCE(MAX(' . $qc . '), 0) + 1, false) FROM ' . $target,
                    [$target, $c['name']],
                );
            }
        }
    }

    public function maintenance(array $tables, string $op): array
    {
        $op = strtolower($op);
        $ops = [
            'vacuum' => 'VACUUM',
            'analyze' => 'ANALYZE',
            'optimize' => 'VACUUM (FULL, ANALYZE)',
            'vacuum_full' => 'VACUUM (FULL, ANALYZE)',
            'vacuum_analyze' => 'VACUUM (ANALYZE)',
            'reindex' => 'REINDEX TABLE',
        ];
        if (!isset($ops[$op])) {
            throw ApiException::unsupported('Maintenance operation "' . $op . '" is not supported by PostgreSQL');
        }
        $rows = [];
        foreach ($tables as $t) {
            $sql = $ops[$op] . ' ' . $this->quoteTable((string) $t);
            try {
                $this->pdo()->exec($sql);
                $rows[] = [(string) $t, $op, 'status', 'OK'];
            } catch (\PDOException $e) {
                $rows[] = [(string) $t, $op, 'error', $e->getMessage()];
            }
        }
        return ['columns' => ['Table', 'Op', 'Msg_type', 'Msg_text'], 'rows' => $rows];
    }

    // ------------------------------------------------------------------ queries

    /** Literals, quoted names and comments, in which a "?" is no operator. */
    private const OPAQUE = '(?<![\w$])[eE]\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|\'(?:[^\']++|\'\')*+\'|"[^"]*+"'
        . '|--[^\n]*+|(?<comment>\/\*(?:[^*\/]++|(?&comment)|\*(?!\/)|\/(?!\*))*+\*\/)';
    private const DOLLAR_QUOTED = '(?<![\w$])(?<tag>\$(?:[a-zA-Z_\x80-\xFF][\w\x80-\xFF]*+)?\$).*?\k<tag>';

    /** The operators ?, ?| and ?& (jsonb) and ?- (geometry) look like placeholders to PDO, which reads "??" as "?". */
    protected function withoutPlaceholders(string $sql): string
    {
        if (strpos($sql, '?') === false) {
            return $sql;
        }
        // PDO knows dollar quotes since PHP 8.4; before, it also looks for placeholders inside.
        $opaque = self::OPAQUE . (PHP_VERSION_ID >= 80400 ? '|' . self::DOLLAR_QUOTED : '');
        return preg_replace('/(?:' . $opaque . ')(*SKIP)(*FAIL)|\?/s', '??', $sql) ?? $sql;
    }

    public function executeRaw(string $sql): PDOStatement
    {
        // The data would have to follow on the same connection, which then accepts nothing else.
        if (preg_match('/^(?:\s|--[^\n]*\n|\/\*.*?\*\/)*+COPY\b(?:' . self::OPAQUE . '|[^\'"])*?\b(?:FROM\s+STDIN|TO\s+STDOUT)\b/is', $sql)) {
            throw ApiException::unsupported('COPY … FROM STDIN and COPY … TO STDOUT only work in psql. Use Import or Export instead.');
        }
        return parent::executeRaw($sql);
    }

    public function readsCurrentTable(string $table): bool
    {
        return (bool) $this->fetchValue(
            'SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = ? AND c.relname = ? AND pg_table_is_visible(c.oid)',
            [$this->schemaName(), $table],
        );
    }

    /**
     * "(ANALYZE false)" leaves no room for an ANALYZE in $sql, which would run the statement. Only a text
     * that is an EXPLAIN itself is sent as it is. The transaction is read-only, because a rollback does not
     * undo everything (sequences) and planning alone can already call functions.
     */
    public function explain(string $sql): array
    {
        $isExplain = preg_match('/^(?:\s|--[^\n]*\n|\/\*.*?\*\/)*+EXPLAIN\b/is', $sql) === 1;
        return $this->queryAndUndo(($isExplain ? '' : 'EXPLAIN (ANALYZE false) ') . $sql, 'START TRANSACTION READ ONLY');
    }

    // ------------------------------------------------------------------ browse / editing hooks

    /** Case-insensitive search like MySQL's default collations. */
    public function likeOperator(): string
    {
        return 'ILIKE';
    }

    /**
     * Only real character types may be compared with LIKE in PostgreSQL (uuid/json/inet ~~ text
     * is an error), everything else goes through castToText().
     */
    public function isTextType(string $type): bool
    {
        return substr(rtrim($type), -2) !== '[]'
            && (bool) preg_match('/^(character varying|varchar|character|char|bpchar|text|citext|name)\b/i', trim($type));
    }

    public function isNumericType(string $type): bool
    {
        return substr(rtrim($type), -2) !== '[]'
            && (bool) preg_match('/^(smallint|integer|bigint|int[248]?|numeric|decimal|real|double precision|float[48]?|money|smallserial|serial|bigserial)\b/i', trim($type));
    }

    public function canCompareNumber(array $col, string $number): bool
    {
        return NumberRange::holds((string) $col['type'], $col['length'] ?? null, $number);
    }

    public function castToText(string $quotedColumn, array $col): ?string
    {
        $type = strtolower((string) ($col['type'] ?? ''));
        if ($type === 'bytea') {
            return null;
        }
        return 'CAST(' . $quotedColumn . ' AS text)';
    }

    /** The indexes do not contain the primary key: on large tables this could sort millions of rows per page. */
    protected function breaksTies(bool $isLarge): bool
    {
        return !$isLarge;
    }

    /** An UPDATE moves the row within the table: without an order, an edited row jumps to another page. */
    protected function sortsByKey(bool $isLarge): bool
    {
        return !$isLarge;
    }

    /** Use the planner estimate instead of COUNT(*) for big unfiltered tables. */
    protected function estimateBrowseTotal(string $table): ?int
    {
        $est = $this->fetchValue(
            "SELECT c.reltuples::bigint FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ? AND c.relkind IN ('r','p','m')",
            [$this->schemaName(), $table],
        );
        return ($est !== null && (int) $est > 500000) ? (int) $est : null;
    }

    protected function displayBinaryLiteral(string $hex): string
    {
        return "'\\x" . $hex . "'::bytea";
    }

    /**
     * lastval() is session-global (may return a value from another table's sequence) and raises
     * an error – aborting the current transaction – when no sequence was used yet. insertRow()
     * uses RETURNING instead; plain SQL editor statements get no insert_id.
     */
    protected function lastInsertIdFor(string $table): ?string
    {
        return null;
    }

    public function insertRow(string $table, array $values): array
    {
        $info = $this->cachedTableInfo($table);
        $idCol = null;
        foreach ($info['columns'] as $c) {
            if ($c['auto_increment']) {
                $idCol = $c['name'];
                break;
            }
        }
        if ($idCol === null) {
            foreach ($info['indexes'] as $ix) {
                if ($ix['primary'] && count($ix['columns']) === 1) {
                    $idCol = $ix['columns'][0];
                }
            }
        }
        [$sql, $params] = $this->buildInsertSql($table, $values);
        if ($idCol !== null) {
            $sql .= ' RETURNING ' . $this->quoteIdentifier($idCol);
        }
        $stmt = $this->run($sql, $params);
        $id = null;
        if ($idCol !== null) {
            $v = $stmt->fetchColumn();
            $id = ($v === false || $v === null) ? null : (string) $v;
        }
        $affected = $stmt->rowCount();
        $stmt->closeCursor();
        $this->forgetTableInfo();
        return ['affected' => $affected, 'insert_id' => $id];
    }

    // ------------------------------------------------------------------ server admin

    public function variables(?string $filter = null): array
    {
        $sql = 'SELECT name, current_setting(name) AS value FROM pg_settings';
        $params = [];
        if ($filter !== null && $filter !== '') {
            $sql .= " WHERE name ILIKE ? ESCAPE '\\'";
            $params[] = '%' . addcslashes($filter, '%_\\') . '%';
        }
        return array_map(static function (array $r): array {
            return ['name' => $r['name'], 'value' => $r['value']];
        }, $this->fetchAll($sql . ' ORDER BY name', $params));
    }

    public function status(): array
    {
        $out = [];
        $srv = $this->fetchOne(
            "SELECT pg_postmaster_start_time() AS started,
                    EXTRACT(EPOCH FROM (now() - pg_postmaster_start_time()))::bigint AS uptime,
                    (SELECT count(*) FROM pg_stat_activity) AS connections,
                    current_setting('max_connections') AS max_connections,
                    pg_database_size(current_database()) AS database_size,
                    (SELECT sum(xact_commit) FROM pg_stat_database) AS total_commits,
                    (SELECT sum(xact_rollback) FROM pg_stat_database) AS total_rollbacks",
        ) ?? [];
        foreach ($srv as $k => $v) {
            $out[] = ['name' => $k, 'value' => $v === null ? null : (string) $v];
        }
        $db = $this->fetchOne('SELECT * FROM pg_stat_database WHERE datname = current_database()');
        if ($db !== null) {
            foreach ($db as $k => $v) {
                if (in_array($k, ['datid', 'datname'], true)) {
                    continue;
                }
                $out[] = ['name' => 'db.' . $k, 'value' => $v === null ? null : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v)];
            }
            if (isset($db['blks_hit'], $db['blks_read']) && ((int) $db['blks_hit'] + (int) $db['blks_read']) > 0) {
                $ratio = (int) $db['blks_hit'] / ((int) $db['blks_hit'] + (int) $db['blks_read']) * 100;
                $out[] = ['name' => 'db.cache_hit_ratio', 'value' => number_format($ratio, 2) . '%'];
            }
        }
        return $out;
    }

    public function processes(): array
    {
        $backend = $this->pgVersion() >= 100000 ? 'backend_type' : "NULL::text AS backend_type";
        $st = $this->pdo()->query(
            "SELECT pid AS id, usename AS user, datname AS db, client_addr::text AS host, application_name,
                    $backend, state, wait_event_type, wait_event,
                    date_trunc('second', now() - query_start)::text AS duration,
                    backend_start::text AS started, query
             FROM pg_stat_activity ORDER BY pid",
        );
        $columns = [];
        for ($i = 0; $i < $st->columnCount(); $i++) {
            $meta = $st->getColumnMeta($i);
            $columns[] = (string) $meta['name'];
        }
        $rows = [];
        while ($r = $st->fetch(PDO::FETCH_NUM)) {
            $rows[] = array_map(function ($v) {
                return $this->normalizeValue($v);
            }, $r);
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    public function kill(string $id): void
    {
        if (!preg_match('/^\d+$/', $id)) {
            throw ApiException::badRequest('Invalid process id');
        }
        $ok = $this->fetchValue('SELECT pg_terminate_backend(?)', [(int) $id]);
        if (!$ok) {
            throw ApiException::badRequest('Could not terminate backend ' . $id);
        }
    }

    public function backendId(): ?string
    {
        return (string) $this->fetchValue('SELECT pg_backend_pid()');
    }

    /** pg_cancel_backend(): cancels the running statement only (SQLSTATE 57014 on the victim). */
    public function cancelBackend(string $id): bool
    {
        if (!ctype_digit($id)) {
            return false;
        }
        try {
            return (bool) $this->fetchValue('SELECT pg_cancel_backend(?)', [(int) $id]);
        } catch (\PDOException $e) {
            return false; // e.g. insufficient privilege for another role's backend
        }
    }

    public function users(): array
    {
        $rows = $this->fetchAll(
            "SELECT r.rolname, r.rolsuper, r.rolcanlogin, r.rolcreatedb, r.rolcreaterole, r.rolreplication,
                    r.rolconnlimit, r.rolvaliduntil::text AS valid_until,
                    (SELECT json_agg(g.rolname ORDER BY g.rolname) FROM pg_auth_members m JOIN pg_roles g ON g.oid = m.roleid
                     WHERE m.member = r.oid) AS member_of
             FROM pg_roles r
             WHERE r.rolname NOT LIKE 'pg\\_%'
             ORDER BY r.rolname",
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'user' => $r['rolname'],
                'host' => null,
                'login' => (bool) $r['rolcanlogin'],
                'is_role' => !$r['rolcanlogin'],
                'superuser' => (bool) $r['rolsuper'],
                'create_db' => (bool) $r['rolcreatedb'],
                'create_role' => (bool) $r['rolcreaterole'],
                'replication' => (bool) $r['rolreplication'],
                'connection_limit' => (int) $r['rolconnlimit'],
                'valid_until' => $r['valid_until'],
                'member_of' => PgSqlCatalog::jsonList($r['member_of']),
            ];
        }
        return $out;
    }

    public function userGrants(string $user, ?string $host): array
    {
        $r = $this->fetchOne('SELECT * FROM pg_roles WHERE rolname = ?', [$user]);
        if ($r === null) {
            throw ApiException::notFound('Role "' . $user . '" not found');
        }
        $qu = $this->quoteIdentifier($user);
        $out = ['ALTER ROLE ' . $qu . ' WITH ' . implode(' ', $this->roleAttributes($r)) . ';'];

        foreach ($this->fetchAll(
            'SELECT g.rolname, m.admin_option FROM pg_auth_members m JOIN pg_roles g ON g.oid = m.roleid
             JOIN pg_roles u ON u.oid = m.member WHERE u.rolname = ? ORDER BY g.rolname',
            [$user],
        ) as $m) {
            $out[] = 'GRANT ' . $this->quoteIdentifier($m['rolname']) . ' TO ' . $qu . ($m['admin_option'] ? ' WITH ADMIN OPTION' : '') . ';';
        }

        $out = array_merge($out, $this->grantLines($qu, 'DATABASE ', $this->fetchAll(
            'SELECT quote_ident(d.datname) AS obj, a.privilege_type, a.is_grantable
             FROM pg_database d, aclexplode(d.datacl) a, pg_roles r
             WHERE r.rolname = ? AND a.grantee = r.oid AND d.datacl IS NOT NULL ORDER BY d.datname',
            [$user],
        )));
        $out = array_merge($out, $this->grantLines($qu, 'SCHEMA ', $this->fetchAll(
            "SELECT quote_ident(n.nspname) AS obj, a.privilege_type, a.is_grantable
             FROM pg_namespace n, aclexplode(n.nspacl) a, pg_roles r
             WHERE r.rolname = ? AND a.grantee = r.oid AND n.nspacl IS NOT NULL
               AND n.nspname NOT LIKE 'pg\\_%' AND n.nspname <> 'information_schema' ORDER BY n.nspname",
            [$user],
        )));
        $out = array_merge($out, $this->grantLines($qu, 'TABLE ', $this->fetchAll(
            "SELECT quote_ident(n.nspname) || '.' || quote_ident(c.relname) AS obj, a.privilege_type, a.is_grantable
             FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace, aclexplode(c.relacl) a, pg_roles r
             WHERE r.rolname = ? AND a.grantee = r.oid AND c.relacl IS NOT NULL AND c.relkind IN ('r','p','v','m','f')
               AND n.nspname NOT LIKE 'pg\\_%' AND n.nspname <> 'information_schema' ORDER BY 1",
            [$user],
        )));
        $out = array_merge($out, $this->grantLines($qu, 'SEQUENCE ', $this->fetchAll(
            "SELECT quote_ident(n.nspname) || '.' || quote_ident(c.relname) AS obj, a.privilege_type, a.is_grantable
             FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace, aclexplode(c.relacl) a, pg_roles r
             WHERE r.rolname = ? AND a.grantee = r.oid AND c.relacl IS NOT NULL AND c.relkind = 'S'
               AND n.nspname NOT LIKE 'pg\\_%' ORDER BY 1",
            [$user],
        )));
        return $out;
    }

    /** @param array $r pg_roles row @return string[] options of ALTER ROLE … WITH */
    private function roleAttributes(array $r): array
    {
        $attrs = [
            $r['rolsuper'] ? 'SUPERUSER' : 'NOSUPERUSER',
            $r['rolcreatedb'] ? 'CREATEDB' : 'NOCREATEDB',
            $r['rolcreaterole'] ? 'CREATEROLE' : 'NOCREATEROLE',
            $r['rolinherit'] ? 'INHERIT' : 'NOINHERIT',
            $r['rolcanlogin'] ? 'LOGIN' : 'NOLOGIN',
            $r['rolreplication'] ? 'REPLICATION' : 'NOREPLICATION',
            $r['rolbypassrls'] ? 'BYPASSRLS' : 'NOBYPASSRLS',
        ];
        if ((int) $r['rolconnlimit'] !== -1) {
            $attrs[] = 'CONNECTION LIMIT ' . (int) $r['rolconnlimit'];
        }
        if ($r['rolvaliduntil'] !== null) {
            $attrs[] = 'VALID UNTIL ' . $this->quoteLiteral((string) $r['rolvaliduntil']);
        }
        return $attrs;
    }

    /**
     * GRANT statements, one per object and grant option.
     * @param array<int,array{obj:string,privilege_type:string,is_grantable:bool}> $rows obj = quoted name
     * @return string[]
     */
    private function grantLines(string $quotedRole, string $prefix, array $rows): array
    {
        $acc = [];
        foreach ($rows as $row) {
            $key = $row['obj'] . '|' . ($row['is_grantable'] ? '1' : '0');
            $acc[$key]['obj'] = $row['obj'];
            $acc[$key]['grantable'] = (bool) $row['is_grantable'];
            $acc[$key]['privs'][] = $row['privilege_type'];
        }
        $lines = [];
        foreach ($acc as $a) {
            $lines[] = 'GRANT ' . implode(', ', array_unique($a['privs'])) . ' ON ' . $prefix . $a['obj'] . ' TO ' . $quotedRole
                . ($a['grantable'] ? ' WITH GRANT OPTION' : '') . ';';
        }
        return $lines;
    }

    public function saveUser(string $user, ?string $host, ?string $password, array $grants, bool $isNew): void
    {
        if ($user === '') {
            throw ApiException::badRequest('Role name is required');
        }
        $pdo = $this->pdo();
        $qu = $this->quoteIdentifier($user);
        $pdo->beginTransaction();
        try {
            if ($isNew) {
                $sql = 'CREATE ROLE ' . $qu . ' WITH LOGIN';
                if ($password !== null && $password !== '') {
                    $sql .= ' PASSWORD ' . $this->quoteLiteral($password);
                }
                $pdo->exec($sql);
            } elseif ($password !== null && $password !== '') {
                $pdo->exec('ALTER ROLE ' . $qu . ' WITH PASSWORD ' . $this->quoteLiteral($password));
            }
            foreach ($grants as $g) {
                $g = trim((string) $g);
                if ($g !== '') {
                    $pdo->exec($g);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Drops the role together with its privileges in every database. Refuses when it owns anything, a row
     * security policy names it or it passed privileges on, because DROP OWNED would delete that as well.
     */
    public function dropUser(string $user, ?string $host): void
    {
        if ($user === (string) $this->fetchValue('SELECT current_user')) {
            throw ApiException::badRequest('Cannot drop the role you are logged in with');
        }
        $this->assertOwnsNothing($user); // before anything is revoked
        $qu = $this->quoteIdentifier($user);
        [$database, $schema] = [$this->database, $this->schemaName()];
        try {
            $databases = $this->databasesUsedBy($user);
            foreach ($databases as $name) {
                $this->select($name);
                $this->assertGrantedNothing($user);
            }
            foreach ($databases as $name) {
                $this->select($name);
                $this->assertOwnsNothing($user);
                $this->pdo()->exec('DROP OWNED BY ' . $qu);
            }
            $this->pdo()->exec('DROP ROLE ' . $qu);
        } finally {
            if ($database !== $this->database || $schema !== $this->schemaName()) {
                $this->select($database, $schema);
            }
        }
    }

    /** Databases in which the role has privileges. @return string[] */
    private function databasesUsedBy(string $user): array
    {
        return array_column($this->fetchAll(
            "SELECT DISTINCT COALESCE(d.datname, current_database()) AS name FROM pg_shdepend s LEFT JOIN pg_database d ON d.oid = s.dbid
             WHERE s.refclassid = 'pg_authid'::regclass AND s.refobjid = (SELECT oid FROM pg_roles WHERE rolname = ?) ORDER BY 1",
            [$user],
        ), 'name');
    }

    /** Checks the connected database (and the memberships of the server). */
    private function assertGrantedNothing(string $user): void
    {
        $memberships = $this->pgVersion() >= 160000
            ? ' UNION SELECT pg_get_userbyid(m.member)::text FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.grantor WHERE r.rolname = ?'
            : '';
        $grantees = array_column($this->fetchAll(
            "SELECT CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE pg_get_userbyid(a.grantee)::text END AS name
             FROM pg_roles r, (
                SELECT relacl AS acl FROM pg_class UNION ALL SELECT attacl FROM pg_attribute UNION ALL SELECT nspacl FROM pg_namespace
                UNION ALL SELECT proacl FROM pg_proc UNION ALL SELECT typacl FROM pg_type UNION ALL SELECT datacl FROM pg_database
             ) o CROSS JOIN LATERAL aclexplode(o.acl) a
             WHERE o.acl IS NOT NULL AND r.rolname = ? AND a.grantor = r.oid AND a.grantee <> r.oid" . ($memberships ?: ' GROUP BY 1') . ' ORDER BY 1',
            $memberships ? [$user, $user] : [$user],
        ), 'name');
        if ($grantees) {
            throw new ApiException('Role "' . $user . '" passed privileges on to ' . implode(', ', $grantees) . ' (database "' . $this->database
                . '"). Revoke its privileges in the privileges editor first: that shows what the others lose.', 'in_use', 409);
        }
    }

    private function assertOwnsNothing(string $user): void
    {
        // 'o' owner, 'r' named in a policy; default privileges have the role as "owner" but are no object
        $owned = array_column($this->fetchAll(
            "SELECT CASE WHEN s.dbid = 0 THEN pg_describe_object(MIN(s.classid), MIN(s.objid), 0) ELSE quote_ident(d.datname) || ' (' || COUNT(*) || ')' END AS what
             FROM pg_shdepend s LEFT JOIN pg_database d ON d.oid = s.dbid
             WHERE s.refclassid = 'pg_authid'::regclass AND s.refobjid = (SELECT oid FROM pg_roles WHERE rolname = ?)
               AND s.deptype IN ('o', 'r') AND s.classid <> 'pg_default_acl'::regclass
             GROUP BY s.dbid, d.datname, CASE WHEN s.dbid = 0 THEN s.classid END, CASE WHEN s.dbid = 0 THEN s.objid END ORDER BY 1",
            [$user],
        ), 'what');
        if ($owned) {
            throw new ApiException('Role "' . $user . '" owns objects or is named in row security policies: ' . implode(', ', $owned)
                . '. Give them to another role (REASSIGN OWNED BY … TO … in each database) or drop them first.', 'in_use', 409);
        }
    }

    public function collations(): array
    {
        $default = $this->fetchValue('SELECT datcollate FROM pg_database WHERE datname = current_database()');
        $rows = $this->fetchAll(
            "SELECT collname AS name, pg_encoding_to_char(collencoding) AS charset, collcollate
             FROM pg_collation
             WHERE collencoding = -1 OR collencoding = pg_char_to_encoding(current_setting('server_encoding'))
             ORDER BY collname",
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'name' => $r['name'],
                'charset' => $r['charset'] === '' ? null : $r['charset'],
                'default' => $default !== null && ($r['collcollate'] === $default || $r['name'] === $default),
            ];
        }
        return $out;
    }

    public function charsets(): array
    {
        $server = (string) $this->fetchValue("SELECT current_setting('server_encoding')");
        $rows = $this->fetchAll(
            "SELECT DISTINCT pg_encoding_to_char(i) AS name FROM generate_series(0, 64) AS s(i)
             WHERE pg_encoding_to_char(i) <> '' ORDER BY 1",
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'name' => $r['name'],
                'description' => $r['name'] === $server ? 'server encoding' : null,
                'default_collation' => null,
            ];
        }
        return $out;
    }

    public function engines(): array
    {
        throw ApiException::unsupported('PostgreSQL has no storage engines');
    }

    public function dataTypes(): array
    {
        $types = [
            'Numeric' => ['smallint', 'integer', 'bigint', 'numeric', 'real', 'double precision',
                'smallserial', 'serial', 'bigserial', 'money'],
            'String' => ['character varying', 'character', 'text', 'citext'],
            'Date/Time' => ['date', 'time without time zone', 'time with time zone', 'timestamp without time zone',
                'timestamp with time zone', 'interval'],
            'Boolean' => ['boolean'],
            'Binary' => ['bytea', 'bit', 'bit varying'],
            'JSON' => ['json', 'jsonb', 'jsonpath'],
            'UUID' => ['uuid'],
            'Network' => ['inet', 'cidr', 'macaddr', 'macaddr8'],
            'Geometric' => ['point', 'line', 'lseg', 'box', 'path', 'polygon', 'circle'],
            'Range' => ['int4range', 'int8range', 'numrange', 'tsrange', 'tstzrange', 'daterange'],
            'Text search' => ['tsvector', 'tsquery'],
            'Array' => ['integer[]', 'bigint[]', 'text[]', 'character varying[]', 'numeric[]', 'boolean[]',
                'uuid[]', 'jsonb[]', 'timestamp with time zone[]'],
            'Other' => ['xml', 'oid', 'pg_lsn', 'txid_snapshot'],
        ];
        try {
            $user = $this->fetchAll(
                "SELECT format_type(t.oid, NULL) AS name FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace
                 LEFT JOIN pg_class c ON c.oid = t.typrelid
                 WHERE n.nspname NOT IN ('pg_catalog', 'information_schema') AND n.nspname NOT LIKE 'pg\\_%'
                   AND (t.typtype IN ('e', 'd', 'r') OR (t.typtype = 'c' AND c.relkind = 'c'))
                   AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_type'::regclass
                                   AND d.objid = t.oid AND d.deptype = 'e')
                 ORDER BY 1",
            );
            $names = array_values(array_unique(array_map(static function (array $r): string {
                return (string) $r['name'];
            }, $user)));
            if ($names) {
                $types['User-defined'] = $names;
            }
        } catch (\PDOException $e) {
            // ignore
        }
        return $types;
    }

    public function completionWords(): array
    {
        $keywords = ['SELECT', 'FROM', 'WHERE', 'AND', 'OR', 'NOT', 'IN', 'IS', 'NULL', 'LIKE', 'ILIKE', 'SIMILAR TO',
            'BETWEEN', 'EXISTS', 'ANY', 'ALL', 'SOME', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'FULL', 'OUTER', 'CROSS',
            'LATERAL', 'NATURAL', 'ON', 'USING', 'GROUP BY', 'HAVING', 'ORDER BY', 'ASC', 'DESC', 'NULLS FIRST',
            'NULLS LAST', 'LIMIT', 'OFFSET', 'FETCH', 'UNION', 'INTERSECT', 'EXCEPT', 'DISTINCT', 'DISTINCT ON', 'AS',
            'WITH', 'RECURSIVE', 'INSERT INTO', 'VALUES', 'DEFAULT VALUES', 'RETURNING', 'ON CONFLICT', 'DO NOTHING',
            'DO UPDATE SET', 'UPDATE', 'SET', 'DELETE FROM', 'TRUNCATE', 'RESTART IDENTITY', 'CASCADE', 'RESTRICT',
            'CREATE', 'ALTER', 'DROP', 'TABLE', 'VIEW', 'MATERIALIZED VIEW', 'INDEX', 'CONCURRENTLY', 'SEQUENCE',
            'SCHEMA', 'DATABASE', 'FUNCTION', 'PROCEDURE', 'TRIGGER', 'TYPE', 'DOMAIN', 'EXTENSION', 'ROLE', 'USER',
            'GRANT', 'REVOKE', 'PRIMARY KEY', 'FOREIGN KEY', 'REFERENCES', 'UNIQUE', 'CHECK', 'CONSTRAINT',
            'NOT NULL', 'DEFAULT', 'GENERATED ALWAYS AS IDENTITY', 'GENERATED BY DEFAULT AS IDENTITY', 'STORED',
            'COLLATE', 'IF EXISTS', 'IF NOT EXISTS', 'ADD COLUMN', 'DROP COLUMN', 'ALTER COLUMN', 'RENAME TO',
            'RENAME COLUMN', 'COMMENT ON', 'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'EXPLAIN', 'ANALYZE', 'VACUUM',
            'REINDEX', 'CLUSTER', 'COPY', 'CASE', 'WHEN', 'THEN', 'ELSE', 'END', 'CAST', 'OVER', 'PARTITION BY',
            'WINDOW', 'FILTER', 'WITHIN GROUP', 'LANGUAGE', 'RETURNS', 'SECURITY DEFINER', 'TRUE', 'FALSE',
            'CURRENT_DATE', 'CURRENT_TIME', 'CURRENT_TIMESTAMP', 'CURRENT_USER', 'SESSION_USER', 'LOCALTIMESTAMP'];
        $functions = ['abs', 'ceil', 'floor', 'round', 'trunc', 'mod', 'power', 'sqrt', 'random', 'greatest', 'least',
            'coalesce', 'nullif', 'length', 'char_length', 'lower', 'upper', 'initcap', 'trim', 'btrim', 'ltrim',
            'rtrim', 'substring', 'substr', 'position', 'strpos', 'replace', 'translate', 'concat', 'concat_ws',
            'format', 'left', 'right', 'lpad', 'rpad', 'repeat', 'reverse', 'split_part', 'string_agg',
            'regexp_replace', 'regexp_matches', 'regexp_split_to_table', 'regexp_split_to_array', 'md5', 'encode',
            'decode', 'to_char', 'to_date', 'to_timestamp', 'to_number', 'now', 'clock_timestamp', 'age',
            'date_trunc', 'date_part', 'extract', 'make_date', 'make_interval', 'justify_interval', 'count', 'sum',
            'avg', 'min', 'max', 'array_agg', 'json_agg', 'jsonb_agg', 'json_object_agg', 'jsonb_object_agg',
            'bool_and', 'bool_or', 'every', 'stddev', 'variance', 'percentile_cont', 'percentile_disc', 'mode',
            'row_number', 'rank', 'dense_rank', 'percent_rank', 'cume_dist', 'ntile', 'lag', 'lead', 'first_value',
            'last_value', 'nth_value', 'array_length', 'array_append', 'array_prepend', 'array_cat',
            'array_position', 'array_remove', 'array_to_string', 'string_to_array', 'unnest', 'cardinality',
            'generate_series', 'json_build_object', 'jsonb_build_object', 'json_build_array', 'jsonb_build_array',
            'to_json', 'to_jsonb', 'jsonb_set', 'jsonb_insert', 'jsonb_pretty', 'jsonb_each', 'jsonb_each_text',
            'jsonb_array_elements', 'jsonb_array_elements_text', 'jsonb_typeof', 'jsonb_strip_nulls',
            'jsonb_path_query', 'json_extract_path_text', 'gen_random_uuid', 'nextval', 'currval', 'setval',
            'lastval', 'pg_get_serial_sequence', 'current_database', 'current_schema', 'version', 'pg_typeof',
            'pg_size_pretty', 'pg_total_relation_size', 'pg_relation_size', 'pg_database_size', 'pg_sleep',
            'pg_cancel_backend', 'pg_terminate_backend', 'to_tsvector', 'to_tsquery', 'plainto_tsquery',
            'websearch_to_tsquery', 'ts_rank', 'ts_headline'];
        return $this->mergeWords(parent::completionWords(), $keywords, array_map('strtoupper', $functions));
    }

    /** Before version 12 the server either rounds floats to 15 digits or writes 0.1 as 0.10000000000000001. */
    public function sendsLongFloats(): bool
    {
        return $this->pgVersion() < 120000;
    }

    /** The shortest number that is the same float, as newer servers send it; other types stay as they are. */
    public static function shortFloat(string $number, string $type): string
    {
        $formats = ['float8' => [15, 17, 'e'], 'double precision' => [15, 17, 'e'], 'float4' => [6, 9, 'g'], 'real' => [6, 9, 'g']];
        if (!isset($formats[$type]) || !is_numeric($number)) {
            return $number;
        }
        [$digits, $most, $format] = $formats[$type];
        for (; $digits < $most; $digits++) {
            $short = sprintf('%.' . $digits . 'G', (float) $number);
            if (pack($format, (float) $short) === pack($format, (float) $number)) {
                return strlen($short) < strlen($number) ? $short : $number;
            }
        }
        return $number;
    }

    public function normalizeValue($value, ?string $type = null)
    {
        if (is_resource($value)) {
            $value = stream_get_contents($value);
            if ($value === false) {
                return null;
            }
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_string($value) && $type !== null && $this->sendsLongFloats()) {
            $value = self::shortFloat($value, $type);
        }
        // Only bytea is binary: PostgreSQL sends point, polygon, … as text.
        return parent::normalizeValue($value, $type === 'bytea' ? $type : null);
    }
}
