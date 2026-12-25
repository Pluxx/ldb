<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit;

use Ldb\Config;
use Ldb\ConfigEnv;
use Ldb\ConfigException;
use Ldb\ConfigValidator;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    /** @var list<string> */
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
    }

    /** @param array<string,mixed> $values */
    private function file(array $values): string
    {
        $f = tempnam(sys_get_temp_dir(), 'ldbcfg');
        $this->tmp[] = $f;
        file_put_contents($f, '<?php return ' . var_export($values, true) . ';');
        return $f;
    }

    public function testSampleConfigHasNoWarnings(): void
    {
        $c = Config::load(dirname(__DIR__, 2) . '/config/config.sample.php', [], false);
        $this->assertSame([], $c->warnings());
    }

    public function testDockerConfigHasNoWarnings(): void
    {
        $c = Config::load(dirname(__DIR__, 2) . '/config/config.docker.php', [], false);
        $this->assertSame([], $c->warnings());
    }

    public function testDdevConfigHasNoWarnings(): void
    {
        $c = Config::load(dirname(__DIR__, 2) . '/config/config.ddev.php', [], false);
        $this->assertSame([], $c->warnings());
    }

    public function testConfigFileFromEnvironment(): void
    {
        $before = getenv('LDB_CONFIG_FILE');
        $server = $_SERVER['LDB_CONFIG_FILE'] ?? null;
        unset($_SERVER['LDB_CONFIG_FILE']);
        try {
            putenv('LDB_CONFIG_FILE');
            $this->assertSame(dirname(__DIR__, 2) . '/config/config.php', Config::defaultFile());
            putenv('LDB_CONFIG_FILE=/etc/ldb/config.php');
            $this->assertSame('/etc/ldb/config.php', Config::defaultFile());
        } finally {
            putenv($before === false ? 'LDB_CONFIG_FILE' : 'LDB_CONFIG_FILE=' . $before);
            if ($server !== null) {
                $_SERVER['LDB_CONFIG_FILE'] = $server;
            }
        }
    }

    public function testCollectSkipsConfigFileAndTestVariables(): void
    {
        $saved = [];
        foreach (['LDB_CONFIG_FILE', 'LDB_TEST_MYSQL_DSN', 'LDB_READ_ONLY'] as $n) {
            $saved[$n] = getenv($n);
        }
        try {
            putenv('LDB_CONFIG_FILE=/x.php');
            putenv('LDB_TEST_MYSQL_DSN=mysql:host=db');
            putenv('LDB_READ_ONLY=1');
            $env = \Ldb\ConfigEnv::collect();
            $this->assertArrayNotHasKey('LDB_CONFIG_FILE', $env);
            $this->assertArrayNotHasKey('LDB_TEST_MYSQL_DSN', $env);
            $this->assertSame('1', $env['LDB_READ_ONLY']);
        } finally {
            foreach ($saved as $n => $v) {
                putenv($v === false ? $n : $n . '=' . $v);
            }
        }
    }

    public function testMissingFileGivesDefaults(): void
    {
        $c = Config::load('/nonexistent/ldb.php', [], false);
        $this->assertSame(1800, $c->int('session_idle_timeout'));
        $this->assertCount(2, $c->arr('servers'));
    }

    public function testEnvTypesFollowDefaults(): void
    {
        $c = Config::load('/nonexistent', [
            'LDB_DEBUG' => 'yes',
            'LDB_READ_ONLY' => 'ON',
            'LDB_QUERY_TIMEOUT' => '45',
            'LDB_THEME_DEFAULT' => 'dark',
            'LDB_SQLITE_PATHS' => '/a, /b/*.db,,',
            'LDB_SSO_ALLOWED_PRESETS' => '["x","y"]',
            'LDB_COOKIE_SECURE' => 'true',
            'LDB_TWOFA_REQUIRED' => 'prod,dev',
            'LDB_ALLOW_ARBITRARY_SERVER' => '0',
        ], false);
        $this->assertTrue($c->bool('debug'));
        $this->assertTrue($c->bool('read_only'));
        $this->assertSame(45, $c->get('query_timeout'));
        $this->assertSame('dark', $c->get('theme_default'));
        $this->assertSame(['/a', '/b/*.db'], $c->get('sqlite_paths'));
        $this->assertSame(['x', 'y'], $c->get('sso_allowed_presets'));
        $this->assertTrue($c->get('cookie_secure'));
        $this->assertSame(['prod', 'dev'], $c->get('twofa_required'));
        $this->assertFalse($c->bool('allow_arbitrary_server'));
    }

    public function testEnvBoolListAndNullableBool(): void
    {
        $this->assertTrue(Config::load('/nonexistent', ['LDB_TWOFA_REQUIRED' => 'true'], false)->get('twofa_required'));
        $this->assertNull(Config::load('/nonexistent', ['LDB_COOKIE_SECURE' => 'auto'], false)->get('cookie_secure'));
    }

    public function testEnvServersJson(): void
    {
        $json = '[{"id":"db","label":"DB","driver":"pgsql","host":"pg","port":5432}]';
        $c = Config::load('/nonexistent', ['LDB_SERVERS' => $json], false);
        $this->assertSame('pg', $c->arr('servers')[0]['host']);
    }

    public function testEmptyEnvIsIgnored(): void
    {
        $c = Config::load('/nonexistent', ['LDB_QUERY_TIMEOUT' => '', 'LDB_DEBUG' => ' '], false);
        $this->assertSame(30, $c->int('query_timeout'));
        $this->assertFalse($c->bool('debug'));
    }

    public function testPrecedenceDefaultsFileEnv(): void
    {
        $file = $this->file(['query_timeout' => 50, 'connect_timeout' => 7]);
        $c = Config::load($file, ['LDB_QUERY_TIMEOUT' => '60'], false);
        $this->assertSame(60, $c->get('query_timeout'));   // env beats file
        $this->assertSame(7, $c->get('connect_timeout'));  // file beats default
        $this->assertSame(1800, $c->get('session_idle_timeout')); // default
    }

    /** @return array<string,array{0:string,1:string}> */
    public function invalidEnvProvider(): array
    {
        return [
            'bool' => ['LDB_DEBUG', 'maybe'],
            'int' => ['LDB_QUERY_TIMEOUT', 'abc'],
            'int float' => ['LDB_QUERY_TIMEOUT', '1.5'],
            'servers' => ['LDB_SERVERS', 'not json'],
            'nullable bool' => ['LDB_COOKIE_SECURE', 'perhaps'],
        ];
    }

    /** @dataProvider invalidEnvProvider */
    public function testInvalidEnvIsFatalWithoutLeakingValue(string $var, string $value): void
    {
        try {
            Config::load('/nonexistent', [$var => $value], false);
            $this->fail('expected ConfigException');
        } catch (ConfigException $e) {
            $this->assertStringContainsString($var, $e->getMessage());
            $this->assertStringNotContainsString($value, $e->getMessage());
        }
    }

    public function testUnknownKeyDidYouMean(): void
    {
        $c = Config::load($this->file(['sesion_idle_timeout' => 10, 'qwertyuiop' => 1]), [], false);
        $w = implode("\n", $c->warnings());
        $this->assertStringContainsString("Unknown option 'sesion_idle_timeout'. Did you mean 'session_idle_timeout'?", $w);
        $this->assertStringContainsString("Unknown option 'qwertyuiop'. It is ignored.", $w);
    }

    public function testUnknownEnvVariableDidYouMean(): void
    {
        $c = Config::load('/nonexistent', ['LDB_READONLY' => '1'], false);
        $this->assertStringContainsString('Did you mean LDB_READ_ONLY?', implode("\n", $c->warnings()));
    }

    public function testWrongTypesWarn(): void
    {
        $c = Config::load($this->file(['debug' => 'yes', 'query_timeout' => 'x', 'sqlite_paths' => '/a', 'theme_default' => 'blue']), [], false);
        $w = implode("\n", $c->warnings());
        $this->assertStringContainsString("Option 'debug' must be true or false", $w);
        $this->assertStringContainsString("Option 'query_timeout' must be an integer", $w);
        $this->assertStringContainsString("Option 'sqlite_paths' must be a list", $w);
        $this->assertStringContainsString("'theme_default' should be one of", $w);
    }

    public function testBoolOptionsWrittenAsStrings(): void
    {
        // A mistyped boolean must not switch a feature on: 'false' / 'no' / 'off' are false (as in LDB_* variables).
        foreach (['false', 'FALSE', 'no', 'off', '0', '', ' false '] as $v) {
            $this->assertFalse((new Config(['allow_arbitrary_server' => $v]))->bool('allow_arbitrary_server'), var_export($v, true));
        }
        foreach (['true', 'yes', 'on', '1', 'TRUE'] as $v) {
            $this->assertTrue((new Config(['read_only' => $v]))->bool('read_only'), var_export($v, true));
        }
        $this->assertTrue((new Config(['read_only' => 1]))->bool('read_only'));
        $this->assertFalse((new Config(['read_only' => 0]))->bool('read_only'));
    }

    public function testLocalServersAreOfferedUnlessFreeHostsReallyAre(): void
    {
        $this->assertNotSame([], (new Config(['allow_arbitrary_server' => 'false']))->arr('servers'));
        $this->assertSame([], (new Config(['allow_arbitrary_server' => 'true']))->arr('servers'));
    }

    public function testWarningMarkerIsPrivateAndOncePerSet(): void
    {
        $base = sys_get_temp_dir() . '/ldb_cfgwarn_test_' . bin2hex(random_bytes(4));
        mkdir($base, 0700);
        $prevLog = (string) ini_set('error_log', $base . '/php.log');
        try {
            $dir = $base . '/markers';
            $this->assertTrue(Config::warningsUnreported(['a'], $dir));
            $this->assertFalse(Config::warningsUnreported(['a'], $dir));
            $this->assertTrue(Config::warningsUnreported(['a', 'b'], $dir));
            $this->assertSame(0700, fileperms($dir) & 0777);

            if (DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid')) {
                // A directory planted by someone else (here: a symlink to another directory, and a
                // world-writable one) is never written to; the warnings are then logged every time.
                mkdir($base . '/victim', 0700);
                symlink($base . '/victim', $base . '/planted');
                $this->assertTrue(Config::warningsUnreported(['a'], $base . '/planted'));
                $this->assertTrue(Config::warningsUnreported(['a'], $base . '/planted'));
                $this->assertSame(['.', '..'], scandir($base . '/victim'));
                mkdir($base . '/shared', 0777);
                chmod($base . '/shared', 0777);
                $this->assertTrue(Config::warningsUnreported(['a'], $base . '/shared'));
                $this->assertSame(['.', '..'], scandir($base . '/shared'));
            }
        } finally {
            ini_set('error_log', $prevLog);
            exec('rm -rf ' . escapeshellarg($base));
        }
    }

    public function testRemovedOptionWarnsAndHasNoEffect(): void
    {
        $this->assertArrayNotHasKey('direct_login_bypass_2fa', Config::defaults());
        // Leftover key in config.php: a clear warning (not "unknown option", not fatal), and ignored.
        $c = Config::load($this->file(['direct_login_bypass_2fa' => true]), [], false);
        $w = implode("\n", $c->warnings());
        $this->assertStringContainsString("Option 'direct_login_bypass_2fa' was removed and has no effect. Direct logins always ask for the two-factor code", $w);
        $this->assertStringNotContainsString('Unknown option', $w);
        // Leftover environment variable: same, and never applied.
        $c = Config::load('/nonexistent', ['LDB_DIRECT_LOGIN_BYPASS_2FA' => '1'], false);
        $w = implode("\n", $c->warnings());
        $this->assertStringContainsString('Environment variable LDB_DIRECT_LOGIN_BYPASS_2FA was removed and has no effect.', $w);
        $this->assertStringNotContainsString('Unknown environment variable', $w);
        $this->assertNull($c->get('direct_login_bypass_2fa'));
    }

    public function testShortSecretsWarn(): void
    {
        $c = Config::load($this->file(['sso_secret' => 'short', 'secret_key' => 'tiny']), [], false);
        $w = implode("\n", $c->warnings());
        $this->assertStringContainsString("'sso_secret' is shorter than 32 bytes", $w);
        $this->assertStringContainsString("'secret_key' is shorter than 32 bytes", $w);
        $this->assertStringNotContainsString('tiny', $w);
        $ok = Config::load($this->file(['sso_secret' => str_repeat('a', 32)]), [], false);
        $this->assertSame([], $ok->warnings());
    }

    /** @param array<mixed> $servers @return list<string> */
    private function presetErrors(array $servers): array
    {
        try {
            Config::load($this->file(['servers' => $servers]), [], false);
        } catch (ConfigException $e) {
            return $e->errors();
        }
        return [];
    }

    public function testValidPresetsPass(): void
    {
        $this->assertSame([], $this->presetErrors([
            ['id' => 'a', 'driver' => 'mysql', 'host' => 'h', 'port' => 3306],
            ['id' => 'b', 'driver' => 'sqlite'],
            ['id' => 'c', 'driver' => 'sqlsrv', 'host' => 'x', 'options' => ['encrypt' => true]],
        ]));
    }

    public function testPresetMissingHostIsOnlyAWarning(): void
    {
        $this->assertSame([], $this->presetErrors([['id' => 'a', 'driver' => 'pgsql']]));
        $c = Config::load($this->file(['servers' => [['id' => 'a', 'driver' => 'pgsql']]]), [], false);
        $this->assertSame(["Preset 'a' has no 'host'; 'localhost' is used."], $c->warnings());
    }

    public function testIntegerPresetIdIsAccepted(): void
    {
        $this->assertSame([], $this->presetErrors([['id' => 7, 'driver' => 'mysql', 'host' => 'h']]));
    }

    public function testPresetDuplicateId(): void
    {
        $e = $this->presetErrors([['id' => 'a', 'host' => 'h'], ['id' => 'a', 'host' => 'h2']]);
        $this->assertStringContainsString("duplicate id 'a'", $e[0]);
    }

    public function testPresetUnknownDriverSuggestion(): void
    {
        $e = $this->presetErrors([['id' => 'a', 'driver' => 'postgres', 'host' => 'h']]);
        $this->assertStringContainsString('unknown driver', $e[0]);
        $e = $this->presetErrors([['id' => 'a', 'driver' => 'mysq', 'host' => 'h']]);
        $this->assertStringContainsString("Did you mean 'mysql'?", $e[0]);
    }

    public function testPresetBadShapes(): void
    {
        $this->assertCount(1, $this->presetErrors(['not-an-array']));
        $this->assertStringContainsString('port', $this->presetErrors([['id' => 'a', 'host' => 'h', 'port' => 99999]])[0]);
        $this->assertStringContainsString("'host' must be", $this->presetErrors([['id' => 'a', 'host' => ['h']]])[0]);
        $this->assertStringContainsString("'label' must be", $this->presetErrors([['id' => 'a', 'host' => 'h', 'label' => ['x']]])[0]);
        $this->assertStringContainsString('options', $this->presetErrors([['id' => 'a', 'host' => 'h', 'options' => 'x']])[0]);
    }

    public function testPresetMissingDriverIsOnlyAWarning(): void
    {
        $c = Config::load($this->file(['servers' => [['id' => 'a', 'host' => 'h']]]), [], false);
        $this->assertStringContainsString("no 'driver'", implode("\n", $c->warnings()));
    }

    public function testPresetEnvTag(): void
    {
        $ok = Config::load($this->file(['servers' => [['id' => 'a', 'driver' => 'mysql', 'host' => 'h', 'env' => 'Prod']]]), [], false);
        $this->assertSame([], $ok->warnings());
        $bad = Config::load($this->file(['servers' => [['id' => 'a', 'driver' => 'mysql', 'host' => 'h', 'env' => 'live']]]), [], false);
        $this->assertStringContainsString("'env' should be one of", implode("\n", $bad->warnings()));
    }

    public function testFileMustReturnArray(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'ldbcfg');
        $this->tmp[] = $f;
        file_put_contents($f, '<?php return 5;');
        $this->expectException(ConfigException::class);
        Config::load($f, [], false);
    }

    public function testLegacyConfigVariableStillAccepted(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'ldbcfg');
        $this->tmp[] = $f;
        file_put_contents($f, '<?php $config = ["query_timeout" => 12];');
        $this->assertSame(12, Config::load($f, [], false)->get('query_timeout'));
    }

    public function testSyntaxErrorGivesGenericMessage(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'ldbcfg');
        $this->tmp[] = $f;
        file_put_contents($f, '<?php return [;');
        $oldLog = ini_set('error_log', '/dev/null');
        try {
            Config::load($f, [], false);
            $this->fail('expected ConfigException');
        } catch (ConfigException $e) {
            $this->assertStringNotContainsString($f, $e->getMessage());
        } finally {
            ini_set('error_log', (string) $oldLog);
        }
    }

    public function testSuggestAndTypeOf(): void
    {
        $this->assertSame('debug', ConfigValidator::suggest('debg', ['debug', 'servers']));
        $this->assertNull(ConfigValidator::suggest('zzzzzz', ['debug', 'servers']));
        $this->assertSame('bool', ConfigEnv::typeOf('debug', false));
        $this->assertSame('int', ConfigEnv::typeOf('x', 5));
        $this->assertSame('list', ConfigEnv::typeOf('x', []));
        $this->assertSame('?string', ConfigEnv::typeOf('x', null));
        $this->assertSame('?bool', ConfigEnv::typeOf('cookie_secure', null));
    }

    public function testEveryDefaultIsOverridableFromEnv(): void
    {
        foreach (Config::defaults() as $key => $default) {
            $type = ConfigEnv::typeOf($key, $default);
            $sample = ['bool' => 'true', '?bool' => 'true', 'int' => '3', 'float' => '1.5', 'list' => 'a,b', 'bool|list' => 'a',
                'json' => '[{"id":"x","host":"h"}]', 'string' => 'v', '?string' => 'v'][$type];
            $c = Config::load('/nonexistent', [ConfigEnv::varName($key) => $sample], false);
            $this->assertNotSame($default, $c->get($key), $key);
        }
    }
}
