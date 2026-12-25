<?php

declare(strict_types=1);

namespace Ldb\Export;

use Ldb\Db\ColumnKind;
use Ldb\Db\MySqlDriver;
use Ldb\Db\PgSqlDriver;
use Ldb\Db\SqliteCatalog;
use Ldb\Db\SqliteDriver;
use Ldb\Db\SqlSrvDriver;
use Ldb\Support\DependencyOrder;

class SqlExporter extends AbstractExporter
{
    /** Keeps the value 0 in AUTO_INCREMENT columns, and old dates, when the dump is imported. */
    private const MYSQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';

    private ?PgSqlDump $pgSql = null;
    private ?SqlSrvDump $sqlSrv = null;
    /** sql_mode before the export */
    private ?string $userMode = null;

    public function mimeType(): string
    {
        return 'application/sql';
    }

    public function extension(): string
    {
        return 'sql';
    }

    public static function optionSpecs(): array
    {
        return [
            ['name' => 'structure', 'type' => 'bool', 'label' => 'Structure (CREATE)', 'default' => true],
            ['name' => 'data', 'type' => 'bool', 'label' => 'Data (INSERT)', 'default' => true],
            ['name' => 'drop_table', 'type' => 'bool', 'label' => 'Add DROP TABLE IF EXISTS', 'default' => false],
            ['name' => 'if_not_exists', 'type' => 'bool', 'label' => 'Add IF NOT EXISTS to CREATE TABLE', 'default' => false],
            ['name' => 'objects', 'type' => 'bool', 'label' => 'Include routines, triggers and events', 'default' => false],
            ['name' => 'insert_style', 'type' => 'select', 'label' => 'INSERT style', 'default' => 'insert', 'choices' => [
                ['value' => 'insert', 'label' => 'INSERT'],
                ['value' => 'insert_ignore', 'label' => 'INSERT IGNORE'],
                ['value' => 'replace', 'label' => 'REPLACE'],
            ]],
            ['name' => 'extended_inserts', 'type' => 'text', 'label' => 'Rows per INSERT statement', 'default' => '100'],
            ['name' => 'disable_fk_checks', 'type' => 'bool', 'label' => 'Disable foreign key checks', 'default' => true],
            ['name' => 'transaction', 'type' => 'bool', 'label' => 'Wrap in a transaction', 'default' => false],
            ['name' => 'comments', 'type' => 'bool', 'label' => 'Header comment', 'default' => true],
        ];
    }

    /**
     * Failure trailer for SQL dumps. A comment alone would let a truncated dump import "cleanly", so
     * the trailer also contains a statement that is a syntax error in every supported dialect
     * (an unknown bare keyword): the importer / mysql / psql / sqlite3 report an error instead of
     * silently accepting a partial dump. If the dump broke off mid-statement the statement is
     * invalid as well.
     */
    public function writeFailure($out, string $message): void
    {
        $this->write($out, "\n-- LDB EXPORT FAILED: " . self::failureMessage($message) . "\nLDB_EXPORT_FAILED;\n");
    }

    public function export(array $tables, $out): void
    {
        $isQuery = trim((string) $this->opt('query', '')) !== '';
        if ($this->db instanceof MySqlDriver && !$isQuery) {
            // names and strings must be written the way the mode of the import reads them
            $this->userMode = $this->db->sqlMode();
            $this->db->withSqlMode(self::MYSQL_MODE, fn() => $this->exportAll($tables, $out));
            return;
        }
        $this->exportAll($tables, $out);
    }

    /** The row filter is written for the mode of the server, which MySQL applies when it prepares the query. */
    protected function open(string $sql): \PDOStatement
    {
        if (!$this->db instanceof MySqlDriver || $this->userMode === null) {
            return parent::open($sql);
        }
        $statement = $this->db->withSqlMode($this->userMode, fn(): \PDOStatement => $this->db->pdo()->prepare($sql));
        $statement->execute();
        return $statement;
    }

    /** @param resource $out */
    private function exportAll(array $tables, $out): void
    {
        $id = $this->driverId;
        $structure = $this->flag('structure', true);
        $data = $this->flag('data', true);
        $query = trim((string) $this->opt('query', '')) !== '';
        if ($query) {
            $structure = false;
        }
        $fk = $this->flag('disable_fk_checks', true);
        $tx = $this->flag('transaction', false);

        if ($this->flag('comments', true)) {
            $this->write($out, $this->header());
        }
        if ($id === 'mysql') {
            $this->write($out, "SET NAMES utf8mb4;\n");
            $this->write($out, self::setMySqlMode(self::MYSQL_MODE));
        }
        if ($fk) {
            $this->write($out, $this->fkOff());
        }
        if ($tx) {
            $this->write($out, $this->beginTx() . "\n");
        }

        $this->writeContent($out, $this->sources($tables), $structure, $data);

        if ($tx) {
            $this->write($out, "COMMIT;\n");
        }
        if ($fk) {
            $this->write($out, $this->fkOn());
        }
    }

    /**
     * Tables with their data, then what may depend on them. Triggers come last, so that they do not
     * fire for imported rows.
     * @param resource $out
     * @param array<int,array> $sources
     */
    private function writeContent($out, array $sources, bool $structure, bool $data): void
    {
        $types = $this->tableTypes();
        $tables = [];
        $views = [];
        foreach ($this->orderByForeignKeys($sources, $types) as $src) {
            if (strpos($types[$src['name']] ?? '', 'view') !== false) {
                $views[] = $src['name'];
            } else {
                $tables[] = $src;
            }
        }
        $names = array_merge(array_column($tables, 'name'), $views);
        if ($this->db instanceof PgSqlDriver && array_column($sources, 'table') !== [null]) {
            $this->pgSql = new PgSqlDump($this->db, $names, array_diff(array_keys($types), $names) === []);
            $tables = $this->withoutForeignTables($out, $tables);
        }
        if ($this->db instanceof SqlSrvDriver && array_column($sources, 'table') !== [null]) {
            $this->sqlSrv = new SqlSrvDump($this->db, $names, array_diff(array_keys($types), $names) === []);
        }

        $objects = $structure && $this->flag('objects', false);
        $routines = $objects ? $this->routines($out) : [];
        $order = $structure ? (new ObjectOrder($this->db))->sort(array_map('strval', array_keys($routines)), $views) : [];
        if ($structure) {
            $this->writePreamble($out, array_column($tables, 'name'), $order);
        }
        foreach ($tables as $src) {
            if ($structure && $src['table'] !== null) {
                $this->writeStructure($out, $src['name'], false);
            }
            if ($data) {
                $this->writeData($out, $src);
            }
        }
        if ($data && $this->pgSql !== null) {
            $this->write($out, $this->pgSql->sequenceValues());
        }
        foreach ($order as [$kind, $name]) {
            if ($kind === 'view') {
                $this->writeStructure($out, $name, true);
                continue;
            }
            foreach ($routines[$name] as $type) {
                $this->writeRoutine($out, $name, $type);
            }
        }
        if ($structure) {
            $this->writeTriggersAndEvents($out, $names, $objects);
        }
    }

    /**
     * @param resource $out
     * @param array<int,array> $tables
     * @return array<int,array>
     */
    private function withoutForeignTables($out, array $tables): array
    {
        return array_filter($tables, function (array $src) use ($out): bool {
            $isForeign = $this->pgSql !== null && $this->pgSql->isForeignTable($src['name']);
            if ($isForeign) {
                $this->write($out, '-- Not included: foreign table ' . $this->oneLine($src['name']) . "\n");
            }
            return !$isForeign;
        });
    }

    /**
     * What has to exist (or be gone) before the first table. A table that something else uses cannot be dropped
     * (MySQL and SQLite: with foreign key checks), so there everything is dropped first, dependents before the rest.
     * @param resource $out
     * @param string[] $tables
     * @param array<int,array{0:string,1:string}> $order of ObjectOrder
     */
    private function writePreamble($out, array $tables, array $order): void
    {
        if ($this->pgSql !== null) {
            $this->write($out, $this->pgSql->schema());
        } elseif ($this->sqlSrv !== null) {
            $this->write($out, $this->sqlSrv->schema() . $this->sqlSrv->omissions());
        }
        if ($this->dropsFirst()) {
            foreach (array_reverse($order) as [$kind, $name]) {
                $this->write($out, $kind === 'view' ? $this->dropSql($name, true) : '');
            }
            foreach (array_reverse($tables) as $name) {
                $this->write($out, $this->dropSql($name, false));
            }
        }
        if ($this->pgSql !== null) {
            $this->write($out, $this->pgSql->omissions() . $this->pgSql->typesAndSequences());
        }
    }

    private function dropsFirst(): bool
    {
        return $this->flag('drop_table', false)
            && (in_array($this->driverId, ['pgsql', 'sqlsrv'], true) || !$this->flag('disable_fk_checks', true));
    }

    private function dropSql(string $name, bool $isView): string
    {
        $isMaterialized = $isView && $this->pgSql !== null && $this->pgSql->isMaterializedView($name);
        return 'DROP ' . ($isMaterialized ? 'MATERIALIZED ' : '') . ($isView ? 'VIEW' : 'TABLE') . ' IF EXISTS ' . $this->dumpTable($name) . ";\n";
    }

    private function header(): string
    {
        $ver = defined('LDB_VERSION') ? (string) constant('LDB_VERSION') : 'dev';
        $server = '';
        try {
            $si = $this->db->serverInfo();
            $server = trim((string) ($si['name'] ?? '') . ' ' . (string) ($si['version'] ?? ''));
        } catch (\Throwable $e) {
            $server = $this->driverId;
        }
        $db = '';
        try {
            $db = (string) $this->db->currentDatabase();
        } catch (\Throwable $e) {
        }
        return "-- LDB SQL dump\n-- Version: " . $this->oneLine($ver)
            . "\n-- Server: " . $this->oneLine($server)
            . ($db !== '' ? "\n-- Database: " . $this->oneLine($db) : '')
            . "\n-- Generated: " . gmdate('Y-m-d H:i:s') . " UTC\n\n";
    }

    /**
     * Referenced tables first, unless the dump switches foreign key checks off for tables and rows alike.
     * PostgreSQL can do that only for rows (and only as a superuser), SQL Server not at all.
     *
     * @param array<int,array> $sources
     * @param array<string,string> $types
     * @return array<int,array>
     */
    private function orderByForeignKeys(array $sources, array $types): array
    {
        $isUnchecked = in_array($this->driverId, ['mysql', 'sqlite'], true) && $this->flag('disable_fk_checks', true);
        if ($isUnchecked || count($sources) < 2) {
            return $sources;
        }
        $byName = [];
        $deps = [];
        foreach ($sources as $src) {
            if ($src['table'] === null) {
                return $sources;
            }
            $n = $src['name'];
            $byName[$n] = $src;
            $deps[$n] = [];
            if (isset($types[$n]) && strpos($types[$n], 'view') !== false) {
                continue;
            }
            try {
                foreach ((array) ($this->db->tableInfo($n)['foreign_keys'] ?? []) as $fk) {
                    $ref = (string) ($fk['ref_table'] ?? '');
                    if ($ref !== '' && $ref !== $n) {
                        $deps[$n][$ref] = true;
                    }
                }
            } catch (\Throwable $e) {
                return $sources;
            }
        }
        $order = DependencyOrder::sort(array_map('strval', array_keys($byName)), array_map('array_keys', $deps));
        return array_map(static fn(string $n): array => $byName[$n], $order);
    }

    private function oneLine(string $s): string
    {
        return trim(str_replace(["\r", "\n"], ' ', $s));
    }

    private function fkOff(): string
    {
        switch ($this->driverId) {
            case 'mysql':
                return "SET FOREIGN_KEY_CHECKS=0;\n";
            case 'sqlite':
                return "PRAGMA foreign_keys=OFF;\n";
            case 'pgsql':
                return "SET session_replication_role = 'replica';\n";
        }
        return '';
    }

    private function fkOn(): string
    {
        switch ($this->driverId) {
            case 'mysql':
                return "SET FOREIGN_KEY_CHECKS=1;\n";
            case 'sqlite':
                return "PRAGMA foreign_keys=ON;\n";
            case 'pgsql':
                return "SET session_replication_role = 'origin';\n";
        }
        return '';
    }

    private function beginTx(): string
    {
        switch ($this->driverId) {
            case 'mysql':
                return 'START TRANSACTION;';
            case 'sqlsrv':
                return 'BEGIN TRANSACTION;';
        }
        return 'BEGIN;';
    }

    /** @return array<string,string> lowercase type by table name */
    private function tableTypes(): array
    {
        $map = [];
        try {
            foreach ($this->db->listTables() as $t) {
                if (isset($t['name'])) {
                    $map[(string) $t['name']] = strtolower((string) ($t['type'] ?? 'table'));
                }
            }
        } catch (\Throwable $e) {
        }
        return $map;
    }

    /**
     * Table reference used in dump statements. MySQL must not be database-qualified, otherwise
     * importing the dump into another database would write into (or drop) the source tables.
     */
    private function dumpTable(string $name): string
    {
        return $this->driverId === 'mysql' ? $this->db->quoteIdentifier($name) : $this->db->quoteTable($name);
    }

    /** @param resource $out */
    private function writeStructure($out, string $name, bool $isView): void
    {
        $this->write($out, "\n-- Structure of " . ($isView ? 'view ' : 'table ') . $this->oneLine($name) . "\n");
        if ($this->flag('drop_table', false) && !$this->dropsFirst()) {
            $this->write($out, $this->dropSql($name, $isView));
        }
        if (!$isView) {
            $this->write($out, $this->tableStructure($name));
            return;
        }
        $ddl = $this->db->createStatement($name, 'view');
        if ($this->db instanceof MySqlDriver) {
            $ddl = MySqlDriver::retargetView($ddl, $this->quotedDatabase(), '');
        }
        if ($this->driverId === 'sqlsrv') {
            $this->write($out, "GO\n" . rtrim($ddl, "; \t\r\n") . "\nGO\n");
            return;
        }
        $this->write($out, rtrim($ddl, "; \t\r\n") . ";\n" . ($this->pgSql !== null ? $this->pgSql->viewIndexes($name) : ''));
    }

    private function tableStructure(string $name): string
    {
        $sql = rtrim($this->tableDdl($name), "; \t\r\n") . ";\n";
        if ($this->sqlSrv !== null) {
            $sql .= $this->sqlSrv->tableDetails($name);
        } elseif ($this->pgSql !== null) {
            $sql .= $this->pgSql->partitions($name);
        }
        return $this->flag('if_not_exists', false) ? $this->unlessExists($name, $sql) : $sql;
    }

    /** An existing table is left alone, together with its indexes, comments and partitions. */
    private function unlessExists(string $table, string $sql): string
    {
        if ($this->sqlSrv !== null) {
            return $this->sqlSrv->unlessExists($table, $sql);
        }
        if ($this->pgSql !== null) {
            return $this->pgSql->unlessExists($table, $sql);
        }
        $sql = preg_replace('/^(\s*CREATE\s+TABLE\s+)(?!IF\s+NOT\s+EXISTS)/i', '$1IF NOT EXISTS ', $sql, 1) ?? $sql;
        return $this->driverId === 'sqlite'
            ? preg_replace('/^(CREATE\s+(?:UNIQUE\s+)?INDEX\s+)(?!IF\s+NOT\s+EXISTS)/mi', '$1IF NOT EXISTS ', $sql) ?? $sql
            : $sql;
    }

    private function quotedDatabase(): string
    {
        return $this->db->quoteIdentifier((string) $this->db->currentDatabase());
    }

    /** CREATE TABLE and indexes, without the triggers that createStatement() adds for the UI. */
    private function tableDdl(string $name): string
    {
        if ($this->pgSql !== null) {
            return $this->pgSql->table($name);
        }
        if ($this->db instanceof SqliteDriver) {
            return (new SqliteCatalog($this->db))->createStatement($name, 'table', false);
        }
        $ddl = $this->db->createStatement($name, 'table');
        // SQL Server: the triggers follow in "GO" batches
        return $this->driverId === 'sqlsrv' ? preg_split('/\R^GO\s*$/m', $ddl, 2)[0] : $ddl;
    }

    /**
     * @param resource $out
     * @param array    $src
     */
    private function writeData($out, array $src): void
    {
        [$verb, $suffix] = $this->insertSyntax();
        $per = $this->rowsPerInsert();
        $target = $src['table'] !== null ? $this->dumpTable($src['table']) : $this->db->quoteIdentifier('query');
        $columns = $src['table'] !== null ? $this->tableInfoSafe($src['table'])['columns'] ?? [] : [];
        $identity = $this->driverId === 'sqlsrv' && in_array(true, array_column($columns, 'auto_increment'), true);
        if ($columns !== []) {
            $columns = array_filter($columns, fn(array $c): bool => ColumnKind::isWritable($this->driverId, $c));
            if ($columns === []) {
                $this->write($out, "\n-- No data of " . $this->oneLine($src['name']) . ": the server fills all of its columns\n");
                return;
            }
            $src['sql'] = $this->selectSql($src, $columns);
            $src['columns'] = array_column($columns, 'name');
        }
        $override = $this->driverId === 'pgsql' && array_filter($columns, [ColumnKind::class, 'isAlwaysIdentity']) !== []
            ? ' OVERRIDING SYSTEM VALUE'
            : '';

        $head = '';
        $pending = [];
        $flush = function () use (&$pending, &$head, $out, $suffix) {
            if (!$pending) {
                return;
            }
            $this->write($out, $head . implode(",\n", $pending) . $suffix . ";\n");
            $pending = [];
        };

        $started = false;
        $this->stream($src, function (array $cols) use (&$head, $verb, $target, $out, $src, $identity, $override, &$started) {
            $q = array_map(function ($c) {
                return $this->db->quoteIdentifier($c);
            }, $src['table'] === null ? self::uniqueNames($cols) : $cols);
            $head = $verb . ' ' . $target . ' (' . implode(', ', $q) . ')' . $override . " VALUES\n";
            $this->write($out, "\n-- Data of " . $this->oneLine($src['name']) . "\n");
            if ($identity) {
                $this->write($out, 'SET IDENTITY_INSERT ' . $target . " ON;\n");
            }
            $started = true;
        }, function (array $row, array $kinds) use (&$pending, $per, $flush) {
            $vals = [];
            foreach ($row as $i => $v) {
                $vals[] = $this->sqlValue($v, $kinds[$i]);
            }
            $pending[] = '(' . implode(', ', $vals) . ')';
            if (count($pending) >= $per) {
                $flush();
            }
        });
        $flush();
        if ($started && $identity) {
            $this->write($out, 'SET IDENTITY_INSERT ' . $target . " OFF;\n");
        }
    }

    /** @param array<int,array> $columns of TableInfo */
    private function selectSql(array $src, array $columns): string
    {
        $from = $this->pgSql !== null ? $this->pgSql->source($src['table']) : $this->db->quoteTable($src['table']);
        return 'SELECT ' . implode(', ', array_map([$this, 'selectItem'], $columns)) . ' FROM ' . $from . $src['where'];
    }

    private function selectItem(array $column): string
    {
        $name = $this->db->quoteIdentifier((string) $column['name']);
        // pdo_dblib returns NULL for CLR types
        return $this->driverId === 'sqlsrv' && preg_match('/^(geography|geometry|hierarchyid)$/i', (string) ($column['type'] ?? ''))
            ? 'CAST(' . $name . ' AS varbinary(max)) AS ' . $name
            : $name;
    }

    /** @return array{0:string,1:string} [INSERT verb, suffix after the rows] for the chosen insert_style */
    private function insertSyntax(): array
    {
        $style = (string) $this->opt('insert_style', 'insert');
        if ($style === 'insert_ignore') {
            switch ($this->driverId) {
                case 'mysql':
                    return ['INSERT IGNORE INTO', ''];
                case 'sqlite':
                    return ['INSERT OR IGNORE INTO', ''];
                case 'pgsql':
                    return ['INSERT INTO', ' ON CONFLICT DO NOTHING'];
            }
        } elseif ($style === 'replace') {
            switch ($this->driverId) {
                case 'mysql':
                    return ['REPLACE INTO', ''];
                case 'sqlite':
                    return ['INSERT OR REPLACE INTO', ''];
            }
        }
        return ['INSERT INTO', ''];
    }

    private function rowsPerInsert(): int
    {
        $per = $this->opt('extended_inserts', 100);
        if (is_bool($per)) {
            $per = $per ? 100 : 1;
        }
        $per = max(1, (int) $per);
        return $this->driverId === 'sqlsrv' ? min($per, 1000) : $per;
    }

    /**
     * @param mixed  $v
     * @param string $kind ColumnKind of the value
     */
    public function sqlValue($v, string $kind = ColumnKind::PLAIN): string
    {
        $v = $this->scalar($v);
        if ($v === null) {
            return 'NULL';
        }
        if (is_bool($v)) {
            if ($this->driverId === 'pgsql') {
                return $v ? 'TRUE' : 'FALSE';
            }
            return $v ? '1' : '0';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            return $this->floatLiteral($v);
        }
        $v = (string) $v;
        if ($kind === ColumnKind::BIT && ctype_digit($v)) {
            return $v;
        }
        if ($kind === ColumnKind::BINARY) {
            return $this->binaryLiteral($v);
        }
        if ($v !== '' && (!mb_check_encoding($v, 'UTF-8') || strpos($v, "\0") !== false)) {
            $hex = $this->binaryLiteral($v);
            return $this->driverId === 'sqlite' ? 'CAST(' . $hex . ' AS TEXT)' : $hex;
        }
        if ($this->driverId === 'mysql') {
            // quote() would follow the sql_mode of this session, not the one of the import
            return "'" . strtr($v, ['\\' => '\\\\', "'" => "\\'", '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\x1A" => '\\Z']) . "'";
        }
        $q = $this->db->pdo()->quote($v);
        if ($q === false) {
            $q = "'" . str_replace("'", "''", $v) . "'";
        }
        // T-SQL: a plain literal is converted via the database code page, so non-ASCII text needs N'…'
        if ($this->driverId === 'sqlsrv' && preg_match('/[^\x00-\x7F]/', $v) && $q !== '' && $q[0] === "'") {
            $q = 'N' . $q;
        }
        return $q;
    }

    private function binaryLiteral(string $bytes): string
    {
        $hex = bin2hex($bytes);
        switch ($this->driverId) {
            case 'pgsql':
                return "decode('" . $hex . "', 'hex')";
            case 'sqlite':
                return "X'" . $hex . "'";
            case 'mysql':
                return $hex === '' ? "''" : '0x' . $hex; // a bare 0x is an identifier there
            default:
                return '0x' . $hex;
        }
    }

    private function floatLiteral(float $f): string
    {
        if (is_finite($f)) {
            $number = $this->floatStr($f);
            // a column without a type would store "2" as an integer
            return $this->driverId === 'sqlite' && preg_match('/^-?\d+$/', $number) ? $number . '.0' : $number;
        }
        if ($this->driverId === 'pgsql') {
            return "'" . $this->floatStr($f) . "'";
        }
        if ($this->driverId === 'sqlite' && !is_nan($f)) {
            return $f > 0 ? '9e999' : '-9e999';
        }
        return 'NULL';
    }

    private function supports(string $capability): bool
    {
        try {
            return !empty($this->db->capabilities()[$capability]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param resource $out
     * @return array<string,string[]> types by name; MySQL allows a function and a procedure of the same name
     */
    private function routines($out): array
    {
        $routines = [];
        if (!$this->supports('routines')) {
            return $routines;
        }
        try {
            foreach ($this->db->listRoutines() as $r) {
                $routines[(string) $r['name']][] = strtoupper((string) ($r['type'] ?? 'FUNCTION'));
            }
        } catch (\Throwable $e) {
            $this->write($out, '-- Could not list routines: ' . $this->oneLine($e->getMessage()) . "\n");
        }
        // PostgreSQL overloads: createStatement() returns all of them
        return array_map(static fn(array $types): array => array_values(array_unique($types)), $routines);
    }

    /** @param resource $out */
    private function writeRoutine($out, string $name, string $type): void
    {
        // PostgreSQL needs the arguments to drop an overload, and CREATE OR REPLACE does not need the drop
        $drop = $this->flag('drop_table', false) && $this->driverId !== 'pgsql';
        $dropSql = $drop ? 'DROP ' . $type . ' IF EXISTS ' . $this->dumpTable($name) : '';
        $this->writeObject($out, strtolower($type), $dropSql, $name, strtolower($type));
    }

    /**
     * @param resource $out
     * @param string[] $tables exported tables and views; triggers of others would fail
     */
    private function writeTriggersAndEvents($out, array $tables, bool $include): void
    {
        $drop = $this->flag('drop_table', false);
        if ($this->supports('triggers')) {
            try {
                $triggers = array_filter($this->db->listTriggers(), static fn(array $t): bool => in_array((string) $t['table'], $tables, true));
                if ($include && $this->pgSql !== null) {
                    $this->write($out, $this->pgSql->triggers());
                } elseif ($include) {
                    foreach ($triggers as $t) {
                        $n = (string) $t['name'];
                        $this->writeObject($out, 'trigger', $drop && $this->driverId === 'mysql' ? 'DROP TRIGGER IF EXISTS ' . $this->db->quoteIdentifier($n) : '', $n, 'trigger');
                    }
                    $this->write($out, $this->sqlSrv !== null ? $this->sqlSrv->disabledTriggers() : '');
                } elseif ($triggers !== []) {
                    $this->write($out, "\n-- Not included: triggers (option \"Include routines, triggers and events\")\n");
                }
            } catch (\Throwable $e) {
                $this->write($out, '-- Could not list triggers: ' . $this->oneLine($e->getMessage()) . "\n");
            }
        }
        if ($include && $this->supports('events')) {
            try {
                foreach ($this->db->listEvents() as $ev) {
                    $n = (string) $ev['name'];
                    $this->writeObject($out, 'event', $drop ? 'DROP EVENT IF EXISTS ' . $this->db->quoteIdentifier($n) : '', $n, 'event');
                }
            } catch (\Throwable $e) {
                $this->write($out, '-- Could not list events: ' . $this->oneLine($e->getMessage()) . "\n");
            }
        }
    }

    /**
     * One routine, trigger or event; a definition that cannot be read leaves a comment.
     * @param resource $out
     */
    private function writeObject($out, string $label, string $dropSql, string $name, string $type): void
    {
        try {
            $sql = rtrim($this->db->createStatement($name, $type), "; \t\r\n");
            $modeSql = '';
            if ($this->db instanceof MySqlDriver) {
                $modeSql = self::setMySqlMode($this->db->objectSqlMode($name, $type));
                // MariaDB keeps a trigger as it was typed: "app.tr … ON app.t" would be created in the source again
                $sql = MySqlDriver::retargetHead($sql, $type, $this->quotedDatabase(), '');
            }
        } catch (\Throwable $e) {
            $this->write($out, '-- Could not export ' . $label . ' ' . $this->oneLine($name) . ': ' . $this->oneLine($e->getMessage()) . "\n");
            return;
        }
        $this->write($out, "\n-- " . ucfirst($label) . ' ' . $this->oneLine($name) . "\n");
        if ($this->driverId === 'mysql') {
            // an object keeps the mode it is created under
            $this->write($out, $modeSql . "DELIMITER \$\$\n");
            if ($dropSql !== '') {
                $this->write($out, $dropSql . "\$\$\n");
            }
            $this->write($out, $sql . "\$\$\nDELIMITER ;\n" . ($modeSql === '' ? '' : self::setMySqlMode(self::MYSQL_MODE)));
        } elseif ($this->driverId === 'sqlsrv') {
            // CREATE VIEW/PROCEDURE/FUNCTION/TRIGGER must be alone in a batch; bodies contain ";"
            $this->write($out, "GO\n" . ($dropSql !== '' ? $dropSql . "\nGO\n" : '') . $sql . "\nGO\n");
        } else {
            if ($dropSql !== '') {
                $this->write($out, $dropSql . ";\n");
            }
            $this->write($out, $sql . ";\n");
        }
    }

    /** MariaDB sets NO_AUTO_CREATE_USER by default, MySQL 8 refuses it: only MariaDB reads the inner comment. */
    public static function setMySqlMode(string $mode): string
    {
        if (!preg_match('/^[A-Z0-9_,]*$/i', $mode)) {
            throw new \UnexpectedValueException('Invalid sql_mode');
        }
        $modes = explode(',', $mode);
        $portable = array_diff($modes, ['NO_AUTO_CREATE_USER']);
        $value = "'" . implode(',', $portable) . "'";
        return 'SET SQL_MODE = ' . ($portable === $modes ? $value : 'CONCAT(' . $value . " /*M!100000 , ',NO_AUTO_CREATE_USER' */)") . ";\n";
    }
}
