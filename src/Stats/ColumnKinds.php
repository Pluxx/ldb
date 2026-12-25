<?php

declare(strict_types=1);

namespace Ldb\Stats;

/**
 * Decides which statistics a column supports (pure; table.profile). Aggregates that the engine
 * cannot compute for a type (SQL Server text/ntext/image, PostgreSQL json/xml/geometric types)
 * or that are expensive and not useful (MySQL TEXT/BLOB DISTINCT and MIN/MAX) are switched off.
 *
 * Result: {kind, integer, distinct, minmax, avg ('value'|'length'|'bytes'|null), top, histogram
 * ('number'|'date'|null)}. kind: number | date | time | string | text | bool | binary | json |
 * spatial | other.
 */
final class ColumnKinds
{
    private const NONE = ['distinct' => false, 'minmax' => false, 'avg' => null, 'top' => false, 'histogram' => null];

    /**
     * @param string $driver mysql | pgsql | sqlite | sqlsrv
     * @param array  $column Column shape of tableInfo() (type, full_type, length)
     * @return array{kind:string,integer:bool,distinct:bool,minmax:bool,avg:?string,top:bool,histogram:?string}
     */
    public static function classify(string $driver, array $column): array
    {
        $type = strtolower(trim((string) ($column['type'] ?? '')));
        switch ($driver) {
            case 'mysql':
                return self::mysql($type);
            case 'pgsql':
                return self::pgsql($type);
            case 'sqlsrv':
                return self::sqlsrv($type);
            default:
                return self::sqlite($type);
        }
    }

    private static function make(string $kind, array $flags = [], bool $integer = false): array
    {
        $base = ['distinct' => true, 'minmax' => true, 'avg' => null, 'top' => true, 'histogram' => null];
        return ['kind' => $kind, 'integer' => $integer] + $flags + $base;
    }

    private static function number(bool $integer, array $flags = []): array
    {
        return self::make('number', $flags + ['avg' => 'value', 'histogram' => 'number'], $integer);
    }

    private static function mysql(string $type): array
    {
        if (in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'year'], true)) {
            return self::number(true);
        }
        if (in_array($type, ['decimal', 'numeric', 'float', 'double', 'real', 'double precision'], true)) {
            return self::number(false);
        }
        if (in_array($type, ['date', 'datetime', 'timestamp'], true)) {
            return self::make('date', ['histogram' => 'date']);
        }
        if ($type === 'time') {
            return self::make('time');
        }
        if (in_array($type, ['char', 'varchar', 'enum', 'set', 'uuid', 'inet4', 'inet6'], true)) {
            return self::make('string', ['avg' => 'length']);
        }
        if (in_array($type, ['tinytext', 'text', 'mediumtext', 'longtext'], true)) {
            // Countable, but DISTINCT / MIN / MAX on TEXT sort whole values: not worth it.
            return self::make('text', ['avg' => 'length'] + self::NONE);
        }
        if (in_array($type, ['binary', 'varbinary'], true)) {
            return self::make('binary', ['minmax' => false, 'top' => false, 'avg' => 'bytes']);
        }
        if (in_array($type, ['tinyblob', 'blob', 'mediumblob', 'longblob'], true)) {
            return self::make('binary', ['avg' => 'bytes'] + self::NONE);
        }
        if ($type === 'bit') {
            return self::make('other', ['minmax' => false, 'top' => false]);
        }
        if ($type === 'json') {
            return self::make('json', self::NONE);
        }
        if (in_array($type, ['geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection', 'geomcollection'], true)) {
            return self::make('spatial', self::NONE);
        }
        return self::make('other', self::NONE);
    }

    private static function pgsql(string $type): array
    {
        if (in_array($type, ['smallint', 'integer', 'bigint', 'int2', 'int4', 'int8'], true)) {
            return self::number(true);
        }
        if (in_array($type, ['numeric', 'decimal', 'real', 'double precision', 'float4', 'float8'], true)) {
            return self::number(false);
        }
        if ($type === 'money') {
            return self::make('number', ['histogram' => null]); // no avg(money)
        }
        if (in_array($type, ['date', 'timestamp without time zone', 'timestamp with time zone', 'timestamp', 'timestamptz'], true)) {
            return self::make('date', ['histogram' => 'date']);
        }
        if (in_array($type, ['time without time zone', 'time with time zone', 'time', 'timetz', 'interval'], true)) {
            return self::make('time');
        }
        if (in_array($type, ['text', 'character varying', 'character', 'varchar', 'char', 'bpchar', 'name', 'citext'], true)) {
            return self::make('string', ['avg' => 'length']);
        }
        if (in_array($type, ['uuid', 'inet', 'cidr', 'macaddr', 'macaddr8'], true)) {
            return self::make('string', ['minmax' => false]);
        }
        if ($type === 'boolean') {
            return self::make('bool', ['minmax' => false]); // no min(boolean)
        }
        if ($type === 'bytea') {
            return self::make('binary', ['minmax' => false, 'top' => false, 'avg' => 'bytes']);
        }
        if (in_array($type, ['json', 'jsonb', 'xml'], true)) {
            return self::make('json', self::NONE); // json and xml have no equality operator
        }
        if (in_array($type, ['point', 'line', 'lseg', 'box', 'path', 'polygon', 'circle', 'tsvector', 'tsquery', 'geometry', 'geography'], true)) {
            return self::make('spatial', self::NONE);
        }
        // Arrays, enums, domains, bit strings, user types: DISTINCT usually works (falls back on error).
        return self::make('other', ['minmax' => false]);
    }

    private static function sqlsrv(string $type): array
    {
        if (in_array($type, ['tinyint', 'smallint', 'int', 'bigint'], true)) {
            return self::number(true);
        }
        if (in_array($type, ['decimal', 'numeric', 'float', 'real', 'money', 'smallmoney'], true)) {
            return self::number(false);
        }
        if (in_array($type, ['date', 'datetime', 'datetime2', 'smalldatetime', 'datetimeoffset'], true)) {
            return self::make('date', ['histogram' => 'date']);
        }
        if ($type === 'time') {
            return self::make('time');
        }
        if (in_array($type, ['char', 'varchar', 'nchar', 'nvarchar', 'sysname'], true)) {
            return self::make('string', ['avg' => 'length']);
        }
        if ($type === 'uniqueidentifier') {
            return self::make('string', ['minmax' => false]);
        }
        if ($type === 'bit') {
            return self::make('bool', ['minmax' => false]); // MIN/MAX do not accept bit
        }
        if (in_array($type, ['binary', 'varbinary'], true)) {
            return self::make('binary', ['minmax' => false, 'top' => false, 'avg' => 'bytes']);
        }
        if (in_array($type, ['timestamp', 'rowversion'], true)) {
            return self::make('binary', ['minmax' => false, 'top' => false]);
        }
        if (in_array($type, ['text', 'ntext'], true)) {
            return self::make('text', self::NONE); // cannot be compared, sorted or grouped
        }
        if ($type === 'image') {
            return self::make('binary', self::NONE);
        }
        if ($type === 'xml') {
            return self::make('json', self::NONE);
        }
        if (in_array($type, ['geometry', 'geography'], true)) {
            return self::make('spatial', self::NONE);
        }
        return self::make('other', self::NONE); // sql_variant, hierarchyid, CLR types
    }

    /** SQLite: declared-type affinity rules (values are dynamically typed, so everything compares). */
    private static function sqlite(string $type): array
    {
        if (strpos($type, 'int') !== false) {
            return self::number(true);
        }
        if (strpos($type, 'date') !== false || strpos($type, 'time') !== false) {
            return self::make('date', ['histogram' => 'date']);
        }
        if (strpos($type, 'char') !== false || strpos($type, 'clob') !== false || strpos($type, 'text') !== false) {
            return self::make('string', ['avg' => 'length']);
        }
        if (strpos($type, 'blob') !== false) {
            return self::make('binary', ['minmax' => false, 'top' => false, 'avg' => 'bytes']);
        }
        if ($type === '') {
            return self::make('other');
        }
        if (strpos($type, 'bool') !== false) {
            return self::make('bool');
        }
        if (strpos($type, 'real') !== false || strpos($type, 'floa') !== false || strpos($type, 'doub') !== false) {
            return self::number(false);
        }
        foreach (['num', 'dec', 'money'] as $word) {
            if (strpos($type, $word) !== false) {
                return self::number(false);
            }
        }
        // NUMERIC affinity too, but the name (json, uuid, string, …) does not promise numbers
        return self::make(strpos($type, 'json') !== false ? 'json' : 'other');
    }
}
