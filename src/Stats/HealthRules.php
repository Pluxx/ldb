<?php

declare(strict_types=1);

namespace Ldb\Stats;

/**
 * Table health warnings (pure, table.health). Each warning is {id, severity, params, action}:
 * the UI translates `tstats.warn.<id>.*`; action names an existing maintenance operation
 * (table.maintenance: optimize | analyze | vacuum) or is null.
 */
final class HealthRules
{
    /** Reclaimable space (MySQL DATA_FREE) worth an OPTIMIZE: share of the table and absolute floor. */
    public const FREE_RATIO = 0.2;
    public const FREE_MIN_BYTES = 10485760;
    /** PostgreSQL dead tuples worth a VACUUM. */
    public const DEAD_RATIO = 0.2;
    public const DEAD_MIN = 1000;
    /** PostgreSQL rows modified since the last ANALYZE. */
    public const STALE_RATIO = 0.2;
    public const STALE_MIN = 1000;
    /** SQLite free pages (whole database file). */
    public const SQLITE_FREE_RATIO = 0.2;
    public const SQLITE_FREE_MIN_BYTES = 1048576;

    /** @return array<int,array{id:string,severity:string,params:array,action:?string}> */
    public static function warnings(string $driver, array $h): array
    {
        $out = [];
        $add = static function (string $id, string $severity, array $params = [], ?string $action = null) use (&$out): void {
            $out[] = ['id' => $id, 'severity' => $severity, 'params' => $params, 'action' => $action];
        };

        foreach ($h['identity'] ?? [] as $idn) {
            if (($idn['level'] ?? 'ok') !== 'ok') {
                $add('headroom', (string) $idn['level'], ['column' => $idn['column'], 'percent' => $idn['percent']]);
            }
        }
        if (empty($h['primary_key'])) {
            $add('no_primary_key', 'warning');
        }
        if ((int) ($h['index_count'] ?? 0) === 0) {
            $add('no_indexes', 'warning');
        }

        $size = $h['size'] ?? [];
        $total = (int) ($size['data'] ?? 0) + (int) ($size['index'] ?? 0);
        $free = $size['free'] ?? null;
        if ($driver === 'mysql' && $free !== null && $free >= self::FREE_MIN_BYTES && $total > 0 && $free >= self::FREE_RATIO * $total) {
            $add('fragmented', 'info', ['free' => $free], 'optimize');
        }
        if ($driver === 'sqlite' && $free !== null && $free >= self::SQLITE_FREE_MIN_BYTES
            && ($size['file'] ?? 0) > 0 && $free >= self::SQLITE_FREE_RATIO * $size['file']) {
            $add('sqlite_free', 'info', ['free' => $free], 'vacuum');
        }

        $dead = $h['dead'] ?? null;
        if ($driver === 'pgsql' && is_array($dead)) {
            $d = (int) ($dead['dead'] ?? 0);
            $live = (int) ($dead['live'] ?? 0);
            if ($d >= self::DEAD_MIN && $d >= self::DEAD_RATIO * ($d + $live)) {
                $add('dead_tuples', 'warning', ['dead' => $d, 'percent' => round($d / max(1, $d + $live) * 100, 1)], 'vacuum');
            }
            $m = $h['maintenance'] ?? [];
            $rows = (int) ($h['rows']['exact'] ?? $h['rows']['estimate'] ?? 0);
            if (($live > 0 || $rows > 0) && empty($m['last_analyze']) && empty($m['last_autoanalyze'])) {
                $add('never_analyzed', 'info', [], 'analyze');
            } else {
                $mod = $dead['modified_since_analyze'] ?? null;
                if ($mod !== null && $mod >= self::STALE_MIN && $mod >= self::STALE_RATIO * max(1, $live)) {
                    $add('stale_stats', 'info', ['modified' => (int) $mod], 'analyze');
                }
            }
        }
        return $out;
    }
}
