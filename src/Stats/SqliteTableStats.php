<?php

declare(strict_types=1);

namespace Ldb\Stats;

/**
 * SQLite: MAX(rowid) as the row estimate, dbstat for sizes (when compiled in), free pages of the
 * whole database file (PRAGMA freelist_count), sqlite_sequence for AUTOINCREMENT counters.
 */
final class SqliteTableStats extends TableStats
{
    public function estimate(string $table, bool $isView): array
    {
        if ($isView) {
            return ['estimate' => null, 'tablesample' => false];
        }
        return ['estimate' => $this->maxRowid($table), 'tablesample' => false];
    }

    /** O(log n) upper bound of the row count; null for WITHOUT ROWID tables. */
    private function maxRowid(string $table): ?int
    {
        try {
            return (int) $this->value('SELECT MAX(rowid) FROM ' . $this->db->quoteTable($table));
        } catch (\PDOException $e) {
            return null;
        }
    }

    protected function engineHealth(string $table, array $info): array
    {
        $unavailable = [];
        $size = $this->optional(fn(): array => [
            'data' => self::intOrNull($this->value('SELECT SUM(pgsize) FROM dbstat WHERE name = ?', [$table])),
            'index' => (int) $this->value(
                "SELECT SUM(pgsize) FROM dbstat WHERE name IN (SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = ?)",
                [$table],
            ),
        ], 'size', $unavailable, []);
        $pageSize = (int) $this->value('PRAGMA page_size');
        $pages = (int) $this->value('PRAGMA page_count');
        $freePages = (int) $this->value('PRAGMA freelist_count');
        $size['free'] = $freePages * $pageSize;
        $size['free_scope'] = 'database';
        $size['file'] = $pages * $pageSize;

        $identity = [];
        foreach (self::identityColumns($info) as $c) {
            $seq = $this->optional(
                fn() => $this->value('SELECT seq FROM sqlite_sequence WHERE name = ?', [$table]),
                'identity',
                $unavailable,
            );
            $current = $seq !== null ? self::decimal($seq) : self::decimal($this->maxRowid($table) ?? 0);
            $identity[] = Headroom::entry((string) $c['name'], (string) ($c['full_type'] ?? $c['type']), $current, Headroom::maxFor('sqlite', (string) $c['type']));
        }
        // sqlite_sequence only exists once a table with AUTOINCREMENT was created: not an error.
        $unavailable = array_values(array_diff($unavailable, ['identity']));

        return [
            'rows' => ['estimate' => $this->maxRowid($table)],
            'size' => $size,
            'identity' => $identity,
            'unavailable' => $unavailable,
        ];
    }
}
