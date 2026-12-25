<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;

/** Reads tables, indexes, foreign keys and stored objects of the current schema from pg_catalog. */
final class PgSqlCatalog
{
    /**
     * Condition on pg_constraint "c": not one of the extra rows a foreign key to a partitioned table has
     * for each partition. Created as well, they would allow only values that are in every partition.
     */
    public const IS_OWN_CONSTRAINT = 'NOT EXISTS (SELECT 1 FROM pg_depend pd JOIN pg_constraint pc ON pc.oid = pd.refobjid
        WHERE pd.classid = \'pg_constraint\'::regclass AND pd.refclassid = pd.classid AND pd.objid = c.oid AND pc.conrelid = c.conrelid)';

    private PgSqlDriver $db;

    public function __construct(PgSqlDriver $db)
    {
        $this->db = $db;
    }

    public function listTables(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT c.relname AS name, c.relkind,
                    CASE WHEN c.relkind IN ('r','p','m') AND c.reltuples >= 0 THEN c.reltuples::bigint END AS rows,
                    CASE WHEN c.relkind IN ('r','p','m') THEN pg_table_size(c.oid) END AS data_size,
                    CASE WHEN c.relkind IN ('r','p','m') THEN pg_indexes_size(c.oid) END AS index_size,
                    obj_description(c.oid, 'pg_class') AS comment,
                    GREATEST(s.last_vacuum, s.last_autovacuum, s.last_analyze, s.last_autoanalyze) AS updated
             FROM pg_class c
             JOIN pg_namespace n ON n.oid = c.relnamespace
             LEFT JOIN pg_stat_user_tables s ON s.relid = c.oid
             WHERE n.nspname = ? AND c.relkind IN ('r','p','v','m','f') AND NOT c.relispartition
             ORDER BY c.relname",
            [$this->db->schemaName()],
        );
        $kinds = ['p' => 'partitioned', 'm' => 'materialized view', 'f' => 'foreign table'];
        $out = [];
        foreach ($rows as $r) {
            $kind = (string) $r['relkind'];
            $out[] = [
                'name' => $r['name'],
                'type' => in_array($kind, ['v', 'm'], true) ? 'view' : 'table',
                'rows' => $r['rows'] === null ? null : (int) $r['rows'],
                'data_size' => $r['data_size'] === null ? null : (int) $r['data_size'],
                'index_size' => $r['index_size'] === null ? null : (int) $r['index_size'],
                'free_size' => null, // needs the pgstattuple extension (full scan)
                'engine' => $kinds[$kind] ?? null,
                'collation' => null,
                'comment' => $r['comment'],
                'auto_increment' => null,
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
            "SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relkind IN ('r','p') AND NOT c.relispartition ORDER BY c.relname",
            [$schema],
        ) as $r) {
            $tables[(string) $r['name']] = ['name' => (string) $r['name'], 'indexes' => [], 'foreign_keys' => []];
        }
        $cols = "CASE WHEN ix.indkey[s.i - 1] <> 0
                      THEN (SELECT attname FROM pg_attribute WHERE attrelid = ix.indrelid AND attnum = ix.indkey[s.i - 1])
                      ELSE pg_get_indexdef(ix.indexrelid, s.i, true) END";
        // collation and operator class where they are not the default: they decide which queries the index serves
        $operators = "concat_ws(' ',
                (SELECT 'COLLATE ' || quote_ident(co.collname) FROM pg_collation co WHERE co.oid = ix.indcollation[s.i - 1]
                  AND co.oid <> COALESCE((SELECT attcollation FROM pg_attribute WHERE attrelid = ix.indrelid AND attnum = ix.indkey[s.i - 1]), 100)),
                (SELECT oc.opcname FROM pg_opclass oc WHERE oc.oid = ix.indclass[s.i - 1] AND NOT oc.opcdefault))";
        $keyCount = $this->db->pgVersion() >= 110000 ? 'ix.indnkeyatts' : 'ix.indnatts';
        $nullsNotDistinct = $this->db->pgVersion() >= 150000 ? 'ix.indnullsnotdistinct' : 'false';
        foreach ($this->db->fetchAll(
            "SELECT t.relname AS tbl, i.relname AS name, ix.indisunique AS uniq, ix.indisprimary AS prim, am.amname AS method,
                    pg_get_expr(ix.indpred, ix.indrelid, true) AS predicate,
                    EXISTS (SELECT 1 FROM pg_constraint k WHERE k.conindid = ix.indexrelid AND k.conrelid = ix.indrelid
                                                          AND k.contype IN ('p','u','x')) AS is_constraint,
                    ix.indisvalid AS is_valid, $nullsNotDistinct AS nulls_not_distinct,
                    (SELECT json_agg($cols ORDER BY s.i) FROM generate_series(1, $keyCount) AS s(i)) AS cols,
                    (SELECT json_agg($operators ORDER BY s.i) FROM generate_series(1, $keyCount) AS s(i)) AS operators,
                    (SELECT json_agg((ix.indoption[s.i - 1] & 1) = 1 ORDER BY s.i) FROM generate_series(1, $keyCount) AS s(i)) AS descs,
                    (SELECT json_agg(CASE ix.indoption[s.i - 1] & 3 WHEN 1 THEN 'NULLS LAST' WHEN 2 THEN 'NULLS FIRST' ELSE '' END ORDER BY s.i)
                     FROM generate_series(1, $keyCount) AS s(i)) AS nulls,
                    (SELECT json_agg($cols ORDER BY s.i) FROM generate_series($keyCount + 1, ix.indnatts) AS s(i)) AS incl
             FROM pg_index ix
             JOIN pg_class t ON t.oid = ix.indrelid
             JOIN pg_namespace n ON n.oid = t.relnamespace
             JOIN pg_class i ON i.oid = ix.indexrelid
             JOIN pg_am am ON am.oid = i.relam
             WHERE n.nspname = ? AND t.relkind IN ('r','p') AND NOT t.relispartition
             ORDER BY t.relname, i.relname",
            [$schema],
        ) as $r) {
            $t = (string) $r['tbl'];
            if (!isset($tables[$t])) {
                continue;
            }
            $tables[$t]['indexes'][] = [
                'name' => (string) $r['name'],
                'columns' => array_map('strval', self::jsonList($r['cols'])),
                'operators' => array_map('strval', self::jsonList($r['operators'])),
                'desc' => array_map('boolval', self::jsonList($r['descs'])),
                'nulls' => array_map('strval', self::jsonList($r['nulls'])),
                'nulls_not_distinct' => (bool) $r['nulls_not_distinct'],
                'include' => array_map('strval', self::jsonList($r['incl'])),
                'unique' => (bool) $r['uniq'],
                'primary' => (bool) $r['prim'],
                'constraint' => (bool) $r['is_constraint'],
                'type' => (string) $r['method'],
                'predicate' => $r['predicate'] === null ? null : (string) $r['predicate'],
                'opaque' => !$r['is_valid'], // left by a failed CREATE INDEX CONCURRENTLY: serves no query
            ];
        }
        foreach ($this->db->fetchAll(
            "SELECT t.relname AS tbl, c.conname AS name, rt.relname AS ref_table,
                    (SELECT json_agg(a.attname ORDER BY k.ord) FROM unnest(c.conkey) WITH ORDINALITY AS k(attnum, ord)
                     JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.attnum) AS cols
             FROM pg_constraint c
             JOIN pg_class t ON t.oid = c.conrelid
             JOIN pg_namespace n ON n.oid = t.relnamespace
             JOIN pg_class rt ON rt.oid = c.confrelid
             WHERE c.contype = 'f' AND n.nspname = ? AND NOT t.relispartition AND " . self::IS_OWN_CONSTRAINT . "
             ORDER BY t.relname, c.conname",
            [$schema],
        ) as $r) {
            $t = (string) $r['tbl'];
            if (isset($tables[$t])) {
                $tables[$t]['foreign_keys'][] = [
                    'name' => (string) $r['name'],
                    'columns' => array_map('strval', self::jsonList($r['cols'])),
                    'ref_table' => (string) $r['ref_table'],
                ];
            }
        }
        return array_values($tables);
    }

    /**
     * pg_stat_user_indexes.idx_scan; the window starts at pg_stat_database.stats_reset (null = never reset).
     * The cumulative statistics survive clean restarts.
     */
    public function indexUsage(): array
    {
        try {
            $track = strtolower((string) $this->db->fetchValue("SELECT current_setting('track_counts')"));
            if ($track === 'off') {
                return PgSqlDriver::indexUsageResult(false, 'disabled', 'pg_stat_user_indexes');
            }
            $rows = $this->db->fetchAll(
                'SELECT relname AS t, indexrelname AS i, idx_scan AS n FROM pg_stat_user_indexes WHERE schemaname = ?',
                [$this->db->schemaName()],
            );
            $reset = $this->db->fetchValue(
                "SELECT to_char(stats_reset AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"')
                 FROM pg_stat_database WHERE datname = current_database()",
            );
        } catch (\PDOException $e) {
            return PgSqlDriver::indexUsageResult(false, 'no_privilege', 'pg_stat_user_indexes');
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['table' => (string) $r['t'], 'index' => (string) $r['i'], 'scans' => (int) $r['n']];
        }
        return PgSqlDriver::indexUsageResult(true, null, 'pg_stat_user_indexes', $reset === null ? null : (string) $reset, false, $out);
    }

    public function listRoutines(): array
    {
        $kindExpr = $this->db->pgVersion() >= 110000
            ? "p.prokind"
            : "CASE WHEN p.proisagg THEN 'a' WHEN p.proiswindow THEN 'w' ELSE 'f' END";
        $rows = $this->db->fetchAll(
            "SELECT p.proname AS name, $kindExpr AS kind,
                    pg_get_function_identity_arguments(p.oid) AS args,
                    pg_get_function_result(p.oid) AS returns,
                    pg_get_userbyid(p.proowner) AS definer,
                    l.lanname AS language
             FROM pg_proc p
             JOIN pg_namespace n ON n.oid = p.pronamespace
             JOIN pg_language l ON l.oid = p.prolang
             WHERE n.nspname = ?
               AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass
                               AND d.objid = p.oid AND d.deptype = 'e')
             ORDER BY p.proname, 3",
            [$this->db->schemaName()],
        );
        $out = [];
        foreach ($rows as $r) {
            if (!in_array($r['kind'], ['f', 'p'], true)) {
                continue; // aggregates / window functions
            }
            $out[] = [
                'name' => $r['name'],
                'type' => $r['kind'] === 'p' ? 'PROCEDURE' : 'FUNCTION',
                'returns' => $r['kind'] === 'p' ? null : $r['returns'],
                'definer' => $r['definer'],
                'arguments' => $r['args'],
                'signature' => $r['name'] . '(' . $r['args'] . ')',
                'language' => $r['language'],
            ];
        }
        return $out;
    }

    public function listTriggers(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT t.tgname AS name, c.relname AS tbl, t.tgtype, pg_get_triggerdef(t.oid, true) AS def
             FROM pg_trigger t
             JOIN pg_class c ON c.oid = t.tgrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND NOT t.tgisinternal
             ORDER BY c.relname, t.tgname',
            [$this->db->schemaName()],
        );
        $out = [];
        foreach ($rows as $r) {
            $t = self::decodeTrigger((int) $r['tgtype']);
            $out[] = [
                'name' => $r['name'],
                'table' => $r['tbl'],
                'timing' => $t['timing'],
                'event' => $t['event'],
                'statement' => $r['def'],
            ];
        }
        return $out;
    }

    public function tableInfo(string $table): array
    {
        $rel = $this->relation($table);
        $oid = $rel['oid'];
        $indexes = $this->indexes($oid);
        $columns = $this->columns($oid, PgSqlDriver::primaryKeyOf(['indexes' => $indexes, 'columns' => []]));
        $meta = $this->db->fetchOne(
            "SELECT obj_description(c.oid, 'pg_class') AS comment,
                    CASE WHEN c.reltuples >= 0 THEN c.reltuples::bigint END AS rows
             FROM pg_class c WHERE c.oid = ?",
            [$oid],
        ) ?? [];
        $kinds = ['r' => 'table', 'p' => 'table', 'f' => 'table', 'v' => 'view', 'm' => 'view'];
        return [
            'name' => $table,
            'type' => $kinds[$rel['relkind']] ?? 'table',
            'columns' => $columns,
            'indexes' => $indexes,
            'foreign_keys' => $this->foreignKeys($oid, false),
            'referenced_by' => $this->foreignKeys($oid, true),
            'triggers' => $this->triggers($oid),
            'options' => [
                'engine' => null,
                'collation' => null,
                'comment' => $meta['comment'] ?? null,
                'rows' => isset($meta['rows']) ? (int) $meta['rows'] : null,
                'auto_increment' => $this->nextAutoIncrement($table, $columns),
            ],
        ];
    }

    private function indexes(int $oid): array
    {
        $nkey = $this->db->pgVersion() >= 110000 ? 'ix.indnkeyatts' : 'ix.indnatts';
        $indexes = [];
        foreach ($this->db->fetchAll(
            "SELECT i.relname AS name, ix.indisunique AS uniq, ix.indisprimary AS prim, am.amname AS method,
                    (SELECT json_agg(CASE WHEN ix.indkey[s.i - 1] <> 0
                                          THEN (SELECT attname FROM pg_attribute WHERE attrelid = ix.indrelid AND attnum = ix.indkey[s.i - 1])
                                          ELSE pg_get_indexdef(ix.indexrelid, s.i, true) END ORDER BY s.i)
                     FROM generate_series(1, $nkey) AS s(i)) AS cols,
                    con.condeferrable, con.condeferred
             FROM pg_index ix
             JOIN pg_class i ON i.oid = ix.indexrelid
             JOIN pg_am am ON am.oid = i.relam
             LEFT JOIN pg_constraint con ON con.conindid = ix.indexrelid AND con.conrelid = ix.indrelid AND con.contype IN ('p', 'u')
             WHERE ix.indrelid = ?
             ORDER BY ix.indisprimary DESC, i.relname",
            [$oid],
        ) as $r) {
            $indexes[] = [
                'name' => $r['name'],
                'columns' => self::jsonList($r['cols']),
                'unique' => (bool) $r['uniq'],
                'primary' => (bool) $r['prim'],
                'type' => strtoupper((string) $r['method']),
                'deferrable' => self::deferrable($r),
            ];
        }
        return $indexes;
    }

    /** @param string[] $pkCols */
    private function columns(int $oid, array $pkCols): array
    {
        $columns = [];
        foreach ($this->rawColumns($oid) as $r) {
            [$type, $length] = self::splitType((string) $r['full_type']);
            $identity = (string) $r['identity'];
            $gen = (string) $r['generated'];
            $expr = $r['default_expr'];
            // a nullable column, or one that shares a sequence, is not what "serial" or an identity would create
            $isSerial = self::isSerialDefault($expr) && $r['notnull'] && $r['owns_sequence'];
            $extra = null;
            $generated = null;
            if ($identity === 'a') {
                $extra = 'GENERATED ALWAYS AS IDENTITY';
            } elseif ($identity === 'd') {
                $extra = 'GENERATED BY DEFAULT AS IDENTITY';
            } elseif ($isSerial) {
                $extra = 'serial: ' . $expr;
            }
            if ($gen !== '') {
                $generated = $expr;
                $expr = null;
                $extra = 'GENERATED ALWAYS AS (' . $generated . ') ' . ($gen === 'v' ? 'VIRTUAL' : 'STORED');
            }
            [$kind, $default] = ($isSerial || $identity !== '') ? ['none', null] : self::classifyDefault($expr);
            if ($kind === 'expression') {
                $default = $expr;
            }
            $columns[] = [
                'name' => $r['name'],
                'type' => $type,
                'full_type' => $r['full_type'],
                'length' => $length,
                'unsigned' => false,
                'nullable' => !$r['notnull'],
                'default' => $default,
                'default_kind' => $kind,
                'auto_increment' => $identity !== '' || $isSerial,
                'primary' => in_array($r['name'], $pkCols, true),
                'comment' => $r['comment'],
                'collation' => $r['collation'],
                'extra' => $extra,
                'generated' => $generated,
            ];
        }
        return $columns;
    }

    /** Foreign keys of the table, or with $incoming those of other tables that reference it. */
    private function foreignKeys(int $oid, bool $incoming): array
    {
        $fks = [];
        foreach ($this->db->fetchAll(
            "SELECT c.conname AS name, c.confupdtype, c.confdeltype, c.condeferrable, c.condeferred,
                    rn.nspname AS ref_schema, rc.relname AS ref_table,
                    sn.nspname AS src_schema, sc.relname AS src_table,
                    (SELECT json_agg(a.attname ORDER BY k.ord) FROM unnest(c.conkey) WITH ORDINALITY AS k(attnum, ord)
                     JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.attnum) AS cols,
                    (SELECT json_agg(a.attname ORDER BY k.ord) FROM unnest(c.confkey) WITH ORDINALITY AS k(attnum, ord)
                     JOIN pg_attribute a ON a.attrelid = c.confrelid AND a.attnum = k.attnum) AS ref_cols
             FROM pg_constraint c
             JOIN pg_class rc ON rc.oid = c.confrelid JOIN pg_namespace rn ON rn.oid = rc.relnamespace
             JOIN pg_class sc ON sc.oid = c.conrelid JOIN pg_namespace sn ON sn.oid = sc.relnamespace
             WHERE c.contype = 'f' AND c." . ($incoming ? 'confrelid' : 'conrelid') . " = ?" . ($incoming ? '' : ' AND ' . self::IS_OWN_CONSTRAINT) . "
             ORDER BY c.conname",
            [$oid],
        ) as $r) {
            $fk = [
                'name' => $r['name'],
                'columns' => self::jsonList($r['cols']),
                'ref_schema' => $r['ref_schema'],
                'ref_table' => $r['ref_table'],
                'ref_columns' => self::jsonList($r['ref_cols']),
                'on_delete' => self::actionName($r['confdeltype']),
                'on_update' => self::actionName($r['confupdtype']),
                'deferrable' => self::deferrable($r),
            ];
            if ($incoming) {
                $fk['table'] = $r['src_table'];
                $fk['schema'] = $r['src_schema'];
            }
            $fks[] = $fk;
        }
        return $fks;
    }

    /** Clause of a constraint checked at the end of the transaction, null for an ordinary one. */
    private static function deferrable(array $constraint): ?string
    {
        if (empty($constraint['condeferrable'])) {
            return null;
        }
        return 'DEFERRABLE' . (!empty($constraint['condeferred']) ? ' INITIALLY DEFERRED' : '');
    }

    private function triggers(int $oid): array
    {
        $triggers = [];
        foreach ($this->db->fetchAll(
            'SELECT tgname, tgtype, pg_get_triggerdef(oid, true) AS def FROM pg_trigger
             WHERE tgrelid = ? AND NOT tgisinternal ORDER BY tgname',
            [$oid],
        ) as $r) {
            $t = self::decodeTrigger((int) $r['tgtype']);
            $triggers[] = ['name' => $r['tgname'], 'timing' => $t['timing'], 'event' => $t['event'], 'statement' => $r['def']];
        }
        return $triggers;
    }

    /** Next value of the first identity/serial column; null without one or without privileges on its sequence. */
    private function nextAutoIncrement(string $table, array $columns): ?int
    {
        $index = array_search(true, array_column($columns, 'auto_increment'), true);
        if ($index === false) {
            return null;
        }
        try {
            $seq = $this->db->fetchValue('SELECT pg_get_serial_sequence(?, ?)', [$this->db->quoteTable($table), $columns[$index]['name']]);
            if ($seq === null) {
                return null;
            }
            $state = $this->db->fetchOne('SELECT last_value, is_called FROM ' . self::sequenceIdentifier((string) $seq));
            return $state === null ? null : (int) $state['last_value'] + ($state['is_called'] ? 1 : 0);
        } catch (\PDOException $e) {
            return null;
        }
    }

    /** oid of a relation in the current schema, or not_found. */
    public function relation(string $table): array
    {
        $row = $this->db->fetchOne(
            'SELECT c.oid, c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ?',
            [$this->db->schemaName(), $table],
        );
        if ($row === null) {
            throw ApiException::notFound('Table "' . $table . '" not found in schema "' . $this->db->schemaName() . '"');
        }
        return ['oid' => (int) $row['oid'], 'relkind' => (string) $row['relkind']];
    }

    /** Raw column rows from pg_attribute. */
    public function rawColumns(int $oid): array
    {
        $generated = $this->db->pgVersion() >= 120000 ? 'a.attgenerated' : "''::text";
        return $this->db->fetchAll(
            "SELECT a.attnum, a.attname AS name, format_type(a.atttypid, a.atttypmod) AS full_type,
                    t.typname, t.typtype, a.attnotnull AS notnull, pg_get_expr(d.adbin, d.adrelid) AS default_expr,
                    a.attidentity AS identity, $generated AS generated,
                    col_description(a.attrelid, a.attnum) AS comment,
                    CASE WHEN a.attcollation <> t.typcollation THEN co.collname END AS collation,
                    EXISTS (SELECT 1 FROM pg_depend dep WHERE dep.classid = 'pg_class'::regclass AND dep.refclassid = 'pg_class'::regclass
                            AND dep.refobjid = a.attrelid AND dep.refobjsubid = a.attnum AND dep.deptype = 'a') AS owns_sequence
             FROM pg_attribute a
             JOIN pg_type t ON t.oid = a.atttypid
             LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
             LEFT JOIN pg_collation co ON co.oid = a.attcollation
             WHERE a.attrelid = ? AND a.attnum > 0 AND NOT a.attisdropped
             ORDER BY a.attnum",
            [$oid],
        );
    }

    /**
     * Sequences of the current schema with their options, the column that owns them (serial or
     * identity) and the tables whose defaults use them.
     * @return array<int,array{name:string,type:string,increment:string,start:string,min:string,max:string,cache:string,
     *   cycle:bool,default_range:bool,table:?string,column:?string,identity:bool,used_by:string[]}>
     */
    public function sequences(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT c.relname AS name, format_type(s.seqtypid, NULL) AS type, s.seqincrement AS increment, s.seqstart AS start,
                    s.seqmin AS min, s.seqmax AS max, s.seqcache AS cache, s.seqcycle AS cycle,
                    s.seqmin = 1 AND s.seqmax = CASE s.seqtypid WHEN 'int2'::regtype THEN 32767 WHEN 'int4'::regtype THEN 2147483647
                                                ELSE 9223372036854775807 END AS default_range,
                    t.relname AS table, a.attname AS column, COALESCE(a.attnotnull, false) AS notnull, COALESCE(d.deptype = 'i', false) AS identity,
                    (SELECT json_agg(DISTINCT u.relname) FROM pg_depend ud
                     JOIN pg_attrdef ad ON ad.oid = ud.objid JOIN pg_class u ON u.oid = ad.adrelid
                     WHERE ud.classid = 'pg_attrdef'::regclass AND ud.refclassid = 'pg_class'::regclass AND ud.refobjid = c.oid) AS used_by
             FROM pg_sequence s
             JOIN pg_class c ON c.oid = s.seqrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             LEFT JOIN pg_depend d ON d.classid = 'pg_class'::regclass AND d.objid = c.oid
                  AND d.refclassid = 'pg_class'::regclass AND d.refobjsubid > 0 AND d.deptype IN ('a', 'i')
             LEFT JOIN pg_class t ON t.oid = d.refobjid AND t.relnamespace = c.relnamespace
             LEFT JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = d.refobjsubid
             WHERE n.nspname = ? AND NOT EXISTS (SELECT 1 FROM pg_depend e
                   WHERE e.classid = 'pg_class'::regclass AND e.objid = c.oid AND e.deptype = 'e')
             ORDER BY c.relname",
            [$this->db->schemaName()],
        );
        foreach ($rows as &$row) {
            $row['used_by'] = self::jsonList($row['used_by']);
        }
        unset($row);
        return $rows;
    }

    /** Enum types of the current schema. @return array<int,array{name:string,labels:string[],used_by:string[]}> */
    public function enums(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT t.typname AS name,
                    (SELECT json_agg(e.enumlabel ORDER BY e.enumsortorder) FROM pg_enum e WHERE e.enumtypid = t.oid) AS labels,
                    (SELECT json_agg(DISTINCT c.relname) FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid
                     WHERE a.atttypid IN (t.oid, t.typarray) AND NOT a.attisdropped) AS used_by
             FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace
             WHERE t.typtype = 'e' AND n.nspname = ? AND NOT EXISTS (SELECT 1 FROM pg_depend d
                   WHERE d.classid = 'pg_type'::regclass AND d.objid = t.oid AND d.deptype = 'e')
             ORDER BY t.typname",
            [$this->db->schemaName()],
        );
        return array_map(static fn(array $r): array => [
            'name' => (string) $r['name'],
            'labels' => self::jsonList($r['labels']),
            'used_by' => self::jsonList($r['used_by']),
        ], $rows);
    }

    public static function isSerialDefault(?string $expr): bool
    {
        return $expr !== null && stripos($expr, 'nextval(') === 0;
    }

    /** Classify a pg default expression into [kind, value]. */
    private static function classifyDefault(?string $expr): array
    {
        if ($expr === null) {
            return ['none', null];
        }
        if (preg_match('/^NULL(::[\w\s".\[\]()]+)?$/i', $expr)) {
            return ['null', null];
        }
        if (preg_match("/^'((?:[^']|'')*)'(::[\\w\\s\".\\[\\]()]+)?$/s", $expr, $m)) {
            return ['value', str_replace("''", "'", $m[1])];
        }
        if (preg_match('/^\(?(-?\d+(\.\d+)?)\)?(::[\w\s".]+)?$/', $expr, $m)) {
            return ['value', $m[1]];
        }
        if (preg_match('/^(true|false)$/i', $expr)) {
            return ['value', strtolower($expr)];
        }
        return ['expression', $expr];
    }

    /** Split "character varying(20)[]" into ["character varying[]", "20"]. */
    private static function splitType(string $fullType): array
    {
        if (preg_match('/^(.*?)\(([^)]*)\)(.*)$/', $fullType, $m)) {
            $type = trim(preg_replace('/\s+/', ' ', $m[1] . $m[3]));
            $type = str_replace(' [', '[', $type);
            return [$type, $m[2]];
        }
        return [$fullType, null];
    }

    private static function actionName(?string $code): ?string
    {
        $map = ['a' => 'NO ACTION', 'r' => 'RESTRICT', 'c' => 'CASCADE', 'n' => 'SET NULL', 'd' => 'SET DEFAULT'];
        return $code !== null && isset($map[$code]) ? $map[$code] : null;
    }

    /** Decode pg_trigger.tgtype bit mask. */
    private static function decodeTrigger(int $type): array
    {
        $timing = ($type & 2) ? 'BEFORE' : (($type & 64) ? 'INSTEAD OF' : 'AFTER');
        $events = [];
        if ($type & 4) {
            $events[] = 'INSERT';
        }
        if ($type & 16) {
            $events[] = 'UPDATE';
        }
        if ($type & 8) {
            $events[] = 'DELETE';
        }
        if ($type & 32) {
            $events[] = 'TRUNCATE';
        }
        return ['timing' => $timing, 'event' => implode(' OR ', $events), 'level' => ($type & 1) ? 'ROW' : 'STATEMENT'];
    }

    /**
     * pg_get_serial_sequence() returns an already quoted, qualified name; it is still re-validated
     * before use in a FROM clause.
     */
    private static function sequenceIdentifier(string $seq): string
    {
        if (!preg_match('/^("([^"]|"")+"|[a-z_][a-z0-9_$]*)(\.("([^"]|"")+"|[a-z_][a-z0-9_$]*))?$/', $seq)) {
            throw new ApiException('Unexpected sequence name', 'internal', 500);
        }
        return $seq;
    }

    public static function jsonList($value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        $d = json_decode((string) $value, true);
        return is_array($d) ? $d : [];
    }
}
