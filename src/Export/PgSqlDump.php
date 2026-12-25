<?php

declare(strict_types=1);

namespace Ldb\Export;

use Ldb\Db\PgSqlCatalog;
use Ldb\Db\PgSqlDriver;
use Ldb\Db\PgSqlShowCreate;

/** The PostgreSQL parts of an SQL dump: types, sequences, partitions and triggers belong to no single CREATE TABLE. */
final class PgSqlDump
{
    private PgSqlDriver $db;
    private PgSqlCatalog $catalog;
    private PgSqlShowCreate $showCreate;
    /** @var string[] exported tables */
    private array $tables;
    /** Every table of the schema is exported: objects no table uses belong to the dump too. */
    private bool $isWholeSchema;
    private array $enums;
    /** @var array<int,array> rows of PgSqlCatalog::sequences() that belong to the dump */
    private array $sequences;

    /** @param string[] $tables */
    public function __construct(PgSqlDriver $db, array $tables, bool $isWholeSchema)
    {
        $this->db = $db;
        $catalog = new PgSqlCatalog($db);
        $this->catalog = $catalog;
        $this->showCreate = new PgSqlShowCreate($db, $catalog);
        $this->tables = $tables;
        $this->isWholeSchema = $isWholeSchema;
        $this->enums = array_filter($catalog->enums(), fn(array $e): bool => $isWholeSchema || $this->isExported($e['used_by']));
        $this->sequences = array_filter(
            array_map([$this, 'withoutMissingOwner'], $catalog->sequences()),
            fn(array $s): bool => $this->isExported($s['table'] === null ? $s['used_by'] : [$s['table']]) || ($isWholeSchema && $s['table'] === null),
        );
    }

    /** Definitions are written as the server shows them for this search_path; the import needs the same one. */
    public function schema(): string
    {
        $schema = $this->db->schemaName();
        $quoted = $this->db->quoteIdentifier($schema);
        // CREATE SCHEMA IF NOT EXISTS would need the CREATE privilege even for an existing schema
        $create = $schema === 'public' ? '' : self::doBlock(
            'IF to_regnamespace(' . $this->db->quoteLiteral($quoted) . ') IS NULL THEN CREATE SCHEMA ' . $quoted . '; END IF;',
        );
        return $create . 'SET search_path TO ' . $quoted . ";\nSET check_function_bodies = off;\n";
    }

    /** Enum types and the sequences that a serial or identity column does not create by itself. */
    public function typesAndSequences(): string
    {
        $sql = '';
        foreach ($this->enums as $enum) {
            $labels = implode(', ', array_map([$this->db, 'quoteLiteral'], $enum['labels']));
            $sql .= "\n-- Type " . self::oneLine($enum['name']) . "\n" . self::doBlock(
                'CREATE TYPE ' . $this->db->quoteTable($enum['name']) . ' AS ENUM (' . $labels . '); EXCEPTION WHEN duplicate_object THEN NULL;',
            );
        }
        foreach ($this->sequences as $sequence) {
            if (!$sequence['identity'] && !self::isPlainSerial($sequence)) {
                $sql .= "\n-- Sequence " . self::oneLine($sequence['name']) . "\nCREATE SEQUENCE IF NOT EXISTS "
                    . $this->db->quoteTable($sequence['name']) . ' AS ' . $sequence['type'] . self::sequenceOptions($sequence) . ";\n";
            }
        }
        return $sql;
    }

    public function table(string $table): string
    {
        $serial = [];
        $identity = [];
        $ownership = '';
        foreach ($this->sequences as $sequence) {
            if ($sequence['table'] !== $table) {
                continue;
            }
            $column = (string) $sequence['column'];
            if ($sequence['identity']) {
                $identity[$column] = self::hasDefaultOptions($sequence) ? '' : ' (' . trim(self::sequenceOptions($sequence)) . ')';
            } elseif (self::isPlainSerial($sequence)) {
                $serial[] = $column;
            } else {
                $ownership .= "\nALTER SEQUENCE " . $this->db->quoteTable($sequence['name']) . ' OWNED BY '
                    . $this->db->quoteTable($table) . '.' . $this->db->quoteIdentifier($column) . ';';
            }
        }
        return $this->showCreate->tableForDump($table, $serial, $identity) . $ownership . rtrim("\n" . $this->indexComments($this->oid($table)));
    }

    /** CREATE TABLE … PARTITION OF for all levels below a table. Created after the parent's indexes, which they inherit. */
    public function partitions(string $table): string
    {
        return $this->partitionsOf($this->oid($table), $this->db->quoteTable($table));
    }

    /** IF NOT EXISTS would skip only the table, and its indexes and constraints would fail. */
    public function unlessExists(string $table, string $sql): string
    {
        return self::doBlock('IF to_regclass(' . $this->db->quoteLiteral($this->db->quoteTable($table)) . ") IS NULL THEN\n" . $sql . 'END IF;');
    }

    private function partitionsOf(int $parentOid, string $parent): string
    {
        $sql = '';
        foreach ($this->db->fetchAll(
            "SELECT c.oid, c.relkind, n.nspname, c.relname, pg_get_expr(c.relpartbound, c.oid) AS bound,
                    CASE c.relkind WHEN 'p' THEN pg_get_partkeydef(c.oid) END AS partition_key, obj_description(c.oid, 'pg_class') AS comment
             FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE i.inhparent = ? AND c.relispartition ORDER BY n.nspname, c.relname",
            [$parentOid],
        ) as $partition) {
            $name = $this->db->quoteIdentifier($partition['nspname']) . '.' . $this->db->quoteIdentifier($partition['relname']);
            if ($partition['relkind'] === 'f') {
                $sql .= '-- Not included: partition ' . self::oneLine($partition['relname']) . " is a foreign table\n";
                continue;
            }
            $sql .= 'CREATE TABLE ' . $name . ' PARTITION OF ' . $parent . ' ' . $partition['bound']
                . ($partition['partition_key'] === null ? '' : ' PARTITION BY ' . $partition['partition_key']) . ";\n"
                . $this->ownPartitionParts((int) $partition['oid'], $name)
                . ($partition['comment'] === null ? '' : 'COMMENT ON TABLE ' . $name . ' IS ' . $this->db->quoteLiteral($partition['comment']) . ";\n")
                . $this->partitionsOf((int) $partition['oid'], $name);
        }
        return $sql;
    }

    /** Constraints and indexes that exist only on this partition. */
    private function ownPartitionParts(int $oid, string $name): string
    {
        $sql = '';
        foreach ($this->db->fetchAll(
            "SELECT conname, pg_get_constraintdef(oid, true) AS def FROM pg_constraint c
             WHERE conrelid = ? AND contype IN ('p','u','c','x','f') AND coninhcount = 0 AND " . PgSqlCatalog::IS_OWN_CONSTRAINT . " ORDER BY contype = 'f', conname",
            [$oid],
        ) as $constraint) {
            $sql .= 'ALTER TABLE ' . $name . ' ADD CONSTRAINT ' . $this->db->quoteIdentifier($constraint['conname']) . ' ' . $constraint['def'] . ";\n";
        }
        return $sql . $this->indexes($oid);
    }

    /** Indexes that no constraint and no partitioned parent creates. */
    private function indexes(int $oid): string
    {
        $sql = '';
        foreach ($this->db->fetchAll(
            'SELECT pg_get_indexdef(ix.indexrelid) AS def FROM pg_index ix JOIN pg_class i ON i.oid = ix.indexrelid
             WHERE ix.indrelid = ? AND NOT i.relispartition
               AND NOT EXISTS (SELECT 1 FROM pg_constraint c WHERE c.conindid = ix.indexrelid AND c.conrelid = ix.indrelid)
             ORDER BY i.relname',
            [$oid],
        ) as $index) {
            $sql .= $index['def'] . ";\n";
        }
        return $sql . $this->indexComments($oid);
    }

    /** Comments of the indexes that belong to this table alone, those of constraints included. */
    private function indexComments(int $oid): string
    {
        $sql = '';
        foreach ($this->db->fetchAll(
            "SELECT n.nspname, i.relname, obj_description(i.oid, 'pg_class') AS comment
             FROM pg_index ix JOIN pg_class i ON i.oid = ix.indexrelid JOIN pg_namespace n ON n.oid = i.relnamespace
             WHERE ix.indrelid = ? AND NOT i.relispartition AND obj_description(i.oid, 'pg_class') IS NOT NULL ORDER BY i.relname",
            [$oid],
        ) as $index) {
            $sql .= 'COMMENT ON INDEX ' . $this->db->quoteIdentifier($index['nspname']) . '.' . $this->db->quoteIdentifier($index['relname'])
                . ' IS ' . $this->db->quoteLiteral($index['comment']) . ";\n";
        }
        return $sql;
    }

    /** Indexes of a materialized view, empty for a plain view. */
    public function viewIndexes(string $view): string
    {
        return $this->indexes($this->oid($view));
    }

    public function isForeignTable(string $table): bool
    {
        return $this->relationKind($table) === 'f';
    }

    public function isMaterializedView(string $view): bool
    {
        return $this->relationKind($view) === 'm';
    }

    /**
     * FROM item of the data export: rows of an inheritance child belong to the child's own INSERTs,
     * rows of a partition to the partitioned table.
     */
    public function source(string $table): string
    {
        $isPartitioned = $this->relationKind($table) === 'p';
        return ($isPartitioned ? '' : 'ONLY ') . $this->db->quoteTable($table);
    }

    /** setval() calls, so that the next insert after the import does not repeat a key. */
    public function sequenceValues(): string
    {
        $sql = '';
        foreach ($this->sequences as $sequence) {
            $name = $this->db->quoteTable($sequence['name']);
            try {
                $state = $this->db->fetchOne('SELECT last_value, is_called FROM ' . $name);
            } catch (\PDOException $e) {
                $sql .= '-- Could not read sequence ' . self::oneLine($sequence['name']) . ': ' . self::oneLine($e->getMessage()) . "\n";
                continue;
            }
            $sql .= $this->setval($sequence, (string) $state['last_value'], (bool) $state['is_called']) . "\n";
        }
        return $sql === '' ? '' : "\n-- Sequence values\n" . $sql;
    }

    /** Never moves a sequence behind rows that the target already has (import of data only). */
    private function setval(array $sequence, string $lastValue, bool $isCalled): string
    {
        if ($sequence['table'] === null) {
            $from = $this->db->quoteTable($sequence['name']);
            $regclass = $this->db->quoteLiteral($from);
            $current = 'last_value';
        } else {
            $from = $this->db->quoteTable($sequence['table']);
            $regclass = 'pg_get_serial_sequence(' . $this->db->quoteLiteral($from) . ', ' . $this->db->quoteLiteral($sequence['column']) . ')';
            $current = $this->db->quoteIdentifier($sequence['column']);
        }
        $isAscending = (int) $sequence['increment'] > 0;
        $used = ($isAscending ? 'max(' : 'min(') . $current . ')';
        if ($isCalled) {
            $called = 'true';
        } elseif ($sequence['table'] === null) {
            $called = 'bool_or(is_called)';
        } else {
            $called = 'COALESCE(' . $used . ($isAscending ? ' >= ' : ' <= ') . $lastValue . ', false)';
        }
        return 'SELECT setval(' . $regclass . ', ' . ($isAscending ? 'GREATEST(' : 'LEAST(') . $used . ', ' . $lastValue . '), '
            . $called . ') FROM ' . $from . ';';
    }

    /** Triggers of the exported tables and views, partitions included, without the copies the server makes per partition. */
    public function triggers(): string
    {
        $isCopy = $this->db->pgVersion() >= 130000 ? 't.tgparentid <> 0' : 't.tgisinternal';
        $sql = '';
        foreach ($this->db->fetchAll(
            "WITH RECURSIVE rel AS (
                SELECT c.oid FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = ? AND c.relname IN (SELECT json_array_elements_text(?::json)) AND c.relkind <> 'f'
                UNION SELECT i.inhrelid FROM pg_inherits i JOIN rel ON rel.oid = i.inhparent
                      JOIN pg_class p ON p.oid = i.inhrelid AND p.relispartition AND p.relkind <> 'f'
             )
             SELECT t.tgname, t.tgenabled, t.tgrelid::regclass::text AS rel, pg_get_triggerdef(t.oid, true) AS def FROM pg_trigger t JOIN rel ON rel.oid = t.tgrelid
             WHERE NOT t.tgisinternal AND NOT ($isCopy) ORDER BY t.tgrelid::regclass::text, t.tgname",
            [$this->db->schemaName(), json_encode($this->tables)],
        ) as $trigger) {
            $sql .= "\n-- Trigger " . self::oneLine($trigger['tgname']) . "\n" . $trigger['def'] . ";\n";
            $state = ['D' => 'DISABLE', 'R' => 'ENABLE REPLICA', 'A' => 'ENABLE ALWAYS'][$trigger['tgenabled']] ?? null;
            if ($state !== null) {
                $sql .= 'ALTER TABLE ' . $trigger['rel'] . ' ' . $state . ' TRIGGER ' . $this->db->quoteIdentifier($trigger['tgname']) . ";\n";
            }
        }
        return $sql;
    }

    /** Comments naming what the schema has but the dump lacks. */
    public function omissions(): string
    {
        if (!$this->isWholeSchema) {
            return '';
        }
        $isAggregate = $this->db->pgVersion() >= 110000 ? "p.prokind = 'a'" : 'p.proisagg';
        $rows = $this->db->fetchAll(
            "WITH ns AS (SELECT oid FROM pg_namespace WHERE nspname = ?)
             SELECT CASE t.typtype WHEN 'd' THEN 'domain' WHEN 'r' THEN 'range type' ELSE 'composite type' END AS kind, t.typname::text AS name
             FROM pg_type t LEFT JOIN pg_class c ON c.oid = t.typrelid
             WHERE t.typnamespace IN (SELECT oid FROM ns) AND (t.typtype IN ('d', 'r') OR (t.typtype = 'c' AND c.relkind = 'c'))
               AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_type'::regclass AND d.objid = t.oid AND d.deptype = 'e')
             UNION ALL
             SELECT 'aggregate', p.proname::text FROM pg_proc p WHERE p.pronamespace IN (SELECT oid FROM ns) AND $isAggregate
               AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
             UNION ALL
             SELECT 'inheritance of', c.relname::text FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid
             WHERE c.relnamespace IN (SELECT oid FROM ns) AND c.relkind = 'r' AND NOT c.relispartition
             UNION ALL
             SELECT 'row security policy', p.polname || ' on ' || c.relname FROM pg_policy p JOIN pg_class c ON c.oid = p.polrelid
             WHERE c.relnamespace IN (SELECT oid FROM ns)
             UNION ALL
             SELECT 'rule', r.rulename || ' on ' || c.relname FROM pg_rewrite r JOIN pg_class c ON c.oid = r.ev_class
             WHERE c.relnamespace IN (SELECT oid FROM ns) AND r.rulename <> '_RETURN'
             UNION ALL
             SELECT 'extension', extname::text FROM pg_extension WHERE extname <> 'plpgsql'
             ORDER BY 1, 2",
            [$this->db->schemaName()],
        );
        return implode('', array_map(
            static fn(array $r): string => '-- Not included: ' . $r['kind'] . ' ' . self::oneLine($r['name']) . "\n",
            $rows,
        ));
    }

    /** A sequence whose owner is not exported stands on its own for the other tables that use it. */
    private function withoutMissingOwner(array $sequence): array
    {
        $isMissing = $sequence['table'] !== null && !$sequence['identity'] && !$this->isExported([$sequence['table']])
            && $this->isExported($sequence['used_by']);
        return $isMissing ? ['table' => null, 'column' => null] + $sequence : $sequence;
    }

    /** @param string[] $tables */
    private function isExported(array $tables): bool
    {
        return array_intersect($tables, $this->tables) !== [];
    }

    /** Whether "serial" in the CREATE TABLE creates exactly this sequence and column (serial means NOT NULL, too). */
    private static function isPlainSerial(array $sequence): bool
    {
        return $sequence['table'] !== null && !$sequence['identity'] && $sequence['notnull']
            && $sequence['name'] === $sequence['table'] . '_' . $sequence['column'] . '_seq'
            && in_array($sequence['table'], $sequence['used_by'], true)
            && self::hasDefaultOptions($sequence);
    }

    private static function hasDefaultOptions(array $sequence): bool
    {
        return $sequence['default_range'] && !$sequence['cycle'] && (string) $sequence['cache'] === '1'
            && (string) $sequence['increment'] === '1' && (string) $sequence['start'] === '1';
    }

    private static function sequenceOptions(array $sequence): string
    {
        return ' INCREMENT BY ' . $sequence['increment'] . ' MINVALUE ' . $sequence['min'] . ' MAXVALUE ' . $sequence['max']
            . ' START WITH ' . $sequence['start'] . ' CACHE ' . $sequence['cache'] . ($sequence['cycle'] ? ' CYCLE' : '');
    }

    private function oid(string $table): int
    {
        return $this->catalog->relation($table)['oid'];
    }

    private function relationKind(string $table): string
    {
        return $this->catalog->relation($table)['relkind'];
    }

    /** The tag must not occur in the body: a name or label containing it would end the block and run as SQL. */
    private static function doBlock(string $body): string
    {
        $tag = '$ldb$';
        for ($n = 1; strpos($body, $tag) !== false; $n++) {
            $tag = '$ldb' . $n . '$';
        }
        return 'DO ' . $tag . ' BEGIN ' . $body . ' END ' . $tag . ";\n";
    }

    private static function oneLine(string $text): string
    {
        return trim(str_replace(["\r", "\n"], ' ', $text));
    }
}
