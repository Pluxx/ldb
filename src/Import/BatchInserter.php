<?php

declare(strict_types=1);

namespace Ldb\Import;

use Ldb\Db\ColumnKind;
use Ldb\Db\DriverInterface;
use Ldb\Db\MySqlDriver;
use PDO;
use PDOStatement;

/**
 * Inserts rows with multi-row INSERTs. When a batch fails, its rows are inserted one by one so that
 * only the bad ones are lost. Collects the errors and gives up after $maxErrors.
 */
final class BatchInserter
{
    private PDO $pdo;
    private bool $isSqlServer;
    private int $batchSize;
    private int $maxErrors;
    /** INSERT INTO … VALUES */
    private string $prefix;
    /** Placeholders of one row */
    private string $placeholders;
    /** @var array<int,PDOStatement> row count => prepared INSERT */
    private array $statements = [];
    /** @var array<int,array{0:int,1:array}> [line, values] waiting to be inserted */
    private array $batch = [];
    private int $rows = 0;
    /** @var array<int,array{line:int,message:string}> */
    private array $errors = [];
    private bool $aborted = false;
    /** SQL Server refuses explicit identity values unless this is switched on; null = not needed */
    private ?string $identityInsert = null;
    /** MySQL gives a row with 0 in an AUTO_INCREMENT column the next number, unless the sql_mode says otherwise. */
    private bool $keepsZero = false;
    private string $sqlMode = '';
    /** @var (callable():void)|null see start() */
    private $restart = null;
    private bool $hasLostRows = false;

    /** @param array<int,array> $columns TableInfo columns of $table, in the order of the row values */
    public function __construct(DriverInterface $db, string $table, array $columns, int $batchSize, int $maxErrors)
    {
        $n = count($columns);
        $id = $db::id();
        $paramLimit = $id === 'sqlite' ? 999 : ($id === 'sqlsrv' ? 2000 : 60000);
        $this->batchSize = max(1, min($batchSize, intdiv($paramLimit, $n)));
        if ($db instanceof MySqlDriver && !$db->isTransactional($table)) {
            // The rows before a wrong one would stay and be inserted again one by one; MySQL also
            // turns wrong values after the first row into something else instead of refusing them.
            $this->batchSize = 1;
        }
        $this->maxErrors = $maxErrors;
        $this->pdo = $db->pdo();
        $this->isSqlServer = $id === 'sqlsrv';
        $this->prefix = 'INSERT INTO ' . $db->quoteTable($table)
            . ' (' . implode(', ', array_map([$db, 'quoteIdentifier'], array_column($columns, 'name'))) . ')'
            . ($id === 'pgsql' && array_filter($columns, [ColumnKind::class, 'isAlwaysIdentity']) ? ' OVERRIDING SYSTEM VALUE' : '') . ' VALUES ';
        $this->placeholders = '(' . implode(', ', array_map(static fn(array $c): string => self::placeholder($id, ColumnKind::of($id, $c)), $columns)) . ')';
        $hasIdentity = in_array(true, array_column($columns, 'auto_increment'), true);
        $this->keepsZero = $id === 'mysql' && $hasIdentity;
        if ($id === 'sqlsrv' && $hasIdentity) {
            $this->identityInsert = 'SET IDENTITY_INSERT ' . $db->quoteTable($table);
        }
    }

    /** Binary values arrive as hex (see BinaryValue), except on SQLite, where they are bound as blobs. */
    private static function placeholder(string $driverId, string $kind): string
    {
        if ($kind === ColumnKind::BIT) {
            return 'CAST(? AS UNSIGNED)';
        }
        if ($kind !== ColumnKind::BINARY) {
            return '?';
        }
        switch ($driverId) {
            case 'mysql':
                return 'UNHEX(?)';
            case 'pgsql':
                return "decode(?, 'hex')";
            case 'sqlsrv':
                return 'CONVERT(varbinary(max), ?, 2)';
        }
        return '?';
    }

    /**
     * Call before the first add() and, in any case, finish() after the last flush().
     * @param (callable():void)|null $restart prepares the caller's transaction again after SQL Server
     *        has ended it and the driver opened a new one; then only the remaining errors are of interest
     */
    public function start(?callable $restart = null): void
    {
        $this->restart = $restart;
        if ($this->identityInsert !== null) {
            $this->pdo->exec($this->identityInsert . ' ON');
        }
        if ($this->keepsZero) {
            $this->sqlMode = (string) $this->pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
            $this->pdo->exec("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_AUTO_VALUE_ON_ZERO')");
        }
    }

    public function finish(): void
    {
        if ($this->identityInsert !== null) {
            $this->pdo->exec($this->identityInsert . ' OFF');
        }
        if ($this->keepsZero) {
            $this->pdo->exec('SET SESSION sql_mode = ' . $this->pdo->quote($this->sqlMode));
        }
    }

    public function add(int $line, array $values): void
    {
        $this->batch[] = [$line, $values];
        if (count($this->batch) >= $this->batchSize) {
            $this->flush();
        }
    }

    /** Record an error of a line. */
    public function reject(int $line, string $message): void
    {
        $this->errors[] = ['line' => $line, 'message' => $message];
        if (count($this->errors) >= $this->maxErrors) {
            $this->aborted = true;
        }
    }

    /** Insert the rows still waiting. */
    public function flush(): void
    {
        $batch = $this->batch;
        $this->batch = [];
        if (!$batch) {
            return;
        }
        try {
            $this->insertBatch($batch);
        } catch (LostTransaction $e) {
            throw $e;
        } catch (\Throwable $e) {
            if (count($batch) === 1) {
                $this->reject($batch[0][0], $e->getMessage());
            } else {
                $this->insertOneByOne($batch);
            }
        }
    }

    public function rows(): int
    {
        return $this->rows;
    }

    /** @return array<int,array{line:int,message:string}> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** Too many errors: no more rows should be added. */
    public function aborted(): bool
    {
        return $this->aborted;
    }

    /** All rows in one statement and one transaction. */
    private function insertBatch(array $batch): void
    {
        $flat = [];
        foreach ($batch as [, $values]) {
            foreach ($values as $v) {
                $flat[] = $v;
            }
        }
        $this->insert(count($batch), $flat);
        $this->rows += count($batch);
    }

    private function insertOneByOne(array $batch): void
    {
        foreach ($batch as [$line, $values]) {
            try {
                $this->insert(1, $values);
                $this->rows++;
            } catch (LostTransaction $e) {
                throw $e;
            } catch (\Throwable $e) {
                $this->reject($line, $e->getMessage());
                if ($this->aborted) {
                    return;
                }
            }
        }
        if ($this->hasLostRows && $this->errors === []) {
            throw new LostTransaction('The server ended the transaction');
        }
    }

    /** In a transaction of its own, or in a savepoint of the caller's one. */
    private function insert(int $rows, array $params): void
    {
        if ($this->pdo->inTransaction()) {
            $this->insertInSavepoint($rows, $params);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $this->execute($rows, $params);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * PostgreSQL accepts nothing after an error but going back to a savepoint. When that fails, the
     * server has ended the transaction: after a deadlock or a ROLLBACK in a trigger, on SQL Server
     * already after text in a number column.
     */
    private function insertInSavepoint(int $rows, array $params): void
    {
        $this->pdo->exec($this->isSqlServer ? 'SAVE TRANSACTION ldb_rows' : 'SAVEPOINT ldb_rows');
        try {
            $this->execute($rows, $params);
        } catch (\Throwable $e) {
            try {
                $this->pdo->exec($this->isSqlServer ? 'ROLLBACK TRANSACTION ldb_rows' : 'ROLLBACK TO SAVEPOINT ldb_rows');
            } catch (\Throwable $lost) {
                if ($this->restart === null) {
                    throw new LostTransaction($e->getMessage(), 0, $e); // further rows would be committed
                }
                $this->hasLostRows = true;
                ($this->restart)();
            }
            throw $e;
        }
        if (!$this->isSqlServer) {
            $this->pdo->exec('RELEASE SAVEPOINT ldb_rows');
        }
    }

    private function execute(int $rows, array $params): void
    {
        if (!isset($this->statements[$rows])) {
            if (count($this->statements) > 4) {
                $this->statements = [];
            }
            $this->statements[$rows] = $this->pdo->prepare(
                $this->prefix . implode(', ', array_fill(0, $rows, $this->placeholders)),
            );
        }
        try {
            $this->bind($this->statements[$rows], $params);
            $this->statements[$rows]->execute();
        } catch (\Throwable $e) {
            unset($this->statements[$rows]); // PHP 8.4 pdo_sqlite: a failed statement cannot be re-executed
            throw $e;
        }
    }

    private function bind(PDOStatement $statement, array $params): void
    {
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        foreach ($params as $i => $value) {
            if ($value instanceof BinaryValue) {
                $statement->bindValue($i + 1, $isSqlite ? $value->bytes : bin2hex($value->bytes), $isSqlite ? PDO::PARAM_LOB : PDO::PARAM_STR);
            } else {
                $statement->bindValue($i + 1, $value, $value === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            }
        }
    }
}
