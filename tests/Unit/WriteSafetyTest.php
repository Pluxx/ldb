<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit;

use Ldb\Config;
use Ldb\Http\Request;
use Ldb\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * What must not change data: exported queries, also on a connection that may write, and structure
 * changes that fail halfway.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class WriteSafetyTest extends TestCase
{
    private string $dir;
    private ?string $csrf = null;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite missing');
        }
        $this->dir = sys_get_temp_dir() . '/ldb_write_safety_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/db', 0700, true);
        $this->file()->exec('CREATE TABLE t (id INTEGER PRIMARY KEY); INSERT INTO t VALUES (1), (2)');
        $_SESSION = [];
        $_COOKIE = [];
        $this->call('auth.status');
        $this->call('auth.login', ['driver' => 'sqlite', 'file' => $this->dir . '/db/x.sqlite']);
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testReadingQueryPasses(): void
    {
        $this->assertSame(200, $this->call('export.check', ['query' => 'SELECT * FROM t;'])[0]);
        $this->assertSame(200, $this->call('export.download', ['format' => 'json', 'options' => ['query' => 'SELECT * FROM t;']])[0]);
        $this->assertSame(400, $this->call('export.check', ['query' => 'SELECT * FROM missing'])[0]);
    }

    /** @dataProvider writingExports */
    public function testWritingExportIsRefused(array $options, int $expectedStatus): void
    {
        $this->assertSame($expectedStatus, $this->call('export.download', ['format' => 'json', 'tables' => ['t'], 'options' => $options])[0]);
        if (isset($options['query'])) {
            $this->assertSame($expectedStatus, $this->call('export.check', $options)[0]);
        }
        $this->assertSame(2, (int) $this->file()->query('SELECT COUNT(*) FROM t')->fetchColumn());
    }

    /** @return array<string,array{0:array<string,string>,1:int}> */
    public function writingExports(): array
    {
        return [
            'delete' => [['query' => 'DELETE FROM t RETURNING id'], 403],
            'behind a CTE' => [['query' => 'WITH x AS (SELECT 1) DELETE FROM t'], 403],
            'second statement' => [['query' => 'SELECT 1; DELETE FROM t'], 403],
            'only the first of several would be exported' => [['query' => 'SELECT 1; SELECT 2'], 400],
            'in the row filter' => [['where' => '1 = 1; DELETE FROM t'], 403],
        ];
    }

    public function testFailedStructureChangeIsUndone(): void
    {
        $this->file()->exec('CREATE TABLE u (v TEXT); INSERT INTO u VALUES (\'a\'), (\'a\')');
        $changes = ['add' => [['name' => 'n', 'type' => 'INT', 'nullable' => true]], 'add_index' => [['name' => 'uq', 'columns' => ['v'], 'unique' => true]]];

        [$status, $body] = $this->call('table.alter', ['db' => 'main', 'table' => 'u', 'changes' => $changes]);

        $this->assertSame([400, 'db_error'], [$status, $body['error']['code']]);
        $this->assertSame(['v'], array_column($this->file()->query('PRAGMA table_info(u)')->fetchAll(\PDO::FETCH_ASSOC), 'name'));
    }

    private function file(): \PDO
    {
        return new \PDO('sqlite:' . $this->dir . '/db/x.sqlite', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /** @return array{0:int,1:mixed} */
    private function call(string $action, array $params = []): array
    {
        if (session_status() !== PHP_SESSION_ACTIVE && session_id() !== '') {
            $_COOKIE[session_name()] = session_id();
        }
        $config = new Config([
            'sqlite_paths' => [$this->dir . '/db'],
            'sqlite_allow_no_password' => true,
            'rate_limit_dir' => $this->dir . '/rl',
        ]);
        $headers = ['Content-Type' => 'application/json'] + ($this->csrf === null ? [] : ['X-CSRF-Token' => $this->csrf]);
        $r = (new Kernel($config))->handle(new Request('POST', ['action' => $action], $params, $headers, [], ['REMOTE_ADDR' => '203.0.113.7']));
        $body = $action === 'export.download' ? null : json_decode((string) $r->body(), true);
        $this->csrf = $body['data']['csrf'] ?? $this->csrf;
        return [$r->status(), $body];
    }
}
