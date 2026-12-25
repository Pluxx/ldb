<?php

declare(strict_types=1);

namespace Ldb\Diff;

use Ldb\Db\DriverInterface;
use Ldb\Db\SqliteCreateTableParser;
use Ldb\Support\DependencyOrder;

/** Plans DROP / CREATE / ALTER TABLE; one AlterSpec per table (on SQLite including its foreign keys). */
final class TablePlanner
{
    /** Changes an AlterSpec is built from, in the order their ids are listed with the statements. */
    private const ALTER_KINDS = ['index_removed', 'index_changed', 'column_removed', 'column_added', 'column_changed', 'column_renamed', 'index_added', 'option_changed'];

    private DriverInterface $db;
    private string $driver;
    private SchemaSnapshot $src;
    private SchemaSnapshot $tgt;
    private ChangeSelection $changes;
    private TargetDefinitions $definitions;
    private MigrationScript $script;

    public function __construct(
        DriverInterface $target,
        SchemaSnapshot $source,
        SchemaSnapshot $targetSnapshot,
        ChangeSelection $changes,
        TargetDefinitions $definitions,
        MigrationScript $script
    ) {
        $this->db = $target;
        $this->driver = $target::id();
        $this->src = $source;
        $this->tgt = $targetSnapshot;
        $this->changes = $changes;
        $this->definitions = $definitions;
        $this->script = $script;
    }

    public function drop(): void
    {
        $ids = $this->changes->tablesRemoved();
        foreach ($this->changes->tablesToDrop($this->tgt) as $table) {
            $this->script->emit('drop_table', ['DROP TABLE ' . $this->db->quoteTable($table)], [$ids[$table]], true);
        }
    }

    public function create(): void
    {
        $ids = $this->changes->tablesAdded();
        $names = array_map('strval', array_keys($ids));
        foreach ($this->orderByForeignKeys($names, $this->src) as $name) {
            $table = $this->src->table($name);
            if ($table !== null) {
                $this->createTable($name, $table, $ids[$name]);
            }
        }
    }

    public function alter(): void
    {
        foreach ($this->changes->changedTables() as $table) {
            if (isset($this->changes->tablesAdded()[$table]) || isset($this->changes->tablesRemoved()[$table]) || $this->tgt->table($table) === null) {
                continue;
            }
            $this->alterTable($table);
        }
    }

    /** Tables ordered so that referenced tables come first. */
    private function orderByForeignKeys(array $names, SchemaSnapshot $snap): array
    {
        $deps = [];
        foreach ($names as $name) {
            $deps[$name] = array_map('strval', array_column($snap->table($name)['foreign_keys'] ?? [], 'ref_table'));
        }
        return DependencyOrder::sort($names, $deps);
    }

    private function createTable(string $name, array $table, string $changeId): void
    {
        if ($this->driver === 'sqlite' && $table['ddl'] !== null) {
            $columns = substr($table['ddl'], (int) SqliteCreateTableParser::findTopLevel($table['ddl'], '('));
            $this->script->emit('create_table', ['CREATE TABLE ' . $this->db->quoteTable($name) . ' ' . $columns], [$changeId]);
            $this->script->emit('add_index', array_filter(array_column($table['indexes'], 'create')), [$changeId]);
            return;
        }
        $columns = [];
        foreach ($table['columns'] as $c) {
            $columns[] = $this->definitions->columnDef($c, null);
            if ($this->driver === 'pgsql' && Normalizer::generated($c) !== null) {
                $this->script->warn('generated_unsupported', ['table' => $name, 'column' => $c['name']], $changeId);
            }
        }
        $indexes = [];
        $raw = [];
        foreach ($table['indexes'] as $ix) {
            if (!empty($ix['primary'])) {
                continue;
            }
            $d = $this->definitions->indexDef($ix, $name);
            if ($d === null) {
                $raw[] = $this->definitions->indexDdl($ix, $name);
            } else {
                $indexes[] = $d;
            }
        }
        $foreignKeys = [];
        if ($this->driver === 'sqlite') {
            foreach ($table['foreign_keys'] as $fk) {
                $foreignKeys[] = $this->definitions->fkDef($fk, $this->src);
            }
        }
        $primaryKey = $this->definitions->primaryKeyDef($name);
        $isPlain = $primaryKey === null || (array_filter($primaryKey['desc']) === [] && $primaryKey['deferrable'] === null);
        if (!$isPlain && $this->driver === 'mysql') { // in the table itself: AUTO_INCREMENT needs its key
            $indexes[] = $primaryKey;
        } elseif (!$isPlain) {
            $raw = array_merge($this->db->buildAlterTable($name, ['add_index' => [$primaryKey]]), $raw);
        }
        $this->script->emit('create_table', $this->db->buildCreateTable([
            'name' => $name,
            'columns' => $columns,
            'primary_key' => $isPlain ? $this->src->primaryKey($name) : [],
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
            'options' => $this->definitions->tableOptions($table),
        ]), [$changeId]);
        $this->script->emit('add_index', $raw, [$changeId]);
    }

    private function alterTable(string $table): void
    {
        $kinds = self::ALTER_KINDS;
        if ($this->driver === 'sqlite') {
            array_push($kinds, 'fk_removed', 'fk_added', 'fk_changed', 'check_removed', 'check_added', 'check_changed');
        }
        $used = $this->changes->in($table, ...$kinds);
        $ids = array_values(array_unique(array_map(static fn(array $c): string => (string) $c['id'], $used)));
        $destructive = array_filter(array_column($used, 'destructive')) !== [];

        [$indexes, $rawIndexes] = $this->newIndexes($table);
        $spec = ['add_index' => $indexes, 'drop_index' => $this->droppedIndexes($table)] + $this->columnSpec($table);
        foreach ($this->changes->in($table, 'column_removed') as $c) {
            $spec['drop'][] = (string) $c['object'];
        }
        foreach ($this->changes->in($table, 'option_changed') as $c) {
            foreach (array_diff((array) $c['fields'], ['partitioning']) as $f) {
                $spec['options'][$f] = $c['after'][$f] ?? null;
            }
        }
        if ($this->driver === 'sqlite') {
            $spec += $this->foreignKeySpec($table) + $this->checkSpec($table);
        }
        $spec = array_filter($spec);
        if ($spec) {
            if ($this->driver === 'sqlite') {
                $spec['drop_trigger'] = $this->droppedTriggers($table);
            }
            $sqls = $this->db->buildAlterTable($table, $spec);
            if ($this->driver === 'sqlite' && strpos(implode("\n", $sqls), 'ldb:rebuild') !== false) {
                $this->script->warn('sqlite_rebuild', ['table' => $table]);
            }
            $this->script->emit('alter_table', $sqls, $ids, $destructive);
        }
        $this->script->emit('add_index', $rawIndexes, $ids);
    }

    /** @return string[] names for AlterSpec.drop_index */
    private function droppedIndexes(string $table): array
    {
        $out = [];
        foreach ($this->changes->in($table, 'index_removed', 'index_changed') as $c) {
            if ($c['object'] === 'PRIMARY' || !empty($c['before']['primary'])) {
                $out[] = $this->driver === 'pgsql' ? ($this->tgt->primaryIndexName($table) ?? 'PRIMARY') : 'PRIMARY';
            } else {
                $out[] = (string) $c['before']['name'];
            }
        }
        return $out;
    }

    /** @return array{0:array<int,array>,1:string[]} [AlterSpec.add_index, DDL of indexes the builders cannot express] */
    private function newIndexes(string $table): array
    {
        $indexes = [];
        $raw = [];
        foreach ($this->changes->in($table, 'index_added', 'index_changed') as $c) {
            if ($c['object'] === 'PRIMARY' || !empty($c['after']['primary'])) {
                $indexes[] = $this->definitions->primaryKeyDef($table);
                continue;
            }
            $ix = $this->sourceIndex($table, (string) $c['after']['name']);
            if ($ix === null) {
                continue;
            }
            $d = $this->definitions->indexDef($ix, $table);
            if ($d === null) {
                $raw[] = $this->definitions->indexDdl($ix, $table);
            } else {
                $indexes[] = $d;
            }
        }
        return [$indexes, $raw];
    }

    private function sourceIndex(string $table, string $name): ?array
    {
        foreach ($this->src->table($table)['indexes'] ?? [] as $ix) {
            if ((string) $ix['name'] === $name && empty($ix['primary'])) {
                return $ix;
            }
        }
        return null;
    }

    /** @return array{modify:array<int,array>,add:array<int,array>} added, changed, moved and renamed columns */
    private function columnSpec(string $table): array
    {
        $added = [];
        foreach ($this->changes->in($table, 'column_added') as $c) {
            $added[(string) $c['object']] = true;
        }
        $changed = [];
        $moved = [];
        foreach ($this->changes->in($table, 'column_changed', 'column_renamed') as $c) {
            $changed[(string) $c['object']] = (string) $c['before']['name'];
            if (in_array('position', (array) $c['fields'], true)) {
                $moved[(string) $c['object']] = true;
            }
        }
        $positions = $this->definitions->positions($table, array_map('strval', array_keys($added)), $moved);

        $modify = [];
        $modifyMoving = [];
        $add = [];
        // in source column order, so every AFTER refers to a column already in place
        foreach ($this->src->table($table)['columns'] ?? [] as $col) {
            $name = (string) $col['name'];
            $position = $positions[$name] ?? [];
            if (isset($added[$name])) {
                $add[] = $this->definitions->columnDef($col, null) + $position;
            } elseif (isset($changed[$name])) {
                $def = $this->definitions->columnDef($col, $this->tgt->column($table, $changed[$name]));
                if ($position) {
                    $modifyMoving[] = ['column' => $changed[$name], 'definition' => $def + $position] + $position;
                } else {
                    $modify[] = ['column' => $changed[$name], 'definition' => $def];
                }
            }
        }
        return ['modify' => array_merge($modify, $modifyMoving), 'add' => $add];
    }

    /** SQLite: CHECK constraints are part of the table definition. */
    private function checkSpec(string $table): array
    {
        $spec = [];
        foreach ($this->changes->in($table, 'check_removed', 'check_changed') as $c) {
            $spec['drop_check'][] = (string) $c['before']['definition'];
        }
        foreach ($this->changes->in($table, 'check_added', 'check_changed') as $c) {
            $name = (string) $c['after']['name'];
            $isNamed = !Normalizer::isAutoName($name, $table, $this->driver, 'check');
            $spec['add_check'][] = ($isNamed ? 'CONSTRAINT ' . $this->db->quoteIdentifier($name) . ' ' : '') . $c['after']['definition'];
        }
        return $spec;
    }

    /** SQLite: triggers the plan has dropped before the rebuild, which must not create them again. @return string[] */
    private function droppedTriggers(string $table): array
    {
        $out = [];
        foreach (['removed', 'changed'] as $action) {
            foreach ($this->changes->objects('trigger', $action) as $c) {
                if ((string) $c['table'] === $table) {
                    $out[] = (string) $c['object'];
                }
            }
        }
        return $out;
    }

    /** SQLite: foreign keys can only change with a rebuild, so they are part of the AlterSpec. */
    private function foreignKeySpec(string $table): array
    {
        $spec = [];
        foreach ($this->changes->in($table, 'fk_removed', 'fk_changed') as $c) {
            $spec['drop_fk'][] = (string) $c['before']['name'];
        }
        foreach ($this->changes->in($table, 'fk_added', 'fk_changed') as $c) {
            $fk = $this->src->foreignKey($table, (string) $c['after']['name']);
            if ($fk !== null) {
                $spec['add_fk'][] = $this->definitions->fkDef($fk, $this->src);
            }
        }
        return $spec;
    }
}
