<?php

declare(strict_types=1);

namespace Ldb\Sql;

/**
 * Tells whether the rows of a SELECT may be edited in the table the driver names for its columns:
 * PDO reports aliases as if they were column and table names, and never the database.
 */
final class SelectSource
{
    /** What may follow the tables of a SELECT. */
    private const AFTER_TABLES = ['WHERE', 'GROUP', 'HAVING', 'ORDER', 'LIMIT', 'OFFSET', 'FETCH', 'WINDOW', 'FOR'];

    /**
     * Whether $sql is one SELECT of plain columns (or *) that reads $table under its own name and from
     * the current database. Anything it doesn't understand counts as no.
     * @param list<?string> $qualifiers names of the current database and schema, in this order: the schema stands next to the table
     */
    public static function isUnaliased(string $sql, string $dialect, string $table, array $qualifiers): bool
    {
        $names = array_map('strtoupper', array_values(array_filter($qualifiers, 'is_string')));
        if ($dialect === 'sqlite') {
            $names[] = 'MAIN';
        }
        foreach ((new SqlLexer($dialect))->tokenizeAll($sql) as $tokens) {
            $from = self::endOfColumns($tokens);
            if ($from === null || !self::readsTable(array_slice($tokens, $from), strtoupper($table), $names)) {
                return false;
            }
        }
        return true;
    }

    /** Position of FROM when only column names stand before it. @param list<array{0:string,1:string}> $tokens */
    private static function endOfColumns(array $tokens): ?int
    {
        if (($tokens[0] ?? null) !== ['w', 'SELECT']) {
            return null;
        }
        $i = in_array($tokens[1] ?? null, [['w', 'ALL'], ['w', 'DISTINCT']], true) ? 2 : 1;
        while (true) {
            while (self::isName($tokens, $i) && ($tokens[$i + 1] ?? null) === ['p', '.']) {
                $i += 2;
            }
            if (!self::isName($tokens, $i) && ($tokens[$i] ?? null) !== ['p', '*']) {
                return null;
            }
            $i++;
            if (($tokens[$i] ?? null) === ['w', 'FROM']) {
                return $i;
            }
            if (($tokens[$i] ?? null) !== ['p', ',']) {
                return null; // an alias or an expression
            }
            $i++;
        }
    }

    /**
     * @param list<array{0:string,1:string}> $tokens from FROM on
     * @param string[] $qualifiers
     */
    private static function readsTable(array $tokens, string $table, array $qualifiers): bool
    {
        $isRead = false;
        $depth = 0;
        $inTables = true;
        foreach ($tokens as $i => $token) {
            if ($token === ['p', '('] || $token === ['p', ')']) {
                $depth += $token[1] === '(' ? 1 : -1;
                continue;
            }
            if ($depth !== 0) {
                continue;
            }
            if ($token[0] === 'w' && in_array($token[1], ['UNION', 'INTERSECT', 'EXCEPT', 'MINUS'], true)) {
                return false;
            }
            $inTables = $inTables && !($token[0] === 'w' && in_array($token[1], self::AFTER_TABLES, true));
            if (!$inTables || !in_array($token, [['w', 'FROM'], ['w', 'JOIN'], ['w', 'STRAIGHT_JOIN'], ['p', ',']], true)) {
                continue;
            }
            $path = [];
            for ($k = $i + 1; self::isName($tokens, $k); $k += 2) {
                $path[] = $tokens[$k][1];
                if (($tokens[$k + 1] ?? null) !== ['p', '.']) {
                    break;
                }
            }
            $name = array_pop($path);
            $next = $tokens[$k + 1] ?? null;
            $alias = $next === ['w', 'AS'] ? ($tokens[$k + 2][1] ?? '') : ($next[1] ?? '');
            if ($name === null || $next === ['p', '(']) {
                return false; // a subquery or a function
            }
            if ($name === $table ? $path !== array_slice($qualifiers, count($qualifiers) - count($path)) : $alias === $table) {
                return false; // a table of another database, or another table under this name
            }
            $isRead = $isRead || $name === $table;
        }
        return $isRead;
    }

    /** @param list<array{0:string,1:string}> $tokens */
    private static function isName(array $tokens, int $i): bool
    {
        return isset($tokens[$i]) && ($tokens[$i][0] === 'w' || $tokens[$i][0] === 'q') && $tokens[$i] !== ['w', 'FROM'];
    }
}
