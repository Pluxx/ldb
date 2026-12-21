<?php

declare(strict_types=1);

/* Config for the DDEV environment; selected with LDB_CONFIG_FILE in .ddev/docker-compose.ldb.yaml. */

$servers = [
    ['id' => 'mariadb', 'label' => 'MariaDB 11.8 (DDEV)', 'driver' => 'mysql', 'host' => 'db', 'port' => 3306],
    ['id' => 'mysql', 'label' => 'MySQL 8.0 (DDEV)', 'driver' => 'mysql', 'host' => 'mysql', 'port' => 3306],
    ['id' => 'pgsql', 'label' => 'PostgreSQL 17 (DDEV)', 'driver' => 'pgsql', 'host' => 'postgres', 'port' => 5432, 'database' => 'ldb_demo'],
    // Read-only preset tagged as production (exercises the read-only UI and the environment badge; used by the E2E tests).
    ['id' => 'mariadb-ro', 'label' => 'MariaDB 11.8 read-only (DDEV)', 'driver' => 'mysql', 'host' => 'db', 'port' => 3306, 'read_only' => true, 'env' => 'production'],
];
// Optional SQL Server ("ddev sqlserver on" sets MSSQL_HOST): user sa, password Ldb_Passw0rd!
if (getenv('MSSQL_HOST')) {
    $servers[] = ['id' => 'mssql', 'label' => 'SQL Server 2022 (DDEV)', 'driver' => 'sqlsrv', 'host' => (string) getenv('MSSQL_HOST'), 'port' => 1433, 'database' => 'ldb_demo'];
}

return [
    'debug' => false,
    'servers' => $servers,
    'only_presets' => false,
    'allow_arbitrary_server' => true,
    'sqlite_paths' => ['/var/www/html/var/sqlite'],
    // Dev only: the SQLite login password is "sqlite".
    'sqlite_password_hash' => '$2y$10$lAtUykxduQgtXThpga8HSOM4z1IQDVcmfpc/4IzK0jeZH/adQVhA2',
    // Dev stack only (public, never reuse): SSO links, e.g.
    //   ddev exec php bin/sso-link --preset=mariadb --user=root --password-stdin <<< root
    'sso_secret' => 'ldb-dev-only-sso-secret-0123456789abcdef',
    // Dev stack only (public, never reuse): enables two-factor authentication (Account security).
    // Reset a lost dev 2FA: ddev exec php bin/twofa reset --preset=mariadb --user=root
    'secret_key' => 'ldb-dev-only-2fa-secret-key-0123456789abcdef',
    'data_dir' => '/var/www/html/var/data', // dev only (gitignored); use a private persistent path in production
];
