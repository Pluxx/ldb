<?php

declare(strict_types=1);

namespace Ldb\Sql;

/**
 * Lightweight SQL pretty printer: uppercases keywords, starts major clauses on new lines,
 * indents sub-queries and breaks select lists / boolean conditions. String literals, quoted
 * identifiers and comments are copied verbatim, and so are operators and everything written
 * without a space in between that could mean something else with one (N'x', :name, 1abc, @'x').
 */
final class SqlFormatter
{
    private const T_WS = 0;
    private const T_COMMENT_LINE = 1;
    private const T_COMMENT_BLOCK = 2;
    private const T_STRING = 3;   // literals and quoted identifiers
    private const T_NUMBER = 4;
    private const T_WORD = 5;
    private const T_PUNCT = 6;    // ( ) , ; .
    private const T_OP = 7;

    private const KEYWORDS = [
        'ADD', 'ALL', 'ALTER', 'AND', 'ANY', 'AS', 'ASC', 'AUTO_INCREMENT', 'BEGIN', 'BETWEEN', 'BIGINT',
        'BINARY', 'BLOB', 'BOOLEAN', 'BY', 'CASCADE', 'CASE', 'CHAR', 'CHARACTER', 'CHARSET', 'CHECK',
        'COLLATE', 'COLUMN', 'COMMENT', 'COMMIT', 'CONSTRAINT', 'CREATE', 'CROSS', 'CURRENT_DATE',
        'CURRENT_TIMESTAMP', 'DATABASE', 'DATE', 'DATETIME', 'DECIMAL', 'DECLARE', 'DEFAULT', 'DELETE',
        'DESC', 'DISTINCT', 'DOUBLE', 'DROP', 'ELSE', 'END', 'ENGINE', 'EXCEPT', 'EXISTS', 'EXPLAIN',
        'FALSE', 'FETCH', 'FIRST', 'FLOAT', 'FOR', 'FOREIGN', 'FROM', 'FULL', 'FUNCTION', 'GRANT', 'GROUP',
        'HAVING', 'IF', 'IGNORE', 'ILIKE', 'IN', 'INDEX', 'INNER', 'INSERT', 'INT', 'INTEGER', 'INTERSECT',
        'INTERVAL', 'INTO', 'IS', 'JOIN', 'KEY', 'LATERAL', 'LEFT', 'LIKE', 'LIMIT', 'NATURAL', 'NEXT',
        'NOT', 'NULL', 'NULLS', 'OFFSET', 'ON', 'ONLY', 'OR', 'ORDER', 'OUTER', 'OVER', 'PARTITION',
        'PRIMARY', 'PROCEDURE', 'REFERENCES', 'REGEXP', 'RENAME', 'REPLACE', 'RESTRICT', 'RETURNING',
        'RETURNS', 'REVOKE', 'RIGHT', 'ROLLBACK', 'ROW', 'ROWS', 'SCHEMA', 'SELECT', 'SET', 'SHOW',
        'SMALLINT', 'TABLE', 'TEMPORARY', 'TEXT', 'THEN', 'TIMESTAMP', 'TINYINT', 'TO', 'TOP',
        'TRANSACTION', 'TRIGGER', 'TRUE', 'TRUNCATE', 'UNION', 'UNIQUE', 'UNSIGNED', 'UPDATE', 'USE',
        'USING', 'VALUES', 'VARCHAR', 'VIEW', 'WHEN', 'WHERE', 'WINDOW', 'WITH', 'RECURSIVE',
    ];

    private const FUNCTIONS = [
        'ABS', 'AVG', 'CAST', 'COALESCE', 'CONCAT', 'CONVERT', 'COUNT', 'DATE_FORMAT', 'EXTRACT',
        'GREATEST', 'GROUP_CONCAT', 'IFNULL', 'ISNULL', 'JSON_EXTRACT', 'LEAST', 'LENGTH', 'LOWER',
        'LTRIM', 'MAX', 'MIN', 'NOW', 'NULLIF', 'ROUND', 'ROW_NUMBER', 'RANK', 'DENSE_RANK', 'RTRIM',
        'STRING_AGG', 'SUBSTR', 'SUBSTRING', 'SUM', 'TRIM', 'UPPER', 'ARRAY_AGG', 'TO_CHAR', 'DATEADD',
        'DATEDIFF', 'GETDATE', 'LEN', 'CHAR_LENGTH',
    ];

    /** Keywords that start a clause on a new line (at the current nesting level). */
    private const CLAUSES = [
        'SELECT', 'FROM', 'WHERE', 'GROUP', 'ORDER', 'HAVING', 'LIMIT', 'OFFSET', 'UNION', 'EXCEPT',
        'INTERSECT', 'VALUES', 'SET', 'INSERT', 'UPDATE', 'DELETE', 'JOIN', 'LEFT', 'RIGHT', 'INNER',
        'CROSS', 'FULL', 'NATURAL', 'RETURNING', 'WINDOW', 'FETCH', 'ON',
    ];

    private const NAME_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_';

    private const JOIN_MODIFIERS = ['LEFT', 'RIGHT', 'INNER', 'OUTER', 'CROSS', 'FULL', 'NATURAL'];

    private string $dialect;
    private string $indent;

    /** @param string $dialect mysql, pgsql, sqlite or sqlsrv */
    public function __construct(string $dialect = 'mysql', string $indent = '    ')
    {
        $this->dialect = $dialect;
        $this->indent = $indent;
    }

    public static function formatSql(string $sql, string $dialect = 'mysql'): string
    {
        return (new self($dialect))->format($sql);
    }

    /** A script with client commands (DELIMITER, GO), which need lines of their own, comes back as it is. */
    public function format(string $sql): string
    {
        if (($this->dialect === 'mysql' && preg_match('/^\s*DELIMITER\s/mi', $sql) === 1)
            || ($this->dialect === 'sqlsrv' && preg_match('/^\s*GO\b\s*(\d+\s*)?(--.*)?$/mi', $sql) === 1)) {
            return $sql;
        }
        $tokens = $this->tokenize($sql);
        $keywords = array_flip(self::KEYWORDS);
        $functions = array_flip(self::FUNCTIONS);
        $clauses = array_flip(self::CLAUSES);

        $out = '';
        $level = 0;            // indentation from sub-queries
        $parens = [];          // stack: true = sub-query parenthesis
        $clause = '';          // current clause keyword at this level
        $prev = null;          // previous token: [type, text, opens an argument list (function / plain name)]
        $prevKeyword = '';
        $betweenPending = false;
        $pending = null;       // indentation string for a pending line break
        $isAdjacent = false;   // nothing between this token and the one before

        foreach ($tokens as $i => [$type, $text]) {
            if ($type === self::T_WS) {
                $isAdjacent = false;
                continue;
            }
            $upper = strtoupper($text);
            $isKeyword = $type === self::T_WORD && isset($keywords[$upper]);
            $isFunction = $type === self::T_WORD && !$isKeyword && isset($functions[$upper])
                && $this->nextSignificant($tokens, $i) === '(';
            if ($isKeyword || $isFunction) {
                $text = $upper;
            }
            $inSub = $parens === [] || end($parens) === true;
            $pad = str_repeat($this->indent, $level);

            // Line breaks before clauses / conditions
            if ($isKeyword && $inSub && isset($clauses[$upper])) {
                $isJoinPart = $upper === 'JOIN' || in_array($upper, self::JOIN_MODIFIERS, true);
                $continuesJoin = $isJoinPart && in_array($prevKeyword, self::JOIN_MODIFIERS, true);
                $skip = $continuesJoin || self::continuesClause($upper, $clause, $prevKeyword);
                if (!$skip && $out !== '') {
                    $pending = $upper === 'ON' ? $pad . $this->indent : $pad;
                }
                if ($upper !== 'ON' && !$skip) {
                    $clause = $isJoinPart ? 'JOIN' : $upper;
                }
            } elseif ($isKeyword && ($upper === 'AND' || $upper === 'OR') && $inSub
                && in_array($clause, ['WHERE', 'HAVING', 'JOIN'], true)) {
                if ($betweenPending && $upper === 'AND') {
                    $betweenPending = false;
                } else {
                    $pending = $pad . $this->indent;
                }
            }
            if ($type === self::T_PUNCT && $text === ')') {
                if (array_pop($parens) === true) {
                    $level = max(0, $level - 1);
                    $pending = str_repeat($this->indent, $level);
                }
            }
            if ($prev !== null && $prev[0] === self::T_COMMENT_LINE && $pending === null) {
                $pending = $pad;
            }

            if ($pending !== null && $out !== '') {
                $out = rtrim($out, ' ') . "\n" . $pending;
            } elseif ($out !== '' && self::needsSpace($prev, $type, $text, $isAdjacent && !$isKeyword)) {
                $out .= ' ';
            }
            $pending = null;
            $out .= $text;

            // Line breaks after
            if ($type === self::T_PUNCT && $text === '(') {
                $sub = in_array(strtoupper($this->nextSignificant($tokens, $i)), ['SELECT', 'WITH'], true);
                $parens[] = $sub;
                if ($sub) {
                    $level++;
                    $pending = str_repeat($this->indent, $level);
                }
            } elseif ($type === self::T_PUNCT && $text === ',' && $inSub && $clause === 'SELECT') {
                $pending = $pad . $this->indent;
            } elseif ($type === self::T_PUNCT && $text === ';') {
                $level = 0;
                $parens = [];
                $clause = '';
                $prevKeyword = '';
                $pending = '';
                $prev = null;
                $isAdjacent = false;
                continue;
            } elseif ($type === self::T_COMMENT_LINE) {
                $pending = $pad;
            }

            if ($isKeyword) {
                $prevKeyword = $upper;
                if ($upper === 'BETWEEN') {
                    $betweenPending = true;
                }
            } elseif ($type !== self::T_COMMENT_BLOCK && $type !== self::T_COMMENT_LINE) {
                $prevKeyword = '';
            }
            $prev = [$type, $text, $isFunction || ($type === self::T_WORD && !$isKeyword), $isKeyword];
            $isAdjacent = true;
        }

        return rtrim($out);
    }

    /** A clause keyword that belongs to the clause before it, e.g. DELETE FROM or UNION SELECT. */
    private static function continuesClause(string $keyword, string $clause, string $prevKeyword): bool
    {
        switch ($keyword) {
            case 'SET':
                return $clause !== 'UPDATE';
            case 'ON':
                return $clause !== 'JOIN';
            case 'SELECT':
                return in_array($prevKeyword, ['UNION', 'ALL', 'EXCEPT', 'INTERSECT', 'DISTINCT', 'INSERT'], true);
            case 'UPDATE':
                return in_array($prevKeyword, ['ON', 'KEY', 'FOR'], true);
            case 'DELETE':
                return $prevKeyword === 'ON';
            case 'FROM':
                return $prevKeyword === 'DELETE';
            case 'ORDER':
                return $prevKeyword === 'BY';
        }
        return false;
    }

    /**
     * Whether a token is separated from the one before it on the same line.
     * @param array{0:int,1:string,2:bool,3:bool}|null $prev [type, text, opens an argument list, keyword]
     */
    private static function needsSpace(?array $prev, int $type, string $text, bool $isAdjacent): bool
    {
        if ($type !== self::T_STRING && in_array($text, [',', ';', ')', ']', '.', '::'], true)) {
            return false;
        }
        if ($prev === null) {
            return true;
        }
        $isValue = static fn(int $t): bool => in_array($t, [self::T_STRING, self::T_NUMBER, self::T_WORD], true);
        if ($isAdjacent && !$prev[3] && $isValue($prev[0]) && ($isValue($type) || $text === '[')) {
            return false;
        }
        return !in_array($prev[1], ['(', '[', '.', '::'], true) && !($text === '(' && $prev[2]);
    }

    /** @param array<int,array{0:int,1:string}> $tokens */
    private function nextSignificant(array $tokens, int $i): string
    {
        $n = count($tokens);
        for ($j = $i + 1; $j < $n; $j++) {
            if ($tokens[$j][0] !== self::T_WS && $tokens[$j][0] !== self::T_COMMENT_BLOCK && $tokens[$j][0] !== self::T_COMMENT_LINE) {
                return $tokens[$j][1];
            }
        }
        return '';
    }

    /** @return array<int,array{0:int,1:string}> */
    public function tokenize(string $sql): array
    {
        $tokens = [];
        $len = strlen($sql);
        $i = 0;
        $hasBrackets = $this->dialect === 'sqlsrv' || $this->dialect === 'sqlite';
        // "@" is an operator in PostgreSQL, "#" starts a temporary table in SQL Server
        $special = $this->dialect === 'pgsql' ? '' : ($this->dialect === 'sqlsrv' ? '@#' : '@');
        $word = '/\G[A-Za-z_' . $special . '\x80-\xFF][A-Za-z0-9_$' . $special . '\x80-\xFF]*/';
        while ($i < $len) {
            $c = $sql[$i];
            $rest2 = substr($sql, $i, 2);

            if (ctype_space($c)) {
                $n = strspn($sql, " \t\r\n\f\v", $i);
                $tokens[] = [self::T_WS, substr($sql, $i, $n)];
                $i += $n;
            } elseif ($this->isLineComment($sql, $i)) {
                $nl = strpos($sql, "\n", $i);
                $end = $nl === false ? $len : $nl;
                $tokens[] = [self::T_COMMENT_LINE, rtrim(substr($sql, $i, $end - $i), "\r")];
                $i = $end;
            } elseif ($rest2 === '/*') {
                $end = $this->blockCommentEnd($sql, $i);
                $tokens[] = [self::T_COMMENT_BLOCK, substr($sql, $i, $end - $i)];
                $i = $end;
            } elseif ($c === "'" || $c === '"' || $c === '`' || ($c === '[' && $hasBrackets)) {
                $close = $c === '[' ? ']' : $c;
                $hasEscapes = $c !== '`' && ($this->dialect === 'mysql'
                    || ($this->dialect === 'pgsql' && $c === "'" && preg_match('/(?<![\w$\x80-\xFF])E$/iD', substr($sql, max(0, $i - 2), min(2, $i))) === 1));
                $j = $i + 1;
                while ($j < $len) {
                    if ($hasEscapes && $sql[$j] === '\\') {
                        $j += 2;
                        continue;
                    }
                    if ($sql[$j] === $close) {
                        if ($j + 1 < $len && $sql[$j + 1] === $close) {
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $j++;
                }
                $end = min($len, $j + 1);
                $tokens[] = [self::T_STRING, substr($sql, $i, $end - $i)];
                $i = $end;
            } elseif ($c === '$' && $this->dialect === 'pgsql' && preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $m, 0, $i)) {
                $end = strpos($sql, $m[0], $i + strlen($m[0]));
                $end = $end === false ? $len : $end + strlen($m[0]);
                $tokens[] = [self::T_STRING, substr($sql, $i, $end - $i)];
                $i = $end;
            } elseif (ctype_digit($c) || ($c === '.' && $i + 1 < $len && ctype_digit($sql[$i + 1]))) {
                preg_match('/\G(?:0x[0-9a-fA-F]+|(?:\d+(?:\.(?!\.)\d*)?|\.\d+)(?:[eE][+-]?\d+)?)/', $sql, $m, 0, $i);
                $n = max(1, strlen($m[0] ?? ''));
                $tokens[] = [self::T_NUMBER, substr($sql, $i, $n)];
                $i += $n;
            } elseif (preg_match('/\G(?::(?=[A-Za-z_])|\$(?=\d)|U&(?=[\'"]))/i', $sql, $m, 0, $i) && ($i === 0 || $sql[$i - 1] !== ':')) {
                // :name, $1, U&'…'
                $n = strlen($m[0]) + (int) strspn($sql, self::NAME_CHARS, $i + strlen($m[0]));
                $tokens[] = [self::T_WORD, substr($sql, $i, $n)];
                $i += $n;
            } elseif (preg_match($word, $sql, $m, 0, $i)) {
                $tokens[] = [self::T_WORD, $m[0]];
                $i += strlen($m[0]);
            } elseif (strpos('(),;.', $c) !== false) {
                $tokens[] = [self::T_PUNCT, $c];
                $i++;
            } else {
                $n = $this->operatorLength($sql, $i);
                $tokens[] = [self::T_OP, substr($sql, $i, $n)];
                $i += $n;
            }
        }
        return $tokens;
    }

    private function isLineComment(string $sql, int $i): bool
    {
        if ($this->dialect === 'mysql') {
            return $sql[$i] === '#' || preg_match('/\G--(?=\s|$)/', $sql, $m, 0, $i) === 1; // "5--3" is a number
        }
        return substr($sql, $i, 2) === '--';
    }

    /** Position after the block comment that starts at $i; PostgreSQL and SQL Server nest them. */
    private function blockCommentEnd(string $sql, int $i): int
    {
        $nests = $this->dialect === 'pgsql' || $this->dialect === 'sqlsrv';
        $depth = 1;
        $i += 2;
        while (preg_match('~/\*|\*/~', $sql, $m, PREG_OFFSET_CAPTURE, $i)) {
            $i = $m[0][1] + 2;
            $depth += $m[0][0] === '*/' ? -1 : ($nests ? 1 : 0);
            if ($depth === 0) {
                return $i;
            }
        }
        return strlen($sql);
    }

    /** A run of operator characters is one operator (PostgreSQL has ~*, @>, #>>, ?| and own ones), except for a sign at its end. */
    private function operatorLength(string $sql, int $i): int
    {
        $chars = $this->dialect === 'pgsql' ? '~!@#%^&|`?+\-*\/<>=' : '~!%^&|+\-*\/<>=';
        if (preg_match('/\G(?:::|:=|(?:(?!--|\/\*)[' . $chars . '])+)/', $sql, $m, 0, $i) !== 1) {
            return 1;
        }
        $operator = $m[0];
        if (strpbrk($operator, '~!@#%^&|`?') === false) {
            $operator = (string) preg_replace('/(?<=.)[+-]+$/D', '', $operator);
        }
        return strlen($operator);
    }
}
