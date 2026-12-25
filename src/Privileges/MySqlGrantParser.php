<?php

declare(strict_types=1);

namespace Ldb\Privileges;

/**
 * Parser for MySQL / MariaDB `SHOW GRANTS` lines. Understands
 *   GRANT <priv [(col, …)], …> ON <*.* | db.* | db.tbl | FUNCTION db.f | PROCEDURE db.p> TO <acct> … [WITH GRANT OPTION]
 *   GRANT <role, …> TO <acct> [WITH ADMIN OPTION]
 * Other lines (PROXY, partial REVOKE …) return null.
 */
final class MySqlGrantParser
{
    /** @var array<int,array{t:string,v:string}> */
    private array $tokens;
    private int $pos = 0;

    private function __construct(string $line)
    {
        $this->tokens = self::tokenize($line);
    }

    /**
     * @return array|null
     *   {type:'privileges', on:{level:'global'|'database'|'table'|'routine', db?, table?, routine_type?},
     *    privileges:[{name, columns:?string[]}], grant_option:bool, grantee:string}
     *   | {type:'roles', roles:[{name, host:?string}], admin_option:bool, grantee:string}
     */
    public static function parse(string $line): ?array
    {
        $p = new self(trim($line));
        if (!$p->atWord('GRANT')) {
            return null;
        }
        $p->pos++;
        if (!$p->atEnd() && $p->tokens[$p->pos]['t'] !== 'word') {
            $roles = $p->roles();
            return [
                'type' => 'roles',
                'roles' => $roles,
                'admin_option' => $p->hasPhrase(['WITH', 'ADMIN', 'OPTION']),
                'grantee' => $p->grantee(),
            ];
        }
        $privs = $p->privileges();
        if ($p->atEnd()) {
            return null;
        }
        $p->pos++; // ON
        $on = $p->target();
        if ($on === null || in_array('PROXY', array_column($privs, 'name'), true)) {
            return null;
        }
        return [
            'type' => 'privileges',
            'on' => $on,
            'privileges' => $privs,
            'grant_option' => $p->hasPhrase(['WITH', 'GRANT', 'OPTION']),
            'grantee' => $p->grantee(),
        ];
    }

    /** User or role name after TO (without host). */
    private function grantee(): string
    {
        return (string) ($this->tokens[$this->pos + 1]['v'] ?? '');
    }

    /** Role list up to TO: `r`@`h`, `r2` */
    private function roles(): array
    {
        $roles = [];
        for (; !$this->atEnd() && !$this->atWord('TO'); $this->pos++) {
            if (!$this->atName()) {
                continue;
            }
            $role = ['name' => $this->tokens[$this->pos]['v'], 'host' => null];
            if ($this->isPunctuation($this->pos + 1, '@') && isset($this->tokens[$this->pos + 2])) {
                $this->pos += 2;
                $role['host'] = $this->tokens[$this->pos]['v'];
            }
            $roles[] = $role;
        }
        return $roles;
    }

    /** Privilege list up to ON: SELECT (`a`, `b`), LOCK TABLES, … */
    private function privileges(): array
    {
        $privs = [];
        $words = [];
        for (; !$this->atEnd() && !$this->atWord('ON'); $this->pos++) {
            if ($this->tokens[$this->pos]['t'] === 'word') {
                $words[] = strtoupper($this->tokens[$this->pos]['v']);
            } elseif ($this->isPunctuation($this->pos, '(')) {
                $privs[] = ['name' => implode(' ', $words), 'columns' => $this->columns()];
                $words = [];
            } elseif ($this->isPunctuation($this->pos, ',')) {
                if ($words) {
                    $privs[] = ['name' => implode(' ', $words), 'columns' => null];
                }
                $words = [];
            }
        }
        if ($words) {
            $privs[] = ['name' => implode(' ', $words), 'columns' => null];
        }
        return $privs;
    }

    /** Column names from the current `(` up to its `)`. */
    private function columns(): array
    {
        $cols = [];
        for ($this->pos++; !$this->atEnd() && !$this->isPunctuation($this->pos, ')'); $this->pos++) {
            if ($this->tokens[$this->pos]['t'] !== 'p') {
                $cols[] = $this->tokens[$this->pos]['v'];
            }
        }
        return $cols;
    }

    /** What the privileges are granted on (between ON and TO); null when it is no such object. */
    private function target(): ?array
    {
        $routineType = null;
        foreach (['TABLE', 'FUNCTION', 'PROCEDURE', 'PACKAGE'] as $kind) {
            if ($this->atWord($kind)) {
                $routineType = $kind === 'TABLE' ? null : $kind;
                $this->pos++;
                break;
            }
        }
        $parts = [];
        for (; !$this->atEnd() && !$this->atWord('TO'); $this->pos++) {
            if ($this->tokens[$this->pos]['t'] !== 'p' || $this->isPunctuation($this->pos, '*')) {
                $parts[] = $this->tokens[$this->pos]['v'];
            }
        }
        if (count($parts) === 1) {
            $parts = $parts[0] === '*' ? ['*', '*'] : [null, $parts[0]];
        }
        if (count($parts) !== 2) {
            return null;
        }
        [$db, $obj] = $parts;
        if ($routineType !== null) {
            return ['level' => 'routine', 'routine_type' => $routineType, 'db' => $db, 'name' => $obj];
        }
        if ($obj !== '*') {
            return ['level' => 'table', 'db' => $db, 'table' => $obj];
        }
        return $db === '*' ? ['level' => 'global'] : ['level' => 'database', 'db' => $db];
    }

    /**
     * Escape a literal database name for use as a database-level grant pattern
     * (`GRANT … ON `db`.*`): `\`, `_` and `%` are wildcards/escapes there.
     */
    public static function escapePattern(string $db): string
    {
        return preg_replace('/[\\\\_%]/', '\\\\$0', $db);
    }

    /** Reverse of escapePattern: `\\`, `\_` and `\%` become the plain character. */
    public static function unescapePattern(string $raw): string
    {
        return preg_replace('/\\\\([\\\\_%])/', '$1', $raw);
    }

    /** Does a stored database pattern contain an unescaped `_` or `%` wildcard? */
    public static function hasWildcard(string $raw): bool
    {
        $n = strlen($raw);
        for ($i = 0; $i < $n; $i++) {
            $c = $raw[$i];
            if ($c === '\\') {
                $i++;
            } elseif ($c === '_' || $c === '%') {
                return true;
            }
        }
        return false;
    }

    private function atEnd(): bool
    {
        return !isset($this->tokens[$this->pos]);
    }

    private function atWord(string $word): bool
    {
        return $this->isWord($this->pos, $word);
    }

    /** At a quoted name. */
    private function atName(): bool
    {
        return in_array($this->tokens[$this->pos]['t'], ['id', 'str'], true);
    }

    private function isWord(int $i, string $word): bool
    {
        return isset($this->tokens[$i]) && $this->tokens[$i]['t'] === 'word' && strtoupper($this->tokens[$i]['v']) === $word;
    }

    private function isPunctuation(int $i, string $c): bool
    {
        return isset($this->tokens[$i]) && $this->tokens[$i]['t'] === 'p' && $this->tokens[$i]['v'] === $c;
    }

    /** Do the words of $phrase follow each other anywhere from the current token on? */
    private function hasPhrase(array $phrase): bool
    {
        for ($i = $this->pos; isset($this->tokens[$i]); $i++) {
            foreach ($phrase as $k => $word) {
                if (!$this->isWord($i + $k, $word)) {
                    continue 2;
                }
            }
            return true;
        }
        return false;
    }

    /** Tokens: word (bare), id (`…`/"…"), str ('…'), p (punctuation). */
    private static function tokenize(string $s): array
    {
        $out = [];
        $len = strlen($s);
        $i = 0;
        while ($i < $len) {
            $c = $s[$i];
            if (ctype_space($c)) {
                $i++;
                continue;
            }
            if ($c === '`' || $c === '"' || $c === "'") {
                $q = $c;
                $v = '';
                $i++;
                while ($i < $len) {
                    if ($q === "'" && $s[$i] === '\\' && $i + 1 < $len) {
                        $v .= $s[$i + 1];
                        $i += 2;
                        continue;
                    }
                    if ($s[$i] === $q) {
                        if ($i + 1 < $len && $s[$i + 1] === $q) {
                            $v .= $q;
                            $i += 2;
                            continue;
                        }
                        break;
                    }
                    $v .= $s[$i];
                    $i++;
                }
                $i++;
                $out[] = ['t' => $q === "'" ? 'str' : 'id', 'v' => $v];
                continue;
            }
            if (preg_match('/[A-Za-z0-9_$\x80-\xff]/', $c)) {
                $j = $i;
                while ($j < $len && preg_match('/[A-Za-z0-9_$\x80-\xff]/', $s[$j])) {
                    $j++;
                }
                $out[] = ['t' => 'word', 'v' => substr($s, $i, $j - $i)];
                $i = $j;
                continue;
            }
            $out[] = ['t' => 'p', 'v' => $c];
            $i++;
        }
        return $out;
    }
}
