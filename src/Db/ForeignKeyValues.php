<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;

/** Values for a foreign-key dropdown: the referenced key plus a descriptive label column. */
final class ForeignKeyValues
{
    private const LIMIT = 100;
    private const LABEL_LENGTH = 100;

    private DriverInterface $db;

    public function __construct(DriverInterface $db)
    {
        $this->db = $db;
    }

    /**
     * @param ?string $term only values whose key or label contains this text
     * @return array<int,array{value:mixed,label:?string}>
     */
    public function find(string $table, string $column, ?string $term = null): array
    {
        [$foreignKey, $refColumn] = $this->reference($table, $column);
        $labelColumn = $this->labelColumn($foreignKey, $refColumn);

        $value = $this->db->quoteIdentifier($refColumn);
        $label = $labelColumn !== null ? $this->db->quoteIdentifier($labelColumn) : null;
        $sql = $value . ' AS ' . $this->db->quoteIdentifier('value')
            . ($label !== null ? ', ' . $label . ' AS ' . $this->db->quoteIdentifier('label') : '')
            . ' FROM ' . $this->referencedTable($foreignKey);
        $params = [];
        if ($term !== null) {
            $conditions = [];
            foreach (array_filter([$value, $label]) as $quoted) {
                $conditions[] = PortableLike::condition($this->db, PortableLike::textExpr($this->db, $quoted));
                $params[] = PortableLike::pattern($term);
            }
            $sql .= ' WHERE ' . implode(' OR ', $conditions);
        }
        return $this->fetch($this->limited($sql . ' ORDER BY ' . $value), $params);
    }

    /** @return array{0:array<string,mixed>,1:string} the foreign key of $column and the column it references */
    private function reference(string $table, string $column): array
    {
        foreach ($this->db->tableInfo($table)['foreign_keys'] ?? [] as $foreignKey) {
            $index = array_search($column, $foreignKey['columns'] ?? [], true);
            if ($index !== false) {
                return [$foreignKey, (string) $foreignKey['ref_columns'][$index]];
            }
        }
        throw ApiException::notFound('Column has no foreign key');
    }

    /** On MySQL, which has no schemas, ref_schema is the database of the referenced table. */
    private function inCurrentSchema(array $foreignKey): bool
    {
        $schema = (string) ($foreignKey['ref_schema'] ?? '');
        return $schema === '' || $schema === ($this->db->currentSchema() ?? $this->db->currentDatabase());
    }

    private function referencedTable(array $foreignKey): string
    {
        $table = (string) $foreignKey['ref_table'];
        return $this->inCurrentSchema($foreignKey)
            ? $this->db->quoteTable($table)
            : $this->db->quoteIdentifier((string) $foreignKey['ref_schema']) . '.' . $this->db->quoteIdentifier($table);
    }

    /** First text-like column of the referenced table; null when there is none or it cannot be inspected. */
    private function labelColumn(array $foreignKey, string $refColumn): ?string
    {
        if (!$this->inCurrentSchema($foreignKey)) {
            return null;
        }
        try {
            $columns = $this->db->tableInfo((string) $foreignKey['ref_table'])['columns'] ?? [];
        } catch (\Throwable $e) {
            return null;
        }
        foreach ($columns as $column) {
            if ($column['name'] !== $refColumn && preg_match('/char|text|string/i', (string) $column['type'])) {
                return (string) $column['name'];
            }
        }
        return null;
    }

    /** Complete a select list (without SELECT) with the engine's row limit. */
    private function limited(string $sql): string
    {
        return $this->db::id() === 'sqlsrv'
            ? 'SELECT TOP ' . self::LIMIT . ' ' . $sql
            : 'SELECT ' . $sql . ' LIMIT ' . self::LIMIT;
    }

    /** @return array<int,array{value:mixed,label:?string}> */
    private function fetch(string $sql, array $params): array
    {
        try {
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute($params);
            $out = [];
            while (count($out) < self::LIMIT && ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
                $out[] = [
                    'value' => $this->db->normalizeValue($row['value']),
                    'label' => isset($row['label']) ? $this->shorten((string) $row['label']) : null,
                ];
            }
            $stmt->closeCursor();
            return $out;
        } catch (\PDOException $e) {
            throw ApiException::dbError($e->getMessage(), $sql, $e);
        }
    }

    private function shorten(string $label): string
    {
        return mb_strlen($label, 'UTF-8') <= self::LABEL_LENGTH
            ? $label
            : mb_substr($label, 0, self::LABEL_LENGTH, 'UTF-8') . '…';
    }
}
