<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\SqlSrvDriver;
use Ldb\Http\ApiException;
use Ldb\Privileges\PrivilegeManager;
use PHPUnit\Framework\TestCase;

/**
 * SQL Server privilege manager against a live server. Env: LDB_TEST_SQLSRV_DSN / _USER / _PASS (the
 * login needs sysadmin, e.g. sa). Creates a throwaway database "ldb_priv_<random>" and login.
 */
final class PrivilegesSqlSrvTest extends TestCase
{
    private static ?SqlSrvDriver $d = null;
    private static ?PrivilegeManager $m = null;
    private static array $params = [];
    private static string $db = '';
    private static string $user = '';

    public static function setUpBeforeClass(): void
    {
        self::$d = null;
        $params = SqlSrvServer::params(null);
        if ($params === null) {
            return;
        }
        self::$params = $params;
        $d = new SqlSrvDriver();
        $d->connect($params);
        $rand = bin2hex(random_bytes(4));
        self::$db = 'ldb_priv_' . $rand;
        self::$user = 'ldb_t]é_' . $rand; // "]" exercises bracket quoting
        $d->createDatabase(self::$db, 'Latin1_General_100_CI_AS_SC_UTF8');
        $d->select(self::$db, 'dbo');
        $d->pdo()->exec('CREATE TABLE dbo.customers (id int PRIMARY KEY, name nvarchar(50), email nvarchar(50))');
        $d->pdo()->exec('CREATE SCHEMA sales');
        $d->pdo()->exec('CREATE TABLE sales.orders (id int PRIMARY KEY, total decimal(10, 2))');
        $d->saveUser(self::$user, null, 'Secret-pw-1!', [], true);
        self::$d = $d;
        self::$m = PrivilegeManager::for($d);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$d === null) {
            return;
        }
        self::$m = null;
        self::$d = null;
        gc_collect_cycles();
        $d = new SqlSrvDriver();
        $d->connect(self::$params);
        foreach ([SqlSrvServer::DATABASE, self::$db] as $db) {
            try {
                $d->select($db, 'dbo');
                $d->pdo()->exec("DECLARE @u sysname = (SELECT dp.name FROM sys.database_principals dp JOIN sys.server_principals sp ON sp.sid = dp.sid WHERE sp.name = N'"
                    . str_replace("'", "''", self::$user) . "'); IF @u IS NOT NULL EXEC (N'DROP USER ' + QUOTENAME(@u))");
            } catch (\Throwable $e) {
            }
        }
        $d->select('master', 'dbo');
        try {
            $d->pdo()->exec('DROP LOGIN ' . $d->quoteIdentifier(self::$user));
        } catch (\Throwable $e) {
        }
        $d->pdo()->exec('ALTER DATABASE ' . $d->quoteIdentifier(self::$db) . ' SET SINGLE_USER WITH ROLLBACK IMMEDIATE');
        $d->dropDatabase(self::$db);
    }

    protected function setUp(): void
    {
        if (self::$d === null) {
            $this->markTestSkipped('Set LDB_TEST_SQLSRV_DSN/USER/PASS to run SQL Server integration tests');
        }
        self::$d->select(self::$db, 'dbo');
    }

    private function applyOk(array $changes): array
    {
        $r = self::$m->apply(self::$user, null, $changes, false);
        $this->assertSame(0, $r['failed'], json_encode($r['results']));
        return $r;
    }

    private function read(?string $db = null): array
    {
        return self::$m->read(self::$user, null, $db ?? self::$db);
    }

    public function testNewLoginHasAUserInTheCurrentDatabase(): void
    {
        $s = $this->read();
        $this->assertTrue($s['account']['exists']);
        $this->assertFalse($s['account']['locked']);
        $this->assertFalse($s['self']);
        $this->assertSame(self::$db, $s['current_database']);
        $this->assertSame([self::$db => self::$user], $s['db_users']);
        // CREATE USER grants CONNECT on the database
        $this->assertSame([['db' => self::$db, 'privileges' => ['CONNECT'], 'denied' => []]], $s['databases']);
        $this->assertSame([], $s['tables']);
        $this->assertContains('sysadmin', array_column($s['roles']['available'], 'name'));
        $this->assertContains('db_datareader', array_column($s['db_roles'][self::$db]['available'], 'name'));
    }

    public function testGrantDenyRevokeOnEveryLevel(): void
    {
        $db = self::$db;
        $changes = [
            'databases' => [['db' => $db, 'add' => ['SELECT'], 'deny' => ['DELETE']]],
            'schemas' => [['db' => $db, 'schema' => 'sales', 'add' => ['EXECUTE']]],
            'tables' => [['db' => $db, 'schema' => 'dbo', 'table' => 'customers', 'add' => ['INSERT']]],
            'columns' => [['db' => $db, 'schema' => 'dbo', 'table' => 'customers', 'column' => 'name', 'add' => ['UPDATE']]],
        ];
        $this->assertSame(5, $this->applyOk($changes)['executed']);
        $s = $this->read();
        $this->assertSame([['db' => $db, 'privileges' => ['CONNECT', 'SELECT'], 'denied' => ['DELETE']]], self::sorted($s['databases']));
        $this->assertSame([['db' => $db, 'schema' => 'sales', 'privileges' => ['EXECUTE'], 'denied' => []]], $s['schemas']);
        $this->assertSame([['db' => $db, 'schema' => 'dbo', 'table' => 'customers', 'privileges' => ['INSERT'], 'denied' => []]], $s['tables']);
        $this->assertSame([['db' => $db, 'schema' => 'dbo', 'table' => 'customers', 'column' => 'name', 'privileges' => ['UPDATE'], 'denied' => []]], $s['columns']);

        // the grants listing replays exactly: the column grant stays a column grant
        $q = self::$d->quoteIdentifier(self::$user);
        $grants = self::$d->userGrants(self::$user, null);
        $this->assertContains('GRANT UPDATE ([name]) ON [dbo].[customers] TO ' . $q . ';', $grants);
        $this->assertContains('GRANT INSERT ON [dbo].[customers] TO ' . $q . ';', $grants);
        $this->assertContains('GRANT EXECUTE ON SCHEMA::[sales] TO ' . $q . ';', $grants);
        $this->assertContains('DENY DELETE TO ' . $q . ';', $grants);

        // applying the same changes again is a no-op
        $this->assertSame([], self::$m->plan(self::$user, null, $changes)['statements']);

        $this->applyOk([
            'databases' => [['db' => $db, 'remove' => ['SELECT', 'DELETE']]],
            'schemas' => [['db' => $db, 'schema' => 'sales', 'remove' => ['EXECUTE']]],
            'tables' => [['db' => $db, 'schema' => 'dbo', 'table' => 'customers', 'remove' => ['INSERT']]],
            'columns' => [['db' => $db, 'schema' => 'dbo', 'table' => 'customers', 'column' => 'name', 'remove' => ['UPDATE']]],
        ]);
        $s = $this->read();
        $this->assertSame([['db' => $db, 'privileges' => ['CONNECT'], 'denied' => []]], $s['databases']);
        foreach (['schemas', 'tables', 'columns'] as $k) {
            $this->assertSame([], $s[$k], $k);
        }
    }

    public function testRolesAndLock(): void
    {
        $db = self::$db;
        $this->applyOk([
            'server_roles' => ['add' => ['dbcreator']],
            'db_roles' => [['db' => $db, 'add' => ['db_datareader']]],
            'account' => ['lock' => true],
        ]);
        $s = $this->read();
        $this->assertSame(['dbcreator'], array_column($s['roles']['granted'], 'name'));
        $this->assertSame(['db_datareader'], array_column($s['db_roles'][$db]['granted'], 'name'));
        $this->assertTrue($s['account']['locked']);

        $this->applyOk([
            'server_roles' => ['remove' => ['dbcreator']],
            'db_roles' => [['db' => $db, 'remove' => ['db_datareader']]],
            'account' => ['unlock' => true],
        ]);
        $s = $this->read();
        $this->assertSame([], $s['roles']['granted']);
        $this->assertSame([], $s['db_roles'][$db]['granted']);
        $this->assertFalse($s['account']['locked']);
    }

    public function testDatabaseUserInAnotherDatabase(): void
    {
        $other = SqlSrvServer::DATABASE;
        SqlSrvServer::driver(); // creates the database when missing
        $s = $this->read($other);
        $this->assertSame([$other => null], $s['db_users']);
        try {
            self::$m->plan(self::$user, null, ['tables' => [['db' => $other, 'table' => 'x', 'add' => ['SELECT']]]]);
            $this->fail('grant without a database user accepted');
        } catch (ApiException $e) {
            $this->assertSame('bad_request', $e->getErrorCode());
        }
        self::$d->select(self::$db, 'dbo');
        $this->applyOk(['create_db_user' => ['db' => $other], 'databases' => [['db' => $other, 'add' => ['SELECT']]]]);
        $this->assertSame(self::$db, self::$d->currentDatabase(), 'apply restores the database');
        $s = $this->read($other);
        $this->assertSame([$other => self::$user], $s['db_users']);
        $this->assertSame([['db' => $other, 'privileges' => ['CONNECT', 'SELECT'], 'denied' => []]], self::sorted($s['databases']));
    }

    public function testCreateAndDropDatabaseRole(): void
    {
        $role = 'ldb_role_' . bin2hex(random_bytes(3));
        $run = self::$m->run(self::$m->createRole($role, null));
        $this->assertSame(0, $run['failed'], json_encode($run['results']));
        $this->assertContains($role, array_column($this->read()['db_roles'][self::$db]['available'], 'name'));
        $this->applyOk(['db_roles' => [['db' => self::$db, 'add' => [$role]]]]);
        $this->assertSame([$role], array_column($this->read()['db_roles'][self::$db]['granted'], 'name'));
        $this->applyOk(['db_roles' => [['db' => self::$db, 'remove' => [$role]]]]);
        $run = self::$m->run(self::$m->dropRole($role, null));
        $this->assertSame(0, $run['failed'], json_encode($run['results']));
        $this->assertNotContains($role, array_column($this->read()['db_roles'][self::$db]['available'], 'name'));
    }

    public function testRenameLogin(): void
    {
        $new = self::$user . '_r';
        $this->applyOk(['rename' => ['user' => $new]]);
        $this->assertTrue(self::$m->read($new, null, self::$db)['account']['exists']);
        $this->assertFalse($this->read()['account']['exists']);
        $r = self::$m->apply($new, null, ['rename' => ['user' => self::$user]], false);
        $this->assertSame(0, $r['failed'], json_encode($r['results']));
        $this->assertTrue($this->read()['account']['exists']);
    }

    public function testSelfLockoutNeedsConfirmation(): void
    {
        $self = (string) self::$d->pdo()->query('SELECT SUSER_SNAME()')->fetchColumn();
        $plan = self::$m->plan($self, null, ['server_roles' => ['remove' => ['sysadmin']]]);
        $this->assertTrue($plan['self']);
        $this->assertSame(['revoke_admin'], $plan['self_lockout']);
        try {
            self::$m->apply($self, null, ['server_roles' => ['remove' => ['sysadmin']]], false);
            $this->fail('self lockout applied without confirmation');
        } catch (ApiException $e) {
            $this->assertSame('self_lockout', $e->getErrorCode());
        }
    }

    /** @param array<int,array<string,mixed>> $rows */
    private static function sorted(array $rows): array
    {
        foreach ($rows as &$r) {
            sort($r['privileges']);
            sort($r['denied']);
        }
        return $rows;
    }
}
