<?php

declare(strict_types=1);

namespace Ldb;

use Ldb\Support\PrivateDir;

/**
 * Immutable application configuration: defaults merged with config/config.php (if present).
 */
final class Config
{
    /** @var array<string,mixed> */
    private array $values;

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string,mixed> */
    private const DEFAULTS = [
        'debug' => false,
        // Preset servers: [['id' => 'local', 'label' => 'Local', 'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306], ...]
        'servers' => [],
        'only_presets' => false,
        // Off by default: a free host field lets anyone reaching the login page probe internal hosts.
        'allow_arbitrary_server' => false,
        // Directories (or glob patterns) in which SQLite files may be opened. Empty = SQLite disabled.
        'sqlite_paths' => [],
        // SQLite has no users: logins must enter this password (password_hash() output).
        'sqlite_password_hash' => '',
        // Allow SQLite logins without a password (only for trusted, non-public installs).
        'sqlite_allow_no_password' => false,
        // Force the Secure flag on cookies (behind a TLS-terminating proxy); null = auto-detect.
        'cookie_secure' => null,
        // Directory for the login rate limiter (default: <sys_get_temp_dir()>/ldb_ratelimit_<uid>).
        'rate_limit_dir' => null,
        // Private directory for the running-query registry used by sql.cancel
        // (default: <sys_get_temp_dir()>/ldb_runs_<hash>; must be 0700 and owned by the PHP user).
        'run_registry_dir' => null,
        'max_rows_browse' => 1000,
        'query_timeout' => 30,
        // Column profile (table Statistics tab): tables with more estimated rows are sampled; 0 = never sample.
        'stats_sample_rows' => 100000,
        // Force every connection read-only (see SECURITY.md → Read-only connections).
        'read_only' => false,
        'connect_timeout' => 10,
        'upload_max' => 64 * 1024 * 1024,
        // Largest size a compressed import file may unpack to, in bytes; 0 = no limit.
        'import_max_unpacked' => 4 * 1024 * 1024 * 1024,
        'theme_default' => 'system',
        'session_idle_timeout' => 1800,
        'session_name' => 'ldb_sid',
        'login_max_attempts' => 5,
        'login_window' => 300,
        'export_memory_limit' => null,
        'export_time_limit' => 0,
        // Single sign-on links (docs/sso.md). Empty or shorter than 32 bytes = SSO disabled.
        'sso_secret' => '',
        // Maximum token lifetime (exp - iat) in seconds; capped at 300.
        'sso_ttl' => 60,
        // Preset ids SSO tokens may target ([] = all presets).
        'sso_allowed_presets' => [],
        // Allow SSO tokens with a free driver/host/port instead of a preset (never with only_presets).
        'sso_allow_arbitrary_server' => false,
        // Private directory for used SSO nonces (default: <sys_get_temp_dir()>/ldb_sso_<hash>).
        'sso_nonce_dir' => null,
        // Direct login for control panels (public/signon.php, docs/sso.md): a panel page posts the
        // plain DB credentials as a form. Off by default; also needs direct_login_origins.
        'direct_login' => false,
        // Panel origins allowed to post it, e.g. ['https://panel.example.com'] (Origin/Referer check).
        'direct_login_origins' => [],
        // Preset ids direct login may use ([] = all presets; free hosts/SQLite as on the login form).
        'direct_login_allowed_presets' => [],
        // Origins that may show LDB in an iframe (CSP frame-ancestors); [] = none (X-Frame-Options: DENY).
        'frame_ancestors' => [],
        // Two-factor authentication (SECURITY.md → Two-factor authentication). Key (≥ 32 bytes)
        // for encrypting 2FA records; empty = 2FA unavailable.
        'secret_key' => '',
        // Persistent private state (2FA records in <data_dir>/twofa); default: a private directory
        // in sys_get_temp_dir() (ldb_data_<hash>), which may be wiped on reboot — set a real path.
        'data_dir' => null,
        // true, or a list of preset ids: logins without 2FA must enroll before using anything.
        'twofa_required' => false,
        // Let SSO tokens log in to 2FA-enabled logins (the panel authenticates the user itself).
        'sso_bypass_2fa' => false,
        // Failed second-factor attempts per login (identity) per window (seconds).
        'twofa_max_failures' => 10,
        'twofa_window' => 900,
    ];

    private const LOCAL_SERVERS = [
        ['id' => 'local-mysql', 'label' => 'MySQL / MariaDB (localhost)', 'driver' => 'mysql', 'host' => 'localhost'],
        ['id' => 'local-pgsql', 'label' => 'PostgreSQL (localhost)', 'driver' => 'pgsql', 'host' => 'localhost'],
    ];

    /** @param array<string,mixed> $values */
    public function __construct(array $values = [])
    {
        $this->values = array_replace(self::DEFAULTS, $values);
        if ($this->values['servers'] === [] && !$this->bool('allow_arbitrary_server')) {
            // Zero-config install: offer the local servers, like phpMyAdmin does.
            $this->values['servers'] = self::LOCAL_SERVERS;
        }
    }

    /** The built-in default for every option (the authoritative list of valid keys). @return array<string,mixed> */
    public static function defaults(): array
    {
        return self::DEFAULTS;
    }

    /**
     * Path of the config file: the LDB_CONFIG_FILE environment variable (set by the server admin,
     * e.g. DDEV or a container) or config/config.php.
     */
    public static function defaultFile(): string
    {
        $env = getenv(ConfigEnv::CONFIG_FILE_VAR);
        if (!is_string($env) || $env === '') {
            $env = isset($_SERVER[ConfigEnv::CONFIG_FILE_VAR]) && is_string($_SERVER[ConfigEnv::CONFIG_FILE_VAR]) ? $_SERVER[ConfigEnv::CONFIG_FILE_VAR] : '';
        }
        return $env !== '' ? $env : dirname(__DIR__) . '/config/config.php';
    }

    /**
     * Load defaults < config file < LDB_* environment variables, validate and return the config.
     * Missing file → defaults only. Warnings go to error_log (once per distinct set when running
     * under a web server); fatal problems throw ConfigException.
     *
     * @param array<string,string>|null $env LDB_* variables; null = read from the process environment
     * @throws ConfigException
     */
    public static function load(?string $file = null, ?array $env = null, bool $log = true): self
    {
        $file = $file ?? self::defaultFile();
        $errors = [];
        $warnings = [];
        $values = [];
        if (is_file($file)) {
            try {
                $loaded = (static function (string $__file) {
                    $result = require $__file;
                    // Also accept files that just assign $config = [...]
                    return is_array($result) ? $result : ($config ?? $result);
                })($file);
            } catch (\Throwable $e) {
                error_log('[ldb] config file could not be loaded: ' . $e->getMessage());
                throw new ConfigException([
                    'The configuration file could not be loaded (' . get_class($e) . '); see the error log for details.',
                ]);
            }
            if (is_array($loaded)) {
                $values = $loaded;
            } else {
                $errors[] = 'The configuration file must return an array: <?php return [...];';
            }
        }
        $values = ConfigEnv::apply($values, $env ?? ConfigEnv::collect(), self::DEFAULTS, $errors, $warnings);
        $result = ConfigValidator::validate($values, self::DEFAULTS);
        $errors = array_merge($errors, $result['errors']);
        $warnings = array_merge($warnings, $result['warnings']);
        if ($log) {
            self::logWarnings($warnings);
        }
        if ($errors !== []) {
            throw new ConfigException($errors, $warnings);
        }
        $config = new self($values);
        $config->warnings = $warnings;
        return $config;
    }

    /** Non-fatal configuration problems found by load(). @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** @param list<string> $warnings */
    private static function logWarnings(array $warnings): void
    {
        if ($warnings === []) {
            return;
        }
        // Web requests: one log entry per distinct warning set, not one per request.
        if (PHP_SAPI !== 'cli' && !self::warningsUnreported($warnings)) {
            return;
        }
        foreach ($warnings as $w) {
            error_log('[ldb] config warning: ' . $w);
        }
    }

    /**
     * True the first time this warning set is seen (a marker file is created), false afterwards.
     * The markers live in a private per-install directory (PrivateDir, default in
     * sys_get_temp_dir()), so other local users can neither plant a symlink that we would follow
     * nor silence the warnings; an unsafe directory means: report every time.
     * @param list<string> $warnings
     * @internal public for tests
     */
    public static function warningsUnreported(array $warnings, ?string $dir = null): bool
    {
        $dir = $dir ?? PrivateDir::tempPath('ldb_cfgwarn_', __DIR__);
        if (!PrivateDir::ensure($dir, 'config warning de-duplication')) {
            return true;
        }
        $marker = $dir . DIRECTORY_SEPARATOR . substr(hash('sha256', implode("\n", $warnings)), 0, 16);
        $fh = @fopen($marker, 'x'); // O_CREAT|O_EXCL: never follows an existing path
        if ($fh === false) {
            clearstatcache(true, $marker);
            return !file_exists($marker) && !is_link($marker);
        }
        fclose($fh);
        return true;
    }

    /** @return mixed */
    public function get(string $key, $default = null)
    {
        return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
    }

    /**
     * Boolean option. Strings are read like LDB_* variables ('false', 'no', 'off', '0' and ''
     * are false), so a quoted 'false' in config.php cannot switch a feature on.
     */
    public function bool(string $key): bool
    {
        $v = $this->get($key, false);
        if (is_string($v)) {
            return !in_array(strtolower(trim($v)), ['', '0', 'false', 'no', 'off'], true);
        }
        return (bool) $v;
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->get($key, $default);
        return is_numeric($v) ? (int) $v : $default;
    }

    /** @return array<mixed> */
    public function arr(string $key): array
    {
        $v = $this->get($key, []);
        return is_array($v) ? $v : [];
    }

    /**
     * List of strings (e.g. preset ids). A single non-empty string counts as a one-element list,
     * so a restriction written without brackets still restricts instead of meaning "all".
     * @return list<string>
     */
    public function strings(string $key): array
    {
        $v = $this->get($key, []);
        if (is_string($v) || is_int($v)) {
            return trim((string) $v) === '' ? [] : [trim((string) $v)];
        }
        return is_array($v) ? array_values(array_map('strval', array_filter($v, 'is_scalar'))) : [];
    }
}
