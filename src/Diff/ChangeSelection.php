<?php

declare(strict_types=1);

namespace Ldb\Diff;

use Ldb\Support\DependencyOrder;

/** The SchemaComparer changes selected for a migration, looked up by table and kind or by object. */
final class ChangeSelection
{
    /** Changed column attributes that views and foreign keys on the column do not survive. */
    private const STRUCTURAL_FIELDS = ['type', 'collation', 'nullable', 'auto_increment', 'generated'];

    /** @var array<string,string> table => change id */
    private array $tablesAdded = [];
    /** @var array<string,string> table => change id */
    private array $tablesRemoved = [];
    /** @var array<string,array<string,array<int,array>>> table => kind => changes inside the table */
    private array $byTable = [];
    /** @var array<string,array<string,array<string,array>>> object type => added|removed|changed => key => change */
    private array $objects = [];

    /** @param array<int,array<string,mixed>> $changes */
    public function __construct(array $changes)
    {
        foreach ($changes as $c) {
            $kind = (string) $c['kind'];
            $type = (string) $c['object_type'];
            if ($type !== 'table') {
                $action = substr($kind, (int) strrpos($kind, '_') + 1);
                $this->objects[$type][$action][(string) ($c['key'] ?? $c['object'])] = $c;
                continue;
            }
            $table = (string) $c['table'];
            if ($kind === 'table_added') {
                $this->tablesAdded[$table] = (string) $c['id'];
            } elseif ($kind === 'table_removed') {
                $this->tablesRemoved[$table] = (string) $c['id'];
            } else {
                $this->byTable[$table][$kind][] = $c;
            }
        }
    }

    /** @return array<string,string> table => change id */
    public function tablesAdded(): array
    {
        return $this->tablesAdded;
    }

    /** @return array<string,string> table => change id */
    public function tablesRemoved(): array
    {
        return $this->tablesRemoved;
    }

    /** @return string[] removed tables, referencing ones first; only a cycle leaves a reference to a table before it */
    public function tablesToDrop(SchemaSnapshot $target): array
    {
        $names = array_map('strval', array_keys($this->tablesRemoved));
        $references = [];
        foreach ($names as $name) {
            $references[$name] = array_map('strval', array_column($target->table($name)['foreign_keys'] ?? [], 'ref_table'));
        }
        return array_reverse(DependencyOrder::sort($names, $references));
    }

    /** @return string[] tables with changes inside (columns, indexes, constraints, options) */
    public function changedTables(): array
    {
        return array_map('strval', array_keys($this->byTable));
    }

    /** @return array<int,array> changes of the given kinds in a table, kind by kind */
    public function in(string $table, string ...$kinds): array
    {
        $out = [];
        foreach ($kinds as $kind) {
            $out = array_merge($out, $this->byTable[$table][$kind] ?? []);
        }
        return $out;
    }

    /**
     * @param string $type view | routine | trigger | event
     * @param string $action added | removed | changed
     * @return array<string,array> object key => change
     */
    public function objects(string $type, string $action): array
    {
        return $this->objects[$type][$action] ?? [];
    }

    /** @return array<string,string> old name => new name of the renamed columns of a table */
    public function renames(string $table): array
    {
        $map = [];
        foreach ($this->in($table, 'column_renamed') as $c) {
            $map[(string) $c['before']['name']] = (string) $c['after']['name'];
        }
        return $map;
    }

    /**
     * Target columns of a table whose definition changes in a way foreign keys and views care about.
     * @return array<string,true>
     */
    public function affectedColumns(string $table): array
    {
        $cols = [];
        foreach ($this->in($table, 'column_changed') as $c) {
            if (array_intersect((array) $c['fields'], self::STRUCTURAL_FIELDS)) {
                $cols[(string) $c['object']] = true;
            }
        }
        foreach ($this->in($table, 'column_removed') as $c) {
            $cols[(string) $c['object']] = true;
        }
        return $cols + array_fill_keys(array_keys($this->renames($table)), true);
    }
}
