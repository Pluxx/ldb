<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;

/**
 * The SQLite "12-step" generalized ALTER TABLE procedure: create the changed table under a temporary
 * name, copy the rows, drop the old table, rename, then recreate indexes and triggers. Keys, indexes
 * and constraints follow renamed columns and disappear with dropped ones.
 */
final class SqliteTableRebuild
{
    /** Marks the BEGIN of a rebuild; a failing statement afterwards triggers ROLLBACK (see SqliteDriver::query()). */
    public const MARKER = '/* ldb:rebuild */';

    private AbstractPdoDriver $db;
    private SqliteTableDdl $ddl;
    private string $table;
    /** TableInfo of the current table */
    private array $info;
    /** SqliteCreateTableParser::parse() of the current table */
    private array $parsed;
    /** AlterSpec */
    private array $spec;
    /** @var string[] columns that go away */
    private array $dropped;
    /** @var array<string,string> old => new name of the modified columns */
    private array $renamed = [];
    /** @var array<int,array{def:array,source:?string,checks:string[]}> columns of the new table; source = column copied from */
    private array $columns = [];

    public function __construct(AbstractPdoDriver $db, SqliteTableDdl $ddl, array $info, array $parsed, array $spec)
    {
        $this->db = $db;
        $this->ddl = $ddl;
        $this->table = $info['name'];
        $this->info = $info;
        $this->parsed = $parsed;
        $this->spec = $spec;
        $this->dropped = array_map('strval', (array) ($spec['drop'] ?? []));
    }

    /** @return string[] */
    public function statements(): array
    {
        $this->keepColumns();
        $this->modifyColumns();
        foreach ((array) ($this->spec['add'] ?? []) as $def) {
            $this->place(['def' => (array) $def, 'source' => null, 'checks' => []], (array) $def);
        }
        $primaryKey = $this->primaryKey();
        [$uniques, $createIndexes] = $this->indexes();
        $foreignKeys = $this->foreignKeys();

        $defs = [];
        $insertColumns = [];
        $selectColumns = [];
        foreach ($this->columns as $c) {
            $defs[] = [$c['def'], $c['checks']];
            $isGenerated = trim((string) ($c['def']['generated'] ?? '')) !== '';
            if ($c['source'] !== null && !$isGenerated) {
                $insertColumns[] = $this->db->quoteIdentifier((string) $c['def']['name']);
                $selectColumns[] = $this->db->quoteIdentifier($c['source']);
            }
        }

        $temporary = '_ldb_new_' . $this->table;
        $quotedTable = $this->db->quoteIdentifier($this->table);
        $quotedTemporary = $this->db->quoteIdentifier($temporary);
        $out = [
            'PRAGMA foreign_keys = OFF',
            'BEGIN ' . self::MARKER,
            $this->ddl->createTableSql($temporary, $defs, $primaryKey, [
                'uniques' => $uniques,
                'foreign_keys' => $foreignKeys,
                'checks' => $this->checks(),
                'without_rowid' => $this->parsed['without_rowid'],
                'strict' => $this->parsed['strict'],
            ]),
        ];
        if ($insertColumns) {
            $out[] = 'INSERT INTO ' . $quotedTemporary . ' (' . implode(', ', $insertColumns) . ') SELECT ' . implode(', ', $selectColumns) . ' FROM ' . $quotedTable;
        }
        $out[] = 'DROP TABLE ' . $quotedTable;
        $out[] = 'PRAGMA legacy_alter_table = ON';
        $out[] = 'ALTER TABLE ' . $quotedTemporary . ' RENAME TO ' . $quotedTable;
        $out[] = 'PRAGMA legacy_alter_table = OFF';
        return array_merge($out, $createIndexes, $this->triggers(), ['COMMIT', 'PRAGMA foreign_keys = ON']);
    }

    // ------------------------------------------------------------------ columns

    private function keepColumns(): void
    {
        foreach ($this->info['columns'] as $c) {
            if (!in_array($c['name'], $this->dropped, true)) {
                $this->columns[] = [
                    'def' => SqliteTableDdl::columnToDef($c),
                    'source' => $c['name'],
                    'checks' => $this->parsed['columns'][strtolower($c['name'])]['checks'] ?? [],
                ];
            }
        }
    }

    private function modifyColumns(): void
    {
        foreach ((array) ($this->spec['modify'] ?? []) as $m) {
            $old = (string) $m['column'];
            $index = array_search($old, array_column($this->columns, 'source'), true);
            if ($index === false) {
                continue; // dropped by the same change
            }
            $def = (array) ($m['definition'] ?? []);
            if (!isset($def['name']) || $def['name'] === '') {
                $def['name'] = $old;
            }
            $this->renamed[$old] = (string) $def['name'];
            $column = $this->columns[$index];
            $column['def'] = $def + ['generated' => $column['def']['generated'], 'extra' => $column['def']['extra']];
            $position = $m + $def;
            if (SqliteTableDdl::hasPosition($position)) {
                array_splice($this->columns, $index, 1);
                $this->place($column, $position);
            } else {
                $this->columns[$index] = $column;
            }
        }
    }

    /** Insert a column first, after another one or (without a position) at the end. */
    private function place(array $column, array $position): void
    {
        if (!empty($position['first'])) {
            array_unshift($this->columns, $column);
            return;
        }
        if (!SqliteTableDdl::hasPosition($position)) {
            $this->columns[] = $column;
            return;
        }
        foreach ($this->columns as $i => $c) {
            if ($c['def']['name'] === $position['after']) {
                array_splice($this->columns, $i + 1, 0, [$column]);
                return;
            }
        }
        throw new ApiException('Unknown column for AFTER: ' . $position['after'], 'bad_request', 400);
    }

    // ------------------------------------------------------------------ keys, indexes, constraints

    /** New names of the given columns, or null when one of them is dropped. @return string[]|null */
    private function newNames(array $names): ?array
    {
        $out = [];
        foreach ($names as $n) {
            if (in_array($n, $this->dropped, true)) {
                return null;
            }
            $out[] = $this->renamed[$n] ?? $n;
        }
        return $out;
    }

    private function mentionsDropped(string $sql): bool
    {
        foreach ($this->dropped as $d) {
            if (SqliteTableDdl::mentions($sql, $d)) {
                return true;
            }
        }
        return false;
    }

    /** @return string[] names in $spec[$key] */
    private function specNames(string $key): array
    {
        return array_map('strval', (array) ($this->spec[$key] ?? []));
    }

    /** @return string[] */
    private function primaryKey(): array
    {
        $current = AbstractPdoDriver::primaryKeyOf($this->info);
        $new = in_array('PRIMARY', $this->specNames('drop_index'), true) ? []
            : ($this->newNames($current) ?? array_values(array_diff($current, $this->dropped)));
        foreach ((array) ($this->spec['add_index'] ?? []) as $ix) {
            if (!empty($ix['primary'])) {
                $new = array_values((array) $ix['columns']);
            }
        }
        return $new;
    }

    /** @return array{0:array<int,string[]>,1:string[]} columns of the UNIQUE constraints, CREATE INDEX statements */
    private function indexes(): array
    {
        $dropped = $this->specNames('drop_index');
        $uniques = [];
        $create = [];
        foreach ($this->info['indexes'] as $ix) {
            if ($ix['primary'] || in_array($ix['name'], $dropped, true)) {
                continue;
            }
            $columns = $this->newNames($ix['columns']);
            if ($columns === null || in_array('(expression)', $ix['columns'], true) || $ix['partial']) {
                // expression/partial index: recreate verbatim if it does not mention dropped columns
                if ($ix['sql'] !== null && $ix['origin'] === 'c' && !$this->mentionsDropped($ix['sql'])) {
                    $create[] = $ix['sql'];
                }
            } elseif ($ix['origin'] === 'u') {
                $uniques[] = $columns;
            } else {
                $create[] = $this->ddl->indexSql($this->table, ['name' => $ix['name'], 'columns' => $columns, 'unique' => $ix['unique']]);
            }
        }
        return [$uniques, $create];
    }

    private function foreignKeys(): array
    {
        $dropped = $this->specNames('drop_fk');
        $out = [];
        foreach ($this->info['foreign_keys'] as $fk) {
            if (in_array($fk['name'], $dropped, true)) {
                continue;
            }
            $fk['columns'] = $this->newNames($fk['columns']);
            if (strcasecmp($fk['ref_table'], $this->table) === 0) {
                $fk['ref_columns'] = $this->newNames($fk['ref_columns']);
            }
            if ($fk['columns'] !== null && $fk['ref_columns'] !== null) {
                $out[] = $fk;
            }
        }
        foreach ((array) ($this->spec['add_fk'] ?? []) as $fk) {
            $out[] = (array) $fk;
        }
        return $out;
    }

    /** CHECK table constraints that do not use a dropped column. @return string[] */
    private function checks(): array
    {
        $out = [];
        foreach ($this->parsed['constraints'] as $constraint) {
            if (preg_match('/^\s*(CONSTRAINT\s+\S+\s+)?CHECK\b/i', $constraint) && !$this->mentionsDropped($constraint)) {
                $out[] = trim($constraint);
            }
        }
        return $out;
    }

    /** @return string[] CREATE TRIGGER statements of the table */
    private function triggers(): array
    {
        return array_column($this->db->fetchAll("SELECT sql FROM sqlite_master WHERE type = 'trigger' AND tbl_name = ? AND sql IS NOT NULL", [$this->table]), 'sql');
    }
}
