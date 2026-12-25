<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;

/** CREATE TABLE / ALTER TABLE statements for SQL Server, and the definitions of existing objects. */
final class SqlSrvTableDdl extends AbstractTableDdl
{
    private SqlSrvDriver $sqlSrv;
    private SqlSrvCatalog $catalog;

    public function __construct(SqlSrvDriver $db, SqlSrvCatalog $catalog)
    {
        parent::__construct($db);
        $this->sqlSrv = $db;
        $this->catalog = $catalog;
    }

    public function buildCreateTable(array $definition): array
    {
        $name = (string) ($definition['name'] ?? '');
        if ($name === '' || empty($definition['columns'])) {
            throw new ApiException('Table name and at least one column are required', 'bad_request', 400);
        }
        $qt = $this->db->quoteTable($name);
        $parts = [];
        $after = [];
        foreach ((array) $definition['columns'] as $col) {
            $parts[] = '    ' . $this->columnSql($col);
            if (isset($col['comment']) && $col['comment'] !== null && $col['comment'] !== '') {
                $after[] = $this->extendedPropertySql('add', (string) $col['comment'], $name, (string) $col['name']);
            }
        }
        $pk = (array) ($definition['primary_key'] ?? []);
        if ($pk) {
            $parts[] = '    CONSTRAINT ' . $this->db->quoteIdentifier('PK_' . $name) . ' PRIMARY KEY (' . $this->db->columnList($pk) . ')';
        }
        foreach ((array) ($definition['foreign_keys'] ?? []) as $fk) {
            $parts[] = '    ' . $this->foreignKeySql($fk);
        }
        $out = ['CREATE TABLE ' . $qt . " (\n" . implode(",\n", $parts) . "\n)"];
        foreach ((array) ($definition['indexes'] ?? []) as $idx) {
            $out[] = $this->createIndexSql($name, $idx);
        }
        $opts = (array) ($definition['options'] ?? []);
        if (!empty($opts['comment'])) {
            $out[] = $this->extendedPropertySql('add', (string) $opts['comment'], $name, null);
        }
        return array_merge($out, $after);
    }

    public function buildAlterTable(string $table, array $spec): array
    {
        $alter = 'ALTER TABLE ' . $this->db->quoteTable($table) . ' ';
        $oid = $this->catalog->objectId($table);
        $current = array_column($this->catalog->rawColumns($oid), null, 'name');
        $indexes = $this->catalog->rawIndexes($oid);

        $out = [];
        foreach ((array) ($spec['drop_fk'] ?? []) as $n) {
            $out[] = $alter . 'DROP CONSTRAINT ' . $this->db->quoteIdentifier((string) $n);
        }
        foreach ((array) ($spec['drop_index'] ?? []) as $n) {
            $out[] = $this->dropIndexSql($table, (string) $n, $indexes);
        }
        foreach ((array) ($spec['drop'] ?? []) as $c) {
            $c = (string) $c;
            if (isset($current[$c]['default_name'])) {
                $out[] = $alter . 'DROP CONSTRAINT ' . $this->db->quoteIdentifier((string) $current[$c]['default_name']);
            }
            $out[] = $alter . 'DROP COLUMN ' . $this->db->quoteIdentifier($c);
        }
        foreach ((array) ($spec['modify'] ?? []) as $m) {
            $old = (string) ($m['column'] ?? '');
            if (!isset($current[$old])) {
                throw $this->db->notFound('Column "' . $old . '"');
            }
            $out = array_merge($out, $this->modifyColumn($table, $current[$old], (array) ($m['definition'] ?? [])));
        }
        foreach ((array) ($spec['add'] ?? []) as $col) {
            $out[] = $alter . 'ADD ' . $this->columnSql($col);
            if (isset($col['comment']) && $col['comment'] !== '') {
                $out[] = $this->extendedPropertySql('add', (string) $col['comment'], $table, (string) $col['name']);
            }
        }
        foreach ((array) ($spec['add_index'] ?? []) as $idx) {
            if (!empty($idx['primary'])) {
                $name = !empty($idx['name']) && $idx['name'] !== 'PRIMARY' ? (string) $idx['name'] : 'PK_' . $table;
                $out[] = $alter . 'ADD CONSTRAINT ' . $this->db->quoteIdentifier($name) . ' PRIMARY KEY (' . $this->db->columnList((array) $idx['columns']) . ')';
            } else {
                $out[] = $this->createIndexSql($table, $idx);
            }
        }
        foreach ((array) ($spec['add_fk'] ?? []) as $fk) {
            $out[] = $alter . 'ADD ' . $this->foreignKeySql($fk);
        }
        $opts = (array) ($spec['options'] ?? []);
        if (array_key_exists('comment', $opts)) {
            $out = array_merge($out, $this->changeComment($this->tableComment($oid), $opts['comment'], $table, null));
        }
        if (isset($opts['auto_increment']) && $opts['auto_increment'] !== '') {
            $out[] = 'DBCC CHECKIDENT (' . $this->sqlSrv->nLiteral($this->db->quoteTable($table)) . ', RESEED, '
                . $this->reseedValue($oid, (int) $opts['auto_increment']) . ')';
        }
        $this->db->forgetTableInfo();
        return $out;
    }

    /** RESEED sets the last used value, but the next one in a table that had no row since its creation or TRUNCATE. */
    private function reseedValue(int $oid, int $next): int
    {
        $identity = $this->db->fetchOne(
            'SELECT CAST(last_value AS bigint) AS last_value, CAST(increment_value AS bigint) AS incr FROM sys.identity_columns WHERE object_id = ?',
            [$oid],
        );
        return $identity === null || $identity['last_value'] === null ? $next : $next - (int) $identity['incr'];
    }

    /** Constraints (primary key, unique) are dropped as such; the name "PRIMARY" stands for the primary key. */
    private function dropIndexSql(string $table, string $name, array $indexes): string
    {
        $isConstraint = false;
        foreach ($indexes as $i) {
            if ($name === 'PRIMARY' && $i['is_primary_key']) {
                $name = (string) $i['name'];
            }
            if ($i['name'] === $name && ($i['is_primary_key'] || $i['is_unique_constraint'])) {
                $isConstraint = true;
            }
        }
        $qt = $this->db->quoteTable($table);
        return $isConstraint
            ? 'ALTER TABLE ' . $qt . ' DROP CONSTRAINT ' . $this->db->quoteIdentifier($name)
            : 'DROP INDEX ' . $this->db->quoteIdentifier($name) . ' ON ' . $qt;
    }

    /**
     * Statements turning the column $cur (SqlSrvCatalog::rawColumns() row) into $def (ColumnDefinition), the rename last.
     * @return string[]
     */
    private function modifyColumn(string $table, array $cur, array $def): array
    {
        if ((bool) $cur['is_identity'] !== !empty($def['auto_increment'])) {
            throw new ApiException('SQL Server cannot add or remove IDENTITY on an existing column; recreate the column instead', 'bad_request', 400);
        }
        $old = (string) $cur['name'];
        $newName = isset($def['name']) && $def['name'] !== '' ? (string) $def['name'] : $old;
        if ($cur['is_computed'] || trim((string) ($def['generated'] ?? '')) !== '') {
            return $this->modifyComputedColumn($table, $cur, ['name' => $newName] + $def);
        }
        $out = $this->changeTypeAndDefault($table, $cur, ['name' => $old] + $def);
        if (array_key_exists('comment', $def)) {
            $out = array_merge($out, $this->changeComment($cur['comment'], $def['comment'], $table, $old));
        }
        if ($newName !== $old) {
            $column = $this->db->quoteTable($table) . '.' . $this->db->quoteIdentifier($old);
            $out[] = 'EXEC sp_rename ' . $this->sqlSrv->nLiteral($column) . ', ' . $this->sqlSrv->nLiteral($newName) . ", N'COLUMN'";
        }
        return $out;
    }

    /**
     * ALTER COLUMN and default constraint changes, as far as needed: a primary key or index blocks even
     * an ALTER COLUMN that changes little, a default constraint blocks a change of the type.
     * @return string[]
     */
    private function changeTypeAndDefault(string $table, array $cur, array $def): array
    {
        $alter = 'ALTER TABLE ' . $this->db->quoteTable($table) . ' ';
        $column = $this->db->quoteIdentifier((string) $cur['name']);
        $def += ['collation' => $cur['collation_name'] !== $cur['db_collation'] ? $cur['collation_name'] : null];
        $typeChanges = $this->typeKey($def, $cur) !== $this->currentTypeKey($cur);
        $nullable = $this->isNullable($def);

        $default = empty($def['auto_increment']) ? $this->defaultSql($def) : null;
        $currentDefault = $cur['default_def'] !== null ? SqlSrvCatalog::stripParens((string) $cur['default_def']) : null;
        $defaultChanges = self::withoutNationalPrefix($default) !== self::withoutNationalPrefix($currentDefault);
        $name = (string) ($cur['default_name'] ?? mb_substr('DF_' . $table . '_' . $cur['name'], 0, 128, 'UTF-8'));

        $out = [];
        if ($cur['default_name'] !== null && ($typeChanges || $defaultChanges)) {
            $out[] = $alter . 'DROP CONSTRAINT ' . $this->db->quoteIdentifier($name);
        }
        if ($typeChanges || $nullable !== (bool) $cur['is_nullable']) {
            $out[] = $alter . 'ALTER COLUMN ' . $column . ' ' . $this->typeSql($def) . $this->collationSql($def) . ($nullable ? ' NULL' : ' NOT NULL');
        }
        if ($default !== null && ($typeChanges || $defaultChanges)) {
            $out[] = $alter . 'ADD CONSTRAINT ' . $this->db->quoteIdentifier($name)
                . ' DEFAULT ' . ($defaultChanges ? $default : $currentDefault) . ' FOR ' . $column;
        }
        return self::inTransaction($out);
    }

    /**
     * SQL Server can neither alter nor rename a computed column: it is dropped and added again (at the end of the table).
     * @return string[]
     */
    private function modifyComputedColumn(string $table, array $cur, array $def): array
    {
        $expression = trim((string) ($def['generated'] ?? ''));
        if (!$cur['is_computed'] || $expression === '') {
            throw new ApiException('SQL Server cannot turn a column into a computed one or back; recreate the column instead', 'bad_request', 400);
        }
        $old = (string) $cur['name'];
        $new = (string) $def['name'];
        $comment = array_key_exists('comment', $def) ? $def['comment'] : $cur['comment'];
        if ($new === $old && SqlSrvCatalog::stripParens($expression) === SqlSrvCatalog::stripParens((string) $cur['computed_def'])) {
            return $this->changeComment($cur['comment'], $comment, $table, $old);
        }
        $alter = 'ALTER TABLE ' . $this->db->quoteTable($table) . ' ';
        return self::inTransaction(array_merge(
            [
                $alter . 'DROP COLUMN ' . $this->db->quoteIdentifier($old),
                $alter . 'ADD ' . $this->existingColumnSql(['name' => $new, 'computed_def' => '(' . $expression . ')'] + $cur),
            ],
            $this->changeComment(null, $comment, $table, $new),
        ));
    }

    /** Statements that must not stop halfway: the connection closes after an error, which rolls them back. @return string[] */
    private static function inTransaction(array $statements): array
    {
        return count($statements) > 1 ? array_merge(['BEGIN TRANSACTION'], $statements, ['COMMIT TRANSACTION']) : $statements;
    }

    /** Comparable type, length and collation of a ColumnDefinition. */
    private function typeKey(array $def, array $cur): string
    {
        $collation = $cur['collation_name'] === null ? '' : (string) ($def['collation'] ?: $cur['db_collation']);
        return strtolower($this->typeSql($def) . ' ' . $collation);
    }

    /** typeKey() of a SqlSrvCatalog::rawColumns() row. */
    private function currentTypeKey(array $cur): string
    {
        $length = SqlSrvCatalog::lengthOf((string) $cur['type'], (int) $cur['max_length'], (int) $cur['precision'], (int) $cur['scale']);
        return strtolower($cur['type'] . ($length !== null ? '(' . $length . ')' : '') . ' ' . $cur['collation_name']);
    }

    /** N'x' and 'x' are the same default. */
    private static function withoutNationalPrefix(?string $default): ?string
    {
        return $default === null ? null : (string) preg_replace("/^N(?=')/", '', $default);
    }

    private function foreignKeySql(array $fk): string
    {
        $fk['ref_schema'] = !empty($fk['ref_schema']) ? $fk['ref_schema'] : $this->sqlSrv->schemaName();
        return (!empty($fk['name']) ? 'CONSTRAINT ' . $this->db->quoteIdentifier((string) $fk['name']) . ' ' : '')
            . $this->renderForeignKeyBody($fk);
    }

    private function createIndexSql(string $table, array $idx): string
    {
        $columns = (array) ($idx['columns'] ?? []);
        $unique = !empty($idx['unique']);
        $name = !empty($idx['name']) ? (string) $idx['name']
            : mb_substr(($unique ? 'UQ_' : 'IX_') . $table . '_' . implode('_', $columns), 0, 128, 'UTF-8');
        return 'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX ' . $this->db->quoteIdentifier($name)
            . ' ON ' . $this->db->quoteTable($table) . ' (' . $this->db->columnList($columns) . ')';
    }

    private function tableComment(int $oid): ?string
    {
        return $this->db->fetchValue(
            "SELECT CAST(value AS nvarchar(max)) FROM sys.extended_properties WHERE class = 1 AND major_id = ? AND minor_id = 0 AND name = 'MS_Description'",
            [$oid],
        );
    }

    /**
     * Statement that changes the comment of a table or column, if it differs; null and '' mean no comment.
     * @param mixed $new
     * @return string[]
     */
    private function changeComment(?string $current, $new, string $table, ?string $column): array
    {
        $new = $new === null || $new === '' ? null : (string) $new;
        if ($new === $current) {
            return [];
        }
        $verb = $new === null ? 'drop' : ($current === null ? 'add' : 'update');
        return [$this->extendedPropertySql($verb, $new, $table, $column)];
    }

    public function createStatement(string $name, string $type = 'table'): string
    {
        $type = strtolower($type);
        if ($type === 'event') {
            throw $this->db->unsupported('Events');
        }
        $oid = $this->catalog->objectId($name);
        $objType = trim((string) $this->db->fetchValue('SELECT type FROM sys.objects WHERE object_id = ?', [$oid]));
        if ($objType !== 'U') {
            $def = $this->db->fetchValue('SELECT OBJECT_DEFINITION(?)', [$oid]);
            if ($def === null) {
                throw new ApiException('Definition is not available (encrypted object or missing VIEW DEFINITION permission)', 'bad_request', 400);
            }
            return rtrim((string) $def) . "\n";
        }
        return $this->tableDdl($name, $oid);
    }

    private function tableDdl(string $table, int $oid): string
    {
        $qt = $this->db->quoteTable($table);
        $lines = [];
        $comments = [];
        foreach ($this->catalog->rawColumns($oid) as $c) {
            $lines[] = '    ' . $this->existingColumnSql($c);
            if ($c['comment'] !== null) {
                $comments[] = $this->extendedPropertySql('add', (string) $c['comment'], $table, (string) $c['name']);
            }
        }
        $indexSql = [];
        foreach ($this->catalog->rawIndexes($oid) as $i) {
            $keys = implode(', ', array_map(function (array $k): string {
                return $this->db->quoteIdentifier($k['name']) . ($k['desc'] ? ' DESC' : '');
            }, $i['keys']));
            if ($i['is_primary_key'] || $i['is_unique_constraint']) {
                $lines[] = '    CONSTRAINT ' . $this->db->quoteIdentifier((string) $i['name'])
                    . ($i['is_primary_key'] ? ' PRIMARY KEY ' : ' UNIQUE ') . $i['type_desc'] . ' (' . $keys . ')';
            } elseif ($i['type_desc'] !== 'HEAP' && $keys !== '') {
                $indexSql[] = 'CREATE ' . ($i['is_unique'] ? 'UNIQUE ' : '') . $i['type_desc'] . ' INDEX ' . $this->db->quoteIdentifier((string) $i['name'])
                    . ' ON ' . $qt . ' (' . $keys . ')'
                    . ($i['include'] ? ' INCLUDE (' . $this->db->columnList(array_column($i['include'], 'name')) . ')' : '')
                    . ($i['filter_definition'] !== null ? ' WHERE ' . $i['filter_definition'] : '') . ';';
            }
        }
        foreach ($this->db->fetchAll('SELECT name, definition FROM sys.check_constraints WHERE parent_object_id = ? ORDER BY name', [$oid]) as $ck) {
            $lines[] = '    CONSTRAINT ' . $this->db->quoteIdentifier((string) $ck['name']) . ' CHECK ' . $ck['definition'];
        }
        foreach ($this->catalog->rawForeignKeys($oid, false) as $fk) {
            $ref = $this->db->quoteIdentifier((string) $fk['ref_schema']) . '.' . $this->db->quoteIdentifier((string) $fk['ref_table']);
            $lines[] = '    CONSTRAINT ' . $this->db->quoteIdentifier((string) $fk['name']) . ' ' . $this->renderForeignKeyBody($fk, $ref);
        }
        $out = ['CREATE TABLE ' . $qt . " (\n" . implode(",\n", $lines) . "\n);"];
        $out = array_merge($out, $indexSql);
        $tableComment = $this->tableComment($oid);
        if ($tableComment !== null) {
            $out[] = $this->extendedPropertySql('add', $tableComment, $table, null) . ';';
        }
        foreach ($comments as $c) {
            $out[] = $c . ';';
        }
        foreach ($this->catalog->triggerRows($oid) as $t) {
            $out[] = "GO\n" . rtrim((string) $t['statement']) . "\nGO";
        }
        return implode("\n", $out);
    }

    /** Column of CREATE TABLE from a SqlSrvCatalog::rawColumns() row. */
    private function existingColumnSql(array $c): string
    {
        $qc = $this->db->quoteIdentifier((string) $c['name']);
        if ($c['is_computed']) {
            return $qc . ' AS ' . $c['computed_def'] . ($c['is_persisted'] ? ' PERSISTED' : '');
        }
        $len = SqlSrvCatalog::lengthOf((string) $c['type'], (int) $c['max_length'], (int) $c['precision'], (int) $c['scale']);
        $sql = $qc . ' ' . $this->db->quoteIdentifier((string) $c['type']) . ($len !== null ? '(' . $len . ')' : '');
        if ($c['collation_name'] !== null && $c['collation_name'] !== $c['db_collation']) {
            $sql .= ' COLLATE ' . $c['collation_name'];
        }
        if ($c['is_identity']) {
            $sql .= ' IDENTITY(' . $c['seed'] . ',' . $c['incr'] . ')';
        }
        $sql .= $c['is_nullable'] ? ' NULL' : ' NOT NULL';
        if ($c['default_def'] !== null) {
            $sql .= ' CONSTRAINT ' . $this->db->quoteIdentifier((string) $c['default_name']) . ' DEFAULT ' . $c['default_def'];
        }
        return $sql;
    }

    /** sp_add/update/dropextendedproperty call for MS_Description on a table or column. */
    private function extendedPropertySql(string $verb, ?string $value, string $table, ?string $column): string
    {
        $sql = 'EXEC sys.sp_' . $verb . "extendedproperty @name = N'MS_Description', ";
        if ($verb !== 'drop') {
            $sql .= '@value = ' . $this->sqlSrv->nLiteral((string) $value) . ', ';
        }
        $sql .= "@level0type = N'SCHEMA', @level0name = " . $this->sqlSrv->nLiteral($this->sqlSrv->schemaName())
            . ", @level1type = N'TABLE', @level1name = " . $this->sqlSrv->nLiteral($table);
        if ($column !== null) {
            $sql .= ", @level2type = N'COLUMN', @level2name = " . $this->sqlSrv->nLiteral($column);
        }
        return $sql;
    }

    private function typeSql(array $col): string
    {
        $type = trim((string) ($col['type'] ?? ''));
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*( [A-Za-z]+)?$/', $type)) {
            throw new ApiException('Invalid column type: ' . $type, 'bad_request', 400);
        }
        $len = isset($col['length']) && $col['length'] !== null ? trim((string) $col['length']) : '';
        if ($len === '') {
            return $type;
        }
        if (!preg_match('/^(\d+(\s*,\s*\d+)?|max)$/i', $len)) {
            throw new ApiException('Invalid length for column ' . ($col['name'] ?? '') . ': ' . $len, 'bad_request', 400);
        }
        return $type . '(' . preg_replace('/\s+/', '', strtolower($len) === 'max' ? 'max' : $len) . ')';
    }

    private function defaultSql(array $col): ?string
    {
        switch ((string) ($col['default_kind'] ?? 'none')) {
            case 'null':
                return 'NULL';
            case 'value':
                $v = (string) ($col['default'] ?? '');
                return preg_match('/^-?\d+(\.\d+)?$/', $v) && $this->db->isNumericType((string) ($col['type'] ?? '')) ? $v : $this->sqlSrv->nLiteral($v);
            case 'expression':
                $e = trim((string) ($col['default'] ?? ''));
                return $e === '' ? null : $e;
        }
        return null;
    }

    private function columnSql(array $col): string
    {
        $name = $this->db->quoteIdentifier((string) ($col['name'] ?? ''));
        $expression = trim((string) ($col['generated'] ?? ''));
        if ($expression !== '') {
            return $name . ' AS (' . $expression . ')' . (preg_match('/\)\s*PERSISTED$/i', (string) ($col['extra'] ?? '')) ? ' PERSISTED' : '');
        }
        $sql = $name . ' ' . $this->typeSql($col) . $this->collationSql($col)
            . (!empty($col['auto_increment']) ? ' IDENTITY(1,1)' : '')
            . ($this->isNullable($col) ? ' NULL' : ' NOT NULL');
        $default = empty($col['auto_increment']) ? $this->defaultSql($col) : null;
        return $sql . ($default !== null ? ' DEFAULT ' . $default : '');
    }

    private function collationSql(array $col): string
    {
        return !empty($col['collation']) ? ' COLLATE ' . $this->db->assertWord((string) $col['collation'], 'collation') : '';
    }

    private function isNullable(array $col): bool
    {
        return (!array_key_exists('nullable', $col) || !empty($col['nullable'])) && empty($col['auto_increment']);
    }
}
