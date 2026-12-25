<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;

/** CREATE TABLE / ALTER TABLE statements for PostgreSQL. */
final class PgSqlTableDdl
{
    private PgSqlDriver $db;
    private PgSqlCatalog $catalog;

    public function __construct(PgSqlDriver $db, PgSqlCatalog $catalog)
    {
        $this->db = $db;
        $this->catalog = $catalog;
    }

    public function buildCreateTable(array $definition): array
    {
        $name = (string) ($definition['name'] ?? '');
        if ($name === '') {
            throw ApiException::badRequest('Table name is required');
        }
        $columns = (array) ($definition['columns'] ?? []);
        if (!$columns) {
            throw ApiException::badRequest('A table needs at least one column');
        }
        $qt = $this->db->quoteTable($name);
        $parts = [];
        $comments = [];
        foreach ($columns as $col) {
            $parts[] = '    ' . $this->columnSql($col);
            if (isset($col['comment']) && $col['comment'] !== null && $col['comment'] !== '') {
                $comments[] = $this->columnComment($qt, (string) $col['name'], (string) $col['comment']);
            }
        }
        $pk = (array) ($definition['primary_key'] ?? []);
        if ($pk) {
            $parts[] = '    PRIMARY KEY (' . $this->columnList($pk) . ')';
        }
        foreach ((array) ($definition['foreign_keys'] ?? []) as $fk) {
            $parts[] = '    ' . $this->fkSql($fk);
        }
        $out = ['CREATE TABLE ' . $qt . " (\n" . implode(",\n", $parts) . "\n)"];
        foreach ((array) ($definition['indexes'] ?? []) as $idx) {
            $out[] = $this->indexSql($qt, $idx);
        }
        $opts = (array) ($definition['options'] ?? []);
        if (isset($opts['comment']) && $opts['comment'] !== null && $opts['comment'] !== '') {
            $out[] = 'COMMENT ON TABLE ' . $qt . ' IS ' . $this->db->quoteLiteral((string) $opts['comment']);
        }
        return array_merge($out, $comments);
    }

    public function buildAlterTable(string $table, array $spec): array
    {
        $qt = $this->db->quoteTable($table);
        $alter = 'ALTER TABLE ' . $qt . ' ';
        $opts = (array) ($spec['options'] ?? []);
        $setAutoIncrement = isset($opts['auto_increment']) && $opts['auto_increment'] !== '';
        $info = !empty($spec['modify']) || !empty($spec['drop_index']) || $setAutoIncrement
            ? $this->db->tableInfo($table) : ['columns' => [], 'indexes' => []];
        $current = array_column($info['columns'], null, 'name');

        $out = [];
        foreach ((array) ($spec['drop_fk'] ?? []) as $name) {
            $out[] = $alter . 'DROP CONSTRAINT ' . $this->db->quoteIdentifier((string) $name);
        }
        foreach ((array) ($spec['drop_index'] ?? []) as $name) {
            $out[] = $this->dropIndexSql($table, (string) $name, $info['indexes']);
        }
        foreach ((array) ($spec['drop'] ?? []) as $col) {
            $out[] = $alter . 'DROP COLUMN ' . $this->db->quoteIdentifier((string) $col);
        }
        foreach ((array) ($spec['modify'] ?? []) as $m) {
            $old = (string) ($m['column'] ?? '');
            if (!isset($current[$old])) {
                throw ApiException::notFound('Column "' . $old . '" not found');
            }
            $out = array_merge($out, $this->modifyColumn($qt, $current[$old], (array) ($m['definition'] ?? [])));
        }
        foreach ((array) ($spec['add'] ?? []) as $col) {
            $out[] = $alter . 'ADD COLUMN ' . $this->columnSql($col);
            if (isset($col['comment']) && $col['comment'] !== '') {
                $out[] = $this->columnComment($qt, (string) $col['name'], (string) $col['comment']);
            }
        }
        foreach ((array) ($spec['add_index'] ?? []) as $idx) {
            if (!empty($idx['primary'])) {
                $s = $alter . 'ADD ';
                if (!empty($idx['name']) && $idx['name'] !== 'PRIMARY') {
                    $s .= 'CONSTRAINT ' . $this->db->quoteIdentifier((string) $idx['name']) . ' ';
                }
                $out[] = $s . 'PRIMARY KEY (' . $this->columnList((array) ($idx['columns'] ?? [])) . ')' . $this->deferrableSql($idx);
            } else {
                $out[] = $this->indexSql($qt, $idx);
            }
        }
        foreach ((array) ($spec['add_fk'] ?? []) as $fk) {
            $out[] = $alter . 'ADD ' . $this->fkSql($fk);
        }
        if (array_key_exists('comment', $opts)) {
            $c = $opts['comment'];
            $out[] = 'COMMENT ON TABLE ' . $qt . ' IS ' . ($c === null || $c === '' ? 'NULL' : $this->db->quoteLiteral((string) $c));
        }
        if ($setAutoIncrement) {
            $out[] = $this->restartAutoIncrement($qt, $info['columns'], (int) $opts['auto_increment']);
        }
        return $out;
    }

    /** Constraints (primary key, unique) are dropped as such; the name "PRIMARY" stands for the primary key. */
    private function dropIndexSql(string $table, string $name, array $indexes): string
    {
        $isConstraint = $this->db->fetchValue(
            'SELECT 1 FROM pg_constraint WHERE conrelid = ? AND conname = ?',
            [$this->catalog->relation($table)['oid'], $name],
        );
        if ($name === 'PRIMARY' && !$isConstraint) {
            foreach ($indexes as $ix) {
                if ($ix['primary']) {
                    $name = $ix['name'];
                    $isConstraint = true;
                }
            }
        }
        return $isConstraint
            ? 'ALTER TABLE ' . $this->db->quoteTable($table) . ' DROP CONSTRAINT ' . $this->db->quoteIdentifier($name)
            : 'DROP INDEX ' . $this->db->quoteIdentifier($this->db->schemaName()) . '.' . $this->db->quoteIdentifier($name);
    }

    /**
     * Statements turning the column $cur (TableInfo) into $def (ColumnDefinition), the rename last.
     * @return string[]
     */
    private function modifyColumn(string $qt, array $cur, array $def): array
    {
        $old = (string) $cur['name'];
        $qc = $this->db->quoteIdentifier($old);
        $alterColumn = 'ALTER TABLE ' . $qt . ' ALTER COLUMN ' . $qc . ' ';
        $out = [];
        if ($this->isSerialType((string) ($def['type'] ?? ''))) {
            $def['auto_increment'] = true;
        }

        // as reported, for types typeSql() cannot write: geometry(Point,4326)
        $isSameType = strcasecmp(trim((string) ($def['type'] ?? '')), (string) $cur['type']) === 0 && trim((string) ($def['length'] ?? '')) === (string) $cur['length'];
        $newType = $isSameType ? (string) $cur['full_type'] : $this->typeSql($def, true);
        $isSerial = $cur['auto_increment'] && !self::isIdentity($cur);
        $sequence = self::sequenceOf($cur);
        $collation = isset($def['collation']) && $def['collation'] !== '' ? (string) $def['collation'] : null;
        if (strtolower(preg_replace('/\s+/', ' ', $newType)) !== strtolower((string) $cur['full_type']) || $collation !== $cur['collation']) {
            // the default may not be castable to the new type (1 -> boolean): set again below
            if (in_array($cur['default_kind'], ['value', 'expression'], true) && !$cur['auto_increment']) {
                $out[] = $alterColumn . 'DROP DEFAULT';
                $cur = ['default_kind' => 'none', 'default' => null] + $cur;
            }
            $out[] = $alterColumn . 'TYPE ' . $newType . ($collation !== null ? ' COLLATE ' . $this->db->quoteIdentifier($collation) : '')
                . ' USING ' . $qc . '::' . $newType;
            // PostgreSQL adapts the sequence of an identity column, but not that of a serial
            if ($isSerial && !empty($def['auto_increment']) && $sequence !== null && in_array(strtolower($newType), ['smallint', 'int2', 'integer', 'int', 'int4', 'bigint', 'int8'], true)) {
                $out[] = 'ALTER SEQUENCE ' . $sequence . ' AS ' . $newType;
            }
        }

        if (!empty($def['auto_increment'])) {
            $kind = self::identityKind($def);
            if (!$cur['auto_increment'] || ($isSerial && $kind === 'ALWAYS')) {
                $out = array_merge($out, $isSerial ? $this->dropSerial($alterColumn, $cur) : [], $this->addIdentity($qt, $cur, $kind));
            } elseif ($cur['nullable']) {
                $out[] = $alterColumn . 'SET NOT NULL';
            }
            if (!$isSerial && $cur['auto_increment'] && isset($def['extra']) && $kind !== self::identityKind($cur)) {
                $out[] = $alterColumn . 'SET GENERATED ' . $kind;
            }
        } else {
            if ($isSerial) {
                $keepsSequence = stripos((string) ($def['default'] ?? ''), 'nextval(') !== false;
                $out = array_merge($out, $keepsSequence ? [$alterColumn . 'DROP DEFAULT'] : $this->dropSerial($alterColumn, $cur));
            } elseif ($cur['auto_increment']) {
                $out[] = $alterColumn . 'DROP IDENTITY IF EXISTS';
            }
            $nullable = !array_key_exists('nullable', $def) || !empty($def['nullable']);
            if ($nullable !== $cur['nullable']) {
                $out[] = $alterColumn . ($nullable ? 'DROP NOT NULL' : 'SET NOT NULL');
            }
            if ($cur['generated'] === null) {
                $newDefault = $this->defaultSql($def);
                if ($newDefault === null && $cur['default_kind'] !== 'none' && !$isSerial) {
                    $out[] = $alterColumn . 'DROP DEFAULT';
                } elseif ($newDefault !== null && (($def['default_kind'] ?? 'none') !== $cur['default_kind'] || $newDefault !== $this->currentDefaultSql($cur))) {
                    $out[] = $alterColumn . 'SET DEFAULT ' . $newDefault;
                }
            }
        }

        $newName = isset($def['name']) && $def['name'] !== '' ? (string) $def['name'] : $old;
        if ($newName !== $old) {
            $out[] = 'ALTER TABLE ' . $qt . ' RENAME COLUMN ' . $qc . ' TO ' . $this->db->quoteIdentifier($newName);
        }
        if (array_key_exists('comment', $def)) {
            $newComment = $def['comment'] === null || $def['comment'] === '' ? null : (string) $def['comment'];
            if ($newComment !== $cur['comment']) {
                $out[] = $this->columnComment($qt, $newName, $newComment);
            }
        }
        return $out;
    }

    /** Make a plain column an identity column that continues after its largest value. @return string[] */
    private function addIdentity(string $qt, array $cur, string $kind): array
    {
        $qc = $this->db->quoteIdentifier((string) $cur['name']);
        $alterColumn = 'ALTER TABLE ' . $qt . ' ALTER COLUMN ' . $qc . ' ';
        $out = [];
        if ($cur['default_kind'] !== 'none') {
            $out[] = $alterColumn . 'DROP DEFAULT';
        }
        if ($cur['nullable']) {
            $out[] = $alterColumn . 'SET NOT NULL';
        }
        $out[] = $alterColumn . 'ADD GENERATED ' . $kind . ' AS IDENTITY';
        $out[] = 'SELECT setval(pg_get_serial_sequence(' . $this->db->quoteLiteral($qt) . ', ' . $this->db->quoteLiteral((string) $cur['name'])
            . '), COALESCE(MAX(' . $qc . '), 0) + 1, false) FROM ' . $qt;
        return $out;
    }

    /** The sequence goes too, or pg_get_serial_sequence() would still find it. @return string[] */
    private function dropSerial(string $alterColumn, array $cur): array
    {
        $sequence = self::sequenceOf($cur);
        return array_merge([$alterColumn . 'DROP DEFAULT'], $sequence !== null ? ['DROP SEQUENCE ' . $sequence] : []);
    }

    /** Quoted name of the sequence in the default of a serial column. */
    private static function sequenceOf(array $cur): ?string
    {
        return preg_match("/nextval\\('((?:[^']|'')+)'/", (string) $cur['extra'], $m) ? str_replace("''", "'", $m[1]) : null;
    }

    /** ALWAYS or BY DEFAULT. */
    private static function identityKind(array $column): string
    {
        return stripos((string) ($column['extra'] ?? ''), 'GENERATED ALWAYS AS IDENTITY') !== false ? 'ALWAYS' : 'BY DEFAULT';
    }

    /** Whether an auto-increment column is an identity column (otherwise it is a serial). */
    private static function isIdentity(array $column): bool
    {
        return strpos((string) $column['extra'], 'IDENTITY') !== false;
    }

    private function currentDefaultSql(array $cur): ?string
    {
        switch ($cur['default_kind']) {
            case 'value':
                return $this->db->quoteLiteral((string) $cur['default']);
            case 'null':
                return 'NULL';
            default:
                return $cur['default'];
        }
    }

    private function columnComment(string $qt, string $column, ?string $comment): string
    {
        return 'COMMENT ON COLUMN ' . $qt . '.' . $this->db->quoteIdentifier($column) . ' IS '
            . ($comment === null ? 'NULL' : $this->db->quoteLiteral($comment));
    }

    private function restartAutoIncrement(string $qt, array $columns, int $next): string
    {
        foreach ($columns as $c) {
            if (!$c['auto_increment']) {
                continue;
            }
            if (self::isIdentity($c)) {
                return 'ALTER TABLE ' . $qt . ' ALTER COLUMN ' . $this->db->quoteIdentifier($c['name']) . ' RESTART WITH ' . $next;
            }
            return 'SELECT setval(pg_get_serial_sequence(' . $this->db->quoteLiteral($qt) . ', '
                . $this->db->quoteLiteral($c['name']) . '), ' . $next . ', false)';
        }
        throw ApiException::badRequest('Table has no identity/serial column');
    }

    /** Validated type expression for a ColumnDefinition (type names cannot be bound). */
    private function typeSql(array $col, bool $forAlter = false): string
    {
        $type = trim((string) ($col['type'] ?? ''));
        $length = isset($col['length']) && $col['length'] !== null ? trim((string) $col['length']) : '';
        if ($type === '' || !preg_match('/^[A-Za-z_"][A-Za-z0-9_ ."$]*(\(\s*\d+(\s*,\s*-?\d+)?\s*\))?([A-Za-z ]*)(\[\d*\])*$/', $type)
            || substr_count($type, '"') % 2 !== 0) {
            throw ApiException::badRequest('Invalid column type: ' . $type);
        }
        if ($length !== '' && !preg_match('/^\d+(\s*,\s*-?\d+)?$/', $length)) {
            throw ApiException::badRequest('Invalid length for column ' . ($col['name'] ?? '') . ': ' . $length);
        }
        $lower = strtolower(preg_replace('/\s+/', ' ', $type));
        if ($forAlter) {
            $map = ['serial' => 'integer', 'serial4' => 'integer', 'bigserial' => 'bigint', 'serial8' => 'bigint',
                'smallserial' => 'smallint', 'serial2' => 'smallint'];
            if (isset($map[$lower])) {
                $type = $map[$lower];
                $lower = $type;
            }
        }
        if ($length !== '' && strpos($type, '(') === false) {
            $arr = '';
            if (preg_match('/^(.*?)((\[\d*\])+)$/', $type, $m)) {
                $type = $m[1];
                $arr = $m[2];
            }
            if (preg_match('/^(timestamp|time)(\s+with(out)?\s+time\s+zone)$/i', trim($type), $m)) {
                $type = $m[1] . '(' . $length . ')' . $m[2];
            } else {
                $type = rtrim($type) . '(' . $length . ')';
            }
            $type .= $arr;
        }
        return $type;
    }

    private function isSerialType(string $type): bool
    {
        return in_array(strtolower(trim($type)), ['serial', 'serial4', 'bigserial', 'serial8', 'smallserial', 'serial2'], true);
    }

    private function defaultSql(array $col): ?string
    {
        $kind = $col['default_kind'] ?? 'none';
        $def = $col['default'] ?? null;
        switch ($kind) {
            case 'null':
                return 'NULL';
            case 'value':
                return $this->db->quoteLiteral((string) $def);
            case 'expression':
                $def = trim((string) $def);
                return $def === '' ? null : $def;
            default:
                return null;
        }
    }

    private function columnSql(array $col): string
    {
        $name = (string) ($col['name'] ?? '');
        if ($name === '') {
            throw ApiException::badRequest('Column name is required');
        }
        $type = $this->typeSql($col);
        $sql = $this->db->quoteIdentifier($name) . ' ' . $type;
        if (!empty($col['collation'])) {
            $sql .= ' COLLATE ' . $this->db->quoteIdentifier((string) $col['collation']);
        }
        if (!empty($col['auto_increment']) && !$this->isSerialType($type)) {
            $sql .= ' GENERATED ' . self::identityKind($col) . ' AS IDENTITY';
        } elseif (empty($col['auto_increment'])) {
            $d = $this->defaultSql($col);
            if ($d !== null) {
                $sql .= ' DEFAULT ' . $d;
            }
        }
        $nullable = !array_key_exists('nullable', $col) || !empty($col['nullable']);
        if (!empty($col['auto_increment'])) {
            $nullable = false;
        }
        $sql .= $nullable ? ' NULL' : ' NOT NULL';
        return $sql;
    }

    private function columnList(array $cols): string
    {
        if (!$cols) {
            throw ApiException::badRequest('Column list must not be empty');
        }
        return implode(', ', array_map(function ($c): string {
            return $this->db->quoteIdentifier((string) $c);
        }, $cols));
    }

    private function fkAction(?string $action): ?string
    {
        if ($action === null || $action === '') {
            return null;
        }
        $a = strtoupper(trim(preg_replace('/\s+/', ' ', $action)));
        if (!in_array($a, ['CASCADE', 'SET NULL', 'SET DEFAULT', 'RESTRICT', 'NO ACTION'], true)) {
            throw ApiException::badRequest('Invalid foreign key action: ' . $action);
        }
        return $a;
    }

    private function fkSql(array $fk): string
    {
        $sql = '';
        if (!empty($fk['name'])) {
            $sql .= 'CONSTRAINT ' . $this->db->quoteIdentifier((string) $fk['name']) . ' ';
        }
        $refSchema = !empty($fk['ref_schema']) ? (string) $fk['ref_schema'] : $this->db->schemaName();
        $sql .= 'FOREIGN KEY (' . $this->columnList((array) ($fk['columns'] ?? [])) . ') REFERENCES '
            . $this->db->quoteIdentifier($refSchema) . '.' . $this->db->quoteIdentifier((string) ($fk['ref_table'] ?? ''))
            . ' (' . $this->columnList((array) ($fk['ref_columns'] ?? [])) . ')';
        $d = $this->fkAction($fk['on_delete'] ?? null);
        if ($d !== null) {
            $sql .= ' ON DELETE ' . $d;
        }
        $u = $this->fkAction($fk['on_update'] ?? null);
        if ($u !== null) {
            $sql .= ' ON UPDATE ' . $u;
        }
        return $sql . $this->deferrableSql($fk);
    }

    private function deferrableSql(array $constraint): string
    {
        $clause = (string) ($constraint['deferrable'] ?? '');
        if ($clause !== '' && !in_array($clause, ['DEFERRABLE', 'DEFERRABLE INITIALLY DEFERRED'], true)) {
            throw ApiException::badRequest('Invalid constraint option: ' . $clause);
        }
        return $clause === '' ? '' : ' ' . $clause;
    }

    private function indexSql(string $qt, array $idx): string
    {
        $sql = 'CREATE ' . (!empty($idx['unique']) ? 'UNIQUE ' : '') . 'INDEX ';
        if (!empty($idx['name'])) {
            $sql .= $this->db->quoteIdentifier((string) $idx['name']) . ' ';
        }
        return $sql . 'ON ' . $qt . ' (' . $this->columnList((array) ($idx['columns'] ?? [])) . ')';
    }
}
