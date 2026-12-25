<?php

declare(strict_types=1);

namespace Ldb\Stats;

use Ldb\Db\DriverInterface;
use Ldb\Http\ApiException;
use Ldb\Sql\CancellableRun;
use PDO;

/**
 * Table statistics (table.health / table.profile / table.profileColumn): one subclass per
 * engine for the catalog queries, the column profile itself is shared (SQL from ProfileSql).
 * Everything here only reads, so it runs on read-only connections too.
 */
abstract class TableStats
{
    /** Exact COUNT(*) in the health panel only below these estimates (cheap tables). */
    public const EXACT_COUNT_MAX = 10000;
    public const EXACT_COUNT_MAX_BYTES = 67108864;
    /** Columns per aggregate query. */
    public const BATCH = 24;
    public const TOP_VALUES = 10;
    /**
     * TABLESAMPLE picks whole data pages, so on a table of a few pages it returns all rows or none
     * (an empty profile). Below this many data pages (8 MB) the first n rows are read instead.
     */
    public const MIN_TABLESAMPLE_PAGES = 1000;
    private const PREVIEW = 100;

    protected DriverInterface $db;

    final public function __construct(DriverInterface $db)
    {
        $this->db = $db;
    }

    public static function for(DriverInterface $db): self
    {
        switch ($db::id()) {
            case 'mysql':
                return new MySqlTableStats($db);
            case 'pgsql':
                return new PgSqlTableStats($db);
            case 'sqlite':
                return new SqliteTableStats($db);
            case 'sqlsrv':
                return new SqlSrvTableStats($db);
        }
        throw ApiException::unsupported();
    }

    /**
     * Cheap row estimate from the catalog (null = unknown) and whether TABLESAMPLE applies.
     * @return array{estimate:?int,tablesample:bool}
     */
    abstract public function estimate(string $table, bool $isView): array;

    /**
     * Engine part of the health panel:
     * {rows:{estimate,exact?}, size:{data,index,free,free_scope,file?}, dead?, maintenance:{…}, identity:[…], unavailable:[…]}
     */
    abstract protected function engineHealth(string $table, array $info): array;

    /** Table health: sizes, counters, maintenance timestamps, identity headroom, warnings. */
    public function health(string $table): array
    {
        $info = $this->db->tableInfo($table);
        $driver = $this->db::id();
        if (($info['type'] ?? 'table') === 'view') {
            return ['driver' => $driver, 'is_view' => true];
        }
        $h = $this->engineHealth($table, $info);
        $h += ['rows' => [], 'size' => [], 'maintenance' => [], 'identity' => [], 'unavailable' => []];
        $h['rows'] += ['estimate' => null, 'exact' => null];
        $h['size'] += ['data' => null, 'index' => null, 'free' => null, 'free_scope' => null];

        $est = $h['rows']['estimate'];
        $data = $h['size']['data'];
        if ($h['rows']['exact'] === null && $est !== null && $est < self::EXACT_COUNT_MAX && ($data === null || $data < self::EXACT_COUNT_MAX_BYTES)) {
            try {
                $h['rows']['exact'] = (int) $this->value('SELECT ' . ProfileSql::count($driver, '*') . ' FROM ' . $this->db->quoteTable($table));
            } catch (\PDOException $e) {
                $h['unavailable'][] = 'exact_rows';
            }
        }

        $pk = false;
        foreach ($info['indexes'] ?? [] as $ix) {
            $pk = $pk || !empty($ix['primary']);
        }
        foreach ($info['columns'] ?? [] as $c) {
            $pk = $pk || !empty($c['primary']);
        }
        $h['primary_key'] = $pk;
        $h['index_count'] = count($info['indexes'] ?? []);
        $h['driver'] = $driver;
        $h['is_view'] = false;
        $h['warnings'] = HealthRules::warnings($driver, $h);
        if ($h['maintenance'] === []) {
            $h['maintenance'] = new \stdClass(); // JSON object, not []
        }
        return $h;
    }

    /**
     * Column profile. $opts: full (bool, no sampling), columns (string[] subset), threshold
     * (config stats_sample_rows), interrupted (callable(): bool — cancelled by the user).
     * @return array{rows:int,estimate:?int,sample:array,columns:array,is_view:bool}
     */
    public function profile(string $table, array $opts): array
    {
        $info = $this->db->tableInfo($table);
        $isView = ($info['type'] ?? 'table') === 'view';
        $columns = $this->pickColumns($info, (array) ($opts['columns'] ?? []));
        $est = $this->estimate($table, $isView);
        $driver = $this->db::id();
        $plan = ProfileSql::plan($driver, $isView, $est['estimate'], (int) ($opts['threshold'] ?? 0), !empty($opts['full']), $est['tablesample']);
        $qt = $this->db->quoteTable($table);

        $out = [];
        $rows = null;
        foreach (array_chunk($columns, self::BATCH) as $batch) {
            self::assertNotInterrupted($opts);
            $items = [];
            foreach ($batch as $c) {
                $items[] = [$this->db->quoteIdentifier((string) $c['name']), ColumnKinds::classify($driver, $c), $c];
            }
            $src = ProfileSql::source($driver, $qt, array_column($items, 0), $plan);
            try {
                $row = $this->row(ProfileSql::aggregate($driver, $src, $items));
                foreach ($items as $i => $item) {
                    $out[] = $this->columnResult($item, $row, $i);
                }
                $rows = $rows ?? (int) ($row['n'] ?? 0);
            } catch (\PDOException $e) {
                $this->rethrowInterrupted($e, $opts);
                // One column type the aggregates do not support: profile the batch column by column.
                foreach ($items as $item) {
                    self::assertNotInterrupted($opts);
                    [$result, $n] = $this->columnFallback($driver, $qt, $plan, $item, $opts);
                    $out[] = $result;
                    $rows = $rows ?? $n;
                }
            }
        }
        if ($rows === null) {
            $src = ProfileSql::source($driver, $qt, [], $plan);
            $rows = (int) $this->value('SELECT ' . ProfileSql::count($driver, '*') . ' FROM ' . $src);
        }
        foreach ($out as &$c) {
            $c['null_share'] = $rows > 0 && $c['nulls'] !== null ? round($c['nulls'] / $rows, 4) : null;
        }
        unset($c);
        return [
            'rows' => $rows,
            'estimate' => $est['estimate'],
            'sample' => $plan + ['sampled' => $plan['mode'] !== 'full'],
            'is_view' => $isView,
            'columns' => $out,
        ];
    }

    /**
     * Top values and histogram of one column (same sampling as profile()).
     * @return array{column:string,kind:string,top:?array,histogram:?array,histogram_kind:?string,sample:array}
     */
    public function columnDetail(string $table, string $column, array $opts): array
    {
        $info = $this->db->tableInfo($table);
        $isView = ($info['type'] ?? 'table') === 'view';
        $col = $this->pickColumns($info, [$column])[0];
        $driver = $this->db::id();
        $flags = ColumnKinds::classify($driver, $col);
        $est = $this->estimate($table, $isView);
        $plan = ProfileSql::plan($driver, $isView, $est['estimate'], (int) ($opts['threshold'] ?? 0), !empty($opts['full']), $est['tablesample']);
        $q = $this->db->quoteIdentifier($column);
        $src = ProfileSql::source($driver, $this->db->quoteTable($table), [$q], $plan);
        $type = (string) ($col['type'] ?? '');

        $top = !$flags['top'] ? null : $this->whereSupported(function () use ($driver, $src, $q, $type): array {
            return array_map(
                fn(array $r): array => ['value' => $this->cell($r['ldb_v'] ?? null, $type), 'count' => (int) $r['ldb_n']],
                $this->rows(ProfileSql::topValues($driver, $src, $q, self::TOP_VALUES)),
            );
        }, $opts);
        $hist = $flags['histogram'] === null ? null : $this->whereSupported(function () use ($driver, $src, $q, $flags, $opts): ?array {
            [$expr, $where] = ProfileSql::histogramExpr($driver, $q, $flags['histogram']);
            $range = $this->row(ProfileSql::rangeSql($driver, $src, $expr, $where));
            $lo = $range['lo'] ?? null;
            $hi = $range['hi'] ?? null;
            if (!is_numeric($lo) || !is_numeric($hi) || !is_finite((float) $lo) || !is_finite((float) $hi) || (int) ($range['n'] ?? 0) === 0) {
                return null;
            }
            $integer = $flags['integer'] && $flags['histogram'] === 'number';
            $hp = Histogram::plan((float) $lo, (float) $hi, $integer);
            // A range wider than a double (e.g. ±1.7e308) has no usable bucket width: no histogram.
            if (!is_finite($hp['width']) || $hp['width'] <= 0 || !is_finite($hp['lo'] + $hp['width'] * $hp['count'])) {
                return null;
            }
            self::assertNotInterrupted($opts);
            return Histogram::buckets($hp, $this->rows(ProfileSql::bucketSql($driver, $src, $expr, $where, $hp['lo'], $hp['width'])), $integer);
        }, $opts);
        return [
            'column' => $column,
            'kind' => $flags['kind'],
            'top' => $top,
            'histogram' => $hist,
            'histogram_kind' => $hist === null ? null : $flags['histogram'],
            'sample' => $plan + ['sampled' => $plan['mode'] !== 'full'],
        ];
    }

    /** @return array<int,array> requested columns of tableInfo (all when $names is empty) */
    private function pickColumns(array $info, array $names): array
    {
        $all = $info['columns'] ?? [];
        if ($names === []) {
            return $all;
        }
        $byName = [];
        foreach ($all as $c) {
            $byName[(string) $c['name']] = $c;
        }
        $out = [];
        foreach ($names as $n) {
            if (!is_string($n) || !isset($byName[$n])) {
                throw ApiException::notFound('Column not found: ' . (is_scalar($n) ? (string) $n : '?'));
            }
            $out[] = $byName[$n];
        }
        return $out;
    }

    /** @param array{0:string,1:array,2:array} $item */
    private function columnResult(array $item, array $row, int $i, ?string $error = null): array
    {
        [, $f, $c] = $item;
        $n = (int) ($row['n'] ?? 0);
        $nn = $row["c{$i}_nn"] ?? null;
        $type = (string) ($c['type'] ?? '');
        $avg = $row["c{$i}_avg"] ?? null;
        $avg = is_numeric($avg) ? round((float) $avg, 4) : null;
        return [
            'name' => (string) $c['name'],
            'type' => (string) ($c['full_type'] ?? $c['type'] ?? ''),
            'kind' => $f['kind'],
            'nulls' => $nn === null ? null : max(0, $n - (int) $nn),
            'distinct' => isset($row["c{$i}_d"]) ? (int) $row["c{$i}_d"] : null,
            'min' => $this->cell($row["c{$i}_mn"] ?? null, $type),
            'max' => $this->cell($row["c{$i}_mx"] ?? null, $type),
            'avg' => ($f['avg'] ?? null) === 'value' ? $avg : null,
            'avg_length' => in_array($f['avg'] ?? null, ['length', 'bytes'], true) ? $avg : null,
            'length_unit' => ($f['avg'] ?? null) === 'bytes' ? 'bytes' : (($f['avg'] ?? null) === 'length' ? 'chars' : null),
            'top' => $f['top'],
            'histogram' => $f['histogram'] !== null,
            'error' => $error,
        ];
    }

    /**
     * Profile one column alone; on failure only count its NULLs; on failure again report the error.
     * @return array{0:array,1:?int}
     */
    private function columnFallback(string $driver, string $qt, array $plan, array $item, array $opts): array
    {
        $src = ProfileSql::source($driver, $qt, [$item[0]], $plan);
        try {
            $row = $this->row(ProfileSql::aggregate($driver, $src, [$item]));
            return [$this->columnResult($item, $row, 0), (int) ($row['n'] ?? 0)];
        } catch (\PDOException $e) {
            $this->rethrowInterrupted($e, $opts);
            $error = $e->getMessage();
        }
        $bare = $item;
        $bare[1] = ['distinct' => false, 'minmax' => false, 'avg' => null, 'top' => false, 'histogram' => null] + $item[1];
        try {
            $row = $this->row(ProfileSql::aggregate($driver, $src, [$bare]));
            return [$this->columnResult($bare, $row, 0), (int) ($row['n'] ?? 0)];
        } catch (\PDOException $e) {
            $this->rethrowInterrupted($e, $opts);
            return [$this->columnResult($bare, [], 0, $e->getMessage() ?: $error), null];
        }
    }

    /** Result of $query, or null where the engine cannot do it for this type or these values (PostgreSQL: a numeric beyond double). */
    private function whereSupported(callable $query, array $opts): ?array
    {
        self::assertNotInterrupted($opts);
        try {
            return $query();
        } catch (\PDOException $e) {
            $this->rethrowInterrupted($e, $opts);
            return null;
        }
    }

    /** A stop between two queries does not interrupt any: don't start the next one. */
    private static function assertNotInterrupted(array $opts): void
    {
        $check = $opts['interrupted'] ?? null;
        if (is_callable($check) && $check()) {
            throw CancellableRun::cancelled(null);
        }
    }

    /** Timeouts, cancels and lost connections end the whole request (no per-column retries). */
    private function rethrowInterrupted(\PDOException $e, array $opts): void
    {
        $check = $opts['interrupted'] ?? null;
        if ((is_callable($check) && $check()) || self::isInterruption($e)) {
            throw $e;
        }
    }

    /** Statement timeout, cancel or lost connection (MySQL/MariaDB, PostgreSQL, SQL Server). */
    public static function isInterruption(\PDOException $e): bool
    {
        $info = $e->errorInfo ?? [];
        $state = (string) ($info[0] ?? $e->getCode());
        $code = (int) ($info[1] ?? 0);
        if (in_array($state, ['57014', 'HYT00', '08S01', '08006', '08003'], true)) {
            return true;
        }
        // 3024 MySQL max_execution_time, 1969 MariaDB max_statement_time, 1317 KILL QUERY, 2006/2013 gone
        return in_array($code, [3024, 1969, 1317, 2006, 2013], true);
    }

    /** JSON-safe cell; long strings shortened (multibyte-safe). */
    protected function cell($value, string $type)
    {
        $v = $this->db->normalizeValue($value, $type);
        if (is_string($v) && mb_strlen($v, 'UTF-8') > self::PREVIEW) {
            return mb_substr($v, 0, self::PREVIEW, 'UTF-8') . '…';
        }
        return $v;
    }

    /** @return array<int,array<string,mixed>> rows with lower-case keys */
    protected function rows(string $sql, array $params = []): array
    {
        $st = $this->db->pdo()->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $st->closeCursor();
        return array_map(static fn(array $r): array => array_change_key_case($r, CASE_LOWER), $rows);
    }

    protected function row(string $sql, array $params = []): array
    {
        return $this->rows($sql, $params)[0] ?? [];
    }

    /** @return mixed first column of the first row */
    protected function value(string $sql, array $params = [])
    {
        $row = $this->row($sql, $params);
        return $row === [] ? null : reset($row);
    }

    /** Run an optional statistics query; on failure record $part as unavailable and return $default. */
    protected function optional(callable $fn, string $part, array &$unavailable, $default = null)
    {
        try {
            return $fn();
        } catch (\PDOException $e) {
            $unavailable[] = $part;
            return $default;
        }
    }

    protected static function intOrNull($v): ?int
    {
        return $v === null || $v === '' || !is_numeric($v) ? null : (int) $v;
    }

    /** Integer as decimal string (BIGINT UNSIGNED / DECIMAL(38) safe). */
    protected static function decimal($v): ?string
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return null;
        }
        $s = is_string($v) ? $v : (is_float($v) ? sprintf('%.0F', $v) : (string) $v);
        $dot = strpos($s, '.');
        return $dot === false ? $s : substr($s, 0, $dot);
    }

    /** Auto-increment / identity columns of tableInfo. @return array<int,array> */
    protected static function identityColumns(array $info): array
    {
        return array_values(array_filter($info['columns'] ?? [], static fn(array $c): bool => !empty($c['auto_increment'])));
    }
}
