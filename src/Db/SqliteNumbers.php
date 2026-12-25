<?php

declare(strict_types=1);

namespace Ldb\Db;

use PDO;

/**
 * Before PHP 8.1 pdo_sqlite returns every value as text and REAL values with 15 digits only: keys no longer
 * match, exports lose digits and numbers in columns without a type come back as text. So each column is
 * selected a second time through an SQL function, which gets the real value.
 */
final class SqliteNumbers
{
    private const FUNCTION_NAME = 'ldb_number';
    /** SQLite allows 2000 result columns by default. */
    private const MAX_COLUMNS = 1000;

    public static function register(PDO $pdo): void
    {
        if (PHP_VERSION_ID < 80100) {
            $pdo->sqliteCreateFunction(self::FUNCTION_NAME, [self::class, 'encode'], 1);
        }
    }

    /**
     * @param string $sql "SELECT $selected FROM …"
     * @param string[] $quotedColumns the columns that $selected stands for
     */
    public static function select(string $sql, string $selected, array $quotedColumns): string
    {
        if (PHP_VERSION_ID >= 80100 || count($quotedColumns) > self::MAX_COLUMNS) {
            return $sql;
        }
        $exact = array_map(
            // PHP functions get integers with 32 bits only
            static fn(string $c): string => "CASE typeof($c) WHEN 'integer' THEN 'i' || $c WHEN 'real' THEN " . self::FUNCTION_NAME . "($c) WHEN 'blob' THEN 'b' ELSE '' END",
            $quotedColumns,
        );
        return substr_replace($sql, $selected . ', ' . implode(', ', $exact), strlen('SELECT '), strlen($selected));
    }

    public static function encode(float $number): string
    {
        return 'r' . (is_finite($number) ? var_export($number, true) : ($number > 0 ? '9e999' : '-9e999'));
    }

    /** How many of $selected result columns belong to the table; $columns can include hidden ones of virtual tables. */
    public static function visible(int $selected, int $columns): int
    {
        return $selected > $columns ? $selected - $columns : $selected;
    }

    /** The row of a query from select() with its numbers, without the additional columns. */
    public static function decode(array $row, int $columns): array
    {
        $visible = self::visible(count($row), $columns);
        if ($visible !== $columns) {
            return array_slice($row, 0, $visible);
        }
        foreach (array_slice($row, $columns) as $i => $number) {
            $kind = substr((string) $number, 0, 1);
            if ($kind === 'i') {
                $row[$i] = (int) substr($number, 1);
            } elseif ($kind === 'r') {
                $row[$i] = (float) substr($number, 1);
            } elseif ($kind === 'b') {
                $row[$i] = $row[$i] ?? ''; // an empty blob arrives as null
            }
        }
        return array_slice($row, 0, $columns);
    }
}
