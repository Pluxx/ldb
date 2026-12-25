<?php

declare(strict_types=1);

namespace Ldb\Insights;

/**
 * Index health of a database (db.indexHealth), computed from DriverInterface::indexCatalog() and
 * ::indexUsage(). Pure: no database access, so every rule is unit tested.
 *
 * - duplicates: identical indexes on the same table (same access method, key columns incl. order,
 *   direction, collation, operator class and place of NULLs, INCLUDE columns, partial-index predicate). The strongest one is kept (primary key >
 *   constraint > unique > plain, then one that cannot be dropped, then by name); dropping any of the
 *   others never changes a constraint because the kept one enforces the same.
 * - redundant: a plain (non-unique) B-tree index whose key columns are a strict left prefix of another
 *   B-tree index with the same predicate (and whose INCLUDE columns that index also carries). Unique and
 *   primary key indexes are never redundant: dropping them would remove a constraint.
 * - unused: indexes with zero scans in the usage statistics; primary key, unique and constraint
 *   indexes are left out.
 * - SQL Server clustered indexes (type CLUSTERED / CLUSTERED COLUMNSTORE) are the table itself: dropping
 *   one rebuilds the table as a heap and every other index with it, so they are never suggested for
 *   dropping (kept among duplicates, never redundant or unused); they still cover other indexes.
 * - tables without a primary key; foreign keys whose columns are not the leading columns of any
 *   B-tree/hash index without predicate (the referencing side is scanned on every parent DELETE/UPDATE).
 *
 * Suggested DROP statements are only text for the user to copy; nothing is executed.
 */
final class IndexHealth
{
    /**
     * @param array<int,array{name:string,indexes:array,foreign_keys:array}> $catalog DriverInterface::indexCatalog()
     * @param array<string,mixed> $usage DriverInterface::indexUsage()
     * @param callable(string):string $quote identifier quoting of the driver
     * @param ?string $container database (MySQL) or schema (PostgreSQL / SQL Server) to qualify names with
     * @return array{driver:string,tables:int,indexes:int,duplicates:array,redundant:array,unused:array,
     *   no_primary_key:array,unindexed_foreign_keys:array}
     */
    public static function analyze(array $catalog, array $usage, string $driver, callable $quote, ?string $container): array
    {
        $drop = static fn(string $table, array $ix): ?string => self::dropSql($driver, $quote, $container, $table, $ix);
        $duplicates = [];
        $redundant = [];
        $noPk = [];
        $unindexedFks = [];
        $indexCount = 0;
        $byKey = [];
        foreach ($catalog as $table) {
            $name = (string) $table['name'];
            $indexes = array_values(array_map([self::class, 'normalize'], (array) ($table['indexes'] ?? [])));
            $indexCount += count($indexes);
            foreach ($indexes as $ix) {
                $byKey[$name . "\0" . $ix['name']] = $ix;
            }
            $duplicatesHere = self::duplicates($name, $indexes, $drop);
            $duplicates = array_merge($duplicates, array_values($duplicatesHere));
            $redundant = array_merge($redundant, self::redundant($name, array_diff_key($indexes, $duplicatesHere), $drop));
            if (!in_array(true, array_column($indexes, 'primary'), true)) {
                $noPk[] = ['table' => $name, 'unique_index' => self::firstUnique($indexes)];
            }
            $unindexedFks = array_merge($unindexedFks, self::unindexedForeignKeys($name, (array) ($table['foreign_keys'] ?? []), $indexes));
        }

        return [
            'driver' => $driver,
            'tables' => count($catalog),
            'indexes' => $indexCount,
            'duplicates' => $duplicates,
            'redundant' => $redundant,
            'unused' => self::unused($usage, $byKey, $drop),
            'no_primary_key' => $noPk,
            'unindexed_foreign_keys' => $unindexedFks,
        ];
    }

    /**
     * Indexes with the same signature as a stronger one, which is kept.
     * @param array<int,array> $indexes
     * @param callable(string,array):?string $drop DROP text of an index of a table
     * @return array<int,array> position in $indexes => finding
     */
    private static function duplicates(string $table, array $indexes, callable $drop): array
    {
        $groups = [];
        foreach ($indexes as $i => $ix) {
            if (!$ix['opaque']) {
                $groups[self::signature($ix)][] = $i;
            }
        }
        $out = [];
        foreach ($groups as $members) {
            usort($members, function (int $a, int $b) use ($indexes): int {
                return self::rank($indexes[$b]) <=> self::rank($indexes[$a])
                    ?: ((int) $indexes[$a]['droppable'] <=> (int) $indexes[$b]['droppable'])
                    ?: strcmp($indexes[$a]['name'], $indexes[$b]['name']);
            });
            $keep = $indexes[$members[0]];
            foreach (array_slice($members, 1) as $i) {
                $ix = $indexes[$i];
                // never the clustered index, never a unique index in favour of a non-unique one, never a
                // constraint in favour of a plain index (foreign keys may refer to it)
                if ($ix['clustered'] || ($ix['constraint'] && !$keep['constraint']) || ($ix['unique'] && !$keep['unique'])) {
                    continue;
                }
                $out[$i] = [
                    'table' => $table,
                    'index' => $ix['name'],
                    'columns' => self::display($ix),
                    'unique' => $ix['unique'],
                    'constraint' => $ix['constraint'],
                    'duplicate_of' => $keep['name'],
                    'drop_sql' => $drop($table, $ix),
                ];
            }
        }
        return $out;
    }

    /**
     * Plain B-tree indexes that are a strict left prefix of another one.
     * @param array<int,array> $indexes without duplicates
     * @param callable(string,array):?string $drop DROP text of an index of a table
     */
    private static function redundant(string $table, array $indexes, callable $drop): array
    {
        $out = [];
        foreach ($indexes as $ix) {
            if ($ix['opaque'] || $ix['unique'] || $ix['primary'] || $ix['constraint'] || $ix['clustered'] || $ix['family'] !== 'btree') {
                continue;
            }
            // the shortest covering index, then by name
            $cover = null;
            foreach ($indexes as $other) {
                if (self::covers($other, $ix) && ($cover === null || count($other['keys']) < count($cover['keys'])
                    || (count($other['keys']) === count($cover['keys']) && strcmp($other['name'], $cover['name']) < 0))) {
                    $cover = $other;
                }
            }
            if ($cover !== null) {
                $out[] = [
                    'table' => $table,
                    'index' => $ix['name'],
                    'columns' => self::display($ix),
                    'covered_by' => $cover['name'],
                    'covered_by_columns' => self::display($cover),
                    'drop_sql' => $drop($table, $ix),
                ];
            }
        }
        return $out;
    }

    /** Whether the B-tree index $big serves everything $small does: longer key with the same start, same rows, all columns. */
    private static function covers(array $big, array $small): bool
    {
        $n = count($small['keys']);
        return !$big['opaque'] && $big['family'] === 'btree' && $big['predicate'] === $small['predicate']
            && count($big['keys']) > $n && array_slice($big['keys'], 0, $n) === $small['keys']
            && ($big['clustered'] || array_diff($small['include'], $big['columns'], $big['include']) === []);
    }

    /** Name of the first unique index over all rows (a primary key candidate). */
    private static function firstUnique(array $indexes): ?string
    {
        foreach ($indexes as $ix) {
            if ($ix['unique'] && $ix['predicate'] === null && !$ix['opaque']) {
                return $ix['name'];
            }
        }
        return null;
    }

    private static function unindexedForeignKeys(string $table, array $foreignKeys, array $indexes): array
    {
        $out = [];
        foreach ($foreignKeys as $fk) {
            $cols = array_values(array_map('strval', (array) ($fk['columns'] ?? [])));
            if ($cols === [] || self::supported($cols, $indexes)) {
                continue;
            }
            $out[] = [
                'table' => $table,
                'name' => (string) ($fk['name'] ?? ''),
                'columns' => $cols,
                'ref_table' => (string) ($fk['ref_table'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Dialect-correct statement that drops one index, or null when it cannot be dropped on its own
     * (primary key, SQLite constraint autoindex).
     * @param callable(string):string $quote
     */
    public static function dropSql(string $driver, callable $quote, ?string $container, string $table, array $ix): ?string
    {
        if (!empty($ix['primary']) || (array_key_exists('droppable', $ix) && !$ix['droppable'])) {
            return null;
        }
        $name = (string) $ix['name'];
        $prefix = $container !== null && $container !== '' ? $quote($container) . '.' : '';
        $qt = $prefix . $quote($table);
        switch ($driver) {
            case 'mysql':
                return 'ALTER TABLE ' . $qt . ' DROP INDEX ' . $quote($name) . ';';
            case 'pgsql':
                return !empty($ix['constraint'])
                    ? 'ALTER TABLE ' . $qt . ' DROP CONSTRAINT ' . $quote($name) . ';'
                    : 'DROP INDEX ' . $prefix . $quote($name) . ';';
            case 'sqlsrv':
                return !empty($ix['constraint'])
                    ? 'ALTER TABLE ' . $qt . ' DROP CONSTRAINT ' . $quote($name) . ';'
                    : 'DROP INDEX ' . $quote($name) . ' ON ' . $qt . ';';
            case 'sqlite':
                return 'DROP INDEX ' . $quote($name) . ';';
        }
        return null;
    }

    /**
     * @param array<string,array> $byKey normalized catalog indexes by "table\0index"
     * @param callable(string,array):?string $drop DROP text of an index of a table
     */
    private static function unused(array $usage, array $byKey, callable $drop): array
    {
        $items = [];
        $available = !empty($usage['available']);
        if ($available) {
            foreach ((array) ($usage['rows'] ?? []) as $r) {
                $table = (string) ($r['table'] ?? '');
                $ix = $byKey[$table . "\0" . (string) ($r['index'] ?? '')] ?? null;
                if ($ix === null || (int) ($r['scans'] ?? 0) !== 0 || $ix['primary'] || $ix['unique'] || $ix['constraint'] || $ix['clustered']) {
                    continue;
                }
                $items[] = [
                    'table' => $table,
                    'index' => $ix['name'],
                    'columns' => self::display($ix),
                    'scans' => 0,
                    'drop_sql' => $drop($table, $ix),
                ];
            }
            usort($items, function (array $a, array $b): int {
                return strcmp($a['table'], $b['table']) ?: strcmp($a['index'], $b['index']);
            });
        }
        return [
            'available' => $available,
            'reason' => $available ? null : ($usage['reason'] ?? 'unsupported'),
            'source' => $usage['source'] ?? null,
            'since' => $usage['since'] ?? null,
            'resets_on_restart' => !empty($usage['resets_on_restart']),
            'items' => $items,
        ];
    }

    /** True when some B-tree / hash index without predicate starts with exactly these columns (any order). */
    private static function supported(array $fkCols, array $indexes): bool
    {
        $want = $fkCols;
        sort($want);
        foreach ($indexes as $ix) {
            if ($ix['opaque'] || $ix['predicate'] !== null || !in_array($ix['family'], ['btree', 'hash'], true)
                || count($ix['columns']) < count($want)) {
                continue;
            }
            $lead = array_slice($ix['columns'], 0, count($want));
            sort($lead);
            if ($lead === $want) {
                return true;
            }
        }
        return false;
    }

    private static function normalize(array $ix): array
    {
        $columns = array_values(array_map('strval', (array) ($ix['columns'] ?? [])));
        $desc = array_values(array_map('boolval', (array) ($ix['desc'] ?? [])));
        $keys = [];
        foreach ($columns as $i => $c) {
            $keys[] = implode(' ', array_filter([$c, $ix['operators'][$i] ?? '', !empty($desc[$i]) ? 'DESC' : '', $ix['nulls'][$i] ?? ''], 'strlen'));
        }
        $include = array_values(array_map('strval', (array) ($ix['include'] ?? [])));
        $predicate = isset($ix['predicate']) && trim((string) $ix['predicate']) !== ''
            ? (string) preg_replace('/\s+/', ' ', trim((string) $ix['predicate']))
            : null;
        $type = strtolower(trim((string) ($ix['type'] ?? '')));
        $family = in_array($type, ['', 'btree', 'clustered', 'nonclustered'], true) ? 'btree' : $type;
        $clustered = !empty($ix['clustered']) || $type === 'clustered' || $type === 'clustered columnstore';
        return [
            'name' => (string) $ix['name'],
            'columns' => $columns,
            'keys' => $keys,
            'include' => $include,
            'unique' => !empty($ix['unique']) || !empty($ix['primary']),
            'primary' => !empty($ix['primary']),
            'constraint' => !empty($ix['constraint']) || !empty($ix['primary']),
            'type' => $ix['type'] ?? null,
            'family' => $family,
            'clustered' => $clustered,
            'predicate' => $predicate,
            'droppable' => !array_key_exists('droppable', $ix) || (bool) $ix['droppable'],
            'nulls_not_distinct' => !empty($ix['nulls_not_distinct']),
            'opaque' => !empty($ix['opaque']) || $columns === [],
        ];
    }

    private static function signature(array $ix): string
    {
        $include = $ix['include'];
        sort($include);
        return json_encode([$ix['family'], $ix['keys'], $include, $ix['predicate'], $ix['nulls_not_distinct']]) ?: '';
    }

    private static function rank(array $ix): int
    {
        if ($ix['primary']) {
            return 5;
        }
        if ($ix['clustered']) {
            return 4;
        }
        if ($ix['unique']) {
            return $ix['constraint'] ? 3 : 2;
        }
        return 1;
    }

    /** Key columns (with DESC) followed by INCLUDE columns as "INCLUDE (…)". */
    private static function display(array $ix): array
    {
        $out = $ix['keys'];
        if ($ix['include'] !== []) {
            $out[] = 'INCLUDE (' . implode(', ', $ix['include']) . ')';
        }
        return $out;
    }
}
