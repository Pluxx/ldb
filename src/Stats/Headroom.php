<?php

declare(strict_types=1);

namespace Ldb\Stats;

/**
 * Auto-increment / identity / sequence headroom (pure): how much of the column type's range
 * the counter has used. Warning from 75 %, danger from 90 %.
 */
final class Headroom
{
    public const WARNING = 75.0;
    public const DANGER = 90.0;

    private const SIGNED = [
        'tinyint' => '127',
        'smallint' => '32767',
        'mediumint' => '8388607',
        'int' => '2147483647',
        'bigint' => '9223372036854775807',
    ];
    private const UNSIGNED = [
        'tinyint' => '255',
        'smallint' => '65535',
        'mediumint' => '16777215',
        'int' => '4294967295',
        'bigint' => '18446744073709551615',
    ];
    private const ALIASES = [
        'integer' => 'int',
        'int4' => 'int',
        'serial' => 'int',
        'serial4' => 'int',
        'int2' => 'smallint',
        'smallserial' => 'smallint',
        'serial2' => 'smallint',
        'int8' => 'bigint',
        'bigserial' => 'bigint',
        'serial8' => 'bigint',
    ];

    /**
     * Largest value of an integer column type as a decimal string, null when unknown.
     * @param int|null $precision decimal/numeric precision (SQL Server identity on decimal(p,0))
     */
    public static function maxFor(string $driver, string $type, bool $unsigned = false, ?int $precision = null): ?string
    {
        $t = strtolower(trim($type));
        if ($driver === 'sqlite') {
            // Rowid / AUTOINCREMENT: always a signed 64-bit integer.
            return self::SIGNED['bigint'];
        }
        if (in_array($t, ['decimal', 'numeric'], true)) {
            return $precision !== null && $precision > 0 && $precision <= 38 ? str_repeat('9', $precision) : null;
        }
        $t = self::ALIASES[$t] ?? $t;
        if ($driver === 'sqlsrv' && $t === 'tinyint') {
            return '255'; // SQL Server tinyint is 0..255
        }
        if ($driver !== 'mysql' && $t === 'mediumint') {
            return null;
        }
        $map = $unsigned && $driver === 'mysql' ? self::UNSIGNED : self::SIGNED;
        return $map[$t] ?? null;
    }

    /** Used share in percent (0..100+, 2 decimals), null when the current value is unknown. */
    public static function percent(?string $current, ?string $max): ?float
    {
        if ($current === null || $max === null || !is_numeric($current) || !is_numeric($max) || (float) $max <= 0) {
            return null;
        }
        return round(max(0.0, (float) $current) / (float) $max * 100, 2);
    }

    /** ok | warning | danger */
    public static function level(?float $percent): string
    {
        if ($percent === null || $percent < self::WARNING) {
            return 'ok';
        }
        return $percent >= self::DANGER ? 'danger' : 'warning';
    }

    /**
     * Entry for the health panel.
     * @return array{column:string,type:string,current:?string,max:?string,percent:?float,level:string}
     */
    public static function entry(string $column, string $type, ?string $current, ?string $max): array
    {
        $pct = self::percent($current, $max);
        return ['column' => $column, 'type' => $type, 'current' => $current, 'max' => $max, 'percent' => $pct, 'level' => self::level($pct)];
    }

    /** Smaller of two decimal strings (null-tolerant), e.g. column type max vs. sequence max. */
    public static function min(?string $a, ?string $b): ?string
    {
        if ($a === null || !is_numeric($a)) {
            return $b;
        }
        if ($b === null || !is_numeric($b)) {
            return $a;
        }
        if ($a[0] === '-' || $b[0] === '-') { // a descending sequence
            return (float) $a <= (float) $b ? $a : $b;
        }
        if (strlen(ltrim($a, '0')) !== strlen(ltrim($b, '0'))) {
            return strlen(ltrim($a, '0')) < strlen(ltrim($b, '0')) ? $a : $b;
        }
        return strcmp(ltrim($a, '0'), ltrim($b, '0')) <= 0 ? $a : $b;
    }

    /** Non-negative decimal string minus one ("0" stays "0"); works beyond PHP_INT_MAX. */
    public static function minusOne(string $s): string
    {
        $s = ltrim($s, '0');
        if ($s === '' || !ctype_digit($s)) {
            return '0';
        }
        $digits = str_split($s);
        for ($i = count($digits) - 1; $i >= 0; $i--) {
            if ($digits[$i] !== '0') {
                $digits[$i] = (string) ((int) $digits[$i] - 1);
                break;
            }
            $digits[$i] = '9';
        }
        $out = ltrim(implode('', $digits), '0');
        return $out === '' ? '0' : $out;
    }
}
