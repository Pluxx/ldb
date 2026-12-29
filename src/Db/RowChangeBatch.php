<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;

/** Row changes of one table, validated on construction and applied in one transaction (see AbstractPdoDriver::applyRowChanges()). */
final class RowChangeBatch
{
    private AbstractPdoDriver $db;
    private string $table;
    /** @var array<string,array> TableInfo columns by name */
    private array $columns;
    /** @var array<int,array{columns:string[],primary:bool}> column sets that identify a row */
    private array $rowKeys;
    /** @var array<int,array{op:string,key:array,values:array,sql:string,params:array}> */
    private array $plan = [];
    /** @var string[] display SQL per change */
    private array $displaySql = [];

    /** @param array $info TableInfo of $table */
    public function __construct(AbstractPdoDriver $db, string $table, array $info, array $changes)
    {
        $this->db = $db;
        $this->table = $table;
        $this->columns = array_column($info['columns'], null, 'name');
        $this->rowKeys = self::rowKeys($info);
        foreach (array_values($changes) as $i => $ch) {
            try {
                $this->plan[] = $this->planChange($ch);
            } catch (ApiException $e) {
                throw (new ApiException('Change ' . ($i + 1) . ': ' . $e->getMessage(), $e->getErrorCode(), $e->getHttpStatus(), null, $e))
                    ->withDetails(['index' => $i, 'op' => is_array($ch) ? (string) ($ch['op'] ?? '') : '']);
            }
        }
        foreach ($this->plan as $change) {
            $this->displaySql[] = $db->renderDisplaySql($change['sql'], $change['params']);
        }
    }

    public function preview(): array
    {
        return ['sql' => $this->displaySql, 'affected' => [], 'insert_ids' => [], 'executed' => false];
    }

    public function apply(): array
    {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        $affected = [];
        $ids = [];
        $i = 0;
        $isUndone = true;
        try {
            foreach ($this->plan as $i => $change) {
                if ($change['op'] === 'insert') {
                    $r = $this->db->insertRow($this->table, $change['values']);
                    $affected[] = (int) $r['affected'];
                    $ids[] = $r['insert_id'];
                } else {
                    $affected[] = $this->changeOneRow($change);
                    $ids[] = null;
                }
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                    $isUndone = !$this->db instanceof MySqlDriver || !$this->db->isRollbackIncomplete();
                } catch (\Throwable $ignored) {
                    // connection lost: the server rolls back by itself
                }
            }
            $this->db->forgetTableInfo();
            throw $this->failure($i, $e, $isUndone);
        }
        $this->db->forgetTableInfo();
        return ['sql' => $this->displaySql, 'affected' => $affected, 'insert_ids' => $ids, 'executed' => true];
    }

    /** Run an update or delete, which must match exactly one row. */
    private function changeOneRow(array $change): int
    {
        $n = $this->db->runWrite($change['sql'], $change['params']);
        if ($n === 0 && $change['op'] === 'update') {
            // Engines report changed (not matched) rows: an UPDATE writing the current
            // values reports 0. Tell that apart from a row that is gone.
            $params = [];
            $where = $this->db->keyWhere($this->db->cellValues($this->table, $change['key']), $params);
            $n = (int) $this->db->fetchValue('SELECT COUNT(*) FROM ' . $this->db->quoteTable($this->table) . $where, $params);
        }
        if ($n === 0) {
            throw new ApiException('Row not found (it was changed or deleted in the meantime); nothing was changed', 'stale_row', 409);
        }
        if ($n > 1) {
            throw new ApiException('Row key matches more than one row; nothing was changed', 'ambiguous_key', 409);
        }
        return $n;
    }

    /** Database and API errors get the position of the failed change; anything else stays as it is. */
    private function failure(int $i, \Throwable $e, bool $isUndone): \Throwable
    {
        $op = $this->plan[$i]['op'] ?? '';
        $sql = $this->displaySql[$i] ?? null;
        $message = 'Change ' . ($i + 1) . ' of ' . count($this->plan) . ' (' . strtoupper($op) . ') failed, '
            . ($isUndone ? 'all changes were rolled back' : 'the changes before it stay, as the table has no transactions (e.g. MyISAM)') . ': ' . $e->getMessage();
        if ($e instanceof ApiException) {
            $wrapped = new ApiException($message, $e->getErrorCode(), $e->getHttpStatus(), $sql, $e);
        } elseif ($e instanceof \PDOException) {
            $wrapped = ApiException::dbError($message, $sql, $e);
        } else {
            return $e;
        }
        return $wrapped->withDetails(['index' => $i, 'op' => $op]);
    }

    /**
     * Column sets that identify a row: the primary key, then every unique index.
     * @return array<int,array{columns:string[],primary:bool}>
     */
    private static function rowKeys(array $info): array
    {
        $out = [];
        $pk = AbstractPdoDriver::primaryKeyOf($info);
        if ($pk) {
            $out[] = ['columns' => array_map('strval', $pk), 'primary' => true];
        }
        foreach ($info['indexes'] ?? [] as $ix) {
            if (empty($ix['primary']) && !empty($ix['unique']) && !empty($ix['columns'])) {
                $out[] = ['columns' => array_map('strval', (array) $ix['columns']), 'primary' => false];
            }
        }
        return $out;
    }

    /**
     * Validate one change and build its prepared statement.
     * @param mixed $ch
     * @return array{op:string,key:array,values:array,sql:string,params:array}
     */
    private function planChange($ch): array
    {
        if (!is_array($ch)) {
            throw new ApiException('Each change must be an object', 'bad_request', 400);
        }
        $op = strtolower((string) ($ch['op'] ?? ''));
        $values = [];
        $key = [];
        switch ($op) {
            case 'insert':
                $values = $this->values($ch);
                [$sql, $params] = $this->db->buildInsertSql($this->table, $values);
                break;
            case 'update':
                $values = $this->values($ch);
                if (!$values) {
                    throw new ApiException('Nothing to update', 'bad_request', 400);
                }
                $key = $this->rowKey($ch);
                [$sql, $params] = $this->db->buildUpdateSql($this->table, $key, $values);
                break;
            case 'delete':
                $key = $this->rowKey($ch);
                [$sql, $params] = $this->db->buildDeleteSql($this->table, $key);
                break;
            default:
                throw new ApiException('Unknown operation: ' . $op, 'bad_request', 400);
        }
        return ['op' => $op, 'key' => $key, 'values' => $values, 'sql' => $sql, 'params' => $params];
    }

    private function values(array $ch): array
    {
        $values = $ch['values'] ?? [];
        if (!is_array($values) || ($values !== [] && array_keys($values) === range(0, count($values) - 1))) {
            throw new ApiException('values must be an object', 'bad_request', 400);
        }
        return $this->checkedCells($values);
    }

    private function rowKey(array $ch): array
    {
        $key = $ch['key'] ?? null;
        if (!is_array($key) || $key === []) {
            throw new ApiException('A row key is required', 'bad_request', 400);
        }
        $key = $this->checkedCells($key);
        foreach ($this->rowKeys as $rowKey) {
            if (self::covers($key, $rowKey)) {
                return $key;
            }
        }
        throw new ApiException($this->rowKeys ? 'The row key must contain the full primary key (or a unique key)' : 'The table has no primary or unique key; rows cannot be identified', 'bad_request', 400);
    }

    /** @param array{columns:string[],primary:bool} $rowKey */
    private static function covers(array $key, array $rowKey): bool
    {
        foreach ($rowKey['columns'] as $column) {
            // primary-key columns are never NULL; a unique index only identifies non-NULL tuples
            if (!array_key_exists($column, $key) || ($key[$column] === null && !$rowKey['primary'])) {
                return false;
            }
        }
        return true;
    }

    /** Column => scalar|null map with known column names only. */
    private function checkedCells(array $cells): array
    {
        $out = [];
        foreach ($cells as $col => $val) {
            $col = (string) $col;
            if (!isset($this->columns[$col])) {
                throw new ApiException('Unknown column: ' . $col, 'bad_request', 400);
            }
            if ($val !== null && !is_scalar($val)) {
                throw new ApiException('Invalid value for column ' . $col . ' (binary, array and object values cannot be written here)', 'bad_request', 400);
            }
            $out[$col] = $val;
        }
        return $out;
    }
}
