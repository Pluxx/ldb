<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\SqlSrvDriver;
use Ldb\Http\ApiException;
use PHPUnit\Framework\TestCase;

/**
 * Database settings (db.info / db.alter) on SQL Server (env LDB_TEST_SQLSRV_DSN / _USER / _PASS, see
 * SqlSrvServer). Each test works on a throwaway database "ldb_dbs_<random>".
 */
final class SqlSrvDatabaseSettingsTest extends TestCase
{
    private array $params = [];
    private string $db = '';

    protected function setUp(): void
    {
        $params = SqlSrvServer::params(null);
        if ($params === null) {
            $this->markTestSkipped('Set LDB_TEST_SQLSRV_DSN/USER/PASS to run SQL Server integration tests');
        }
        $this->params = $params;
        $this->db = 'ldb_dbs_' . bin2hex(random_bytes(4));
        $d = $this->driver();
        $d->createDatabase($this->db, 'Latin1_General_100_CI_AS_SC_UTF8');
        $d->select($this->db, 'dbo');
        $d->pdo()->exec("CREATE TABLE t (id int PRIMARY KEY, v nvarchar(20)); INSERT INTO t VALUES (1, N'eins'), (2, N'zwei')");
    }

    private function driver(?string $db = null): SqlSrvDriver
    {
        $d = new SqlSrvDriver();
        $d->connect(['database' => $db] + $this->params);
        return $d;
    }

    protected function tearDown(): void
    {
        if ($this->params === []) {
            return;
        }
        gc_collect_cycles();
        $d = $this->driver();
        foreach ([$this->db, $this->db . '_renamed'] as $db) {
            $q = $d->quoteIdentifier($db);
            $d->pdo()->exec("IF DB_ID(N'$db') IS NOT NULL BEGIN ALTER DATABASE $q SET SINGLE_USER WITH ROLLBACK IMMEDIATE; DROP DATABASE $q; END");
        }
    }

    /** The server lists a session for a moment after the client has closed it: that of setUp() must go first. */
    private function infoWithoutClosedSessions(): array
    {
        gc_collect_cycles();
        $d = $this->driver();
        $deadline = microtime(true) + 5;
        do {
            $info = $d->databaseInfo($this->db);
        } while ($info['other_connections'] !== 0 && microtime(true) < $deadline && usleep(50000) === null);
        return $info;
    }

    public function testInfo(): void
    {
        $info = $this->infoWithoutClosedSessions();
        $this->assertSame('sqlsrv', $info['driver']);
        $s = $info['settings'];
        $this->assertSame('Latin1_General_100_CI_AS_SC_UTF8', $s['collation']);
        $this->assertContains($s['recovery_model'], ['SIMPLE', 'FULL', 'BULK_LOGGED']);
        $this->assertGreaterThanOrEqual(150, $s['compatibility_level']); // 2019+
        $this->assertSame('ONLINE', $s['state']);
        $this->assertSame('MULTI_USER', $s['user_access']);
        $this->assertFalse($s['read_only']);
        $this->assertGreaterThan(0, $info['size']);
        $this->assertSame(0, $info['other_connections']);
        $other = $this->driver($this->db);
        $this->assertSame(1, $this->driver()->databaseInfo($this->db)['other_connections'], $other->currentDatabase() . ' is in use');
        $this->expectException(ApiException::class);
        $this->driver()->databaseInfo($this->db . '_missing');
    }

    public function testCollationAndRenameWhileConnectedToTheDatabase(): void
    {
        $onDb = $this->driver($this->db); // alterDatabase moves to master first
        $this->assertSame($this->db, $onDb->currentDatabase());
        $plan = $onDb->alterDatabase($this->db, ['collation' => 'Latin1_General_100_CS_AS_SC_UTF8', 'rename' => $this->db . '_renamed']);
        $this->assertSame([
            'ALTER DATABASE [' . $this->db . '] COLLATE Latin1_General_100_CS_AS_SC_UTF8',
            'ALTER DATABASE [' . $this->db . '] MODIFY NAME = [' . $this->db . '_renamed]',
        ], $plan['sql']);
        $this->assertSame(['sqlsrv_exclusive'], $plan['warnings']);
        $info = $this->driver()->databaseInfo($this->db . '_renamed');
        $this->assertSame('Latin1_General_100_CS_AS_SC_UTF8', $info['settings']['collation']);
        $this->assertSame('zwei', $this->driver($this->db . '_renamed')->query('SELECT v FROM t WHERE id = 2', 1)['rows'][0][0]);
    }

    public function testRefusedWhileOtherSessionsUseTheDatabase(): void
    {
        $other = $this->driver($this->db);
        $other->pdo()->query('SELECT 1')->fetchAll();
        try {
            $this->driver()->alterDatabase($this->db, ['rename' => $this->db . '_renamed']);
            $this->fail('Expected in_use');
        } catch (ApiException $e) {
            $this->assertSame('in_use', $e->getErrorCode());
        }
        unset($other);
        try {
            $this->driver()->alterDatabase($this->db, ['collation' => 'Klingon_100_CI_AS']);
            $this->fail('unknown collation accepted');
        } catch (ApiException $e) {
            $this->assertSame('bad_request', $e->getErrorCode());
        }
    }
}
