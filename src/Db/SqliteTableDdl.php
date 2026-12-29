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
            $cols[] = (array) $c;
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
        if (preg_match('/^\s*CREATE\s+VIRTUAL\b/i', $createSql)) {
            throw $this->db->unsupported('Altering virtual tables');
        }
        $columns = array_column($info['columns'], null, 'name');
        $indexes = array_column($info['indexes'], null, 'name');
        $alter = 'ALTER TABLE ' . $this->db->quoteIdentifier($table);

        $native = [];
        $rebuild = !empty($spec['add_fk']) || !empty($spec['drop_fk']) || !empty($spec['add_check']) || !empty($spec['drop_check'])
            || isset($spec['options']['without_rowid']) || isset($spec['options']['strict']);
        foreach ((array) ($spec['drop'] ?? []) as $column) {
            $column = (string) $column;
            $this->assertKnownColumn($column, $columns);
            if ($this->canDropNatively($column, $info, $parsed)) {
                $native[] = $alter . ' DROP COLUMN ' . $this->db->quoteIdentifier($column);
            } else {
                $rebuild = true;
            }
        }
        $renames = [];
        foreach ((array) ($spec['modify'] ?? []) as $m) {
            $old = (string) ($m['column'] ?? '');
            $this->assertKnownColumn($old, $columns);
            $def = (array) ($m['definition'] ?? []);
            if (isset($def['name']) && (string) $def['name'] !== '' && (string) $def['name'] !== $old && !in_array($old, (array) ($spec['drop'] ?? []), true)) {
                $renames[$old] = (string) $def['name'];
            }
            $rebuild = $rebuild || !$this->isPlainRename($columns[$old], $parsed['columns'][strtolower($old)] ?? [], $def, $m);
        }
        array_push($native, ...$this->renameSql($alter, $renames, []));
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
            if (!$catalog->hasTable('sqlite_sequence') || !in_array(true, array_column($parsed['columns'], 'autoincrement'), true)) {
                throw $this->db->unsupported('Setting AUTO_INCREMENT on a table without AUTOINCREMENT column');
            }
            $after[] = 'DELETE FROM sqlite_sequence WHERE name = ' . $this->db->quoteLiteral($table);
            $after[] = 'INSERT INTO sqlite_sequence (name, seq) VALUES (' . $this->db->quoteLiteral($table) . ', ' . max(0, (int) $nextValue - 1) . ')';
        }

        if ($rebuild) {
            $native = $renames ? $this->renameAndRebuild($table, $info, $parsed, $spec, $renames)
                : (new SqliteTableRebuild($this->db, $this, $info, $parsed, $spec))->statements();
            array_splice($native, -2, 0, $after); // before its COMMIT: a failing index undoes the rebuild too
            return $native;
        }
        return array_merge($native, $after);
    }

    /**
     * Rename natively within the rebuild transaction: only SQLite itself also renames the column in CHECKs, indexes,
     * triggers, views and foreign keys of other tables. The rebuild then starts from the definitions this gives.
     * @param array<string,string> $renames old => new name
     */
    private function renameAndRebuild(string $table, array $info, array $parsed, array $spec, array $renames): array
    {
        if (!$this->db->versionAtLeast('3.25.0')) {
            $this->assertRenamableByRebuild($table, $info, $parsed, array_map('strval', array_keys($renames)));
            return (new SqliteTableRebuild($this->db, $this, $info, $parsed, $spec))->statements();
        }
        $dropped = array_map('strval', (array) ($spec['drop'] ?? []));
        $inTheWay = [];
        foreach ($dropped as $i => $column) {
            if (in_array(strtolower($column), array_map('strtolower', $renames), true)) {
                $inTheWay[$column] = '_ldb_dropped_' . $i;
                $spec['drop'][$i] = $inTheWay[$column];
            }
        }
        $renameSql = $this->renameSql('ALTER TABLE ' . $this->db->quoteIdentifier($table), $renames, $inTheWay);
        foreach ($spec['modify'] as $i => $m) {
            $spec['modify'][$i]['column'] = $renames[$m['column']] ?? $m['column'];
        }
        $renamed = $this->sqlite->schemaCopy();
        foreach ($renameSql as $sql) {
            $renamed->exec($sql);
        }
        $newParsed = SqliteCreateTableParser::parse((string) (new SqliteCatalog($renamed))->masterRow($table, ['table'])['sql']);
        $newInfo = $renamed->tableInfo($table);
        $spec['drop_check'] = self::renamedChecks((array) ($spec['drop_check'] ?? []), $parsed, $newParsed);
        // a key without a name is called after its columns
        $keys = array_combine(array_column($info['foreign_keys'], 'name'), array_column($newInfo['foreign_keys'], 'name'));
        $spec['drop_fk'] = array_map(static fn($name): string => $keys[$name] ?? (string) $name, (array) ($spec['drop_fk'] ?? []));
        return (new SqliteTableRebuild($renamed, $this, $newInfo, $newParsed, $spec))->statements($renameSql);
    }

    /**
     * CHECKs to drop as they read after the renames, which keep the order of the constraints.
     * @param string[] $checks
     * @return string[]
     */
    private static function renamedChecks(array $checks, array $parsed, array $newParsed): array
    {
        $renamed = [];
        $new = SqliteCreateTableParser::checks($newParsed);
        foreach (SqliteCreateTableParser::checks($parsed) as $i => $check) {
            $renamed[SqliteCreateTableParser::checkText($check['definition'])] = $new[$i]['definition'];
        }
        return array_map(static fn(string $check): string => $renamed[SqliteCreateTableParser::checkText($check)] ?? $check, $checks);
    }

    /**
     * @param array<string,string> $renames old => new name
     * @param array<string,string> $first renames that make room for them
     * @return string[]
     */
    private function renameSql(string $alter, array $renames, array $first): array
    {
        $steps = [];
        foreach ($first as $old => $new) {
            $steps[] = [(string) $old, $new];
        }
        $old = array_map('strtolower', array_map('strval', array_keys($renames)));
        $new = array_map('strtolower', array_values($renames));
        if (count(array_intersect($new, $old)) > count(array_intersect_assoc($new, $old))) { // swapped names
            $final = [];
            $i = 0;
            foreach ($renames as $from => $to) {
                $steps[] = [(string) $from, '_ldb_renamed_' . $i];
                $final[] = ['_ldb_renamed_' . $i++, $to];
            }
            $steps = array_merge($steps, $final);
        } else {
            foreach ($renames as $from => $to) {
                $steps[] = [(string) $from, $to];
            }
        }
        return array_map(fn(array $s): string => $alter . ' RENAME COLUMN ' . $this->db->quoteIdentifier($s[0]) . ' TO ' . $this->db->quoteIdentifier($s[1]), $steps);
    }

    /**
     * Without RENAME COLUMN a rebuild can only rename a column nothing else refers to.
     * @param string[] $columns
     */
    private function assertRenamableByRebuild(string $table, array $info, array $parsed, array $columns): void
    {
        $sql = array_merge(array_column($parsed['constraints'], 'text'), array_filter(array_column($info['columns'], 'generated')));
        foreach ($parsed['columns'] as $column) {
            array_push($sql, ...$column['checks']);
        }
        foreach ($this->db->fetchAll("SELECT sql FROM sqlite_master WHERE type IN ('index', 'trigger', 'view') AND sql IS NOT NULL") as $row) {
            if (SqliteCreateTableParser::mentions((string) $row['sql'], $table)) {
                $sql[] = (string) $row['sql'];
            }
        }
        $referenced = array_merge([], ...array_column($info['referenced_by'], 'ref_columns'));
        foreach ($columns as $column) {
            if (in_array($column, $referenced, true) || SqliteCreateTableParser::mentions(implode("\n", $sql), $column)) {
                throw $this->db->needsVersion('Renaming a column used by keys, indexes, triggers or views', 'SQLite 3.25');
            }
        }
    }

    private function assertKnownColumn(string $name, array $columns): void
    {
        if (!isset($columns[$name])) {
            throw new ApiException('Unknown column: ' . $name, 'bad_request', 400);
        }
    }

    /**
     * Whether a modify entry changes nothing but (possibly) the name, and RENAME COLUMN exists.
     * @param array $parsed SqliteCreateTableParser::parse()['columns'][…]
     */
    private function isPlainRename(array $column, array $parsed, array $def, array $modify): bool
    {
        $current = ['name' => $column['name'], 'isAuto' => $parsed['autoincrement'] ?? false] + $parsed;
        $isSame = isset($this->modifiedColumn($current, $column, ['name' => $column['name']] + $def)['text']);
        return $isSame && !self::hasPosition($def) && !self::hasPosition($modify) && $this->db->versionAtLeast('3.25.0');
    }

    /**
     * Column of a rebuild with a new definition. The parts the definition does not change stay as written; without
     * any change "text" stays too. Left out: name, collation, generated and extra keep their value.
     * @param array{name:string,isAuto:bool,text?:string,head:string,type:string,clauses:array<int,array{kind:string,text:string}>} $column see SqliteTableRebuild::$columns
     * @param array $current TableInfo column
     */
    public function modifiedColumn(array $column, array $current, array $def): array
    {
        $new = $column;
        $def += ['collation' => $current['collation'], 'generated' => $current['generated'], 'extra' => $current['extra']];
        if (isset($def['name']) && (string) $def['name'] !== '' && (string) $def['name'] !== $column['name']) {
            $new['name'] = (string) $def['name'];
            $new['head'] = $this->db->quoteIdentifier($new['name']);
        }
        $isSameType = self::typeKey($def) === self::typeKey(self::columnToDef($current));
        if (!$isSameType) {
            $new['type'] = trim((string) ($def['type'] ?? '')) === '' ? '' : $this->renderType($def);
        }
        $isNullable = !empty($def['nullable']);
        $clauses = array_column($column['clauses'], 'kind');
        // a rowid column never holds NULL, whether it says NOT NULL or not; with another type it has to say so
        $isSameNull = $current['auto_increment'] ? $isSameType || (!$isNullable && in_array('NOT', $clauses, true))
            : $isNullable === (bool) $current['nullable'];
        if (!$isSameNull) {
            $new['clauses'] = self::replaceClause($new['clauses'], ['NOT', 'NULL'], $isNullable ? '' : 'NOT NULL');
        }
        $new['isGenerated'] = trim((string) $def['generated']) !== '';
        if ($new['isGenerated']) { // cannot have a default
            $new['clauses'] = self::replaceClause($new['clauses'], ['DEFAULT'], '');
        } elseif (!self::isSameDefault($def, $current, in_array('DEFAULT', $clauses, true))) {
            $new['clauses'] = self::replaceClause($new['clauses'], ['DEFAULT'], trim($this->renderDefaultClause($def)));
        }
        if (strcasecmp((string) $def['collation'], (string) $current['collation']) !== 0) {
            $new['clauses'] = self::replaceClause($new['clauses'], ['COLLATE'], empty($def['collation']) ? '' : 'COLLATE ' . $this->db->assertWord((string) $def['collation'], 'collation'));
        }
        if (trim((string) $def['generated']) !== trim((string) $current['generated']) || self::isStored($def) !== self::isStored($current)) {
            $new['clauses'] = self::replaceClause($new['clauses'], ['GENERATED', 'AS'], $this->generatedSql($def));
        }
        // the form ticks auto_increment for every INTEGER PRIMARY KEY, with or without the keyword
        $new['isAuto'] = (bool) ($def['autoincrement'] ?? (!empty($def['auto_increment']) === (bool) $current['auto_increment'] ? $column['isAuto'] : !empty($def['auto_increment'])));
        if ($new['isAuto'] !== $column['isAuto']) {
            foreach ($new['clauses'] as $i => $clause) {
                if ($clause['kind'] === 'PRIMARY') {
                    $new['clauses'][$i]['text'] = preg_replace('/\s+AUTOINCREMENT$/i', '', $clause['text']) . ($new['isAuto'] ? ' AUTOINCREMENT' : '');
                }
            }
        }
        if (array_diff_key($new, ['isGenerated' => 0]) !== array_diff_key($column, ['isGenerated' => 0])) {
            unset($new['text']);
        }
        return $new;
    }

    /** Type and length without case and spacing, which SQLite keeps as written. */
    private static function typeKey(array $def): string
    {
        return strtolower((string) preg_replace('/\s+/', '', ($def['type'] ?? '') . '(' . ($def['length'] ?? '') . ')'));
    }

    private static function isSameDefault(array $def, array $current, bool $hasClause): bool
    {
        $kind = (string) ($def['default_kind'] ?? 'none');
        if (!$hasClause) {
            return in_array($kind, ['none', 'null'], true);
        }
        return $kind === $current['default_kind'] && ($kind === 'none' || $kind === 'null' || (string) ($def['default'] ?? '') === (string) $current['default']);
    }

    /**
     * Put $sql in place of the clauses of these kinds; an empty $sql removes them.
     * @param string[] $kinds
     */
    private static function replaceClause(array $clauses, array $kinds, string $sql): array
    {
        $kept = array_values(array_filter($clauses, static fn(array $clause): bool => !in_array($clause['kind'], $kinds, true)));
        return $sql === '' ? $kept : array_merge([['kind' => $kinds[0], 'text' => $sql]], $kept);
    }

    /** Whether a column definition or modify entry asks for a place (first / after another column). */
    public static function hasPosition(array $def): bool
    {
        return !empty($def['first']) || (isset($def['after']) && $def['after'] !== '');
    }

    /** DROP COLUMN needs 3.35 and a column that no key, index, constraint or generated column uses. */
    private function canDropNatively(string $column, array $info, array $parsed): bool
    {
        if (!$this->db->versionAtLeast('3.35.0')) {
            return false;
        }
        foreach ($info['indexes'] as $ix) { // includes the primary key
            if (in_array($column, $ix['columns'], true) || ($ix['sql'] !== null && SqliteCreateTableParser::mentions((string) $ix['sql'], $column))) {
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
        $constraints = array_column($parsed['constraints'], 'text');
        foreach ($parsed['columns'] as $c) {
            if (strcasecmp($c['name'], $column) !== 0) {
                array_push($constraints, ...$c['checks']);
            }
        }
        foreach ($constraints as $constraint) {
            if (SqliteCreateTableParser::mentions($constraint, $column)) {
                return false;
            }
        }
        foreach ($info['columns'] as $c) {
            if ($c['generated'] !== null && SqliteCreateTableParser::mentions($c['generated'], $column)) {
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
            && self::isStored($def);
        return !self::hasPosition($def)
            && empty($def['auto_increment'])
            && $kind !== 'expression'
            && (!empty($def['nullable']) || $kind === 'value')
            && !$isStored;
    }

    /**
     * CREATE TABLE statement.
     * @param array<int,array> $cols ColumnDefinition
     * @param array{foreign_keys?:array<int,array>,without_rowid?:bool,strict?:bool} $parts
     */
    private function createTableSql(string $name, array $cols, array $pk, array $parts): string
    {
        $withoutRowid = !empty($parts['without_rowid']);
        $lines = [];
        $inline = false;
        foreach ($cols as $def) {
            $isAi = $this->isAutoincPk($def, $pk) && !$withoutRowid;
            if ($isAi) {
                $inline = true;
            }
            $lines[] = '  ' . $this->columnSql($def, $isAi);
        }
        if ($pk && !$inline) {
            $lines[] = '  PRIMARY KEY (' . $this->db->columnList($pk) . ')';
        }
        foreach ($parts['foreign_keys'] ?? [] as $fk) {
            $lines[] = '  ' . $this->fkSql($fk);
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

    /** Column SQL. $inlinePkAutoinc adds "PRIMARY KEY AUTOINCREMENT". */
    public function columnSql(array $col, bool $inlinePkAutoinc = false): string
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
        return $generated === '' ? $sql : $sql . ' ' . $this->generatedSql($col);
    }

    /** "GENERATED ALWAYS AS (…) STORED|VIRTUAL", empty for a normal column. */
    private function generatedSql(array $col): string
    {
        $expression = trim((string) ($col['generated'] ?? ''));
        if ($expression === '') {
            return '';
        }
        if (!$this->db->versionAtLeast('3.31.0')) {
            throw $this->db->needsVersion('Generated columns', 'SQLite 3.31');
        }
        return 'GENERATED ALWAYS AS (' . $expression . ') ' . (self::isStored($col) ? 'STORED' : 'VIRTUAL');
    }

    private static function isStored(array $col): bool
    {
        return !empty($col['stored']) || stripos((string) ($col['extra'] ?? ''), 'STORED') !== false;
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

    public function fkSql(array $fk): string
    {
        $ref = $this->db->quoteIdentifier((string) ($fk['ref_table'] ?? ''));
        return $this->renderForeignKeyBody($fk, $ref) . (empty($fk['deferrable']) ? '' : ' DEFERRABLE INITIALLY DEFERRED');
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
