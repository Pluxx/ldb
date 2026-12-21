<?php

declare(strict_types=1);

namespace Ldb\Controller;

use Ldb\Db\DriverInterface;
use Ldb\Http\ApiException;
use Ldb\Sql\RunRegistry;
use Ldb\Stats\TableStats;

/**
 * Statistics tab of a table (route …/t/{table}/stats): health panel and column profile.
 * Read-only queries only (allowed on read-only connections). The profile honours the
 * connection's query timeout and can be stopped via sql.cancel with the same `run_id`.
 */
final class TableStatsController extends AbstractController
{
    /** Health panel: cheap catalog queries only (sizes, counters, timestamps, headroom, warnings). */
    public function health(): array
    {
        return TableStats::for($this->dbWithDatabase())->health($this->table());
    }

    /**
     * Column profile. Params: full (bool, skip sampling), columns (string[] subset), run_id.
     * @return array{rows:int,estimate:?int,sample:array,columns:array,is_view:bool,threshold:int,time_ms:float}
     */
    public function profile(): array
    {
        $db = $this->dbWithDatabase();
        $opts = [
            'full' => $this->request->bool('full'),
            'columns' => $this->stringList('columns', false),
            'threshold' => $this->threshold(),
        ];
        return $this->tracked($db, function (array $opts) use ($db): array {
            return TableStats::for($db)->profile($this->table(), $opts);
        }, $opts);
    }

    /** Top values and histogram of one column. Params: column, full, run_id. */
    public function profileColumn(): array
    {
        $db = $this->dbWithDatabase();
        $column = $this->request->string('column');
        $opts = ['full' => $this->request->bool('full'), 'threshold' => $this->threshold()];
        return $this->tracked($db, function (array $opts) use ($db, $column): array {
            return TableStats::for($db)->columnDetail($this->table(), $column, $opts);
        }, $opts);
    }

    private function threshold(): int
    {
        return max(0, $this->config->int('stats_sample_rows', 100000));
    }

    /**
     * Run $fn registered under the request's run_id (RunRegistry, like sql.execute) so that
     * sql.cancel can stop it; a cancelled run answers 409 `cancelled`.
     */
    private function tracked(DriverInterface $db, callable $fn, array $opts): array
    {
        $runId = $this->request->optString('run_id');
        if ($runId !== null && $runId !== '' && !RunRegistry::isValidRunId($runId)) {
            throw ApiException::badRequest('Invalid parameter: run_id');
        }
        // Like sql.execute: statements are bounded by query_timeout where the engine has one
        // (not SQLite), and the user can stop the run (sql.cancel) where the engine can cancel.
        @set_time_limit(0);
        $run = null;
        if ($runId !== null && $runId !== '') {
            try {
                $backend = $db->backendId();
            } catch (\Throwable $e) {
                $backend = null;
            }
            if ($backend !== null && $backend !== '') {
                $dir = $this->config->get('run_registry_dir');
                $registry = new RunRegistry(is_string($dir) && $dir !== '' ? $dir : null);
                $sid = $this->session->id();
                if ($registry->register($sid, $runId, ['driver' => $db::id(), 'backend' => $backend, 'conn' => $this->connId()])) {
                    $run = [$registry, $sid, $runId];
                }
            }
        }
        $cancelled = static fn(): bool => $run !== null && $run[0]->isCancelled($run[1], $run[2]);
        $start = microtime(true);
        try {
            $result = $fn($opts + ['interrupted' => $cancelled]);
        } catch (\PDOException $e) {
            if ($cancelled()) {
                throw new ApiException('Query cancelled', 'cancelled', 409, null, $e);
            }
            throw ApiException::dbError($e->getMessage(), null, $e);
        } finally {
            if ($run !== null) {
                $run[0]->remove($run[1], $run[2]);
            }
        }
        $result['threshold'] = $opts['threshold'];
        $result['time_ms'] = self::elapsedMs($start);
        return $result;
    }
}
