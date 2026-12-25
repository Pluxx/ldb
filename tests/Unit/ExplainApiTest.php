<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit;

use Ldb\Config;
use Ldb\Http\Request;
use Ldb\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ExplainApiTest extends TestCase
{
    public function testTakesExactlyOneStatement(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite missing');
        }
        $file = (string) tempnam((string) realpath(sys_get_temp_dir()), 'ldb_explain_');
        $kernel = new Kernel(new Config(['sqlite_paths' => [dirname($file)], 'sqlite_allow_no_password' => true, 'rate_limit_dir' => $file . '_rl']));
        $csrf = '';
        $call = static function (string $action, array $params) use ($kernel, &$csrf): array {
            $_COOKIE[session_name()] = (string) session_id();
            $headers = ['Content-Type' => 'application/json', 'X-CSRF-Token' => $csrf];
            $body = json_decode((string) $kernel->handle(new Request('POST', ['action' => $action], $params, $headers))->body(), true);
            $csrf = $body['data']['csrf'] ?? $csrf;
            return $body;
        };
        $call('auth.login', ['driver' => 'sqlite', 'file' => $file]);
        $this->assertTrue($call('sql.explain', ['sql' => 'SELECT 1;'])['ok']);
        foreach (['SELECT 1; DELETE FROM t', '-- nothing'] as $sql) {
            $this->assertSame('bad_request', $call('sql.explain', ['sql' => $sql])['error']['code']);
        }

        $script = 'CREATE TABLE t (id INTEGER PRIMARY KEY); SELECT * FROM t';
        $editable = $call('sql.execute', ['sql' => $script])['data']['results'][1]['editable'];
        $this->assertSame(['table' => 't', 'primary_key' => ['id'], 'database' => basename($file), 'schema' => null], $editable, 'where the grid writes');
        $script = 'CREATE TABLE temp.t (id INTEGER PRIMARY KEY); SELECT * FROM t';
        $this->assertNull($call('sql.execute', ['sql' => $script])['data']['results'][1]['editable'], 'rows of a temporary table');
        exec('rm -rf ' . escapeshellarg($file) . ' ' . escapeshellarg($file . '_rl'));
    }
}
