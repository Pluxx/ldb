<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;

/** CREATE TABLE / ALTER TABLE statements for MySQL and MariaDB. */
final class MySqlTableDdl extends AbstractTableDdl
{
    private MySqlDriver $mysql;

    public function __construct(MySqlDriver $db)
    {
        parent::__construct($db);
        $this->mysql = $db;
    }

    public function buildCreateTable(array $definition): array
    {
        $name = (string) ($definition['name'] ?? '');
        if (empty($definition['columns'])) {
            throw new ApiException('A table needs at least one column', 'bad_request', 400);
        }
        $lines = [];
        foreach ($definition['columns'] as $c) {
            $lines[] = '  ' . $this->columnSql($c);
        }
        if (!empty($definition['primary_key'])) {
            $lines[] = '  PRIMARY KEY (' . $this->indexColumns((array) $definition['primary_key']) . ')';
        }
        foreach ((array) ($definition['indexes'] ?? []) as $ix) {
            if (!empty($ix['primary'])) {
                $lines[] = '  PRIMARY KEY (' . $this->indexColumns((array) $ix['columns'], (array) ($ix['desc'] ?? [])) . ')';
                continue;
            }
            $lines[] = '  ' . $this->indexSql($ix);
        }
        foreach ((array) ($definition['foreign_keys'] ?? []) as $fk) {
            $lines[] = '  ' . $this->fkSql($fk);
        }
        $sql = 'CREATE TABLE ' . $this->db->quoteTable($name) . " (\n" . implode(",\n", $lines) . "\n)";
        $opts = $this->tableOptionsSql((array) ($definition['options'] ?? []));
        if ($opts) {
            $sql .= ' ' . implode(' ', $opts);
        }
        if (!empty($definition['options']['partitioning'])) {
            $sql .= "\n" . $definition['options']['partitioning'];
        }
        return [$sql];
    }

    public function buildAlterTable(string $table, array $spec): array
    {
        $dropForeignKeys = [];
        foreach ((array) ($spec['drop_fk'] ?? []) as $n) {
            $dropForeignKeys[] = 'DROP FOREIGN KEY ' . $this->db->quoteIdentifier((string) $n);
        }
        $spec['modify'] = $this->withKeptAttributes($table, (array) ($spec['modify'] ?? []));
        $clauses = $this->alterClauses($spec);
        $addForeignKeys = [];
        foreach ((array) ($spec['add_fk'] ?? []) as $fk) {
            $addForeignKeys[] = 'ADD ' . $this->fkSql((array) $fk);
        }
        $out = [];
        foreach ([$dropForeignKeys, $clauses, $addForeignKeys] as $group) {
            if ($group) {
                $out[] = 'ALTER TABLE ' . $this->db->quoteTable($table) . "\n  " . implode(",\n  ", $group);
            }
        }
        return $out;
    }

    /**
     * Changed columns with the attributes of the current column that the structure form does not know.
     * @param array<int,array> $modify
     * @return array<int,array>
     */
    private function withKeptAttributes(string $table, array $modify): array
    {
        $current = null;
        foreach ($modify as $i => $m) {
            $def = (array) ($m['definition'] ?? []);
            if (array_key_exists('attributes', $def)) {
                continue;
            }
            $current = $current ?? array_column($this->mysql->tableInfo($table)['columns'], 'attributes', 'name');
            $old = (string) ($m['column'] ?? ($def['name'] ?? ''));
            $attributes = $current[$old] ?? [];
            if (isset($attributes['check'], $def['name']) && $def['name'] !== '') {
                $attributes['check'] = $this->renameInExpression($attributes['check'], $old, (string) $def['name']);
            }
            $modify[$i]['definition'] = $def + ['attributes' => $attributes];
        }
        return $modify;
    }

    private function renameInExpression(string $expression, string $old, string $new): string
    {
        return (string) preg_replace_callback(
            '/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|`(?:[^`]|``)*`/s',
            fn(array $m): string => strcasecmp($m[0], $this->db->quoteIdentifier($old)) === 0 ? $this->db->quoteIdentifier($new) : $m[0],
            $expression,
        );
    }

    /** Everything but foreign keys: columns, indexes and table options go into one ALTER TABLE. @return string[] */
    private function alterClauses(array $spec): array
    {
        $clauses = [];
        foreach ((array) ($spec['drop_index'] ?? []) as $n) {
            $clauses[] = strtoupper((string) $n) === 'PRIMARY' ? 'DROP PRIMARY KEY' : 'DROP INDEX ' . $this->db->quoteIdentifier((string) $n);
        }
        foreach ((array) ($spec['drop'] ?? []) as $col) {
            $clauses[] = 'DROP COLUMN ' . $this->db->quoteIdentifier((string) $col);
        }
        foreach ((array) ($spec['modify'] ?? []) as $m) {
            $def = (array) ($m['definition'] ?? []);
            $old = (string) ($m['column'] ?? ($def['name'] ?? ''));
            if (!isset($def['name']) || $def['name'] === '') {
                $def['name'] = $old;
            }
            $clauses[] = 'CHANGE COLUMN ' . $this->db->quoteIdentifier($old) . ' ' . $this->columnSql($def) . $this->positionSql($def + $m);
        }
        foreach ((array) ($spec['add'] ?? []) as $def) {
            $clauses[] = 'ADD COLUMN ' . $this->columnSql((array) $def) . $this->positionSql((array) $def);
        }
        foreach ((array) ($spec['add_index'] ?? []) as $ix) {
            $clauses[] = 'ADD ' . (!empty($ix['primary'])
                ? 'PRIMARY KEY (' . $this->indexColumns((array) $ix['columns'], (array) ($ix['desc'] ?? [])) . ')'
                : $this->indexSql($ix));
        }
        $options = (array) ($spec['options'] ?? []);
        if (array_key_exists('comment', $options)) {
            $options['comment'] = (string) $options['comment']; // null removes the comment
        }
        return array_merge($clauses, $this->tableOptionsSql($options));
    }

    private function columnSql(array $col): string
    {
        $name = (string) ($col['name'] ?? '');
        $sql = $this->db->quoteIdentifier($name) . ' ' . $this->renderType($col);
        $type = strtolower((string) ($col['type'] ?? ''));
        $attributes = (array) ($col['attributes'] ?? []);
        if (!empty($col['unsigned']) && preg_match('/int|dec|numeric|float|double|real/', $type)) {
            $sql .= ' UNSIGNED' . (!empty($attributes['zerofill']) ? ' ZEROFILL' : '');
        }
        if (!empty($attributes['compressed']) && $this->mysql->isMariaDb() && preg_match('/^(var|tiny|medium|long)?(char|binary|text|blob)$/', $type)) {
            $sql .= ' COMPRESSED';
        }
        if (!empty($col['collation'])) {
            if (preg_match('/char|text|enum|set/', $type)) {
                $sql .= ' COLLATE ' . $this->db->assertWord((string) $col['collation'], 'collation');
            }
        }
        $generated = isset($col['generated']) ? trim((string) $col['generated']) : '';
        if ($generated !== '') {
            $stored = !empty($col['stored']) || stripos((string) ($col['extra'] ?? ''), 'STORED') !== false
                || stripos((string) ($col['extra'] ?? ''), 'PERSISTENT') !== false;
            $sql .= ' GENERATED ALWAYS AS (' . $generated . ') ' . ($stored ? 'STORED' : 'VIRTUAL');
            if (empty($col['nullable']) && !$this->mysql->isMariaDb()) {
                $sql .= ' NOT NULL';
            }
        } else {
            $sql .= !empty($col['nullable']) ? ' NULL' : ' NOT NULL';
            $sql .= $this->renderDefaultClause($col);
            $onUpdate = isset($col['on_update']) ? trim((string) $col['on_update']) : '';
            if ($onUpdate === '' && preg_match('/on update (current_timestamp(?:\(\d*\))?)/i', (string) ($col['extra'] ?? ''), $m)) {
                $onUpdate = $m[1];
            }
            if ($onUpdate !== '') {
                if (!preg_match('/^(current_timestamp|now|localtimestamp|localtime)(\(\d*\))?$/i', $onUpdate)) {
                    throw new ApiException('Invalid ON UPDATE value: ' . $onUpdate, 'bad_request', 400);
                }
                $sql .= ' ON UPDATE ' . strtoupper($onUpdate);
            }
            if (!empty($col['auto_increment'])) {
                $sql .= ' AUTO_INCREMENT';
            }
        }
        if (!empty($attributes['invisible'])) {
            $sql .= ' INVISIBLE';
        }
        if (isset($attributes['srid']) && !$this->mysql->isMariaDb() && preg_match('/^(geometry|point|linestring|polygon|multi\w+|geom\w*collection)$/', $type)) {
            $sql .= ' SRID ' . (int) $attributes['srid'];
        }
        if (isset($col['comment']) && $col['comment'] !== null && $col['comment'] !== '') {
            $sql .= ' COMMENT ' . $this->db->quoteLiteral((string) $col['comment']);
        }
        return $sql . (isset($attributes['check']) ? ' CHECK (' . $attributes['check'] . ')' : '');
    }

    private function positionSql(array $def): string
    {
        if (!empty($def['first'])) {
            return ' FIRST';
        }
        if (isset($def['after']) && $def['after'] !== null && $def['after'] !== '') {
            return ' AFTER ' . $this->db->quoteIdentifier((string) $def['after']);
        }
        return '';
    }

    protected function renderDefaultClause(array $col): string
    {
        $kind = (string) ($col['default_kind'] ?? 'none');
        $type = strtolower((string) ($col['type'] ?? ''));
        if ($kind === 'value' && $type === 'bit') {
            $v = trim((string) ($col['default'] ?? ''));
            if (preg_match("/^b'[01]+'$/i", $v) || ctype_digit($v)) {
                return ' DEFAULT ' . $v;
            }
        }
        if ($kind === 'value' && MySqlCatalog::isBinaryType($type) && preg_match('/^0x(?:[0-9a-f]{2})+$/i', (string) ($col['default'] ?? ''))) {
            return ' DEFAULT ' . $col['default'];
        }
        if ($kind === 'expression') {
            $e = trim((string) ($col['default'] ?? ''));
            if ($e === '') {
                return '';
            }
            if (preg_match('/^(current_timestamp|now|localtime|localtimestamp)(\(\d*\))?$/i', $e)
                || ($this->mysql->isMariaDb() && preg_match('/^\w+\(\)$/', $e))) {
                return ' DEFAULT ' . $e;
            }
            if (!$this->mysql->since('8.0.13', '10.2.1')) {
                throw $this->db->needsVersion('Expressions as default value', $this->mysql->isMariaDb() ? 'MariaDB 10.2.1' : 'MySQL 8.0.13');
            }
            return ' DEFAULT (' . $e . ')'; // also around "(1 + 2) * 3"; the server drops what it does not need
        }
        return parent::renderDefaultClause($col);
    }

    /**
     * Index column list supporting prefix lengths ("col(10)") and expressions "(expr)".
     * @param bool[] $desc per column
     */
    private function indexColumns(array $cols, array $desc = []): string
    {
        $out = [];
        foreach (array_values($cols) as $i => $c) {
            $c = (string) $c;
            if ($c !== '' && $c[0] === '(') {
                if (!$this->mysql->since('8.0.13', null)) {
                    throw $this->mysql->isMariaDb() ? $this->db->unsupported('Functional index key parts') : $this->db->needsVersion('Functional index key parts', 'MySQL 8.0.13');
                }
                $out[] = $c; // functional key part (MySQL 8.0.13+)
            } elseif (preg_match('/^(.+)\((\d+)\)$/', $c, $m)) {
                $out[] = $this->db->quoteIdentifier($m[1]) . '(' . $m[2] . ')';
            } else {
                $out[] = $this->db->quoteIdentifier($c);
            }
            $out[$i] .= !empty($desc[$i]) ? ' DESC' : '';
        }
        return implode(', ', $out);
    }

    /** "[UNIQUE|FULLTEXT|SPATIAL] INDEX name (columns)". */
    private function indexSql(array $ix): string
    {
        $type = strtoupper((string) ($ix['type'] ?? ''));
        if ($type !== 'FULLTEXT' && $type !== 'SPATIAL') {
            $type = !empty($ix['unique']) ? 'UNIQUE' : '';
        }
        return ($type !== '' ? $type . ' ' : '') . 'INDEX' . (!empty($ix['name']) ? ' ' . $this->db->quoteIdentifier((string) $ix['name']) : '')
            . ' (' . $this->indexColumns((array) $ix['columns'], (array) ($ix['desc'] ?? [])) . ')'
            . (!empty($ix['invisible']) ? ($this->mysql->isMariaDb() ? ' IGNORED' : ' INVISIBLE') : '');
    }

    /** FOREIGN KEY clause without a name, for a copy of the table. */
    public function foreignKeyBody(array $fk, ?string $quotedRefTable): string
    {
        return $this->renderForeignKeyBody($fk, $quotedRefTable);
    }

    private function fkSql(array $fk): string
    {
        $ref = (!empty($fk['ref_schema']) && $fk['ref_schema'] !== $this->db->currentDatabase())
            ? $this->db->quoteIdentifier((string) $fk['ref_schema']) . '.' . $this->db->quoteIdentifier((string) $fk['ref_table'])
            : $this->db->quoteIdentifier((string) $fk['ref_table']);
        $name = !empty($fk['name']) ? 'CONSTRAINT ' . $this->db->quoteIdentifier((string) $fk['name']) . ' ' : '';
        return $name . $this->renderForeignKeyBody($fk, $ref);
    }

    private function tableOptionsSql(array $opts): array
    {
        $out = [];
        if (!empty($opts['engine'])) {
            $out[] = 'ENGINE=' . $this->db->assertWord((string) $opts['engine'], 'engine');
        }
        if (!empty($opts['collation'])) {
            $coll = $this->db->assertWord((string) $opts['collation'], 'collation');
            $cs = strstr($coll, '_', true);
            $out[] = ($cs !== false ? 'DEFAULT CHARSET=' . $cs . ' ' : '') . 'COLLATE=' . $coll;
        }
        if (array_key_exists('comment', $opts) && $opts['comment'] !== null) {
            $out[] = 'COMMENT=' . $this->db->quoteLiteral((string) $opts['comment']);
        }
        if (isset($opts['auto_increment']) && $opts['auto_increment'] !== null && $opts['auto_increment'] !== '') {
            $out[] = 'AUTO_INCREMENT=' . (int) $opts['auto_increment'];
        }
        return $out;
    }
}
