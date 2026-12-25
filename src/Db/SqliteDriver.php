<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;
use PDO;

/**
 * SQLite 3 (pdo_sqlite). One file = one database. Path validation (allowed directories)
 * is the controller's job; this driver only refuses non-existing files unless
 * params['create'] is truthy.
 *
 * Notes:
 *  - Foreign key names are synthetic ("fk_<cols>"), SQLite does not expose constraint names.
 *  - The primary key index is always reported as name "PRIMARY" (drop_index "PRIMARY" works).
 *  - buildAlterTable() uses native ALTER TABLE where possible, otherwise the 12-step rebuild
 *    (PRAGMA foreign_keys=OFF; BEGIN; … COMMIT; PRAGMA foreign_keys=ON). The statements
 *    must be executed in order on the same connection.
 *  - TableDefinition.options may contain without_rowid / strict (bool).
 */
class SqliteDriver extends AbstractPdoDriver
{
    private string $file = '';
    /** Between the BEGIN and COMMIT of a table rebuild, see query(). */
    private bool $inRebuild = false;

    public static function id(): string
    {
        return 'sqlite';
    }

    public static function label(): string
    {
        return 'SQLite 3';
    }

    public static function isAvailable(): bool
    {
        return extension_loaded('pdo_sqlite');
    }

    public static function defaultPort(): ?int
    {
        return null;
    }

    protected function buildDsn(array $params): string
    {
        return 'sqlite:' . $this->file;
    }

    protected function pdoClass(): string
    {
        return SqlitePdo::class;
    }

    public function connect(array $params): void
    {
        $file = (string) ($params['file'] ?? ($params['database'] ?? ''));
        if ($file === '' || strpos($file, "\0") !== false) {
            throw new \PDOException('No SQLite database file given');
        }
        if (!is_file($file) && empty($params['create'])) {
            throw new \PDOException('SQLite database file not found: ' . basename($file));
        }
        $this->file = $file;
        unset($params['user'], $params['password']);
        parent::connect($params);
        $this->database = basename($file);
    }

    protected function pdoOptions(array $params): array
    {
        // PHP >= 8.1: open the file read-only at the OS level (the flag must be given up front).
        $flags = PdoAttr::get('Sqlite', 'ATTR_OPEN_FLAGS');
        $readOnly = PdoAttr::get('Sqlite', 'OPEN_READONLY');
        if ($this->readOnly && $flags !== null && $readOnly !== null) {
            return [$flags => $readOnly];
        }
        return [];
    }

    protected function applyReadOnly(bool $readOnly): void
    {
        // Works on every PHP version; PRAGMA is rejected by ReadOnlyGuard so it cannot be undone.
        $this->exec('PRAGMA query_only = ' . ($readOnly ? 'ON' : 'OFF'));
    }

    protected function afterConnect(array $params): void
    {
        $this->exec('PRAGMA foreign_keys = ON');
        $this->exec('PRAGMA busy_timeout = ' . ($this->connectTimeout() * 1000));
        SqliteNumbers::register($this->pdo());
    }

    protected function browseRows(string $sql, array $params, array $columns): array
    {
        $names = array_map([$this, 'quoteIdentifier'], array_column($columns, 'name'));
        return parent::browseRows(SqliteNumbers::select($sql, '*', $names), $params, $columns);
    }

    /** Floats are bound as text, which a column without a type does not convert. */
    protected function keyPlaceholder($value): string
    {
        return is_float($value) ? 'CAST(? AS REAL)' : '?';
    }

    protected function browseRow(array $row, int $columns): array
    {
        return SqliteNumbers::decode($row, $columns);
    }

    public function select(?string $database, ?string $schema = null): void
    {
        // single-file database: nothing to switch
        $this->schema = null;
        $this->tableInfoCache = [];
    }

    public function quoteTable(string $table): string
    {
        return $this->quoteIdentifier($table);
    }

    /** Library version (or the simulated one, see simulateServerVersion()). */
    public function sqliteVersion(): string
    {
        return $this->serverVersion();
    }

    protected function rawServerVersion(): string
    {
        return (string) $this->fetchValue('SELECT sqlite_version()');
    }

    public function capabilities(): array
    {
        return [
            'schemas' => false,
            'users' => false,
            'processes' => false,
            'variables' => true,
            'status' => false,
            'engines' => false,
            'collations' => true,
            'charsets' => false,
            'routines' => false,
            'triggers' => true,
            'events' => false,
            'foreign_keys' => true,
            'alter_column' => true,
            'drop_column' => true,
            'rename_table' => true,
            'copy_table' => true,
            'unsigned' => false,
            'auto_increment' => true,
            'comments' => false,
            'maintenance' => true,
            'explain' => true,
            'create_database' => false,
            'kill' => false,
            'cancel' => false,
            'db_alter' => true,
            'db_copy' => false,
            'db_rename' => false,
            'monitor' => false,
            'index_usage' => false,
            // version dependent (3.22 is the supported minimum; older features use the rebuild path)
            'check_constraints' => true,
            'rename_column' => $this->versionAtLeast('3.25.0'),      // else: table rebuild
            'drop_column_native' => $this->versionAtLeast('3.35.0'), // else: table rebuild
            'upsert' => $this->versionAtLeast('3.24.0'),
            'window_functions' => $this->versionAtLeast('3.25.0'),
            'generated_columns' => $this->versionAtLeast('3.31.0'),
            'returning' => $this->versionAtLeast('3.35.0'),
            'strict_tables' => $this->versionAtLeast('3.37.0'),
        ];
    }

    public function serverInfo(): array
    {
        return [
            'name' => 'SQLite',
            'version' => $this->sqliteVersion(),
            'version_comment' => 'file ' . basename($this->file),
            'host' => basename($this->file),
            'user' => null,
            'charset' => (string) $this->fetchValue('PRAGMA encoding'),
            'uptime' => null,
            'driver' => 'sqlite',
        ] + $this->versionSupport();
    }

    public function listDatabases(): array
    {
        $n = (int) $this->fetchValue("SELECT COUNT(*) FROM sqlite_master WHERE type IN ('table','view') AND name NOT LIKE 'sqlite!_%' ESCAPE '!'");
        clearstatcache(true, $this->file);
        return [[
            'name' => basename($this->file),
            'collation' => null,
            'tables' => $n,
            'size' => is_file($this->file) ? (int) filesize($this->file) : null,
        ]];
    }

    // ------------------------------------------------------------------ database settings

    /** PRAGMA values db.alter may set (anything else is refused). */
    public const PRAGMA_WHITELIST = [
        'journal_mode' => ['delete', 'truncate', 'persist', 'wal'],
        'foreign_keys' => 'bool',
        'auto_vacuum' => ['none', 'full', 'incremental'],
        'user_version' => 'int32',
    ];

    private const AUTO_VACUUM_NAMES = [0 => 'none', 1 => 'full', 2 => 'incremental'];

    /** @return array<string,mixed> current PRAGMA values used by the settings page */
    private function pragmaValues(): array
    {
        $get = function (string $p) {
            $v = $this->fetchValue('PRAGMA ' . $p);
            return $v === null ? null : $v;
        };
        return [
            'page_size' => (int) $get('page_size'),
            'page_count' => (int) $get('page_count'),
            'freelist_count' => (int) $get('freelist_count'),
            'journal_mode' => strtolower((string) $get('journal_mode')),
            'foreign_keys' => (bool) (int) $get('foreign_keys'),
            'auto_vacuum' => self::AUTO_VACUUM_NAMES[(int) $get('auto_vacuum')] ?? 'none',
            'user_version' => (int) $get('user_version'),
            'application_id' => (int) $get('application_id'),
            'encoding' => (string) $get('encoding'),
        ];
    }

    public function databaseInfo(string $name): array
    {
        clearstatcache(true, $this->file);
        $tables = (int) $this->fetchValue("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite!_%' ESCAPE '!'");
        $views = (int) $this->fetchValue("SELECT COUNT(*) FROM sqlite_master WHERE type = 'view'");
        return [
            'driver' => 'sqlite',
            'name' => basename($this->file),
            'file' => $this->file,
            'size' => is_file($this->file) ? (int) filesize($this->file) : null,
            'writable' => is_writable($this->file) && is_writable(dirname($this->file)),
            'sqlite_version' => $this->sqliteVersion(),
            'settings' => $this->pragmaValues(),
            'table_count' => $tables,
            'view_count' => $views,
        ];
    }

    public function buildAlterDatabase(string $name, array $changes): array
    {
        return $this->planAlterDatabase($changes, $this->pragmaValues());
    }

    /**
     * Pure SQL generation: whitelisted PRAGMAs (values never interpolated unchecked) and an
     * optional VACUUM (needed for an auto_vacuum switch between NONE and FULL/INCREMENTAL).
     * @param array<string,mixed> $current pragma values (pragmaValues() shape)
     * @return array{sql:string[],warnings:string[]}
     */
    public function planAlterDatabase(array $changes, array $current = []): array
    {
        $values = new DatabaseChanges($changes, ['pragmas', 'vacuum']);
        $pragmas = $changes['pragmas'] ?? [];
        if (!is_array($pragmas)) {
            throw ApiException::badRequest('Invalid value for pragmas');
        }
        $sql = [];
        $warnings = [];
        $autoVacuumChanged = false;
        foreach ($pragmas as $name => $value) {
            $name = (string) $name;
            if (!isset(self::PRAGMA_WHITELIST[$name])) {
                throw ApiException::badRequest('PRAGMA not allowed here: ' . $name);
            }
            $lit = self::pragmaLiteral($name, $value);
            if ($name === 'auto_vacuum') {
                $was = (string) ($current['auto_vacuum'] ?? 'none');
                $autoVacuumChanged = strtolower($lit) !== $was && ($lit === 'NONE' || $was === 'none');
            }
            $sql[] = 'PRAGMA ' . $name . ' = ' . $lit;
            if ($name === 'foreign_keys') {
                $warnings[] = 'sqlite_foreign_keys_per_connection';
            }
            if ($name === 'journal_mode' && $lit === 'WAL') {
                $warnings[] = 'sqlite_wal_files';
            }
        }
        if ($values->bool('vacuum')) {
            $sql[] = 'VACUUM';
            $warnings[] = 'sqlite_vacuum_rewrites';
        } elseif ($autoVacuumChanged) {
            $warnings[] = 'sqlite_auto_vacuum_needs_vacuum';
        }
        return ['sql' => $sql, 'warnings' => array_values(array_unique($warnings))];
    }

    /**
     * SQL literal of a whitelisted PRAGMA value.
     * @param mixed $value
     */
    private static function pragmaLiteral(string $name, $value): string
    {
        $rule = self::PRAGMA_WHITELIST[$name];
        if (is_array($rule)) {
            $v = is_string($value) ? strtolower(trim($value)) : '';
            if (!in_array($v, $rule, true)) {
                throw ApiException::badRequest('Invalid value for ' . $name . ' (allowed: ' . implode(', ', $rule) . ')');
            }
            return strtoupper($v);
        }
        $values = new DatabaseChanges([$name => $value], [$name]);
        $v = $rule === 'bool' ? $values->bool($name) : $values->int($name, -2147483648, 2147483647);
        if ($v === null) {
            throw ApiException::badRequest('Invalid value for ' . $name);
        }
        return is_bool($v) ? ($v ? 'ON' : 'OFF') : (string) $v;
    }

    // ------------------------------------------------------------------ objects

    /** Path of the open database file. */
    public function databaseFile(): string
    {
        return $this->file;
    }

    /** Not kept: a reference back to the driver would delay closing the file until garbage collection. */
    private function catalog(): SqliteCatalog
    {
        return new SqliteCatalog($this);
    }

    public function listTables(): array
    {
        return $this->catalog()->listTables();
    }

    public function indexCatalog(): array
    {
        return $this->catalog()->indexCatalog();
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
        return $this->catalog()->createStatement($name, $type);
    }

    // ------------------------------------------------------------------ browse helpers

    public function castToText(string $quotedColumn, array $col): ?string
    {
        if (preg_match('/blob/i', (string) ($col['type'] ?? ''))) {
            return null;
        }
        return $quotedColumn; // LIKE converts any value to text
    }

    public function isTextType(string $type): bool
    {
        return $type === '' || parent::isTextType($type);
    }

    protected function supportsMultipleRowsets(): bool
    {
        return false;
    }

    public function readsCurrentTable(string $table): bool
    {
        return !$this->fetchValue('SELECT 1 FROM sqlite_temp_master WHERE name = ? COLLATE NOCASE', [$table]);
    }

    public function explain(string $sql): array
    {
        return $this->query('EXPLAIN QUERY PLAN ' . $sql, 10000);
    }

    /**
     * Same as the base implementation, plus: if a statement of a table rebuild (as produced by
     * buildAlterTable) fails, the rebuild transaction is rolled back and foreign keys re-enabled,
     * so the connection is left in a clean state.
     */
    public function query(string $sql, int $limit): array
    {
        $trim = trim($sql);
        if (strpos($trim, SqliteTableRebuild::MARKER) !== false && preg_match('/^BEGIN\b/i', $trim)) {
            $this->inRebuild = true;
        } elseif ($this->inRebuild && preg_match('/^(COMMIT|END|ROLLBACK)\b/i', $trim)) {
            $this->inRebuild = false;
        }
        try {
            return parent::query($sql, $limit);
        } catch (\Throwable $e) {
            if ($this->inRebuild) {
                $this->inRebuild = false;
                try {
                    $this->exec('ROLLBACK');
                } catch (\Throwable $e2) {
                }
                try {
                    $this->exec('PRAGMA legacy_alter_table = OFF');
                    $this->exec('PRAGMA foreign_keys = ON');
                } catch (\Throwable $e2) {
                }
            }
            throw $e;
        }
    }

    // ------------------------------------------------------------------ DDL

    /** Empty in-memory database with the same definitions, to see what a schema change makes of them. */
    public function schemaCopy(): self
    {
        $copy = new self();
        $copy->connect(['file' => ':memory:', 'create' => true]);
        $rows = $this->fetchAll("SELECT sql FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite!_%' ESCAPE '!'
            ORDER BY CASE type WHEN 'table' THEN 0 WHEN 'view' THEN 1 WHEN 'index' THEN 2 ELSE 3 END, rowid");
        foreach ($rows as $row) {
            try {
                $copy->exec((string) $row['sql']);
            } catch (\PDOException $e) {
                // tables a virtual table has already created, or objects this SQLite cannot create
            }
        }
        return $copy;
    }

    public function buildCreateTable(array $definition): array
    {
        return (new SqliteTableDdl($this))->buildCreateTable($definition);
    }

    public function buildAlterTable(string $table, array $spec): array
    {
        return (new SqliteTableDdl($this))->buildAlterTable($table, $spec);
    }

    // ------------------------------------------------------------------ table ops

    public function truncateTable(string $table): void
    {
        $this->assertNoRowsFollow($table);
        $this->exec('DELETE FROM ' . $this->quoteIdentifier($table));
        if ($this->catalog()->hasTable('sqlite_sequence')) {
            $this->run('DELETE FROM sqlite_sequence WHERE name = ?', [$table]);
        }
    }

    /** SQLite has only DELETE for this, whose foreign key actions would change other tables too. */
    private function assertNoRowsFollow(string $table): void
    {
        foreach ($this->tableInfo($table)['referenced_by'] as $fk) {
            $hasAction = in_array(strtoupper((string) $fk['on_delete']), ['CASCADE', 'SET NULL', 'SET DEFAULT'], true);
            if (!$hasAction || strcasecmp((string) $fk['table'], $table) === 0) {
                continue;
            }
            $isSet = implode(' AND ', array_map(fn(string $c): string => $this->quoteIdentifier($c) . ' IS NOT NULL', $fk['columns']));
            if ($this->fetchValue('SELECT 1 FROM ' . $this->quoteIdentifier($fk['table']) . ' WHERE ' . $isSet . ' LIMIT 1') !== null) {
                throw ApiException::badRequest('Cannot truncate "' . $table . '": rows of "' . $fk['table'] . '" refer to it (ON DELETE ' . strtoupper((string) $fk['on_delete']) . '). Empty that table first.');
            }
        }
    }

    public function renameTable(string $table, string $newName): void
    {
        $row = $this->catalog()->masterRow($table, ['table', 'view']);
        if ($row === null) {
            throw $this->notFound('Table ' . $table);
        }
        if ($row['type'] === 'view') {
            throw $this->unsupported('Renaming views');
        }
        parent::renameTable($table, $newName);
    }

    public function copyTable(string $table, string $newName, bool $withData, ?string $targetDb = null): void
    {
        if ($targetDb !== null && $targetDb !== '' && $targetDb !== $this->database) {
            throw $this->unsupported('Copying to another database');
        }
        $row = $this->catalog()->masterRow($table, ['table', 'view']);
        if ($row === null) {
            throw $this->notFound('Table ' . $table);
        }
        if ($row['type'] === 'view') {
            throw $this->unsupported('Copying views');
        }
        $sql = (string) $row['sql'];
        $open = SqliteCreateTableParser::findTopLevel($sql, '(');
        if ($open === null) {
            throw $this->unsupported('Copying this table');
        }
        $create = 'CREATE TABLE ' . $this->quoteIdentifier($newName) . ' ' . SqliteCreateTableParser::withRenamedReferences(substr($sql, $open), $table, $newName);
        $info = $this->tableInfo($table);
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $this->exec($create);
            if ($withData) {
                $cols = [];
                foreach ($info['columns'] as $c) {
                    if ($c['generated'] === null) {
                        $cols[] = $this->quoteIdentifier($c['name']);
                    }
                }
                $list = implode(', ', $cols);
                $this->exec('INSERT INTO ' . $this->quoteIdentifier($newName) . ' (' . $list . ') SELECT ' . $list . ' FROM ' . $this->quoteIdentifier($table));
            }
            foreach ($info['indexes'] as $ix) {
                if ($ix['origin'] !== 'c') {
                    continue;
                }
                // columns, expressions and WHERE as they were written
                $definition = (string) ($this->catalog()->masterRow($ix['name'], ['index'])['sql'] ?? '');
                $this->exec('CREATE ' . ($ix['unique'] ? 'UNIQUE ' : '') . 'INDEX ' . $this->quoteIdentifier($newName . '_' . $ix['name'])
                    . ' ON ' . $this->quoteIdentifier($newName) . ' ' . substr($definition, (int) SqliteCreateTableParser::findTopLevel($definition, '(')));
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $this->forgetTableInfo();
    }

    public function maintenance(array $tables, string $op): array
    {
        $op = strtolower($op);
        $rows = [];
        $columns = ['Table', 'Op', 'Msg_type', 'Msg_text'];
        switch ($op) {
            case 'vacuum':
                $this->exec('VACUUM');
                $rows[] = [basename($this->file), 'vacuum', 'status', 'OK'];
                break;
            case 'optimize':
                $this->exec('PRAGMA optimize');
                $rows[] = [basename($this->file), 'optimize', 'status', 'OK'];
                break;
            case 'analyze':
                foreach ($tables ?: [null] as $t) {
                    $this->exec('ANALYZE' . ($t !== null ? ' ' . $this->quoteIdentifier((string) $t) : ''));
                    $rows[] = [$t ?? basename($this->file), 'analyze', 'status', 'OK'];
                }
                break;
            case 'check':
            case 'integrity_check':
            case 'quick_check':
                $pragma = $op === 'quick_check' ? 'quick_check' : 'integrity_check';
                if (version_compare($this->sqliteVersion(), '3.33.0', '<')) {
                    $tables = []; // checks only the whole file
                }
                foreach ($tables ?: [null] as $t) {
                    $sql = 'PRAGMA ' . $pragma . ($t !== null ? '(' . $this->quoteLiteral((string) $t) . ')' : '');
                    $res = $this->pdo()->query($sql)->fetchAll(PDO::FETCH_NUM);
                    foreach ($res as $r) {
                        $msg = (string) $r[0];
                        $rows[] = [$t ?? basename($this->file), 'check', $msg === 'ok' ? 'status' : 'error', $msg === 'ok' ? 'OK' : $msg];
                    }
                }
                break;
            default:
                throw $this->unsupported('Maintenance operation ' . $op);
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    // ------------------------------------------------------------------ "server"

    public function variables(?string $filter = null): array
    {
        $pragmas = ['application_id', 'auto_vacuum', 'automatic_index', 'busy_timeout', 'cache_size',
            'cache_spill', 'cell_size_check', 'checkpoint_fullfsync', 'defer_foreign_keys', 'encoding',
            'foreign_keys', 'freelist_count', 'fullfsync', 'hard_heap_limit', 'ignore_check_constraints',
            'journal_mode', 'journal_size_limit', 'legacy_alter_table', 'locking_mode', 'max_page_count',
            'mmap_size', 'page_count', 'page_size', 'query_only', 'read_uncommitted', 'recursive_triggers',
            'reverse_unordered_selects', 'schema_version', 'secure_delete', 'soft_heap_limit', 'synchronous',
            'temp_store', 'threads', 'trusted_schema', 'user_version', 'wal_autocheckpoint'];
        $out = [['name' => 'sqlite_version', 'value' => $this->sqliteVersion()]];
        foreach ($pragmas as $p) {
            try {
                $v = $this->pdo()->query('PRAGMA ' . $p)->fetchColumn();
            } catch (\PDOException $e) {
                continue;
            }
            if ($v === false) {
                continue;
            }
            $out[] = ['name' => $p, 'value' => (string) $v];
        }
        try {
            $opts = $this->pdo()->query('PRAGMA compile_options')->fetchAll(PDO::FETCH_COLUMN);
            $out[] = ['name' => 'compile_options', 'value' => implode(' ', $opts)];
        } catch (\PDOException $e) {
        }
        return $this->filterNameValue($out, $filter);
    }

    public function collations(): array
    {
        $out = [];
        foreach ($this->pdo()->query('PRAGMA collation_list')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['name' => $r['name'], 'charset' => null, 'default' => $r['name'] === 'BINARY'];
        }
        usort($out, function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });
        return $out;
    }

    public function dataTypes(): array
    {
        return [
            'Affinity' => ['INTEGER', 'REAL', 'TEXT', 'BLOB', 'NUMERIC', 'ANY'],
            'Numeric' => ['INT', 'BIGINT', 'SMALLINT', 'TINYINT', 'DECIMAL', 'DOUBLE', 'FLOAT', 'BOOLEAN'],
            'String' => ['VARCHAR', 'CHAR', 'CLOB', 'JSON'],
            'Date and time' => ['DATE', 'DATETIME', 'TIMESTAMP', 'TIME'],
        ];
    }

    public function completionWords(): array
    {
        return $this->mergeWords(parent::completionWords(), [
            'PRAGMA', 'VACUUM', 'ATTACH', 'DETACH', 'DATABASE', 'AUTOINCREMENT', 'WITHOUT', 'ROWID',
            'STRICT', 'GLOB', 'REGEXP', 'MATCH', 'ESCAPE', 'COLLATE', 'NOCASE', 'RTRIM', 'BINARY',
            'CONFLICT', 'REPLACE', 'IGNORE', 'ABORT', 'FAIL', 'INSTEAD', 'OF', 'EACH', 'ROW', 'FOR',
            'TEMP', 'TEMPORARY', 'VIRTUAL', 'GENERATED', 'ALWAYS', 'STORED', 'RETURNING', 'UPSERT',
            'NOTHING', 'DO', 'INDEXED', 'REINDEX', 'ANALYZE', 'QUERY', 'PLAN', 'DEFERRABLE', 'INITIALLY',
            'DEFERRED', 'IMMEDIATE', 'EXCLUSIVE', 'SAVEPOINT', 'RELEASE',
        ], [
            'IFNULL', 'IIF', 'INSTR', 'SUBSTR', 'PRINTF', 'FORMAT', 'QUOTE', 'HEX', 'UNHEX', 'RANDOM',
            'RANDOMBLOB', 'ZEROBLOB', 'TYPEOF', 'UNICODE', 'CHAR', 'GLOB', 'LIKELIHOOD', 'LIKELY',
            'UNLIKELY', 'LAST_INSERT_ROWID', 'CHANGES', 'TOTAL_CHANGES', 'SQLITE_VERSION', 'DATE', 'TIME',
            'DATETIME', 'JULIANDAY', 'UNIXEPOCH', 'STRFTIME', 'GROUP_CONCAT', 'STRING_AGG', 'TOTAL',
            'JSON', 'JSON_ARRAY', 'JSON_OBJECT', 'JSON_EXTRACT', 'JSON_INSERT', 'JSON_REPLACE', 'JSON_SET',
            'JSON_REMOVE', 'JSON_TYPE', 'JSON_VALID', 'JSON_EACH', 'JSON_TREE', 'JSON_GROUP_ARRAY',
            'JSON_GROUP_OBJECT', 'NTILE', 'PERCENT_RANK', 'CUME_DIST', 'NTH_VALUE',
        ]);
    }
}
