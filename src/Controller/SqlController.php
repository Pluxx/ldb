<?php

declare(strict_types=1);

namespace Ldb\Controller;

use Ldb\Db\AbstractPdoDriver;
use Ldb\Db\DriverInterface;
use Ldb\Http\ApiException;
use Ldb\Sql\CancellableRun;
use Ldb\Sql\ReadOnlyGuard;
use Ldb\Sql\ScriptRunner;
use Ldb\Sql\SqlFormatter;
use Ldb\Sql\SqlSplitter;
use Ldb\Sql\TransactionPolicy;

final class SqlController extends AbstractController
{
    private const MAX_LIMIT = 100000;

    /**
     * Run a script. Optional `run_id` makes it cancellable via sql.cancel; `tx` = none (auto-commit,
     * default) | atomic (COMMIT only if every statement succeeds, else ROLLBACK; stops on the
     * first error) | dryrun (always ROLLBACK). One request = one connection, so a transaction
     * never spans requests.
     * @return array{results:array<int,array<string,mixed>>,tx:string,rolled_back:bool,cancelled:bool,warnings:string[]}
     */
    public function execute(): array
    {
        $db = $this->db();
        $sql = (string) $this->request->param('sql', '');
        if (trim($sql) === '') {
            throw ApiException::badRequest('Missing parameter: sql');
        }
        $limit = min(self::MAX_LIMIT, max(1, $this->request->int('limit', 1000)));
        $stopOnError = $this->request->bool('stop_on_error', true);
        $tx = $this->txMode();
        $runId = $this->runId();
        @set_time_limit(0);

        $statements = (new SqlSplitter($db::id()))->split($sql);
        $readOnly = $this->isReadOnly();
        if ($readOnly) {
            // Reject the whole batch up front: nothing runs when any statement is not read-only.
            $guard = new ReadOnlyGuard($db::id());
            foreach ($statements as $statement) {
                $guard->assertReadOnly($statement);
            }
        }
        $run = $this->startRun($db, $runId);
        $runner = new ScriptRunner($db, function () use ($run): bool {
            return $this->runCancelled($run);
        });
        try {
            return $runner->run($statements, [
                'limit' => $limit,
                'stop_on_error' => $stopOnError,
                'tx' => $tx,
                'read_only' => $readOnly,
                'on_result' => function (array $result, string $statement) use ($db): array {
                    if (!empty($result['is_result_set']) && $result['editable'] === null) {
                        $result['editable'] = $this->detectEditable($db, $statement, $result['columns'] ?? []);
                    }
                    if ($result['editable'] !== null) {
                        $result['editable'] = $this->withLocation($db, $result['editable']);
                    }
                    return $result;
                },
            ]);
        } finally {
            $this->endRun($run);
        }
    }

    /** @return array<string,mixed> QueryResult */
    public function explain(): array
    {
        $db = $this->db();
        $this->requireCapability($db, 'explain');
        $sql = trim($this->request->string('sql'));
        $runId = $this->runId();
        $statements = (new SqlSplitter($db::id()))->split($sql);
        if (count($statements) !== 1) {
            throw ApiException::badRequest('Explain needs exactly one statement');
        }
        $sql = $statements[0];
        if ($this->isReadOnly()) {
            (new ReadOnlyGuard($db::id()))->assertReadOnly($sql);
            $db->setReadOnly(true);
        }
        $run = $this->startRun($db, $runId);
        $start = microtime(true);
        try {
            $result = CancellableRun::run($db, static fn(): array => $db->explain($sql), fn(): bool => $this->runCancelled($run));
        } catch (\PDOException $e) {
            throw ApiException::dbError($e->getMessage(), $sql, $e);
        } finally {
            $this->endRun($run);
        }
        $result['sql'] = $sql;
        $result['time_ms'] = self::elapsedMs($start);
        return $result;
    }

    /**
     * Cancel a running sql.execute/sql.explain of THIS session (registry entries are keyed by
     * session id + run id). Opens a second connection with the same stored credentials and
     * interrupts the backend (DriverInterface::cancelBackend). Allowed on read-only connections:
     * it only stops the user's own query.
     * @return array{cancelled:bool,found:bool}
     */
    public function cancel(): array
    {
        $runId = $this->runId();
        if ($runId === null) {
            throw ApiException::badRequest('Missing parameter: run_id');
        }
        $conn = $this->connId();
        $params = $this->session->connectionParams($conn);
        if ($params === null) {
            throw ApiException::authRequired('Unknown or expired connection');
        }
        $registry = $this->runRegistry();
        $sid = $this->session->id();
        $entry = $registry->lookup($sid, $runId);
        if ($entry === null || $entry['conn'] !== $conn || $entry['driver'] !== (string) ($params['driver'] ?? '')) {
            return ['cancelled' => false, 'found' => false]; // not started yet, finished, or not ours
        }
        $db = $this->factory->connect($params);
        // Flag first, so the running request reports the resulting error as a cancel. A run that has ended
        // meanwhile must not be stopped: its backend may belong to somebody else by now.
        if (!$registry->markCancelled($sid, $runId)) {
            return ['cancelled' => false, 'found' => false];
        }
        return ['cancelled' => $db->cancelBackend($entry['backend']), 'found' => true];
    }

    private function txMode(): string
    {
        $tx = $this->request->optString('tx') ?? TransactionPolicy::NONE;
        if (!TransactionPolicy::isMode($tx)) {
            throw ApiException::badRequest('Invalid parameter: tx (none, atomic or dryrun)');
        }
        return $tx;
    }

    /** @return array{sql:string} */
    public function format(): array
    {
        $sql = (string) $this->request->param('sql', '');
        return ['sql' => (new SqlFormatter($this->request->optString('driver') ?? 'mysql'))->format($sql)];
    }

    /** @return array{tables:object,relations:array,functions:array,keywords:array} */
    public function completions(): array
    {
        $db = $this->dbWithDatabase();
        $tables = $this->bulkColumns($db);
        $relations = [];
        if ($tables !== null) {
            $relations = $this->bulkRelations($db);
        } else {
            $tables = [];
            foreach (array_slice($db->listTables(), 0, 500) as $t) {
                $name = (string) $t['name'];
                try {
                    $info = $db->tableInfo($name);
                    $tables[$name] = array_map(static fn(array $c): string => (string) $c['name'], $info['columns'] ?? []);
                    foreach ($info['foreign_keys'] ?? [] as $fk) {
                        $relations[] = [
                            'table' => $name,
                            'columns' => $fk['columns'],
                            'ref_table' => $fk['ref_table'],
                            'ref_columns' => $fk['ref_columns'],
                        ];
                    }
                } catch (\Throwable $e) {
                    $tables[$name] = [];
                }
            }
        }

        $words = $db->completionWords();
        if (isset($words['keywords']) || isset($words['functions'])) {
            $keywords = array_values((array) ($words['keywords'] ?? []));
            $functions = array_values((array) ($words['functions'] ?? []));
        } else {
            $keywords = array_values($words);
            $functions = [];
        }
        return ['tables' => (object) $tables, 'relations' => $relations, 'functions' => $functions, 'keywords' => $keywords];
    }

    /**
     * One information_schema query for all columns where the engine supports it cheaply.
     * @return array<string,string[]>|null null → caller falls back to per-table introspection
     */
    private function bulkColumns(DriverInterface $db): ?array
    {
        switch ($db::id()) {
            case 'mysql':
                $sql = 'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS'
                    . ' WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION';
                $params = [$db->currentDatabase()];
                break;
            case 'pgsql':
                $sql = 'SELECT table_name, column_name FROM information_schema.columns'
                    . ' WHERE table_schema = ? ORDER BY table_name, ordinal_position';
                $params = [$db->currentSchema() ?? 'public'];
                break;
            case 'sqlsrv':
                $sql = 'SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS'
                    . ' WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION';
                $params = [$db->currentSchema() ?? 'dbo'];
                break;
            default:
                return null;
        }
        if (in_array(null, $params, true)) {
            return null;
        }
        try {
            $stmt = $db->pdo()->prepare($sql);
            $stmt->execute($params);
            $tables = [];
            while (($row = $stmt->fetch(\PDO::FETCH_NUM)) !== false) {
                $tables[(string) $row[0]][] = (string) $row[1];
            }
            return $tables;
        } catch (\PDOException $e) {
            return null;
        }
    }

    /**
     * Foreign keys between tables of the current database / schema (suggested join conditions).
     * @return list<array{table:string,columns:string[],ref_table:string,ref_columns:string[]}>
     */
    private function bulkRelations(DriverInterface $db): array
    {
        switch ($db::id()) {
            case 'mysql':
                $sql = 'SELECT CONSTRAINT_NAME, TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME'
                    . ' FROM information_schema.KEY_COLUMN_USAGE'
                    . ' WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_SCHEMA = TABLE_SCHEMA'
                    . ' ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION';
                $params = [$db->currentDatabase()];
                break;
            case 'pgsql':
                $sql = 'SELECT con.oid, c.relname, a.attname, rc.relname, ra.attname FROM pg_constraint con'
                    . ' JOIN pg_class c ON c.oid = con.conrelid JOIN pg_class rc ON rc.oid = con.confrelid'
                    . ' JOIN pg_namespace n ON n.oid = c.relnamespace AND n.oid = rc.relnamespace'
                    . ' CROSS JOIN LATERAL unnest(con.conkey, con.confkey) WITH ORDINALITY AS k(col, ref_col, ord)'
                    . ' JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = k.col'
                    . ' JOIN pg_attribute ra ON ra.attrelid = rc.oid AND ra.attnum = k.ref_col'
                    . " WHERE con.contype = 'f' AND n.nspname = ? ORDER BY c.relname, con.conname, k.ord";
                $params = [$db->currentSchema() ?? 'public'];
                break;
            case 'sqlsrv':
                $sql = 'SELECT fk.object_id, t.name, c.name, rt.name, rc.name FROM sys.foreign_keys fk'
                    . ' JOIN sys.tables t ON t.object_id = fk.parent_object_id'
                    . ' JOIN sys.tables rt ON rt.object_id = fk.referenced_object_id AND rt.schema_id = t.schema_id'
                    . ' JOIN sys.foreign_key_columns k ON k.constraint_object_id = fk.object_id'
                    . ' JOIN sys.columns c ON c.object_id = t.object_id AND c.column_id = k.parent_column_id'
                    . ' JOIN sys.columns rc ON rc.object_id = rt.object_id AND rc.column_id = k.referenced_column_id'
                    . ' WHERE SCHEMA_NAME(t.schema_id) = ? ORDER BY t.name, fk.name, k.constraint_column_id';
                $params = [$db->currentSchema() ?? 'dbo'];
                break;
            default:
                return [];
        }
        try {
            $stmt = $db->pdo()->prepare($sql);
            $stmt->execute($params);
            $relations = [];
            while (($row = $stmt->fetch(\PDO::FETCH_NUM)) !== false) {
                [$id, $table, $column, $refTable, $refColumn] = array_map('strval', $row);
                $key = $table . "\0" . $id;
                $relations[$key] ??= ['table' => $table, 'columns' => [], 'ref_table' => $refTable, 'ref_columns' => []];
                $relations[$key]['columns'][] = $column;
                $relations[$key]['ref_columns'][] = $refColumn;
            }
            return array_values($relations);
        } catch (\PDOException $e) {
            return []; // the other suggestions work without them
        }
    }

    /**
     * Adds where the table is: the grid has to write there, whatever database the user selects later.
     * @param array{table:string,primary_key:string[]} $editable
     * @return array{table:string,primary_key:string[],database:?string,schema:?string}|null null: not certain
     */
    private function withLocation(DriverInterface $db, array $editable): ?array
    {
        try {
            if (!$db instanceof AbstractPdoDriver || !$db->readsCurrentTable($editable['table'])) {
                return null;
            }
        } catch (\PDOException $e) {
            return null;
        }
        return $editable + ['database' => $db->currentDatabase(), 'schema' => $db->currentSchema()];
    }

    /**
     * Decide whether a result set can be edited inline: a plain single-table SELECT of
     * `*` or bare column names that includes the table's full primary key.
     * @param array<int,array<string,mixed>> $columns result columns
     * @return array{table:string,primary_key:string[]}|null
     */
    private function detectEditable(DriverInterface $db, string $sql, array $columns): ?array
    {
        if ($db->currentDatabase() === null && $db::id() !== 'sqlite') {
            return null;
        }
        $sql = self::stripComments($sql);
        $ident = '(?:`[^`]+`|"[^"]+"|\[[^\]]+\]|[A-Za-z_\x80-\xFF][A-Za-z0-9_$\x80-\xFF]*)';
        $re = '/^\s*SELECT\s+(?<cols>\*|' . $ident . '(?:\s*,\s*' . $ident . ')*)\s+FROM\s+(?<table>' . $ident . ')'
            . '(?:\s+(?:AS\s+)?(?!WHERE\b|ORDER\b|LIMIT\b|OFFSET\b|FETCH\b)' . $ident . ')?'
            . '(?<rest>\s+(?:WHERE|ORDER\s+BY|LIMIT|OFFSET|FETCH)\b.*)?\s*;?\s*$/is';
        if (!preg_match($re, $sql, $m)) {
            return null;
        }
        $rest = $m['rest'] ?? '';
        if (preg_match('/\b(?:JOIN|GROUP\s+BY|HAVING|UNION|INTERSECT|EXCEPT|DISTINCT|INTO|FOR\s+UPDATE)\b|\(\s*SELECT\b/i', $rest)) {
            return null;
        }
        $table = self::unquote($m['table']);
        try {
            $info = $db->tableInfo($table);
        } catch (\Throwable $e) {
            return null;
        }
        if (($info['type'] ?? 'table') !== 'table') {
            return null;
        }
        $pk = [];
        foreach ($info['columns'] ?? [] as $c) {
            if (!empty($c['primary'])) {
                $pk[] = (string) $c['name'];
            }
        }
        if ($pk === []) {
            return null;
        }
        $resultNames = array_map(static fn(array $c): string => (string) ($c['name'] ?? ''), $columns);
        if (count($resultNames) !== count(array_unique($resultNames)) || array_diff($pk, $resultNames) !== []) {
            return null;
        }
        $tableColumns = array_map(static fn(array $c): string => (string) $c['name'], $info['columns']);
        if (array_diff($resultNames, $tableColumns) !== []) {
            return null;
        }
        return ['table' => (string) ($info['name'] ?? $table), 'primary_key' => $pk];
    }

    private static function unquote(string $ident): string
    {
        $first = $ident[0];
        if ($first === '`' || $first === '"' || $first === '[') {
            return substr($ident, 1, -1);
        }
        return $ident;
    }

    /** Remove comments outside of string literals (for the editability heuristic only). */
    private static function stripComments(string $sql): string
    {
        return (string) preg_replace_callback(
            "/('(?:[^'\\\\]|\\\\.|'')*'|\"(?:[^\"]|\"\")*\")|--[^\\n]*|#[^\\n]*|\\/\\*.*?\\*\\//s",
            static fn(array $m): string => isset($m[1]) && $m[1] !== '' ? $m[1] : ' ',
            $sql,
        );
    }
}
