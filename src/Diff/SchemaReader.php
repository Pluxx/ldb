<?php

declare(strict_types=1);

namespace Ldb\Diff;

use Ldb\Db\DriverInterface;
use Ldb\Db\MySqlCatalog;
use Ldb\Db\MySqlDriver;
use Ldb\Db\SqliteCreateTableParser;
use Ldb\Http\ApiException;
use PDO;

/**
 * Reads a SchemaSnapshot of the driver's currently selected database/schema through the
 * DriverInterface (listTables/tableInfo/createStatement/list*), plus a few catalog queries the
 * interface has no method for (CHECK constraints, PostgreSQL index definitions). All values are
 * bound; nothing is modified.
 */
final class SchemaReader
{
    private DriverInterface $db;

    public function __construct(DriverInterface $db)
    {
        $this->db = $db;
    }

    /**
     * @param array{tables?:bool,views?:bool,routines?:bool,triggers?:bool,events?:bool} $include
     */
    public function read(array $include = []): SchemaSnapshot
    {
        $inc = $include + ['tables' => true, 'views' => true, 'routines' => true, 'triggers' => true, 'events' => true];
        $db = $this->db;
        $driver = $db::id();
        $caps = $db->capabilities();
        $schema = !empty($caps['schemas']) ? ($db->currentSchema() ?? ($driver === 'pgsql' ? 'public' : null)) : null;
        $data = [
            'driver' => $driver,
            'database' => $db->currentDatabase(),
            'schema' => $schema,
            'tables' => [],
            'views' => [],
            'routines' => [],
            'triggers' => [],
            'events' => [],
            'uncompared' => [],
        ];

        $tables = [];
        foreach ($db->listTables() as $t) {
            $name = (string) $t['name'];
            if (($t['type'] ?? 'table') === 'view') {
                if ($inc['views']) {
                    $data['views'][$name] = ['name' => $name, 'ddl' => $this->ddl($name, 'view')];
                }
            } elseif ($inc['tables'] && ($t['engine'] ?? null) !== 'foreign table') {
                $tables[] = $name;
            }
        }
        if ($driver === 'sqlite') {
            $tables = $this->withoutVirtualTables($tables, $data['uncompared']);
        }
        if ($tables) {
            $data['tables'] = $this->tables($tables);
        }
        if ($inc['tables']) {
            $this->addUncompared($data);
        }
        if ($inc['routines'] && !empty($caps['routines'])) {
            $data['routines'] = $this->routines();
        }
        if ($inc['triggers'] && !empty($caps['triggers'])) {
            foreach ($this->optional(fn() => $db->listTriggers()) as $tr) {
                $ddl = $driver === 'pgsql' ? (string) $tr['statement'] : $this->ddl((string) $tr['name'], 'trigger');
                $data['triggers'][$tr['table'] . '.' . $tr['name']] = ['name' => $tr['name'], 'table' => $tr['table'], 'ddl' => $ddl, 'event' => trim(($tr['timing'] ?? '') . ' ' . ($tr['event'] ?? ''))];
            }
        }
        if ($inc['events'] && !empty($caps['events'])) {
            foreach ($this->optional(fn() => $db->listEvents()) as $e) {
                $data['events'][$e['name']] = ['name' => $e['name'], 'ddl' => $this->ddl((string) $e['name'], 'event')];
            }
        }
        return new SchemaSnapshot($data);
    }

    /**
     * @param string[] $names
     * @return array<string,array<string,mixed>>
     */
    private function tables(array $names): array
    {
        $checks = $this->checks();
        $partitioning = $this->db instanceof MySqlDriver ? $this->mysqlPartitioning() : [];
        $indexDdl = $this->db::id() === 'pgsql' ? $this->pgIndexDefs() : [];
        $exclusions = $this->db::id() === 'pgsql' ? $this->pgExclusionConstraints() : [];
        $definitions = $this->db::id() === 'sqlite' ? $this->sqliteTableDefs() : [];
        $out = [];
        foreach ($names as $name) {
            $info = $this->db->tableInfo($name);
            $parsed = isset($definitions[$name]) ? SqliteCreateTableParser::parse($definitions[$name]) : null;
            $indexes = [];
            foreach ($info['indexes'] ?? [] as $ix) {
                if (!isset($exclusions[$ix['name']])) {
                    $indexes[] = $this->index($ix, $indexDdl[$name] ?? []);
                }
            }
            $out[$name] = [
                'name' => $name,
                'columns' => $info['columns'] ?? [],
                'indexes' => $indexes,
                'foreign_keys' => $info['foreign_keys'] ?? [],
                'checks' => $parsed === null ? $checks[$name] ?? [] : self::sqliteChecks($parsed),
                'options' => ['partitioning' => $partitioning[$name] ?? null] + ($info['options'] ?? []),
                'ddl' => $definitions[$name] ?? null,
                'uncompared' => $parsed === null ? [] : self::sqliteUncompared($parsed),
            ];
        }
        return $out;
    }

    /**
     * TableInfo index with the raw DDL of indexes the columns alone do not describe.
     * @param array<string,string> $pgDdl index name => CREATE INDEX … (PostgreSQL)
     */
    private function index(array $ix, array $pgDdl): array
    {
        $driver = $this->db::id();
        if ($driver === 'pgsql') {
            $ix['ddl'] = $pgDdl[$ix['name']] ?? null;
        } elseif ($driver === 'sqlite') {
            $complex = !empty($ix['partial']) || in_array('(expression)', (array) $ix['columns'], true)
                || preg_match('/\b(DESC|COLLATE)\b/i', (string) ($ix['sql'] ?? ''));
            $ix['ddl'] = $complex && ($ix['origin'] ?? 'c') === 'c' ? ($ix['sql'] ?? null) : null;
            $ix['auto_name'] = ($ix['origin'] ?? 'c') !== 'c';
            $ix['create'] = $ix['sql'] ?? null;
        }
        unset($ix['sql'], $ix['origin'], $ix['partial']);
        return $ix;
    }

    /** @return array<string,array<string,mixed>> TYPE:name (PostgreSQL: TYPE:signature) => routine */
    private function routines(): array
    {
        $out = [];
        foreach ($this->optional(fn() => $this->db->listRoutines()) as $r) {
            $type = strtoupper((string) ($r['type'] ?? 'FUNCTION'));
            if ($this->db::id() === 'pgsql') {
                $sig = (string) ($r['signature'] ?? $r['name'] . '(' . ($r['arguments'] ?? '') . ')');
                $out[$type . ':' . $sig] = [
                    'name' => $r['name'], 'type' => $type, 'arguments' => (string) ($r['arguments'] ?? ''),
                    'ddl' => $this->ddl($sig, 'routine'),
                ];
            } else {
                $out[$type . ':' . $r['name']] = [
                    'name' => $r['name'], 'type' => $type, 'ddl' => $this->ddl((string) $r['name'], strtolower($type)),
                ];
            }
        }
        return $out;
    }

    /** @return array<string,string> table => CREATE TABLE … (SQLite) */
    private function sqliteTableDefs(): array
    {
        $rows = $this->fetch("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND sql IS NOT NULL", []);
        return array_column($rows, 'sql', 'name');
    }

    /**
     * Virtual tables and the tables behind them only exist together with their module: not compared.
     * @param string[] $names
     * @param string[] $uncompared
     * @return string[]
     */
    private function withoutVirtualTables(array $names, array &$uncompared): array
    {
        $virtual = preg_grep('/^\s*CREATE\s+VIRTUAL\b/i', $this->sqliteTableDefs());
        if ($virtual === []) {
            return $names;
        }
        array_push($uncompared, ...array_values($virtual));
        $hidden = array_map('strval', array_keys($virtual));
        if (version_compare($this->db->serverVersion(), '3.37', '>=')) {
            $hidden = array_merge($hidden, array_column($this->fetch("SELECT name FROM pragma_table_list WHERE schema = 'main' AND type = 'shadow'", []), 'name'));
        } else { // the tables of FTS and R-Tree
            foreach ($hidden as $table) {
                foreach (['config', 'content', 'data', 'docsize', 'idx', 'node', 'parent', 'rowid', 'segdir', 'segments', 'stat'] as $suffix) {
                    $hidden[] = $table . '_' . $suffix;
                }
            }
        }
        return array_values(array_diff($names, $hidden));
    }

    /**
     * CHECKs of a table and its columns; an unnamed one goes by its expression.
     * @return array<int,array{name:string,definition:string}>
     */
    private static function sqliteChecks(array $parsed): array
    {
        $out = [];
        foreach (SqliteCreateTableParser::checks($parsed) as $check) {
            $name = $check['name'] ?? SqliteCreateTableParser::checkText($check['definition']);
            $out[$name] = ['name' => $name] + $check;
        }
        return array_values($out);
    }

    /** @return string[] clauses the comparison does not look at */
    private static function sqliteUncompared(array $parsed): array
    {
        $clauses = $parsed['constraints'];
        foreach ($parsed['columns'] as $column) {
            foreach ($column['clauses'] as $clause) {
                $clauses[] = ['text' => $column['name'] . ' ' . $clause['text']] + $clause;
            }
        }
        $out = [];
        foreach ($clauses as $clause) {
            if (preg_match('/\bON\s+CONFLICT\s+(?!ABORT\b)\w/i', $clause['text']) || ($clause['kind'] === 'PRIMARY' && preg_match('/\bDESC\b/i', $clause['text']))) {
                $out[] = trim((string) preg_replace('/\s+/', ' ', $clause['text']));
            }
        }
        return $out;
    }

    /** What the comparison leaves out, so it can say so where the two sides differ. */
    private function addUncompared(array &$data): void
    {
        $rows = [];
        if ($data['driver'] === 'pgsql') {
            $rows = $this->pgUncompared();
        } elseif ($data['driver'] === 'mysql') {
            $rows = $this->fetch("SELECT NULL AS tbl, CONCAT('SEQUENCE ', TABLE_NAME) AS feature FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'SEQUENCE' ORDER BY TABLE_NAME", [(string) $data['database']]);
        }
        foreach ($rows as $r) {
            $table = (string) $r['tbl'];
            if ($table !== '' && isset($data['tables'][$table])) {
                $data['tables'][$table]['uncompared'][] = (string) $r['feature'];
            } else {
                $data['uncompared'][] = ($table !== '' ? $table . ': ' : '') . $r['feature'];
            }
        }
    }

    /** @return array<int,array{tbl:?string,feature:string}> */
    private function pgUncompared(): array
    {
        $inSchema = '(SELECT oid FROM pg_namespace WHERE nspname = ?)';
        $tables = "FROM pg_class c WHERE c.relnamespace = $inSchema AND c.relkind IN ('r', 'p')";
        $notExtension = static fn(string $class, string $oid): string => "NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = '$class'::regclass AND d.objid = $oid AND d.deptype = 'e')";
        $queries = [
            "SELECT c.relname AS tbl, 'UNLOGGED' AS feature $tables AND c.relpersistence = 'u' AND NOT c.relispartition",
            "SELECT c.relname, 'WITH (' || array_to_string(c.reloptions, ', ') || ')' $tables AND c.reloptions IS NOT NULL",
            "SELECT c.relname, 'ROW LEVEL SECURITY' || CASE WHEN c.relforcerowsecurity THEN ' FORCED' ELSE '' END $tables AND c.relrowsecurity",
            "SELECT c.relname, 'PARTITION BY ' || pg_get_partkeydef(c.oid) $tables AND c.relkind = 'p'",
            "SELECT p.relname, CASE WHEN c.relispartition THEN 'PARTITION ' || c.relname || ' ' || pg_get_expr(c.relpartbound, c.oid) ELSE 'INHERITED BY ' || c.relname END
                FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid JOIN pg_class p ON p.oid = i.inhparent
                WHERE c.relnamespace = $inSchema AND c.relkind IN ('r', 'p')",
            "SELECT c.relname, 'CONSTRAINT ' || con.conname || ' ' || pg_get_constraintdef(con.oid)
                FROM pg_constraint con JOIN pg_class c ON c.oid = con.conrelid WHERE c.relnamespace = $inSchema AND con.contype = 'x' AND NOT c.relispartition",
            "SELECT c.relname, 'POLICY ' || p.polname || CASE WHEN p.polpermissive THEN '' ELSE ' RESTRICTIVE' END || ' FOR ' || p.polcmd::text
                    || ' TO ' || COALESCE((SELECT string_agg(r.rolname, ', ' ORDER BY r.rolname) FROM pg_roles r WHERE r.oid = ANY (p.polroles)), 'PUBLIC')
                    || COALESCE(' USING (' || pg_get_expr(p.polqual, p.polrelid) || ')', '') || COALESCE(' WITH CHECK (' || pg_get_expr(p.polwithcheck, p.polrelid) || ')', '')
                FROM pg_policy p JOIN pg_class c ON c.oid = p.polrelid WHERE c.relnamespace = $inSchema",
            "SELECT c.relname, pg_get_ruledef(r.oid) FROM pg_rewrite r JOIN pg_class c ON c.oid = r.ev_class
                WHERE c.relnamespace = $inSchema AND r.rulename <> '_RETURN'",
            "SELECT c.relname, 'TRIGGER ' || t.tgname || CASE t.tgenabled WHEN 'D' THEN ' DISABLED' WHEN 'A' THEN ' ENABLED ALWAYS' ELSE ' ENABLED REPLICA' END
                FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid WHERE c.relnamespace = $inSchema AND NOT t.tgisinternal AND t.tgenabled <> 'O'",
            "SELECT NULL, 'FOREIGN TABLE ' || c.relname FROM pg_class c WHERE c.relnamespace = $inSchema AND c.relkind = 'f'",
            "SELECT NULL, pg_get_indexdef(i.indexrelid) FROM pg_index i JOIN pg_class c ON c.oid = i.indrelid WHERE c.relnamespace = $inSchema AND c.relkind = 'm'",
            "SELECT NULL, 'SEQUENCE ' || c.relname FROM pg_class c WHERE c.relnamespace = $inSchema AND c.relkind = 'S'
                AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype IN ('a', 'i', 'e'))",
            "SELECT NULL, 'DOMAIN ' || t.typname || ' AS ' || format_type(t.typbasetype, t.typtypmod) || CASE WHEN t.typnotnull THEN ' NOT NULL' ELSE '' END
                    || COALESCE(' DEFAULT ' || t.typdefault, '')
                    || COALESCE((SELECT string_agg(' ' || pg_get_constraintdef(k.oid), '' ORDER BY k.conname) FROM pg_constraint k WHERE k.contypid = t.oid AND k.contype = 'c'), '')
                FROM pg_type t WHERE t.typnamespace = $inSchema AND t.typtype = 'd' AND " . $notExtension('pg_type', 't.oid'),
            "SELECT NULL, 'TYPE ' || t.typname || ' AS ' || CASE t.typtype
                    WHEN 'e' THEN 'ENUM (' || (SELECT string_agg(quote_literal(e.enumlabel), ', ' ORDER BY e.enumsortorder) FROM pg_enum e WHERE e.enumtypid = t.oid) || ')'
                    WHEN 'r' THEN 'RANGE (' || (SELECT format_type(r.rngsubtype, NULL) FROM pg_range r WHERE r.rngtypid = t.oid) || ')'
                    ELSE '(' || (SELECT string_agg(a.attname || ' ' || format_type(a.atttypid, a.atttypmod), ', ' ORDER BY a.attnum) FROM pg_attribute a WHERE a.attrelid = t.typrelid AND a.attnum > 0 AND NOT a.attisdropped) || ')' END
                FROM pg_type t LEFT JOIN pg_class c ON c.oid = t.typrelid
                WHERE t.typnamespace = $inSchema AND (t.typtype IN ('e', 'r') OR c.relkind = 'c') AND " . $notExtension('pg_type', 't.oid'),
            "SELECT NULL, 'AGGREGATE ' || p.proname || '(' || pg_get_function_identity_arguments(p.oid) || ')'
                FROM pg_aggregate a JOIN pg_proc p ON p.oid = a.aggfnoid WHERE p.pronamespace = $inSchema AND " . $notExtension('pg_proc', 'p.oid'),
        ];
        $schema = (string) ($this->db->currentSchema() ?? 'public');
        $rows = $this->fetch(implode("\nUNION ALL ", $queries) . "\nUNION ALL SELECT NULL, 'EXTENSION ' || extname FROM pg_extension ORDER BY 1, 2", array_fill(0, count($queries), $schema));
        return array_values(array_filter($rows, static fn(array $r): bool => $r['feature'] !== null));
    }

    /** createStatement() or null when the definition is not readable (privileges, unsupported). */
    private function ddl(string $name, string $type): ?string
    {
        try {
            return $this->db->createStatement($name, $type);
        } catch (ApiException $e) {
            return null;
        } catch (\PDOException $e) {
            return null;
        }
    }

    private function optional(callable $fn): array
    {
        try {
            return $fn();
        } catch (ApiException $e) {
            if ($e->getErrorCode() === 'unsupported') {
                return [];
            }
            throw $e;
        }
    }

    /** @return array<string,array<int,array{name:string,definition:string}>> table => checks */
    private function checks(): array
    {
        $db = $this->db;
        $out = [];
        try {
            switch ($db::id()) {
                case 'mysql':
                    if ($db instanceof MySqlDriver && !$db->capabilities()['check_constraints']) {
                        return []; // MySQL < 8.0.16 parses CHECK but neither enforces nor stores it
                    }
                    foreach ($this->fetch($this->mysqlChecksSql(), [(string) $db->currentDatabase()]) as $r) {
                        $out[(string) $r['tbl']][] = ['name' => (string) $r['name'], 'definition' => 'CHECK (' . MySqlCatalog::expression((string) $r['clause']) . ')'];
                    }
                    break;
                case 'pgsql':
                    $sql = "SELECT c.relname AS tbl, con.conname AS name, pg_get_constraintdef(con.oid, true) AS def
                            FROM pg_constraint con
                            JOIN pg_class c ON c.oid = con.conrelid
                            JOIN pg_namespace n ON n.oid = c.relnamespace
                            WHERE con.contype = 'c' AND n.nspname = ?
                            ORDER BY c.relname, con.conname";
                    foreach ($this->fetch($sql, [(string) ($db->currentSchema() ?? 'public')]) as $r) {
                        $out[(string) $r['tbl']][] = ['name' => (string) $r['name'], 'definition' => (string) $r['def']];
                    }
                    break;
            }
        } catch (\PDOException $e) {
            return []; // engine without CHECK metadata (MySQL < 8.0.16)
        }
        return $out;
    }

    /** Table-level CHECK constraints (tbl, name, clause) of the schema bound to its one placeholder. */
    private function mysqlChecksSql(): string
    {
        if (!$this->db instanceof MySqlDriver || !$this->db->isMariaDb()) {
            return "SELECT tc.TABLE_NAME AS tbl, cc.CONSTRAINT_NAME AS name, cc.CHECK_CLAUSE AS clause
                    FROM information_schema.TABLE_CONSTRAINTS tc
                    JOIN information_schema.CHECK_CONSTRAINTS cc
                      ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
                    WHERE tc.CONSTRAINT_SCHEMA = ? AND tc.CONSTRAINT_TYPE = 'CHECK'";
        }
        if ($this->hasColumn('CHECK_CONSTRAINTS', 'LEVEL')) {
            return "SELECT TABLE_NAME AS tbl, CONSTRAINT_NAME AS name, CHECK_CLAUSE AS clause
                    FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ? AND LEVEL = 'Table'";
        }
        // MariaDB < 10.5.10 / 10.4.19 / 10.3.29 has no LEVEL column. Column-level
        // constraints are named after their column there, which tells them apart.
        return "SELECT cc.TABLE_NAME AS tbl, cc.CONSTRAINT_NAME AS name, cc.CHECK_CLAUSE AS clause
                FROM information_schema.CHECK_CONSTRAINTS cc
                WHERE cc.CONSTRAINT_SCHEMA = ? AND NOT EXISTS (
                    SELECT 1 FROM information_schema.COLUMNS col
                    WHERE col.TABLE_SCHEMA = cc.CONSTRAINT_SCHEMA AND col.TABLE_NAME = cc.TABLE_NAME
                      AND col.COLUMN_NAME = cc.CONSTRAINT_NAME)";
    }

    /** @return array<string,string> table => PARTITION BY clause */
    private function mysqlPartitioning(): array
    {
        $out = [];
        foreach ($this->fetch(
            "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND CREATE_OPTIONS LIKE '%partitioned%'",
            [(string) $this->db->currentDatabase()],
        ) as $r) {
            // the clause starts its own line; line breaks in comments are escaped
            if (preg_match('/\n(?:\/\*!\d+)? (PARTITION BY .*?)(?: \*\/)?$/s', (string) $this->ddl((string) $r['name'], 'table'), $m)) {
                $out[(string) $r['name']] = $m[1];
            }
        }
        return $out;
    }

    /** Whether an information_schema table has a column (differs between server versions). */
    private function hasColumn(string $table, string $column): bool
    {
        return $this->fetch(
            "SELECT 1 AS x FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'information_schema' AND TABLE_NAME = ? AND COLUMN_NAME = ?",
            [$table, $column],
        ) !== [];
    }

    /** Their indexes alone would not exclude anything. @return array<string,int> name => index */
    private function pgExclusionConstraints(): array
    {
        $rows = $this->fetch(
            "SELECT con.conname FROM pg_constraint con JOIN pg_namespace n ON n.oid = con.connamespace WHERE con.contype = 'x' AND n.nspname = ?",
            [(string) ($this->db->currentSchema() ?? 'public')],
        );
        return array_flip(array_column($rows, 'conname'));
    }

    /** @return array<string,array<string,string>> table => index name => CREATE INDEX … */
    private function pgIndexDefs(): array
    {
        $out = [];
        $sql = 'SELECT c.relname AS tbl, i.relname AS name, pg_get_indexdef(ix.indexrelid) AS def
                FROM pg_index ix
                JOIN pg_class i ON i.oid = ix.indexrelid
                JOIN pg_class c ON c.oid = ix.indrelid
                JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = ?';
        foreach ($this->fetch($sql, [(string) ($this->db->currentSchema() ?? 'public')]) as $r) {
            $out[(string) $r['tbl']][(string) $r['name']] = (string) $r['def'];
        }
        return $out;
    }

    private function fetch(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $rows;
    }
}
