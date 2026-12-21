<?php

declare(strict_types=1);

namespace Ldb\Sql;

/**
 * Tells SqlSplitter whether a ";" is inside the body of a routine definition / compound statement.
 * Fed with the tokens of one statement at a time.
 *
 * Once the leading keywords identify a routine — MySQL/MariaDB CREATE [OR REPLACE] [DEFINER=…]
 * [SQL SECURITY …] [AGGREGATE] PROCEDURE|FUNCTION|TRIGGER|EVENT and BEGIN NOT ATOMIC, PostgreSQL
 * CREATE [OR REPLACE] FUNCTION|PROCEDURE (BEGIN ATOMIC bodies), SQLite CREATE [TEMP] TRIGGER, SQL
 * Server CREATE|ALTER [OR ALTER] PROC|PROCEDURE|FUNCTION|TRIGGER — a block stack is kept: BEGIN (not
 * BEGIN WORK / TRAN / TRANSACTION …) and CASE open, MySQL IF/LOOP/WHILE/REPEAT/FOR in statement
 * position open and END IF/LOOP/WHILE/REPEAT/FOR/CASE close them, T-SQL END TRY/CATCH close BEGIN
 * TRY/CATCH, a bare END closes the innermost BEGIN or CASE. On SQL Server every statement tracks
 * BEGIN … END blocks (IF … BEGIN …; …; END).
 */
final class BlockTracker
{
    private const HEAD_FIRST = 0;
    private const HEAD_CREATE = 1;
    private const HEAD_DEFINER = 2;
    private const HEAD_SECURITY = 3;
    private const HEAD_BEGIN = 4;
    private const HEAD_ROUTINE = 5;
    private const HEAD_BLOCK = 6;
    private const HEAD_NONE = 7;

    /** Routine kinds per dialect (word after CREATE …). */
    private const KINDS = [
        'mysql' => ['PROCEDURE', 'FUNCTION', 'TRIGGER', 'EVENT'],
        'pgsql' => ['FUNCTION', 'PROCEDURE'],
        'sqlite' => ['TRIGGER'],
        'sqlsrv' => ['PROC', 'PROCEDURE', 'FUNCTION', 'TRIGGER'],
    ];
    /** Words that may stand between CREATE and the routine kind. */
    private const HEAD_SKIP = [
        'mysql' => ['OR', 'REPLACE', 'AGGREGATE'],
        'pgsql' => ['OR', 'REPLACE'],
        'sqlite' => ['TEMP', 'TEMPORARY'],
        'sqlsrv' => ['OR', 'ALTER'],
    ];
    /** Words after BEGIN that make it a transaction statement, not a block. */
    private const BEGIN_TX = [
        'mysql' => ['WORK'],
        'pgsql' => [],
        'sqlite' => ['TRANSACTION', 'DEFERRED', 'IMMEDIATE', 'EXCLUSIVE'],
        'sqlsrv' => ['TRAN', 'TRANSACTION', 'DISTRIBUTED', 'DIALOG', 'CONVERSATION'],
    ];
    /** Words after END that close a named construct ("END IF"); anything else makes it a bare END. */
    private const END_KINDS = [
        'mysql' => ['IF', 'LOOP', 'WHILE', 'REPEAT', 'FOR', 'CASE'],
        'pgsql' => [],
        'sqlite' => [],
        'sqlsrv' => ['TRY', 'CATCH'],
    ];
    /** MySQL tokens after which IF/LOOP/WHILE/REPEAT/FOR start a statement (open a block). */
    private const STATEMENT_POSITION = [';', 'BEGIN', 'THEN', 'ELSE', 'DO', 'LOOP', 'REPEAT', ':', 'ROW'];

    private string $dialect;
    private bool $mysql;
    private bool $pgsql;
    private bool $sqlsrv;

    private int $head = self::HEAD_FIRST;
    /** The current statement is a routine definition / compound statement. */
    private bool $routine = false;
    /** @var string[] open blocks: BEGIN, CASE, IF, LOOP, WHILE, REPEAT, FOR */
    private array $stack = [];
    /** '' | 'BEGIN' | 'END': keyword whose meaning depends on the next token. */
    private string $pending = '';
    /** Last significant token of the statement (upper-cased word, punctuation char, 'Q' for a quoted token). */
    private string $lastSig = '';

    /** @param string $dialect mysql | pgsql | sqlite | sqlsrv */
    public function __construct(string $dialect)
    {
        $this->dialect = $dialect;
        $this->mysql = $dialect === 'mysql';
        $this->pgsql = $dialect === 'pgsql';
        $this->sqlsrv = $dialect === 'sqlsrv';
    }

    /** Start of a new statement. */
    public function reset(): void
    {
        $this->head = self::HEAD_FIRST;
        $this->routine = false;
        $this->stack = [];
        $this->pending = '';
        $this->lastSig = '';
    }

    /**
     * Whether a statement (SqlLexer tokens, see TransactionPolicy) starts like a routine
     * definition or compound statement whose body may contain ";" — i.e. the splitter keeps it
     * whole when its blocks balance.
     * @param array<int,array{0:string,1:string}> $tokens
     */
    public static function isRoutineDefinition(array $tokens, string $dialect): bool
    {
        $state = self::HEAD_FIRST;
        foreach ($tokens as $tok) {
            $state = self::headStep($state, $tok[0] === 'w', $tok[0] === 'w' ? strtoupper($tok[1]) : $tok[1], strtolower($dialect));
            if ($state === self::HEAD_ROUTINE || $state === self::HEAD_BLOCK) {
                return true;
            }
            if ($state === self::HEAD_NONE) {
                return false;
            }
        }
        return false;
    }

    /** One step of the routine-head recognizer. */
    private static function headStep(int $state, bool $word, string $t, string $dialect): int
    {
        $kinds = self::KINDS[$dialect] ?? self::KINDS['mysql'];
        $mysql = !isset(self::KINDS[$dialect]) || $dialect === 'mysql';
        switch ($state) {
            case self::HEAD_FIRST:
                if ($word && ($t === 'CREATE' || ($t === 'ALTER' && $dialect === 'sqlsrv'))) {
                    return self::HEAD_CREATE;
                }
                return $word && $t === 'BEGIN' && $mysql ? self::HEAD_BEGIN : self::HEAD_NONE;
            case self::HEAD_BEGIN: // MariaDB BEGIN NOT ATOMIC … END
                return $word && $t === 'NOT' ? self::HEAD_BLOCK : self::HEAD_NONE;
            case self::HEAD_CREATE:
                if (!$word) {
                    return self::HEAD_NONE;
                }
                if (in_array($t, $kinds, true)) {
                    return self::HEAD_ROUTINE;
                }
                if ($mysql && $t === 'DEFINER') {
                    return self::HEAD_DEFINER;
                }
                if ($mysql && $t === 'SQL') {
                    return self::HEAD_SECURITY;
                }
                return in_array($t, self::HEAD_SKIP[$dialect] ?? self::HEAD_SKIP['mysql'], true) ? self::HEAD_CREATE : self::HEAD_NONE;
            case self::HEAD_DEFINER: // DEFINER = user@host | CURRENT_USER[()]: skip until the next clause
                if ($word && in_array($t, $kinds, true)) {
                    return self::HEAD_ROUTINE;
                }
                if ($word && $t === 'SQL') {
                    return self::HEAD_SECURITY;
                }
                return $word && $t === 'AGGREGATE' ? self::HEAD_CREATE : self::HEAD_DEFINER;
            case self::HEAD_SECURITY: // SQL SECURITY DEFINER|INVOKER
                if ($word && $t === 'SECURITY') {
                    return self::HEAD_SECURITY;
                }
                return $word && ($t === 'DEFINER' || $t === 'INVOKER') ? self::HEAD_CREATE : self::HEAD_NONE;
        }
        return self::HEAD_NONE;
    }

    /** Whether the current statement still needs its tokens looked at. */
    public function active(): bool
    {
        return $this->head !== self::HEAD_NONE || $this->routine
            || ($this->sqlsrv && ($this->stack !== [] || $this->pending !== ''));
    }

    /** Whether a block is open, i.e. a ";" does not end the statement. */
    public function inBlock(): bool
    {
        return $this->stack !== [];
    }

    /** SQL Server: the word BEGIN in a statement that is not active(); the next token decides. */
    public function begin(): void
    {
        $this->pending = 'BEGIN';
        $this->lastSig = 'BEGIN';
    }

    /**
     * Feed one token of the current statement (outside literals/comments).
     * $t: upper-cased word, punctuation character, or 'Q' for a quoted token.
     */
    public function token(bool $word, string $t): void
    {
        if ($this->pending !== '') {
            $p = $this->pending;
            $this->pending = '';
            if ($p === 'END') {
                if ($word && in_array($t, self::END_KINDS[$this->dialect] ?? [], true)) {
                    $this->closeNamed($t);
                    $this->lastSig = $t;
                    return;
                }
                if ($word && $t === 'CONVERSATION' && $this->sqlsrv) {
                    $this->lastSig = $t; // END CONVERSATION statement
                    return;
                }
                $this->closeBare();
            } else { // BEGIN
                $isBlock = $this->pgsql ? ($word && $t === 'ATOMIC')
                    : !($word ? in_array($t, self::BEGIN_TX[$this->dialect] ?? [], true) : $t === ';');
                if ($isBlock) {
                    $this->stack[] = 'BEGIN';
                    if ($word && ($t === 'TRY' || $t === 'CATCH' || $t === 'ATOMIC')) {
                        return; // lastSig stays BEGIN (statement position)
                    }
                } elseif ($word) {
                    $this->lastSig = $t; // BEGIN TRANSACTION …
                    return;
                }
            }
        }

        if ($this->head !== self::HEAD_NONE) {
            $h = self::headStep($this->head, $word, $t, $this->dialect);
            if ($h === self::HEAD_ROUTINE || $h === self::HEAD_BLOCK) {
                $this->routine = true;
                if ($h === self::HEAD_BLOCK) {
                    $this->stack[] = 'BEGIN';
                }
                $this->head = self::HEAD_NONE;
                $this->lastSig = $t;
                return;
            }
            $this->head = $h;
            if ($h !== self::HEAD_NONE || !$this->sqlsrv) {
                $this->lastSig = $t;
                return;
            }
            // SQL Server: an ordinary statement — still look for BEGIN … END blocks
        }

        $prev = $this->lastSig;
        $this->lastSig = $t;
        if (!$word || $prev === '.' || $prev === '@') {
            return; // punctuation, qualified name part, variable
        }
        if ($t === 'BEGIN' || $t === 'END') {
            $this->pending = $t;
        } elseif ($t === 'CASE') {
            if ($this->routine || $this->stack !== []) {
                $this->stack[] = 'CASE';
            }
        } elseif ($this->mysql && $this->routine && in_array($t, ['IF', 'LOOP', 'WHILE', 'REPEAT', 'FOR'], true)
            && in_array($prev, self::STATEMENT_POSITION, true)) {
            $this->stack[] = $t;
        }
    }

    /** "END IF" etc.: close the innermost matching construct (not past a BEGIN); END TRY/CATCH close a BEGIN. */
    private function closeNamed(string $kind): void
    {
        if ($kind === 'TRY' || $kind === 'CATCH') {
            $kind = 'BEGIN';
        }
        for ($i = count($this->stack) - 1; $i >= 0; $i--) {
            if ($this->stack[$i] === $kind) {
                array_splice($this->stack, $i);
                return;
            }
            if ($this->stack[$i] === 'BEGIN') {
                return; // unmatched: ignore
            }
        }
    }

    /** Bare END: close the innermost BEGIN or CASE (and anything unclosed above it). */
    private function closeBare(): void
    {
        for ($i = count($this->stack) - 1; $i >= 0; $i--) {
            if ($this->stack[$i] === 'BEGIN' || $this->stack[$i] === 'CASE') {
                array_splice($this->stack, $i);
                return;
            }
        }
    }
}
