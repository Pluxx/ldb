<?php

declare(strict_types=1);

namespace Ldb\Insights;

/**
 * Index health of a database (db.indexHealth), computed from DriverInterface::indexCatalog() and
 * ::indexUsage(). Pure: no database access, so every rule is unit tested.
 *
 * - duplicates: identical indexes on the same table (same access method, key columns incl. order and
 *   direction, INCLUDE columns, partial-index predicate). The strongest one is kept (primary key >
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
        $duplicates = [];
        $redundant = [];
        $noPk = [];
        $unindexedFks = [];
        $indexCount = 0;
        $byKey = [];

        foreach ($catalog as $table) {
            $tname = (string) $table['name'];
            $indexes = array_values(array_map([self::class, 'normalize'], (array) ($table['indexes'] ?? [])));
            $indexCount += count($indexes);
            foreach ($indexes as $ix) {
                $byKey[$tname . "\0" . $ix['name']] = $ix;
            }

            // duplicates: group identical signatures, keep the strongest
            $dropped = [];
            $groups = [];
            foreach ($indexes as $i => $ix) {
                if (!$ix['opaque']) {
                    $groups[self::signature($ix)][] = $i;
                }
            }
            foreach ($groups as $members) {
                if (count($members) < 2) {
                    continue;
                }
                usort($members, function (int $a, int $b) use ($indexes): int {
                    return self::rank($indexes[$b]) <=> self::rank($indexes[$a])
                        ?: ((int) $indexes[$a]['droppable'] <=> (int) $indexes[$b]['droppable'])
                        ?: strcmp($indexes[$a]['name'], $indexes[$b]['name']);
                });
                $keep = $indexes[$members[0]];
                foreach (array_slice($members, 1) as $i) {
                    $ix = $indexes[$i];
                    // never the clustered index, never a unique index in favour of a non-unique one
                    if ($ix['clustered'] || ($ix['unique'] && !$keep['unique'])) {
                        continue;
                    }
                    $dropped[$i] = true;
                    $duplicates[] = [
                        'table' => $tname,
                        'index' => $ix['name'],
                        'columns' => self::display($ix),
                        'unique' => $ix['unique'],
                        'constraint' => $ix['constraint'],
                        'duplicate_of' => $keep['name'],
                        'drop_sql' => self::dropSql($driver, $quote, $container, $tname, $ix),
                    ];
                }
            }

            // redundant: plain B-tree index = strict left prefix of another B-tree index
            foreach ($indexes as $i => $a) {
                if (isset($dropped[$i]) || $a['opaque'] || $a['unique'] || $a['primary'] || $a['constraint'] || $a['clustered'] || $a['family'] !== 'btree') {
                    continue;
                }
                $cover = null;
                foreach ($indexes as $j => $b) {
                    if ($i === $j || isset($dropped[$j]) || $b['opaque'] || $b['family'] !== 'btree' || $b['predicate'] !== $a['predicate']) {
                        continue;
                    }
                    if (count($a['keys']) >= count($b['keys']) || array_slice($b['keys'], 0, count($a['keys'])) !== $a['keys']) {
                        continue;
                    }
                    if (!$b['clustered'] && array_diff($a['include'], $b['columns'], $b['include']) !== []) {
                        continue;
                    }
                    if ($cover === null || count($b['keys']) < count($cover['keys'])
                        || (count($b['keys']) === count($cover['keys']) && strcmp($b['name'], $cover['name']) < 0)) {
                        $cover = $b;
                    }
                }
                if ($cover !== null) {
                    $redundant[] = [
                        'table' => $tname,
                        'index' => $a['name'],
                        'columns' => self::display($a),
                        'covered_by' => $cover['name'],
                        'covered_by_columns' => self::display($cover),
                        'drop_sql' => self::dropSql($driver, $quote, $container, $tname, $a),
                    ];
                }
            }

            // tables without a primary key
            $hasPk = false;
            $uniqueIndex = null;
            foreach ($indexes as $ix) {
                $hasPk = $hasPk || $ix['primary'];
                if ($uniqueIndex === null && $ix['unique'] && $ix['predicate'] === null && !$ix['opaque']) {
                    $uniqueIndex = $ix['name'];
                }
            }
            if (!$hasPk) {
                $noPk[] = ['table' => $tname, 'unique_index' => $uniqueIndex];
            }

            // foreign keys without a supporting index
            foreach ((array) ($table['foreign_keys'] ?? []) as $fk) {
                $cols = array_values(array_map('strval', (array) ($fk['columns'] ?? [])));
                if ($cols === [] || self::supported($cols, $indexes)) {
                    continue;
                }
                $unindexedFks[] = [
                    'table' => $tname,
                    'name' => (string) ($fk['name'] ?? ''),
                    'columns' => $cols,
                    'ref_table' => (string) ($fk['ref_table'] ?? ''),
                ];
            }
        }

        return [
            'driver' => $driver,
            'tables' => count($catalog),
            'indexes' => $indexCount,
            'duplicates' => $duplicates,
            'redundant' => $redundant,
            'unused' => self::unused($usage, $byKey, $driver, $quote, $container),
            'no_primary_key' => $noPk,
            'unindexed_foreign_keys' => $unindexedFks,
        ];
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

    /** @param array<string,array> $byKey normalized catalog indexes by "table\0index" */
    private static function unused(array $usage, array $byKey, string $driver, callable $quote, ?string $container): array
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
                    'drop_sql' => self::dropSql($driver, $quote, $container, $table, $ix),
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
            $keys[] = $c . (!empty($desc[$i]) ? ' DESC' : '');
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
            'opaque' => !empty($ix['opaque']) || $columns === [],
        ];
    }

    private static function signature(array $ix): string
    {
        $include = $ix['include'];
        sort($include);
        return json_encode([$ix['family'], $ix['keys'], $include, $ix['predicate']]) ?: '';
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
