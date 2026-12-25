<?php

declare(strict_types=1);

namespace Ldb\Import;

use Ldb\Db\DriverInterface;

/**
 * Empties a table for an import that replaces its rows, in one transaction with the new rows: when the
 * import fails, the old ones are still there. Only MySQL tables of an engine without transactions
 * (MyISAM, Aria, …) lose them at once.
 */
final class TableReplacement
{
    public const KEPT = 'kept';
    public const DELETED = 'deleted';

    private DriverInterface $db;
    private string $table;
    private bool $canUndo;

    public function __construct(DriverInterface $db, string $table)
    {
        $this->db = $db;
        $this->table = $table;
        $this->canUndo = $db::id() !== 'mysql' || $this->hasTransactions();
    }

    public function start(): void
    {
        if (!$this->canUndo) {
            $this->db->truncateTable($this->table);
            return;
        }
        $isMySql = $this->db::id() === 'mysql';
        $references = $isMySql ? $this->referencesOfOtherTables() : []; // the other drivers refuse by themselves
        $this->db->pdo()->beginTransaction();
        try {
            $isMySql ? $this->deleteRows($references === []) : $this->db->truncateTable($this->table);
        } catch (\Throwable $e) {
            $this->undo();
            throw $e;
        }
    }

    /** SQL Server: in the new transaction the driver has opened after the server ended the first one. */
    public function emptyAgain(): void
    {
        $this->db->truncateTable($this->table);
    }

    /** @return string what happened to the old rows: KEPT or DELETED */
    public function finish(bool $isComplete): string
    {
        if (!$this->canUndo) {
            return self::DELETED;
        }
        if (!$isComplete) {
            $this->undo();
            return self::KEPT;
        }
        $this->db->pdo()->commit();
        return self::DELETED;
    }

    public function undo(): void
    {
        if (!$this->canUndo || !$this->db->pdo()->inTransaction()) {
            return;
        }
        try {
            $this->db->pdo()->rollBack();
        } catch (\PDOException $e) {
            // the server has ended the transaction already, which undid it too
        }
    }

    /**
     * TRUNCATE would commit. It also ignores references from the table to itself, a DELETE only without
     * the foreign key checks.
     */
    private function deleteRows(bool $withoutChecks): void
    {
        $pdo = $this->db->pdo();
        $checks = $withoutChecks ? (int) $pdo->query('SELECT @@foreign_key_checks')->fetchColumn() : 0;
        try {
            if ($checks === 1) {
                $pdo->exec('SET foreign_key_checks = 0');
            }
            $pdo->exec('DELETE FROM ' . $this->db->quoteTable($this->table));
        } finally {
            if ($checks === 1) {
                $pdo->exec('SET foreign_key_checks = 1');
            }
        }
    }

    /**
     * Refuses when deleting the rows would delete or change rows of other tables, as TRUNCATE does.
     * @return array<int,array> foreign keys of other tables that point here
     */
    private function referencesOfOtherTables(): array
    {
        $database = (string) $this->db->currentDatabase();
        $references = array_filter(
            $this->db->tableInfo($this->table)['referenced_by'] ?? [],
            fn(array $fk): bool => strcasecmp((string) $fk['table'], $this->table) !== 0 || ($fk['schema'] ?? $database) !== $database,
        );
        foreach ($references as $fk) {
            if (in_array(strtoupper((string) ($fk['on_delete'] ?? '')), ['CASCADE', 'SET NULL', 'SET DEFAULT'], true)) {
                throw new \RuntimeException('The table cannot be emptied: this would also delete or change rows of "'
                    . $fk['table'] . '" (foreign key ON DELETE ' . strtoupper((string) $fk['on_delete']) . '). Nothing was imported.');
            }
        }
        return $references;
    }

    private function hasTransactions(): bool
    {
        $statement = $this->db->pdo()->prepare('SELECT e.TRANSACTIONS FROM information_schema.TABLES t'
            . ' JOIN information_schema.ENGINES e ON e.ENGINE = t.ENGINE WHERE t.TABLE_SCHEMA = ? AND t.TABLE_NAME = ?');
        $statement->execute([$this->db->currentDatabase(), $this->table]);
        return $statement->fetchColumn() === 'YES';
    }
}
