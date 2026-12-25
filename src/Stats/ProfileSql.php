<?php

declare(strict_types=1);

namespace Ldb\Stats;

/**
 * SQL for the column profile (pure; table.profile / table.profileColumn). Identifiers arrive
 * already quoted by the driver; the only literals inlined are numbers computed here (sample
 * percentage, row limit, histogram bounds), never user input.
 */
final class ProfileSql
{
    public const SAMPLE_SEED = 42;

    /**
     * How to read the rows: the full table, a TABLESAMPLE (PostgreSQL / SQL Server base tables)
     * or the first n rows (LIMIT / TOP subquery: MySQL, SQLite, views, unknown size).
     * @param int|null $estimate   estimated rows (null = unknown)
     * @param int      $threshold  config stats_sample_rows (0 = never sample)
     * @return array{mode:string,rows:?int,percent:?float}
     */
    public static function plan(string $driver, bool $isView, ?int $estimate, int $threshold, bool $full, bool $canTablesample): array
    {
        if ($full || $threshold <= 0) {
            return ['mode' => 'full', 'rows' => null, 'percent' => null];
        }
        if (!$isView && $estimate !== null && $estimate <= $threshold) {
            return ['mode' => 'full', 'rows' => null, 'percent' => null];
        }
        if (!$isView && $estimate !== null && $canTablesample && in_array($driver, ['pgsql', 'sqlsrv'], true)) {
            $pct = max(0.0001, min(100.0, $threshold / max(1, $estimate) * 100));
            return ['mode' => 'tablesample', 'rows' => $threshold, 'percent' => round($pct, 4)];
        }
        return ['mode' => 'limit', 'rows' => $threshold, 'percent' => null];
    }

    /**
     * FROM source for the plan.
     * @param string[] $quotedCols columns the queries read (keeps the LIMIT subquery narrow)
     */
    public static function source(string $driver, string $quotedTable, array $quotedCols, array $plan): string
    {
        $mode = (string) ($plan['mode'] ?? 'full');
        if ($mode === 'tablesample') {
            $pct = sprintf('%.4F', (float) $plan['percent']);
            if ($driver === 'sqlsrv') {
                return $quotedTable . ' TABLESAMPLE (' . $pct . ' PERCENT) REPEATABLE (' . self::SAMPLE_SEED . ')';
            }
            return $quotedTable . ' TABLESAMPLE SYSTEM (' . $pct . ') REPEATABLE (' . self::SAMPLE_SEED . ')';
        }
        if ($mode === 'limit') {
            $n = max(1, (int) $plan['rows']);
            $cols = $quotedCols === [] ? '*' : implode(', ', $quotedCols);
            if ($driver === 'sqlsrv') {
                return '(SELECT TOP (' . $n . ') ' . $cols . ' FROM ' . $quotedTable . ') AS ldb_s';
            }
            return '(SELECT ' . $cols . ' FROM ' . $quotedTable . ' LIMIT ' . $n . ') AS ldb_s';
        }
        return $quotedTable;
    }

    public static function count(string $driver, string $expr): string
    {
        return ($driver === 'sqlsrv' ? 'COUNT_BIG(' : 'COUNT(') . $expr . ')';
    }

    /**
     * One aggregate query for a batch of columns: n (rows), and per column i the aliases
     * c{i}_nn (non-null), c{i}_d (distinct), c{i}_mn / c{i}_mx, c{i}_avg (value or length).
     * @param array<int,array{0:string,1:array}> $cols [quoted name, ColumnKinds flags]
     */
    public static function aggregate(string $driver, string $source, array $cols): string
    {
        $parts = [self::count($driver, '*') . ' AS n'];
        foreach (array_values($cols) as $i => [$q, $f]) {
            // SQL Server cannot count text, ntext and image directly
            $value = $driver === 'sqlsrv' && empty($f['distinct']) ? "CASE WHEN $q IS NOT NULL THEN 1 END" : $q;
            $parts[] = self::count($driver, $value) . " AS c{$i}_nn";
            if (!empty($f['distinct'])) {
                $parts[] = self::count($driver, 'DISTINCT ' . $q) . " AS c{$i}_d";
            }
            if (!empty($f['minmax'])) {
                $parts[] = "MIN($q) AS c{$i}_mn";
                $parts[] = "MAX($q) AS c{$i}_mx";
            }
            $avg = self::avgExpr($driver, $q, $f['avg'] ?? null);
            if ($avg !== null) {
                $parts[] = $avg . " AS c{$i}_avg";
            }
        }
        return 'SELECT ' . implode(', ', $parts) . ' FROM ' . $source;
    }

    /** AVG of the value (numbers) or of the length (strings: characters, binary: bytes). */
    public static function avgExpr(string $driver, string $q, ?string $avg): ?string
    {
        if ($avg === null) {
            return null;
        }
        switch ($driver) {
            case 'mysql':
                $inner = $avg === 'value' ? $q : ($avg === 'bytes' ? "LENGTH($q)" : "CHAR_LENGTH($q)");
                return "AVG($inner)";
            case 'pgsql':
                $inner = $avg === 'value' ? $q : ($avg === 'bytes' ? "octet_length($q)" : "char_length($q)");
                return "AVG($inner)";
            case 'sqlsrv':
                // AVG of an int column is an int in T-SQL: average as FLOAT.
                $inner = $avg === 'value' ? $q : ($avg === 'bytes' ? "DATALENGTH($q)" : "LEN($q)");
                return "AVG(CAST($inner AS FLOAT))";
            default:
                return $avg === 'value' ? "AVG($q)" : "AVG(length($q))";
        }
    }

    /** Most frequent values: columns ldb_v (value) and ldb_n (count), NULL included as a group (aliases cannot shadow a column in ORDER BY). */
    public static function topValues(string $driver, string $source, string $q, int $limit = 10): string
    {
        $limit = max(1, $limit);
        $cnt = self::count($driver, '*');
        if ($driver === 'sqlsrv') {
            return "SELECT TOP ($limit) $q AS ldb_v, $cnt AS ldb_n FROM $source GROUP BY $q ORDER BY $cnt DESC, $q";
        }
        return "SELECT $q AS ldb_v, $cnt AS ldb_n FROM $source GROUP BY $q ORDER BY $cnt DESC, $q LIMIT $limit";
    }

    /**
     * Numeric expression and filter for a histogram: numbers as floats, dates as Unix seconds.
     * @param string $kind 'number' | 'date'
     * @return array{0:string,1:string} [expression, WHERE condition]
     */
    public static function histogramExpr(string $driver, string $q, string $kind): array
    {
        if ($kind === 'date') {
            switch ($driver) {
                case 'mysql':
                    // TO_SECONDS works before 1970 (UNIX_TIMESTAMP does not); 62167219200 = TO_SECONDS('1970-01-01').
                    return ["(TO_SECONDS($q) - 62167219200)", "$q IS NOT NULL"];
                case 'pgsql':
                    return ["EXTRACT(EPOCH FROM $q)", "$q IS NOT NULL AND isfinite($q)"];
                case 'sqlsrv':
                    return ["CAST(DATEDIFF_BIG(SECOND, '19700101', $q) AS FLOAT)", "$q IS NOT NULL"];
                default:
                    return ["((julianday($q) - 2440587.5) * 86400.0)", "julianday($q) IS NOT NULL"];
            }
        }
        switch ($driver) {
            case 'pgsql':
                return ["CAST($q AS double precision)", "$q IS NOT NULL"];
            case 'sqlsrv':
                return ["CAST($q AS FLOAT)", "$q IS NOT NULL"];
            case 'sqlite':
                return [$q, "typeof($q) IN ('integer', 'real')"];
            default:
                return [$q, "$q IS NOT NULL"];
        }
    }

    /** lo, hi and n of the histogram expression. */
    public static function rangeSql(string $driver, string $source, string $expr, string $where): string
    {
        return "SELECT MIN($expr) AS lo, MAX($expr) AS hi, " . self::count($driver, '*') . " AS n FROM $source WHERE $where";
    }

    /** Rows {ldb_b (bucket index, may equal count for the maximum), ldb_n}. */
    public static function bucketSql(string $driver, string $source, string $expr, string $where, float $lo, float $width): string
    {
        $ratio = '(' . $expr . ' - (' . self::number($lo) . ')) / (' . self::number($width) . ')';
        // SQLite has FLOOR only with the optional math functions; the ratio is >= 0, so truncation is floor.
        $b = $driver === 'sqlite' ? 'CAST(' . $ratio . ' AS INTEGER)' : 'FLOOR(' . $ratio . ')';
        return 'SELECT ldb_b, ' . self::count($driver, '*') . " AS ldb_n FROM (SELECT $b AS ldb_b FROM $source WHERE $where) ldb_h GROUP BY ldb_b";
    }

    /** Finite float as an SQL numeric literal every engine reads as a number (wrap negatives in parentheses). */
    public static function number(float $v): string
    {
        if (!is_finite($v)) {
            throw new \InvalidArgumentException('Not a finite number');
        }
        if ($v == floor($v) && abs($v) < 1e15) {
            return sprintf('%.1F', $v);
        }
        return sprintf('%.17E', $v);
    }
}
