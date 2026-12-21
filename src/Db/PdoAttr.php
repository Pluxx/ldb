<?php

declare(strict_types=1);

namespace Ldb\Db;

/**
 * Driver-specific PDO constants across PHP versions. PHP 8.4 added driver subclasses
 * (`Pdo\Mysql::ATTR_SSL_CA`, `Pdo\Sqlite::OPEN_READONLY`, …) and PHP 8.5 deprecates the old
 * `PDO::MYSQL_*` / `PDO::SQLITE_*` names, so prefer the new name and fall back to the old one.
 */
final class PdoAttr
{
    /**
     * @param string $driver  driver subclass: Mysql, Sqlite, Pgsql, Dblib
     * @param string $name    constant name on the subclass, e.g. ATTR_SSL_CA
     * @return int|null       the value, or null when neither name exists (driver not loaded)
     */
    public static function get(string $driver, string $name): ?int
    {
        $new = 'Pdo\\' . $driver . '::' . $name;
        if (defined($new)) {
            return (int) constant($new);
        }
        $old = 'PDO::' . strtoupper($driver) . '_' . $name;
        return defined($old) ? (int) constant($old) : null;
    }

    /** Shorthand for MySQL attributes. */
    public static function mysql(string $name): ?int
    {
        return self::get('Mysql', $name);
    }
}
