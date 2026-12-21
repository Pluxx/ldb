<?php

declare(strict_types=1);

namespace Ldb;

/**
 * Environment-variable overrides for the configuration: LDB_<UPPER_SNAKE_KEY> overrides the option
 * of the same name (typed after its default value). LDB_SERVERS takes a JSON list of presets.
 * Precedence: defaults < config/config.php < environment. Empty variables are ignored.
 */
final class ConfigEnv
{
    public const PREFIX = 'LDB_';

    /** Path of the config file (see Config::defaultFile()); not an option. */
    public const CONFIG_FILE_VAR = 'LDB_CONFIG_FILE';

    /** Variables for the test suite (LDB_TEST_MYSQL_DSN …); not options. */
    private const TEST_PREFIX = 'LDB_TEST_';

    /** Options whose type cannot be derived from the default value. */
    private const TYPE_OVERRIDES = [
        'servers' => 'json',
        'cookie_secure' => '?bool',
        'twofa_required' => 'bool|list',
    ];

    private const TRUE_WORDS = ['1', 'true', 'yes', 'on'];
    private const FALSE_WORDS = ['0', 'false', 'no', 'off'];

    /** Type of an option: bool, int, float, string, ?string, ?bool, list, json or bool|list. @param mixed $default */
    public static function typeOf(string $key, $default): string
    {
        if (isset(self::TYPE_OVERRIDES[$key])) {
            return self::TYPE_OVERRIDES[$key];
        }
        if (is_bool($default)) {
            return 'bool';
        }
        if (is_int($default)) {
            return 'int';
        }
        if (is_float($default)) {
            return 'float';
        }
        if (is_array($default)) {
            return 'list';
        }
        return $default === null ? '?string' : 'string';
    }

    public static function varName(string $key): string
    {
        return self::PREFIX . strtoupper($key);
    }

    /** LDB_* variables of the process (getenv and, for Apache SetEnv, $_SERVER). @return array<string,string> */
    public static function collect(): array
    {
        $env = [];
        $all = getenv();
        foreach ((is_array($all) ? $all : []) + $_SERVER as $name => $value) {
            if (
                is_string($name) && is_string($value) && strncmp($name, self::PREFIX, strlen(self::PREFIX)) === 0 && !isset($env[$name])
                && $name !== self::CONFIG_FILE_VAR && strncmp($name, self::TEST_PREFIX, strlen(self::TEST_PREFIX)) !== 0
            ) {
                $env[$name] = $value;
            }
        }
        return $env;
    }

    /**
     * Apply the overrides found in $env to $values.
     * @param array<string,mixed> $values options from the config file
     * @param array<string,string> $env
     * @param array<string,mixed> $defaults
     * @param list<string> $errors invalid values (variable names only, never the value)
     * @param list<string> $warnings unknown LDB_* variables
     * @return array<string,mixed>
     */
    public static function apply(array $values, array $env, array $defaults, array &$errors, array &$warnings): array
    {
        $known = [];
        foreach ($defaults as $key => $default) {
            $known[self::varName((string) $key)] = (string) $key;
        }
        foreach ($env as $name => $raw) {
            $removed = strtolower(substr($name, strlen(self::PREFIX)));
            if (!isset($known[$name]) && strncmp($name, self::PREFIX, strlen(self::PREFIX)) === 0 && isset(ConfigValidator::REMOVED[$removed])) {
                $warnings[] = 'Environment variable ' . $name . ' was removed and has no effect. ' . ConfigValidator::REMOVED[$removed];
                continue;
            }
            if (!isset($known[$name])) {
                $hint = ConfigValidator::suggest(
                    strtolower(substr($name, strlen(self::PREFIX))),
                    array_keys($defaults),
                );
                $warnings[] = 'Unknown environment variable ' . $name
                    . ($hint !== null ? '. Did you mean ' . self::varName($hint) . '?' : '.');
                continue;
            }
            if (trim($raw) === '') {
                continue;
            }
            $key = $known[$name];
            $type = self::typeOf($key, $defaults[$key]);
            $problem = null;
            $value = self::parse($type, trim($raw), $problem);
            if ($problem !== null) {
                $errors[] = $name . ' ' . $problem . '.';
                continue;
            }
            $values[$key] = $value;
        }
        return $values;
    }

    /** @return mixed */
    public static function parse(string $type, string $raw, ?string &$problem)
    {
        switch ($type) {
            case 'bool':
                $b = self::parseBool($raw);
                if ($b === null) {
                    $problem = 'must be one of 1, 0, true, false, yes, no, on, off';
                }
                return $b;
            case '?bool':
                if (in_array(strtolower($raw), ['null', 'auto'], true)) {
                    return null;
                }
                $b = self::parseBool($raw);
                if ($b === null) {
                    $problem = 'must be one of 1, 0, true, false, yes, no, on, off, auto';
                }
                return $b;
            case 'int':
                if (!preg_match('/^-?\d{1,18}$/', $raw)) {
                    $problem = 'must be an integer';
                    return null;
                }
                return (int) $raw;
            case 'float':
                if (!is_numeric($raw)) {
                    $problem = 'must be a number';
                    return null;
                }
                return (float) $raw;
            case 'list':
                return self::parseList($raw, $problem);
            case 'bool|list':
                $b = self::parseBool($raw);
                return $b ?? self::parseList($raw, $problem);
            case 'json':
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    $problem = 'must be a JSON list of server presets, e.g. [{"id":"db","driver":"mysql","host":"db"}]';
                    return null;
                }
                return $decoded;
            default:
                return $raw;
        }
    }

    private static function parseBool(string $raw): ?bool
    {
        $w = strtolower($raw);
        if (in_array($w, self::TRUE_WORDS, true)) {
            return true;
        }
        return in_array($w, self::FALSE_WORDS, true) ? false : null;
    }

    /** Comma-separated list, or a JSON list of strings when it starts with "[". @return list<string>|null */
    private static function parseList(string $raw, ?string &$problem): ?array
    {
        if ($raw[0] === '[') {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                $problem = 'must be a comma-separated list or a JSON list';
                return null;
            }
            return array_values(array_map('strval', array_filter($decoded, 'is_scalar')));
        }
        $items = [];
        foreach (explode(',', $raw) as $item) {
            $item = trim($item);
            if ($item !== '') {
                $items[] = $item;
            }
        }
        return $items;
    }
}
