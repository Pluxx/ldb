<?php

declare(strict_types=1);

namespace Ldb\Db;

/**
 * Minimal CREATE TABLE parser for what the PRAGMAs do not report: collations, CHECK constraints,
 * generated column expressions, AUTOINCREMENT and the table options.
 */
final class SqliteCreateTableParser
{
    /**
     * @return array{columns: array<string,array{name:string,collation:?string,generated:?string,stored:bool,checks:string[],autoincrement:bool}>, constraints: string[], without_rowid: bool, strict: bool}
     */
    public static function parse(string $sql): array
    {
        $res = ['columns' => [], 'constraints' => [], 'without_rowid' => false, 'strict' => false];
        $open = self::findTopLevel($sql, '(');
        if ($open === null) {
            return $res;
        }
        $close = self::scanGroup($sql, $open);
        $body = substr($sql, $open + 1, $close - $open - 2);
        $tail = strtoupper(substr($sql, $close));
        $res['without_rowid'] = (bool) preg_match('/WITHOUT\s+ROWID/', $tail);
        $res['strict'] = (bool) preg_match('/\bSTRICT\b/', $tail);
        foreach (self::splitTopLevel($body) as $item) {
            $tokens = self::tokenize($item);
            if (!$tokens) {
                continue;
            }
            $first = strtoupper($tokens[0][1]);
            if ($tokens[0][0] === 'word' && in_array($first, ['CONSTRAINT', 'PRIMARY', 'UNIQUE', 'CHECK', 'FOREIGN'], true)) {
                $res['constraints'][] = trim($item);
                continue;
            }
            $col = self::column($tokens);
            $res['columns'][strtolower($col['name'])] = $col;
        }
        return $res;
    }

    /** Column definition from its tokens (name first). */
    private static function column(array $tokens): array
    {
        $col = ['name' => self::unquote($tokens[0]), 'collation' => null, 'generated' => null, 'stored' => false, 'checks' => [], 'autoincrement' => false];
        $n = count($tokens);
        for ($i = 1; $i < $n; $i++) {
            [$type, $text] = $tokens[$i];
            $u = strtoupper($text);
            if ($type !== 'word') {
                continue;
            }
            if ($u === 'COLLATE' && isset($tokens[$i + 1])) {
                $col['collation'] = self::unquote($tokens[$i + 1]);
                $i++;
            } elseif ($u === 'AS' && isset($tokens[$i + 1]) && $tokens[$i + 1][0] === 'group') {
                $col['generated'] = trim(substr($tokens[$i + 1][1], 1, -1));
                $i++;
            } elseif ($u === 'STORED') {
                $col['stored'] = true;
            } elseif ($u === 'CHECK' && isset($tokens[$i + 1]) && $tokens[$i + 1][0] === 'group') {
                $col['checks'][] = 'CHECK ' . $tokens[$i + 1][1];
                $i++;
            } elseif ($u === 'AUTOINCREMENT') {
                $col['autoincrement'] = true;
            }
        }
        return $col;
    }

    /** Position of the first $char outside quotes and comments. */
    public static function findTopLevel(string $s, string $char): ?int
    {
        $n = strlen($s);
        for ($i = 0; $i < $n;) {
            $skip = self::skipQuoted($s, $i);
            if ($skip !== null) {
                $i = $skip;
                continue;
            }
            if ($s[$i] === $char) {
                return $i;
            }
            $i++;
        }
        return null;
    }

    private static function unquote(array $token): string
    {
        $t = $token[1];
        if ($token[0] === 'ident' || $token[0] === 'string') {
            $q = $t[0];
            if ($q === '[') {
                return substr($t, 1, -1);
            }
            return str_replace($q . $q, $q, substr($t, 1, -1));
        }
        return $t;
    }

    /** Index just after a quoted section / comment starting at $i, or null if none starts there. */
    private static function skipQuoted(string $s, int $i): ?int
    {
        $c = $s[$i];
        $n = strlen($s);
        if ($c === "'" || $c === '"' || $c === '`') {
            $j = $i + 1;
            while ($j < $n) {
                if ($s[$j] === $c) {
                    if ($j + 1 < $n && $s[$j + 1] === $c) {
                        $j += 2;
                        continue;
                    }
                    return $j + 1;
                }
                $j++;
            }
            return $n;
        }
        if ($c === '[') {
            $j = strpos($s, ']', $i);
            return $j === false ? $n : $j + 1;
        }
        if ($c === '-' && substr($s, $i, 2) === '--') {
            $j = strpos($s, "\n", $i);
            return $j === false ? $n : $j + 1;
        }
        if ($c === '/' && substr($s, $i, 2) === '/*') {
            $j = strpos($s, '*/', $i + 2);
            return $j === false ? $n : $j + 2;
        }
        return null;
    }

    /** Position after the ")" matching the "(" at $open. */
    private static function scanGroup(string $s, int $open): int
    {
        $depth = 0;
        $n = strlen($s);
        for ($i = $open; $i < $n;) {
            $skip = self::skipQuoted($s, $i);
            if ($skip !== null) {
                $i = $skip;
                continue;
            }
            if ($s[$i] === '(') {
                $depth++;
            } elseif ($s[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i + 1;
                }
            }
            $i++;
        }
        return $n;
    }

    /** Split on commas outside parentheses / quotes. */
    private static function splitTopLevel(string $s): array
    {
        $parts = [];
        $depth = 0;
        $start = 0;
        $n = strlen($s);
        for ($i = 0; $i < $n;) {
            $skip = self::skipQuoted($s, $i);
            if ($skip !== null) {
                $i = $skip;
                continue;
            }
            $c = $s[$i];
            if ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = substr($s, $start, $i - $start);
                $start = $i + 1;
            }
            $i++;
        }
        $parts[] = substr($s, $start);
        return array_values(array_filter(array_map('trim', $parts), 'strlen'));
    }

    /** Tokens: [type, text] with type word|ident|string|group|punct (comments dropped). */
    private static function tokenize(string $s): array
    {
        $tokens = [];
        $n = strlen($s);
        for ($i = 0; $i < $n;) {
            $c = $s[$i];
            if (ctype_space($c)) {
                $i++;
                continue;
            }
            $skip = self::skipQuoted($s, $i);
            if ($skip !== null) {
                if ($c === "'") {
                    $tokens[] = ['string', substr($s, $i, $skip - $i)];
                } elseif ($c === '"' || $c === '`' || $c === '[') {
                    $tokens[] = ['ident', substr($s, $i, $skip - $i)];
                }
                $i = $skip;
                continue;
            }
            if ($c === '(') {
                $end = self::scanGroup($s, $i);
                $tokens[] = ['group', substr($s, $i, $end - $i)];
                $i = $end;
                continue;
            }
            if (preg_match('/[A-Za-z0-9_$\x80-\xff]/', $c)) {
                $j = $i;
                while ($j < $n && preg_match('/[A-Za-z0-9_$\x80-\xff.]/', $s[$j])) {
                    $j++;
                }
                $tokens[] = ['word', substr($s, $i, $j - $i)];
                $i = $j;
                continue;
            }
            $tokens[] = ['punct', $c];
            $i++;
        }
        return $tokens;
    }
}
