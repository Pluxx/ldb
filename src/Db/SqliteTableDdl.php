<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;

/** CREATE TABLE / ALTER TABLE statements for SQLite. */
final class SqliteTableDdl extends AbstractTableDdl
{
    private SqliteDriver $sqlite;

    public function __construct(SqliteDriver $db)
    {
        parent::__construct($db);
        $this->sqlite = $db;
    }

    public function buildCreateTable(array $definition): array
    {
        $name = (string) ($definition['name'] ?? '');
        if ($name === '' || empty($definition['columns'])) {
            throw new ApiException('A table needs a name and at least one column', 'bad_request', 400);
        }
        $pk = array_values((array) ($definition['primary_key'] ?? []));
        $other = [];
        foreach ((array) ($definition['indexes'] ?? []) as $ix) {
            if (!empty($ix['primary'])) {
                $pk = array_values((array) $ix['columns']);
            } else {
                $other[] = $ix;
            }
        }
        $cols = [];
        foreach ($definition['columns'] as $c) {
            $cols[] = [(array) $c, []];
        }
        $opts = (array) ($definition['options'] ?? []);
        if (!empty($opts['strict']) && !$this->db->versionAtLeast('3.37.0')) {
            throw $this->db->needsVersion('STRICT tables', 'SQLite 3.37');
        }
        $out = [$this->createTableSql($name, $cols, $pk, [
            'foreign_keys' => (array) ($definition['foreign_keys'] ?? []),
            'without_rowid' => !empty($opts['without_rowid']),
            'strict' => !empty($opts['strict']),
        ])];
        foreach ($other as $ix) {
            $out[] = $this->indexSql($name, $ix);
        }
        return $out;
    }

    /**
     * Native ALTER TABLE statements where SQLite has them, otherwise a table rebuild (which then
     * covers the native changes as well).
     */
    public function buildAlterTable(string $table, array $spec): array
    {
        $this->db->forgetTableInfo();
        $info = $this->db->tableInfo($table);
        if ($info['type'] !== 'table') {
            throw $this->db->unsupported('Altering views');
        }
        $catalog = new SqliteCatalog($this->sqlite);
        $createSql = (string) $catalog->masterRow($table, ['table'])['sql'];
        $parsed = SqliteCreateTableParser::parse($createSql);
        $columns = array_column($info['columns'], null, 'name');
        $indexes = array_column($info['indexes'], null, 'name');
        $alter = 'ALTER TABLE ' . $this->db->quoteIdentifier($table);

        $native = [];
        $rebuild = !empty($spec['add_fk']) || !empty($spec['drop_fk']);
        foreach ((array) ($spec['modify'] ?? []) as $m) {
            $old = (string) ($m['column'] ?? '');
            $this->assertKnownColumn($old, $columns);
            $def = (array) ($m['definition'] ?? []);
            $newName = isset($def['name']) && $def['name'] !== '' ? (string) $def['name'] : $old;
            if (!$this->isPlainRename($columns[$old], $def, $m)) {
                $rebuild = true;
            } elseif ($newName !== $old) {
                $native[] = $alter . ' RENAME COLUMN ' . $this->db->quoteIdentifier($old) . ' TO ' . $this->db->quoteIdentifier($newName);
            }
        }
        foreach ((array) ($spec['drop'] ?? []) as $column) {
            $column = (string) $column;
            $this->assertKnownColumn($column, $columns);
            if ($this->canDropNatively($column, $info, $parsed['constraints'])) {
                $native[] = $alter . ' DROP COLUMN ' . $this->db->quoteIdentifier($column);
            } else {
                $rebuild = true;
            }
        }
        foreach ((array) ($spec['add'] ?? []) as $def) {
            $def = (array) $def;
            if (self::canAddNatively($def)) {
                $native[] = $alter . ' ADD COLUMN ' . $this->columnSql($def);
            } else {
                $rebuild = true;
            }
        }
        foreach ((array) ($spec['drop_index'] ?? []) as $name) {
            $name = (string) $name;
            if (!isset($indexes[$name])) {
                throw new ApiException('Unknown index: ' . $name, 'bad_request', 400);
            }
            if ($indexes[$name]['origin'] === 'c') {
                $native[] = 'DROP INDEX ' . $this->db->quoteIdentifier($name);
            } else {
                $rebuild = true; // belongs to a UNIQUE / PRIMARY KEY constraint
            }
        }
        $after = []; // runs after the main work
        foreach ((array) ($spec['add_index'] ?? []) as $ix) {
            if (!empty($ix['primary'])) {
                $rebuild = true;
            } else {
                $after[] = $this->indexSql($table, (array) $ix);
            }
        }
        $nextValue = $spec['options']['auto_increment'] ?? null;
        if ($nextValue !== null && $nextValue !== '') {
            if (!$catalog->hasTable('sqlite_sequence') || stripos($createSql, 'AUTOINCREMENT') === false) {
                throw $this->db->unsupported('Setting AUTO_INCREMENT on a table without AUTOINCREMENT column');
            }
            $after[] = 'DELETE FROM sqlite_sequence WHERE name = ' . $this->db->quoteLiteral($table);
            $after[] = 'INSERT INTO sqlite_sequence (name, seq) VALUES (' . $this->db->quoteLiteral($table) . ', ' . max(0, (int) $nextValue - 1) . ')';
        }

        if ($rebuild) {
            $native = (new SqliteTableRebuild($this->db, $this, $info, $parsed, $spec))->statements();
        }
        return array_merge($native, $after);
    }

    private function assertKnownColumn(string $name, array $columns): void
    {
        if (!isset($columns[$name])) {
            throw new ApiException('Unknown column: ' . $name, 'bad_request', 400);
        }
    }

    /** Whether a modify entry changes nothing but (possibly) the name, and RENAME COLUMN exists. */
    private function isPlainRename(array $column, array $def, array $modify): bool
    {
        $current = self::columnToDef($column);
        $new = ['name' => $column['name']] + $def + ['generated' => $current['generated'], 'extra' => $current['extra']];
        return $this->columnSql($current) === $this->columnSql($new)
            && !self::hasPosition($def) && !self::hasPosition($modify)
            && $this->db->versionAtLeast('3.25.0');
    }

    /** Whether a column definition or modify entry asks for a place (first / after another column). */
    public static function hasPosition(array $def): bool
    {
        return !empty($def['first']) || (isset($def['after']) && $def['after'] !== '');
    }

    /** DROP COLUMN needs 3.35 and a column that no key, index, constraint or generated column uses. */
    private function canDropNatively(string $column, array $info, array $constraints): bool
    {
        if (!$this->db->versionAtLeast('3.35.0')) {
            return false;
        }
        foreach ($info['indexes'] as $ix) { // includes the primary key
            if (in_array($column, $ix['columns'], true) || ($ix['sql'] !== null && self::mentions((string) $ix['sql'], $column))) {
                return false;
            }
        }
        foreach ($info['foreign_keys'] as $fk) {
            if (in_array($column, $fk['columns'], true)) {
                return false;
            }
        }
        foreach ($info['referenced_by'] as $fk) {
            if (strcasecmp($fk['table'], $info['name']) === 0 && in_array($column, $fk['ref_columns'], true)) {
                return false;
            }
        }
        foreach ($constraints as $constraint) {
            if (self::mentions($constraint, $column)) {
                return false;
            }
        }
        foreach ($info['columns'] as $c) {
            if ($c['generated'] !== null && self::mentions($c['generated'], $column)) {
                return false;
            }
        }
        return true;
    }

    /** ADD COLUMN appends only, and refuses keys, expression defaults, NOT NULL without default and STORED columns. */
    private static function canAddNatively(array $def): bool
    {
        $kind = (string) ($def['default_kind'] ?? 'none');
        $isStored = isset($def['generated']) && trim((string) $def['generated']) !== ''
            && (!empty($def['stored']) || stripos((string) ($def['extra'] ?? ''), 'STORED') !== false);
        return !self::hasPosition($def)
            && empty($def['auto_increment'])
            && $kind !== 'expression'
            && (!empty($def['nullable']) || $kind === 'value')
            && !$isStored;
    }

    /** Whether $sql mentions identifier $name as a word (case-insensitive). */
    public static function mentions(string $sql, string $name): bool
    {
        return (bool) preg_match('/(?<![A-Za-z0-9_$])' . preg_quote($name, '/') . '(?![A-Za-z0-9_$])/i', $sql);
    }

    /**
     * CREATE TABLE statement.
     * @param array<int,array{0:array,1:string[]}> $cols [ColumnDefinition, CHECK (…) clauses]
     * @param array{uniques?:array<int,string[]>,foreign_keys?:array<int,array>,checks?:string[],without_rowid?:bool,strict?:bool} $parts
     */
    public function createTableSql(string $name, array $cols, array $pk, array $parts): string
    {
        $withoutRowid = !empty($parts['without_rowid']);
        $lines = [];
        $inline = false;
        foreach ($cols as [$def, $checks]) {
            $isAi = $this->isAutoincPk($def, $pk) && !$withoutRowid;
            if ($isAi) {
                $inline = true;
            }
            $lines[] = '  ' . $this->columnSql($def, $isAi, $checks);
        }
        if ($pk && !$inline) {
            $lines[] = '  PRIMARY KEY (' . $this->db->columnList($pk) . ')';
        }
        foreach ($parts['uniques'] ?? [] as $u) {
            $lines[] = '  UNIQUE (' . $this->db->columnList($u) . ')';
        }
        foreach ($parts['foreign_keys'] ?? [] as $fk) {
            $lines[] = '  ' . $this->fkSql($fk);
        }
        foreach ($parts['checks'] ?? [] as $ch) {
            $lines[] = '  ' . $ch;
        }
        $sql = 'CREATE TABLE ' . $this->db->quoteIdentifier($name) . " (\n" . implode(",\n", $lines) . "\n)";
        $opts = [];
        if ($withoutRowid) {
            $opts[] = 'WITHOUT ROWID';
        }
        if (!empty($parts['strict'])) {
            $opts[] = 'STRICT';
        }
        return $sql . ($opts ? ' ' . implode(', ', $opts) : '');
    }

    /** Column SQL. $inlinePkAutoinc adds "PRIMARY KEY AUTOINCREMENT". $checks: extra CHECK(...) clauses. */
    private function columnSql(array $col, bool $inlinePkAutoinc = false, array $checks = []): string
    {
        $sql = $this->db->quoteIdentifier((string) ($col['name'] ?? ''));
        $type = trim((string) ($col['type'] ?? ''));
        if ($inlinePkAutoinc) {
            return $sql . ' INTEGER PRIMARY KEY AUTOINCREMENT';
        }
        if ($type !== '') {
            $sql .= ' ' . $this->renderType($col);
        }
        $generated = isset($col['generated']) ? trim((string) $col['generated']) : '';
        if (empty($col['nullable'])) {
            $sql .= ' NOT NULL';
        }
        if ($generated === '') {
            $sql .= $this->renderDefaultClause($col);
        }
        if (!empty($col['collation'])) {
            $sql .= ' COLLATE ' . $this->db->assertWord((string) $col['collation'], 'collation');
        }
        foreach ($checks as $ch) {
            $sql .= ' ' . $ch;
        }
        if ($generated !== '') {
            if (!$this->db->versionAtLeast('3.31.0')) {
                throw $this->db->needsVersion('Generated columns', 'SQLite 3.31');
            }
            $stored = !empty($col['stored']) || stripos((string) ($col['extra'] ?? ''), 'STORED') !== false;
            $sql .= ' GENERATED ALWAYS AS (' . $generated . ') ' . ($stored ? 'STORED' : 'VIRTUAL');
        }
        return $sql;
    }

    protected function renderDefaultClause(array $col): string
    {
        $kind = (string) ($col['default_kind'] ?? 'none');
        if ($kind === 'value') {
            $v = $col['default'] ?? '';
            if ((is_int($v) || is_float($v) || (is_string($v) && preg_match('/^-?\d+(\.\d+)?$/', $v)))
                && preg_match('/int|real|num|dec|float|double|bool/i', (string) ($col['type'] ?? ''))) {
                return ' DEFAULT ' . $v;
            }
            return ' DEFAULT ' . $this->db->quoteLiteral(is_bool($v) ? ($v ? '1' : '0') : (string) $v);
        }
        if ($kind === 'expression') {
            $e = trim((string) ($col['default'] ?? ''));
            if ($e === '') {
                return '';
            }
            if (preg_match('/^(current_timestamp|current_date|current_time)$/i', $e) || $e[0] === '(' || is_numeric($e)) {
                return ' DEFAULT ' . $e;
            }
            return ' DEFAULT (' . $e . ')';
        }
        return parent::renderDefaultClause($col);
    }

    private function isAutoincPk(array $col, array $pk): bool
    {
        return !empty($col['auto_increment']) && count($pk) === 1 && $pk[0] === ($col['name'] ?? null);
    }

    public function indexSql(string $table, array $ix): string
    {
        $cols = (array) ($ix['columns'] ?? []);
        if (!$cols) {
            throw new ApiException('Index needs at least one column', 'bad_request', 400);
        }
        $name = !empty($ix['name']) ? (string) $ix['name'] : 'idx_' . $table . '_' . implode('_', $cols);
        return 'CREATE ' . (!empty($ix['unique']) ? 'UNIQUE ' : '') . 'INDEX ' . $this->db->quoteIdentifier($name)
            . ' ON ' . $this->db->quoteIdentifier($table) . ' (' . $this->db->columnList($cols) . ')';
    }

    private function fkSql(array $fk): string
    {
        $ref = $this->db->quoteIdentifier((string) ($fk['ref_table'] ?? ''));
        return $this->renderForeignKeyBody($fk, $ref);
    }

    /** Definition of an existing column usable with columnSql(). */
    public static function columnToDef(array $c): array
    {
        return [
            'name' => $c['name'],
            'type' => $c['full_type'] === '' ? '' : SqliteDriver::splitType($c['full_type'])[0],
            'length' => $c['length'],
            'unsigned' => false,
            'nullable' => $c['nullable'] || ($c['auto_increment'] && stripos((string) $c['extra'], 'AUTOINCREMENT') === false),
            'default_kind' => $c['default_kind'],
            'default' => $c['default'],
            'auto_increment' => stripos((string) $c['extra'], 'AUTOINCREMENT') !== false,
            'comment' => null,
            'collation' => $c['collation'],
            'generated' => $c['generated'],
            'extra' => $c['extra'],
        ];
    }
}
