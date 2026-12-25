<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit;

use Ldb\Auth\DirectLogin;
use Ldb\Auth\DirectLoginEndpoint;
use Ldb\Auth\SsoException;
use Ldb\Config;
use Ldb\Db\DriverFactory;
use Ldb\Http\Origin;
use Ldb\Http\Request;
use Ldb\Http\Response;
use PHPUnit\Framework\TestCase;

/**
 * Direct login policy (Auth\DirectLogin) and the endpoint checks that run before a session is
 * started (method, feature switch, query string, content type, Origin/Referer). The full login
 * flow with a real session is in DirectLoginEndpointTest.
 */
final class DirectLoginTest extends TestCase
{
    private const PANEL = 'https://panel.example.com';
    private const PASSWORD = 'pw-Zebra-7f3a9c-secret';

    private string $dir;
    private string $logFile;
    private string $prevLog = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ldb_direct_test_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        $this->logFile = $this->dir . '/php.log';
        $this->prevLog = (string) ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->prevLog);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function log(): string
    {
        return is_file($this->logFile) ? (string) file_get_contents($this->logFile) : '';
    }

    /** @param array<string,mixed> $extra */
    private function config(array $extra = []): Config
    {
        return new Config($extra + [
            'direct_login' => true,
            'direct_login_origins' => [self::PANEL],
            'rate_limit_dir' => $this->dir . '/rl',
            'servers' => [
                ['id' => 'mariadb', 'driver' => 'mysql', 'host' => 'mariadb', 'port' => 3306],
                ['id' => 'prod', 'driver' => 'mysql', 'host' => 'db.prod', 'read_only' => true],
            ],
        ]);
    }

    /**
     * @param array<string,mixed> $fields
     * @param array<string,string> $headers
     * @param array<string,mixed> $query
     */
    private static function request(array $fields, array $headers = [], array $query = [], string $method = 'POST'): Request
    {
        $headers += ['Content-Type' => 'application/x-www-form-urlencoded', 'Origin' => self::PANEL];
        return new Request($method, $query, $method === 'POST' ? array_replace($query, $fields) : $query, array_filter($headers, static fn($v) => $v !== null), [], ['REMOTE_ADDR' => '203.0.113.7']);
    }

    /** @return array<string,string> */
    private static function fields(array $extra = []): array
    {
        return $extra + ['preset' => 'mariadb', 'user' => 'root', 'password' => self::PASSWORD];
    }

    private function handle(Request $request, ?Config $config = null): Response
    {
        return (new DirectLoginEndpoint($config ?? $this->config()))->handle($request);
    }

    private function expectRejected(callable $fn, string $reason): void
    {
        try {
            $fn();
        } catch (SsoException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
            return;
        }
        $this->fail('Expected SsoException: ' . $reason);
    }

    // ------------------------------------------------------------------ origins

    public function testOriginNormalization(): void
    {
        $this->assertSame('https://panel.example.com', Origin::normalize('HTTPS://Panel.Example.COM/'));
        $this->assertSame('https://panel.example.com', Origin::normalize('https://panel.example.com:443'));
        $this->assertSame('http://panel.example.com:8080', Origin::normalize('http://panel.example.com:8080'));
        $this->assertSame('http://[::1]:8443', Origin::normalize('http://[::1]:8443'));
        foreach ([
            '', 'null', 'panel.example.com', 'ftp://panel.example.com', 'https://panel.example.com/path',
            'https://user@panel.example.com', 'https://panel.example.com?x', 'https://panel.example.com#x',
            'https://*.example.com', '*', "https://panel.example.com\r\nX: y", 'https://panel.example.com; script-src *',
            'https://pa_nel.example.com', 'https://panel.example.com:0', "'self'", 'https://panel.example.com.',
        ] as $bad) {
            $this->assertNull(Origin::normalize($bad), $bad);
        }
        $this->assertSame('https://panel.example.com', Origin::ofUrl('https://panel.example.com/customers/7/db?tab=1#x'));
        $this->assertNull(Origin::ofUrl('https://user:pw@panel.example.com/'));
        $this->assertNull(Origin::ofUrl('/relative/path'));

        [$valid, $invalid] = Origin::parseList([self::PANEL, 'https://PANEL.example.com/', 'nope', ['x'], 'http://b.example:81']);
        $this->assertSame([self::PANEL, 'http://b.example:81'], $valid);
        $this->assertSame(['nope', 'array'], $invalid);
        $this->assertSame([[self::PANEL], []], Origin::parseList(self::PANEL));
        $this->assertSame([[], []], Origin::parseList(null));
    }

    public function testFrameAncestors(): void
    {
        $this->assertNull(Origin::frameAncestors(new Config()), 'default: not frameable');
        $this->assertNull(Origin::frameAncestors(new Config(['frame_ancestors' => ['*', "'self'", 'https://x.example; script-src *']])));
        $this->assertSame(
            'https://panel.example.com https://admin.example.net:8443',
            Origin::frameAncestors(new Config(['frame_ancestors' => ['https://panel.example.com/', 'bad value', 'https://admin.example.net:8443']])),
        );
    }

    public function testCheckOrigin(): void
    {
        $allowed = [self::PANEL];
        $this->assertSame(self::PANEL, DirectLogin::checkOrigin(self::request([]), $allowed));
        $this->assertSame(self::PANEL, DirectLogin::checkOrigin(self::request([], ['Origin' => 'https://PANEL.example.com:443']), $allowed));
        // Referer fallback only when there is no Origin header.
        $this->assertSame(self::PANEL, DirectLogin::checkOrigin(self::request([], ['Origin' => null, 'Referer' => self::PANEL . '/db?id=7']), $allowed));

        $this->expectRejected(fn() => DirectLogin::checkOrigin(self::request([], ['Origin' => null]), $allowed), 'no Origin or Referer');
        $this->expectRejected(fn() => DirectLogin::checkOrigin(self::request([], ['Origin' => 'https://evil.example']), $allowed), 'https://evil.example is not in direct_login_origins');
        $this->expectRejected(fn() => DirectLogin::checkOrigin(self::request([], ['Origin' => 'null']), $allowed), 'unusable Origin');
        // Look-alikes and other schemes/ports are different origins.
        foreach (['http://panel.example.com', 'https://panel.example.com:8443', 'https://panel.example.com.evil.example', 'https://evilpanel.example.com'] as $o) {
            $this->expectRejected(fn() => DirectLogin::checkOrigin(self::request([], ['Origin' => $o]), $allowed), 'not in direct_login_origins');
        }
        // A wrong Origin is not rescued by an allowed Referer.
        $this->expectRejected(
            fn() => DirectLogin::checkOrigin(self::request([], ['Origin' => 'https://evil.example', 'Referer' => self::PANEL . '/']), $allowed),
            'not in direct_login_origins',
        );
        $this->expectRejected(
            fn() => DirectLogin::checkOrigin(self::request([], ['Origin' => null, 'Referer' => 'https://evil.example/' . self::PANEL]), $allowed),
            'Referer https://evil.example is not',
        );
    }

    // ------------------------------------------------------------------ login input

    public function testLoginInputFromPreset(): void
    {
        [$input, $target] = DirectLogin::loginInput(self::fields(['database' => 'shop', 'label' => 'Shop', 'read_only' => 'on', 'ignored' => 'x']), $this->config());
        $this->assertSame(
            ['password' => self::PASSWORD, 'read_only' => true, 'user' => 'root', 'database' => 'shop', 'label' => 'Shop', 'preset' => 'mariadb'],
            $input,
        );
        $this->assertSame(['database' => 'shop'], $target);
        foreach (['0', '', 'false', 'off', 'no'] as $v) {
            [$input] = DirectLogin::loginInput(self::fields(['read_only' => $v]), $this->config());
            $this->assertFalse($input['read_only'], $v);
        }
        // A user field that is not sent leaves the preset's user in place (resolveLogin()).
        [$input] = DirectLogin::loginInput(['preset' => 'mariadb', 'password' => 'x'], $this->config());
        $this->assertArrayNotHasKey('user', $input);
    }

    public function testFieldShapeChecked(): void
    {
        $config = $this->config();
        $this->expectRejected(fn() => DirectLogin::loginInput(self::fields(['password' => ['a', 'b']]), $config), 'must be a single value');
        $this->expectRejected(fn() => DirectLogin::loginInput(self::fields(['user' => str_repeat('u', 4097)]), $config), 'longer than');
        $this->expectRejected(fn() => DirectLogin::loginInput(self::fields(['host' => '10.0.0.1']), $config), 'combine "preset" with "host"');
        $this->expectRejected(fn() => DirectLogin::loginInput(['user' => 'root'], $config), 'need "preset" or "driver"');
        $free = $this->config(['allow_arbitrary_server' => true]);
        foreach (['0', '65536', '33o6', '-1', ' 3306'] as $port) {
            $this->expectRejected(fn() => DirectLogin::loginInput(['driver' => 'mysql', 'host' => 'h', 'port' => $port], $free), 'port');
        }
        [$input] = DirectLogin::loginInput(['driver' => 'mysql', 'host' => 'h', 'port' => '3307', 'user' => 'u'], $free);
        $this->assertSame(3307, $input['port']);
    }

    public function testAllowedPresets(): void
    {
        $restricted = $this->config(['direct_login_allowed_presets' => ['prod'], 'allow_arbitrary_server' => true]);
        $this->expectRejected(fn() => DirectLogin::loginInput(self::fields(), $restricted), 'preset "mariadb" is not in direct_login_allowed_presets');
        [$input] = DirectLogin::loginInput(self::fields(['preset' => 'prod']), $restricted);
        $this->assertSame('prod', $input['preset']);
        // With a preset list, free hosts and SQLite files are refused even if the login form allows them.
        $this->expectRejected(
            fn() => DirectLogin::loginInput(['driver' => 'mysql', 'host' => '10.0.0.1', 'user' => 'u'], $restricted),
            'only allows presets',
        );
        $this->expectRejected(fn() => DirectLogin::loginInput(['driver' => 'sqlite', 'database' => '/x.db'], $restricted), 'only allows presets');
        // A single preset id written as a string (not a list) restricts too, instead of allowing everything.
        $single = $this->config(['direct_login_allowed_presets' => 'prod', 'allow_arbitrary_server' => true]);
        $this->expectRejected(fn() => DirectLogin::loginInput(self::fields(), $single), 'preset "mariadb" is not in direct_login_allowed_presets');
        $this->expectRejected(fn() => DirectLogin::loginInput(['driver' => 'mysql', 'host' => '10.0.0.1', 'user' => 'u'], $single), 'only allows presets');
        [$input] = DirectLogin::loginInput(self::fields(['preset' => 'prod']), $single);
        $this->assertSame('prod', $input['preset']);
    }

    public function testLoginFormPolicyStillApplies(): void
    {
        // Free host: exactly the login form's rule (allow_arbitrary_server, never with only_presets).
        foreach ([[], ['only_presets' => true, 'allow_arbitrary_server' => true]] as $extra) {
            $config = $this->config($extra);
            [$input] = DirectLogin::loginInput(['driver' => 'mysql', 'host' => '10.0.0.1', 'user' => 'u'], $config);
            try {
                (new DriverFactory($config))->resolveLogin($input, null);
                $this->fail('free host accepted');
            } catch (\Ldb\Http\ApiException $e) {
                $this->assertStringContainsString('Only preconfigured servers', $e->getMessage());
            }
        }
        $free = $this->config(['allow_arbitrary_server' => true]);
        [$input] = DirectLogin::loginInput(['driver' => 'mysql', 'host' => '10.0.0.1', 'port' => '3307', 'user' => 'u'], $free);
        $this->assertSame('10.0.0.1:3307', (new DriverFactory($free))->resolveLogin($input, null)['server']);
        foreach (['99999', 'abc', '0', 3306.5, []] as $port) {
            try {
                (new DriverFactory($free))->resolveLogin(['port' => $port] + $input, null);
                $this->fail('port accepted: ' . json_encode($port));
            } catch (\Ldb\Http\ApiException $e) {
                $this->assertStringContainsString('port', $e->getMessage());
            }
        }
        $this->assertSame('10.0.0.1:3306', (new DriverFactory($free))->resolveLogin(['port' => ''] + $input, null)['server']);

        // Read-only can be added, never removed (preset and global read_only).
        $config = $this->config();
        $factory = new DriverFactory($config);
        foreach (['0', 'false', ''] as $off) {
            [$input] = DirectLogin::loginInput(self::fields(['preset' => 'prod', 'read_only' => $off]), $config);
            $this->assertTrue($factory->resolveLogin($input, null)['read_only']);
        }
        $ro = $this->config(['read_only' => true]);
        [$input] = DirectLogin::loginInput(self::fields(['read_only' => '0']), $ro);
        $this->assertTrue((new DriverFactory($ro))->resolveLogin($input, null)['read_only']);
        [$input] = DirectLogin::loginInput(self::fields(['read_only' => '1']), $config);
        $this->assertTrue($factory->resolveLogin($input, null)['read_only']);
        [$input] = DirectLogin::loginInput(self::fields(), $config);
        $this->assertFalse($factory->resolveLogin($input, null)['read_only']);
    }

    /** @return array<string,array{0:string}> */
    public function badRedirects(): array
    {
        return [
            'absolute' => ['https://evil.example/'],
            'protocol-relative' => ['//evil.example/'],
            'hash protocol-relative' => ['#//evil.example/'],
            'javascript' => ['javascript:alert(1)'],
            'CRLF' => ["#/c/{conn}\r\nSet-Cookie: x=1"],
            'backslash' => ['#/\\evil.example'],
            'angle' => ['#/<script>'],
            'relative file' => ['api.php?action=auth.logout'],
        ];
    }

    /** @dataProvider badRedirects */
    public function testBadRedirectRejected(string $redirect): void
    {
        $this->expectRejected(fn() => DirectLogin::loginInput(self::fields(['redirect' => $redirect]), $this->config()), 'invalid redirect');
    }

    public function testRedirectTargets(): void
    {
        [, $target] = DirectLogin::loginInput(self::fields(['redirect' => '#/c/{conn}/sql']), $this->config());
        $this->assertSame('#/c/abc/sql', \Ldb\Auth\Sso::redirectFragment($target, 'abc'));
        [, $target] = DirectLogin::loginInput(self::fields(['database' => 'app', 'schema' => 'public']), $this->config());
        $this->assertSame('#/c/abc/db/app@public', \Ldb\Auth\Sso::redirectFragment($target, 'abc'));
    }

    // ------------------------------------------------------------------ endpoint (before any session)

    public function testDisabledByDefault(): void
    {
        $config = new Config();
        $this->assertFalse(DirectLogin::enabled($config));
        $this->assertSame([[], []], DirectLogin::origins($config));
        $this->assertArrayNotHasKey('direct_login_bypass_2fa', Config::defaults());
        $this->assertSame([], $config->get('direct_login_allowed_presets'));
        $this->assertSame([], $config->get('frame_ancestors'));

        $r = $this->handle(self::request(self::fields()), $config);
        $this->assertSame(404, $r->status());
        $this->assertStringContainsString('not enabled', (string) $r->body());
        $this->assertStringContainsString('direct_login is off', $this->log());

        // Switched on but without a (valid) panel origin: still off.
        $r = $this->handle(self::request(self::fields()), $this->config(['direct_login_origins' => ['panel.example.com']]));
        $this->assertSame(404, $r->status());
        $this->assertStringContainsString('direct_login_origins has no valid origin', $this->log());
        $this->assertStringContainsString('ignoring invalid direct_login_origins entries "panel.example.com"', $this->log());
    }

    public function testConfigFromEnvAndValidation(): void
    {
        $c = Config::load('/nonexistent', [
            'LDB_DIRECT_LOGIN' => '1',
            'LDB_DIRECT_LOGIN_ORIGINS' => 'https://panel.example.com, http://panel2.example.com:8080',
            'LDB_DIRECT_LOGIN_ALLOWED_PRESETS' => 'mariadb',
            'LDB_FRAME_ANCESTORS' => 'https://panel.example.com',
        ], false);
        $this->assertTrue(DirectLogin::enabled($c));
        $this->assertSame([[self::PANEL, 'http://panel2.example.com:8080'], []], DirectLogin::origins($c));
        $this->assertSame(['mariadb'], $c->get('direct_login_allowed_presets'));
        $this->assertSame(self::PANEL, Origin::frameAncestors($c));
        $this->assertSame([], $c->warnings());

        $file = $this->dir . '/config.php';
        file_put_contents($file, '<?php return ' . var_export([
            'servers' => [['id' => 'db', 'driver' => 'mysql', 'host' => 'db']],
            'direct_login' => true,
            'direct_login_origins' => ['https://panel.example.com/login'],
            'direct_login_allowed_presets' => ['nope'],
            'frame_ancestors' => ['*', 'https://ok.example'],
        ], true) . ';');
        $w = implode("\n", Config::load($file, [], false)->warnings());
        $this->assertStringContainsString("Option 'direct_login_origins' has 1 invalid entry (ignored)", $w);
        $this->assertStringContainsString("'direct_login' is on but 'direct_login_origins' has no valid origin", $w);
        $this->assertStringContainsString("Option 'frame_ancestors' has 1 invalid entry", $w);
        $this->assertStringContainsString("Option 'direct_login_allowed_presets' names preset 'nope'", $w);
        $this->assertStringNotContainsString('panel.example.com/login', $w);
    }

    public function testGetRefused(): void
    {
        $r = $this->handle(self::request([], [], self::fields(), 'GET'));
        $this->assertSame(405, $r->status());
        $this->assertSame('POST', $r->headers()['Allow'] ?? null);
        $this->assertSame('no-store, no-cache, must-revalidate, private', $r->headers()['Cache-Control'] ?? null);
        $this->assertStringContainsString('GET request refused', $this->log());
        $this->assertStringContainsString('the URL contained password, user', $this->log());
        $this->assertStringNotContainsString(self::PASSWORD, $this->log());
    }

    public function testQueryStringAndContentTypeRefused(): void
    {
        $r = $this->handle(self::request([], [], self::fields()));
        $this->assertSame(403, $r->status());
        $this->assertStringContainsString('query-string parameters are not accepted (the URL contained password, user', $this->log());

        $r = $this->handle(self::request(self::fields(), [], ['next' => '1']));
        $this->assertSame(403, $r->status());

        foreach (['application/json', 'multipart/form-data; boundary=x', 'text/plain'] as $type) {
            $r = $this->handle(self::request(self::fields(), ['Content-Type' => $type]));
            $this->assertSame(403, $r->status(), $type);
        }
        $this->assertStringContainsString('content type must be application/x-www-form-urlencoded, got "text/plain"', $this->log());
        $this->assertStringNotContainsString(self::PASSWORD, $this->log());
    }

    public function testMissingOrForeignOriginRefused(): void
    {
        foreach ([['Origin' => null], ['Origin' => 'https://evil.example'], ['Origin' => 'null'], ['Origin' => null, 'Referer' => 'https://evil.example/x']] as $h) {
            $r = $this->handle(self::request(self::fields(), $h));
            $this->assertSame(403, $r->status(), (string) json_encode($h));
            $this->assertStringContainsString('This sign-on request is invalid.', (string) $r->body());
        }
        $log = $this->log();
        $this->assertStringContainsString('Direct login rejected: no Origin or Referer header', $log);
        $this->assertStringContainsString('Origin https://evil.example is not in direct_login_origins (client 203.0.113.7)', $log);
        $this->assertStringNotContainsString(self::PASSWORD, $log);
        // Origin failures do not count as failed logins (any site could otherwise lock out its visitors).
        $this->assertFalse(\Ldb\Auth\LoginService::rateLimiter($this->config())->tooManyAttempts(DirectLoginEndpoint::RATE_PREFIX . '203.0.113.7'));
    }

    public function testErrorPageIsHardened(): void
    {
        $r = $this->handle(self::request(self::fields(), ['Origin' => 'https://evil.example']));
        $h = $r->headers();
        $this->assertSame('no-referrer', $h['Referrer-Policy'] ?? null);
        $this->assertSame('noindex, nofollow', $h['X-Robots-Tag'] ?? null);
        $this->assertStringNotContainsString(self::PASSWORD, (string) $r->body());
        $this->assertStringNotContainsString('root', (string) $r->body());
    }
}
