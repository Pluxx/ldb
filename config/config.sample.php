<?php

declare(strict_types=1);

/*
 * LDB configuration.  Copy to config/config.php and adjust, or run:  php bin/setup
 *
 * Every option is optional; the values shown are the defaults unless noted. Check your file with
 *   php bin/setup --check
 * Any option can also be set from the environment as LDB_<OPTION_IN_UPPERCASE> (for example
 * LDB_READ_ONLY=1, LDB_SQLITE_PATHS=/data/a,/data/b, LDB_SERVERS='[{"id":"db","host":"db"}]').
 * Precedence: built-in defaults < this file < environment variables.
 *
 * ---- Minimal config (copy these lines, change 1-2 values, done) ------------------------------
 *
 *   <?php
 *   return [
 *       'servers' => [
 *           ['id' => 'main', 'label' => 'Main database', 'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306],
 *       ],
 *       'read_only' => true,   // optional: no writes through LDB
 *   ];
 *
 * Without any config file LDB offers the local MySQL/MariaDB and PostgreSQL servers.
 * ---------------------------------------------------------------------------------------------
 */
return [
    // =========================================================================================
    // Servers: where users can connect
    // =========================================================================================

    // Preset servers shown on the login screen. "id" is referenced by the login form ("preset").
    // Credentials are never stored here; users still type user/password.
    // driver: mysql (also MariaDB/Percona), pgsql, sqlsrv or sqlite.
    // Default: [] (offers the local MySQL and PostgreSQL servers unless allow_arbitrary_server is on).
    'servers' => [
        // ['id' => 'local', 'label' => 'Local MariaDB', 'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306],
        // ['id' => 'pg', 'label' => 'Postgres', 'driver' => 'pgsql', 'host' => 'db.internal', 'port' => 5432, 'database' => 'postgres'],
        // ['id' => 'mssql', 'label' => 'SQL Server', 'driver' => 'sqlsrv', 'host' => 'mssql', 'port' => 1433],
        // 'read_only' => true forces read-only connections for a preset (users cannot turn it off):
        // ['id' => 'prod', 'label' => 'Production (read-only)', 'driver' => 'mysql', 'host' => 'db.prod', 'read_only' => true],
        // 'env' tags a preset as 'production', 'staging', 'development' or 'test' (aliases: prod, stage, dev, testing):
        // LDB then shows a coloured badge and a stripe at the top of the window and prefixes the tab title,
        // so environments are hard to confuse:
        // ['id' => 'live', 'label' => 'Shop DB', 'driver' => 'mysql', 'host' => 'db.prod', 'env' => 'production'],
        // Per-preset driver 'options' (all optional):
        //   MySQL:      ['ssl_ca' => '/etc/ssl/ca.pem', 'ssl_verify' => true]
        //   PostgreSQL: ['sslmode' => 'require']   (disable, allow, prefer, require, verify-ca, verify-full)
        //   SQL Server: ['trust_server_certificate' => false, 'encrypt' => true,
        //                'pdo_driver' => 'dblib']  (dblib = pdo_dblib/FreeTDS instead of pdo_sqlsrv)
        // ['id' => 'mssql2', 'label' => 'SQL Server (TLS)', 'driver' => 'sqlsrv', 'host' => 'mssql', 'options' => ['trust_server_certificate' => false, 'encrypt' => true]],
        // ['id' => 'tds', 'label' => 'SQL Server (FreeTDS)', 'driver' => 'sqlsrv', 'host' => 'mssql', 'options' => ['pdo_driver' => 'dblib']],
    ],

    // When true, only the presets above can be used (no free host entry). This also applies to
    // SQLite: it is then offered only if a preset with 'driver' => 'sqlite' exists (the user still
    // types the file, which must be inside sqlite_paths).
    'only_presets' => false,

    // When true, the login form accepts any host/port. Off by default (prevents using LDB to
    // probe internal hosts). With no 'servers' and this off, localhost MySQL/PostgreSQL presets are offered.
    'allow_arbitrary_server' => false,

    // =========================================================================================
    // Security
    // =========================================================================================

    // Force every connection to be read-only (no writes through the UI, the SQL editor only
    // accepts SELECT-like statements, and the database session is switched to read-only where
    // the engine supports it). Users can always opt in per connection on the login form.
    // A database account with only SELECT privileges remains the real security boundary.
    'read_only' => false,

    // Log out after this many seconds of inactivity. 0 disables the idle timeout.
    'session_idle_timeout' => 1800,

    // Session cookie name.
    'session_name' => 'ldb_sid',

    // Force the Secure cookie flag (e.g. behind a TLS-terminating reverse proxy that does not
    // pass HTTPS=on to PHP). null = auto-detect from the request.
    'cookie_secure' => null,

    // Login rate limit: failed attempts per window (seconds) per client IP.
    'login_max_attempts' => 5,
    'login_window' => 300,

    // Directory for login rate-limit counters. Default: a private (0700) directory in the system
    // temp dir; on shared hosting without a private /tmp set this to a directory of your own.
    'rate_limit_dir' => null,

    // Show detailed error messages (stack traces) in API responses. Never enable in production.
    'debug' => false,

    // Two-factor authentication (TOTP apps + recovery codes; SECURITY.md). Needs secret_key:
    // at least 32 random bytes, e.g.  php bin/setup --print-secret
    // Losing or changing it makes all 2FA records unreadable (those logins are then refused
    // until reset with  php bin/twofa reset --preset=ID --user=NAME).
    'secret_key' => '',
    // Persistent, private (0700) directory OUTSIDE the web root where 2FA records are stored.
    // Required for 2FA and has no default (not even the system temp dir, which could be wiped and
    // silently drop 2FA): with null, 2FA stays unavailable.
    'data_dir' => null,
    // Require 2FA: true for every login, or a list of preset ids, e.g. ['prod'].
    'twofa_required' => false,
    // Wrong second-factor codes per login before a lockout, and the window in seconds.
    'twofa_max_failures' => 10,
    'twofa_window' => 900,

    // =========================================================================================
    // Limits
    // =========================================================================================

    // Maximum rows per page when browsing tables.
    'max_rows_browse' => 1000,

    // Query timeout in seconds (applied where the driver supports it).
    'query_timeout' => 30,

    // Column profile in the table "Statistics" tab: tables with more (estimated) rows than this are
    // profiled from a sample of about this many rows; "Profile full table" reads everything. 0 = never sample.
    'stats_sample_rows' => 100000,

    // Database connect timeout in seconds.
    'connect_timeout' => 10,

    // Maximum import upload size in bytes (also bounded by php.ini upload_max_filesize/post_max_size).
    'upload_max' => 64 * 1024 * 1024,

    // Export time limit in seconds for a single export request (0 = no limit), and optional PHP
    // memory_limit for exports (e.g. '512M' or '-1'; null = keep the php.ini value).
    'export_time_limit' => 0,
    'export_memory_limit' => null,

    // Private (0700) directory for the running-query registry used to cancel queries (sql.cancel).
    // null = a private directory in the system temp dir; set it on shared hosting or when PHP-FPM
    // workers use different temp dirs.
    'run_registry_dir' => null,

    // =========================================================================================
    // UI
    // =========================================================================================

    // Default UI theme: 'light', 'dark' or 'system'.
    'theme_default' => 'system',

    // =========================================================================================
    // SSO / control-panel integration
    // =========================================================================================

    // Single sign-on links for control panels (see docs/sso.md and SECURITY.md). Whoever knows
    // this secret can log in to every server SSO may target: keep it out of the web root and
    // version control. Generate with  php bin/setup --print-secret
    // Empty (default) or shorter than 32 bytes disables SSO.
    'sso_secret' => '',
    // Maximum token lifetime in seconds (exp - iat), at most 300. Keep it short.
    'sso_ttl' => 60,
    // Preset ids SSO may target; [] = all presets.
    'sso_allowed_presets' => [],
    // Allow tokens with driver/host/port instead of a preset (ignored with only_presets).
    'sso_allow_arbitrary_server' => false,
    // Private (0700) directory for used token nonces (replay protection); null = system temp dir.
    'sso_nonce_dir' => null,
    // Allow SSO links for logins that have 2FA enabled (the panel vouches for the user).
    'sso_bypass_2fa' => false,

    // Direct login for control panels (see docs/sso.md "Direct login" and SECURITY.md): a page of
    // your panel posts the plain DB user and password as a form to signon.php, and the user lands
    // in LDB without the login form. Needs no shared secret, but only works when the form is
    // posted by a page of one of the panel origins below. Off by default.
    'direct_login' => false,
    // Panel origins (scheme://host[:port], no path) allowed to post it, e.g. ['https://panel.example.com'].
    // Required: with an empty list direct login stays off.
    'direct_login_origins' => [],
    // Preset ids direct login may use; [] = all presets (plus free hosts and SQLite files exactly
    // as the login form allows them). A non-empty list allows only those presets.
    'direct_login_allowed_presets' => [],
    // Skip the 2FA code step (and twofa_required setup) for direct logins. Weakens 2FA: a script can
    // post a direct login with any Origin, so the password alone is then enough (SECURITY.md).
    // Otherwise a login with 2FA enabled is asked for its code as usual.
    'direct_login_bypass_2fa' => false,
    // Origins that may show LDB in an iframe, e.g. ['https://panel.example.com']. [] = none
    // (X-Frame-Options: DENY). Cross-site iframes still do not work: see docs/sso.md.
    'frame_ancestors' => [],

    // =========================================================================================
    // SQLite
    // =========================================================================================

    // Directories (or glob patterns) where SQLite database files may be opened or created.
    // Empty array disables SQLite entirely. Paths are checked with realpath().
    // With paths configured, the login screen offers "SQLite file" even when
    // allow_arbitrary_server is false (the allow-list and the password below protect it), but not
    // with only_presets unless a SQLite preset exists. Never put these inside the web root.
    'sqlite_paths' => [
        // '/var/lib/ldb/sqlite',
        // '/srv/data/*.sqlite',
    ],

    // SQLite has no users of its own: every SQLite login must enter this password. Generate with
    //   php -r 'echo password_hash("your-password", PASSWORD_DEFAULT), PHP_EOL;'
    // Without it SQLite logins are refused (unless sqlite_allow_no_password is true: trusted LAN only).
    'sqlite_password_hash' => '',
    'sqlite_allow_no_password' => false,

    // =========================================================================================
    // Logging
    // =========================================================================================

    // LDB logs through PHP's error_log (php.ini error_log / web-server error log); there is no
    // log option of its own. Configuration warnings are logged there too (see: php bin/setup --check).
];
