<?php

declare(strict_types=1);

namespace Ldb\Diff;

use Ldb\Db\SqliteCreateTableParser;

/**
 * Compares a SOURCE snapshot (the desired state) with a TARGET snapshot (the database to
 * migrate) and lists the changes that make the target match the source. Pure: no database access.
 *
 * Change = {id, kind, object_type, table, object, fields, before, after, destructive, warnings}
 *   kind: table_added|table_removed|column_added|column_removed|column_changed|column_renamed|
 *         index_added|index_removed|index_changed|fk_added|fk_removed|fk_changed|
 *         check_added|check_removed|check_changed|option_changed|
 *         view_*|routine_*|trigger_*|event_* (added|removed|changed)
 *   before = target side, after = source side (display data; the planner reads the snapshots).
 *   The primary key is reported as index_* with object "PRIMARY".
 *   warnings: narrowing | not_null (target column nullable, source NOT NULL: the caller may count
 *   NULL rows and set destructive) | definition_missing
 */
final class SchemaComparer
{
    public const DEFAULT_OPTIONS = [
        'include' => ['tables' => true, 'views' => true, 'routines' => true, 'triggers' => true, 'events' => true],
        'ignore' => ['comments' => false, 'auto_increment' => true, 'collation' => false, 'column_order' => false, 'definer' => true],
        'detect_renames' => false,
    ];

    /** Drivers that can reorder columns (MySQL AFTER/FIRST, SQLite rebuild). */
    private const ORDERED_COLUMNS = ['mysql', 'sqlite'];

    private array $opts = self::DEFAULT_OPTIONS;
    private string $driver = 'mysql';
    private SchemaSnapshot $src;
    private SchemaSnapshot $tgt;
    /** @var array<int,array<string,mixed>> */
    private array $changes = [];

    /** Normalise user options (unknown keys dropped, values cast to bool). */
    public static function options(array $o): array
    {
        $out = self::DEFAULT_OPTIONS;
        foreach (['include', 'ignore'] as $group) {
            $given = isset($o[$group]) && is_array($o[$group]) ? $o[$group] : [];
            foreach ($out[$group] as $k => $v) {
                if (array_key_exists($k, $given)) {
                    $out[$group][$k] = self::truthy($given[$k]);
                }
            }
        }
        if (array_key_exists('detect_renames', $o)) {
            $out['detect_renames'] = self::truthy($o['detect_renames']);
        }
        return $out;
    }

    private static function truthy($v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'on';
    }

    /** @return array<int,array<string,mixed>> */
    public function compare(SchemaSnapshot $source, SchemaSnapshot $target, array $options = []): array
    {
        $this->opts = self::options($options);
        $this->driver = $target->driver();
        $this->src = $source;
        $this->tgt = $target;
        $this->changes = [];
        $inc = $this->opts['include'];

        if ($inc['tables']) {
            $this->compareTables();
        }
        if ($inc['views']) {
            $this->compareObjects('view', $source->views(), $target->views(), null);
        }
        if ($inc['routines']) {
            $this->compareObjects('routine', $source->routines(), $target->routines(), null);
        }
        if ($inc['triggers']) {
            $this->compareObjects('trigger', $source->triggers(), $target->triggers(), 'table');
        }
        if ($inc['events']) {
            $this->compareObjects('event', $source->events(), $target->events(), null);
        }
        return $this->changes;
    }

    /**
     * Differences in what compare() does not look at, one warning per table and one for the rest of the database,
     * and objects whose definition neither side may read.
     * Without them "no differences" would be wrong.
     * @return array<int,array{code:string,params:array{object:string,source:string,target:string},change:null}>
     */
    public static function notCompared(SchemaSnapshot $source, SchemaSnapshot $target, array $options = []): array
    {
        $include = self::options($options)['include'];
        $out = [];
        foreach (['views', 'routines', 'triggers', 'events'] as $type) {
            foreach ($include[$type] ? array_intersect_key($source->$type(), $target->$type()) : [] as $key => $object) {
                if ($object['ddl'] === null && $target->$type()[$key]['ddl'] === null) { // unreadable on both sides
                    $out[] = ['code' => 'not_compared', 'params' => ['object' => (string) $object['name'], 'source' => '?', 'target' => '?'], 'change' => null];
                }
            }
        }
        if (!$include['tables']) {
            return $out;
        }
        $lists = [(string) ($target->schema() ?? $target->database()) => [$source->uncompared(), $target->uncompared()]];
        foreach ($source->tables() as $name => $table) {
            $lists['"' . $name . '"'] = [$table['uncompared'], $target->table((string) $name)['uncompared'] ?? []];
        }
        foreach (self::reorderedTriggers($source, $target) as $table => [$from, $to]) {
            $lists['"' . $table . '"'] = [array_merge($lists['"' . $table . '"'][0] ?? [], $from), array_merge($lists['"' . $table . '"'][1] ?? [], $to)];
        }
        foreach ($lists as $object => [$s, $t]) {
            $s = array_map(static fn(string $x): string => Normalizer::unqualify($x, $source->driver(), $source->database(), $source->schema()), $s);
            $t = array_map(static fn(string $x): string => Normalizer::unqualify($x, $target->driver(), $target->database(), $target->schema()), $t);
            $onlySource = array_diff($s, $t);
            $onlyTarget = array_diff($t, $s);
            if ($onlySource || $onlyTarget) {
                $params = ['object' => trim((string) $object, '"'), 'source' => implode('; ', $onlySource) ?: '—', 'target' => implode('; ', $onlyTarget) ?: '—'];
                $out[] = ['code' => 'not_compared', 'params' => $params, 'change' => null];
            }
        }
        return $out;
    }

    /**
     * Triggers of the same event that both sides have but run in another order (MySQL, MariaDB).
     * @return array<string,array{0:string[],1:string[]}> table => order in the source / target
     */
    private static function reorderedTriggers(SchemaSnapshot $source, SchemaSnapshot $target): array
    {
        if ($source->driver() !== 'mysql') {
            return []; // PostgreSQL runs them by name, SQLite in no defined order
        }
        $order = static function (SchemaSnapshot $snapshot, SchemaSnapshot $other): array {
            $out = [];
            foreach (array_intersect_key($snapshot->triggers(), $other->triggers()) as $trigger) {
                $out[$trigger['table']][$trigger['event']][] = $trigger['name'];
            }
            return $out;
        };
        $to = $order($target, $source);
        $out = [];
        foreach ($order($source, $target) as $table => $events) {
            foreach ($events as $event => $names) {
                $other = $to[$table][$event] ?? [];
                if ($names !== $other && count($names) > 1) {
                    $out[(string) $table][0][] = $event . ': ' . implode(', ', $names);
                    $out[(string) $table][1][] = $event . ': ' . implode(', ', $other);
                }
            }
        }
        return $out;
    }

    /**
     * Counts per object type: {tables:{added,removed,changed}, views:{…}, routines, triggers,
     * events, total, destructive}. Column/index/… changes count their table as changed.
     */
    public static function summary(array $changes): array
    {
        $out = [];
        foreach (['tables', 'views', 'routines', 'triggers', 'events'] as $k) {
            $out[$k] = ['added' => 0, 'removed' => 0, 'changed' => 0];
        }
        $changedTables = [];
        $destructive = 0;
        foreach ($changes as $c) {
            if (!empty($c['destructive'])) {
                $destructive++;
            }
            $type = (string) $c['object_type'];
            $group = $type . 's';
            $kind = (string) $c['kind'];
            if ($type === 'table') {
                if ($kind === 'table_added') {
                    $out['tables']['added']++;
                } elseif ($kind === 'table_removed') {
                    $out['tables']['removed']++;
                } else {
                    $changedTables[(string) $c['table']] = true;
                }
                continue;
            }
            if (!isset($out[$group])) {
                continue;
            }
            $suffix = substr($kind, (int) strrpos($kind, '_') + 1);
            if (isset($out[$group][$suffix])) {
                $out[$group][$suffix]++;
            }
        }
        $out['tables']['changed'] = count($changedTables);
        $out['total'] = count($changes);
        $out['destructive'] = $destructive;
        return $out;
    }

    // ------------------------------------------------------------------ tables

    private function compareTables(): void
    {
        $s = $this->src->tables();
        $t = $this->tgt->tables();
        // numeric names are int keys, hence the casts
        foreach ($s as $name => $table) {
            if (!isset($t[$name])) {
                $name = (string) $name;
                $this->add('table_added', 'table', $name, $name, [], null, [
                    'columns' => count($table['columns']),
                    'indexes' => count($table['indexes']),
                    'foreign_keys' => count($table['foreign_keys']),
                ]);
            }
        }
        foreach ($t as $name => $table) {
            if (!isset($s[$name])) {
                $name = (string) $name;
                $this->add('table_removed', 'table', $name, $name, [], [
                    'columns' => count($table['columns']),
                    'rows' => $table['options']['rows'] ?? null,
                ], null, true);
            }
        }
        foreach ($s as $name => $table) {
            if (isset($t[$name])) {
                $this->compareTable((string) $name, $table, $t[$name]);
            }
        }
    }

    private function compareTable(string $name, array $s, array $t): void
    {
        $this->compareColumns($name, $s['columns'], $t['columns']);
        $this->comparePrimaryKey($name);
        $this->compareIndexes($name, $s, $t);
        $this->compareForeignKeys($name, $s, $t);
        $this->compareChecks($name, $s, $t);
        $this->compareOptions($name, $s['options'], $t['options']);
    }

    private function compareColumns(string $table, array $s, array $t): void
    {
        // column name => position
        $sPos = array_flip(array_column($s, 'name'));
        $tPos = array_flip(array_column($t, 'name'));
        $added = array_map('strval', array_keys(array_diff_key($sPos, $tPos)));
        $removed = array_map('strval', array_keys(array_diff_key($tPos, $sPos)));
        $renamed = [];
        if ($this->opts['detect_renames']) {
            $renamed = $this->detectRenames($s, $t, array_diff_key($sPos, $tPos), array_diff_key($tPos, $sPos));
            $added = array_values(array_diff($added, $renamed));
            $removed = array_values(array_diff($removed, array_keys($renamed)));
        }

        foreach ($added as $n) {
            $this->add('column_added', 'table', $table, $n, [], null, $this->describeColumn($s[$sPos[$n]], $sPos[$n]));
        }
        foreach ($removed as $n) {
            $this->add('column_removed', 'table', $table, $n, [], $this->describeColumn($t[$tPos[$n]], $tPos[$n]), null, true);
        }
        $moved = [];
        if (!$this->opts['ignore']['column_order'] && in_array($this->driver, self::ORDERED_COLUMNS, true)) {
            $moved = $this->movedColumns($s, $t, $added, $removed, $renamed);
        }
        foreach ($renamed as $old => $new) {
            $before = $this->describeColumn($t[$tPos[$old]], $tPos[$old]);
            $this->add('column_renamed', 'table', $table, $new, isset($moved[$new]) ? ['name', 'position'] : ['name'], $before, $this->describeColumn($s[$sPos[$new]], $sPos[$new]));
        }
        foreach ($s as $i => $column) {
            $n = $column['name'];
            if (isset($tPos[$n])) {
                $before = $this->describeColumn($t[$tPos[$n]], $tPos[$n]);
                $this->compareColumn($table, $column, $t[$tPos[$n]], isset($moved[$n]), $before, $this->describeColumn($column, $i));
            }
        }
    }

    /**
     * Rename heuristic: one removed + one added column at the same position with the same definition.
     * @param array<string,int> $added source column => position
     * @param array<string,int> $removed target column => position
     * @return array<string,string> old name => new name
     */
    private function detectRenames(array $s, array $t, array $added, array $removed): array
    {
        $renamed = [];
        foreach ($added as $new => $i) {
            $old = array_search($i, $removed, true);
            if ($old !== false && $this->columnKey($s[$i]) === $this->columnKey($t[$i])) {
                $renamed[$old] = (string) $new;
            }
        }
        return $renamed;
    }

    /**
     * @param array $s source column
     * @param array $t target column of the same name
     * @param array $before display data of $t
     * @param array $after display data of $s
     */
    private function compareColumn(string $table, array $s, array $t, bool $moved, array $before, array $after): void
    {
        $ks = $this->columnKey($s);
        $kt = $this->columnKey($t);
        $fields = [];
        foreach ($ks as $f => $v) {
            if ($v !== $kt[$f]) {
                $fields[] = $f;
            }
        }
        if ($moved) {
            $fields[] = 'position';
        }
        if (!$fields) {
            return;
        }
        $narrowing = in_array('type', $fields, true) && self::isNarrowing($kt['type'], $ks['type'], $this->driver);
        $warnings = $narrowing ? ['narrowing'] : [];
        if (in_array('nullable', $fields, true) && $kt['nullable'] && !$ks['nullable']) {
            $warnings[] = 'not_null';
        }
        $this->add('column_changed', 'table', $table, $s['name'], $fields, $before, $after, $narrowing, $warnings);
    }

    private function compareOptions(string $table, array $s, array $t): void
    {
        $ignore = $this->opts['ignore'];
        $compared = array_keys(array_filter([
            'engine' => $this->driver === 'mysql',
            'collation' => !$ignore['collation'],
            'comment' => !$ignore['comments'],
            'auto_increment' => !$ignore['auto_increment'],
            'partitioning' => $this->driver === 'mysql',
            'without_rowid' => $this->driver === 'sqlite',
            'strict' => $this->driver === 'sqlite',
        ]));
        $fields = [];
        $before = [];
        $after = [];
        foreach ($compared as $f) {
            $a = $s[$f] ?? null;
            $b = $t[$f] ?? null;
            if ($f === 'auto_increment' && ($a === null || $b === null)) {
                continue;
            }
            $na = self::optionKey($f, $a);
            $nb = self::optionKey($f, $b);
            if ($na !== $nb) {
                $fields[] = $f;
                $before[$f] = $b;
                $after[$f] = $a;
            }
        }
        if ($fields) {
            $this->add('option_changed', 'table', $table, $table, $fields, $before, $after);
        }
    }

    /** @param mixed $value */
    private static function optionKey(string $option, $value)
    {
        if (!is_string($value) || $option === 'comment') {
            return $value;
        }
        // MariaDB quotes partition names, MySQL does not
        return $option === 'partitioning' ? preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'(*SKIP)(*F)|[\\s`]+/s", '', $value) : strtolower($value);
    }

    /**
     * Columns (by source name) whose position differs once added/removed columns are accounted
     * for: the source order is compared with the target order (removed dropped, renames applied)
     * and everything outside a longest common subsequence counts as moved.
     * @return array<string,true>
     */
    private function movedColumns(array $sCols, array $tCols, array $added, array $removed, array $renamed): array
    {
        $sOrder = [];
        foreach ($sCols as $c) {
            if (!in_array($c['name'], $added, true)) {
                $sOrder[] = (string) $c['name'];
            }
        }
        $tOrder = [];
        foreach ($tCols as $c) {
            $n = (string) $c['name'];
            if (in_array($n, $removed, true)) {
                continue;
            }
            $tOrder[] = $renamed[$n] ?? $n;
        }
        if ($sOrder === $tOrder) {
            return [];
        }
        $keep = array_flip(self::lcs($sOrder, $tOrder));
        $moved = [];
        foreach ($sOrder as $n) {
            if (!isset($keep[$n])) {
                $moved[$n] = true;
            }
        }
        return $moved;
    }

    /** Longest common subsequence of two lists of distinct strings. @return string[] */
    public static function lcs(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $dp[$i][$j] = $a[$i] === $b[$j] ? $dp[$i + 1][$j + 1] + 1 : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
            }
        }
        $out = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $out[] = $a[$i];
                $i++;
                $j++;
            } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }
        return $out;
    }

    /** Normalised, comparable attributes of a column (respecting the ignore options). */
    private function columnKey(array $c): array
    {
        $ignore = $this->opts['ignore'];
        $k = [
            'type' => Normalizer::type($c, $this->driver),
            'nullable' => (bool) $c['nullable'],
            'default' => Normalizer::defaultValue($c),
            'auto_increment' => (bool) $c['auto_increment'],
            'generated' => Normalizer::generated($c),
            'on_update' => Normalizer::onUpdate($c),
            // a CHECK names its column: that alone is no difference to a renamed one
            'attributes' => str_ireplace('`' . $c['name'] . '`', '``', Normalizer::attributes($c)),
        ];
        if (!$ignore['collation']) {
            $k['collation'] = isset($c['collation']) && $c['collation'] !== '' ? strtolower((string) $c['collation']) : null;
        }
        if (!$ignore['comments']) {
            $k['comment'] = isset($c['comment']) && $c['comment'] !== '' ? (string) $c['comment'] : null;
        }
        return $k;
    }

    /** Display data of a column: a readable definition plus the raw attributes. */
    private function describeColumn(array $c, int $position): array
    {
        $type = (string) ($c['full_type'] !== '' ? $c['full_type'] : Normalizer::type($c, $this->driver));
        $def = $type;
        $gen = Normalizer::generated($c);
        if ($gen !== null) {
            [$kind, $expr] = explode(':', $gen, 2);
            $def .= ' GENERATED ALWAYS AS (' . $expr . ') ' . strtoupper($kind);
        }
        $def .= !empty($c['nullable']) ? ' NULL' : ' NOT NULL';
        $d = Normalizer::defaultValue($c);
        if ($d === 'null' && !empty($c['nullable'])) {
            // implicit
        } elseif (strpos($d, 'v:') === 0) {
            $def .= " DEFAULT '" . str_replace("'", "''", substr($d, 2)) . "'";
        } elseif (strpos($d, 'e:') === 0) {
            $def .= ' DEFAULT ' . (string) $c['default'];
        }
        if (!empty($c['auto_increment'])) {
            $def .= $this->driver === 'sqlite' ? '' : ' AUTO_INCREMENT';
        }
        $ou = Normalizer::onUpdate($c);
        if ($ou !== null) {
            $def .= ' ON UPDATE ' . strtoupper($ou);
        }
        if (!empty($c['collation'])) {
            $def .= ' COLLATE ' . $c['collation'];
        }
        $attributes = Normalizer::attributes($c);
        $def .= $attributes !== '' ? ' ' . $attributes : '';
        if (isset($c['comment']) && $c['comment'] !== null && $c['comment'] !== '') {
            $def .= " COMMENT '" . str_replace("'", "''", (string) $c['comment']) . "'";
        }
        return [
            'name' => (string) $c['name'],
            'definition' => $def,
            'type' => $type,
            'nullable' => (bool) $c['nullable'],
            'default' => $c['default'],
            'default_kind' => $c['default_kind'],
            'auto_increment' => (bool) $c['auto_increment'],
            'collation' => $c['collation'],
            'comment' => $c['comment'],
            'position' => $position + 1,
        ];
    }

    // ------------------------------------------------------------------ keys and constraints

    private function comparePrimaryKey(string $table): void
    {
        $s = $this->src->primaryKey($table);
        $t = $this->tgt->primaryKey($table);
        $before = $t ? $this->describePrimaryKey($this->tgt, $table) : null;
        $after = $s ? $this->describePrimaryKey($this->src, $table) : null;
        if (($before['definition'] ?? null) === ($after['definition'] ?? null)) {
            return;
        }
        if (!$t) {
            $this->add('index_added', 'table', $table, 'PRIMARY', [], null, $after);
        } elseif (!$s) {
            $this->add('index_removed', 'table', $table, 'PRIMARY', [], $before, null);
        } else {
            $this->add('index_changed', 'table', $table, 'PRIMARY', ['columns'], $before, $after);
        }
    }

    private function describePrimaryKey(SchemaSnapshot $snapshot, string $table): array
    {
        $key = ['columns' => $snapshot->primaryKey($table), 'primary' => true, 'name' => $snapshot->primaryIndexName($table) ?? 'PRIMARY'];
        return $key + ['definition' => Normalizer::indexText($key + ($snapshot->primaryIndex($table) ?? []))];
    }

    private function indexSignature(array $ix, SchemaSnapshot $snap): string
    {
        $ddl = Normalizer::indexDdl($ix['ddl'] ?? null, $this->driver, $snap->schema());
        if ($ddl !== null) {
            return 'ddl:' . $ddl . '|' . ($ix['deferrable'] ?? '');
        }
        $type = strtoupper((string) ($ix['type'] ?? ''));
        if (!in_array($type, ['FULLTEXT', 'SPATIAL'], true) || $this->driver !== 'mysql') {
            $type = $this->driver === 'pgsql' && $type !== '' && $type !== 'BTREE' ? $type : '';
        }
        return Normalizer::indexText($ix) . '|' . $type;
    }

    private function compareIndexes(string $table, array $s, array $t): void
    {
        $filter = static fn(array $list): array => array_values(array_filter($list, static fn(array $ix): bool => empty($ix['primary'])));
        $sIx = $filter($s['indexes']);
        $tIx = $filter($t['indexes']);
        $this->matchObjects(
            'index',
            $table,
            $sIx,
            $tIx,
            fn(array $ix): string => $this->indexSignature($ix, $this->src),
            fn(array $ix): string => $this->indexSignature($ix, $this->tgt),
            fn(array $ix): array => ['name' => $ix['name'], 'columns' => array_values((array) $ix['columns']), 'unique' => (bool) $ix['unique'], 'type' => $ix['type'], 'ddl' => $ix['ddl'] ?? null, 'definition' => Normalizer::indexText($ix)],
            fn(array $ix): bool => !empty($ix['auto_name']) || Normalizer::isAutoName((string) $ix['name'], $table, $this->driver, 'index'),
        );
    }

    private function fkSignature(array $fk, SchemaSnapshot $snap): string
    {
        $refSchema = (string) ($fk['ref_schema'] ?? '');
        $own = $this->driver === 'mysql' ? $snap->database() : $snap->schema();
        if ($refSchema === (string) $own) {
            $refSchema = '';
        }
        return implode(',', (array) $fk['columns']) . '>' . ($refSchema !== '' ? $refSchema . '.' : '') . $fk['ref_table']
            . '(' . implode(',', (array) $fk['ref_columns']) . ')|' . Normalizer::fkAction($fk['on_delete'] ?? null)
            . '|' . Normalizer::fkAction($fk['on_update'] ?? null) . '|' . ($fk['deferrable'] ?? '');
    }

    private function compareForeignKeys(string $table, array $s, array $t): void
    {
        $this->matchObjects(
            'fk',
            $table,
            $s['foreign_keys'],
            $t['foreign_keys'],
            fn(array $fk): string => $this->fkSignature($fk, $this->src),
            fn(array $fk): string => $this->fkSignature($fk, $this->tgt),
            static fn(array $fk): array => [
                'name' => $fk['name'], 'columns' => array_values((array) $fk['columns']), 'ref_table' => $fk['ref_table'],
                'ref_columns' => array_values((array) $fk['ref_columns']), 'on_delete' => $fk['on_delete'], 'on_update' => $fk['on_update'],
                'deferrable' => $fk['deferrable'] ?? null,
            ],
            fn(array $fk): bool => Normalizer::isAutoName((string) $fk['name'], $table, $this->driver, 'fk'),
        );
    }

    private function compareChecks(string $table, array $s, array $t): void
    {
        $signature = fn(array $c): string => $this->driver === 'sqlite' ? SqliteCreateTableParser::checkText($c['definition']) : Normalizer::check($c['definition']);
        $this->matchObjects(
            'check',
            $table,
            $s['checks'],
            $t['checks'],
            $signature,
            $signature,
            static fn(array $c): array => ['name' => $c['name'], 'definition' => $c['definition']],
            fn(array $c): bool => Normalizer::isAutoName((string) $c['name'], $table, $this->driver, 'check'),
        );
    }

    /**
     * Match named sub-objects: same name → compare signatures (…_changed); leftovers with equal
     * signatures are the same object under another name (equal when either name is generated,
     * otherwise …_changed with field "name"); the rest are added/removed.
     */
    private function matchObjects(string $kind, string $table, array $sList, array $tList, callable $sSig, callable $tSig, callable $describe, callable $isAuto): void
    {
        $tByName = [];
        foreach ($tList as $i => $o) {
            $tByName[(string) $o['name']] = $i;
        }
        $sLeft = [];
        $tUsed = [];
        foreach ($sList as $i => $o) {
            $n = (string) $o['name'];
            if ($n !== '' && isset($tByName[$n]) && !$isAuto($o)) {
                $ti = $tByName[$n];
                $tUsed[$ti] = true;
                if ($sSig($o) !== $tSig($tList[$ti])) {
                    $this->add($kind . '_changed', 'table', $table, $n, ['definition'], $describe($tList[$ti]), $describe($o));
                }
                continue;
            }
            $sLeft[] = $i;
        }
        $tLeft = [];
        foreach ($tList as $i => $o) {
            if (!isset($tUsed[$i])) {
                $tLeft[$i] = $tSig($o);
            }
        }
        foreach ($sLeft as $si) {
            $o = $sList[$si];
            $sig = $sSig($o);
            $ti = array_search($sig, $tLeft, true);
            if ($ti !== false) {
                unset($tLeft[$ti]);
                $other = $tList[$ti];
                if (!$isAuto($o) && !$isAuto($other) && (string) $o['name'] !== (string) $other['name']) {
                    $this->add($kind . '_changed', 'table', $table, (string) $o['name'], ['name'], $describe($other), $describe($o));
                }
                continue;
            }
            $this->add($kind . '_added', 'table', $table, (string) $o['name'], [], null, $describe($o));
        }
        foreach (array_keys($tLeft) as $ti) {
            $o = $tList[$ti];
            $this->add($kind . '_removed', 'table', $table, (string) $o['name'], [], $describe($o), null);
        }
    }

    // ------------------------------------------------------------------ views, routines, …

    private function compareObjects(string $type, array $s, array $t, ?string $tableKey): void
    {
        $strip = $this->opts['ignore']['definer'];
        $norm = function (?string $ddl, SchemaSnapshot $snap) use ($strip): ?string {
            $n = Normalizer::ddl($ddl, $this->driver, $snap->database(), $snap->schema(), $strip);
            if ($n !== null && $this->opts['ignore']['comments'] && $this->driver === 'pgsql') {
                $n = trim((string) preg_replace('/;?\s*COMMENT ON .*$/is', '', $n));
            }
            return $n;
        };
        foreach ($s as $key => $o) {
            $table = $tableKey !== null ? ($o[$tableKey] ?? null) : null;
            $name = $this->objectName($type, (string) $key, $o);
            $warnings = $o['ddl'] === null ? ['definition_missing'] : [];
            if (!isset($t[$key])) {
                $this->add($type . '_added', $type, $table, $name, [], null, ['ddl' => $o['ddl']], false, $warnings, (string) $key);
            } elseif ($norm($o['ddl'], $this->src) !== $norm($t[$key]['ddl'], $this->tgt)) {
                $this->add($type . '_changed', $type, $table, $name, ['definition'], ['ddl' => $t[$key]['ddl']], ['ddl' => $o['ddl']], false, $warnings, (string) $key);
            }
        }
        foreach (array_diff_key($t, $s) as $key => $o) {
            $table = $tableKey !== null ? ($o[$tableKey] ?? null) : null;
            $this->add($type . '_removed', $type, $table, $this->objectName($type, (string) $key, $o), [], ['ddl' => $o['ddl']], null, false, [], (string) $key);
        }
    }

    /** Display name; PostgreSQL routines include their arguments (overloads). */
    private function objectName(string $type, string $key, array $object): string
    {
        if ($type !== 'routine') {
            return (string) $object['name'];
        }
        return (string) preg_replace('/^(PROCEDURE|FUNCTION):/', '', $this->driver === 'pgsql' ? $key : (string) $object['name']);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param mixed $before
     * @param mixed $after
     */
    private function add(string $kind, string $objectType, ?string $table, string $object, array $fields, $before, $after, bool $destructive = false, array $warnings = [], ?string $key = null): void
    {
        $id = $kind . ':' . ($objectType === 'table' ? $table . ':' . $object : ($key ?? $object));
        $this->changes[] = [
            'id' => $id,
            'kind' => $kind,
            'object_type' => $objectType,
            'table' => $table,
            'object' => $object,
            'key' => $key,
            'fields' => $fields,
            'before' => $before,
            'after' => $after,
            'destructive' => $destructive,
            'warnings' => $warnings,
        ];
    }

    /**
     * Whether changing a column type from $from to $to (normalised type strings) may lose data:
     * smaller integer/decimal/float, shorter strings, removed enum/set values, signedness changes,
     * fewer fractional seconds, or a change of type family (except to unbounded text).
     */
    public static function isNarrowing(string $from, string $to, string $driver): bool
    {
        if ($from === $to) {
            return false;
        }
        $a = ColumnType::parse($from, $driver);
        $b = ColumnType::parse($to, $driver);
        if ($b['family'] === 'string' && $a['family'] !== 'string') {
            // numbers, dates and enum values fit into any reasonably long string; JSON only into unbounded text
            $need = ['int' => 20, 'dec' => $a['precision'] + 2, 'float' => 32, 'date' => 32, 'json' => 4294967295, 'enum' => 255][$a['family']] ?? null;
            if ($need !== null && $b['size'] >= $need) {
                return false;
            }
        }
        if ($a['family'] !== $b['family'] || $a['family'] === 'other') {
            return $driver === 'sqlite' && $b['base'] === '' ? false : true;
        }
        switch ($a['family']) {
            case 'int':
                if ($a['unsigned'] === $b['unsigned']) {
                    return $b['size'] < $a['size'];
                }
                // unsigned → signed fits only in a wider type; signed → unsigned loses negatives
                return $b['unsigned'] || $b['size'] <= $a['size'];
            case 'dec':
                return ($b['precision'] - $b['scale']) < ($a['precision'] - $a['scale']) || $b['scale'] < $a['scale'] || ($b['unsigned'] && !$a['unsigned']);
            case 'float':
                return $b['size'] < $a['size'] || ($b['unsigned'] && !$a['unsigned']);
            case 'string':
            case 'binary':
                return $b['size'] < $a['size'];
            case 'enum':
                return array_diff($a['values'], $b['values']) !== [] || $a['base'] !== $b['base'];
            case 'date':
                if ($a['base'] === $b['base'] || ($a['base'] === 'date' && in_array($b['base'], ['datetime', 'timestamp', 'timestamp without time zone', 'timestamp with time zone'], true))) {
                    return $b['size'] < $a['size'];
                }
                return true;
            case 'json':
                return false;
        }
        return true;
    }
}
