<?php

declare(strict_types=1);

namespace Ldb\Db;

/** Reads tables, indexes, foreign keys and triggers of the open file from sqlite_master and the PRAGMAs. */
final class SqliteCatalog
{
    /** Above this file size rows are not counted: every COUNT(*) reads a whole table or index. */
    private const COUNT_ROWS_MAX_FILESIZE = 268435456;

    private SqliteDriver $db;

    public function __construct(SqliteDriver $db)
    {
        $this->db = $db;
    }

    public function listTables(): array
    {
        $rows = $this->db->fetchAll("SELECT name, type, tbl_name FROM sqlite_master WHERE type IN ('table','view') AND name NOT LIKE 'sqlite!_%' ESCAPE '!' ORDER BY name");
        $count = $this->countsRows();
        [$sizes, $idxSizes] = $this->storageSizes();
        $seq = [];
        if ($this->hasTable('sqlite_sequence')) {
            foreach ($this->db->fetchAll('SELECT name, seq FROM sqlite_sequence') as $r) {
                $seq[$r['name']] = (int) $r['seq'] + 1;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $isView = $r['type'] === 'view';
            $n = null;
            if (!$isView && $count) {
                try {
                    $n = (int) $this->db->fetchValue('SELECT COUNT(*) FROM ' . $this->db->quoteIdentifier($r['name']));
                } catch (\PDOException $e) {
                    $n = null;
                }
            }
            $out[] = [
                'name' => $r['name'],
                'type' => $isView ? 'view' : 'table',
                'rows' => $n,
                'data_size' => $sizes[$r['name']] ?? null,
                'index_size' => $isView ? null : ($idxSizes[$r['name']] ?? ($sizes ? 0 : null)),
                'free_size' => null, // free pages belong to the file (freelist), not to a table
                'engine' => null,
                'collation' => null,
                'comment' => null,
                'auto_increment' => $seq[$r['name']] ?? null,
                'updated' => null,
            ];
        }
        return $out;
    }

    private function countsRows(): bool
    {
        $file = $this->db->databaseFile();
        clearstatcache(true, $file);
        return !is_file($file) || filesize($file) <= self::COUNT_ROWS_MAX_FILESIZE;
    }

    /** @return array{0:array<string,int>,1:array<string,int>} bytes per table: its rows, its indexes (empty without dbstat) */
    private function storageSizes(): array
    {
        $sizes = [];
        $idxSizes = [];
        try {
            $owner = [];
            foreach ($this->db->fetchAll("SELECT name, tbl_name FROM sqlite_master WHERE type = 'index'") as $ix) {
                $owner[$ix['name']] = $ix['tbl_name'];
            }
            foreach ($this->db->fetchAll('SELECT name, SUM(pgsize) AS s FROM dbstat GROUP BY name') as $r) {
                if (isset($owner[$r['name']])) {
                    $t = $owner[$r['name']];
                    $idxSizes[$t] = ($idxSizes[$t] ?? 0) + (int) $r['s'];
                } else {
                    $sizes[$r['name']] = (int) $r['s'];
                }
            }
        } catch (\PDOException $e) {
            // dbstat virtual table not compiled in
        }
        return [$sizes, $idxSizes];
    }

    public function indexCatalog(): array
    {
        $out = [];
        foreach ($this->db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite!_%' ESCAPE '!' ORDER BY name") as $r) {
            $table = (string) $r['name'];
            $pk = self::primaryKeyColumns($this->db->fetchAll('PRAGMA table_info(' . $this->db->quoteLiteral($table) . ')'));
            $indexes = [];
            foreach ($this->indexes($table, $pk) as $ix) {
                $origin = (string) ($ix['origin'] ?? 'c');
                $predicate = null;
                if (!empty($ix['partial']) && preg_match('/\bWHERE\b(.+)$/is', (string) ($ix['sql'] ?? ''), $m)) {
                    $predicate = trim($m[1]);
                }
                $indexes[] = [
                    'name' => (string) $ix['name'],
                    'columns' => array_map('strval', $ix['columns']),
                    'include' => [],
                    'unique' => (bool) $ix['unique'],
                    'primary' => (bool) $ix['primary'],
                    'constraint' => $origin !== 'c',
                    'type' => null,
                    'predicate' => $predicate,
                    // UNIQUE / PRIMARY KEY autoindexes only go away with a table rebuild
                    'droppable' => $origin === 'c',
                    // expression columns are reported without their text: never compared
                    'opaque' => in_array('(expression)', $ix['columns'], true),
                ];
            }
            $fks = [];
            foreach ($this->foreignKeysOf($table) as $fk) {
                $fks[] = ['name' => (string) $fk['name'], 'columns' => $fk['columns'], 'ref_table' => (string) $fk['ref_table']];
            }
            $out[] = ['name' => $table, 'indexes' => $indexes, 'foreign_keys' => $fks];
        }
        return $out;
    }

    public function listTriggers(): array
    {
        $out = [];
        // tbl_name has the case of the CREATE TRIGGER statement, not that of the table
        foreach ($this->db->fetchAll("SELECT t.name, COALESCE(o.name, t.tbl_name) AS tbl_name, t.sql FROM sqlite_master t
            LEFT JOIN sqlite_master o ON o.type IN ('table', 'view') AND o.name = t.tbl_name COLLATE NOCASE
            WHERE t.type = 'trigger' ORDER BY 2, 1") as $r) {
            $t = $this->parseTrigger((string) $r['sql']);
            $out[] = ['name' => $r['name'], 'table' => $r['tbl_name'], 'timing' => $t['timing'], 'event' => $t['event'], 'statement' => $t['statement']];
        }
        return $out;
    }

    public function tableInfo(string $table): array
    {
        $master = $this->masterRow($table, ['table', 'view']);
        if ($master === null) {
            throw $this->db->notFound('Table ' . $table);
        }
        $isView = $master['type'] === 'view';
        $parsed = $isView ? ['columns' => [], 'constraints' => [], 'without_rowid' => false, 'strict' => false]
            : SqliteCreateTableParser::parse((string) $master['sql']);
        $pragmaColumns = $this->pragmaColumns($table);
        $primaryKey = self::primaryKeyColumns($pragmaColumns);
        return [
            'name' => $master['name'],
            'type' => $isView ? 'view' : 'table',
            'columns' => self::columns($pragmaColumns, $primaryKey, $parsed),
            'indexes' => $isView ? [] : $this->indexes($table, $primaryKey),
            'foreign_keys' => $isView ? [] : $this->foreignKeysOf($table, SqliteCreateTableParser::foreignKeys($parsed)),
            'referenced_by' => $this->referencedBy($table),
            'triggers' => $this->triggersOf($table),
            'options' => [
                'engine' => null,
                'collation' => null,
                'comment' => null,
                'rows' => $isView || !$this->countsRows() ? null : $this->countRows($table),
                'auto_increment' => $isView ? null : $this->autoIncrementValue($table),
                'without_rowid' => $parsed['without_rowid'],
                'strict' => $parsed['strict'],
            ],
        ];
    }

    private function countRows(string $table): ?int
    {
        try {
            return (int) $this->db->fetchValue('SELECT COUNT(*) FROM ' . $this->db->quoteIdentifier($table));
        } catch (\PDOException $e) {
            return null;
        }
    }

    /** Rows of PRAGMA table_xinfo, or table_info on older libraries. */
    private function pragmaColumns(string $table): array
    {
        $rows = [];
        if ($this->db->versionAtLeast('3.26.0')) {
            try {
                $rows = $this->db->fetchAll('PRAGMA table_xinfo(' . $this->db->quoteLiteral($table) . ')');
            } catch (\PDOException $e) {
                $rows = [];
            }
        }
        if ($rows === []) {
            // table_xinfo (hidden/generated columns) needs 3.26; older libraries ignore the
            // unknown PRAGMA silently, so an empty result falls back to table_info.
            $rows = $this->db->fetchAll('PRAGMA table_info(' . $this->db->quoteLiteral($table) . ')');
        }
        return $rows;
    }

    /** @param array $pragmaColumns rows of PRAGMA table_info @return string[] in key order */
    private static function primaryKeyColumns(array $pragmaColumns): array
    {
        $pk = [];
        foreach ($pragmaColumns as $c) {
            if ((int) $c['pk'] > 0) {
                $pk[(int) $c['pk']] = (string) $c['name'];
            }
        }
        ksort($pk);
        return array_values($pk);
    }

    /** @param array $parsed SqliteCreateTableParser::parse() */
    private static function columns(array $pragmaColumns, array $pkCols, array $parsed): array
    {
        $columns = [];
        foreach ($pragmaColumns as $c) {
            $hidden = (int) ($c['hidden'] ?? 0);
            if ($hidden === 1) {
                continue; // hidden column of a virtual table
            }
            $declared = (string) $c['type'];
            [$base, $length] = SqliteDriver::splitType($declared);
            $p = $parsed['columns'][strtolower((string) $c['name'])] ?? [];
            [$kind, $default] = self::classifyDefault($c['dflt_value'], !((int) $c['notnull']));
            $isRowid = count($pkCols) === 1 && $pkCols[0] === $c['name'] && strtoupper($declared) === 'INTEGER' && !$parsed['without_rowid'];
            $generated = $hidden >= 2 ? ($p['generated'] ?? '') : null;
            $extra = [];
            if (!empty($p['autoincrement'])) {
                $extra[] = 'AUTOINCREMENT';
            }
            if ($hidden === 2) {
                $extra[] = 'VIRTUAL GENERATED';
            } elseif ($hidden === 3) {
                $extra[] = 'STORED GENERATED';
            }
            $columns[] = [
                'name' => $c['name'],
                'type' => strtolower($base),
                'full_type' => $declared,
                'length' => $length,
                'unsigned' => stripos($declared, 'unsigned') !== false,
                'nullable' => !((int) $c['notnull']) && !$isRowid,
                'default' => $default,
                'default_kind' => $generated !== null ? 'none' : $kind,
                'auto_increment' => $isRowid,
                'primary' => in_array($c['name'], $pkCols, true),
                'comment' => null,
                'collation' => $p['collation'] ?? null,
                'extra' => $extra ? implode(' ', $extra) : null,
                'generated' => $generated,
            ];
        }
        return $columns;
    }

    private function referencedBy(string $table): array
    {
        $refBy = [];
        foreach ($this->db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite!_%' ESCAPE '!'") as $t) {
            foreach ($this->foreignKeysOf($t['name']) as $fk) {
                if (strcasecmp($fk['ref_table'], $table) === 0) {
                    $fk['table'] = $t['name'];
                    $refBy[] = $fk;
                }
            }
        }
        return $refBy;
    }

    private function triggersOf(string $table): array
    {
        $triggers = [];
        foreach ($this->db->fetchAll("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND tbl_name = ? COLLATE NOCASE ORDER BY name", [$table]) as $r) {
            $triggers[] = ['name' => $r['name']] + $this->parseTrigger((string) $r['sql']);
        }
        return $triggers;
    }

    /** @param bool $withTriggers false in dumps, where triggers must not fire during the import */
    public function createStatement(string $name, string $type = 'table', bool $withTriggers = true): string
    {
        $type = strtolower($type);
        if (!in_array($type, ['table', 'view', 'trigger', 'index'], true)) {
            throw $this->db->unsupported(ucfirst($type) . ' definitions');
        }
        $row = $this->masterRow($name, $type === 'table' ? ['table', 'view'] : [$type]);
        if ($row === null || $row['sql'] === null) {
            throw $this->db->notFound(ucfirst($type) . ' ' . $name);
        }
        $sql = (string) $row['sql'];
        if ($row['type'] === 'table') {
            // append the table's explicit indexes and triggers, like SHOW CREATE in spirit
            $extra = [];
            foreach ($this->db->fetchAll("SELECT sql FROM sqlite_master WHERE tbl_name = ? COLLATE NOCASE AND type IN ('index'" . ($withTriggers ? ",'trigger'" : '') . ") AND sql IS NOT NULL ORDER BY type, name", [$name]) as $r) {
                $extra[] = $r['sql'] . ';';
            }
            if ($extra && $type === 'table') {
                return $sql . ";\n" . implode("\n", $extra);
            }
        }
        return $sql;
    }

    private function indexes(string $table, array $pkCols): array
    {
        $out = [];
        $hasPkIndex = false;
        $sqlByName = [];
        foreach ($this->db->fetchAll("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ?", [$table]) as $r) {
            $sqlByName[$r['name']] = $r['sql'];
        }
        foreach ($this->db->fetchAll('PRAGMA index_list(' . $this->db->quoteLiteral($table) . ')') as $ix) {
            $cols = [];
            foreach ($this->db->fetchAll('PRAGMA index_info(' . $this->db->quoteLiteral((string) $ix['name']) . ')') as $ii) {
                $cols[] = $ii['name'] === null ? '(expression)' : $ii['name'];
            }
            $origin = (string) ($ix['origin'] ?? 'c');
            $primary = $origin === 'pk';
            if ($primary) {
                $hasPkIndex = true;
            }
            $out[] = [
                'name' => $primary ? 'PRIMARY' : $ix['name'],
                'columns' => $cols,
                'unique' => (int) $ix['unique'] === 1,
                'primary' => $primary,
                'type' => null,
                'origin' => $origin,
                'partial' => (int) ($ix['partial'] ?? 0) === 1,
                'sql' => $sqlByName[$ix['name']] ?? null,
            ];
        }
        if (!$hasPkIndex && $pkCols) {
            // INTEGER PRIMARY KEY (rowid alias) has no separate index
            array_unshift($out, ['name' => 'PRIMARY', 'columns' => $pkCols, 'unique' => true, 'primary' => true, 'type' => null, 'origin' => 'pk', 'partial' => false, 'sql' => null]);
        } else {
            usort($out, function ($a, $b) {
                return ($b['primary'] <=> $a['primary']) ?: strcmp((string) $a['name'], (string) $b['name']);
            });
        }
        return $out;
    }

    /** @param string[] $definitions SqliteCreateTableParser::foreignKeys(), for what the PRAGMA leaves out */
    private function foreignKeysOf(string $table, array $definitions = []): array
    {
        $groups = [];
        foreach ($this->db->fetchAll('PRAGMA foreign_key_list(' . $this->db->quoteLiteral($table) . ')') as $r) {
            $id = (int) $r['id'];
            if (!isset($groups[$id])) {
                $groups[$id] = ['columns' => [], 'ref_table' => $r['table'], 'ref_columns' => [], 'on_delete' => $r['on_delete'], 'on_update' => $r['on_update']];
            }
            $groups[$id]['columns'][] = $r['from'];
            $groups[$id]['ref_columns'][] = $r['to'];
        }
        ksort($groups);
        $out = [];
        $used = [];
        foreach (array_reverse($groups) as $i => $g) {
            if (in_array(null, $g['ref_columns'], true)) {
                // REFERENCES t without column list → primary key of t
                try {
                    $g['ref_columns'] = self::primaryKeyColumns($this->db->fetchAll('PRAGMA table_info(' . $this->db->quoteLiteral($g['ref_table']) . ')'));
                } catch (\PDOException $e) {
                    $g['ref_columns'] = [];
                }
            }
            $name = 'fk_' . implode('_', $g['columns']);
            $base = $name;
            $suffix = 2;
            while (isset($used[$name])) {
                $name = $base . '_' . $suffix++;
            }
            $used[$name] = true;
            $out[] = [
                'name' => $name,
                'columns' => $g['columns'],
                'ref_schema' => null,
                'ref_table' => $g['ref_table'],
                'ref_columns' => $g['ref_columns'],
                'on_delete' => $g['on_delete'],
                'on_update' => $g['on_update'],
                'deferrable' => preg_match('/(?<!NOT )\bDEFERRABLE\s+INITIALLY\s+DEFERRED\b/i', (string) preg_replace('/\s+/', ' ', $definitions[$i] ?? '')) ? 'DEFERRABLE INITIALLY DEFERRED' : null,
            ];
        }
        return $out;
    }

    /** [kind, default] from PRAGMA table_info.dflt_value (SQL text). */
    private static function classifyDefault($dflt, bool $nullable): array
    {
        if ($dflt === null) {
            return [$nullable ? 'null' : 'none', null];
        }
        $d = trim((string) $dflt);
        if (strtoupper($d) === 'NULL') {
            return ['null', null];
        }
        if (strlen($d) >= 2 && $d[0] === "'" && substr($d, -1) === "'") {
            return ['value', str_replace("''", "'", substr($d, 1, -1))];
        }
        if (is_numeric($d)) {
            return ['value', $d];
        }
        if (preg_match('/^[+-]?\s*\d/', $d) && is_numeric(preg_replace('/\s+/', '', $d))) {
            return ['value', preg_replace('/\s+/', '', $d)];
        }
        if (strtoupper($d) === 'TRUE' || strtoupper($d) === 'FALSE') {
            return ['value', strtoupper($d) === 'TRUE' ? '1' : '0'];
        }
        return ['expression', $d];
    }

    /** {timing, event, statement} from CREATE TRIGGER sql. */
    private function parseTrigger(string $sql): array
    {
        $timing = 'BEFORE';
        $event = '';
        if (preg_match('/\bTRIGGER\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:"(?:[^"]|"")*"|`[^`]*`|\[[^\]]*\]|[^\s(]+)\s+(BEFORE|AFTER|INSTEAD\s+OF)?\s*(INSERT|UPDATE|DELETE)\b/is', $sql, $m)) {
            $timing = $m[1] !== '' ? strtoupper(preg_replace('/\s+/', ' ', $m[1])) : 'BEFORE';
            $event = strtoupper($m[2]);
        }
        return ['timing' => $timing, 'event' => $event, 'statement' => SqliteCreateTableParser::triggerBody($sql) ?? $sql];
    }

    public function hasTable(string $name): bool
    {
        return $this->db->fetchValue("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?", [$name]) !== null;
    }

    private function autoIncrementValue(string $table): ?int
    {
        if (!$this->hasTable('sqlite_sequence')) {
            return null;
        }
        $v = $this->db->fetchValue('SELECT seq FROM sqlite_sequence WHERE name = ?', [$table]);
        return $v === null ? null : (int) $v + 1;
    }

    public function masterRow(string $name, array $types): ?array
    {
        $in = implode(',', array_fill(0, count($types), '?'));
        return $this->db->fetchOne('SELECT type, name, tbl_name, sql FROM sqlite_master WHERE name = ? AND type IN (' . $in . ')', array_merge([$name], $types));
    }
}
