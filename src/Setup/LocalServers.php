<?php

declare(strict_types=1);

namespace Ldb\Setup;

/** Finds database servers on this machine (default ports and sockets). */
final class LocalServers
{
    /** @return list<array<string,mixed>> preset entries for the `servers` option */
    public static function detect(): array
    {
        $found = [];
        $mysql = self::endpoint(3306, ['/var/run/mysqld/mysqld.sock', '/run/mysqld/mysqld.sock']);
        if ($mysql !== null) {
            $found[] = ['id' => 'local-mysql', 'label' => 'MySQL / MariaDB (local)', 'driver' => 'mysql'] + $mysql;
        }
        $pgsql = self::endpoint(5432, ['/var/run/postgresql/.s.PGSQL.5432', '/run/postgresql/.s.PGSQL.5432']);
        if ($pgsql !== null) {
            $found[] = ['id' => 'local-pgsql', 'label' => 'PostgreSQL (local)', 'driver' => 'pgsql'] + $pgsql;
        }
        $mssql = self::endpoint(1433, []);
        if ($mssql !== null) {
            $found[] = ['id' => 'local-mssql', 'label' => 'SQL Server (local)', 'driver' => 'sqlsrv'] + $mssql;
        }
        return $found;
    }

    /**
     * @param list<string> $sockets
     * @return array{host:string,port?:int}|null
     */
    private static function endpoint(int $port, array $sockets): ?array
    {
        $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.3);
        if ($connection !== false) {
            fclose($connection);
            return ['host' => '127.0.0.1', 'port' => $port];
        }
        foreach ($sockets as $socket) {
            if (@file_exists($socket)) {
                return ['host' => 'localhost'];
            }
        }
        return null;
    }
}
