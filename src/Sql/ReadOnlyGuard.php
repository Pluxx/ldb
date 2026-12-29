<?php

declare(strict_types=1);

namespace Ldb\Sql;

use Ldb\Http\ApiException;

/**
 * Statement filter for read-only connections (SQL editor / EXPLAIN).
 *
 * Allows only statements whose first keyword is SELECT, WITH, SHOW, EXPLAIN, DESCRIBE/DESC,
 * VALUES or TABLE (plus USE on MySQL) and rejects any statement that contains a data-modifying
 * or session-changing keyword outside of string literals, quoted identifiers and comments
 * (INSERT/UPDATE/DELETE/…/SET/…), SELECT … INTO, locking reads (FOR UPDATE/SHARE, LOCK IN
 * SHARE MODE), EXPLAIN ANALYZE (executes the statement) and a short list of functions with
 * side effects.
 *
 * Lexing ambiguity is resolved conservatively: the input is scanned under every plausible
 * interpretation for the dialect (backslash escapes on/off — server sql_mode or
 * standard_conforming_strings are not known here —, MySQL "--" with/without the mandatory
 * blank, nested/flat block comments) and rejected when ANY interpretation finds a violation.
 * Because the server's real interpretation is among them, hiding a keyword inside what only
 * looks like a string or comment does not work.
 *
 * This is a guard-rail, not a sandbox: the driver additionally switches the session to
 * read-only where the engine supports it (DriverInterface::setReadOnly). The real security
 * boundary is a database account with SELECT privileges only.
 */
final class ReadOnlyGuard
{
    /** Allowed first keywords of a statement. */
    private const ALLOWED_FIRST = ['SELECT', 'WITH', 'SHOW', 'EXPLAIN', 'DESCRIBE', 'DESC', 'VALUES', 'TABLE'];

    /**
     * Keywords that are never allowed anywhere in a read-only statement (outside literals). Statements
     * that cannot be part of another one (COMMENT, START, REFRESH …) are missing, as columns have such
     * names: as first keyword ALLOWED_FIRST refuses them, and only T-SQL needs no ";" in front.
     */
    private const BLOCKED = [
        'INSERT', 'UPDATE', 'DELETE', 'MERGE', 'REPLACE', 'UPSERT', 'CREATE', 'ALTER', 'DROP', 'TRUNCATE',
        'GRANT', 'REVOKE', 'CALL', 'EXEC', 'EXECUTE', 'DO', 'LOCK', 'UNLOCK', 'LOAD', 'OUTFILE', 'DUMPFILE', 'INTO',
        'SET', 'PRAGMA', 'KILL', 'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'XA',
        // SQL Server locking hints / dynamic SQL
        'UPDLOCK', 'XLOCK', 'TABLOCKX', 'HOLDLOCK', 'WAITFOR', 'BACKUP', 'RESTORE', 'DBCC', 'BULK', 'DENY',
        'SETUSER', 'REVERT',
    ];

    /**
     * T-SQL statements. SQL Server needs no ";" in front of them and accepts them right after "1.",
     * so they are refused everywhere. All are reserved words: no unquoted name is lost.
     */
    private const BLOCKED_SQLSRV = [
        'INSERT', 'UPDATE', 'DELETE', 'MERGE', 'CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'GRANT', 'REVOKE', 'DENY',
        'EXEC', 'EXECUTE', 'SET', 'INTO', 'BACKUP', 'RESTORE', 'DBCC', 'BULK', 'KILL', 'SHUTDOWN', 'CHECKPOINT',
        'BEGIN', 'COMMIT', 'ROLLBACK', 'SETUSER', 'REVERT', 'WAITFOR', 'DEALLOCATE', 'WRITETEXT', 'UPDATETEXT',
        'RECONFIGURE', 'RAISERROR', 'ADD', 'OPEN', 'CLOSE', 'SAVE', 'DECLARE', 'PRINT', 'USE', 'IF', 'WHILE',
        'GOTO', 'RETURN',
    ];

    /**
     * Keywords that double as ordinary functions when directly followed by "(" — e.g. MySQL
     * REPLACE(str,a,b), INSERT(str,pos,len,new), TRUNCATE(x,d). None of them can start a
     * statement with a "(" right after it.
     */
    private const FUNCTION_LIKE = ['REPLACE', 'INSERT', 'TRUNCATE'];

    /** Functions with side effects (only when called, i.e. followed by "("). Best effort. */
    private const BLOCKED_FUNCTIONS = [
        // PostgreSQL
        'SET_CONFIG', 'NEXTVAL', 'SETVAL', 'PG_TERMINATE_BACKEND', 'PG_CANCEL_BACKEND', 'PG_RELOAD_CONF',
        'PG_ROTATE_LOGFILE', 'PG_SWITCH_WAL', 'PG_CREATE_RESTORE_POINT', 'PG_PROMOTE', 'PG_STAT_RESET',
        'PG_ADVISORY_LOCK', 'PG_ADVISORY_XACT_LOCK', 'PG_ADVISORY_LOCK_SHARED', 'PG_TRY_ADVISORY_LOCK',
        'PG_ADVISORY_XACT_LOCK_SHARED', 'PG_TRY_ADVISORY_LOCK_SHARED', 'PG_TRY_ADVISORY_XACT_LOCK',
        'PG_TRY_ADVISORY_XACT_LOCK_SHARED',
        'PG_FILE_WRITE', 'PG_READ_FILE', 'PG_READ_BINARY_FILE', 'PG_LS_DIR', 'LO_IMPORT', 'LO_EXPORT',
        'LO_UNLINK', 'LO_CREATE', 'LO_CREAT', 'LO_FROM_BYTEA', 'LO_PUT', 'LO_TRUNCATE', 'DBLINK',
        'DBLINK_EXEC', 'DBLINK_CONNECT', 'DBLINK_CONNECT_U', 'DBLINK_OPEN', 'DBLINK_SEND_QUERY', 'QUERY_TO_XML', 'QUERY_TO_XMLSCHEMA',
        'QUERY_TO_XML_AND_XMLSCHEMA', 'PG_LOGICAL_EMIT_MESSAGE', 'PG_SLEEP', 'PG_SLEEP_FOR', 'PG_SLEEP_UNTIL',
        // MySQL / MariaDB
        'SLEEP', 'BENCHMARK', 'GET_LOCK', 'RELEASE_LOCK', 'RELEASE_ALL_LOCKS', 'LOAD_FILE', 'SYS_EXEC',
        'SYS_EVAL', 'MASTER_POS_WAIT', 'SOURCE_POS_WAIT',
        'WAIT_FOR_EXECUTED_GTID_SET', 'WAIT_UNTIL_SQL_THREAD_AFTER_GTIDS', 'MASTER_GTID_WAIT',
        // SQL Server
        'OPENQUERY', 'OPENROWSET', 'OPENDATASOURCE',
    ];

    /**
     * PostgreSQL functions for administrators that also work in a read-only transaction: replication
     * slots and origins, backups, WAL replay, statistics, notifications.
     */
    private const BLOCKED_FUNCTION_PATTERN = '/^(BINARY_UPGRADE_\w+|BRIN_(DE)?SUMMARIZE_\w+|GIN_CLEAN_PENDING_LIST'
        . '|LOWRITE|LO_TRUNCATE64|PG_NOTIFY|PG_EXPORT_SNAPSHOT|PG_LOG_\w+|PG_IMPORT_SYSTEM_COLLATIONS|PG_NEXTOID'
        . '|PG_BACKUP_(START|STOP)|PG_(START|STOP)_BACKUP|PG_SWITCH_XLOG|PG_WAL_REPLAY_(PAUSE|RESUME)|PG_SYNC_REPLICATION_SLOTS'
        . '|PG_(CREATE|COPY|DROP)_\w*REPLICATION_SLOT|PG_REPLICATION_SLOT_ADVANCE|PG_LOGICAL_SLOT_GET_\w+'
        . '|PG_REPLICATION_ORIGIN_(ADVANCE|CREATE|DROP|SESSION_SETUP|SESSION_RESET|XACT_SETUP|XACT_RESET)'
        . '|PG_STAT_RESET_\w+|PG_STAT_STATEMENTS_RESET|PG_ADVISORY_UNLOCK\w*)$/D';

    private string $dialect;
    private SqlLexer $lexer;

    public function __construct(string $dialect = 'mysql')
    {
        $this->dialect = $dialect;
        $this->lexer = new SqlLexer($dialect);
    }

    /**
     * Throws ApiException (code read_only, HTTP 403) when $sql is not allowed.
     * @throws ApiException
     */
    public function assertReadOnly(string $sql): void
    {
        $reason = $this->violation($sql);
        if ($reason !== null) {
            throw new ApiException('Read-only connection: ' . $reason, 'read_only', 403);
        }
    }

    /** True when every statement in $sql is allowed. */
    public function isAllowed(string $sql): bool
    {
        return $this->violation($sql) === null;
    }

    /** Human readable reason why $sql is rejected, or null when it is allowed. */
    public function violation(string $sql): ?string
    {
        foreach ($this->lexer->tokenizeAll($sql) as $tokens) {
            $reason = $this->checkTokens($tokens);
            if ($reason !== null) {
                return $reason;
            }
        }
        return null;
    }

    /**
     * @param array<int,array{0:string,1:string}> $tokens
     */
    private function checkTokens(array $tokens): ?string
    {
        // Split into statements at ";" and check each one.
        $stmt = [];
        foreach ($tokens as $tok) {
            if ($tok[0] === 'p' && $tok[1] === ';') {
                $reason = $this->checkStatement($stmt);
                if ($reason !== null) {
                    return $reason;
                }
                $stmt = [];
                continue;
            }
            $stmt[] = $tok;
        }
        return $this->checkStatement($stmt);
    }

    /**
     * @param array<int,array{0:string,1:string}> $tokens one statement
     */
    private function checkStatement(array $tokens): ?string
    {
        // Leading parentheses: "(SELECT 1) UNION (SELECT 2)"
        $start = 0;
        $count = count($tokens);
        while ($start < $count && $tokens[$start][0] === 'p' && $tokens[$start][1] === '(') {
            $start++;
        }
        if ($start >= $count) {
            return $count === 0 ? null : 'empty or unsupported statement';
        }
        $first = $tokens[$start];
        if ($first[0] !== 'w') {
            return 'only SELECT, WITH, SHOW, EXPLAIN, DESCRIBE, VALUES and TABLE statements are allowed';
        }
        $kw = $first[1];
        if ($kw === 'USE' && $this->dialect === 'mysql') {
            // Switching the default database is harmless: "USE db" only.
            return $count - $start <= 2 ? null : 'unexpected tokens after USE';
        }
        if (!in_array($kw, self::ALLOWED_FIRST, true)) {
            return $kw . ' statements are not allowed';
        }

        for ($k = $start; $k < $count; $k++) {
            [$type, $word] = $tokens[$k];
            if ($type === 'u') {
                return 'U&"…" identifiers are not allowed'; // U&"\0073et_config"(…) is set_config(…)
            }
            if ($type !== 'w' && $type !== 'q') {
                continue;
            }
            $prev = $tokens[$k - 1] ?? null;
            $next = $tokens[$k + 1] ?? null;
            $isCall = $next !== null && $next[0] === 'p' && $next[1] === '(';
            // Checked before the qualified-name exemption: pg_catalog.set_config(…), "nextval"(…)
            if ($isCall && (in_array($word, self::BLOCKED_FUNCTIONS, true) || preg_match(self::BLOCKED_FUNCTION_PATTERN, $word) === 1)) {
                return 'function ' . strtolower($word) . '() is not allowed';
            }
            if ($type === 'q') {
                continue;
            }
            if ($this->dialect === 'sqlsrv' && in_array($word, self::BLOCKED_SQLSRV, true)) {
                return $word . ' is not allowed';
            }
            if ($prev !== null && $prev[0] === 'p' && $prev[1] === '.') {
                continue; // qualified name part: t.delete, x.update
            }
            if (($word === 'ANALYZE' || $word === 'ANALYSE') && $kw === 'EXPLAIN') {
                return 'EXPLAIN ANALYZE executes the statement';
            }
            if ($word === 'FOR' && $next !== null && $next[0] === 'w'
                && in_array($next[1], ['UPDATE', 'SHARE', 'NO', 'KEY'], true)) {
                return 'locking reads (FOR UPDATE / FOR SHARE) are not allowed';
            }
            if ($word === 'END' && $next === ['w', 'CONVERSATION'] && $this->dialect === 'sqlsrv') {
                return 'END CONVERSATION is not allowed'; // needs no ";" in front either
            }
            if ($word === 'NEXT' && $next !== null && $next === ['w', 'VALUE'] && ($tokens[$k + 2] ?? null) === ['w', 'FOR']) {
                return 'NEXT VALUE FOR changes the sequence';
            }
            if (!in_array($word, self::BLOCKED, true)) {
                continue;
            }
            if ($isCall && in_array($word, self::FUNCTION_LIKE, true)) {
                continue;
            }
            if ($word === 'SET' && $this->dialect === 'mysql' && $prev !== null && $prev[0] === 'w' && ($prev[1] === 'CHARACTER' || $prev[1] === 'CHAR')) {
                continue; // CHARACTER SET utf8mb4 (CAST/CONVERT, SHOW CHARACTER SET)
            }
            if ($word === 'CREATE' && $kw === 'SHOW' && $k === $start + 1) {
                continue; // SHOW CREATE TABLE …
            }
            if ($word === 'INTO') {
                return 'SELECT … INTO is not allowed';
            }
            return $word . ' is not allowed';
        }
        return null;
    }
}
