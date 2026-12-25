<?php

declare(strict_types=1);

namespace Ldb;

use Ldb\Http\Origin;

/**
 * Friendly validation of a configuration array. Errors are fatal (the app cannot work as
 * configured); warnings are logged. Messages name options and preset ids, never values or paths.
 */
final class ConfigValidator
{
    public const MIN_SECRET_BYTES = 32;

    private const DRIVERS = ['mysql', 'pgsql', 'sqlsrv', 'sqlite'];
    private const ENVS = ['production', 'staging', 'development', 'test', 'prod', 'stage', 'dev', 'testing'];
    private const THEMES = ['light', 'dark', 'system'];

    /** Options that no longer exist: a leftover key (or LDB_* variable) is ignored with this explanation. */
    public const REMOVED = [
        'direct_login_bypass_2fa' => 'Direct logins always ask for the two-factor code, because a direct login cannot prove that it comes '
            . 'from the panel. For sign-ons without the code step, use SSO tokens with sso_bypass_2fa (docs/sso.md).',
    ];

    /**
     * @param array<string,mixed> $values merged values (file + env), without defaults applied
     * @param array<string,mixed> $defaults
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public static function validate(array $values, array $defaults): array
    {
        $errors = [];
        $warnings = [];

        foreach ($values as $key => $value) {
            $key = (string) $key;
            if (isset(self::REMOVED[$key])) {
                $warnings[] = "Option '$key' was removed and has no effect. " . self::REMOVED[$key];
                continue;
            }
            if (!array_key_exists($key, $defaults)) {
                $hint = self::suggest($key, array_keys($defaults));
                $warnings[] = "Unknown option '$key'" . ($hint !== null ? ". Did you mean '$hint'?" : '.') . ' It is ignored.';
                continue;
            }
            $problem = self::typeProblem(ConfigEnv::typeOf($key, $defaults[$key]), $value);
            if ($problem !== null) {
                $warnings[] = "Option '$key' $problem.";
            }
        }

        $merged = array_replace($defaults, $values);
        if (isset($values['servers']) && is_array($values['servers'])) {
            self::presets($values['servers'], $errors, $warnings);
        }
        self::semantics($merged, $warnings);

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /** Closest candidate to $name (edit distance), or null when nothing is close. @param list<int|string> $candidates */
    public static function suggest(string $name, array $candidates): ?string
    {
        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach ($candidates as $candidate) {
            $candidate = (string) $candidate;
            $d = levenshtein(strtolower($name), $candidate);
            if ($d < $bestDistance) {
                $best = $candidate;
                $bestDistance = $d;
            }
        }
        return $best !== null && $bestDistance <= max(2, (int) (strlen($best) / 4)) ? $best : null;
    }

    /** @param mixed $value */
    private static function typeProblem(string $type, $value): ?string
    {
        switch ($type) {
            case 'bool':
                return is_bool($value) ? null : 'must be true or false';
            case '?bool':
                return $value === null || is_bool($value) ? null : 'must be true, false or null';
            case 'int':
                return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) ? null : 'must be an integer';
            case 'float':
                return is_int($value) || is_float($value) ? null : 'must be a number';
            case 'string':
                return is_string($value) ? null : 'must be a string';
            case '?string':
                return $value === null || is_string($value) || is_int($value) ? null : 'must be a string or null';
            case 'bool|list':
                return is_bool($value) || is_array($value) ? null : 'must be true, false or a list';
            default: // list, json
                return is_array($value) ? null : 'must be a list (array)';
        }
    }

    /**
     * @param array<mixed> $servers
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private static function presets(array $servers, array &$errors, array &$warnings): void
    {
        $seen = [];
        foreach ($servers as $i => $p) {
            $n = '#' . ((int) $i + 1);
            if (!is_array($p)) {
                $errors[] = "servers entry $n must be an array like ['id' => 'db', 'driver' => 'mysql', 'host' => 'localhost'].";
                continue;
            }
            $id = $p['id'] ?? null;
            if ($id === null || $id === '') {
                $warnings[] = "servers entry $n has no 'id'; its position is used. Give every preset a unique id.";
            } elseif (!is_string($id) && !is_int($id)) {
                $errors[] = "servers entry $n: 'id' must be a string.";
            } else {
                if (isset($seen[(string) $id])) {
                    $errors[] = "servers entry $n: duplicate id '" . $id . "'. Preset ids must be unique.";
                }
                $seen[(string) $id] = true;
                $n = "'" . $id . "'";
            }
            $driver = $p['driver'] ?? null;
            if ($driver === null || $driver === '') {
                $warnings[] = "Preset $n has no 'driver'; 'mysql' is used.";
                $driver = 'mysql';
            } elseif (!is_string($driver) || !in_array($driver, self::DRIVERS, true)) {
                $hint = is_string($driver) ? self::suggest($driver, self::DRIVERS) : null;
                $errors[] = "Preset $n: unknown driver" . ($hint !== null ? ". Did you mean '$hint'?" : '.')
                    . ' Use one of ' . implode(', ', self::DRIVERS) . '.';
                continue;
            }
            if ($driver !== 'sqlite') {
                $host = $p['host'] ?? null;
                if (!is_scalar($host) || trim((string) $host) === '') {
                    // Not fatal: the login has always fallen back to localhost for such presets.
                    $warnings[] = "Preset $n has no 'host'; 'localhost' is used.";
                }
            }
            foreach (['host', 'label', 'user', 'database'] as $field) {
                if (isset($p[$field]) && !is_scalar($p[$field])) {
                    $errors[] = "Preset $n: '$field' must be a string.";
                }
            }
            if (isset($p['port']) && (!is_numeric($p['port']) || (int) $p['port'] < 1 || (int) $p['port'] > 65535)) {
                $errors[] = "Preset $n: 'port' must be a number between 1 and 65535.";
            }
            if (isset($p['read_only']) && !is_bool($p['read_only'])) {
                $warnings[] = "Preset $n: 'read_only' should be true or false.";
            }
            if (isset($p['env']) && (!is_string($p['env']) || !in_array(strtolower(trim($p['env'])), self::ENVS, true))) {
                $warnings[] = "Preset $n: 'env' should be one of production, staging, development, test (prod, stage, dev, testing); it is ignored.";
            }
            if (isset($p['options']) && !is_array($p['options'])) {
                $errors[] = "Preset $n: 'options' must be an array.";
            }
        }
    }

    /**
     * @param array<string,mixed> $c merged values
     * @param list<string> $warnings
     */
    private static function semantics(array $c, array &$warnings): void
    {
        foreach (['sso_secret', 'secret_key'] as $key) {
            if (is_string($c[$key] ?? null) && $c[$key] !== '' && strlen($c[$key]) < self::MIN_SECRET_BYTES) {
                $feature = $key === 'sso_secret' ? 'single sign-on stays disabled' : 'two-factor authentication stays unavailable';
                $warnings[] = "Option '$key' is shorter than " . self::MIN_SECRET_BYTES . " bytes, so $feature. Generate one with: php bin/setup --print-secret";
            }
        }
        if (is_string($c['theme_default'] ?? null) && !in_array($c['theme_default'], self::THEMES, true)) {
            $warnings[] = "Option 'theme_default' should be one of " . implode(', ', self::THEMES) . '.';
        }
        if (!empty($c['only_presets']) && !empty($c['allow_arbitrary_server'])) {
            $warnings[] = "'only_presets' and 'allow_arbitrary_server' are both on; only_presets wins and free host entry stays disabled.";
        }
        if (!empty($c['twofa_required']) && (!is_string($c['secret_key'] ?? null) || strlen($c['secret_key']) < self::MIN_SECRET_BYTES || empty($c['data_dir']))) {
            $warnings[] = "'twofa_required' is set but 'secret_key' (at least " . self::MIN_SECRET_BYTES . " bytes) or 'data_dir' is missing; logins will be refused.";
        }
        if (is_array($c['sqlite_paths'] ?? null) && $c['sqlite_paths'] !== [] && ($c['sqlite_password_hash'] ?? '') === '' && empty($c['sqlite_allow_no_password'])) {
            $warnings[] = "'sqlite_paths' is set without 'sqlite_password_hash'; SQLite logins will be refused. Set a hash or 'sqlite_allow_no_password' => true.";
        }
        // Direct login / iframe embedding: entries must be exact origins (Http\Origin).
        foreach (['direct_login_origins', 'frame_ancestors'] as $key) {
            [, $invalid] = Origin::parseList(is_array($c[$key] ?? null) ? $c[$key] : []);
            if ($invalid !== []) {
                $warnings[] = "Option '$key' has " . count($invalid) . ' invalid ' . (count($invalid) === 1 ? 'entry' : 'entries')
                    . " (ignored). Use origins like 'https://panel.example.com': scheme, host and optional port, without path or wildcard.";
            }
        }
        if (!empty($c['direct_login']) && Origin::parseList($c['direct_login_origins'] ?? [])[0] === []) {
            $warnings[] = "'direct_login' is on but 'direct_login_origins' has no valid origin, so direct login stays off. Add the origin of your panel, e.g. 'https://panel.example.com'.";
        }
        $ids = [];
        foreach (is_array($c['servers'] ?? null) ? $c['servers'] : [] as $p) {
            if (is_array($p) && isset($p['id'])) {
                $ids[(string) $p['id']] = true;
            }
        }
        foreach (['sso_allowed_presets', 'twofa_required', 'direct_login_allowed_presets'] as $key) {
            foreach (is_array($c[$key] ?? null) ? $c[$key] : [] as $id) {
                if (is_scalar($id) && $ids !== [] && !isset($ids[(string) $id])) {
                    $warnings[] = "Option '$key' names preset '" . $id . "', which is not defined in 'servers'.";
                }
            }
        }
    }
}
