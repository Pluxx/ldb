<?php

declare(strict_types=1);

namespace Ldb\Db;

/** Reads tables, indexes, foreign keys and stored objects of the current schema from the sys.* views. */
final class SqlSrvCatalog
{
    public const DISABLED_CONSTRAINT = 'disabled state of constraint';

    private SqlSrvDriver $db;

    public function __construct(SqlSrvDriver $db)
    {
        $this->db = $db;
    }

    public function listTables(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT o.name, o.type, CONVERT(varchar(19), o.modify_date, 120) AS updated,
                    CAST(ep.value AS nvarchar(max)) AS comment,
                    (SELECT SUM(p.rows) FROM sys.partitions p WHERE p.object_id = o.object_id AND p.index_id IN (0, 1)) AS row_count,
                    (SELECT SUM(a.used_pages) FROM sys.partitions p JOIN sys.allocation_units a ON a.container_id = p.partition_id
                      WHERE p.object_id = o.object_id AND p.index_id IN (0, 1)) * 8192 AS data_size,
                    (SELECT SUM(a.used_pages) FROM sys.partitions p JOIN sys.allocation_units a ON a.container_id = p.partition_id
                      WHERE p.object_id = o.object_id AND p.index_id > 1) * 8192 AS index_size,
                    (SELECT SUM(a.total_pages - a.used_pages) FROM sys.partitions p JOIN sys.allocation_units a ON a.container_id = p.partition_id
                      WHERE p.object_id = o.object_id) * 8192 AS free_size,
                    CASE WHEN ic.object_id IS NOT NULL
                         THEN CAST(IDENT_CURRENT(QUOTENAME(s.name) + '.' + QUOTENAME(o.name)) AS bigint)
                              + CASE WHEN ic.last_value IS NULL THEN 0 ELSE CAST(ic.increment_value AS bigint) END END AS auto_increment
             FROM sys.objects o
             JOIN sys.schemas s ON s.schema_id = o.schema_id
             LEFT JOIN sys.identity_columns ic ON ic.object_id = o.object_id
             LEFT JOIN sys.extended_properties ep ON ep.class = 1 AND ep.major_id = o.object_id AND ep.minor_id = 0
                  AND ep.name = 'MS_Description'
             WHERE s.name = ? AND o.type IN ('U', 'V') AND o.is_ms_shipped = 0
             ORDER BY o.name",
            [$this->db->schemaName()],
        );
        $out = [];
        foreach ($rows as $r) {
            $isView = trim((string) $r['type']) === 'V';
            $out[] = [
                'name' => $r['name'],
                'type' => $isView ? 'view' : 'table',
                'rows' => $isView || $r['row_count'] === null ? null : (int) $r['row_count'],
                'data_size' => $isView || $r['data_size'] === null ? null : (int) $r['data_size'],
                'index_size' => $isView ? null : (int) ($r['index_size'] ?? 0),
                'free_size' => $isView || $r['free_size'] === null ? null : (int) $r['free_size'],
                'engine' => null,
                'collation' => null,
                'comment' => $r['comment'],
                'auto_increment' => $r['auto_increment'] === null ? null : (int) $r['auto_increment'],
                'updated' => $r['updated'],
            ];
        }
        return $out;
    }

    public function indexCatalog(): array
    {
        $schema = $this->db->schemaName();
        $tables = [];
        foreach ($this->db->fetchAll(
            'SELECT t.name FROM sys.tables t JOIN sys.schemas s ON s.schema_id = t.schema_id
             WHERE s.name = ? AND t.is_ms_shipped = 0 ORDER BY t.name',
            [$schema],
        ) as $r) {
            $tables[(string) $r['name']] = ['name' => (string) $r['name'], 'indexes' => [], 'foreign_keys' => []];
        }
        $cols = [];
        foreach ($this->db->fetchAll(
            'SELECT ic.object_id, ic.index_id, c.name, ic.is_descending_key, ic.is_included_column
             FROM sys.index_columns ic
             JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
             JOIN sys.tables t ON t.object_id = ic.object_id
             JOIN sys.schemas s ON s.schema_id = t.schema_id
             WHERE s.name = ?
             ORDER BY ic.object_id, ic.index_id, ic.is_included_column, ic.key_ordinal, ic.index_column_id',
            [$schema],
        ) as $c) {
            $k = $c['object_id'] . ':' . $c['index_id'];
            if ((int) $c['is_included_column'] === 1) {
                $cols[$k]['include'][] = (string) $c['name'];
            } else {
                $cols[$k]['keys'][] = (string) $c['name'];
                $cols[$k]['desc'][] = (int) $c['is_descending_key'] === 1;
            }
        }
        foreach ($this->db->fetchAll(
            'SELECT t.name AS tbl, i.object_id, i.index_id, i.name, i.is_unique, i.is_primary_key, i.is_unique_constraint,
                    i.type_desc, i.filter_definition
             FROM sys.indexes i
             JOIN sys.tables t ON t.object_id = i.object_id
             JOIN sys.schemas s ON s.schema_id = t.schema_id
             WHERE s.name = ? AND i.index_id > 0 AND i.is_hypothetical = 0
             ORDER BY t.name, i.name',
            [$schema],
        ) as $r) {
            $t = (string) $r['tbl'];
            if (!isset($tables[$t])) {
                continue;
            }
            $k = $r['object_id'] . ':' . $r['index_id'];
            $tables[$t]['indexes'][] = [
                'name' => (string) $r['name'],
                'columns' => $cols[$k]['keys'] ?? [],
                'desc' => $cols[$k]['desc'] ?? [],
                'include' => $cols[$k]['include'] ?? [],
                'unique' => (int) $r['is_unique'] === 1,
                'primary' => (int) $r['is_primary_key'] === 1,
                'constraint' => (int) $r['is_primary_key'] === 1 || (int) $r['is_unique_constraint'] === 1,
                'type' => (string) $r['type_desc'],
                'predicate' => $r['filter_definition'] === null ? null : (string) $r['filter_definition'],
            ];
        }
        $fks = [];
        foreach ($this->db->fetchAll(
            'SELECT t.name AS tbl, fk.name, pc.name AS col, OBJECT_NAME(fk.referenced_object_id) AS ref_table
             FROM sys.foreign_keys fk
             JOIN sys.tables t ON t.object_id = fk.parent_object_id
             JOIN sys.schemas s ON s.schema_id = t.schema_id
             JOIN sys.foreign_key_columns fkc ON fkc.constraint_object_id = fk.object_id
             JOIN sys.columns pc ON pc.object_id = fkc.parent_object_id AND pc.column_id = fkc.parent_column_id
             WHERE s.name = ?
             ORDER BY t.name, fk.name, fkc.constraint_column_id',
            [$schema],
        ) as $r) {
            $t = (string) $r['tbl'];
            if (!isset($tables[$t])) {
                continue;
            }
            $n = (string) $r['name'];
            if (!isset($fks[$t][$n])) {
                $fks[$t][$n] = ['name' => $n, 'columns' => [], 'ref_table' => (string) $r['ref_table']];
            }
            $fks[$t][$n]['columns'][] = (string) $r['col'];
        }
        foreach ($fks as $t => $list) {
            $tables[$t]['foreign_keys'] = array_values($list);
        }
        return array_values($tables);
    }

    /**
     * sys.dm_db_index_usage_stats (VIEW SERVER STATE / VIEW DATABASE STATE): seeks + scans + lookups
     * since the instance started; an index without a row was not used since then.
     */
    public function indexUsage(): array
    {
        try {
            $rows = $this->db->fetchAll(
                'SELECT t.name AS t, i.name AS i,
                        ISNULL(u.user_seeks, 0) + ISNULL(u.user_scans, 0) + ISNULL(u.user_lookups, 0) AS n
                 FROM sys.indexes i
                 JOIN sys.tables t ON t.object_id = i.object_id
                 JOIN sys.schemas s ON s.schema_id = t.schema_id
                 LEFT JOIN sys.dm_db_index_usage_stats u
                        ON u.database_id = DB_ID() AND u.object_id = i.object_id AND u.index_id = i.index_id
                 WHERE s.name = ? AND i.index_id > 0 AND i.is_hypothetical = 0 AND i.name IS NOT NULL',
                [$this->db->schemaName()],
            );
        } catch (\PDOException $e) {
            return SqlSrvDriver::indexUsageResult(false, 'no_privilege', 'dm_db_index_usage_stats');
        }
        $since = null;
        try {
            $since = $this->db->fetchValue(
                "SELECT CONVERT(varchar(19), DATEADD(second, DATEDIFF(second, GETDATE(), GETUTCDATE()), sqlserver_start_time), 126) + 'Z'
                 FROM sys.dm_os_sys_info",
            );
        } catch (\PDOException $e) {
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['table' => (string) $r['t'], 'index' => (string) $r['i'], 'scans' => (int) $r['n']];
        }
        return SqlSrvDriver::indexUsageResult(true, null, 'dm_db_index_usage_stats', $since === null ? null : (string) $since, true, $out);
    }

    public function listRoutines(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT o.name, o.type,
                    (SELECT TYPE_NAME(p.user_type_id) FROM sys.parameters p WHERE p.object_id = o.object_id AND p.parameter_id = 0) AS returns,
                    USER_NAME(OBJECTPROPERTY(o.object_id, 'OwnerId')) AS definer
             FROM sys.objects o JOIN sys.schemas s ON s.schema_id = o.schema_id
             WHERE s.name = ? AND o.type IN ('P', 'FN', 'IF', 'TF') AND o.is_ms_shipped = 0
             ORDER BY o.name",
            [$this->db->schemaName()],
        );
        $out = [];
        foreach ($rows as $r) {
            $type = trim((string) $r['type']);
            $out[] = [
                'name' => $r['name'],
                'type' => $type === 'P' ? 'PROCEDURE' : 'FUNCTION',
                'returns' => $type === 'P' ? null : ($type === 'FN' ? $r['returns'] : 'TABLE'),
                'definer' => $r['definer'],
            ];
        }
        return $out;
    }

    public function listTriggers(): array
    {
        return $this->triggerRows(null);
    }

    public function tableInfo(string $table): array
    {
        $oid = $this->objectId($table);
        $type = trim((string) $this->db->fetchValue('SELECT type FROM sys.objects WHERE object_id = ?', [$oid]));
        $rawIdx = $this->rawIndexes($oid);
        $indexes = [];
        $pk = [];
        foreach ($rawIdx as $i) {
            $cols = array_column($i['keys'], 'name');
            if ($i['is_primary_key']) {
                $pk = $cols;
            }
            $indexes[] = [
                'name' => $i['name'],
                'columns' => $cols,
                'unique' => (bool) $i['is_unique'],
                'primary' => (bool) $i['is_primary_key'],
                'type' => $i['type_desc'],
            ];
        }
        $columns = [];
        foreach ($this->rawColumns($oid) as $c) {
            $len = self::lengthOf((string) $c['type'], (int) $c['max_length'], (int) $c['precision'], (int) $c['scale']);
            [$kind, $default] = $this->classifyDefault($c['default_def']);
            $extra = null;
            if ($c['is_identity']) {
                $extra = 'IDENTITY(' . $c['seed'] . ',' . $c['incr'] . ')';
            }
            $generated = $c['is_computed'] ? self::stripParens((string) $c['computed_def']) : null;
            if ($generated !== null) {
                $extra = 'AS (' . $generated . ')' . ($c['is_persisted'] ? ' PERSISTED' : '');
            }
            $columns[] = [
                'name' => $c['name'],
                'type' => $c['type'],
                'full_type' => $c['type'] . ($len !== null ? '(' . $len . ')' : ''),
                'length' => $len,
                'unsigned' => false,
                'nullable' => (bool) $c['is_nullable'],
                'default' => $default,
                'default_kind' => $kind,
                'auto_increment' => (bool) $c['is_identity'],
                'primary' => in_array($c['name'], $pk, true),
                'comment' => $c['comment'],
                'collation' => ($c['collation_name'] !== null && $c['collation_name'] !== $c['db_collation']) ? $c['collation_name'] : null,
                'extra' => $extra,
                'generated' => $generated,
                'read_only' => $c['type'] === 'timestamp', // rowversion: written by the server only
            ];
        }
        $meta = $this->db->fetchOne(
            "SELECT CAST(ep.value AS nvarchar(max)) AS comment,
                    (SELECT SUM(p.rows) FROM sys.partitions p WHERE p.object_id = ? AND p.index_id IN (0, 1)) AS row_count,
                    CASE WHEN OBJECTPROPERTY(?, 'TableHasIdentity') = 1
                         THEN CAST(IDENT_CURRENT(?) AS bigint) + (SELECT CASE WHEN ic.last_value IS NULL THEN 0 ELSE CAST(ic.increment_value AS bigint) END
                                                                   FROM sys.identity_columns ic WHERE ic.object_id = ?) END AS ai
             FROM (SELECT 1 AS x) d
             LEFT JOIN sys.extended_properties ep ON ep.class = 1 AND ep.major_id = ? AND ep.minor_id = 0 AND ep.name = 'MS_Description'",
            [$oid, $oid, $this->db->quoteTable($table), $oid, $oid],
        ) ?? [];
        $triggers = [];
        foreach ($this->triggerRows($oid) as $t) {
            unset($t['table']);
            $triggers[] = $t;
        }
        return [
            'name' => $table,
            'type' => $type === 'V' ? 'view' : 'table',
            'columns' => $columns,
            'indexes' => $indexes,
            'foreign_keys' => $this->rawForeignKeys($oid, false),
            'referenced_by' => $this->rawForeignKeys($oid, true),
            'triggers' => $triggers,
            'options' => [
                'engine' => null,
                'collation' => null,
                'comment' => $meta['comment'] ?? null,
                'rows' => isset($meta['row_count']) ? (int) $meta['row_count'] : null,
                'auto_increment' => isset($meta['ai']) ? (int) $meta['ai'] : null,
            ],
        ];
    }

    public function triggerRows(?int $parentId): array
    {
        $sql = "SELECT t.object_id, t.name, OBJECT_NAME(t.parent_id) AS tbl, t.is_instead_of_trigger,
                       OBJECT_DEFINITION(t.object_id) AS def
                FROM sys.triggers t JOIN sys.objects p ON p.object_id = t.parent_id
                JOIN sys.schemas s ON s.schema_id = p.schema_id
                WHERE t.parent_class = 1 AND ";
        $params = [];
        if ($parentId !== null) {
            $sql .= 't.parent_id = ?';
            $params[] = $parentId;
        } else {
            $sql .= 's.name = ?';
            $params[] = $this->db->schemaName();
        }
        $rows = $this->db->fetchAll($sql . ' ORDER BY tbl, t.name', $params);
        $events = [];
        foreach ($this->db->fetchAll('SELECT object_id, type_desc FROM sys.trigger_events') as $e) {
            $events[(int) $e['object_id']][] = $e['type_desc'];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'name' => $r['name'],
                'table' => $r['tbl'],
                'timing' => $r['is_instead_of_trigger'] ? 'INSTEAD OF' : 'AFTER',
                'event' => implode(' OR ', $events[(int) $r['object_id']] ?? []),
                'statement' => $r['def'],
            ];
        }
        return $out;
    }

    public function rawColumns(int $oid): array
    {
        return $this->db->fetchAll(
            "SELECT c.column_id, c.name, TYPE_NAME(c.user_type_id) AS type, c.max_length, c.precision, c.scale,
                    c.is_nullable, c.is_identity, c.is_computed, c.is_sparse, cc.definition AS computed_def, cc.is_persisted,
                    dc.definition AS default_def, dc.name AS default_name, c.collation_name,
                    CAST(DATABASEPROPERTYEX(DB_NAME(), 'Collation') AS nvarchar(128)) AS db_collation,
                    CAST(ep.value AS nvarchar(max)) AS comment,
                    CAST(ic.seed_value AS bigint) AS seed, CAST(ic.increment_value AS bigint) AS incr
             FROM sys.columns c
             LEFT JOIN sys.default_constraints dc ON dc.object_id = c.default_object_id
             LEFT JOIN sys.computed_columns cc ON cc.object_id = c.object_id AND cc.column_id = c.column_id
             LEFT JOIN sys.identity_columns ic ON ic.object_id = c.object_id AND ic.column_id = c.column_id
             LEFT JOIN sys.extended_properties ep ON ep.class = 1 AND ep.major_id = c.object_id
                  AND ep.minor_id = c.column_id AND ep.name = 'MS_Description'
             WHERE c.object_id = ?
             ORDER BY c.column_id",
            [$oid],
        );
    }

    public function rawIndexes(int $oid): array
    {
        $idx = $this->db->fetchAll(
            'SELECT index_id, name, is_unique, is_primary_key, is_unique_constraint, type_desc, filter_definition
             FROM sys.indexes WHERE object_id = ? AND index_id > 0 AND is_hypothetical = 0
             ORDER BY is_primary_key DESC, name',
            [$oid],
        );
        $cols = [];
        foreach ($this->db->fetchAll(
            'SELECT ic.index_id, c.name, ic.is_descending_key, ic.is_included_column
             FROM sys.index_columns ic JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
             WHERE ic.object_id = ? ORDER BY ic.index_id, ic.is_included_column, ic.key_ordinal, ic.index_column_id',
            [$oid],
        ) as $c) {
            $key = $c['is_included_column'] ? 'include' : 'keys';
            $cols[(int) $c['index_id']][$key][] = ['name' => $c['name'], 'desc' => (bool) $c['is_descending_key']];
        }
        foreach ($idx as &$i) {
            $i['keys'] = $cols[(int) $i['index_id']]['keys'] ?? [];
            $i['include'] = $cols[(int) $i['index_id']]['include'] ?? [];
        }
        unset($i);
        return $idx;
    }

    /**
     * Parts of a table that its CREATE TABLE statement here does not contain.
     * @return array<int,array{type:string,name:string}>
     */
    public function specialFeatures(int $oid): array
    {
        return $this->db->fetchAll(
            "SELECT 'index (' + LOWER(type_desc) COLLATE DATABASE_DEFAULT + ')' AS type, name FROM sys.indexes
             WHERE object_id = $oid AND index_id > 0 AND is_hypothetical = 0
               AND type_desc NOT IN ('CLUSTERED', 'NONCLUSTERED', 'SPATIAL', 'CLUSTERED COLUMNSTORE', 'NONCLUSTERED COLUMNSTORE')
             UNION ALL SELECT 'partitioning', ds.name FROM sys.indexes i JOIN sys.partition_schemes ds ON ds.data_space_id = i.data_space_id
             WHERE i.object_id = $oid AND i.index_id < 2
             UNION ALL SELECT 'compression', MAX(LOWER(data_compression_desc)) COLLATE DATABASE_DEFAULT FROM sys.partitions
             WHERE object_id = $oid AND index_id < 2 AND data_compression IN (1, 2) HAVING COUNT(*) > 0
             UNION ALL SELECT 'data mask of column', name FROM sys.masked_columns WHERE object_id = $oid AND is_masked = 1
             UNION ALL SELECT 'system versioning', name FROM sys.tables WHERE object_id = $oid AND temporal_type = 2
             UNION ALL SELECT '" . self::DISABLED_CONSTRAINT . "', name FROM sys.check_constraints WHERE parent_object_id = $oid AND is_disabled = 1
             UNION ALL SELECT '" . self::DISABLED_CONSTRAINT . "', name FROM sys.foreign_keys WHERE parent_object_id = $oid AND is_disabled = 1
             ORDER BY 1, 2",
        );
    }

    public function rawForeignKeys(int $oid, bool $incoming): array
    {
        $rows = $this->db->fetchAll(
            'SELECT fk.object_id AS id, fk.name, OBJECT_SCHEMA_NAME(fk.parent_object_id) AS src_schema,
                    OBJECT_NAME(fk.parent_object_id) AS src_table,
                    OBJECT_SCHEMA_NAME(fk.referenced_object_id) AS ref_schema, OBJECT_NAME(fk.referenced_object_id) AS ref_table,
                    fk.delete_referential_action_desc AS on_delete, fk.update_referential_action_desc AS on_update,
                    pc.name AS col, rc.name AS ref_col
             FROM sys.foreign_keys fk
             JOIN sys.foreign_key_columns fkc ON fkc.constraint_object_id = fk.object_id
             JOIN sys.columns pc ON pc.object_id = fkc.parent_object_id AND pc.column_id = fkc.parent_column_id
             JOIN sys.columns rc ON rc.object_id = fkc.referenced_object_id AND rc.column_id = fkc.referenced_column_id
             WHERE ' . ($incoming ? 'fk.referenced_object_id' : 'fk.parent_object_id') . ' = ?
             ORDER BY fk.name, fkc.constraint_column_id',
            [$oid],
        );
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            if (!isset($out[$id])) {
                $out[$id] = [
                    'name' => $r['name'],
                    'columns' => [],
                    'ref_schema' => $r['ref_schema'],
                    'ref_table' => $r['ref_table'],
                    'ref_columns' => [],
                    'on_delete' => str_replace('_', ' ', (string) $r['on_delete']),
                    'on_update' => str_replace('_', ' ', (string) $r['on_update']),
                ];
                if ($incoming) {
                    $out[$id]['table'] = $r['src_table'];
                    $out[$id]['schema'] = $r['src_schema'];
                }
            }
            $out[$id]['columns'][] = $r['col'];
            $out[$id]['ref_columns'][] = $r['ref_col'];
        }
        return array_values($out);
    }

    private function classifyDefault(?string $def): array
    {
        if ($def === null) {
            return ['none', null];
        }
        $e = self::stripParens($def);
        if (strcasecmp($e, 'NULL') === 0) {
            return ['null', null];
        }
        if (preg_match("/^N?'((?:[^']|'')*)'$/s", $e, $m)) {
            return ['value', str_replace("''", "'", $m[1])];
        }
        if (preg_match('/^-?\d+(\.\d+)?$/', $e)) {
            return ['value', $e];
        }
        return ['expression', $e];
    }

    /** Length string for a sys.columns row. */
    public static function lengthOf(string $type, int $maxLength, int $precision, int $scale): ?string
    {
        $t = strtolower($type);
        if (in_array($t, ['varchar', 'char', 'varbinary', 'binary'], true)) {
            return $maxLength === -1 ? 'max' : (string) $maxLength;
        }
        if (in_array($t, ['nvarchar', 'nchar'], true)) {
            return $maxLength === -1 ? 'max' : (string) intdiv($maxLength, 2);
        }
        if (in_array($t, ['decimal', 'numeric'], true)) {
            return $precision . ',' . $scale;
        }
        if (in_array($t, ['datetime2', 'time', 'datetimeoffset'], true)) {
            return (string) $scale;
        }
        return null;
    }

    /** Strip the redundant parentheses SQL Server stores around default/computed definitions. */
    public static function stripParens(string $expr): string
    {
        $expr = trim($expr);
        while (strlen($expr) >= 2 && $expr[0] === '(' && substr($expr, -1) === ')') {
            $depth = 0;
            $balanced = true;
            // parentheses inside literals and quoted names do not count
            $code = (string) preg_replace_callback("/'[^']*'|\[(?:[^\]]|\]\])*\]/", static fn(array $m): string => str_repeat('_', strlen($m[0])), $expr);
            $len = strlen($code);
            for ($i = 0; $i < $len; $i++) {
                if ($code[$i] === '(') {
                    $depth++;
                } elseif ($code[$i] === ')') {
                    $depth--;
                    if ($depth === 0 && $i < $len - 1) {
                        $balanced = false;
                        break;
                    }
                }
            }
            if (!$balanced) {
                break;
            }
            $expr = trim(substr($expr, 1, -1));
        }
        return $expr;
    }

    public function objectId(string $table): int
    {
        $id = $this->db->fetchValue('SELECT OBJECT_ID(?)', [$this->db->quoteTable($table)]);
        if ($id === null) {
            throw $this->db->notFound('Object "' . $this->db->schemaName() . '.' . $table . '"');
        }
        return (int) $id;
    }
}
