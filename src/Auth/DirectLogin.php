<?php

declare(strict_types=1);

namespace Ldb\Auth;

use Ldb\Config;
use Ldb\Http\Origin;
use Ldb\Http\Request;

/**
 * Direct login for control panels (docs/sso.md → "Direct login"): a page of the panel posts the
 * plain database credentials as an HTML form (application/x-www-form-urlencoded) to
 * public/signon.php. Off by default (`direct_login`). Requests are only accepted from the panel
 * origins in `direct_login_origins` (Origin header, else the origin of the Referer), which blocks
 * login-CSRF from other sites. Everything else — preset lookup, only_presets, host checks,
 * SQLite rules, forced read-only, 2FA — is the login form's policy (LoginService).
 */
final class DirectLogin
{
    /** Form fields that are read; anything else in the body is ignored. */
    public const FIELDS = ['preset', 'driver', 'host', 'port', 'user', 'password', 'database', 'schema', 'read_only', 'label', 'redirect'];
    /** Fields that must never travel in a URL (only used to word the log message). */
    public const SECRET_FIELDS = ['password', 'user'];
    public const MAX_FIELD_BYTES = 4096;

    /** Whether direct login is switched on (`direct_login`); origins are checked separately. */
    public static function enabled(Config $config): bool
    {
        return $config->bool('direct_login');
    }

    /**
     * `direct_login_origins`, normalised.
     * @return array{0:string[],1:string[]} [valid origins, invalid entries]
     */
    public static function origins(Config $config): array
    {
        return Origin::parseList($config->get('direct_login_origins'));
    }

    /**
     * Check that the request comes from an allowed panel page: the Origin header must match one
     * of $allowed exactly; only when the browser sent no Origin header is the Referer's origin
     * used instead. "Origin: null" (sandboxed frames, privacy redirects) never matches.
     * @param string[] $allowed normalised origins
     * @return string the matching origin
     * @throws SsoException
     */
    public static function checkOrigin(Request $request, array $allowed): string
    {
        $header = $request->header('Origin');
        if ($header !== null && trim($header) !== '') {
            $origin = Origin::normalize(trim($header));
            $source = 'Origin';
        } else {
            $referer = $request->header('Referer');
            if ($referer === null || trim($referer) === '') {
                throw new SsoException('no Origin or Referer header (the form must be posted by a page of an allowed panel origin)');
            }
            $origin = Origin::ofUrl(trim($referer));
            $source = 'Referer';
        }
        if ($origin === null) {
            throw new SsoException('unusable ' . $source . ' header');
        }
        if (!in_array($origin, $allowed, true)) {
            throw new SsoException($source . ' ' . $origin . ' is not in direct_login_origins');
        }
        return $origin;
    }

    /**
     * Turn the posted form fields into auth.login input, applying `direct_login_allowed_presets`.
     * Free driver/host/port (and SQLite files) follow the login form's policy
     * (allow_arbitrary_server, only_presets, sqlite_paths), which LoginService applies.
     * @param array<string,mixed> $fields POST body
     * @return array{0:array<string,mixed>,1:array<string,mixed>} [login input, redirect target for Sso::redirectFragment()]
     * @throws SsoException
     */
    public static function loginInput(array $fields, Config $config): array
    {
        $f = [];
        foreach (self::FIELDS as $k) {
            if (!array_key_exists($k, $fields) || $fields[$k] === null) {
                continue;
            }
            if (!is_string($fields[$k])) {
                throw new SsoException('field "' . $k . '" must be a single value');
            }
            if (strlen($fields[$k]) > self::MAX_FIELD_BYTES) {
                throw new SsoException('field "' . $k . '" is longer than ' . self::MAX_FIELD_BYTES . ' bytes');
            }
            $f[$k] = $fields[$k];
        }
        $has = static fn(string $k): bool => isset($f[$k]) && $f[$k] !== '';

        $input = [
            'password' => $f['password'] ?? '',
            // Can add read-only, never remove it (preset/global read_only win in resolveLogin()).
            'read_only' => $has('read_only') && in_array(strtolower(trim($f['read_only'])), ['1', 'true', 'yes', 'on'], true),
        ];
        if (isset($f['user'])) {
            $input['user'] = $f['user'];
        }
        foreach (['database', 'label'] as $k) {
            if ($has($k)) {
                $input[$k] = $f[$k];
            }
        }

        $allowed = array_map('strval', $config->arr('direct_login_allowed_presets'));
        if ($has('preset')) {
            foreach (['driver', 'host', 'port'] as $k) {
                if ($has($k)) {
                    throw new SsoException('fields combine "preset" with "' . $k . '"');
                }
            }
            if ($allowed !== [] && !in_array($f['preset'], $allowed, true)) {
                throw new SsoException('preset ' . self::show($f['preset']) . ' is not in direct_login_allowed_presets');
            }
            $input['preset'] = $f['preset'];
        } else {
            if ($allowed !== []) {
                throw new SsoException('no preset given, but direct_login_allowed_presets only allows presets');
            }
            if (!$has('driver')) {
                throw new SsoException('fields need "preset" or "driver"');
            }
            $input['driver'] = $f['driver'];
            if ($has('host')) {
                $input['host'] = $f['host'];
            }
            if ($has('port')) {
                if (!preg_match('/^[0-9]{1,5}$/D', $f['port']) || (int) $f['port'] < 1 || (int) $f['port'] > 65535) {
                    throw new SsoException('field "port" must be a number 1..65535');
                }
                $input['port'] = (int) $f['port'];
            }
        }

        $target = [];
        foreach (['redirect', 'database', 'schema'] as $k) {
            if ($has($k)) {
                $target[$k] = $f[$k];
            }
        }
        // Fail early on bad redirects (before connecting).
        Sso::redirectFragment($target, 'conn');
        return [$input, $target];
    }

    /**
     * Names of credential fields found in the query string (never their values).
     * @param array<string,mixed> $query
     * @return string[]
     */
    public static function secretsInQuery(array $query): array
    {
        return array_values(array_intersect(self::SECRET_FIELDS, array_map('strval', array_keys($query))));
    }

    /** A client-supplied value made safe for one log line (quoted, control characters escaped, shortened). */
    public static function show(string $s): string
    {
        $s = mb_strlen($s, 'UTF-8') > 64 ? mb_substr($s, 0, 64, 'UTF-8') . '…' : $s;
        return (string) json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
