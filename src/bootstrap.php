<?php

declare(strict_types=1);

/*
 * Common bootstrap for the public/*.php entry points:
 * error handling, configuration and security headers. Returns the Config instance.
 */

use Ldb\Config;

if (!class_exists(Config::class)) {
    require __DIR__ . '/autoload.php';
}

try {
    $config = Config::load(Config::defaultFile());
} catch (\Ldb\ConfigException $e) {
    // Fatal configuration problem: details (option names only, no values or paths) go to
    // STDERR on the CLI and to the error log; web visitors get a generic page.
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $e->getMessage() . "\nCheck it with: php bin/setup --check\n");
        exit(1);
    }
    http_response_code(500);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    // Web: no details for visitors (option names can hint at the setup); they are in the error log.
    if (substr((string) ($_SERVER['SCRIPT_NAME'] ?? ''), -8) === 'api.php') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => ['code' => 'config_error', 'message' => 'LDB configuration error. See the server error log.']], JSON_UNESCAPED_SLASHES);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>LDB configuration error</title>'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark"></head>'
            . '<body style="font:16px/1.5 system-ui,sans-serif;max-width:46rem;margin:3rem auto;padding:0 1rem"><main>'
            . '<h1>LDB configuration error</h1><p>LDB cannot start because config/config.php (or an LDB_* environment variable) is invalid. '
            . 'The details are in the PHP error log. To see them on the server, run <code>php bin/setup --check</code>.</p></main></body></html>';
    }
    error_log('[ldb] ' . str_replace("\n", ' ', $e->getMessage()));
    exit;
}

error_reporting(E_ALL);
ini_set('display_errors', $config->bool('debug') ? '1' : '0');
ini_set('log_errors', '1');
ini_set('default_charset', 'UTF-8');
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}

// Turn PHP warnings/notices into exceptions so the API never emits half-broken JSON.
set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0): bool {
    if (!(error_reporting() & $severity) || ($severity & (E_DEPRECATED | E_USER_DEPRECATED))) {
        return false; // silenced with @, or deprecation notice: leave to the default logger
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header_remove('X-Powered-By');
    // frame_ancestors (default none): origins that may embed LDB in an iframe, e.g. a control panel.
    $frameAncestors = \Ldb\Http\Origin::frameAncestors($config);
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; "
        . "script-src 'self'; connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'self'; "
        . "form-action 'self'; frame-ancestors " . ($frameAncestors ?? "'none'"));
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    if ($frameAncestors === null) {
        // X-Frame-Options cannot list origins; with frame_ancestors set, CSP alone decides.
        header('X-Frame-Options: DENY');
    }
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('X-Permitted-Cross-Domain-Policies: none');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
    $https = (isset($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off' && $_SERVER['HTTPS'] !== '');
    if ($https) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

return $config;
