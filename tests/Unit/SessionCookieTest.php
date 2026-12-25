<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Needs real HTTP headers, so it talks to PHP's built-in web server. */
final class SessionCookieTest extends TestCase
{
    private string $dir;
    /** @var resource */
    private $server;
    private string $address;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite missing');
        }
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/ldb_cookie_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/sessions', 0700, true);
        new \PDO('sqlite:' . $this->dir . '/a.sqlite');
        file_put_contents($this->dir . '/config.php', '<?php return ' . var_export([
            'sqlite_paths' => [$this->dir], 'sqlite_allow_no_password' => true, 'rate_limit_dir' => $this->dir . '/rl',
        ], true) . ';');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $command = [PHP_BINARY, '-d', 'session.save_path=' . $this->dir . '/sessions', '-S', $this->address, '-t', dirname(__DIR__, 2) . '/public'];
        $null = ['file', '/dev/null', 'w'];
        $this->server = proc_open($command, [1 => $null, 2 => $null], $pipes, null, ['LDB_CONFIG_FILE' => $this->dir . '/config.php'] + getenv());
        for ($i = 0; $i < 100 && ($connection = @fsockopen('tcp://' . $this->address)) === false; $i++) {
            usleep(20000);
        }
        is_resource($connection) && fclose($connection);
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    public function testALateRequestWithTheOldIdDoesNotReplaceTheNewSession(): void
    {
        $login = ['driver' => 'sqlite', 'file' => $this->dir . '/a.sqlite'];
        $first = $this->call('auth.login', $login, []);
        $second = $this->call('auth.login', $login, $first);
        $this->assertNotSame($first['ldb_sid'], $second['ldb_sid']);

        $this->assertSame([], $this->call('db.list', [], $first), 'request sent before the second login answered');
        $this->assertSame([], $this->call('auth.status', [], $first));
        $this->assertArrayHasKey('ldb_sid', $this->call('auth.login', $login, $first), 'a login always gets its cookie');
    }

    public function testAPlantedKeyIsNotUsed(): void
    {
        $login = ['driver' => 'sqlite', 'file' => $this->dir . '/a.sqlite'];
        $planted = ['ldb_k' => rtrim(strtr(base64_encode(str_repeat('k', 32)), '+/', '-_'), '=')];
        $cookies = $this->call('auth.login', $login, $planted);
        $this->assertArrayHasKey('ldb_k', $cookies);
        $this->assertNotSame($planted['ldb_k'], $cookies['ldb_k']);

        $this->assertStringContainsString('"authenticated":true', $this->body('auth.status', $cookies));
        $this->assertStringContainsString('"authenticated":false', $this->body('auth.status', $planted + $cookies), 'its connections cannot be used');
    }

    /** @param array<string,string> $cookies */
    private function body(string $action, array $cookies): string
    {
        $header = "Content-Type: application/json\r\nCookie: " . http_build_query($cookies, '', '; ');
        $context = stream_context_create(['http' => ['method' => 'POST', 'header' => $header, 'content' => '{}', 'ignore_errors' => true, 'timeout' => 10]]);
        return (string) file_get_contents("http://{$this->address}/api.php?action=$action", false, $context);
    }

    /** @param array<string,string> $cookies @return array<string,string> cookies the answer sets */
    private function call(string $action, array $params, array $cookies): array
    {
        $header = "Content-Type: application/json\r\nCookie: " . http_build_query($cookies, '', '; ');
        $options = ['method' => 'POST', 'header' => $header, 'content' => json_encode((object) $params), 'ignore_errors' => true, 'timeout' => 10];
        $body = file_get_contents("http://{$this->address}/api.php?action=$action", false, stream_context_create(['http' => $options]));
        $this->assertJson((string) $body);
        $set = [];
        foreach ($http_response_header as $line) {
            if (preg_match('/^Set-Cookie: (\w+)=([^;]*)/i', $line, $m)) {
                $set[$m[1]] = $m[2];
            }
        }
        return $set;
    }
}
