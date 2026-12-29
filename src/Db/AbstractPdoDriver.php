<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;
use Ldb\Sql\SelectSource;
use PDO;
use PDOStatement;

/**
 * Shared PDO plumbing for all drivers.
 *
 * Subclasses must implement at least: id(), label(), isAvailable(), defaultPort(), buildDsn(),
 * capabilities(), serverInfo(), listDatabases(), listTables(), tableInfo(), createStatement(),
 * buildCreateTable(), buildAlterTable(), dataTypes().
 *
 * Extension hooks (override as needed):
 *  - buildDsn(array $params): string            DSN for new PDO()
 *  - pdoOptions(array $params): array           extra PDO driver options
 *  - afterConnect(array $params): void          session setup (charset, timeouts, …)
 *  - limitClause(int $limit, int $offset): string   default "LIMIT n OFFSET m"
 *  - buildPagedSelect(...)                      full paged SELECT (SQL Server needs ORDER BY)
 *  - likeOperator(): string                     'LIKE' (pgsql may use ILIKE)
 *  - likeSpecialChars(): array                  chars escaped with '!' in contains/starts/ends
 *  - castToText(string $quotedColumn, array $col): ?string   expression used by global search
 *                                               on non-text columns (null = skip column)
 *  - isTextType(string $type): bool
 *  - estimateBrowseTotal(string $table): ?int   cheap row estimate for huge tables
 *  - singleRowSuffix(string $verb): string      e.g. " LIMIT 1" for MySQL UPDATE/DELETE
 *  - emptyInsertSql(string $quotedTable): string
 *  - executeRaw(string $sql): PDOStatement      used by query() (MySQL: PS fallback)
 *  - beforeQuery()/afterQuery()                 e.g. MySQL unbuffered mode
 *  - lastInsertIdFor(string $table): ?string
 *
 * Extra public API (not in DriverInterface, used by controllers):
 *  - completionWords(): {keywords:[string], functions:[string]}
 *  - applyRowChanges(string $table, array $changes, bool $preview): batched insert/update/delete
 *    in one transaction (table.applyChanges)
 *  - renderDisplaySql(string $sql, array $params): SQL with quoted literals, display only
 *
 * Bigger jobs live in collaborators that get the driver passed in: the engines' catalogs and
 * TableDdl classes, BrowseFilter, RowChangeBatch, … The query, quoting and dialect helpers they
 * need (fetchAll(), assertWord(), castToText(), …) are public for them, not for controllers.
 */
abstract class AbstractPdoDriver implements DriverInterface
{
    /** Escape character used in the LIKE patterns of browse(). */
    protected const LIKE_ESCAPE = '!';

    /** Largest integer that survives a JSON round-trip through JavaScript. */
    protected const JS_MAX_SAFE_INT = 9007199254740991;

    /** Bytes of binary values returned (base64) in result cells. */
    protected const BINARY_PREVIEW_BYTES = 256;

    protected ?PDO $pdo = null;
    protected array $params = [];
    protected ?string $database = null;
    protected ?string $schema = null;
    /** Session read-only mode (see setReadOnly()). */
    protected bool $readOnly = false;
    /** @var array<string,array> per-instance TableInfo cache for browse/query */
    protected array $tableInfoCache = [];

    // ------------------------------------------------------------------ connection

    abstract protected function buildDsn(array $params): string;

    /** Driver specific PDO options merged over the defaults. */
    protected function pdoOptions(array $params): array
    {
        return [];
    }

    /** PDO class to instantiate (SQLite uses a subclass that blocks file-escaping statements). */
    protected function pdoClass(): string
    {
        return PDO::class;
    }

    /** Session initialisation after the PDO object exists. */
    protected function afterConnect(array $params): void {}

    public function connect(array $params): void
    {
        $this->params = $params;
        if (!empty($params['read_only'])) {
            $this->readOnly = true;
        }
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => $this->connectTimeout(),
        ];
        foreach ($this->pdoOptions($params) as $k => $v) {
            $options[$k] = $v;
        }
        $class = $this->pdoClass();
        $this->pdo = new $class(
            $this->buildDsn($params),
            isset($params['user']) ? (string) $params['user'] : null,
            isset($params['password']) ? (string) $params['password'] : null,
            $options,
        );
        // Not every driver accepts this attribute (e.g. some dblib builds) — ignore failures.
        try {
            $this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        } catch (\Throwable $e) {
        }
        $this->database = isset($params['database']) && $params['database'] !== '' ? (string) $params['database'] : null;
        $this->afterConnect($params);
        if ($this->readOnly) {
            $this->applyReadOnly(true);
        }
    }

    public function setReadOnly(bool $readOnly): void
    {
        $this->readOnly = $readOnly;
        if ($this->pdo !== null) {
            $this->applyReadOnly($readOnly);
        }
    }

    /**
     * Engine specific session statement(s) for setReadOnly(); runs on the open connection.
     * Default: nothing (engines without a session read-only mode, e.g. SQL Server).
     */
    protected function applyReadOnly(bool $readOnly): void {}

    /** Connect timeout in seconds (params.options.connect_timeout, default 10). */
    protected function connectTimeout(): int
    {
        $o = $this->params['options'] ?? [];
        return max(1, (int) ($o['connect_timeout'] ?? 10));
    }

    /** Statement timeout in seconds (params.options.query_timeout = config query_timeout), 0 = none. */
    protected function queryTimeout(): int
    {
        $o = $this->params['options'] ?? [];
        return max(0, (int) ($o['query_timeout'] ?? 0));
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            throw new ApiException('Not connected', 'internal', 500);
        }
        return $this->pdo;
    }

    // ------------------------------------------------------------------ server version

    /** Version string set by simulateServerVersion() (tests), null = ask the server. */
    protected ?string $simulatedVersion = null;

    /**
     * Raw version string as reported by the server (e.g. "10.3.39-MariaDB-1:10.3.39+maria~ubu2004").
     * Drivers override; serverVersion() normalizes it.
     */
    abstract protected function rawServerVersion(): string;

    /** Normalized numeric server version ("8.0.11", "10.3.39", "11.22", "15.0.4415.2", "3.22.0"). */
    public function serverVersion(): string
    {
        if ($this->simulatedVersion !== null) {
            return ServerVersion::normalize($this->simulatedVersion);
        }
        if ($this->pdo === null && $this->params === []) {
            return ''; // not connected: unknown, version checks treat it as new
        }
        return ServerVersion::normalize($this->rawServerVersion());
    }

    /** Support-policy flavor of this server: mysql | mariadb | pgsql | sqlsrv | sqlite. */
    public function versionFlavor(): string
    {
        return static::id();
    }

    /** True when the server version is >= $min (unknown versions count as new). */
    public function versionAtLeast(string $min): bool
    {
        return ServerVersion::atLeast($this->serverVersion(), $min);
    }

    /** {version_number, version_supported, min_version, version_flavor} merged into serverInfo(). */
    public function versionSupport(): array
    {
        return ServerVersion::support($this->versionFlavor(), $this->serverVersion());
    }

    /**
     * Testing aid: make the version-dependent logic (capabilities(), SQL generation) behave as on
     * the given server version without such a server (e.g. SQLite 3.22 while PHP ships 3.4x).
     * Null restores the real version. Never used by the application itself.
     */
    public function simulateServerVersion(?string $version): void
    {
        $this->simulatedVersion = $version;
    }

    public function select(?string $database, ?string $schema = null): void
    {
        $this->database = $database;
        $this->schema = $schema;
        $this->tableInfoCache = [];
    }

    public function currentDatabase(): ?string
    {
        return $this->database;
    }

    public function currentSchema(): ?string
    {
        return $this->schema;
    }

    // ------------------------------------------------------------------ quoting

    /** ANSI double-quote quoting; MySQL / SQL Server override. */
    public function quoteIdentifier(string $name): string
    {
        $this->assertIdentifier($name);
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public function quoteTable(string $table): string
    {
        if ($this->schema !== null && $this->schema !== '') {
            return $this->quoteIdentifier($this->schema) . '.' . $this->quoteIdentifier($table);
        }
        return $this->quoteIdentifier($table);
    }

    /** Quote a string literal (for DDL contexts where binding is impossible). */
    public function quoteLiteral(string $value): string
    {
        if ($this->pdo !== null) {
            $q = $this->pdo->quote($value);
            if ($q !== false) {
                return $q;
            }
        }
        return "'" . str_replace("'", "''", $value) . "'";
    }

    protected function assertIdentifier(string $name): void
    {
        if ($name === '' || strpos($name, "\0") !== false) {
            throw new ApiException('Invalid identifier', 'bad_request', 400);
        }
    }

    /** Validate a bare SQL word (collation, engine, charset names) that cannot be quoted. */
    public function assertWord(string $word, string $what = 'name'): string
    {
        if (!preg_match('/^[A-Za-z0-9_$]+$/', $word)) {
            throw new ApiException('Invalid ' . $what . ': ' . $word, 'bad_request', 400);
        }
        return $word;
    }

    /** Quoted, comma separated column list. */
    public function columnList(array $cols): string
    {
        $out = [];
        foreach ($cols as $c) {
            $out[] = $this->quoteIdentifier((string) $c);
        }
        return implode(', ', $out);
    }

    // ------------------------------------------------------------------ small helpers

    /** Prepare + execute with bound values. */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo()->prepare($sql);
        $i = 1;
        foreach ($params as $value) {
            $this->bind($stmt, $i++, $value);
        }
        $stmt->execute();
        return $stmt;
    }

    protected function bind(PDOStatement $stmt, int $pos, $value): void
    {
        if ($value === null) {
            $stmt->bindValue($pos, null, PDO::PARAM_NULL);
        } elseif (is_bool($value)) {
            $stmt->bindValue($pos, $value ? 1 : 0, PDO::PARAM_INT);
        } elseif (is_int($value)) {
            $stmt->bindValue($pos, $value, PDO::PARAM_INT);
        } elseif (is_float($value)) {
            $stmt->bindValue($pos, self::floatText($value), PDO::PARAM_STR);
        } elseif (is_array($value) || is_object($value)) {
            throw new ApiException('Invalid value for a cell (arrays/objects are not allowed)', 'bad_request', 400);
        } else {
            $stmt->bindValue($pos, (string) $value, PDO::PARAM_STR);
        }
    }

    /** Shortest text that stands for exactly this float; a (string) cast rounds to the ini setting "precision" (14 digits). */
    protected static function floatText(float $value): string
    {
        return is_finite($value) ? (string) json_encode($value) : (string) $value;
    }

    /** Rows an INSERT, UPDATE or DELETE changed, without those its triggers changed. */
    public function runWrite(string $sql, array $params): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->run($sql, $params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row === false ? null : $row;
    }

    /** @return mixed|null first column of first row */
    public function fetchValue(string $sql, array $params = [])
    {
        $stmt = $this->run($sql, $params);
        $v = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $v === false ? null : $v;
    }

    /** Default for engines without index usage statistics (capability `index_usage` false). */
    public function indexUsage(): array
    {
        return self::indexUsageResult(false, 'unsupported');
    }

    /**
     * indexUsage() result shape.
     * @param array<int,array{table:string,index:string,scans:int}> $rows
     */
    public static function indexUsageResult(
        bool $available,
        ?string $reason,
        ?string $source = null,
        ?string $since = null,
        bool $resetsOnRestart = false,
        array $rows = []
    ): array {
        return [
            'available' => $available,
            'reason' => $reason,
            'source' => $source,
            'since' => $since,
            'resets_on_restart' => $resetsOnRestart,
            'rows' => $rows,
        ];
    }

    /** ISO 8601 UTC timestamp `$seconds` ago (start of a counting window given as an uptime). */
    public static function isoSecondsAgo(int $seconds): string
    {
        return gmdate('Y-m-d\\TH:i:s\\Z', time() - max(0, $seconds));
    }

    public function exec(string $sql): int
    {
        return (int) $this->pdo()->exec($sql);
    }

    public function unsupported(string $feature): ApiException
    {
        return new ApiException($feature . ' is not supported by the ' . static::label() . ' driver', 'unsupported', 400);
    }

    /** 'unsupported' error for a feature this server version does not have yet. */
    public function needsVersion(string $feature, string $since): ApiException
    {
        return new ApiException($feature . ' needs ' . $since . ' or later (server version ' . $this->serverVersion() . ')', 'unsupported', 400);
    }

    public function notFound(string $what): ApiException
    {
        return new ApiException($what . ' not found', 'not_found', 404);
    }

    /** TableInfo cached for the lifetime of this driver instance (one HTTP request). */
    public function cachedTableInfo(string $table): array
    {
        $key = ($this->database ?? '') . "\0" . ($this->schema ?? '') . "\0" . $table;
        if (!isset($this->tableInfoCache[$key])) {
            $this->tableInfoCache[$key] = $this->tableInfo($table);
        }
        return $this->tableInfoCache[$key];
    }

    public function forgetTableInfo(): void
    {
        $this->tableInfoCache = [];
    }

    /** Parse "varchar(255)" → ['varchar', '255'] ; "decimal(10,2) unsigned" → ['decimal','10,2']. */
    public static function splitType(string $fullType): array
    {
        if (preg_match('/^\s*([^(]+?)\s*\((.*)\)/s', $fullType, $m)) {
            return [trim($m[1]), trim($m[2])];
        }
        return [trim(preg_replace('/\s+(unsigned|zerofill|signed)\b.*$/i', '', $fullType)), null];
    }

    /** Primary key columns of a TableInfo. @return string[] */
    public static function primaryKeyOf(array $info): array
    {
        foreach ($info['indexes'] ?? [] as $ix) {
            if (!empty($ix['primary']) && !empty($ix['columns'])) {
                return $ix['columns'];
            }
        }
        $columns = [];
        foreach ($info['columns'] as $c) {
            if (!empty($c['primary'])) {
                $columns[] = $c['name'];
            }
        }
        return $columns;
    }

    // ------------------------------------------------------------------ type helpers

    public function isTextType(string $type): bool
    {
        return (bool) preg_match('/char|text|clob|string|enum|\bset\b|uuid|json|xml|citext|name|inet/i', $type)
            && !preg_match('/binary|blob|bytea|linestring/i', $type);
    }

    public function isNumericType(string $type): bool
    {
        return (bool) preg_match('/int|dec|numeric|float|double|real|money|serial|bit/i', $type)
            && !preg_match('/point/i', $type);
    }

    /** Whether comparing the column with $number (is_numeric) is possible; false: the engine reports an error and no row can match. */
    public function canCompareNumber(array $col, string $number): bool
    {
        return true;
    }

    /**
     * Expression used by the global browse search for a non-text column, or null to skip it.
     * Default: skip. (Drivers may return e.g. "CAST(col AS CHAR)".)
     */
    public function castToText(string $quotedColumn, array $col): ?string
    {
        return null;
    }

    // ------------------------------------------------------------------ browse

    protected function limitClause(int $limit, int $offset): string
    {
        return ' LIMIT ' . $limit . ' OFFSET ' . $offset;
    }

    /**
     * Build the paged SELECT. $where / $orderBy include their keywords or are ''.
     * SQL Server overrides this (OFFSET … FETCH requires ORDER BY).
     */
    protected function buildPagedSelect(string $quotedTable, string $where, string $orderBy, int $limit, int $offset, array $info): string
    {
        return 'SELECT * FROM ' . $quotedTable . $where . $orderBy . $this->limitClause($limit, $offset);
    }

    public function likeOperator(): string
    {
        return 'LIKE';
    }

    /** Characters that must be escaped inside LIKE patterns (escape char is LIKE_ESCAPE). */
    protected function likeSpecialChars(): array
    {
        return [self::LIKE_ESCAPE, '%', '_'];
    }

    public function escapeLike(string $value): string
    {
        $map = [];
        foreach ($this->likeSpecialChars() as $c) {
            $map[$c] = self::LIKE_ESCAPE . $c;
        }
        return strtr($value, $map);
    }

    public function likeEscapeClause(): string
    {
        return " ESCAPE '" . self::LIKE_ESCAPE . "'";
    }

    /** Cheap row estimate used instead of COUNT(*) for huge unfiltered tables (null = count). */
    protected function estimateBrowseTotal(string $table): ?int
    {
        return null;
    }

    public function browse(string $table, array $opts): array
    {
        $start = microtime(true);
        $info = $this->cachedTableInfo($table);
        $columns = array_column($info['columns'], null, 'name');

        $filter = new BrowseFilter($this, $columns);
        $filter->addFilters((array) ($opts['filters'] ?? []));
        $search = isset($opts['search']) ? trim((string) $opts['search']) : '';
        if ($search !== '') {
            $filter->addSearch($search);
        }
        $where = $filter->where();
        $params = $filter->params();

        $perPage = max(1, min((int) ($opts['per_page'] ?? 50), (int) ($opts['max_per_page'] ?? 10000)));
        $page = max(1, (int) ($opts['page'] ?? 1));
        $large = $this->estimateBrowseTotal($table);
        $estimate = $where === '' ? $large : null;
        $total = null;
        if (!empty($opts['last_page'])) { // only an exact count finds the last page
            self::assertNotCancelled($opts);
            $estimate = null;
            $total = $this->countRows($table, $where, $params);
            $page = max(1, (int) ceil($total / $perPage));
            self::assertNotCancelled($opts);
        }
        $pk = self::primaryKeyOf($info);
        $orderBy = $this->browseOrderBy((array) ($opts['order'] ?? []), $columns, $pk, $large !== null, $where !== '');
        $sql = $this->buildPagedSelect($this->quoteTable($table), $where, $orderBy, $perPage, ($page - 1) * $perPage, $info);
        $rows = $this->browseRows($sql, $params, $info['columns']);
        // Stopped by sql.cancel while the page query ran (it may still have "succeeded"):
        // do not start the COUNT(*).
        self::assertNotCancelled($opts);
        $total = $total ?? $estimate ?? $this->countRows($table, $where, $params);

        $result = [
            'columns' => $this->browseColumns($info, $pk),
            'rows' => $rows,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'primary_key' => $pk,
            'referenced_by' => self::browseReferences($info),
            'editable' => $pk !== [] && ($info['type'] ?? 'table') === 'table',
            'sql' => $this->interpolateForDisplay($sql, $params),
            'time_ms' => round((microtime(true) - $start) * 1000, 2),
        ];
        if ($estimate !== null) {
            $result['total_estimated'] = true;
        }
        return $result;
    }

    private function countRows(string $table, string $where, array $params): int
    {
        return (int) $this->fetchValue('SELECT COUNT(*) FROM ' . $this->quoteTable($table) . $where, $params);
    }

    private static function assertNotCancelled(array $opts): void
    {
        if (isset($opts['is_cancelled']) && is_callable($opts['is_cancelled']) && ($opts['is_cancelled'])()) {
            throw new ApiException('Query cancelled', 'cancelled', 409);
        }
    }

    /**
     * " ORDER BY …" or ''; unknown columns are ignored. The primary key breaks ties: without it, rows
     * with equal values repeat or go missing between pages.
     *
     * @param array<string,array> $columns by name
     * @param string[] $pk
     */
    private function browseOrderBy(array $order, array $columns, array $pk, bool $isLarge, bool $isFiltered): string
    {
        $terms = [];
        $dir = 'ASC';
        foreach ($order as $o) {
            if (!is_array($o) || !isset($o['column']) || !isset($columns[(string) $o['column']])) {
                continue;
            }
            $dir = strtoupper((string) ($o['dir'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
            $terms[(string) $o['column']] = $this->quoteIdentifier((string) $o['column']) . ' ' . $dir;
        }
        // filtered rows are all read for the count anyway, so sorting them adds little
        if ($terms ? $isFiltered || $this->breaksTies($isLarge) : $this->sortsByKey($isLarge)) {
            foreach ($pk as $column) { // same direction as the last term, so that its index still serves the sort
                if (isset($columns[$column])) { // not a prefix key part such as "name(10)"
                    $terms[$column] = $terms[$column] ?? $this->quoteIdentifier($column) . ' ' . $dir;
                }
            }
        }
        return $terms ? ' ORDER BY ' . implode(', ', $terms) : '';
    }

    /** Append the primary key to the chosen order. */
    protected function breaksTies(bool $isLarge): bool
    {
        return true;
    }

    /** Sort by the primary key when no order is chosen. */
    protected function sortsByKey(bool $isLarge): bool
    {
        return false;
    }

    /** Hook for a row as fetched, before its values are normalised. */
    protected function browseRow(array $row, int $columns): array
    {
        return $row;
    }

    /** @param array<int,array> $columns of TableInfo, in SELECT * order */
    protected function browseRows(string $sql, array $params, array $columns): array
    {
        $types = array_column($columns, 'type');
        $stmt = $this->run($sql, $params);
        $rows = [];
        while (($r = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            $r = $this->browseRow($r, count($columns));
            foreach ($r as $i => $v) {
                $r[$i] = $this->normalizeValue($v, isset($types[$i]) ? (string) $types[$i] : null);
            }
            $rows[] = $r;
        }
        $stmt->closeCursor();
        return $rows;
    }

    /** Column list of a BrowseResult; `fk` is set for single-column foreign keys. */
    private function browseColumns(array $info, array $pk): array
    {
        $fkMap = [];
        foreach ($info['foreign_keys'] as $fk) {
            if (count($fk['columns']) === 1) {
                $fkMap[$fk['columns'][0]] = ['table' => $fk['ref_table'], 'column' => $fk['ref_columns'][0] ?? null];
            }
        }
        $columns = [];
        foreach ($info['columns'] as $c) {
            $isReadOnly = ($c['generated'] ?? null) !== null || !empty($c['read_only']);
            $columns[] = [
                'name' => $c['name'],
                'type' => $c['full_type'] ?? $c['type'],
                'nullable' => (bool) $c['nullable'],
                'primary' => in_array($c['name'], $pk, true),
                'fk' => $fkMap[$c['name']] ?? null,
                'comment' => $c['comment'] ?? null,
                'generated' => $isReadOnly || !empty($c['auto_increment']), // written by the database
                'read_only' => $isReadOnly, // only by the database
            ];
        }
        return $columns;
    }

    /**
     * Foreign keys of other tables that point to this one.
     * @return list<array{table:string,schema:?string,columns:string[],ref_columns:string[]}>
     */
    private static function browseReferences(array $info): array
    {
        return array_map(static fn(array $fk): array => [
            'table' => $fk['table'],
            'schema' => $fk['schema'] ?? null, // MySQL: the other table's database
            'columns' => $fk['columns'],
            'ref_columns' => $fk['ref_columns'],
        ], $info['referenced_by'] ?? []);
    }

    /** Human-readable SQL with ?-placeholders replaced by quoted literals (display only, never executed). */
    protected function interpolateForDisplay(string $sql, array $params): string
    {
        if (!$params) {
            return $sql;
        }
        $i = 0;
        return (string) preg_replace_callback("/'(?:[^']|'')*'|\\?/", function (array $m) use (&$i, $params) {
            if ($m[0] !== '?') {
                return $m[0];
            }
            $v = $params[$i++] ?? null;
            if ($v === null) {
                return 'NULL';
            }
            if (is_int($v)) {
                return (string) $v;
            }
            if (is_float($v)) {
                return self::floatText($v);
            }
            return "'" . str_replace("'", "''", (string) $v) . "'";
        }, $sql);
    }

    // ------------------------------------------------------------------ row editing

    protected function singleRowSuffix(string $verb): string
    {
        return '';
    }

    protected function emptyInsertSql(string $quotedTable): string
    {
        return 'INSERT INTO ' . $quotedTable . ' DEFAULT VALUES';
    }

    protected function lastInsertIdFor(string $table): ?string
    {
        try {
            $id = $this->pdo()->lastInsertId();
        } catch (\Throwable $e) {
            return null;
        }
        return ($id === false || $id === '' || $id === '0') ? null : (string) $id;
    }

    public function insertRow(string $table, array $values): array
    {
        [$sql, $params] = $this->buildInsertSql($table, $values);
        $stmt = $this->run($sql, $params);
        $this->forgetTableInfo();
        return ['affected' => $stmt->rowCount(), 'insert_id' => $this->lastInsertIdFor($table)];
    }

    /**
     * Cells as they are bound and shown in the SQL, for types that don't take their displayed text.
     * @param array<string,mixed> $cells column => value
     * @return array<string,mixed>
     */
    public function cellValues(string $table, array $cells): array
    {
        return $cells;
    }

    /**
     * Plain INSERT for one row (drivers whose insertRow() adds RETURNING / identity handling
     * still use this for display SQL). @return array{0:string,1:array} SQL with ? + params
     */
    public function buildInsertSql(string $table, array $values): array
    {
        $qt = $this->quoteTable($table);
        $values = $this->cellValues($table, $values);
        if (!$values) {
            return [$this->emptyInsertSql($qt), []];
        }
        $cols = [];
        foreach (array_keys($values) as $c) {
            $cols[] = $this->quoteIdentifier((string) $c);
        }
        $sql = 'INSERT INTO ' . $qt . ' (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', array_fill(0, count($values), '?')) . ')';
        return [$sql, array_values($values)];
    }

    /** Single-row UPDATE by key. @return array{0:string,1:array} */
    public function buildUpdateSql(string $table, array $key, array $values): array
    {
        $params = [];
        $set = [];
        $key = $this->cellValues($table, $key);
        $values = $this->cellValues($table, $values);
        foreach ($values as $col => $val) {
            $set[] = $this->quoteIdentifier((string) $col) . ' = ?';
            $params[] = $val;
        }
        $sql = 'UPDATE ' . $this->quoteTable($table) . ' SET ' . implode(', ', $set)
            . $this->keyWhere($key, $params) . $this->singleRowSuffix('UPDATE');
        return [$sql, $params];
    }

    /** Single-row DELETE by key. @return array{0:string,1:array} */
    public function buildDeleteSql(string $table, array $key): array
    {
        $params = [];
        $key = $this->cellValues($table, $key);
        $sql = 'DELETE FROM ' . $this->quoteTable($table) . $this->keyWhere($key, $params) . $this->singleRowSuffix('DELETE');
        return [$sql, $params];
    }

    /** WHERE clause for a key map (NULL → IS NULL). */
    public function keyWhere(array $key, array &$params): string
    {
        if (!$key) {
            throw new ApiException('A row key is required', 'bad_request', 400);
        }
        $c = [];
        foreach ($key as $col => $val) {
            $qc = $this->quoteIdentifier((string) $col);
            if ($val === null) {
                $c[] = $qc . ' IS NULL';
            } else {
                $c[] = $qc . ' = ' . $this->keyPlaceholder($val);
                $params[] = $val;
            }
        }
        return ' WHERE ' . implode(' AND ', $c);
    }

    /** @param scalar $value */
    protected function keyPlaceholder($value): string
    {
        return '?';
    }

    public function updateRow(string $table, array $key, array $values): int
    {
        if (!$values) {
            return 0;
        }
        [$sql, $params] = $this->buildUpdateSql($table, $key, $values);
        return $this->guardedWrite(function () use ($sql, $params) {
            $n = $this->runWrite($sql, $params);
            if ($n > 1) {
                throw new ApiException('Row key matches more than one row; nothing was changed', 'bad_request', 400, $sql);
            }
            return $n;
        });
    }

    public function deleteRows(string $table, array $keys): int
    {
        if (!$keys) {
            return 0;
        }
        return $this->guardedWrite(function () use ($table, $keys) {
            $total = 0;
            foreach ($keys as $key) {
                if (!is_array($key)) {
                    throw new ApiException('Each key must be an object', 'bad_request', 400);
                }
                [$sql, $params] = $this->buildDeleteSql($table, $key);
                $n = $this->runWrite($sql, $params);
                if ($n > 1) {
                    throw new ApiException('Row key matches more than one row; nothing was changed', 'bad_request', 400, $sql);
                }
                $total += $n;
            }
            return $total;
        });
    }

    /**
     * Run a write in a transaction (when none is active); any exception (e.g. a key that
     * matched more than one row) rolls everything back.
     */
    protected function guardedWrite(callable $fn): int
    {
        $pdo = $this->pdo();
        $own = false;
        try {
            if (!$pdo->inTransaction()) {
                $own = $pdo->beginTransaction();
            }
        } catch (\Throwable $e) {
            $own = false;
        }
        try {
            $n = (int) $fn();
            if ($own) {
                $pdo->commit();
            }
            return $n;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    // ------------------------------------------------------------------ batched row changes

    /** Max characters of a string value shown in display SQL (renderDisplaySql). */
    protected const DISPLAY_VALUE_MAX = 200;
    /** Max bytes of a binary value shown (hex) in display SQL. */
    protected const DISPLAY_BINARY_MAX = 32;

    /**
     * Validate and (unless $preview) execute a batch of row changes in ONE transaction.
     * Each change: {op:'update', key:{col:val}, values:{col:val}} | {op:'insert', values:{…}}
     * | {op:'delete', key:{…}}. Keys must cover the primary key or a unique index (non-NULL
     * values); updates/deletes must match exactly one row, otherwise everything is rolled back.
     * On failure throws ApiException (details: {index, op}) after rolling back.
     *
     * @return array{sql:string[],affected:int[],insert_ids:array<int,?string>,executed:bool}
     */
    public function applyRowChanges(string $table, array $changes, bool $preview = false): array
    {
        $info = $this->cachedTableInfo($table);
        if (($info['type'] ?? 'table') !== 'table') {
            throw new ApiException('Only base tables can be edited', 'bad_request', 400);
        }
        $batch = new RowChangeBatch($this, $table, $info, $changes);
        return $preview ? $batch->preview() : $batch->apply();
    }

    /**
     * Human-readable SQL with ?-placeholders replaced by quoted literals — DISPLAY ONLY, never
     * executed (execution binds the values). Placeholders inside quoted strings/identifiers are
     * left alone; long strings are cut (multibyte safe), non-UTF-8 values are shown as hex.
     */
    public function renderDisplaySql(string $sql, array $params, int $maxLength = self::DISPLAY_VALUE_MAX): string
    {
        if (!$params) {
            return $sql;
        }
        $params = array_values($params);
        $i = 0;
        return (string) preg_replace_callback('/\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|`(?:[^`]|``)*`|\[[^\]]*\]|\?/', function (array $m) use (&$i, $params, $maxLength): string {
            if ($m[0] !== '?') {
                return $m[0];
            }
            if (!array_key_exists($i, $params)) {
                return '?';
            }
            return $this->displayLiteral($params[$i++], $maxLength);
        }, $sql);
    }

    /** Literal for display SQL. */
    protected function displayLiteral($v, int $maxLength): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            return is_finite($v) ? self::floatText($v) : "'" . (string) $v . "'";
        }
        if (!is_scalar($v)) {
            return "'…'";
        }
        $s = (string) $v;
        if (!mb_check_encoding($s, 'UTF-8')) {
            $len = strlen($s);
            $hex = strtoupper(bin2hex(substr($s, 0, self::DISPLAY_BINARY_MAX)));
            return $this->displayBinaryLiteral($hex) . ($len > self::DISPLAY_BINARY_MAX ? ' /* … ' . $len . ' bytes */' : '');
        }
        if ($maxLength > 0 && mb_strlen($s, 'UTF-8') > $maxLength) {
            $s = mb_substr($s, 0, $maxLength, 'UTF-8') . '…';
        }
        return $this->displayStringLiteral($s);
    }

    /** Quoted string literal for display (standard SQL: '' doubling). MySQL also escapes backslashes. */
    protected function displayStringLiteral(string $s): string
    {
        return "'" . str_replace("'", "''", $s) . "'";
    }

    /** Hex binary literal for display; $hex is upper-case hex digits. */
    protected function displayBinaryLiteral(string $hex): string
    {
        return "X'" . $hex . "'";
    }

    // ------------------------------------------------------------------ query

    /** @var array|null values bound by the next executeRaw() (set only by queryWithParams()) */
    private ?array $pendingParams = null;

    /**
     * query() with bound values (prepared statement): same QueryResult / multiple result sets.
     * Used to call routines with user-supplied arguments (routine.execute).
     */
    public function queryWithParams(string $sql, array $params, int $limit): array
    {
        $this->pendingParams = array_values($params);
        try {
            return $this->query($sql, $limit);
        } finally {
            $this->pendingParams = null;
        }
    }

    public function executeRaw(string $sql): PDOStatement
    {
        if ($this->pendingParams !== null) {
            $stmt = $this->run($sql, $this->pendingParams);
            $this->pendingParams = null; // only the statement itself (also when it is tried again), not follow-up lookups
            return $stmt;
        }
        $stmt = $this->pdo()->query($this->withoutPlaceholders($sql));
        if ($stmt === false) {
            throw new \PDOException('Query failed');
        }
        return $stmt;
    }

    /** SQL without values to bind, written so that PDO leaves its "?" alone (see PgSqlDriver). */
    protected function withoutPlaceholders(string $sql): string
    {
        return $sql;
    }

    protected function beforeQuery(): void {}

    protected function afterQuery(): void {}

    /** Max result sets kept from one statement/batch (memory guard); the others are read, but dropped. */
    protected const MAX_ROWSETS = 100;

    /** Total rows kept across all result sets of one statement = limit * this factor (memory guard). */
    protected const TOTAL_ROWS_FACTOR = 10;

    /** Whether PDOStatement::nextRowset() is worth calling (pdo_sqlite never has further sets). */
    protected function supportsMultipleRowsets(): bool
    {
        return true;
    }

    /** Driver quirk hook: the statement reports columns for a rowset that has none (see MySqlDriver). */
    protected function isGhostRowset(PDOStatement $stmt): bool
    {
        return false;
    }

    /**
     * Whether unread rows of a truncated rowset must be fetched before nextRowset(): some drivers lose
     * the connection otherwise (see MySqlDriver).
     */
    protected function mustDrainRowset(string $sql): bool
    {
        return false;
    }

    /**
     * Run one statement or batch. The first result set fills the classic QueryResult fields; further result
     * sets (T-SQL batches, MySQL CALL, ...) are returned in 'more_results' as
     * [{is_result_set,columns,rows,affected,truncated}]. Row-count-only sets are dropped when the batch also
     * produced a result set (SET NOCOUNT OFF noise); otherwise their counts are summed into 'affected'.
     * Every set is limited to $limit rows and all sets together to $limit * TOTAL_ROWS_FACTOR rows
     * (the set that hits the cap gets truncated=true, later sets are skipped). At most MAX_ROWSETS sets are kept;
     * 'dropped_results' is the number of others. All are read, because an error in one must not go unnoticed.
     * A PDOException raised while advancing (error in a later statement of the batch) propagates as the error.
     */
    public function query(string $sql, int $limit): array
    {
        $this->beforeQuery();
        try {
            $result = self::combineRowsets(...$this->readRowsets($this->executeRaw($sql), max(0, $limit), $this->mustDrainRowset($sql)));
            if (!$result['is_result_set'] && preg_match('/^\s*(INSERT|REPLACE)\b/i', $sql)) {
                $result['insert_id'] = $this->lastInsertIdFor('');
            }
        } finally {
            $this->afterQuery();
        }
        if ($result['is_result_set']) {
            $result['editable'] = $this->detectEditable($result['columns'], $sql);
        } else {
            // the statement may have changed the schema
            $this->forgetTableInfo();
        }
        return $result;
    }

    /**
     * The result sets of the statement (see readRowset()), which is closed afterwards.
     * @return array{0:list<array<string,mixed>>,1:?int,2:int} result sets, changed rows, number of dropped result sets
     */
    private function readRowsets(PDOStatement $stmt, int $limit, bool $drain): array
    {
        $budget = $limit * self::TOTAL_ROWS_FACTOR;
        $sets = [];
        $affected = null;
        $dropped = 0;
        try {
            do {
                $isKept = count($sets) < self::MAX_ROWSETS;
                $set = $this->readRowset($stmt, $isKept ? $limit : 0, $budget);
                while ($drain && $set['truncated'] && $stmt->fetch(PDO::FETCH_NUM) !== false) {
                    // skip the rows over the limit
                }
                if (!$set['is_result_set']) {
                    if ($set['affected'] >= 0) { // -1: a statement that has no count, such as DDL on SQL Server
                        $affected += $set['affected'];
                    }
                } elseif ($isKept) {
                    $sets[] = $set;
                } else {
                    $dropped++;
                }
            } while ($this->advanceRowset($stmt));
        } finally {
            try {
                $stmt->closeCursor();
            } catch (\Throwable $e) {
            }
        }
        return [$sets, $affected, $dropped];
    }

    /** QueryResult from readRowsets(): the first result set, or the summed row counts. */
    private static function combineRowsets(array $sets, ?int $affected, int $dropped): array
    {
        $first = array_shift($sets);
        $result = [
            'is_result_set' => $first !== null,
            'columns' => $first['columns'] ?? [],
            'rows' => $first['rows'] ?? [],
            'affected' => $first === null ? $affected : null,
            'insert_id' => null,
            'truncated' => $first['truncated'] ?? false,
            'error' => null,
            'editable' => null,
        ];
        if ($sets) {
            $result['more_results'] = $sets;
        }
        if ($dropped > 0) {
            $result['dropped_results'] = $dropped;
        }
        return $result;
    }

    /** nextRowset() that treats "driver does not support multiple rowsets" (SQLSTATE IM001) as the end. */
    private function advanceRowset(PDOStatement $stmt): bool
    {
        if (!$this->supportsMultipleRowsets()) {
            return false;
        }
        try {
            return (bool) $stmt->nextRowset();
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === 'IM001') {
                return false;
            }
            throw $e;
        }
    }

    /**
     * Read the statement's current rowset. $budget (rows left across all sets) is decremented.
     * @return array{is_result_set:bool,columns:array,rows:array,affected:?int,truncated:bool}
     */
    private function readRowset(PDOStatement $stmt, int $limit, int &$budget): array
    {
        $set = ['is_result_set' => false, 'columns' => [], 'rows' => [], 'affected' => null, 'truncated' => false];
        $n = $stmt->columnCount();
        if ($n <= 0 || $this->isGhostRowset($stmt)) {
            $set['affected'] = $stmt->rowCount();
            return $set;
        }
        $set['is_result_set'] = true;
        $types = [];
        for ($i = 0; $i < $n; $i++) {
            $meta = $stmt->getColumnMeta($i) ?: [];
            $type = $this->metaType($meta);
            $types[$i] = $type;
            $col = ['name' => (string) ($meta['name'] ?? ('col' . ($i + 1)))];
            if ($type !== null) {
                $col['type'] = $type;
            }
            if (!empty($meta['table'])) {
                $col['table'] = (string) $meta['table'];
            }
            $set['columns'][] = $col;
        }
        $max = min($limit, max(0, $budget));
        $count = 0;
        while (($r = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            if ($count >= $max) {
                $set['truncated'] = true;
                break;
            }
            foreach ($r as $i => $v) {
                $r[$i] = $this->normalizeValue($v, $types[$i] ?? null);
            }
            $set['rows'][] = $r;
            $count++;
        }
        $budget -= $count;
        return $set;
    }

    /** Column type from PDOStatement::getColumnMeta(). */
    protected function metaType(array $meta): ?string
    {
        foreach (['sqlite:decl_type', 'pgsql:oid_name', 'sqlsrv:decl_type', 'native_type'] as $k) {
            if (!empty($meta[$k]) && is_string($meta[$k])) {
                return strtolower($meta[$k]);
            }
        }
        return null;
    }

    /**
     * Result set is editable when every column comes from the same table of the current
     * database, the names are unique and existing, and the table's primary key is included.
     * PDO reports an alias like a name, so the statement must not use any (see SelectSource).
     */
    protected function detectEditable(array $columns, string $sql): ?array
    {
        $table = null;
        $names = [];
        foreach ($columns as $c) {
            if (empty($c['table'])) {
                return null;
            }
            if ($table === null) {
                $table = $c['table'];
            } elseif ($table !== $c['table']) {
                return null;
            }
            if (isset($names[$c['name']])) {
                return null;
            }
            $names[$c['name']] = true;
        }
        if ($table === null || !SelectSource::isUnaliased($sql, static::id(), $table, [$this->currentDatabase(), $this->currentSchema()])) {
            return null;
        }
        try {
            $info = $this->cachedTableInfo($table);
        } catch (\Throwable $e) {
            return null;
        }
        if (($info['type'] ?? 'table') !== 'table') {
            return null;
        }
        $existing = [];
        foreach ($info['columns'] as $c) {
            $existing[$c['name']] = true;
        }
        foreach (array_keys($names) as $n) {
            if (!isset($existing[$n])) {
                return null;
            }
        }
        $pk = [];
        foreach ($info['indexes'] as $ix) {
            if (!empty($ix['primary'])) {
                $pk = $ix['columns'];
            }
        }
        if (!$pk) {
            return null;
        }
        foreach ($pk as $p) {
            if (!isset($names[$p])) {
                return null;
            }
        }
        return ['table' => $table, 'primary_key' => $pk];
    }

    /**
     * Whether the bare name of a table reads the table of the current database and schema right now, not a
     * temporary one or one elsewhere: statements of the SQL editor can change that (USE, search_path, CREATE TEMP).
     * @throws \PDOException
     */
    abstract public function readsCurrentTable(string $table): bool;

    public function explain(string $sql): array
    {
        return $this->query('EXPLAIN ' . $sql, 10000);
    }

    /** Runs $sql in a transaction of its own (opened with $begin) that is always rolled back. */
    protected function queryAndUndo(string $sql, string $begin): array
    {
        if ($this->pdo()->inTransaction()) {
            throw new \LogicException('Needs a connection without an open transaction');
        }
        $this->exec($begin);
        try {
            return $this->query($sql, 10000);
        } finally {
            try {
                $this->exec('ROLLBACK');
            } catch (\PDOException $e) { // connection lost, and the transaction with it
            }
        }
    }

    // ------------------------------------------------------------------ values

    public function normalizeValue($value, ?string $type = null)
    {
        if ($value === null || is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return ($value > self::JS_MAX_SAFE_INT || $value < -self::JS_MAX_SAFE_INT) ? (string) $value : $value;
        }
        if (is_float($value)) {
            return (is_nan($value) || is_infinite($value)) ? (string) $value : $value;
        }
        if (is_resource($value)) {
            $value = stream_get_contents($value);
            if ($value === false) {
                return null;
            }
        }
        if (!is_string($value)) {
            return (string) $value;
        }
        if ($type !== null && preg_match('/binary|blob|bytea|image|geometry|point|polygon|linestring/i', $type) && $value !== '') {
            return $this->binaryCell($value);
        }
        $valid = function_exists('mb_check_encoding') ? mb_check_encoding($value, 'UTF-8') : (bool) preg_match('//u', $value);
        if (!$valid) {
            return $this->binaryCell($value);
        }
        return $value;
    }

    protected function binaryCell(string $value): array
    {
        return ['$binary' => base64_encode(substr($value, 0, self::BINARY_PREVIEW_BYTES)), 'length' => strlen($value)];
    }

    // ------------------------------------------------------------------ generic table ops

    public function dropTable(string $table, bool $isView = false): void
    {
        $this->exec('DROP ' . ($isView ? 'VIEW' : 'TABLE') . ' ' . $this->quoteTable($table));
        $this->forgetTableInfo();
    }

    public function truncateTable(string $table): void
    {
        $this->exec('TRUNCATE TABLE ' . $this->quoteTable($table));
    }

    public function truncateTables(array $tables): void
    {
        foreach ($tables as $table) {
            $this->truncateTable($table);
        }
    }

    public function renameTable(string $table, string $newName): void
    {
        $this->exec('ALTER TABLE ' . $this->quoteTable($table) . ' RENAME TO ' . $this->quoteIdentifier($newName));
        $this->forgetTableInfo();
    }

    // ------------------------------------------------------------------ database settings

    public function alterDatabase(string $name, array $changes): array
    {
        $plan = $this->buildAlterDatabase($name, $changes);
        $this->runDatabaseStatements($plan['sql']);
        return $plan;
    }

    public function copyDatabase(string $source, string $target, array $opts = []): array
    {
        throw $this->unsupported('Copying databases');
    }

    /** Run statements one by one; a failure becomes db_error carrying the failed statement. */
    protected function runDatabaseStatements(array $sqls): void
    {
        foreach ($sqls as $sql) {
            try {
                $this->exec($sql);
            } catch (\PDOException $e) {
                throw ApiException::dbError($e->getMessage(), $sql, $e);
            }
        }
    }

    // ------------------------------------------------------------------ defaults for unsupported features

    public function createDatabase(string $name, ?string $collation = null): void
    {
        throw $this->unsupported('Creating databases');
    }

    public function dropDatabase(string $name): void
    {
        throw $this->unsupported('Dropping databases');
    }

    public function listSchemas(): array
    {
        return [];
    }

    public function listRoutines(): array
    {
        return [];
    }

    public function listTriggers(): array
    {
        return [];
    }

    public function listEvents(): array
    {
        return [];
    }

    public function copyTable(string $table, string $newName, bool $withData, ?string $targetDb = null): void
    {
        throw $this->unsupported('Copying tables');
    }

    public function copyOmissions(string $table): array
    {
        return array_map(static fn(array $t): array => ['type' => 'trigger', 'name' => (string) $t['name']], $this->tableInfo($table)['triggers'] ?? []);
    }

    public function moveTable(string $table, string $target): void
    {
        throw $this->unsupported('Moving tables');
    }

    public function maintenance(array $tables, string $op): array
    {
        throw $this->unsupported('Table maintenance');
    }

    public function variables(?string $filter = null): array
    {
        throw $this->unsupported('Server variables');
    }

    public function status(): array
    {
        throw $this->unsupported('Server status');
    }

    public function processes(): array
    {
        throw $this->unsupported('Process list');
    }

    public function kill(string $id): void
    {
        throw $this->unsupported('Killing processes');
    }

    /** Default: engine cannot cancel a statement from another connection. */
    public function backendId(): ?string
    {
        return null;
    }

    public function cancelBackend(string $id): bool
    {
        return false;
    }

    public function users(): array
    {
        throw $this->unsupported('User management');
    }

    public function userGrants(string $user, ?string $host): array
    {
        throw $this->unsupported('User management');
    }

    public function saveUser(string $user, ?string $host, ?string $password, array $grants, bool $isNew): void
    {
        throw $this->unsupported('User management');
    }

    public function dropUser(string $user, ?string $host): void
    {
        throw $this->unsupported('User management');
    }

    public function collations(): array
    {
        return [];
    }

    public function charsets(): array
    {
        return [];
    }

    public function engines(): array
    {
        return [];
    }

    /** Filter a [{name,value}] list by case-insensitive substring (or LIKE pattern with %/_). */
    protected function filterNameValue(array $list, ?string $filter): array
    {
        if ($filter === null || trim($filter) === '') {
            return $list;
        }
        $f = trim($filter);
        if (strpbrk($f, '%_') !== false) {
            $re = '/^' . strtr(preg_quote($f, '/'), ['%' => '.*', '_' => '.']) . '$/i';
            return array_values(array_filter($list, function ($r) use ($re) {
                return (bool) preg_match($re, (string) $r['name']);
            }));
        }
        return array_values(array_filter($list, function ($r) use ($f) {
            return stripos((string) $r['name'], $f) !== false;
        }));
    }

    /**
     * {keywords:[…], functions:[…]} — subclasses merge their dialect specific words into this.
     */
    public function completionWords(): array
    {
        return [
            'keywords' => [
                'SELECT', 'FROM', 'WHERE', 'AND', 'OR', 'NOT', 'NULL', 'IS', 'IN', 'BETWEEN', 'LIKE', 'EXISTS',
                'INSERT', 'INTO', 'VALUES', 'UPDATE', 'SET', 'DELETE', 'CREATE', 'TABLE', 'VIEW', 'INDEX',
                'UNIQUE', 'PRIMARY', 'KEY', 'FOREIGN', 'REFERENCES', 'CONSTRAINT', 'DEFAULT', 'CHECK',
                'ALTER', 'ADD', 'DROP', 'COLUMN', 'RENAME', 'TO', 'AS', 'ON', 'JOIN', 'INNER', 'LEFT',
                'RIGHT', 'FULL', 'OUTER', 'CROSS', 'NATURAL', 'USING', 'GROUP', 'BY', 'HAVING', 'ORDER',
                'ASC', 'DESC', 'LIMIT', 'OFFSET', 'UNION', 'ALL', 'DISTINCT', 'CASE', 'WHEN', 'THEN', 'ELSE',
                'END', 'WITH', 'RECURSIVE', 'BEGIN', 'COMMIT', 'ROLLBACK', 'TRANSACTION', 'TRIGGER',
                'CASCADE', 'RESTRICT', 'IF', 'EXCEPT', 'INTERSECT', 'OVER', 'PARTITION', 'WINDOW',
                'TRUE', 'FALSE', 'EXPLAIN', 'GRANT', 'REVOKE', 'TRUNCATE',
            ],
            'functions' => [
                'COUNT', 'SUM', 'AVG', 'MIN', 'MAX', 'COALESCE', 'NULLIF', 'CAST', 'LOWER', 'UPPER',
                'TRIM', 'LTRIM', 'RTRIM', 'LENGTH', 'SUBSTRING', 'REPLACE', 'ABS', 'ROUND', 'FLOOR',
                'CEIL', 'ROW_NUMBER', 'RANK', 'DENSE_RANK', 'LAG', 'LEAD', 'FIRST_VALUE', 'LAST_VALUE',
                'CURRENT_DATE', 'CURRENT_TIME', 'CURRENT_TIMESTAMP',
            ],
        ];
    }

    protected function mergeWords(array $base, array $keywords, array $functions): array
    {
        $kw = array_values(array_unique(array_merge($base['keywords'], $keywords)));
        $fn = array_values(array_unique(array_merge($base['functions'], $functions)));
        sort($kw);
        sort($fn);
        return ['keywords' => $kw, 'functions' => $fn];
    }
}
