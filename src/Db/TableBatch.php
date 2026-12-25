<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Export\ObjectOrder;
use Ldb\Http\ApiException;
use Ldb\Support\DependencyOrder;

/**
 * Drops or empties several tables at once, those that refer to others first. All or nothing, except
 * where MySQL commits each DROP and TRUNCATE by itself.
 */
final class TableBatch
{
    private DriverInterface $db;

    public function __construct(DriverInterface $db)
    {
        $this->db = $db;
    }

    /** @param string[] $names tables and views */
    public function drop(array $names): void
    {
        $types = array_column($this->db->listTables(), 'type', 'name');
        foreach ($names as $name) {
            if (!isset($types[$name])) {
                throw ApiException::notFound('Table not found: ' . $name);
            }
        }
        $views = array_values(array_filter($names, static fn(string $name): bool => $types[$name] === 'view'));
        $viewOrder = count($views) > 1 ? array_column((new ObjectOrder($this->db))->sort([], $views), 1) : $views;
        $tables = $this->referencingFirst(array_values(array_diff($names, $views)));
        $this->inTransaction($this->db::id() !== 'mysql', function () use ($viewOrder, $tables): void {
            foreach (array_reverse($viewOrder) as $view) {
                $this->db->dropTable($view, true);
            }
            foreach ($tables as $table) {
                $this->db->dropTable($table);
            }
        });
    }

    /** @param string[] $tables */
    public function truncate(array $tables): void
    {
        $tables = $this->referencingFirst($tables);
        $this->inTransaction($this->db::id() !== 'mysql', function () use ($tables): void {
            $this->db->truncateTables($tables);
        });
    }

    /** DELETE of all rows. @param string[] $tables @return int deleted rows */
    public function empty(array $tables): int
    {
        $tables = $this->referencingFirst($tables);
        $affected = 0;
        $this->inTransaction(true, function () use ($tables, &$affected): void {
            foreach ($tables as $table) {
                $sql = 'DELETE FROM ' . $this->db->quoteTable($table);
                try {
                    $affected += (int) $this->db->pdo()->exec($sql);
                } catch (\PDOException $e) {
                    throw ApiException::dbError($e->getMessage(), $sql, $e);
                }
            }
        });
        return $affected;
    }

    /**
     * @param string[] $tables
     * @return string[]
     */
    private function referencingFirst(array $tables): array
    {
        if (count($tables) < 2) {
            return $tables;
        }
        $references = [];
        foreach ($tables as $table) {
            $references[$table] = array_map('strval', array_column($this->db->tableInfo($table)['foreign_keys'], 'ref_table'));
        }
        return array_reverse(DependencyOrder::sort($tables, $references));
    }

    private function inTransaction(bool $isPossible, callable $work): void
    {
        $pdo = $this->db->pdo();
        if (!$isPossible || $pdo->inTransaction()) {
            $work();
            return;
        }
        $pdo->beginTransaction();
        try {
            $work();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
