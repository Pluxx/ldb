<?php

declare(strict_types=1);

namespace Ldb\Db;

/**
 * Which numbers a numeric column can hold (PostgreSQL and SQL Server types). Both engines convert the number to the type
 * of the column before comparing and report an error when it does not fit.
 */
final class NumberRange
{
    /** Type => [smallest, largest, decimals]. */
    private const FIXED = [
        'bit' => ['0', '1', 0],
        'tinyint' => ['0', '255', 0],
        'smallint' => ['-32768', '32767', 0],
        'int' => ['-2147483648', '2147483647', 0],
        'integer' => ['-2147483648', '2147483647', 0],
        'bigint' => ['-9223372036854775808', '9223372036854775807', 0],
        // the limits without the decimal point
        'smallmoney' => ['-2147483648', '2147483647', 4],
        'money' => ['-9223372036854775808', '9223372036854775807', 4],
    ];

    /** @param ?string $length "10,2" of a decimal type */
    public static function holds(string $type, ?string $length, string $number): bool
    {
        $type = strtolower($type);
        if (in_array($type, ['real', 'float', 'double precision'], true)) {
            return self::fitsFloat($number, $type === 'real');
        }
        if (!preg_match('/^\s*([+-]?)0*(\d*)(?:\.(\d*?)0*)?\s*$/', $number, $m)) {
            return false; // 1e5 is only accepted by float types
        }
        $integer = $m[2] === '' ? '0' : $m[2];
        $decimals = strlen($m[3] ?? '');
        if (isset(self::FIXED[$type])) {
            [$min, $max, $scale] = self::FIXED[$type];
            $digits = ltrim($integer . str_pad($m[3] ?? '', $scale, '0'), '0');
            // PostgreSQL and SQL Server read "5.0" as no integer
            return ($scale > 0 ? $decimals <= $scale : strpos($number, '.') === false)
                && self::isAtMost($digits, $m[1] === '-' ? ltrim($min, '-') : $max);
        }
        if ($length !== null && preg_match('/^(\d+)(?:,\s*(\d+))?$/', $length, $size)) {
            $scale = (int) ($size[2] ?? 0);
            return $decimals <= $scale && strlen(ltrim($integer, '0')) <= max(0, (int) $size[1] - $scale);
        }
        return true;
    }

    /** Neither too large nor so small that it becomes 0, which PostgreSQL rejects too. */
    private static function fitsFloat(string $number, bool $isSingle): bool
    {
        $size = abs((float) $number);
        if ($size === 0.0) {
            return !preg_match('/[1-9].*e|^[^e]*[1-9]/i', $number);
        }
        return $isSingle ? $size > 1.2e-38 && $size < 3.4e38 : $size > 2.3e-308 && is_finite($size);
    }

    /** Compare whole numbers of any length without leading zeros. */
    private static function isAtMost(string $digits, string $max): bool
    {
        return strlen($digits) < strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) <= 0);
    }
}
