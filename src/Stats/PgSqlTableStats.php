<?php

declare(strict_types=1);

namespace Ldb\Stats;

/** PostgreSQL: pg_class / pg_stat_user_tables / pg_sequences. */
final class PgSqlTableStats extends TableStats
{
    private const UNKNOWN_BYTES = 1048576;
    private const PAGE = 8192;
    private const ISO = "'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"'";

    public function estimate(string $table, bool $isView): array
    {
        $r = $this->row(
            // before PostgreSQL 14 only the partitions have a row count
            'SELECT GREATEST(c.reltuples, (SELECT SUM(p.reltuples) FROM pg_inherits i JOIN pg_class p ON p.oid = i.inhrelid
                                           WHERE i.inhparent = c.oid AND c.relkind = \'p\' AND p.reltuples > 0)) AS reltuples,
                    c.relkind AS relkind, s.n_live_tup AS live,
                    pg_relation_size(c.oid) + COALESCE((SELECT SUM(pg_relation_size(i.inhrelid)) FROM pg_inherits i WHERE i.inhparent = c.oid), 0) AS bytes
             FROM pg_class c LEFT JOIN pg_stat_user_tables s ON s.relid = c.oid
             WHERE c.oid = to_regclass(?)',
            [$this->db->quoteTable($table)],
        );
        $kind = (string) ($r['relkind'] ?? '');
        if ($isView || $kind === 'v') {
            return ['estimate' => null, 'tablesample' => false];
        }
        $est = self::bestEstimate($r['reltuples'] ?? null, $r['live'] ?? null);
        if ($est === 0 && (int) ($r['bytes'] ?? 0) > self::UNKNOWN_BYTES) {
            $est = null; // never analyzed and statistics not yet collected, but not small: unknown
        }
        $isLarge = (int) ($r['bytes'] ?? 0) >= self::MIN_TABLESAMPLE_PAGES * self::PAGE;
        return ['estimate' => $est, 'tablesample' => $isLarge && in_array($kind, ['r', 'p', 'm'], true)];
    }

    /** reltuples is -1 (PG 14+) or 0 before the first ANALYZE; n_live_tup is tracked continuously. */
    private static function bestEstimate($reltuples, $live): ?int
    {
        $a = is_numeric($reltuples) && (float) $reltuples >= 0 ? (int) round((float) $reltuples) : null;
        $b = self::intOrNull($live);
        if ($a === null) {
            return $b;
        }
        return $b === null ? $a : max($a, $b);
    }

    protected function engineHealth(string $table, array $info): array
    {
        $unavailable = [];
        $iso = static fn(string $col): string => "to_char(s.$col AT TIME ZONE 'UTC', " . self::ISO . ") AS $col";
        $r = $this->row(
            'SELECT c.reltuples AS reltuples, c.relkind AS relkind,
                    pg_table_size(c.oid) AS data_size, pg_indexes_size(c.oid) AS index_size,
                    s.n_live_tup AS live, s.n_dead_tup AS dead, s.n_mod_since_analyze AS modified, '
                . implode(', ', array_map($iso, ['last_vacuum', 'last_autovacuum', 'last_analyze', 'last_autoanalyze']))
                . ' FROM pg_class c LEFT JOIN pg_stat_user_tables s ON s.relid = c.oid WHERE c.oid = to_regclass(?)',
            [$this->db->quoteTable($table)],
        );
        $hasStats = array_key_exists('live', $r) && $r['live'] !== null;

        $identity = [];
        foreach (self::identityColumns($info) as $c) {
            $seq = $this->optional(fn() => $this->row(
                "SELECT s.last_value AS last_value, s.max_value AS max_value
                 FROM pg_sequences s
                 WHERE quote_ident(s.schemaname) || '.' || quote_ident(s.sequencename) = pg_get_serial_sequence(?, ?)",
                [$this->db->quoteTable($table), (string) $c['name']],
            ), 'identity', $unavailable, []);
            $max = Headroom::min(Headroom::maxFor('pgsql', (string) $c['type']), self::decimal($seq['max_value'] ?? null));
            $identity[] = Headroom::entry((string) $c['name'], (string) ($c['full_type'] ?? $c['type']), self::decimal($seq['last_value'] ?? null), $max);
        }

        return [
            'rows' => ['estimate' => self::bestEstimate($r['reltuples'] ?? null, $r['live'] ?? null)],
            'size' => [
                'data' => self::intOrNull($r['data_size'] ?? null),
                'index' => self::intOrNull($r['index_size'] ?? null),
            ],
            'dead' => $hasStats ? [
                'live' => self::intOrNull($r['live']),
                'dead' => self::intOrNull($r['dead'] ?? null),
                'modified_since_analyze' => self::intOrNull($r['modified'] ?? null),
            ] : null,
            'maintenance' => [
                'last_vacuum' => $r['last_vacuum'] ?? null,
                'last_autovacuum' => $r['last_autovacuum'] ?? null,
                'last_analyze' => $r['last_analyze'] ?? null,
                'last_autoanalyze' => $r['last_autoanalyze'] ?? null,
            ],
            'identity' => $identity,
            'unavailable' => $unavailable,
        ];
    }
}
