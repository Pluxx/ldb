<?php

declare(strict_types=1);

namespace Ldb\Controller;

use Ldb\Auth\SessionManager;
use Ldb\Config;
use Ldb\Db\DriverFactory;
use Ldb\Db\DriverInterface;
use Ldb\Http\ApiException;
use Ldb\Http\Request;
use Ldb\Sql\RunRegistry;

/**
 * Shared plumbing for API controllers: connection lookup, driver creation, parameter helpers.
 * Controller actions return plain data (wrapped as {"ok":true,"data":…}) or a Response.
 */
abstract class AbstractController
{
    protected Config $config;
    protected SessionManager $session;
    protected DriverFactory $factory;
    protected Request $request;
    private ?DriverInterface $driver = null;

    public function __construct(Config $config, SessionManager $session, DriverFactory $factory, Request $request)
    {
        $this->config = $config;
        $this->session = $session;
        $this->factory = $factory;
        $this->request = $request;
    }

    /** Connection id from the request; falls back to the only connection if there is just one. */
    protected function connId(): string
    {
        $conn = $this->request->optString('conn');
        if ($conn !== null) {
            return $conn;
        }
        $ids = $this->session->connectionIds();
        if (count($ids) === 1) {
            return $ids[0];
        }
        throw ApiException::badRequest('Missing parameter: conn');
    }

    /** Account name of the request; '' is the anonymous account of MySQL and MariaDB. */
    protected function accountName(): string
    {
        return $this->request->param('user') === '' ? '' : $this->request->string('user');
    }

    /**
     * Connected driver for the request's connection, with db/schema selected when given.
     */
    protected function db(bool $selectDatabase = true): DriverInterface
    {
        if ($this->driver !== null) {
            return $this->driver;
        }
        $params = $this->session->connectionParams($this->connId());
        if ($params === null) {
            throw ApiException::authRequired('Unknown or expired connection');
        }
        $db = $this->factory->connect($params);
        if ($selectDatabase) {
            $database = $this->request->optString('db');
            $schema = $this->request->optString('schema');
            if ($database !== null || $schema !== null) {
                $db->select($database, $schema);
            }
        }
        return $this->driver = $db;
    }

    /** Whether the request's connection is read-only (login choice, preset or global config). */
    protected function isReadOnly(): bool
    {
        $params = $this->session->connectionParams($this->connId());
        if ($params === null) {
            throw ApiException::authRequired('Unknown or expired connection');
        }
        return $this->factory->isReadOnly($params);
    }

    /** Like db() but requires the `db` parameter. */
    protected function dbWithDatabase(): DriverInterface
    {
        $this->request->string('db');
        return $this->db();
    }

    protected function table(): string
    {
        return $this->request->string('table');
    }

    /** @return string[] list of table names from param $name (array or JSON) */
    protected function stringList(string $name, bool $required = true): array
    {
        $list = array_values(array_filter(
            array_map(static fn($v): string => is_scalar($v) ? (string) $v : '', $this->request->arr($name)),
            static fn(string $v): bool => $v !== '',
        ));
        if ($required && $list === []) {
            throw ApiException::badRequest("Missing parameter: $name");
        }
        return $list;
    }

    protected function requireCapability(DriverInterface $db, string $cap): void
    {
        $caps = $db->capabilities();
        if (empty($caps[$cap])) {
            throw ApiException::unsupported();
        }
    }

    protected static function elapsedMs(float $start): float
    {
        return round((microtime(true) - $start) * 1000, 2);
    }

    /** Multibyte-safe preview of a string (never cuts inside a UTF-8 sequence). */
    protected static function preview(string $s, int $max = 200): string
    {
        if (mb_strlen($s, 'UTF-8') <= $max) {
            return $s;
        }
        return mb_substr($s, 0, $max, 'UTF-8') . '…';
    }

    /**
     * Run a list of statements (DDL builders): all or nothing, except on MySQL, which commits every
     * DDL statement. There the error details tell how many of the statements stay applied.
     * @throws ApiException db_error with the failed SQL
     */
    protected function runStatements(DriverInterface $db, array $sqls): void
    {
        $sqls = array_values($sqls);
        // a rebuild of an SQLite table brings its own BEGIN and COMMIT; SQL Server can nest them
        $isAtomic = $db::id() !== 'mysql' && ($db::id() === 'sqlsrv' || preg_grep('/^\s*(BEGIN|PRAGMA)\b/i', $sqls) === []);
        if ($isAtomic) {
            $db->pdo()->beginTransaction();
        }
        foreach ($sqls as $i => $sql) {
            try {
                // Through the driver (not raw PDO) so drivers can recover from failed multi-step DDL.
                $db->query($sql, 0);
            } catch (\PDOException $e) {
                if ($isAtomic) {
                    $db->pdo()->rollBack();
                }
                $error = ApiException::dbError($e->getMessage(), $sql, $e);
                throw $db::id() === 'mysql' && $i > 0 ? $error->withDetails(['applied' => $i, 'total' => count($sqls)]) : $error;
            }
        }
        if ($isAtomic) {
            $db->pdo()->commit();
        }
    }

    // ------------------------------------------------------------ cancellable runs (sql.cancel)

    protected function runId(): ?string
    {
        $runId = $this->request->optString('run_id');
        if ($runId === null || $runId === '') {
            return null;
        }
        if (!RunRegistry::isValidRunId($runId)) {
            throw ApiException::badRequest('Invalid parameter: run_id');
        }
        return $runId;
    }

    protected function runRegistry(): RunRegistry
    {
        $dir = $this->config->get('run_registry_dir');
        return new RunRegistry(is_string($dir) && $dir !== '' ? $dir : null);
    }

    /**
     * Register the backend running this request's statements (no-op without run_id or when
     * the engine cannot cancel). @return array{0:RunRegistry,1:string,2:string}|null
     */
    protected function startRun(DriverInterface $db, ?string $runId): ?array
    {
        if ($runId === null) {
            return null;
        }
        try {
            $backend = $db->backendId();
        } catch (\Throwable $e) {
            $backend = null;
        }
        if ($backend === null || $backend === '') {
            return null;
        }
        $registry = $this->runRegistry();
        $sid = $this->session->id();
        $ok = $registry->register($sid, $runId, ['driver' => $db::id(), 'backend' => $backend, 'conn' => $this->connId()]);
        if (!$ok) {
            return null;
        }
        // Also after a fatal error (memory limit), unlike endRun(): the backend id would be reused.
        register_shutdown_function(static function () use ($registry, $sid, $runId): void {
            $registry->remove($sid, $runId);
        });
        return [$registry, $sid, $runId];
    }

    /** @param array{0:RunRegistry,1:string,2:string}|null $run */
    protected function runCancelled(?array $run): bool
    {
        return $run !== null && $run[0]->isCancelled($run[1], $run[2]);
    }

    /** @param array{0:RunRegistry,1:string,2:string}|null $run */
    protected function endRun(?array $run): void
    {
        if ($run !== null) {
            $run[0]->remove($run[1], $run[2]);
        }
    }
}
