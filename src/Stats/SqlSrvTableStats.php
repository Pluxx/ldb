<?php

declare(strict_types=1);

namespace Ldb\Stats;

/**
 * SQL Server: sys.partitions / sys.allocation_units (sizes like sp_spaceused, no VIEW DATABASE
 * STATE needed), sys.identity_columns, STATS_DATE over sys.stats.
 */
final class SqlSrvTableStats extends TableStats
{
    private const PAGE = 8192;

    /**
     * TABLESAMPLE picks whole data pages, so on a table of a few pages it returns all rows or none
     * (an empty profile). Below this many in-row data pages (8 MB) the first n rows are read instead.
     */
    public const MIN_TABLESAMPLE_PAGES = 1000;

    public function estimate(string $table, bool $isView): array
    {
        if ($isView) {
            return ['estimate' => null, 'tablesample' => false];
        }
        $qt = $this->db->quoteTable($table);
        $r = $this->row(
            'SELECT (SELECT SUM(p.rows) FROM sys.partitions p WHERE p.object_id = OBJECT_ID(?) AND p.index_id IN (0, 1)) AS n,
                    (SELECT SUM(a.data_pages) FROM sys.partitions p
                       JOIN sys.allocation_units a ON a.container_id = p.hobt_id AND a.type = 1
                     WHERE p.object_id = OBJECT_ID(?) AND p.index_id IN (0, 1)) AS pages',
            [$qt, $qt],
        );
        return [
            'estimate' => self::intOrNull($r['n'] ?? null),
            'tablesample' => (self::intOrNull($r['pages'] ?? null) ?? 0) >= self::MIN_TABLESAMPLE_PAGES,
        ];
    }

    protected function engineHealth(string $table, array $info): array
    {
        $qt = $this->db->quoteTable($table);
        $unavailable = [];
        $s = $this->optional(fn(): array => $this->row(
            'SELECT SUM(a.total_pages) AS reserved, SUM(a.used_pages) AS used,
                    SUM(CASE WHEN a.type <> 1 THEN a.used_pages WHEN p.index_id < 2 THEN a.data_pages ELSE 0 END) AS data_pages
             FROM sys.partitions p JOIN sys.allocation_units a ON a.container_id = p.partition_id
             WHERE p.object_id = OBJECT_ID(?)',
            [$qt],
        ), 'size', $unavailable, []);
        $size = [];
        if (isset($s['reserved'])) {
            $data = (int) $s['data_pages'];
            $size = [
                'data' => $data * self::PAGE,
                'index' => max(0, (int) $s['used'] - $data) * self::PAGE,
                'free' => max(0, (int) $s['reserved'] - (int) $s['used']) * self::PAGE,
                'free_scope' => 'table',
            ];
        }

        $st = $this->optional(fn(): array => $this->row(
            'SELECT CONVERT(VARCHAR(33), MAX(STATS_DATE(s.object_id, s.stats_id)), 126) AS newest,
                    CONVERT(VARCHAR(33), MIN(STATS_DATE(s.object_id, s.stats_id)), 126) AS oldest
             FROM sys.stats s WHERE s.object_id = OBJECT_ID(?)',
            [$qt],
        ), 'stats_updated', $unavailable, []);

        $identity = [];
        $ids = $this->optional(fn(): array => $this->rows(
            'SELECT ic.name AS name, TYPE_NAME(ic.system_type_id) AS type, ic.[precision] AS prec,
                    CAST(ic.last_value AS DECIMAL(38, 0)) AS last_value
             FROM sys.identity_columns ic WHERE ic.object_id = OBJECT_ID(?)',
            [$qt],
        ), 'identity', $unavailable, []);
        foreach ($ids as $r) {
            $type = strtolower((string) $r['type']);
            $identity[] = Headroom::entry(
                (string) $r['name'],
                $type,
                self::decimal($r['last_value'] ?? null),
                Headroom::maxFor('sqlsrv', $type, false, self::intOrNull($r['prec'] ?? null)),
            );
        }

        return [
            'rows' => ['estimate' => $this->estimate($table, false)['estimate']],
            'size' => $size,
            'maintenance' => ['stats_updated' => $st['newest'] ?? null, 'stats_oldest' => $st['oldest'] ?? null],
            'identity' => $identity,
            'unavailable' => $unavailable,
        ];
    }
}
