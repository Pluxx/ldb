<?php

declare(strict_types=1);

namespace Ldb\Import;

use Ldb\Db\ColumnKind;
use Ldb\Db\DriverInterface;
use PDO;
use PDOStatement;

/**
 * Inserts rows with multi-row INSERTs. When a batch fails, its rows are inserted one by one so that
 * only the bad ones are lost. Collects the errors and gives up after $maxErrors.
 */
final class BatchInserter
{
    private PDO $pdo;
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

    /** @param array<int,array> $columns TableInfo columns of $table, in the order of the row values */
    public function __construct(DriverInterface $db, string $table, array $columns, int $batchSize, int $maxErrors)
    {
        $n = count($columns);
        $id = $db::id();
        $paramLimit = $id === 'sqlite' ? 999 : ($id === 'sqlsrv' ? 2000 : 60000);
        $this->batchSize = max(1, min($batchSize, intdiv($paramLimit, $n)));
        $this->maxErrors = $maxErrors;
        $this->pdo = $db->pdo();
        $this->prefix = 'INSERT INTO ' . $db->quoteTable($table)
            . ' (' . implode(', ', array_map([$db, 'quoteIdentifier'], array_column($columns, 'name'))) . ')'
            . ($id === 'pgsql' && array_filter($columns, [ColumnKind::class, 'isAlwaysIdentity']) ? ' OVERRIDING SYSTEM VALUE' : '') . ' VALUES ';
        $this->placeholders = '(' . implode(', ', array_map(static fn(array $c): string => self::placeholder($id, ColumnKind::of($id, $c)), $columns)) . ')';
        if ($id === 'sqlsrv' && in_array(true, array_column($columns, 'auto_increment'), true)) {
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

    /** Call before the first add() and, in any case, finish() after the last flush(). */
    public function start(): void
    {
        if ($this->identityInsert !== null) {
            $this->pdo->exec($this->identityInsert . ' ON');
        }
    }

    public function finish(): void
    {
        if ($this->identityInsert !== null) {
            $this->pdo->exec($this->identityInsert . ' OFF');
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

    /** All rows in one statement and (unless the caller has one open) one transaction. */
    private function insertBatch(array $batch): void
    {
        $own = !$this->pdo->inTransaction();
        $flat = [];
        foreach ($batch as [, $values]) {
            foreach ($values as $v) {
                $flat[] = $v;
            }
        }
        try {
            if ($own) {
                $this->pdo->beginTransaction();
            }
            $this->execute(count($batch), $flat);
            if ($own) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $this->rows += count($batch);
    }

    private function insertOneByOne(array $batch): void
    {
        foreach ($batch as [$line, $values]) {
            try {
                $this->execute(1, $values);
                $this->rows++;
            } catch (\Throwable $e) {
                $this->reject($line, $e->getMessage());
                if ($this->aborted) {
                    return;
                }
            }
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
