<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;
use PDO;

/** Reads tables, indexes, foreign keys and stored objects of the selected database from information_schema. */
final class MySqlCatalog
{
    private MySqlDriver $db;

    public function __construct(MySqlDriver $db)
    {
        $this->db = $db;
    }

    public function listTables(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT TABLE_NAME AS name, TABLE_TYPE AS type, ENGINE AS engine, TABLE_ROWS AS row_count,
                    DATA_LENGTH AS data_size, INDEX_LENGTH AS index_size, DATA_FREE AS free_size, TABLE_COLLATION AS collation,
                    TABLE_COMMENT AS comment, AUTO_INCREMENT AS ai, COALESCE(UPDATE_TIME, CREATE_TIME) AS updated
             FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME',
            [$this->db->requireDb()],
        );
        $out = [];
        foreach ($rows as $r) {
            $isView = stripos((string) $r['type'], 'VIEW') !== false;
            $out[] = [
                'name' => $r['name'],
                'type' => $isView ? 'view' : 'table',
                'rows' => $isView || $r['row_count'] === null ? null : (int) $r['row_count'],
                'data_size' => $r['data_size'] === null ? null : (int) $r['data_size'],
                'index_size' => $r['index_size'] === null ? null : (int) $r['index_size'],
                'free_size' => $isView || $r['free_size'] === null ? null : (int) $r['free_size'],
                'engine' => $r['engine'],
                'collation' => $r['collation'],
                'comment' => $isView || $r['comment'] === '' ? null : $r['comment'],
                'auto_increment' => $r['ai'] === null ? null : (int) $r['ai'],
                'updated' => $r['updated'] === null ? null : (string) $r['updated'],
            ];
        }
        return $out;
    }

    public function indexCatalog(): array
    {
        $db = $this->db->requireDb();
        $tables = [];
        foreach ($this->db->fetchAll(
            "SELECT TABLE_NAME AS name FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ? AND TABLE_TYPE IN ('BASE TABLE', 'SYSTEM VERSIONED') ORDER BY TABLE_NAME",
            [$db],
        ) as $r) {
            $tables[(string) $r['name']] = ['name' => (string) $r['name'], 'indexes' => [], 'foreign_keys' => []];
        }
        // SELECT *: EXPRESSION (functional indexes) only exists on MySQL 8.0.13+
        foreach ($this->db->fetchAll(
            'SELECT * FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX',
            [$db],
        ) as $s) {
            $s = array_change_key_case($s, CASE_UPPER);
            $t = (string) $s['TABLE_NAME'];
            if (!isset($tables[$t])) {
                continue;
            }
            $name = (string) $s['INDEX_NAME'];
            if (!isset($tables[$t]['indexes'][$name])) {
                $tables[$t]['indexes'][$name] = [
                    'name' => $name,
                    'columns' => [],
                    'desc' => [],
                    'include' => [],
                    'unique' => (int) $s['NON_UNIQUE'] === 0,
                    'primary' => $name === 'PRIMARY',
                    'constraint' => $name === 'PRIMARY' || (int) $s['NON_UNIQUE'] === 0,
                    'type' => $s['INDEX_TYPE'] ?? null,
                    'predicate' => null,
                ];
            }
            $tables[$t]['indexes'][$name]['columns'][] = self::indexPart($s);
            $tables[$t]['indexes'][$name]['desc'][] = strtoupper((string) ($s['COLLATION'] ?? '')) === 'D';
        }
        foreach ($this->db->fetchAll(
            'SELECT TABLE_NAME AS t, CONSTRAINT_NAME AS name, COLUMN_NAME AS col, REFERENCED_TABLE_NAME AS ref_table
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION',
            [$db],
        ) as $r) {
            $t = (string) $r['t'];
            if (!isset($tables[$t])) {
                continue;
            }
            $n = (string) $r['name'];
            if (!isset($tables[$t]['foreign_keys'][$n])) {
                $tables[$t]['foreign_keys'][$n] = ['name' => $n, 'columns' => [], 'ref_table' => (string) $r['ref_table']];
            }
            $tables[$t]['foreign_keys'][$n]['columns'][] = (string) $r['col'];
        }
        foreach ($tables as &$t) {
            $t['indexes'] = array_values($t['indexes']);
            $t['foreign_keys'] = array_values($t['foreign_keys']);
        }
        unset($t);
        return array_values($tables);
    }

    /**
     * performance_schema.table_io_waits_summary_by_index_usage (what sys.schema_unused_indexes reads):
     * counters since server start; only tables opened since then have rows.
     */
    public function indexUsage(): array
    {
        $db = $this->db->requireDb();
        try {
            $on = (int) $this->db->fetchValue('SELECT @@performance_schema');
        } catch (\PDOException $e) {
            return MySqlDriver::indexUsageResult(false, 'error');
        }
        if ($on !== 1) {
            return MySqlDriver::indexUsageResult(false, 'disabled', 'performance_schema');
        }
        try {
            $rows = $this->db->fetchAll(
                'SELECT OBJECT_NAME AS t, INDEX_NAME AS i, COUNT_STAR AS n
                 FROM performance_schema.table_io_waits_summary_by_index_usage
                 WHERE OBJECT_TYPE = \'TABLE\' AND OBJECT_SCHEMA = ? AND INDEX_NAME IS NOT NULL',
                [$db],
            );
        } catch (\PDOException $e) {
            return MySqlDriver::indexUsageResult(false, 'no_privilege', 'performance_schema');
        }
        $since = null;
        try {
            $u = $this->db->executeRaw("SHOW GLOBAL STATUS LIKE 'Uptime'")->fetch(PDO::FETCH_NUM);
            if ($u) {
                $since = MySqlDriver::isoSecondsAgo((int) $u[1]);
            }
        } catch (\PDOException $e) {
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['table' => (string) $r['t'], 'index' => (string) $r['i'], 'scans' => (int) $r['n']];
        }
        return MySqlDriver::indexUsageResult(true, null, 'performance_schema', $since, true, $out);
    }

    public function listRoutines(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT ROUTINE_NAME AS name, ROUTINE_TYPE AS type, DTD_IDENTIFIER AS returns, DEFINER AS definer
             FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? ORDER BY ROUTINE_TYPE, ROUTINE_NAME',
            [$this->db->requireDb()],
        );
        foreach ($rows as &$r) {
            $r['type'] = strtoupper((string) $r['type']);
        }
        return $rows;
    }

    public function listTriggers(): array
    {
        return $this->db->fetchAll(
            'SELECT TRIGGER_NAME AS name, EVENT_OBJECT_TABLE AS `table`, ACTION_TIMING AS timing,
                    EVENT_MANIPULATION AS event, ACTION_STATEMENT AS statement
             FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? ORDER BY EVENT_OBJECT_TABLE, ACTION_ORDER, TRIGGER_NAME',
            [$this->db->requireDb()],
        );
    }

    public function listEvents(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT EVENT_NAME AS name, EVENT_TYPE AS etype, EXECUTE_AT AS at, INTERVAL_VALUE AS iv,
                    INTERVAL_FIELD AS field, STARTS AS starts, ENDS AS ends, STATUS AS status
             FROM information_schema.EVENTS WHERE EVENT_SCHEMA = ? ORDER BY EVENT_NAME',
            [$this->db->requireDb()],
        );
        $out = [];
        foreach ($rows as $r) {
            if (strtoupper((string) $r['etype']) === 'RECURRING') {
                $schedule = 'EVERY ' . MySqlDriver::eventIntervalValue((string) $r['iv'], (string) $r['field']) . ' ' . $r['field'];
                if ($r['starts'] !== null) {
                    $schedule .= ' STARTS ' . $r['starts'];
                }
                if ($r['ends'] !== null) {
                    $schedule .= ' ENDS ' . $r['ends'];
                }
            } else {
                $schedule = 'AT ' . $r['at'];
            }
            $out[] = ['name' => $r['name'], 'schedule' => $schedule, 'status' => $r['status']];
        }
        return $out;
    }

    public function objectSqlMode(string $name, string $type): string
    {
        [$table, $prefix] = ['trigger' => ['TRIGGERS', 'TRIGGER'], 'event' => ['EVENTS', 'EVENT']][$type] ?? ['ROUTINES', 'ROUTINE'];
        $params = [$this->db->requireDb(), $name];
        if ($prefix === 'ROUTINE') {
            $params[] = strtoupper($type);
        }
        return (string) $this->db->fetchValue(
            "SELECT SQL_MODE FROM information_schema.$table WHERE {$prefix}_SCHEMA = ? AND {$prefix}_NAME = ?"
                . ($prefix === 'ROUTINE' ? ' AND ROUTINE_TYPE = ?' : ''),
            $params,
        );
    }

    public function tableInfo(string $table): array
    {
        $db = $this->db->requireDb();
        $t = $this->db->fetchOne(
            'SELECT TABLE_NAME AS name, TABLE_TYPE AS type, ENGINE AS engine, TABLE_COLLATION AS collation,
                    TABLE_COMMENT AS comment, TABLE_ROWS AS row_count, AUTO_INCREMENT AS ai
             FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [$db, $table],
        );
        if ($t === null) {
            throw $this->db->notFound('Table ' . $table);
        }
        $isView = stripos((string) $t['type'], 'VIEW') !== false;

        return [
            'name' => $t['name'],
            'type' => $isView ? 'view' : 'table',
            'columns' => $this->columns($db, $table),
            'indexes' => $this->indexes($db, $table),
            'foreign_keys' => $this->foreignKeys(
                'k.TABLE_SCHEMA = ? AND k.TABLE_NAME = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL',
                [$db, $table],
            ),
            'referenced_by' => $this->foreignKeys(
                'k.REFERENCED_TABLE_SCHEMA = ? AND k.REFERENCED_TABLE_NAME = ?',
                [$db, $table],
                true,
            ),
            'triggers' => $this->db->fetchAll(
                'SELECT TRIGGER_NAME AS name, ACTION_TIMING AS timing, EVENT_MANIPULATION AS event, ACTION_STATEMENT AS statement
             FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = ? AND EVENT_OBJECT_TABLE = ? ORDER BY ACTION_ORDER, TRIGGER_NAME',
                [$db, $table],
            ),
            'options' => [
                'engine' => $t['engine'],
                'collation' => $t['collation'],
                'comment' => $isView || $t['comment'] === '' ? null : $t['comment'],
                'rows' => $t['row_count'] === null ? null : (int) $t['row_count'],
                'auto_increment' => $t['ai'] === null ? null : (int) $t['ai'],
            ],
        ];
    }

    private function columns(string $db, string $table): array
    {
        $checks = $this->db->isMariaDb() ? $this->mariaDbColumnChecks($db, $table) : [];
        $columns = [];
        foreach ($this->db->fetchAll('SELECT * FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$db, $table]) as $c) {
            $col = $this->columnFromInfoSchema(array_change_key_case($c, CASE_UPPER));
            $check = $checks[$col['name']] ?? null;
            // JSON is LONGTEXT + CHECK (json_valid(`col`))
            if ($check !== null && $col['type'] === 'longtext' && strcasecmp($check, 'json_valid(' . $this->db->quoteIdentifier($col['name']) . ')') === 0) {
                $col['type'] = 'json';
                $col['full_type'] = 'json';
                $col['collation'] = null;
                $check = null;
            }
            $col['attributes']['check'] = $check;
            $columns[] = $col;
        }
        return $this->db->isMariaDb() ? $columns : $this->withBinaryDefaults($db, $table, $columns);
    }

    /** @return array<string,string> column name => CHECK expression of the column itself */
    private function mariaDbColumnChecks(string $db, string $table): array
    {
        $checks = [];
        try {
            foreach ($this->db->fetchAll(
                'SELECT * FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ? AND TABLE_NAME = ?',
                [$db, $table],
            ) as $ck) {
                $ck = array_change_key_case($ck, CASE_UPPER);
                // LEVEL is missing before 10.5.10 / 10.4.19; column checks are named after their column
                if (strcasecmp((string) ($ck['LEVEL'] ?? 'Column'), 'Column') === 0) {
                    $checks[(string) $ck['CONSTRAINT_NAME']] = trim((string) $ck['CHECK_CLAUSE']);
                }
            }
        } catch (\PDOException $e) {
        }
        return $checks;
    }

    /** MySQL cuts binary defaults in information_schema at the first zero byte. */
    private function withBinaryDefaults(string $db, string $table, array $columns): array
    {
        $select = [];
        foreach ($columns as $i => $c) {
            if ($c['default_kind'] === 'value' && self::isBinaryType($c['type']) && $c['default'] !== '') {
                $select[$i] = 'HEX(DEFAULT(t.' . $this->db->quoteIdentifier($c['name']) . '))';
            }
        }
        if (!$select) {
            return $columns;
        }
        try {
            // one row without reading the table
            $row = $this->db->executeRaw('SELECT ' . implode(', ', $select) . ' FROM (SELECT 1) AS one LEFT JOIN '
                . $this->db->quoteIdentifier($db) . '.' . $this->db->quoteIdentifier($table) . ' AS t ON FALSE')->fetch(PDO::FETCH_NUM);
        } catch (\PDOException $e) {
            return $columns; // no SELECT privilege, or a view
        }
        foreach (array_keys($select) as $n => $i) {
            $columns[$i]['default'] = isset($row[$n]) ? '0x' . $row[$n] : $columns[$i]['default'];
        }
        return $columns;
    }

    public static function isBinaryType(string $type): bool
    {
        return in_array(strtolower($type), ['binary', 'varbinary'], true);
    }

    /** Expression as written: MySQL 8 escapes it in information_schema (a quote is never without a backslash then). */
    public static function expression(string $e): string
    {
        return preg_match("/(?<!\\\\)'/", $e)
            ? $e
            : strtr($e, ['\\\\' => '\\', "\\'" => "'", '\\n' => "\n", '\\r' => "\r", '\\0' => "\0", '\\Z' => "\x1A"]);
    }

    private function indexes(string $db, string $table): array
    {
        $indexes = [];
        foreach ($this->db->fetchAll(
            'SELECT * FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY INDEX_NAME = \'PRIMARY\' DESC, INDEX_NAME, SEQ_IN_INDEX',
            [$db, $table],
        ) as $s) {
            $s = array_change_key_case($s, CASE_UPPER);
            $name = $s['INDEX_NAME'];
            if (!isset($indexes[$name])) {
                $indexes[$name] = [
                    'name' => $name,
                    'columns' => [],
                    'unique' => (int) $s['NON_UNIQUE'] === 0,
                    'primary' => $name === 'PRIMARY',
                    'type' => $s['INDEX_TYPE'] ?? null,
                    'desc' => [],
                    'invisible' => ($s['IS_VISIBLE'] ?? 'YES') === 'NO' || ($s['IGNORED'] ?? 'NO') === 'YES',
                ];
            }
            $indexes[$name]['columns'][] = self::indexPart($s);
            $indexes[$name]['desc'][] = strtoupper((string) ($s['COLLATION'] ?? '')) === 'D';
        }
        return array_values($indexes);
    }

    /** Key part of an information_schema.STATISTICS row: "col", "col(10)" (prefix) or "(expression)". */
    private static function indexPart(array $s): string
    {
        if ($s['COLUMN_NAME'] === null && !empty($s['EXPRESSION'])) {
            return '(' . self::expression((string) $s['EXPRESSION']) . ')';
        }
        $prefix = $s['SUB_PART'] !== null && $s['SUB_PART'] !== '' && ($s['INDEX_TYPE'] ?? '') !== 'SPATIAL' ? '(' . (int) $s['SUB_PART'] . ')' : '';
        return $s['COLUMN_NAME'] . $prefix;
    }

    /** Column shape from an information_schema.COLUMNS row (upper-cased keys). */
    private function columnFromInfoSchema(array $c): array
    {
        $fullType = (string) $c['COLUMN_TYPE'];
        [, $length] = MySqlDriver::splitType($fullType);
        $extra = (string) ($c['EXTRA'] ?? '');
        $nullable = strtoupper((string) $c['IS_NULLABLE']) === 'YES';
        [$kind, $default] = $this->db->isMariaDb()
            ? self::mariaDbDefault($c['COLUMN_DEFAULT'], $nullable)
            : self::mySqlDefault($c['COLUMN_DEFAULT'], $nullable, $fullType, $extra);
        $generated = isset($c['GENERATION_EXPRESSION']) && $c['GENERATION_EXPRESSION'] !== '' ? self::expression((string) $c['GENERATION_EXPRESSION']) : null;
        $cleanExtra = trim(preg_replace('/\bDEFAULT_GENERATED\b/i', '', $extra));
        return [
            'name' => $c['COLUMN_NAME'],
            'type' => strtolower((string) $c['DATA_TYPE']),
            'full_type' => $fullType,
            'length' => $length,
            'unsigned' => stripos($fullType, 'unsigned') !== false,
            'nullable' => $nullable,
            'default' => $default,
            'default_kind' => $generated !== null ? 'none' : $kind,
            'auto_increment' => stripos($extra, 'auto_increment') !== false,
            'primary' => ($c['COLUMN_KEY'] ?? '') === 'PRI',
            'comment' => ($c['COLUMN_COMMENT'] ?? '') === '' ? null : $c['COLUMN_COMMENT'],
            'collation' => $c['COLLATION_NAME'] ?? null,
            'extra' => $cleanExtra === '' ? null : $cleanExtra,
            'generated' => $generated,
            'attributes' => [
                'zerofill' => stripos($fullType, 'zerofill') !== false,
                'compressed' => stripos($fullType, 'COMPRESSED*/') !== false,
                'invisible' => stripos($extra, 'INVISIBLE') !== false,
                'srid' => isset($c['SRS_ID']) ? (int) $c['SRS_ID'] : null,
                'check' => null,
            ],
        ];
    }

    /**
     * MariaDB 10.2.7+: literals quoted, NULL default as 'NULL', expressions verbatim.
     * @return array{0:string,1:?string} [default_kind, default]
     */
    private static function mariaDbDefault(?string $def, bool $nullable): array
    {
        if ($def === null) {
            return [$nullable ? 'null' : 'none', null];
        }
        if (strtoupper($def) === 'NULL') {
            return ['null', null];
        }
        if (strlen($def) >= 2 && $def[0] === "'" && substr($def, -1) === "'") {
            return ['value', strtr(substr($def, 1, -1), ["''" => "'", '\\\\' => '\\', "\\'" => "'", '\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\0' => "\0"])];
        }
        if (is_numeric($def) || preg_match("/^b'[01]*'$/i", $def)) {
            return ['value', $def];
        }
        return ['expression', $def];
    }

    /** @return array{0:string,1:?string} [default_kind, default] */
    private static function mySqlDefault(?string $def, bool $nullable, string $fullType, string $extra): array
    {
        if ($def === null) {
            return [$nullable ? 'null' : 'none', null];
        }
        $isExpression = stripos($extra, 'DEFAULT_GENERATED') !== false
            || (preg_match('/^(timestamp|datetime)/i', $fullType) && preg_match('/^current_timestamp(\(\d*\))?$/i', $def));
        return $isExpression ? ['expression', self::expression($def)] : ['value', $def];
    }

    /** ForeignKey list; with $withTable each entry also has table (+schema) of the referencing side. */
    private function foreignKeys(string $where, array $params, bool $withTable = false): array
    {
        $rows = $this->db->fetchAll(
            'SELECT k.CONSTRAINT_NAME AS name, k.TABLE_SCHEMA AS tschema, k.TABLE_NAME AS tname, k.COLUMN_NAME AS col,
                    k.REFERENCED_TABLE_SCHEMA AS rschema, k.REFERENCED_TABLE_NAME AS rtable, k.REFERENCED_COLUMN_NAME AS rcol,
                    r.UPDATE_RULE AS on_update, r.DELETE_RULE AS on_delete
             FROM information_schema.KEY_COLUMN_USAGE k
             JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
             WHERE ' . $where . '
             ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION',
            $params,
        );
        $fks = [];
        foreach ($rows as $r) {
            $key = $r['tschema'] . '.' . $r['tname'] . '.' . $r['name'];
            if (!isset($fks[$key])) {
                $fks[$key] = [
                    'name' => $r['name'],
                    'columns' => [],
                    'ref_schema' => $r['rschema'],
                    'ref_table' => $r['rtable'],
                    'ref_columns' => [],
                    'on_delete' => $r['on_delete'],
                    'on_update' => $r['on_update'],
                ];
                if ($withTable) {
                    $fks[$key]['table'] = $r['tname'];
                    $fks[$key]['schema'] = $r['tschema'];
                }
            }
            $fks[$key]['columns'][] = $r['col'];
            $fks[$key]['ref_columns'][] = $r['rcol'];
        }
        return array_values($fks);
    }

    public function createStatement(string $name, string $type = 'table'): string
    {
        $db = $this->db->requireDb();
        $q = $this->db->quoteIdentifier($db) . '.' . $this->db->quoteIdentifier($name);
        $type = strtolower($type);
        if ($type === 'routine') {
            $t = $this->db->fetchValue('SELECT ROUTINE_TYPE FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? AND ROUTINE_NAME = ? LIMIT 1', [$db, $name]);
            if ($t === null) {
                throw $this->db->notFound('Routine ' . $name);
            }
            $type = strtolower((string) $t);
        }
        switch ($type) {
            case 'table':
            case 'view':
                $sql = 'SHOW CREATE TABLE ' . $q; // works for views too
                $keys = ['Create Table', 'Create View'];
                break;
            case 'procedure':
                $sql = 'SHOW CREATE PROCEDURE ' . $q;
                $keys = ['Create Procedure'];
                break;
            case 'function':
                $sql = 'SHOW CREATE FUNCTION ' . $q;
                $keys = ['Create Function'];
                break;
            case 'trigger':
                $sql = 'SHOW CREATE TRIGGER ' . $q;
                $keys = ['SQL Original Statement'];
                break;
            case 'event':
                $sql = 'SHOW CREATE EVENT ' . $q;
                $keys = ['Create Event'];
                break;
            default:
                throw new ApiException('Unknown object type: ' . $type, 'bad_request', 400);
        }
        $row = $this->db->executeRaw($sql)->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw $this->db->notFound(ucfirst($type) . ' ' . $name);
        }
        foreach ($keys as $k) {
            if (array_key_exists($k, $row)) {
                if ($row[$k] === null) {
                    throw new ApiException('Insufficient privileges to view the definition of ' . $name, 'db_error', 403);
                }
                return (string) $row[$k];
            }
        }
        throw $this->db->notFound(ucfirst($type) . ' ' . $name);
    }
}
