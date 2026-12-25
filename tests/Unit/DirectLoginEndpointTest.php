<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit;

use Ldb\Auth\DirectLoginEndpoint;
use Ldb\Auth\LoginService;
use Ldb\Auth\SessionManager;
use Ldb\Auth\Sso;
use Ldb\Auth\SsoEndpoint;
use Ldb\Auth\Totp;
use Ldb\Auth\TwoFactor;
use Ldb\Config;
use Ldb\Db\DriverFactory;
use Ldb\Http\Request;
use Ldb\Http\Response;
use Ldb\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * Direct login end to end through DirectLoginEndpoint with a real PHP session and SQLite
 * "servers" (no database container needed). Separate processes: sessions refuse to start (and
 * ids to be regenerated) once PHPUnit has printed output.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class DirectLoginEndpointTest extends TestCase
{
    private const PANEL = 'https://panel.example.com';
    private const KEY = 'direct-login-test-secret-key-0123456789';
    private const SQLITE_PASSWORD = 'sqlite-Pw-91c4e2-unique';
    private const IP = '203.0.113.9';

    private string $dir;
    private string $db;
    private string $logFile;
    private string $prevLog = '';
    private string $hash;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite missing');
        }
        $this->dir = sys_get_temp_dir() . '/ldb_direct_login_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/db', 0700, true);
        $this->db = $this->dir . '/db/app.sqlite';
        (new \PDO('sqlite:' . $this->db))->exec('CREATE TABLE t (id INTEGER)');
        $this->hash = password_hash(self::SQLITE_PASSWORD, PASSWORD_DEFAULT);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];
        $_COOKIE = [];
        $this->logFile = $this->dir . '/php.log';
        $this->prevLog = (string) ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $_SESSION = [];
        $_COOKIE = [];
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
            'servers' => [
                ['id' => 'lite', 'label' => 'SQLite', 'driver' => 'sqlite'],
                ['id' => 'lite-ro', 'label' => 'SQLite (read-only)', 'driver' => 'sqlite', 'read_only' => true],
            ],
            'sqlite_paths' => [$this->dir . '/db'],
            'sqlite_password_hash' => $this->hash,
            'secret_key' => self::KEY,
            'data_dir' => $this->dir . '/data',
            'rate_limit_dir' => $this->dir . '/rl',
            'login_max_attempts' => 3,
        ]);
    }

    /** @return array<string,string> */
    private function fields(array $extra = []): array
    {
        return $extra + ['preset' => 'lite', 'password' => self::SQLITE_PASSWORD, 'database' => $this->db];
    }

    /** @param array<string,string> $fields */
    private function post(Config $config, array $fields, array $headers = []): Response
    {
        $headers += ['Content-Type' => 'application/x-www-form-urlencoded', 'Origin' => self::PANEL];
        $request = new Request('POST', [], $fields, array_filter($headers, static fn($v) => $v !== null), [], ['REMOTE_ADDR' => self::IP]);
        return (new DirectLoginEndpoint($config))->handle($request);
    }

    private function session(Config $config): SessionManager
    {
        return new SessionManager($config, new Request('GET'));
    }

    private static function location(Response $r): string
    {
        return (string) ($r->headers()['Location'] ?? '');
    }

    public function testSuccessAddsConnectionAndRedirects(): void
    {
        $config = $this->config();
        $r = $this->post($config, $this->fields(['label' => 'Customer DB']));
        $this->assertSame(303, $r->status(), (string) $r->body() . $this->log());
        // SQLite: `database` is the file; the app names the database after its basename.
        $this->assertMatchesRegularExpression('~^index\.php#/c/[A-Za-z0-9_-]+/db/app\.sqlite$~', self::location($r));
        $this->assertSame('no-store, no-cache, must-revalidate, private', $r->headers()['Cache-Control'] ?? null);
        $this->assertSame('no-referrer', $r->headers()['Referrer-Policy'] ?? null);

        $session = $this->session($config);
        $ids = $session->connectionIds();
        $this->assertCount(1, $ids);
        $this->assertSame('index.php#/c/' . $ids[0] . '/db/app.sqlite', self::location($r));
        $meta = $session->connections()[0];
        $this->assertSame('Customer DB', $meta['label']);
        $this->assertSame('lite', $meta['preset']);
        $this->assertFalse($meta['read_only']);

        // A second direct login (same browser) adds a connection to the same session.
        $r = $this->post($config, $this->fields(['redirect' => '#/c/{conn}/sql']));
        $this->assertSame(303, $r->status());
        $ids = $this->session($config)->connectionIds();
        $this->assertCount(2, $ids);
        $this->assertSame('index.php#/c/' . $ids[1] . '/sql', self::location($r));
        $this->assertSame('', $this->log());
    }

    public function testSessionIdIsRegenerated(): void
    {
        $config = $this->config();
        $this->session($config)->start();
        $before = session_id();
        $this->post($config, $this->fields());
        $this->assertNotSame($before, session_id());
    }

    public function testReferrerFallbackLogsIn(): void
    {
        $r = $this->post($this->config(), $this->fields(), ['Origin' => null, 'Referer' => self::PANEL . '/customers/42/databases']);
        $this->assertSame(303, $r->status(), $this->log());
    }

    public function testReadOnlyCannotBeRemoved(): void
    {
        $config = $this->config();
        $this->post($config, $this->fields(['preset' => 'lite-ro', 'read_only' => '0']));
        $this->assertTrue($this->session($config)->connections()[0]['read_only']);
        // …but the panel can add it.
        $this->post($config, $this->fields(['read_only' => '1']));
        $this->assertTrue($this->session($config)->connections()[1]['read_only']);
    }

    public function testAllowedPresets(): void
    {
        $config = $this->config(['direct_login_allowed_presets' => ['lite-ro']]);
        $r = $this->post($config, $this->fields());
        $this->assertSame(400, $r->status());
        $this->assertStringContainsString('preset "lite" is not in direct_login_allowed_presets', $this->log());
        $r = $this->post($config, $this->fields(['preset' => 'lite-ro']));
        $this->assertSame(303, $r->status());
        // SQLite without a preset is refused with a preset list, even though the login form allows it.
        $r = $this->post($config, ['driver' => 'sqlite', 'database' => $this->db, 'password' => self::SQLITE_PASSWORD]);
        $this->assertSame(400, $r->status());
        $this->assertCount(1, $this->session($config)->connectionIds());
    }

    public function testFreeSqliteFollowsLoginFormPolicy(): void
    {
        // Without a preset list, SQLite files work like on the login form (sqlite_paths + password).
        $config = $this->config();
        $r = $this->post($config, ['driver' => 'sqlite', 'database' => $this->db, 'password' => self::SQLITE_PASSWORD]);
        $this->assertSame(303, $r->status(), $this->log());
        $r = $this->post($config, ['driver' => 'sqlite', 'database' => '/etc/passwd', 'password' => self::SQLITE_PASSWORD]);
        $this->assertSame(400, $r->status());
        $this->assertStringContainsString('outside the allowed directories', $this->log());
    }

    public function testBadRedirectRefusedBeforeConnecting(): void
    {
        $config = $this->config();
        $r = $this->post($config, $this->fields(['redirect' => '//evil.example/']));
        $this->assertSame(400, $r->status());
        $this->assertStringContainsString('invalid redirect', $this->log());
        $this->assertSame([], $this->session($config)->connectionIds());
    }

    public function testTwoFactorGoesToCodeStep(): void
    {
        $config = $this->config();
        $secret = Totp::generateSecret();
        $tf = new TwoFactor($config, null, static fn(): int => time() - 30);
        $identity = TwoFactor::identity(['driver' => 'sqlite', 'file' => (string) realpath($this->db)]);
        $this->assertIsArray($tf->enroll($identity, $secret, Totp::code($secret, time() - 30), 'test'));

        $r = $this->post($config, $this->fields(['redirect' => '#/c/{conn}/sql']));
        $this->assertSame(303, $r->status(), $this->log());
        $this->assertSame('index.php#/login', self::location($r));
        $session = $this->session($config);
        $this->assertSame([], $session->connectionIds(), 'nothing stored before the second factor');
        $this->assertNotNull($session->transient(LoginService::PENDING));

        // The normal second step (auth.verify2fa through the API) completes it.
        $kernel = new Kernel($config);
        $status = json_decode((string) $kernel->handle(new Request('GET', ['action' => 'auth.status'], ['action' => 'auth.status'], [], [], ['REMOTE_ADDR' => self::IP]))->body(), true);
        $this->assertTrue($status['data']['twofa_pending']);
        $verify = $kernel->handle(new Request('POST', ['action' => 'auth.verify2fa'], ['code' => Totp::code($secret, time())], [
            'Content-Type' => 'application/json', 'X-CSRF-Token' => $status['data']['csrf'],
        ], [], ['REMOTE_ADDR' => self::IP]));
        $body = json_decode((string) $verify->body(), true);
        $this->assertSame(200, $verify->status(), (string) $verify->body());
        $this->assertTrue($body['data']['authenticated']);

        // A session that already has connections resumes the code step in "add connection" mode.
        $r = $this->post($config, $this->fields());
        $this->assertSame('index.php#/login?add=1', self::location($r));
    }

    public function testTwoFactorCodeStepCannotBeSkipped(): void
    {
        // The removed direct_login_bypass_2fa option (left in a config) and sso_bypass_2fa change nothing.
        $config = $this->config(['direct_login_bypass_2fa' => true, 'sso_bypass_2fa' => true]);
        $secret = Totp::generateSecret();
        $tf = new TwoFactor($config, null, static fn(): int => time() - 30);
        $identity = TwoFactor::identity(['driver' => 'sqlite', 'file' => (string) realpath($this->db)]);
        $this->assertIsArray($tf->enroll($identity, $secret, Totp::code($secret, time() - 30), 'test'));

        $r = $this->post($config, $this->fields(['redirect' => '#/c/{conn}/sql']));
        $this->assertSame(303, $r->status(), $this->log());
        $this->assertSame('index.php#/login', self::location($r));
        $session = $this->session($config);
        $this->assertSame([], $session->connectionIds(), 'nothing stored before the second factor');
        $this->assertNotNull($session->transient(LoginService::PENDING));

        // Only SSO honours sso_bypass_2fa; the login form asks for the code as well.
        $input = ['preset' => 'lite', 'database' => $this->db, 'password' => self::SQLITE_PASSWORD];
        $service = new LoginService($config, $this->session($config), new DriverFactory($config));
        $this->assertTrue($service->login($input, 'login|test', null, LoginService::VIA_DIRECT)['twofa_required']);
        $this->assertTrue($service->login($input, 'login|test')['twofa_required']);
        $this->assertArrayHasKey('conn', $service->login($input, 'sso|test', null, LoginService::VIA_SSO));
    }

    public function testTwofaRequiredGoesToEnrollmentFirst(): void
    {
        $config = $this->config(['twofa_required' => true, 'direct_login_bypass_2fa' => true]);
        $r = $this->post($config, $this->fields(['redirect' => '#/c/{conn}/sql']));
        $this->assertSame(303, $r->status(), $this->log());
        $session = $this->session($config);
        $ids = $session->connectionIds();
        $this->assertCount(1, $ids);
        $this->assertTrue($session->connections()[0]['twofa_enroll'] ?? false, 'connection must enroll before use');
        // The app opens the setup for such a connection (guard in app.js); the API enforces it:
        // everything except auth.* / twofa enrollment answers twofa_enroll_required.
        $kernel = new Kernel($config);
        $server = ['REMOTE_ADDR' => self::IP];
        $list = $kernel->handle(new Request('GET', ['action' => 'db.list'], ['action' => 'db.list', 'conn' => $ids[0]], [], [], $server));
        $this->assertSame(403, $list->status());
        $this->assertSame('twofa_enroll_required', json_decode((string) $list->body(), true)['error']['code'] ?? null);
        $status = json_decode((string) $kernel->handle(new Request('GET', ['action' => 'auth.status'], ['action' => 'auth.status'], [], [], $server))->body(), true);
        $tf = $kernel->handle(new Request('POST', ['action' => 'twofa.status'], ['conn' => $ids[0]], [
            'Content-Type' => 'application/json', 'X-CSRF-Token' => $status['data']['csrf'],
        ], [], $server));
        $this->assertSame(200, $tf->status(), (string) $tf->body());
        $this->assertTrue(json_decode((string) $tf->body(), true)['data']['enroll_required']);
    }

    public function testRateLimitedPerIpSharedWithLoginForm(): void
    {
        $config = $this->config();
        for ($i = 0; $i < 3; $i++) {
            $r = $this->post($config, $this->fields(['password' => 'wrong-' . $i]));
            $this->assertSame(400, $r->status());
        }
        $r = $this->post($config, $this->fields());
        $this->assertSame(429, $r->status(), 'correct password refused while rate limited');
        $this->assertStringContainsString('Too many failed sign-on attempts', (string) $r->body());
        $this->assertStringContainsString('Direct login rejected: rate limited (client ' . self::IP . ')', $this->log());
        $this->assertSame([], $this->session($config)->connectionIds());
        // Shared bucket: the login form is locked for this IP too (no extra guesses via signon.php).
        $this->assertTrue(LoginService::rateLimiter($config)->tooManyAttempts('login|' . self::IP));
        $this->assertSame(DirectLoginEndpoint::RATE_PREFIX . self::IP, 'login|' . self::IP);
        // Another IP is not affected.
        $request = new Request('POST', [], $this->fields(), ['Content-Type' => 'application/x-www-form-urlencoded', 'Origin' => self::PANEL], [], ['REMOTE_ADDR' => '198.51.100.1']);
        $this->assertSame(303, (new DirectLoginEndpoint($config))->handle($request)->status());
    }

    public function testExportFrameHeadersFollowFrameAncestors(): void
    {
        $request = new Request('GET', ['action' => 'export.download'], ['action' => 'export.download'], [], [], ['REMOTE_ADDR' => self::IP]);
        $h = (new Kernel($this->config()))->handle($request)->headers();
        $this->assertSame('SAMEORIGIN', $h['X-Frame-Options'] ?? null);
        $this->assertSame("default-src 'none'; frame-ancestors 'self'", $h['Content-Security-Policy'] ?? null);

        // LDB embedded by a panel: the export frame's ancestors include the panel, so it is listed too.
        $h = (new Kernel($this->config(['frame_ancestors' => [self::PANEL]])))->handle($request)->headers();
        $this->assertArrayNotHasKey('X-Frame-Options', $h);
        $this->assertSame("default-src 'none'; frame-ancestors 'self' " . self::PANEL, $h['Content-Security-Policy'] ?? null);
    }

    public function testPasswordNeverLogged(): void
    {
        $config = $this->config();
        $secretish = 'Leak-Check-' . bin2hex(random_bytes(8));
        $attempts = [
            $this->fields(['password' => $secretish]),                                  // wrong SQLite password
            $this->fields(['password' => $secretish, 'preset' => 'nope']),             // unknown preset
            $this->fields(['password' => $secretish, 'redirect' => 'javascript:x']),   // bad redirect
            $this->fields(['password' => $secretish, 'host' => 'h']),                  // preset + host
            ['driver' => 'sqlite', 'database' => '/etc/passwd', 'password' => $secretish],
        ];
        foreach ($attempts as $fields) {
            $this->post($config, $fields);
        }
        $this->post($config, $this->fields(['password' => $secretish]), ['Origin' => 'https://evil.example']);
        $this->post($config, $this->fields(['password' => $secretish])); // rate limited by now
        $log = $this->log();
        $this->assertStringContainsString('Direct login rejected: login failed', $log);
        $this->assertStringContainsString('rate limited', $log);
        $this->assertStringNotContainsString($secretish, $log);
        $this->assertStringNotContainsString(self::SQLITE_PASSWORD, $log);
    }

    public function testSsoOpensASqliteFileUnderItsName(): void
    {
        $secret = str_repeat('s', 40);
        $config = $this->config(['sso_secret' => $secret, 'sso_nonce_dir' => $this->dir . '/nonces']);
        $token = Sso::createToken(['preset' => 'lite', 'password' => self::SQLITE_PASSWORD, 'database' => $this->db], $secret);
        $r = (new SsoEndpoint($config))->handle(new Request('POST', [], ['token' => $token], [], [], ['REMOTE_ADDR' => self::IP]));
        $this->assertStringEndsWith('/db/app.sqlite', self::location($r), $this->log());
    }
}
