<?php

declare(strict_types=1);

namespace Ldb\Export;

use Ldb\Db\SqlSrvCatalog;
use Ldb\Db\SqlSrvDriver;

/** The SQL Server parts of an SQL dump that belong to no CREATE TABLE, and comments naming what the dump lacks. */
final class SqlSrvDump
{
    private SqlSrvDriver $db;
    /** @var string[] exported tables */
    private array $tables;
    /** Every table of the schema is exported. */
    private bool $isWholeSchema;

    /** @param string[] $tables */
    public function __construct(SqlSrvDriver $db, array $tables, bool $isWholeSchema)
    {
        $this->db = $db;
        $this->tables = $tables;
        $this->isWholeSchema = $isWholeSchema;
    }

    public function schema(): string
    {
        $schema = $this->db->schemaName();
        if ($schema === 'dbo') {
            return '';
        }
        // CREATE SCHEMA must be alone in its batch
        return 'IF SCHEMA_ID(' . $this->db->nLiteral($schema) . ') IS NULL EXEC(' . $this->db->nLiteral('CREATE SCHEMA ' . $this->db->quoteIdentifier($schema)) . ");\n";
    }

    /** Objects of the schema that tables, views and routines may need. */
    public function omissions(): string
    {
        if (!$this->isWholeSchema) {
            return '';
        }
        return self::comments($this->db->fetchAll(
            "SELECT CASE o.type WHEN 'SO' THEN 'sequence' WHEN 'SN' THEN 'synonym' ELSE 'aggregate' END AS type, o.name
             FROM sys.objects o WHERE o.schema_id = SCHEMA_ID(?) AND o.type IN ('SO', 'SN', 'AF')
             UNION ALL SELECT CASE WHEN t.is_table_type = 1 THEN 'table type' ELSE 'user-defined type' END, t.name
             FROM sys.types t WHERE t.schema_id = SCHEMA_ID(?) AND t.is_user_defined = 1
             ORDER BY 1, 2",
            [$this->db->schemaName(), $this->db->schemaName()],
        ));
    }

    /** After CREATE TABLE and before the rows: a disabled constraint may not hold for them. */
    public function tableDetails(string $table): string
    {
        $catalog = new SqlSrvCatalog($this->db);
        $sql = '';
        $missing = [];
        foreach ($catalog->specialFeatures($catalog->objectId($table)) as $feature) {
            if ($feature['type'] === SqlSrvCatalog::DISABLED_CONSTRAINT) {
                $sql .= 'ALTER TABLE ' . $this->db->quoteTable($table) . ' NOCHECK CONSTRAINT ' . $this->db->quoteIdentifier($feature['name']) . ";\n";
            } else {
                $missing[] = $feature;
            }
        }
        foreach ($this->db->tableInfo($table)['columns'] as $column) {
            if ($column['type'] === 'sql_variant') {
                $missing[] = ['type' => 'type of each value in sql_variant column', 'name' => $column['name']];
            }
        }
        return self::comments($missing, ' (table ' . self::oneLine($table) . ')') . $sql;
    }

    /** T-SQL has no CREATE TABLE IF NOT EXISTS; as text the statements also stay one unit for every client. */
    public function unlessExists(string $table, string $sql): string
    {
        return 'IF OBJECT_ID(' . $this->db->nLiteral($this->db->quoteTable($table)) . ') IS NULL EXEC(' . $this->db->nLiteral($sql) . ");\n";
    }

    public function disabledTriggers(): string
    {
        $sql = '';
        foreach ($this->db->fetchAll(
            'SELECT t.name, p.name AS parent FROM sys.triggers t JOIN sys.objects p ON p.object_id = t.parent_id
             WHERE t.is_disabled = 1 AND p.schema_id = SCHEMA_ID(?) ORDER BY p.name, t.name',
            [$this->db->schemaName()],
        ) as $trigger) {
            if (in_array((string) $trigger['parent'], $this->tables, true)) {
                $sql .= 'DISABLE TRIGGER ' . $this->db->quoteTable($trigger['name']) . ' ON ' . $this->db->quoteTable($trigger['parent']) . ";\n";
            }
        }
        return $sql;
    }

    /** @param array<int,array{type:string,name:string}> $missing */
    private static function comments(array $missing, string $suffix = ''): string
    {
        return implode('', array_map(
            static fn(array $m): string => '-- Not included: ' . $m['type'] . ' ' . self::oneLine((string) $m['name']) . $suffix . "\n",
            $missing,
        ));
    }

    private static function oneLine(string $text): string
    {
        return trim(str_replace(["\r", "\n"], ' ', $text));
    }
}
