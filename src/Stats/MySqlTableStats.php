<?php

declare(strict_types=1);

namespace Ldb\Stats;

/** MySQL / MariaDB: information_schema.TABLES (+ mysql.innodb_table_stats when readable). */
final class MySqlTableStats extends TableStats
{
    /** Engines whose TABLE_ROWS is an exact count. */
    private const EXACT_ENGINES = ['myisam', 'aria', 'memory', 'heap'];

    public function estimate(string $table, bool $isView): array
    {
        if ($isView) {
            return ['estimate' => null, 'tablesample' => false];
        }
        $r = $this->row(
            'SELECT TABLE_ROWS AS table_rows FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [(string) $this->db->currentDatabase(), $table],
        );
        return ['estimate' => self::intOrNull($r['table_rows'] ?? null), 'tablesample' => false];
    }

    protected function engineHealth(string $table, array $info): array
    {
        $db = (string) $this->db->currentDatabase();
        $unavailable = [];
        $r = $this->row(
            'SELECT ENGINE AS engine, TABLE_ROWS AS table_rows, DATA_LENGTH AS data_length, INDEX_LENGTH AS index_length,
                    DATA_FREE AS data_free, AUTO_INCREMENT AS auto_increment, UPDATE_TIME AS update_time,
                    CHECK_TIME AS check_time, CREATE_TIME AS create_time
             FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [$db, $table],
        );
        $engine = strtolower((string) ($r['engine'] ?? ''));
        $rows = self::intOrNull($r['table_rows'] ?? null);
        $maintenance = [
            'created' => $r['create_time'] ?? null,
            'updated' => $r['update_time'] ?? null,
            'checked' => $r['check_time'] ?? null,
        ];
        if ($engine === 'innodb') {
            $maintenance['stats_updated'] = $this->optional(
                fn() => $this->value('SELECT last_update FROM mysql.innodb_table_stats WHERE database_name = ? AND table_name = ?', [$db, $table]),
                'stats_updated',
                $unavailable,
            );
        }

        $identity = [];
        $next = self::decimal($r['auto_increment'] ?? null);
        foreach (self::identityColumns($info) as $c) {
            // AUTO_INCREMENT is the next value: the last one used is one less.
            $current = $next === null ? null : Headroom::minusOne($next);
            $identity[] = Headroom::entry(
                (string) $c['name'],
                (string) ($c['full_type'] ?? $c['type']),
                $current,
                Headroom::maxFor('mysql', (string) $c['type'], !empty($c['unsigned'])),
            );
        }

        return [
            'rows' => ['estimate' => $rows, 'exact' => in_array($engine, self::EXACT_ENGINES, true) ? $rows : null],
            'size' => [
                'data' => self::intOrNull($r['data_length'] ?? null),
                'index' => self::intOrNull($r['index_length'] ?? null),
                'free' => self::intOrNull($r['data_free'] ?? null),
                'free_scope' => 'table',
            ],
            'engine' => $r['engine'] ?? null,
            'maintenance' => $maintenance,
            'identity' => $identity,
            'unavailable' => $unavailable,
        ];
    }
}
