<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;

/** Column, default and foreign key fragments shared by the engines' CREATE / ALTER TABLE builders. */
abstract class AbstractTableDdl
{
    protected AbstractPdoDriver $db;

    public function __construct(AbstractPdoDriver $db)
    {
        $this->db = $db;
    }

    /**
     * " DEFAULT …" clause for a ColumnDefinition (default_kind none|null|value|expression).
     * Expressions are inserted verbatim (they come from the authenticated user, same trust
     * level as the SQL editor).
     */
    protected function renderDefaultClause(array $col): string
    {
        $kind = (string) ($col['default_kind'] ?? 'none');
        switch ($kind) {
            case 'null':
                return ' DEFAULT NULL';
            case 'value':
                $v = $col['default'] ?? '';
                if (is_bool($v)) {
                    return ' DEFAULT ' . ($v ? '1' : '0');
                }
                if ((is_int($v) || is_float($v)) && $this->db->isNumericType((string) ($col['type'] ?? ''))) {
                    return ' DEFAULT ' . $v;
                }
                return ' DEFAULT ' . $this->db->quoteLiteral((string) $v);
            case 'expression':
                $e = trim((string) ($col['default'] ?? ''));
                if ($e === '') {
                    return '';
                }
                return ' DEFAULT ' . $e;
        }
        return '';
    }

    /** Validated type name + optional length, e.g. "VARCHAR(255)", "DECIMAL(10,2)", "ENUM('a','b')". */
    protected function renderType(array $col): string
    {
        $type = trim((string) ($col['type'] ?? ''));
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_ ]*(\[\])?$/', $type)) {
            throw new ApiException('Invalid column type: ' . $type, 'bad_request', 400);
        }
        $len = isset($col['length']) ? trim((string) $col['length']) : '';
        if ($len === '') {
            return strtoupper($type);
        }
        if (preg_match('/^\s*\d+\s*(,\s*\d+\s*)?$/', $len) || preg_match('/^max$/i', $len)) {
            return strtoupper($type) . '(' . preg_replace('/\s+/', '', $len) . ')';
        }
        // enum/set value list: 'a','b' (no backslashes; quotes doubled)
        if (preg_match("/^\\s*'(?:[^'\\\\]|'')*'(?:\\s*,\\s*'(?:[^'\\\\]|'')*')*\\s*$/", $len)) {
            return strtoupper($type) . '(' . trim($len) . ')';
        }
        throw new ApiException('Invalid length/values for column ' . ($col['name'] ?? '') . ': ' . $len, 'bad_request', 400);
    }

    private function fkAction(?string $action): ?string
    {
        if ($action === null || trim($action) === '') {
            return null;
        }
        $a = strtoupper(preg_replace('/\s+/', ' ', trim($action)));
        if (!in_array($a, ['CASCADE', 'SET NULL', 'SET DEFAULT', 'RESTRICT', 'NO ACTION'], true)) {
            throw new ApiException('Invalid foreign key action: ' . $action, 'bad_request', 400);
        }
        return $a;
    }

    /** "FOREIGN KEY (…) REFERENCES t (…) ON DELETE … ON UPDATE …" (without CONSTRAINT name). */
    protected function renderForeignKeyBody(array $fk, ?string $refTableSql = null): string
    {
        if (empty($fk['columns']) || empty($fk['ref_table']) || empty($fk['ref_columns'])) {
            throw new ApiException('Foreign key needs columns, ref_table and ref_columns', 'bad_request', 400);
        }
        $ref = $refTableSql ?? ((!empty($fk['ref_schema']) ? $this->db->quoteIdentifier((string) $fk['ref_schema']) . '.' : '') . $this->db->quoteIdentifier((string) $fk['ref_table']));
        $sql = 'FOREIGN KEY (' . $this->db->columnList((array) $fk['columns']) . ') REFERENCES ' . $ref
            . ' (' . $this->db->columnList((array) $fk['ref_columns']) . ')';
        $d = $this->fkAction($fk['on_delete'] ?? null);
        $u = $this->fkAction($fk['on_update'] ?? null);
        if ($d !== null) {
            $sql .= ' ON DELETE ' . $d;
        }
        if ($u !== null) {
            $sql .= ' ON UPDATE ' . $u;
        }
        return $sql;
    }
}
