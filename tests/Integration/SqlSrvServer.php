<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\SqlSrvDriver;

/**
 * Connection parameters for the SQL Server integration tests, from LDB_TEST_SQLSRV_DSN / _USER / _PASS
 * (e.g. "sqlsrv:Server=mssql,1433;TrustServerCertificate=yes"; a "dblib:host=mssql:1433" DSN uses the
 * FreeTDS fallback). Tests that need tables work in the database "ldb_test", created when missing
 * (the user needs CREATE DATABASE, e.g. sa).
 */
final class SqlSrvServer
{
    public const DATABASE = 'ldb_test';

    /** Connection params, or null when SQL Server tests are not configured (DSN unset or no PDO driver). */
    public static function params(?string $database = self::DATABASE): ?array
    {
        $dsn = (string) getenv('LDB_TEST_SQLSRV_DSN');
        if ($dsn === '' || !(extension_loaded('pdo_sqlsrv') || extension_loaded('pdo_dblib'))) {
            return null;
        }
        $parts = [];
        foreach (explode(';', (string) preg_replace('/^(sqlsrv|dblib):/', '', $dsn)) as $kv) {
            if (strpos($kv, '=') !== false) {
                [$k, $v] = explode('=', $kv, 2);
                $parts[strtolower(trim($k))] = trim($v);
            }
        }
        $server = str_replace(':', ',', $parts['server'] ?? ($parts['host'] ?? '127.0.0.1,1433'));
        $host = $server;
        $port = 1433;
        if (preg_match('/^(.*?),(\d+)$/', $server, $m)) {
            [$host, $port] = [$m[1], (int) $m[2]];
        }
        $dblib = strpos($dsn, 'dblib:') === 0;
        return [
            'driver' => 'sqlsrv',
            'host' => $host,
            'port' => $port,
            'user' => (string) getenv('LDB_TEST_SQLSRV_USER'),
            'password' => (string) getenv('LDB_TEST_SQLSRV_PASS'),
            'database' => $database,
            'options' => ['trust_server_certificate' => true] + ($dblib ? ['pdo_driver' => 'dblib'] : []),
        ];
    }

    /** Connected driver on the test database (created when missing), or null when not configured. */
    public static function driver(): ?SqlSrvDriver
    {
        $params = self::params(null);
        if ($params === null) {
            return null;
        }
        $d = new SqlSrvDriver();
        $d->connect($params);
        $d->pdo()->exec("IF DB_ID(N'" . self::DATABASE . "') IS NULL CREATE DATABASE " . $d->quoteIdentifier(self::DATABASE)
            . ' COLLATE Latin1_General_100_CI_AS_SC_UTF8');
        $d->select(self::DATABASE, 'dbo');
        return $d;
    }
}
