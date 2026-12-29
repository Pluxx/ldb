<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;

/** WHERE clause of browse(): the column filters and the search over all columns, joined with AND. */
final class BrowseFilter
{
    private AbstractPdoDriver $db;
    /** @var array<string,array> TableInfo columns by name */
    private array $columns;
    /** @var string[] */
    private array $conditions = [];
    private array $params = [];

    /** @param array<string,array> $columns TableInfo columns by name */
    public function __construct(AbstractPdoDriver $db, array $columns)
    {
        $this->db = $db;
        $this->columns = $columns;
    }

    /** " WHERE …", or '' without conditions. */
    public function where(): string
    {
        return $this->conditions ? ' WHERE ' . implode(' AND ', $this->conditions) : '';
    }

    /** Values for the placeholders in where(). */
    public function params(): array
    {
        return $this->params;
    }

    /** @param array $filters list of {column, op, value}; malformed entries are ignored */
    public function addFilters(array $filters): void
    {
        foreach ($filters as $f) {
            if (!is_array($f) || !isset($f['column'])) {
                continue;
            }
            $name = (string) $f['column'];
            if (!isset($this->columns[$name])) {
                throw new ApiException('Unknown column in filter: ' . $name, 'bad_request', 400);
            }
            $this->conditions[] = $this->filterCondition(
                $this->db->quoteIdentifier($name),
                strtoupper(trim((string) ($f['op'] ?? '='))),
                $f['value'] ?? null,
                $this->columns[$name],
            );
        }
    }

    /** Rows where any column contains $term (numeric columns: equals it). */
    public function addSearch(string $term): void
    {
        $or = [];
        foreach ($this->columns as $c) {
            $qc = $this->db->quoteIdentifier($c['name']);
            $isText = $this->db->isTextType((string) ($c['full_type'] ?? $c['type']));
            if (!$isText && is_numeric($term) && $this->db->isNumericType((string) $c['type'])) {
                if ($this->db->canCompareNumber($c, $term)) {
                    $or[] = $qc . ' = ?';
                    $this->params[] = $term;
                }
                continue;
            }
            $expr = $isText ? $qc : $this->db->castToText($qc, $c);
            if ($expr !== null) {
                $or[] = $this->likeCondition($expr);
                $this->params[] = '%' . $this->db->escapeLike($term) . '%';
            }
        }
        $this->conditions[] = $or ? '(' . implode(' OR ', $or) . ')' : '1 = 0';
    }

    /** The column as text: PostgreSQL has no LIKE for numbers, dates, uuid, … */
    private function textExpression(string $qc, array $col): string
    {
        $isText = $this->db->isTextType((string) ($col['full_type'] ?? $col['type']));
        return $isText ? $qc : ($this->db->castToText($qc, $col) ?? $qc);
    }

    /** LIKE against a pattern escaped with escapeLike(). */
    private function likeCondition(string $expr): string
    {
        return $expr . ' ' . $this->db->likeOperator() . ' ?' . $this->db->likeEscapeClause();
    }

    /**
     * SQL fragment for one filter; appends its bound values.
     * Supported ops: = != < > <= >= LIKE NOT LIKE IN NOT IN IS NULL IS NOT NULL BETWEEN contains starts ends
     */
    private function filterCondition(string $qc, string $op, $value, array $col): string
    {
        $op = preg_replace('/\s+/', ' ', $op);
        switch ($op) {
            case '=':
            case '!=':
            case '<>':
            case '<':
            case '>':
            case '<=':
            case '>=':
                if ($value === null) {
                    if ($op !== '=' && $op !== '!=' && $op !== '<>') {
                        return '1 = 0'; // nothing is smaller or larger than NULL
                    }
                    return $qc . ($op === '=' ? ' IS NULL' : ' IS NOT NULL');
                }
                $this->params[] = self::scalarValue($value);
                return $qc . ' ' . ($op === '<>' ? '!=' : $op) . ' ?';
            case 'LIKE':
            case 'NOT LIKE':
                $this->params[] = (string) self::scalarValue($value);
                return $this->textExpression($qc, $col) . ' ' . ($op === 'LIKE' ? $this->db->likeOperator() : 'NOT ' . $this->db->likeOperator()) . ' ?';
            case 'CONTAINS':
            case 'STARTS':
            case 'ENDS':
                $v = $this->db->escapeLike((string) self::scalarValue($value));
                $this->params[] = ($op === 'STARTS' ? '' : '%') . $v . ($op === 'ENDS' ? '' : '%');
                return $this->likeCondition($this->textExpression($qc, $col));
            case 'IN':
            case 'NOT IN':
                $list = self::listValue($value);
                if (!$list) {
                    return $op === 'IN' ? '1 = 0' : '1 = 1';
                }
                foreach ($list as $v) {
                    $this->params[] = $v;
                }
                return $qc . ' ' . $op . ' (' . implode(', ', array_fill(0, count($list), '?')) . ')';
            case 'IS NULL':
                return $qc . ' IS NULL';
            case 'IS NOT NULL':
                return $qc . ' IS NOT NULL';
            case 'BETWEEN':
                $list = self::listValue($value, true);
                if (count($list) !== 2) {
                    throw new ApiException('BETWEEN needs exactly two values', 'bad_request', 400);
                }
                $this->params[] = $list[0];
                $this->params[] = $list[1];
                return $qc . ' BETWEEN ? AND ?';
        }
        throw new ApiException('Unsupported filter operator: ' . $op, 'bad_request', 400);
    }

    /** @return string|int|float|null */
    private static function scalarValue($value)
    {
        if (is_array($value) || is_object($value)) {
            throw new ApiException('Filter value must be a scalar', 'bad_request', 400);
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        return $value;
    }

    /** Array value, or a string split on commas ("a,b"), for BETWEEN also on " AND ". */
    private static function listValue($value, bool $isRange = false): array
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $v) {
                $out[] = self::scalarValue($v);
            }
            return array_values($out);
        }
        if ($value === null || $value === '') {
            return [];
        }
        $s = (string) $value;
        $parts = $isRange ? preg_split('/\s+AND\s+/i', $s) : [];
        if (count($parts) !== 2) {
            $parts = explode(',', $s);
        }
        return array_map('trim', $parts);
    }
}
