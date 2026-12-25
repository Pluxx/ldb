<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\AbstractPdoDriver;
use Ldb\Db\MySqlDriver;
use Ldb\Db\PgSqlDriver;
use Ldb\Db\SqliteDriver;
use Ldb\Db\SqlSrvDriver;
use PHPUnit\Framework\TestCase;

/**
 * Two empty throwaway databases of one engine. Server engines use
 * LDB_TEST_{MYSQL,MARIADB,PGSQL,SQLSRV}_{DSN,USER,PASS}; SQLite always runs.
 */
abstract class TwoDatabasesTestCase extends TestCase
{
    protected string $engine = '';
    protected ?AbstractPdoDriver $source = null;
    protected ?AbstractPdoDriver $target = null;
    /** @var string[] databases, or files on SQLite */
    protected array $databases = [];

    /** @return array<string,array{0:string}> */
    public static function engines(): array
    {
        return ['mysql' => ['mysql'], 'mariadb' => ['mariadb'], 'pgsql' => ['pgsql'], 'sqlsrv' => ['sqlsrv'], 'sqlite' => ['sqlite']];
    }

    protected function tearDown(): void
    {
        $this->source = null;
        $this->target = null;
        gc_collect_cycles();
        foreach ($this->databases as $database) {
            if ($this->engine === 'sqlite') {
                unlink($database);
            } else {
                $this->connect(null)->dropDatabase($database);
            }
        }
    }

    protected function createDatabases(string $engine): void
    {
        $this->engine = $engine;
        for ($i = 0; $i < 2; $i++) {
            if ($engine === 'sqlite') {
                $this->databases[] = (string) tempnam(sys_get_temp_dir(), 'ldb_dump_');
                continue;
            }
            $name = 'dump_' . bin2hex(random_bytes(4));
            $this->connect(null)->createDatabase($name);
            $this->databases[] = $name;
        }
        [$this->source, $this->target] = array_map([$this, 'connect'], $this->databases);
    }

    protected function connect(?string $database): AbstractPdoDriver
    {
        if ($this->engine === 'sqlite') {
            $driver = new SqliteDriver();
            $driver->connect(['driver' => 'sqlite', 'file' => $database, 'options' => []]);
            return $driver;
        }
        if ($this->engine === 'sqlsrv') {
            $params = SqlSrvServer::params($database);
            $driver = new SqlSrvDriver();
        } else {
            $params = $this->serverParams('LDB_TEST_' . strtoupper($this->engine), $database);
            $driver = $this->engine === 'pgsql' ? new PgSqlDriver() : new MySqlDriver();
        }
        if ($params === null) {
            $this->markTestSkipped('Set LDB_TEST_' . strtoupper($this->engine) . '_DSN/USER/PASS to run this test');
        }
        $driver->connect($params);
        return $driver;
    }

    private function serverParams(string $prefix, ?string $database): ?array
    {
        $dsn = (string) getenv($prefix . '_DSN');
        if ($dsn === '') {
            return null;
        }
        preg_match('/host=([^;]+)/', $dsn, $host);
        preg_match('/port=(\d+)/', $dsn, $port);
        return [
            'host' => $host[1] ?? '127.0.0.1',
            'port' => $port[1] ?? null,
            'user' => (string) getenv($prefix . '_USER'),
            'password' => (string) getenv($prefix . '_PASS'),
            'database' => $database,
            'options' => [],
        ];
    }
}
