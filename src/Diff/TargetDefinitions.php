<?php

declare(strict_types=1);

namespace Ldb\Diff;

use Ldb\Db\DriverInterface;
use Ldb\Sql\SqlSplitter;

/**
 * Source definitions adapted to the target of a migration: columns, indexes and foreign keys in the
 * shape the target driver's DDL builders take, DDL text moved to the target database / schema.
 */
final class TargetDefinitions
{
    private DriverInterface $db;
    private string $driver;
    private SchemaSnapshot $src;
    private SchemaSnapshot $tgt;
    /** @var array<string,bool> "ignore" options of SchemaComparer */
    private array $ignore;

    /** @param array<string,bool> $ignore "ignore" options of SchemaComparer */
    public function __construct(DriverInterface $target, SchemaSnapshot $source, SchemaSnapshot $targetSnapshot, array $ignore)
    {
        $this->db = $target;
        $this->driver = $target::id();
        $this->src = $source;
        $this->tgt = $targetSnapshot;
        $this->ignore = $ignore;
    }

    /** ColumnDefinition for the target builders from a source column (ignored attributes kept from the target). */
    public function columnDef(array $c, ?array $current): array
    {
        $extra = (string) ($c['extra'] ?? '');
        $def = [
            'name' => (string) $c['name'],
            'type' => (string) $c['type'],
            'length' => $c['length'],
            'unsigned' => (bool) $c['unsigned'],
            'nullable' => (bool) $c['nullable'],
            'default_kind' => (string) $c['default_kind'],
            'default' => $c['default'],
            'auto_increment' => (bool) $c['auto_increment'],
            'comment' => $c['comment'],
            'collation' => $c['collation'],
            'generated' => $c['generated'],
            'extra' => $c['extra'],
            'attributes' => (array) ($c['attributes'] ?? []),
        ];
        if ($this->driver === 'sqlite') {
            $full = (string) ($c['full_type'] ?? '');
            $def['type'] = $full === '' ? '' : trim((string) preg_replace('/\(.*$/s', '', $full));
            $hasKeyword = stripos($extra, 'AUTOINCREMENT') !== false;
            $def['nullable'] = (bool) $c['nullable'] || (!empty($c['auto_increment']) && !$hasKeyword);
            $def['auto_increment'] = $hasKeyword;
            $def['autoincrement'] = $hasKeyword;
        }
        if ($this->ignore['collation']) {
            $def['collation'] = $current['collation'] ?? null;
        }
        if ($this->ignore['comments'] && $current !== null) {
            $def['comment'] = $current['comment'] ?? null;
        }
        if ($this->driver === 'mysql' && $def['collation'] !== null && !preg_match('/char|text|enum|set/i', $def['type'])) {
            $def['collation'] = null;
        }
        return $def;
    }

    /** Source foreign key adapted to the target namespace. */
    public function fkDef(array $fk, SchemaSnapshot $from): array
    {
        $own = $this->driver === 'mysql' ? $from->database() : $from->schema();
        $ref = $fk['ref_schema'] ?? null;
        if ($ref === null || $ref === '' || $ref === $own) {
            $ref = $this->driver === 'pgsql' ? $this->tgt->schema() : null;
        }
        return [
            'name' => $this->driver === 'sqlite' ? null : (string) $fk['name'],
            'columns' => array_values((array) $fk['columns']),
            'ref_schema' => $ref,
            'ref_table' => (string) $fk['ref_table'],
            'ref_columns' => array_values((array) $fk['ref_columns']),
            'on_delete' => $fk['on_delete'] ?? null,
            'on_update' => $fk['on_update'] ?? null,
            'deferrable' => $fk['deferrable'] ?? null,
        ];
    }

    /** Index for buildCreateTable/AlterSpec, or null when it must be created from its raw DDL. */
    public function indexDef(array $ix, string $table): ?array
    {
        if (!empty($ix['ddl']) && $this->driver !== 'mysql') {
            return null;
        }
        $auto = !empty($ix['auto_name']) || Normalizer::isAutoName((string) $ix['name'], $table, $this->driver, 'index');
        return [
            'name' => $auto && $this->driver === 'sqlite' ? null : (string) $ix['name'],
            'columns' => array_values((array) $ix['columns']),
            'unique' => (bool) $ix['unique'],
            'type' => $ix['type'] ?? null,
            'desc' => (array) ($ix['desc'] ?? []),
            'invisible' => !empty($ix['invisible']),
        ];
    }

    /** Primary key of a source table for AlterSpec.add_index, null without one. */
    public function primaryKeyDef(string $table): ?array
    {
        $columns = $this->src->primaryKey($table);
        $index = $this->src->primaryIndex($table) ?? [];
        return $columns === [] ? null : [
            'primary' => true,
            'columns' => $columns,
            'name' => $this->driver === 'pgsql' ? ($index['name'] ?? null) : null,
            'desc' => (array) ($index['desc'] ?? []),
            'deferrable' => $index['deferrable'] ?? null,
        ];
    }

    /** Raw index DDL from the source adapted to the target (PostgreSQL / SQLite complex indexes). */
    public function indexDdl(array $ix, string $table): string
    {
        if (!empty($ix['deferrable'])) { // only a constraint can be deferrable, not an index
            return 'ALTER TABLE ' . $this->db->quoteTable($table) . ' ADD CONSTRAINT ' . $this->db->quoteIdentifier((string) $ix['name'])
                . ' ' . Normalizer::indexText(['columns' => array_map([$this->db, 'quoteIdentifier'], (array) $ix['columns'])] + $ix);
        }
        return $this->retarget((string) $ix['ddl']);
    }

    /** Table options for buildCreateTable. */
    public function tableOptions(array $table): array
    {
        $mysql = $this->driver === 'mysql';
        return [
            'engine' => $mysql ? ($table['options']['engine'] ?? null) : null,
            'collation' => $mysql && !$this->ignore['collation'] ? ($table['options']['collation'] ?? null) : null,
            'comment' => $table['options']['comment'] ?? null,
            'partitioning' => $mysql ? ($table['options']['partitioning'] ?? null) : null,
        ];
    }

    /** Positions (after/first) for added and moved columns, following the source column order. */
    public function positions(string $table, array $added, array $moved): array
    {
        if ($this->ignore['column_order'] || !in_array($this->driver, ['mysql', 'sqlite'], true)) {
            return [];
        }
        $order = array_map(static fn(array $c): string => (string) $c['name'], $this->src->table($table)['columns'] ?? []);
        $isNew = array_flip($added);
        $lastOld = -1;
        foreach ($order as $i => $name) {
            if (!isset($isNew[$name])) {
                $lastOld = $i;
            }
        }
        $pos = [];
        foreach ($order as $i => $name) {
            if (isset($isNew[$name]) && $i > $lastOld && !$moved) {
                continue; // trailing new columns are appended in order anyway
            }
            if (isset($isNew[$name])) {
                $pos[$name] = $i === 0 ? ['first' => true] : ['after' => $order[$i - 1]];
            } elseif (isset($moved[$name])) {
                $prev = null;
                for ($j = $i - 1; $j >= 0; $j--) {
                    if (!isset($isNew[$order[$j]])) {
                        $prev = $order[$j];
                        break;
                    }
                }
                $pos[$name] = $prev === null ? ['first' => true] : ['after' => $prev];
            }
        }
        return $pos;
    }

    /** Source DDL adapted to the target: DEFINER stripped (unless kept), namespace moved, split into statements. */
    public function adaptDdl(string $ddl): array
    {
        if ($this->ignore['definer'] && $this->driver === 'mysql') {
            $ddl = Normalizer::stripDefiner($ddl);
        }
        return $this->split($this->retarget($ddl));
    }

    /** @return string[] statements of a definition */
    public function split(string $ddl): array
    {
        return (new SqlSplitter($this->driver))->split($ddl);
    }

    public function targetSchema(): ?string
    {
        return $this->tgt->schema() ?? $this->db->currentSchema();
    }

    private function retarget(string $ddl): string
    {
        $targetDatabase = $this->db->currentDatabase() ?? $this->tgt->database();
        return Normalizer::retarget($ddl, $this->driver, $this->src->database(), $this->src->schema(), $targetDatabase, $this->targetSchema());
    }
}
