<?php

declare(strict_types=1);

namespace Ldb\Db;

/** Substring search (LIKE) that works the same way on every engine and on non-text columns. */
final class PortableLike
{
    /** Expression casting a quoted column to text for LIKE comparisons. */
    public static function textExpr(DriverInterface $db, string $quotedColumn): string
    {
        switch ($db::id()) {
            case 'pgsql':
                return 'CAST(' . $quotedColumn . ' AS TEXT)';
            case 'sqlsrv':
                return 'CAST(' . $quotedColumn . ' AS NVARCHAR(MAX))';
            default:
                return $quotedColumn;
        }
    }

    /** "Contains" condition for a text expression (ignores case as far as the collation does); bind pattern() to its placeholder. */
    public static function condition(DriverInterface $db, string $textExpr): string
    {
        return $textExpr . ($db::id() === 'pgsql' ? ' ILIKE' : ' LIKE') . " ? ESCAPE '!'";
    }

    /** Bind value for condition(): $term with its wildcards escaped. */
    public static function pattern(string $term): string
    {
        return '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_', '[' => '![']) . '%';
    }
}
