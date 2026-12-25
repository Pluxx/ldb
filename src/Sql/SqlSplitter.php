<?php

declare(strict_types=1);

namespace Ldb\Sql;

use Ldb\Http\ApiException;

/**
 * Splits SQL scripts into individual statements.
 *
 * Understands '…' "…" `…` [ … ] quoting (per dialect), -- / # / C-style comments (nested in
 * PostgreSQL and SQL Server), PostgreSQL $tag$ dollar quoting, the MySQL client "DELIMITER" command and the
 * SQL Server "GO" batch separator. Leading comments of a statement are dropped; MySQL
 * executable comments (/*! … *\/, /*M! … *\/, /*+ … *\/) are kept as statement content.
 *
 * Compound statements: a ";" inside the body of a routine definition, or on SQL Server inside any
 * BEGIN … END, does not end the statement (see BlockTracker). Unbalanced
 * input loses nothing: GO and the end of input flush the remainder. Not done for a custom
 * DELIMITER (the client semantics already work there).
 *
 * SQL Server statements that share a DECLAREd variable are returned as one (see TsqlVariables).
 *
 * Streaming: feed() accepts arbitrary chunks and returns the statements completed so far;
 * finish() flushes the remainder. Memory stays bounded by the largest single statement (after a DECLARE
 * by MAX_HELD more).
 *
 * Options (second constructor argument):
 *  - keepLeadingComments (bool, default false): keep comments that precede a statement as part of it
 *    (import behaviour); comment-only fragments are still dropped.
 *  - stripBom (bool, default false): drop a leading UTF-8 byte order mark.
 *  - go (bool, default true for sqlsrv): treat "GO" lines as batch separators.
 *  - wholeBatches (bool, default = go): once a GO line was seen, every batch is returned as ONE
 *    statement, unsplit (sqlcmd / SSMS semantics); a script without GO is split at ";" as usual.
 *    The first batch is held back until its GO (or the end), so memory grows with batch size —
 *    importers should pass false. "GO 5" returns the batch five times; without wholeBatches it is an error.
 *  - nestedComments (bool, default true for pgsql and sqlsrv): block comments nest.
 */
final class SqlSplitter
{
    private const NORMAL = 0;
    private const QUOTED = 1;
    private const LINE_COMMENT = 2;
    private const BLOCK_COMMENT = 3;
    private const DOLLAR = 4;

    /** Bytes to hold back after a DECLARE while looking for uses of the variable, unless wholeBatches. */
    private const MAX_HELD = 16777216;

    /** Highest count of "GO n". */
    private const MAX_REPEATS = 1000;

    private string $dialect;
    private bool $mysql;
    private bool $pgsql;
    private bool $sqlite;
    private bool $sqlsrv;

    private bool $keepComments;
    private bool $stripBom;
    private bool $goBatches;
    private bool $wholeBatches;
    private bool $nestedComments;
    private bool $bomPending;
    private BlockTracker $blocks;

    private string $delimiter = ';';
    private string $buffer = '';
    private int $pos = 0;
    private int $state = self::NORMAL;
    /** Offset of the first content character of the current statement, -1 when none yet. */
    private int $contentStart = -1;
    /** Offset of the first leading comment of the current statement (keepLeadingComments), -1 when none. */
    private int $leadStart = -1;
    private string $closeQuote = '';
    private bool $backslashEscapes = false;
    private int $commentDepth = 0;
    private string $dollarTag = '';

    /** Characters of unquoted words/numbers (ASCII letters, digits, _, $ and all non-ASCII bytes). */
    private const IDENT = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_$"
        . "\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8A\x8B\x8C\x8D\x8E\x8F\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9A\x9B\x9C\x9D\x9E\x9F"
        . "\xA0\xA1\xA2\xA3\xA4\xA5\xA6\xA7\xA8\xA9\xAA\xAB\xAC\xAD\xAE\xAF\xB0\xB1\xB2\xB3\xB4\xB5\xB6\xB7\xB8\xB9\xBA\xBB\xBC\xBD\xBE\xBF"
        . "\xC0\xC1\xC2\xC3\xC4\xC5\xC6\xC7\xC8\xC9\xCA\xCB\xCC\xCD\xCE\xCF\xD0\xD1\xD2\xD3\xD4\xD5\xD6\xD7\xD8\xD9\xDA\xDB\xDC\xDD\xDE\xDF"
        . "\xE0\xE1\xE2\xE3\xE4\xE5\xE6\xE7\xE8\xE9\xEA\xEB\xEC\xED\xEE\xEF\xF0\xF1\xF2\xF3\xF4\xF5\xF6\xF7\xF8\xF9\xFA\xFB\xFC\xFD\xFE\xFF";

    // ---- wholeBatches ----
    private bool $sawGo = false;
    /** The count of the last GO line. */
    private int $repeats = 1;
    /** Offset of the first content of the current batch or of the first held statement, -1 when none yet. */
    private int $batchStart = -1;
    /** @var list<array{0:int,1:int}> held statements, split at ";": offset after batchStart and length */
    private array $held = [];

    /**
     * @param string $dialect mysql | pgsql | sqlite | sqlsrv
     * @param array{keepLeadingComments?:bool,stripBom?:bool,go?:bool,wholeBatches?:bool,nestedComments?:bool} $options
     */
    public function __construct(string $dialect = 'mysql', array $options = [])
    {
        $this->dialect = strtolower($dialect);
        $this->mysql = $this->dialect === 'mysql';
        $this->pgsql = $this->dialect === 'pgsql';
        $this->sqlite = $this->dialect === 'sqlite';
        $this->sqlsrv = $this->dialect === 'sqlsrv';
        $this->keepComments = (bool) ($options['keepLeadingComments'] ?? false);
        $this->stripBom = (bool) ($options['stripBom'] ?? false);
        $this->goBatches = (bool) ($options['go'] ?? $this->sqlsrv);
        $this->wholeBatches = $this->sqlsrv && $this->goBatches && (bool) ($options['wholeBatches'] ?? true);
        $this->nestedComments = (bool) ($options['nestedComments'] ?? ($this->pgsql || $this->sqlsrv));
        $this->bomPending = $this->stripBom;
        $this->blocks = new BlockTracker($this->dialect);
    }

    /** @return string[] */
    public static function splitSql(string $sql, string $dialect = 'mysql', array $options = []): array
    {
        return (new self($dialect, $options))->split($sql);
    }

    /** Split a complete script. Resets any previous streaming state. @return string[] */
    public function split(string $sql): array
    {
        $this->reset();
        $out = $this->feed($sql);
        foreach ($this->finish() as $stmt) {
            $out[] = $stmt;
        }
        return $out;
    }

    /** Add a chunk; returns statements that are complete now. @return string[] */
    public function feed(string $chunk): array
    {
        $this->buffer .= $chunk;
        return $this->scan(false);
    }

    /** Flush the trailing statement (if any) and reset. @return string[] */
    public function finish(): array
    {
        $out = $this->scan(true);
        $this->reset();
        return $out;
    }

    /**
     * Pull chunks from a reader callback (function(int $bytes): string|false, '' / false at EOF)
     * and yield statements one by one.
     * @return \Generator<int,string>
     */
    public function splitReader(callable $read, int $chunkSize = 65536): \Generator
    {
        $this->reset();
        $chunkSize = max(16, $chunkSize);
        while (true) {
            $chunk = $read($chunkSize);
            if ($chunk === false || $chunk === '' || $chunk === null) {
                break;
            }
            foreach ($this->feed($chunk) as $stmt) {
                yield $stmt;
            }
        }
        foreach ($this->finish() as $stmt) {
            yield $stmt;
        }
    }

    public function reset(): void
    {
        $this->delimiter = ';';
        $this->buffer = '';
        $this->pos = 0;
        $this->state = self::NORMAL;
        $this->contentStart = -1;
        $this->leadStart = -1;
        $this->bomPending = $this->stripBom;
        $this->commentDepth = 0;
        $this->dollarTag = '';
        $this->closeQuote = '';
        $this->sawGo = false;
        $this->batchStart = -1;
        $this->held = [];
        $this->blocks->reset();
    }

    /** Whether a statement (SqlLexer tokens) starts like one whose body may contain ";". */
    public static function isRoutineDefinition(array $tokens, string $dialect): bool
    {
        return BlockTracker::isRoutineDefinition($tokens, $dialect);
    }

    /** The tokens of the current statement matter for the block tracker (not with a custom DELIMITER). */
    private function tracking(): bool
    {
        return $this->delimiter === ';' && $this->blocks->active();
    }

    /** @return string[] */
    private function scan(bool $final): array
    {
        $out = [];
        $buf = $this->buffer;
        $len = strlen($buf);
        $pos = $this->pos;

        if ($this->bomPending) {
            if ($len < 3 && !$final && strncmp($buf, "\xEF\xBB\xBF", $len) === 0) {
                return $out; // possibly a split BOM
            }
            $this->bomPending = false;
            if (strncmp($buf, "\xEF\xBB\xBF", 3) === 0) {
                $buf = (string) substr($buf, 3);
                $len = strlen($buf);
                $pos = max(0, $pos - 3);
            }
        }

        while ($pos < $len) {
            if ($this->state !== self::NORMAL) {
                if (!$this->skipOpaque($buf, $pos, $len, $final)) {
                    break;
                }
                continue;
            }

            if ($this->contentStart < 0) {
                $pos += strspn($buf, " \t\r\n\f\v", $pos);
                if ($pos >= $len) {
                    break;
                }
            }
            $c = $buf[$pos];

            // Comments
            if ($c === '-' || $c === '/' || ($c === '#' && $this->mysql)) {
                $r = $this->commentStart($buf, $pos, $len, $final);
                if ($r === -2) {
                    break;
                }
                if ($r > 0) {
                    if ($this->keepComments && $this->contentStart < 0 && $this->leadStart < 0) {
                        $this->leadStart = $pos;
                    }
                    $pos += $r;
                    continue;
                }
            }

            if ($this->contentStart < 0) {
                // Client commands only valid at the start of a statement.
                if ($this->mysql && ($c === 'D' || $c === 'd')) {
                    $r = $this->delimiterCommand($buf, $pos, $len, $final);
                    if ($r === -2) {
                        break;
                    }
                    if ($r >= 0) {
                        $this->leadStart = -1;
                        $this->blocks->reset();
                        $pos = $r;
                        continue;
                    }
                }
                if ($this->sqlsrv && $this->goBatches && ($c === 'G' || $c === 'g')) {
                    $r = $this->goLine($buf, $pos, $len, $final);
                    if ($r === -2) {
                        break;
                    }
                    if ($r >= 0) {
                        $this->endBatch($out, $buf, $pos, false);
                        $pos = $r;
                        continue;
                    }
                }
            }

            // Delimiter
            $dlen = strlen($this->delimiter);
            if ($c === $this->delimiter[0]) {
                if ($dlen > 1 && $pos + $dlen > $len && !$final
                    && strncmp(substr($buf, $pos), $this->delimiter, $len - $pos) === 0) {
                    break;
                }
                if ($dlen === 1 || substr_compare($buf, $this->delimiter, $pos, $dlen) === 0) {
                    if ($dlen === 1 && $c === ';' && $this->tracking()) {
                        $this->blocks->token(false, ';');
                        if ($this->blocks->inBlock()) {
                            $pos++; // inside a compound statement body
                            continue;
                        }
                    }
                    $this->emit($out, $buf, $pos);
                    $pos += $dlen;
                    continue;
                }
            }

            if ($this->contentStart < 0) {
                $this->contentStart = $pos;
            }

            // Quotes
            if ($c === "'" || $c === '"' || ($c === '`' && ($this->mysql || $this->sqlite))
                || ($c === '[' && ($this->sqlsrv || $this->sqlite))) {
                $this->closeQuote = $c === '[' ? ']' : $c;
                $this->backslashEscapes = ($this->mysql && $c !== '`')
                    || ($this->pgsql && $c === "'" && $this->isEscapeStringPrefix($buf, $pos));
                $this->state = self::QUOTED;
                if ($this->tracking()) {
                    $this->blocks->token(false, 'Q');
                }
                $pos++;
                continue;
            }

            if ($c === '$' && $this->pgsql && !($pos > 0 && $this->isIdentChar($buf[$pos - 1]))) {
                if (preg_match('/\G\$([A-Za-z_\x80-\xFF][A-Za-z0-9_\x80-\xFF]*)?\$/', $buf, $m, 0, $pos)) {
                    $this->dollarTag = $m[1] ?? '';
                    $this->state = self::DOLLAR;
                    if ($this->tracking()) {
                        $this->blocks->token(false, 'Q');
                    }
                    $pos += strlen($m[0]);
                    continue;
                }
                if (!$final && preg_match('/\G\$[A-Za-z0-9_\x80-\xFF]*\z/', $buf, $m, 0, $pos)) {
                    break; // possibly an incomplete tag at the chunk boundary
                }
            }

            if ($c === "\n" && $this->sqlsrv && $this->goBatches) {
                $r = $this->goLine($buf, $pos + 1, $len, $final);
                if ($r === -2) {
                    break;
                }
                if ($r >= 0) {
                    $this->endBatch($out, $buf, $pos, false);
                    $pos = $r;
                    continue;
                }
            }

            if ($this->tracking()) {
                if (!$this->trackToken($buf, $pos, $len, $final)) {
                    break;
                }
                continue;
            }
            if ($this->sqlsrv && $this->delimiter === ';') {
                if (!$this->skipToBegin($buf, $pos, $len, $final)) {
                    break;
                }
                continue;
            }

            $pos++;
            $pos += strcspn($buf, $this->specials(), $pos);
        }

        if ($final) {
            $this->endBatch($out, $buf, $len, true);
            $pos = $len;
        }

        $this->compact($buf, $pos);
        return $out;
    }

    /** Keep only the unfinished statement (or batch) in the buffer. */
    private function compact(string $buf, int $pos): void
    {
        $base = $this->batchStart >= 0 ? $this->batchStart
            : ($this->leadStart >= 0 ? $this->leadStart : ($this->contentStart >= 0 ? $this->contentStart : $pos));
        $this->buffer = $base > 0 ? (string) substr($buf, $base) : $buf;
        $this->pos = $pos - $base;
        foreach (['batchStart', 'contentStart', 'leadStart'] as $offset) {
            if ($this->$offset >= 0) {
                $this->$offset -= $base;
            }
        }
    }

    /**
     * Advance $pos inside a quoted token, comment or dollar-quoted string, up to its end if it is in
     * the buffer. Returns false when more input is needed.
     */
    private function skipOpaque(string $buf, int &$pos, int $len, bool $final): bool
    {
        switch ($this->state) {
            case self::QUOTED:
                return $this->skipQuoted($buf, $pos, $len, $final);
            case self::BLOCK_COMMENT:
                return $this->skipBlockComment($buf, $pos, $len, $final);
            case self::LINE_COMMENT:
                $nl = strpos($buf, "\n", $pos);
                if ($nl === false) {
                    $pos = $len;
                    return false;
                }
                $pos = $nl; // the newline itself is processed in NORMAL state (GO detection)
                break;
            case self::DOLLAR:
                $close = '$' . $this->dollarTag . '$';
                $found = strpos($buf, $close, $pos);
                if ($found === false) {
                    $pos = $final ? $len : max($pos, $len - strlen($close) + 1);
                    return false;
                }
                $pos = $found + strlen($close);
                break;
        }
        $this->state = self::NORMAL;
        return true;
    }

    private function skipQuoted(string $buf, int &$pos, int $len, bool $final): bool
    {
        $q = $this->closeQuote;
        $stop = $this->backslashEscapes ? $q . '\\' : $q;
        while (true) {
            $pos += strcspn($buf, $stop, $pos);
            if ($pos >= $len || ($pos + 1 >= $len && !$final)) {
                return false; // the next character decides
            }
            if ($buf[$pos] === '\\' || ($pos + 1 < $len && $buf[$pos + 1] === $q)) {
                $pos += 2; // escaped character or doubled quote ('' "" `` ]])
                if ($pos >= $len) {
                    return false;
                }
                continue;
            }
            $pos++;
            $this->state = self::NORMAL;
            return true;
        }
    }

    private function skipBlockComment(string $buf, int &$pos, int $len, bool $final): bool
    {
        while (true) {
            $pos += strcspn($buf, $this->nestedComments ? '*/' : '*', $pos);
            if ($pos + 1 >= $len) {
                if ($final) {
                    $pos = $len;
                }
                return false;
            }
            if ($buf[$pos] === '*' && $buf[$pos + 1] === '/') {
                $pos += 2;
                if (--$this->commentDepth <= 0) {
                    $this->state = self::NORMAL;
                    return true;
                }
            } elseif ($buf[$pos] === '/' && $buf[$pos + 1] === '*') {
                $pos += 2;
                $this->commentDepth++;
            } else {
                $pos++;
            }
        }
    }

    /** Hand the word or character at $pos to the block tracker. Returns false when more input is needed. */
    private function trackToken(string $buf, int &$pos, int $len, bool $final): bool
    {
        $c = $buf[$pos];
        if ($c === ' ' || $c === "\t" || $c === "\r" || $c === "\f" || $c === "\v" || $c === "\n") {
            $pos++;
            return true;
        }
        $wl = strspn($buf, self::IDENT, $pos);
        if ($wl > 0) {
            if ($pos + $wl >= $len && !$final) {
                return false; // the word may continue in the next chunk
            }
            $this->blocks->token(true, strtoupper(substr($buf, $pos, $wl)));
            $pos += $wl;
            return true;
        }
        $this->blocks->token(false, $c);
        $pos++;
        return true;
    }

    /**
     * SQL Server outside blocks: only the word BEGIN matters, so jump from B to B (or the next
     * special character). Returns false when more input is needed.
     */
    private function skipToBegin(string $buf, int &$pos, int $len, bool $final): bool
    {
        $c = $buf[$pos];
        if (($c === 'B' || $c === 'b')
            && !($pos > 0 && ($this->isIdentChar($buf[$pos - 1]) || $buf[$pos - 1] === '.' || $buf[$pos - 1] === '@'))) {
            $wl = strspn($buf, self::IDENT, $pos);
            if ($pos + $wl >= $len && !$final) {
                return false;
            }
            if ($wl === 5 && strncasecmp(substr($buf, $pos, 5), 'BEGIN', 5) === 0) {
                $this->blocks->begin();
                $pos += 5;
                return true;
            }
            $pos += $wl;
        } else {
            $pos++;
        }
        $pos += strcspn($buf, $this->specials() . 'Bb', $pos);
        return true;
    }

    /** @param string[] $out */
    private function emit(array &$out, string $buf, int $end): void
    {
        if ($this->contentStart >= 0) {
            $from = $this->leadStart >= 0 ? $this->leadStart : $this->contentStart;
            $stmt = rtrim(substr($buf, $from, $end - $from));
            if ($stmt !== '') {
                $this->holdOrReturn($out, $buf, $from, $stmt);
            }
        }
        $this->contentStart = -1;
        $this->leadStart = -1;
        $this->blocks->reset();
    }

    /**
     * Return a complete statement, or hold it back while a GO (wholeBatches) or a use of a declared
     * variable may still follow.
     * @param string[] $out
     */
    private function holdOrReturn(array &$out, string $buf, int $from, string $stmt): void
    {
        if (!$this->wholeBatches) {
            $holding = $this->held !== [];
            if ($holding && ($from - $this->batchStart > self::MAX_HELD || TsqlVariables::startsBatch($stmt))) {
                $this->returnHeld($out, $buf);
                $holding = false;
            }
            if (!$holding && !($this->sqlsrv && TsqlVariables::declares($stmt))) {
                $out[] = $stmt;
                return;
            }
        }
        if ($this->batchStart < 0) {
            $this->batchStart = $from;
        }
        $this->held[] = [$from - $this->batchStart, strlen($stmt)];
    }

    /** Return the held statements, those sharing a variable as one. @param string[] $out */
    private function returnHeld(array &$out, string $buf): void
    {
        $statements = [];
        foreach ($this->held as [$offset, $length]) {
            $statements[] = substr($buf, $this->batchStart + $offset, $length);
        }
        foreach (TsqlVariables::groups($statements) as [$first, $last]) {
            $start = $this->held[$first][0];
            // the source text as it is, so that line numbers in errors fit
            $out[] = substr($buf, $this->batchStart + $start, $this->held[$last][0] + $this->held[$last][1] - $start);
        }
        $this->held = [];
        $this->batchStart = -1;
    }

    /**
     * End of a GO batch ($eof false) or of the input. With wholeBatches, a batch is one
     * statement once any GO was seen; without GO the ";"-split statements are returned.
     * @param string[] $out
     */
    private function endBatch(array &$out, string $buf, int $end, bool $eof): void
    {
        if (!$this->wholeBatches) {
            $this->emit($out, $buf, $end);
            $this->returnHeld($out, $buf);
            if (!$eof && $this->repeats !== 1) {
                throw ApiException::badRequest('"GO ' . $this->repeats . '" (run a batch several times) only works in the SQL editor. The batch before it ran once.');
            }
            return;
        }
        if ($eof && !$this->sawGo) {
            $this->emit($out, $buf, $end);
            $this->returnHeld($out, $buf);
        } else {
            $from = $this->batchStart;
            if ($from < 0 && $this->contentStart >= 0) {
                $from = $this->leadStart >= 0 ? $this->leadStart : $this->contentStart;
            }
            if ($from >= 0) {
                $stmt = rtrim(substr($buf, $from, $end - $from));
                for ($i = $stmt === '' ? 0 : ($eof ? 1 : $this->repeats); $i > 0; $i--) {
                    $out[] = $stmt;
                }
            }
            $this->sawGo = $this->sawGo || !$eof;
        }
        $this->held = [];
        $this->batchStart = -1;
        $this->contentStart = -1;
        $this->leadStart = -1;
        $this->blocks->reset();
    }

    /**
     * Detect a comment start at $pos. Returns the number of chars consumed (>0) and switches
     * state, 0 if not a comment, -2 if more input is needed.
     */
    private function commentStart(string $buf, int $pos, int $len, bool $final): int
    {
        $c = $buf[$pos];
        if ($c === '#') {
            $this->state = self::LINE_COMMENT;
            return 1;
        }
        if ($pos + 1 >= $len) {
            return $final ? 0 : -2;
        }
        $n = $buf[$pos + 1];
        if ($c === '-' && $n === '-') {
            if ($this->mysql) {
                // MySQL requires whitespace/control char (or EOF) after "--".
                if ($pos + 2 >= $len) {
                    if (!$final) {
                        return -2;
                    }
                } elseif (ord($buf[$pos + 2]) > 32) {
                    return 0;
                }
            }
            $this->state = self::LINE_COMMENT;
            return 2;
        }
        if ($c === '/' && $n === '*') {
            if ($this->mysql) {
                if ($pos + 3 >= $len && !$final && $pos + 2 < $len && $buf[$pos + 2] === 'M') {
                    return -2;
                }
                if ($pos + 2 >= $len && !$final) {
                    return -2;
                }
                if ($pos + 2 < $len && ($buf[$pos + 2] === '!' || $buf[$pos + 2] === '+'
                    || ($buf[$pos + 2] === 'M' && substr($buf, $pos + 3, 1) === '!'))) {
                    // Executable comment: part of the statement.
                    if ($this->contentStart < 0) {
                        $this->contentStart = $pos;
                    }
                }
            }
            $this->state = self::BLOCK_COMMENT;
            $this->commentDepth = 1;
            return 2;
        }
        return 0;
    }

    /** MySQL client "DELIMITER x" line. Returns position after the line, -1 if none, -2 need more. */
    private function delimiterCommand(string $buf, int $pos, int $len, bool $final): int
    {
        $head = substr($buf, $pos, 10);
        if (strlen($head) < 10 && !$final && strncasecmp('DELIMITER ', $head, strlen($head)) === 0) {
            return -2;
        }
        if (!preg_match('/^DELIMITER[ \t]/i', $head)) {
            return -1;
        }
        $nl = strpos($buf, "\n", $pos);
        if ($nl === false && !$final) {
            return -2;
        }
        $line = substr($buf, $pos, ($nl === false ? $len : $nl) - $pos);
        if (!preg_match('/^DELIMITER[ \t]+(\S+)/i', $line, $m)) {
            return -1;
        }
        $this->delimiter = $m[1];
        return $nl === false ? $len : $nl + 1;
    }

    /** SQL Server "GO [count] [-- comment]" line starting at $pos. Returns end position, -1 if none, -2 need more. */
    private function goLine(string $buf, int $pos, int $len, bool $final): int
    {
        $window = substr($buf, $pos, 64);
        if (preg_match('/^[ \t]*GO(?:[ \t]+(\d+))?[ \t]*(--|\r?\n|$)/i', $window, $m)) {
            $end = $pos + strlen($m[0]);
            if ($m[2] === '--') {
                $newline = strpos($buf, "\n", $end);
                $end = $newline === false ? $len : $newline + 1;
            } elseif ($m[2] === '' && $pos + strlen($window) < $len) {
                return -1; // window cut, line is longer than a GO line
            }
            if ($end >= $len && !$final && $buf[$len - 1] !== "\n") {
                return -2;
            }
            $this->repeats = $m[1] === '' ? 1 : (int) $m[1];
            if ($this->repeats > self::MAX_REPEATS) {
                throw ApiException::badRequest('GO ' . $m[1] . ': a batch can run at most ' . self::MAX_REPEATS . ' times.');
            }
            return $end;
        }
        if (!$final && $pos + strlen($window) >= $len && strlen($window) < 64
            && preg_match('/^[ \t]*(?:G(?:O(?:[ \t]+\d*)?[ \t]*[\r-]?)?)?$/i', $window)) {
            return -2;
        }
        return -1;
    }

    /** PostgreSQL E'…' strings allow backslash escapes. */
    private function isEscapeStringPrefix(string $buf, int $pos): bool
    {
        if ($pos < 1 || ($buf[$pos - 1] !== 'E' && $buf[$pos - 1] !== 'e')) {
            return false;
        }
        return $pos < 2 || !$this->isIdentChar($buf[$pos - 2]);
    }

    private function isIdentChar(string $c): bool
    {
        return ctype_alnum($c) || $c === '_' || $c === '$' || ord($c) >= 0x80;
    }

    /** Characters that may start something interesting in NORMAL state. */
    private function specials(): string
    {
        $s = "'\"-/" . $this->delimiter[0];
        if ($this->mysql) {
            $s .= '#`';
        } elseif ($this->sqlite) {
            $s .= '`[';
        } elseif ($this->sqlsrv) {
            $s .= "[\n";
        } elseif ($this->pgsql) {
            $s .= '$';
        }
        return $s;
    }
}
