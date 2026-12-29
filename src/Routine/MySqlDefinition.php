<?php

declare(strict_types=1);

namespace Ldb\Routine;

/**
 * Parts of a SHOW CREATE PROCEDURE / FUNCTION / TRIGGER / EVENT statement as they were written.
 * information_schema decodes the escapes in bodies ('\n' becomes a line break) and leaves out the
 * character set of parameters.
 */
final class MySqlDefinition
{
    /** Quoted text, comment, word or a single other character. */
    private const TOKEN = '/\G(?:(?<space>\s++|--(?=\s)[^\n]*+|#[^\n]*+|\/\*(?![!M]).*?\*\/)'
        . '|(?<quoted>\'(?:[^\'%1$s]++|%2$s\'\')*+\'|"(?:[^"%1$s]++|%2$s"")*+"|`(?:[^`]++|``)*+`)'
        . '|(?<word>[\w$\x80-\xFF]++)|.)/s';

    private const CHARACTERISTICS = '/^(?:LANGUAGE SQL|(?:NOT )?DETERMINISTIC|CONTAINS SQL|NO SQL|(?:READS|MODIFIES) SQL DATA'
        . '|SQL SECURITY (?:DEFINER|INVOKER)|COMMENT \')/';

    private string $ddl;
    private bool $backslashEscapes;
    /** @var list<array{0:string,1:int,2:int}> upper-cased word, or first character of anything else; start; end */
    private array $tokens = [];

    /** @param bool $backslashEscapes false when the object was created with NO_BACKSLASH_ESCAPES */
    public function __construct(string $ddl, bool $backslashEscapes = true)
    {
        $this->ddl = $ddl;
        $this->backslashEscapes = $backslashEscapes;
        $pattern = sprintf(self::TOKEN, $backslashEscapes ? '\\\\' : '', $backslashEscapes ? '\\\\.|' : '');
        $offset = 0;
        while (preg_match($pattern, $ddl, $m, PREG_UNMATCHED_AS_NULL, $offset)) {
            $end = $offset + strlen($m[0]);
            if ($m['space'] === null) {
                $this->tokens[] = [$m['word'] !== null ? strtoupper($m['word']) : $m[0][0], $offset, $end];
            }
            $offset = $end;
        }
    }

    /**
     * Null when the text has another form (sql_mode ORACLE).
     * @return array{parameters:list<array{mode:string,name:string,type:string}>,returns:?string,body:string}|null
     */
    public function routine(): ?array
    {
        $kinds = array_values(array_intersect(array_column($this->tokens, 0), ['PROCEDURE', 'FUNCTION']));
        $isFunction = ($kinds[0] ?? '') === 'FUNCTION';
        $open = $this->find(['(']);
        $close = $open === null ? null : $this->closing($open);
        if ($close === null || ($isFunction && $this->word($close + 1) !== 'RETURNS')) {
            return null;
        }
        $next = $close + 1;
        $returns = null;
        if ($isFunction) {
            $next = $this->lineEnd($close + 2);
            $returns = $this->text($close + 2, $next);
        }
        while (($count = $this->characteristicLength($next)) > 0) {
            $next += $count;
        }
        $body = $this->rest($next);
        return $body === null ? null : [
            'parameters' => $this->parameters($open + 1, $close, !$isFunction),
            'returns' => $returns,
            'body' => $body,
        ];
    }

    public function triggerBody(): ?string
    {
        $row = $this->find(['FOR', 'EACH', 'ROW']);
        if ($row === null) {
            return null;
        }
        $body = $row + 3;
        if (in_array($this->word($body), ['FOLLOWS', 'PRECEDES'], true)) {
            $body += 2;
        }
        return $this->rest($body);
    }

    /** The statement with FOLLOWS / PRECEDES …, which the server leaves out. */
    public function withTriggerOrder(string $order): string
    {
        $row = $this->find(['FOR', 'EACH', 'ROW']);
        return $row === null ? $this->ddl : substr_replace($this->ddl, ' ' . $order, $this->tokens[$row + 2][2], 0);
    }

    public function eventBody(): ?string
    {
        $do = $this->find(['DO']);
        return $do === null ? null : $this->rest($do + 1);
    }

    /** @return list<array{mode:string,name:string,type:string}> parameters between the tokens $from and $to */
    private function parameters(int $from, int $to, bool $withMode): array
    {
        $parameters = [];
        $depth = 0;
        $start = $from;
        for ($i = $from; $i <= $to; $i++) {
            $token = $this->word($i);
            if ($i < $to && ($depth > 0 || $token !== ',')) {
                $depth += ['(' => 1, ')' => -1][$token] ?? 0;
                continue;
            }
            if ($i > $start) {
                $hasMode = $withMode && $i - $start > 2 && in_array($this->word($start), ['IN', 'OUT', 'INOUT'], true);
                $name = $hasMode ? $start + 1 : $start;
                $parameters[] = [
                    'mode' => $hasMode ? $this->word($start) : 'IN',
                    'name' => RoutineEditor::unquoteIdent($this->text($name, $name + 1)),
                    'type' => $this->text($name + 1, $i),
                ];
            }
            $start = $i + 1;
        }
        return $parameters;
    }

    /** Number of tokens of the characteristic (DETERMINISTIC, COMMENT '…', …) at $index, 0 when there is none. */
    private function characteristicLength(int $index): int
    {
        $words = implode(' ', array_column(array_slice($this->tokens, $index, 3), 0));
        return preg_match(self::CHARACTERISTICS, $words, $m) ? substr_count($m[0], ' ') + 1 : 0;
    }

    /** @param string[] $words */
    private function find(array $words): ?int
    {
        for ($i = 0, $count = count($this->tokens); $i < $count; $i++) {
            if (array_column(array_slice($this->tokens, $i, count($words)), 0) === $words) {
                return $i;
            }
        }
        return null;
    }

    /** Index of the ")" that closes the "(" at $open. */
    private function closing(int $open): ?int
    {
        $depth = 0;
        for ($i = $open, $count = count($this->tokens); $i < $count; $i++) {
            $depth += ['(' => 1, ')' => -1][$this->word($i)] ?? 0;
            if ($depth === 0) {
                return $i;
            }
        }
        return null;
    }

    /** Index of the first token on another line than the one before it: the server ends the return type with a line break. */
    private function lineEnd(int $index): int
    {
        do {
            $index++;
        } while (isset($this->tokens[$index])
            && strpos(substr($this->ddl, $this->tokens[$index - 1][2], $this->tokens[$index][1] - $this->tokens[$index - 1][2]), "\n") === false);
        return $index;
    }

    private function word(int $index): string
    {
        return $this->tokens[$index][0] ?? '';
    }

    /** Text of the tokens from $from to before $to, without comments and with \' as '' (RoutineEditor::type()). */
    private function text(int $from, int $to): string
    {
        $text = '';
        for ($i = $from; $i < $to && isset($this->tokens[$i]); $i++) {
            $gap = $i > $from && $this->tokens[$i][1] > $this->tokens[$i - 1][2] ? ' ' : '';
            $token = substr($this->ddl, $this->tokens[$i][1], $this->tokens[$i][2] - $this->tokens[$i][1]);
            $text .= $gap . ($token[0] === "'" ? "'" . $this->withoutQuoteEscapes(substr($token, 1, -1)) . "'" : $token);
        }
        return $text;
    }

    private function withoutQuoteEscapes(string $quoted): string
    {
        return $this->backslashEscapes
            ? (string) preg_replace_callback('/\\\\(.)/s', static fn(array $m): string => $m[1] === "'" ? "''" : $m[0], $quoted)
            : $quoted;
    }

    /** Everything after the token before $index, comments included; null when there is nothing. */
    private function rest(int $index): ?string
    {
        if (!isset($this->tokens[$index])) {
            return null;
        }
        return trim(substr($this->ddl, $this->tokens[$index - 1][2]));
    }
}
