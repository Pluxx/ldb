<?php

declare(strict_types=1);

namespace Ldb\Sql;

use Ldb\Db\DriverInterface;
use Ldb\Http\ApiException;

/**
 * Runs a read (e.g. table.browse) that sql.cancel may interrupt, and reports the interruption
 * as ApiException code `cancelled` (HTTP 409) instead of a database error.
 *
 * A cancel shows up either as a PDOException (MySQL 1317, PostgreSQL 57014, SQL Server: the
 * session is gone) or, when the engine let the statement finish anyway (MySQL: an interrupted
 * SLEEP() returns 1), as a run flagged by sql.cancel. Both end in `cancelled`.
 */
final class CancellableRun
{
    /**
     * @template T
     * @param callable():T $work
     * @param callable():bool $isCancelled  true once sql.cancel flagged the run
     * @return T
     * @throws ApiException code `cancelled` when the run was stopped
     */
    public static function run(DriverInterface $db, callable $work, callable $isCancelled)
    {
        try {
            $result = $work();
        } catch (\PDOException $e) {
            if ((new ScriptRunner($db, $isCancelled))->isCancellation($e)) {
                throw self::cancelled($e);
            }
            throw $e;
        }
        if ($isCancelled()) {
            throw self::cancelled(null);
        }
        return $result;
    }

    public static function cancelled(?\Throwable $previous): ApiException
    {
        return new ApiException('Query cancelled', 'cancelled', 409, null, $previous);
    }
}
