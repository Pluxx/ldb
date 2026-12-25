<?php

declare(strict_types=1);

namespace Ldb\Diff;

use Ldb\Db\DriverInterface;
use Ldb\Db\MySqlDriver;

/**
 * Plans foreign keys and CHECK constraints as separate statements around the table changes (not on
 * SQLite, where they are part of the table definition).
 */
final class ConstraintPlanner
{
    private DriverInterface $db;
    private string $driver;
    private SchemaSnapshot $src;
    private SchemaSnapshot $tgt;
    private ChangeSelection $changes;
    private TargetDefinitions $definitions;
    private MigrationScript $script;
    /** @var array<string,array<int,array>> foreign keys dropped only to let column changes through */
    private array $readd = [];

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

    /**
     * Drop foreign keys that are removed/changed, reference dropped tables, or stand in the way of
     * column and index changes (those are re-added by addForeignKeys()).
     */
    public function dropForeignKeys(): void
    {
        $dropOrder = array_flip($this->changes->tablesToDrop($this->tgt));
        foreach ($this->tgt->tables() as $table => $t) {
            $table = (string) $table; // a numeric name is an int key
            if (isset($this->changes->tablesRemoved()[$table])) {
                $this->dropCircularForeignKeys($table, $t['foreign_keys'], $dropOrder);
                continue;
            }
            $removed = [];
            foreach ($this->changes->in($table, 'fk_removed', 'fk_changed') as $c) {
                $removed[(string) $c['before']['name']] = (string) $c['id'];
            }
            $drop = [];
            $ids = [];
            foreach ($t['foreign_keys'] as $fk) {
                $name = (string) $fk['name'];
                $refTable = (string) $fk['ref_table'];
                if (isset($removed[$name])) {
                    $drop[] = $name;
                    $ids[] = $removed[$name];
                } elseif ($refTable !== $table && $this->isLocal($fk) && isset($this->changes->tablesRemoved()[$refTable])) {
                    $drop[] = $name;
                    $this->script->warn('fk_dropped', ['table' => $table, 'name' => $name, 'ref' => $refTable]);
                } elseif ($this->blocksChanges($table, $fk)) {
                    $drop[] = $name;
                    $this->readdLater($table, $fk);
                }
            }
            if ($drop) {
                $this->script->emit('drop_fk', $this->db->buildAlterTable($table, ['drop_fk' => $drop]), $ids);
            }
        }
    }

    /** Tables that refer to each other: no order of DROP TABLE works while the foreign keys exist. @param array<string,int> $dropOrder */
    private function dropCircularForeignKeys(string $table, array $foreignKeys, array $dropOrder): void
    {
        $drop = [];
        foreach ($foreignKeys as $fk) {
            if ($this->isLocal($fk) && ($dropOrder[$fk['ref_table']] ?? PHP_INT_MAX) < $dropOrder[$table]) {
                $drop[] = (string) $fk['name'];
            }
        }
        if ($drop) {
            $this->script->emit('drop_fk', $this->db->buildAlterTable($table, ['drop_fk' => $drop]), [$this->changes->tablesRemoved()[$table]]);
        }
    }

    public function addForeignKeys(): void
    {
        $byTable = [];
        $push = function (string $table, array $def, ?string $id) use (&$byTable): void {
            if (!$this->canReference($def)) {
                $this->script->warn('fk_missing_table', ['table' => $table, 'name' => $def['name'], 'ref' => $def['ref_table']], $id);
                return;
            }
            $byTable[$table]['defs'][] = $def;
            if ($id !== null) {
                $byTable[$table]['ids'][] = $id;
            }
        };
        foreach ($this->changes->tablesAdded() as $table => $id) {
            foreach ($this->src->table((string) $table)['foreign_keys'] ?? [] as $fk) {
                $push((string) $table, $this->definitions->fkDef($fk, $this->src), $id);
            }
        }
        foreach ($this->readd as $table => $defs) {
            foreach ($defs as $def) {
                $push((string) $table, $def, null);
            }
        }
        foreach ($this->changes->changedTables() as $table) {
            foreach ($this->changes->in($table, 'fk_added', 'fk_changed') as $c) {
                $fk = $this->src->foreignKey($table, (string) $c['after']['name']);
                if ($fk !== null) {
                    $push($table, $this->definitions->fkDef($fk, $this->src), (string) $c['id']);
                }
            }
        }
        foreach ($byTable as $table => $entry) {
            $this->script->emit('add_fk', $this->db->buildAlterTable((string) $table, ['add_fk' => $entry['defs']]), array_values(array_unique($entry['ids'] ?? [])));
        }
    }

    public function dropChecks(): void
    {
        $mariaDb = $this->db instanceof MySqlDriver && $this->db->isMariaDb();
        $verb = $this->driver === 'mysql' && !$mariaDb ? 'DROP CHECK ' : 'DROP CONSTRAINT ';
        foreach ($this->changes->changedTables() as $table) {
            foreach ($this->changes->in($table, 'check_removed', 'check_changed') as $c) {
                $name = (string) $c['before']['name'];
                $this->script->emit('drop_check', ['ALTER TABLE ' . $this->db->quoteTable($table) . ' ' . $verb . $this->db->quoteIdentifier($name)], [(string) $c['id']]);
            }
        }
    }

    public function addChecks(): void
    {
        foreach ($this->changes->tablesAdded() as $table => $id) {
            foreach ($this->src->table((string) $table)['checks'] ?? [] as $ck) {
                $this->addCheck((string) $table, $ck, $id);
            }
        }
        foreach ($this->changes->changedTables() as $table) {
            foreach ($this->changes->in($table, 'check_added', 'check_changed') as $c) {
                foreach ($this->src->table($table)['checks'] ?? [] as $ck) {
                    if ($ck['name'] === (string) $c['after']['name']) {
                        $this->addCheck($table, $ck, (string) $c['id']);
                        break;
                    }
                }
            }
        }
    }

    private function addCheck(string $table, array $check, string $changeId): void
    {
        $this->script->emit('add_check', ['ALTER TABLE ' . $this->db->quoteTable($table) . ' ADD CONSTRAINT '
            . $this->db->quoteIdentifier((string) $check['name']) . ' ' . trim((string) $check['definition'])], [$changeId]);
    }

    /** Whether a foreign key of the target references a table of the same database / schema. */
    private function isLocal(array $fk): bool
    {
        return empty($fk['ref_schema']) || $fk['ref_schema'] === ($this->driver === 'mysql' ? $this->tgt->database() : $this->tgt->schema());
    }

    /** Whether a column or index the foreign key uses at either end is about to change. */
    private function blocksChanges(string $table, array $fk): bool
    {
        $columns = array_values((array) $fk['columns']);
        $refAffected = $this->isLocal($fk) ? $this->changes->affectedColumns((string) $fk['ref_table']) : [];
        if (array_intersect_key(array_flip($columns), $this->changes->affectedColumns($table))
            || array_intersect_key(array_flip((array) $fk['ref_columns']), $refAffected)) {
            return true;
        }
        // PostgreSQL needs only the unique key of the referenced table
        return ($this->driver === 'mysql' && $this->losesIndex($table, $columns))
            || ($this->isLocal($fk) && $this->losesIndex((string) $fk['ref_table'], array_values((array) $fk['ref_columns'])));
    }

    private function losesIndex(string $table, array $columns): bool
    {
        foreach ($this->changes->in($table, 'index_removed', 'index_changed') as $c) {
            $indexColumns = array_slice(array_values((array) ($c['before']['columns'] ?? [])), 0, count($columns));
            if ($indexColumns === $columns || ($this->driver === 'pgsql' && array_diff($columns, $indexColumns) === [])) {
                return true;
            }
        }
        return false;
    }

    /** Remember a foreign key to add again after the column changes, unless one of its columns is dropped. */
    private function readdLater(string $table, array $fk): void
    {
        $columns = $this->columnsAfterChanges($table, (array) $fk['columns']);
        $refColumns = $this->columnsAfterChanges((string) $fk['ref_table'], (array) $fk['ref_columns']);
        if ($columns === null || $refColumns === null) {
            $this->script->warn('fk_dropped', ['table' => $table, 'name' => (string) $fk['name'], 'ref' => (string) $fk['ref_table']]);
            return;
        }
        $this->readd[$table][] = array_merge($this->definitions->fkDef($fk, $this->tgt), ['columns' => $columns, 'ref_columns' => $refColumns]);
        $this->script->warn('fk_recreated', ['table' => $table, 'name' => (string) $fk['name']]);
    }

    /** @return string[]|null target columns under their new names; null when one of them is dropped */
    private function columnsAfterChanges(string $table, array $columns): ?array
    {
        $dropped = array_map('strval', array_column($this->changes->in($table, 'column_removed'), 'object'));
        if (array_intersect($columns, $dropped)) {
            return null;
        }
        $renames = $this->changes->renames($table);
        return array_values(array_map(static fn($c) => $renames[$c] ?? $c, $columns));
    }

    /** Whether the referenced table exists once the plan ran (or is outside the compared schema). */
    private function canReference(array $def): bool
    {
        $schema = $def['ref_schema'];
        $local = $this->driver === 'pgsql' ? ($schema === null || $schema === $this->definitions->targetSchema()) : ($schema === null || $schema === '');
        $table = (string) $def['ref_table'];
        return !$local || isset($this->changes->tablesAdded()[$table])
            || ($this->tgt->table($table) !== null && !isset($this->changes->tablesRemoved()[$table]));
    }
}
