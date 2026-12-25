<?php

declare(strict_types=1);

namespace Ldb\Diff;

/** Breaks a normalised column type string down into a family and its capacity, to compare types. */
final class ColumnType
{
    /** Integer storage ranks (bigger = wider) of known integer type names. */
    private const INT_RANK = [
        'tinyint' => 1, 'smallint' => 2, 'int2' => 2, 'mediumint' => 3, 'int' => 4, 'integer' => 4, 'int4' => 4,
        'bigint' => 5, 'int8' => 5, 'serial' => 4, 'bigserial' => 5, 'smallserial' => 2,
    ];
    private const TEXT_LEN = ['tinytext' => 255, 'text' => 65535, 'mediumtext' => 16777215, 'longtext' => 4294967295, 'clob' => PHP_INT_MAX];
    private const BLOB_LEN = ['tinyblob' => 255, 'blob' => 65535, 'mediumblob' => 16777215, 'longblob' => 4294967295, 'bytea' => PHP_INT_MAX];

    /**
     * family: int | dec | float | string | binary | enum | date | json | other; size is a rank (int),
     * bytes (float), a length (string, binary) or fractional seconds (date).
     * @return array{family:string,base:string,size:int,precision:int,scale:int,unsigned:bool,values:string[]}
     */
    public static function parse(string $type, string $driver): array
    {
        $out = ['family' => 'other', 'base' => '', 'size' => 0, 'precision' => 0, 'scale' => 0, 'unsigned' => false, 'values' => []];
        if (!preg_match('/^([a-z][a-z0-9_ ]*?)\s*(?:\((.*)\))?\s*((?:unsigned|signed|zerofill|\s)*|with(?:out)? time zone)?(\[\])?$/s', $type, $m)) {
            return $out;
        }
        $base = trim($m[1]) . (strncmp($m[3] ?? '', 'with', 4) === 0 ? ' ' . $m[3] : '');
        $args = $m[2] ?? '';
        $out['base'] = $base;
        $out['unsigned'] = strpos($m[3] ?? '', 'unsigned') !== false;
        if (!empty($m[4])) {
            return $out; // arrays: compare as "other" (any change counts)
        }
        $num = static fn(string $s): array => array_map('intval', array_map('trim', explode(',', $s)));
        if (isset(self::INT_RANK[$base])) {
            $out['family'] = 'int';
            $out['size'] = self::INT_RANK[$base];
            if ($base === 'tinyint' && $args === '1') {
                $out['size'] = 1;
            }
            if ($driver === 'sqlite') {
                $out['size'] = 5; // INTEGER affinity: 64-bit
            }
        } elseif (in_array($base, ['decimal', 'numeric', 'dec', 'fixed', 'money'], true)) {
            $out['family'] = 'dec';
            $p = $args !== '' ? $num($args) : [$driver === 'pgsql' ? 1000 : 10, 0];
            $out['precision'] = $p[0];
            $out['scale'] = $p[1] ?? 0;
        } elseif (in_array($base, ['float', 'real', 'float4'], true)) {
            $out['family'] = 'float';
            $out['size'] = $driver === 'sqlite' ? 8 : 4;
        } elseif (in_array($base, ['double', 'double precision', 'float8'], true)) {
            $out['family'] = 'float';
            $out['size'] = 8;
        } elseif (in_array($base, ['char', 'varchar', 'character', 'character varying', 'nchar', 'nvarchar', 'bpchar', 'varchar2', 'citext', 'string'], true)) {
            $out['family'] = 'string';
            $out['size'] = $args !== '' && ctype_digit(trim($args)) ? (int) $args : (in_array($base, ['char', 'character', 'nchar', 'bpchar'], true) ? 1 : PHP_INT_MAX);
            if ($driver === 'sqlite') {
                $out['size'] = PHP_INT_MAX; // lengths are not enforced
            }
        } elseif (isset(self::TEXT_LEN[$base])) {
            $out['family'] = 'string';
            $out['size'] = $driver === 'mysql' ? self::TEXT_LEN[$base] : PHP_INT_MAX;
        } elseif (in_array($base, ['binary', 'varbinary'], true)) {
            $out['family'] = 'binary';
            $out['size'] = $args !== '' ? (int) $args : 1;
        } elseif (isset(self::BLOB_LEN[$base])) {
            $out['family'] = 'binary';
            $out['size'] = $driver === 'mysql' ? self::BLOB_LEN[$base] : PHP_INT_MAX;
        } elseif ($base === 'enum' || $base === 'set') {
            $out['family'] = 'enum';
            preg_match_all("/'((?:[^']|'')*)'/", $args, $vm);
            $out['values'] = $vm[1];
        } elseif (preg_match('/^(date|datetime|timestamp|time)( with(out)? time zone)?$/', $base)) {
            $out['family'] = 'date';
            $out['size'] = $args !== '' ? (int) $args : ($driver === 'pgsql' && $base !== 'date' ? 6 : 0);
        } elseif ($base === 'json' || $base === 'jsonb') {
            $out['family'] = 'json';
        }
        return $out;
    }
}
