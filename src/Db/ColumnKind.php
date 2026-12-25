<?php

declare(strict_types=1);

namespace Ldb\Db;

/** Tells dumps and imports how to treat a column of a TableInfo. */
final class ColumnKind
{
    public const PLAIN = 'plain';
    /** Raw bytes: written as hex or base64, never as text. */
    public const BINARY = 'binary';
    /** MySQL BIT: a quoted number would be stored as its characters. */
    public const BIT = 'bit';

    private const BINARY_TYPES = [
        'mysql' => '/^((tiny|medium|long)?blob|(var)?binary|geometry|(multi)?(point|linestring|polygon)|geom(etry)?collection)\b/i',
        'pgsql' => '/^bytea$/i',
        // "udt" is what the driver reports for geography, geometry and hierarchyid in a result set
        'sqlsrv' => '/^((var)?binary|image|timestamp|rowversion|geography|geometry|hierarchyid|udt)\b/i',
        // any column without text affinity can hold blobs
        'sqlite' => '/^(?!.*(char|clob|text))/i',
    ];

    /** @param array $column of TableInfo; only `type` is read */
    public static function of(string $driverId, array $column): string
    {
        $type = (string) ($column['type'] ?? '');
        if ($driverId === 'mysql' && preg_match('/^bit\b/i', $type)) {
            return self::BIT;
        }
        $isBinary = isset(self::BINARY_TYPES[$driverId]) && preg_match(self::BINARY_TYPES[$driverId], $type);
        return $isBinary ? self::BINARY : self::PLAIN;
    }

    /** False for columns only the server can fill (generated, computed, rowversion). */
    public static function isWritable(string $driverId, array $column): bool
    {
        $isRowVersion = $driverId === 'sqlsrv' && preg_match('/^(timestamp|rowversion)$/i', (string) ($column['type'] ?? ''));
        return ($column['generated'] ?? null) === null && !$isRowVersion;
    }

    /** PostgreSQL accepts explicit values for such a column only with OVERRIDING SYSTEM VALUE. */
    public static function isAlwaysIdentity(array $column): bool
    {
        return ($column['extra'] ?? null) === 'GENERATED ALWAYS AS IDENTITY';
    }
}
