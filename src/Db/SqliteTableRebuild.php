<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;

/**
 * The SQLite "12-step" generalized ALTER TABLE procedure: create the changed table under a temporary
 * name, copy the rows, drop the old table, rename, then recreate indexes and triggers. Whatever does not
 * change is taken over as written in the old CREATE statements. Keys, indexes and constraints of dropped
 * columns disappear with them.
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
    /** @var array<int,array{name:string,source:?string,isGenerated:bool,isAuto:bool,head:string,type:string,clauses:array<int,array{kind:string,text:string}>}> columns of the new table; source = column copied from */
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

    /**
     * @param string[] $before statements to run first in the transaction
     * @return string[]
     */
    public function statements(array $before = []): array
    {
        $this->keepColumns();
        $constraints = $this->constraints();
        $this->modifyColumns();
        foreach ((array) ($this->spec['add'] ?? []) as $def) {
            $this->addColumn((array) $def);
        }
        $primaryKey = $this->newPrimaryKey();
        if ($primaryKey !== null) {
            $constraints = array_merge($this->replacePrimaryKey($primaryKey), array_filter($constraints, static fn(array $c): bool => $c['kind'] !== 'PRIMARY'));
        }
        $lines = [];
        $insertColumns = [];
        $selectColumns = [];
        foreach ($this->columns as $c) {
            $lines[] = '  ' . ltrim($c['text'] ?? self::columnText($c));
            if ($c['source'] !== null && !$c['isGenerated']) {
                $insertColumns[] = $this->db->quoteIdentifier($c['name']);
                $selectColumns[] = $this->db->quoteIdentifier($c['source']);
            }
        }
        foreach ($constraints as $constraint) {
            $lines[] = '  ' . $constraint['text'];
        }

        $temporary = '_ldb_new_' . $this->table;
        $quotedTable = $this->db->quoteIdentifier($this->table);
        $quotedTemporary = $this->db->quoteIdentifier($temporary);
        $out = array_merge(['PRAGMA foreign_keys = OFF', 'BEGIN ' . self::MARKER], $before, [
            'CREATE TABLE ' . $quotedTemporary . " (\n" . implode(",\n", $lines) . "\n)" . $this->tableOptions(),
        ]);
        if ($insertColumns) {
            $out[] = 'INSERT INTO ' . $quotedTemporary . ' (' . implode(', ', $insertColumns) . ') SELECT ' . implode(', ', $selectColumns) . ' FROM ' . $quotedTable;
        }
        if ($this->keepsAutoincrement()) {
            // the copied rows only set the counter to the highest id left, which would hand out deleted ids again
            $out[] = 'DELETE FROM sqlite_sequence WHERE name = ' . $this->db->quoteLiteral($temporary);
            $out[] = 'INSERT INTO sqlite_sequence (name, seq) SELECT ' . $this->db->quoteLiteral($temporary) . ', seq FROM sqlite_sequence WHERE name = ' . $this->db->quoteLiteral($this->table);
        }
        $out[] = 'DROP TABLE ' . $quotedTable;
        $out[] = 'PRAGMA legacy_alter_table = ON';
        $out[] = 'ALTER TABLE ' . $quotedTemporary . ' RENAME TO ' . $quotedTable;
        $out[] = 'PRAGMA legacy_alter_table = OFF';
        return array_merge($out, $this->indexes(), $this->triggers(), ['COMMIT', 'PRAGMA foreign_keys = ON']);
    }

    // ------------------------------------------------------------------ columns

    private function keepColumns(): void
    {
        foreach ($this->info['columns'] as $c) {
            $name = (string) $c['name'];
            if (in_array($name, $this->dropped, true)) {
                continue;
            }
            $parsed = $this->parsed['columns'][strtolower($name)] ?? null;
            if ($parsed === null) {
                throw $this->db->unsupported('Changing the definition of ' . $this->table);
            }
            $this->columns[] = [
                'name' => $name, 'source' => $name, 'isGenerated' => $c['generated'] !== null, 'isAuto' => $parsed['autoincrement'],
                'text' => $parsed['text'], 'head' => $parsed['head'], 'type' => $parsed['type'], 'clauses' => $parsed['clauses'],
            ];
        }
    }

    private static function columnText(array $column): string
    {
        return implode(' ', array_filter(array_merge([$column['head'], $column['type']], array_column($column['clauses'], 'text')), 'strlen'));
    }

    /** Remove clauses of a kept column; a column that loses none stays as written. */
    private static function withoutClauses(array $column, callable $isRemoved): array
    {
        $kept = array_values(array_filter($column['clauses'], static fn(array $clause): bool => !$isRemoved($clause)));
        if (count($kept) !== count($column['clauses'])) {
            $column['clauses'] = $kept;
            unset($column['text']);
        }
        return $column;
    }

    private function modifyColumns(): void
    {
        $infos = array_column($this->info['columns'], null, 'name');
        foreach ((array) ($this->spec['modify'] ?? []) as $m) {
            $old = (string) $m['column'];
            $index = array_search($old, array_column($this->columns, 'source'), true);
            if ($index === false) {
                continue; // dropped by the same change
            }
            $def = (array) ($m['definition'] ?? []);
            $column = $this->ddl->modifiedColumn($this->columns[$index], $infos[$old], $def);
            $position = $m + $def;
            if (SqliteTableDdl::hasPosition($position)) {
                array_splice($this->columns, $index, 1);
                $this->place($column, $position);
            } else {
                $this->columns[$index] = $column;
            }
        }
    }

    private function addColumn(array $def): void
    {
        $isAuto = !empty($def['auto_increment']);
        $this->place([
            'name' => (string) ($def['name'] ?? ''), 'source' => null, 'isGenerated' => false, 'isAuto' => $isAuto,
            'head' => $this->ddl->columnSql(($isAuto ? ['type' => 'INTEGER'] : []) + $def), 'type' => '', 'clauses' => [],
        ], $def);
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
            if ($c['name'] === $position['after']) {
                array_splice($this->columns, $i + 1, 0, [$column]);
                return;
            }
        }
        throw new ApiException('Unknown column for AFTER: ' . $position['after'], 'bad_request', 400);
    }

    // ------------------------------------------------------------------ keys, indexes, constraints

    private function mentionsDropped(string $sql): bool
    {
        foreach ($this->dropped as $d) {
            if (SqliteCreateTableParser::mentions($sql, $d)) {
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

    /**
     * Table constraints of the new table except a changed primary key. Removed constraints that are part of a
     * column definition are taken out of $this->columns.
     * @return array<int,array{kind:string,text:string}>
     */
    private function constraints(): array
    {
        $uniques = $this->droppedUniques();
        $isRemovedCheck = fn(array $c): bool => $c['kind'] === 'CHECK' && ($this->mentionsDropped($c['text']) || $this->isDroppedCheck($c['text']));
        $foreignKey = 0;
        $removedForeignKeys = $this->removedForeignKeys();
        foreach ($this->parsed['columns'] as $parsed) {
            $isRemoved = static function (array $clause) use ($parsed, $uniques, $isRemovedCheck, $removedForeignKeys, &$foreignKey): bool {
                if ($clause['kind'] === 'REFERENCES') {
                    return $removedForeignKeys[$foreignKey++] ?? false;
                }
                return $isRemovedCheck($clause) || ($clause['kind'] === 'UNIQUE' && in_array([strtolower($parsed['name'])], $uniques, true));
            };
            $index = array_search(strtolower($parsed['name']), array_map('strtolower', array_column($this->columns, 'name')), true);
            if ($index === false) {
                array_filter($parsed['clauses'], $isRemoved); // a dropped column: only counts its foreign keys
            } else {
                $this->columns[$index] = self::withoutClauses($this->columns[$index], $isRemoved);
            }
        }
        $out = [];
        foreach ($this->parsed['constraints'] as $constraint) {
            $columns = array_map('strtolower', $constraint['columns']);
            if ($constraint['kind'] === 'FOREIGN') {
                $isRemoved = $removedForeignKeys[$foreignKey++] ?? false;
            } elseif ($constraint['kind'] === 'UNIQUE') {
                $isRemoved = in_array($columns, $uniques, true) || array_intersect($columns, array_map('strtolower', $this->dropped)) !== [];
            } else {
                $isRemoved = $isRemovedCheck($constraint);
            }
            if (!$isRemoved) {
                $out[] = $constraint;
            }
        }
        foreach ((array) ($this->spec['add_fk'] ?? []) as $fk) {
            $out[] = ['kind' => 'FOREIGN', 'text' => $this->ddl->fkSql((array) $fk)];
        }
        foreach ($this->specNames('add_check') as $check) {
            $out[] = ['kind' => 'CHECK', 'text' => $check];
        }
        return $out;
    }

    /** @return array<int,string[]> columns (lower case) of the UNIQUE constraints in drop_index */
    private function droppedUniques(): array
    {
        $out = [];
        foreach ($this->info['indexes'] as $ix) {
            if ($ix['origin'] === 'u' && in_array($ix['name'], $this->specNames('drop_index'), true)) {
                $out[] = array_map('strtolower', $ix['columns']);
            }
        }
        return $out;
    }

    private function isDroppedCheck(string $sql): bool
    {
        return in_array(SqliteCreateTableParser::checkText($sql), array_map([SqliteCreateTableParser::class, 'checkText'], $this->specNames('drop_check')), true);
    }

    /** @return array<int,bool> for each foreign key in the order of the CREATE statement (as in TableInfo) */
    private function removedForeignKeys(): array
    {
        $out = [];
        foreach ($this->info['foreign_keys'] as $fk) {
            $isSelfReference = strcasecmp($fk['ref_table'], $this->table) === 0;
            $out[] = in_array($fk['name'], $this->specNames('drop_fk'), true)
                || array_intersect($fk['columns'], $this->dropped) !== []
                || ($isSelfReference && array_intersect($fk['ref_columns'], $this->dropped) !== []);
        }
        return $out;
    }

    /** @return string[]|null columns of the new primary key, null when it does not change */
    private function newPrimaryKey(): ?array
    {
        $current = AbstractPdoDriver::primaryKeyOf($this->info);
        foreach ((array) ($this->spec['add_index'] ?? []) as $ix) {
            if (!empty($ix['primary'])) {
                return array_values(array_map('strval', (array) $ix['columns']));
            }
        }
        if (in_array('PRIMARY', $this->specNames('drop_index'), true)) {
            return [];
        }
        if (array_intersect($current, $this->dropped) !== []) {
            return array_values(array_diff($current, $this->dropped));
        }
        foreach ($this->columns as $c) { // AUTOINCREMENT is only possible within the column
            if ($c['isAuto'] && $current === [$c['source']] && !in_array('PRIMARY', array_column($c['clauses'], 'kind'), true)) {
                return [$c['name']];
            }
        }
        return null;
    }

    /**
     * Take the old key out of the columns and put an AUTOINCREMENT key into its column.
     * @param string[] $primaryKey
     * @return array<int,array{kind:string,text:string}> the key as a table constraint, if it is one
     */
    private function replacePrimaryKey(array $primaryKey): array
    {
        $isInline = false;
        foreach ($this->columns as $i => $column) {
            $column = self::withoutClauses($column, static fn(array $clause): bool => $clause['kind'] === 'PRIMARY');
            if ($column['isAuto'] && $primaryKey === [$column['name']]) {
                $column['clauses'][] = ['kind' => 'PRIMARY', 'text' => 'PRIMARY KEY AUTOINCREMENT'];
                unset($column['text']);
                $isInline = true;
            }
            $this->columns[$i] = $column;
        }
        if ($primaryKey === [] || $isInline) {
            return [];
        }
        return [['kind' => 'PRIMARY', 'text' => 'PRIMARY KEY (' . $this->db->columnList($primaryKey) . ')']];
    }

    private function tableOptions(): string
    {
        $options = (array) ($this->spec['options'] ?? []) + $this->parsed;
        $out = array_filter([!empty($options['without_rowid']) ? 'WITHOUT ROWID' : '', !empty($options['strict']) ? 'STRICT' : '']);
        return $out ? ' ' . implode(', ', $out) : '';
    }

    private function keepsAutoincrement(): bool
    {
        if (!in_array(true, array_column($this->parsed['columns'], 'autoincrement'), true)) {
            return false;
        }
        foreach ($this->columns as $c) {
            foreach ($c['clauses'] as $clause) {
                if ($clause['kind'] === 'PRIMARY' && preg_match('/\bAUTOINCREMENT$/i', $clause['text'])) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return string[] CREATE INDEX statements of the indexes that stay */
    private function indexes(): array
    {
        $dropped = $this->specNames('drop_index');
        $create = [];
        foreach ($this->info['indexes'] as $ix) {
            if ($ix['sql'] !== null && !in_array($ix['name'], $dropped, true) && !$this->mentionsDropped($ix['sql'])) {
                $create[] = $ix['sql'];
            }
        }
        return $create;
    }

    /** @return string[] CREATE TRIGGER statements of the table */
    private function triggers(): array
    {
        $dropped = $this->specNames('drop_trigger');
        // tbl_name has the case of the CREATE TRIGGER statement, not that of the table
        $rows = $this->db->fetchAll("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND tbl_name = ? COLLATE NOCASE AND sql IS NOT NULL", [$this->table]);
        return array_column(array_filter($rows, static fn(array $r): bool => !in_array($r['name'], $dropped, true)), 'sql');
    }
}
