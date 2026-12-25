<?php

declare(strict_types=1);

namespace Ldb\Db;

/**
 * Minimal CREATE TABLE parser for what the PRAGMAs do not report (collations, CHECK constraints, generated
 * column expressions, AUTOINCREMENT, table options), and for the pieces a table rebuild takes over unchanged.
 */
final class SqliteCreateTableParser
{
    /** Keywords that end the type of a column and start a constraint. */
    private const COLUMN_CLAUSES = ['PRIMARY', 'NOT', 'NULL', 'UNIQUE', 'CHECK', 'DEFAULT', 'COLLATE', 'REFERENCES', 'GENERATED', 'AS'];
    private const TABLE_CONSTRAINTS = ['PRIMARY', 'UNIQUE', 'CHECK', 'FOREIGN'];

    /**
     * Columns are keyed by lower-case name. "text" is the source as written; "head" (comments and name), "type" and
     * "clauses" are its parts. Clause and constraint kinds are their first keyword, constraint columns those of
     * PRIMARY KEY, UNIQUE and FOREIGN KEY.
     * @return array{columns: array<string,array{name:string,text:string,head:string,type:string,clauses:list<array{kind:string,text:string}>,collation:?string,generated:?string,stored:bool,checks:string[],autoincrement:bool}>, constraints: list<array{kind:string,name:?string,columns:string[],text:string}>, without_rowid: bool, strict: bool}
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
        $tail = strtoupper(implode(' ', array_column(self::tokenize(substr($sql, $close)), 1)));
        $res['without_rowid'] = (bool) preg_match('/WITHOUT\s+ROWID/', $tail);
        $res['strict'] = (bool) preg_match('/\bSTRICT\b/', $tail);
        foreach (self::splitTopLevel($body) as $item) {
            $tokens = self::tokenize($item);
            if (!$tokens) {
                continue;
            }
            if (self::isKeyword($tokens[0], array_merge(self::TABLE_CONSTRAINTS, ['CONSTRAINT']))) {
                array_push($res['constraints'], ...self::constraints($item, $tokens));
                continue;
            }
            $col = self::column($item, $tokens);
            $res['columns'][strtolower($col['name'])] = $col;
        }
        return $res;
    }

    /** Whether $sql uses $name as an identifier (case-insensitive), not in a string or comment. */
    public static function mentions(string $sql, string $name): bool
    {
        foreach (self::tokenize($sql) as $token) {
            if ($token[0] === 'group' ? self::mentions(substr($token[1], 1, -1), $name) : self::isNamed($token, $name)) {
                return true;
            }
        }
        return false;
    }

    /** Table definition whose foreign keys to $table point to $newName instead. */
    public static function withRenamedReferences(string $sql, string $table, string $newName): string
    {
        $tokens = self::tokenize($sql);
        foreach (array_reverse(array_keys($tokens)) as $i) { // from the end, so that the offsets stay valid
            [$type, $text, $offset] = $tokens[$i];
            if ($type === 'group') {
                $replacement = '(' . self::withRenamedReferences(substr($text, 1, -1), $table, $newName) . ')';
            } elseif ($i > 0 && self::isKeyword($tokens[$i - 1], ['REFERENCES']) && self::isNamed($tokens[$i], $table)) {
                $replacement = '"' . str_replace('"', '""', $newName) . '"';
            } else {
                continue;
            }
            $sql = substr_replace($sql, $replacement, $offset, strlen($text));
        }
        return $sql;
    }

    /** Statements between BEGIN and END of a CREATE TRIGGER. */
    public static function triggerBody(string $sql): ?string
    {
        $start = null;
        $end = null;
        foreach (self::tokenize($sql) as $token) {
            if ($start === null && self::isKeyword($token, ['BEGIN'])) {
                $start = $token[2] + strlen($token[1]);
            } elseif (self::isKeyword($token, ['END'])) {
                $end = $token[2];
            }
        }
        return $start === null || $end === null ? null : trim(substr($sql, $start, $end - $start));
    }

    /** Expression of a CHECK constraint for comparison: without name, comments and spacing, which SQLite keeps as written. */
    public static function checkText(string $check): string
    {
        foreach (self::tokenize($check) as $token) {
            if ($token[0] === 'group') {
                return self::compact($token[1]);
            }
        }
        return '';
    }

    private static function compact(string $sql): string
    {
        $out = '';
        foreach (self::tokenize($sql) as $token) {
            $text = $token[0] === 'group' ? '(' . self::compact(substr($token[1], 1, -1)) . ')' : ($token[0] === 'word' ? strtolower($token[1]) : $token[1]);
            $out .= ($out !== '' && $token[0] === 'word' && preg_match('/\w$/', $out) ? ' ' : '') . $text;
        }
        return $out;
    }

    /**
     * CHECK constraints of the columns and the table, in the order of the source.
     * @param array $parsed parse()
     * @return array<int,array{name:?string,definition:string}>
     */
    public static function checks(array $parsed): array
    {
        $parts = array_merge([], ...array_values(array_column($parsed['columns'], 'clauses')));
        $out = [];
        foreach (array_merge($parts, $parsed['constraints']) as $part) {
            if ($part['kind'] === 'CHECK') {
                $tokens = self::tokenize($part['text']);
                $group = array_values(array_filter($tokens, static fn(array $token): bool => $token[0] === 'group'))[0][1] ?? '';
                $out[] = ['name' => self::isKeyword($tokens[0], ['CONSTRAINT']) ? self::unquote($tokens[1]) : null, 'definition' => 'CHECK ' . $group];
            }
        }
        return $out;
    }

    /** @param array $parsed parse() @return string[] foreign keys in the order SQLite numbers them (last one first in the PRAGMA) */
    public static function foreignKeys(array $parsed): array
    {
        $out = [];
        foreach ($parsed['columns'] as $column) {
            foreach ($column['clauses'] as $clause) {
                if ($clause['kind'] === 'REFERENCES') {
                    $out[] = $clause['text'];
                }
            }
        }
        foreach ($parsed['constraints'] as $constraint) {
            if ($constraint['kind'] === 'FOREIGN') {
                $out[] = $constraint['text'];
            }
        }
        return $out;
    }

    /** A word token can be a qualified name: "NEW.id". */
    private static function isNamed(array $token, string $name): bool
    {
        if ($token[0] === 'word') {
            return in_array(strtolower($name), explode('.', strtolower($token[1])), true) || strcasecmp($token[1], $name) === 0;
        }
        return $token[0] === 'ident' && strcasecmp(self::unquote($token), $name) === 0;
    }

    /** @param string[] $keywords */
    private static function isKeyword(array $token, array $keywords): bool
    {
        return $token[0] === 'word' && in_array(strtoupper($token[1]), $keywords, true);
    }

    /** Column definition from its tokens (name first). */
    private static function column(string $item, array $tokens): array
    {
        $col = ['name' => self::unquote($tokens[0]), 'collation' => null, 'generated' => null, 'stored' => false, 'checks' => [], 'autoincrement' => false];
        $col += self::columnParts($item, $tokens);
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

    /** @return array{text:string,head:string,type:string,clauses:list<array{kind:string,text:string}>} */
    private static function columnParts(string $item, array $tokens): array
    {
        $starts = []; // token index => kind
        $isNamed = false; // after "CONSTRAINT x", which belongs to the clause that follows
        $n = count($tokens);
        for ($i = 1; $i < $n; $i++) {
            if (self::isKeyword($tokens[$i], ['CONSTRAINT'])) {
                $starts[$i++] = '';
                $isNamed = true;
                continue;
            }
            if (self::isKeyword($tokens[$i], ['SET', 'MATCH', 'CONFLICT'])) {
                $i++; // SET NULL / SET DEFAULT of a foreign key
                continue;
            }
            if (!self::isKeyword($tokens[$i], self::COLUMN_CLAUSES)) {
                continue;
            }
            $kind = strtoupper($tokens[$i][1]);
            if ($kind === 'NOT' && !self::isKeyword($tokens[$i + 1] ?? ['', ''], ['NULL'])) {
                continue; // NOT DEFERRABLE
            }
            if ($kind === 'AS' && end($starts) === 'GENERATED') {
                continue;
            }
            $starts[$isNamed ? (int) array_key_last($starts) : $i] = $kind;
            $isNamed = false;
            if (in_array($kind, ['NOT', 'DEFAULT', 'COLLATE', 'REFERENCES'], true)) {
                $i++; // the word after it is its value
            }
        }
        $bounds = array_keys($starts);
        $typeEnd = $bounds[0] ?? $n;
        $clauses = [];
        foreach ($bounds as $k => $from) {
            $clauses[] = ['kind' => $starts[$from], 'text' => self::source($item, $tokens, $from, $bounds[$k + 1] ?? $n)];
        }
        return [
            'text' => self::source($item, $tokens, null, null),
            'head' => self::source($item, $tokens, null, 1),
            'type' => self::source($item, $tokens, 1, $typeEnd),
            'clauses' => $clauses,
        ];
    }

    /** Source from token $from up to (not including) token $to; null = from / to the end, comments included. */
    private static function source(string $item, array $tokens, ?int $from, ?int $to): string
    {
        if ($from !== null && $from >= $to) {
            return '';
        }
        $start = $from === null ? 0 : $tokens[$from][2];
        $last = $tokens[($to ?? count($tokens)) - 1];
        $end = $last[2] + strlen($last[1]);
        if ($to === null && $end < strlen($item)) {
            return $item . "\n"; // ends with a comment, possibly up to the end of the line
        }
        return substr($item, $start, $end - $start);
    }

    /** Table constraints of one item; the commas between them are optional in SQLite. */
    private static function constraints(string $item, array $tokens): array
    {
        $starts = [0];
        foreach ($tokens as $i => $token) {
            $isNamed = $i >= 2 && self::isKeyword($tokens[$i - 2], ['CONSTRAINT']);
            if ($i > 0 && !$isNamed && self::isKeyword($token, array_merge(self::TABLE_CONSTRAINTS, ['CONSTRAINT']))) {
                $starts[] = $i;
            }
        }
        $out = [];
        foreach ($starts as $k => $from) {
            $isLast = !isset($starts[$k + 1]);
            $to = $isLast ? count($tokens) : $starts[$k + 1];
            $hasName = self::isKeyword($tokens[$from], ['CONSTRAINT']);
            $kind = strtoupper($tokens[$from + ($hasName ? 2 : 0)][1] ?? '');
            $text = self::source($item, $tokens, $k === 0 ? null : $from, $isLast && $k === 0 ? null : $to);
            $columns = [];
            foreach (array_slice($tokens, $from, $to - $from) as $token) {
                if ($token[0] === 'group' && $kind !== 'CHECK') {
                    foreach (self::splitTopLevel(substr($token[1], 1, -1)) as $column) {
                        $columns[] = self::unquote(self::tokenize($column)[0] ?? ['word', '']);
                    }
                    break;
                }
            }
            $out[] = ['kind' => $kind, 'name' => $hasName ? self::unquote($tokens[$from + 1]) : null, 'columns' => $columns, 'text' => $text];
        }
        return $out;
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

    /** Tokens: [type, text, offset] with type word|ident|string|group|punct (comments dropped). */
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
                    $tokens[] = ['string', substr($s, $i, $skip - $i), $i];
                } elseif ($c === '"' || $c === '`' || $c === '[') {
                    $tokens[] = ['ident', substr($s, $i, $skip - $i), $i];
                }
                $i = $skip;
                continue;
            }
            if ($c === '(') {
                $end = self::scanGroup($s, $i);
                $tokens[] = ['group', substr($s, $i, $end - $i), $i];
                $i = $end;
                continue;
            }
            if (preg_match('/[A-Za-z0-9_$\x80-\xff]/', $c)) {
                $j = $i;
                while ($j < $n && preg_match('/[A-Za-z0-9_$\x80-\xff.]/', $s[$j])) {
                    $j++;
                }
                $tokens[] = ['word', substr($s, $i, $j - $i), $i];
                $i = $j;
                continue;
            }
            $tokens[] = ['punct', $c, $i];
            $i++;
        }
        return $tokens;
    }
}
