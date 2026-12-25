<?php

declare(strict_types=1);

namespace Ldb\Privileges;

use Ldb\Db\SqlSrvDriver;
use Ldb\Http\ApiException;
use PDO;

/**
 * SQL Server: login (sys.server_principals), server roles and permissions; for one database at
 * a time the mapped database user, its database roles and sys.database_permissions
 * (database / schema / object / column, GRANT / GRANT_WITH_GRANT_OPTION / DENY).
 */
final class SqlSrvPrivileges extends PrivilegeManager
{
    /** The grantor SQL Server assumes for an administrator: owner of the object or schema, else dbo. */
    private const OWNER = 'COALESCE(o.principal_id, s.principal_id, 1)';
    /** sys.objects.type of routines */
    private const ROUTINES = [
        'P' => 'PROCEDURE', 'PC' => 'PROCEDURE', 'X' => 'PROCEDURE', 'FN' => 'FUNCTION', 'IF' => 'FUNCTION', 'TF' => 'FUNCTION',
        'FS' => 'FUNCTION', 'FT' => 'FUNCTION', 'AF' => 'FUNCTION',
    ];

    private ?SqlSrvPrivilegePlanner $planner = null;

    private function value(string $sql, array $params = [])
    {
        $st = $this->db->pdo()->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        $st->closeCursor();
        return $v === false ? null : $v;
    }

    public function planner(): AbstractPrivilegePlanner
    {
        return $this->planner ?? ($this->planner = new SqlSrvPrivilegePlanner());
    }

    private function sp(): SqlSrvPrivilegePlanner
    {
        /** @var SqlSrvPrivilegePlanner $p */
        $p = $this->planner();
        return $p;
    }

    public function read(string $user, ?string $host, ?string $db = null): array
    {
        if ($db !== null && $db !== '' && $db !== $this->db->currentDatabase()) {
            $this->db->select($db);
        }
        $currentDb = (string) $this->value('SELECT DB_NAME()');
        $self = (string) $this->value('SELECT SUSER_SNAME()');
        $login = $this->rows(
            "SELECT name, principal_id, type_desc, is_disabled, default_database_name, CONVERT(varchar(19), create_date, 120) AS created
             FROM sys.server_principals WHERE name = ? AND type IN ('S','U','G','E','X')",
            [$user],
        );
        $login = $login[0] ?? null;
        $state = [
            'driver' => 'sqlsrv',
            'flavor' => 'sqlsrv',
            'version' => (string) $this->value("SELECT CAST(SERVERPROPERTY('ProductVersion') AS nvarchar(128))"),
            'account' => ['user' => $user, 'host' => null, 'exists' => $login !== null, 'is_role' => false],
            // the server finds the login in any case ("SA"), depending on its collation
            'self' => $login !== null && $login['name'] === $self,
            'current_user' => ['user' => $self, 'host' => null],
            'current_database' => $currentDb,
            'global' => [],
            'server_permissions' => [],
            'databases' => [],
            'schemas' => [],
            'tables' => [],
            'columns' => [],
            'routines' => [],
            'roles' => ['granted' => [], 'available' => [], 'default' => []],
            'db_users' => [],
            'db_roles' => [],
            'grants' => [],
            'catalog' => [],
            'descriptions' => [],
            'features' => self::features(),
        ];
        if ($login === null) {
            $state['catalog'] = $this->sp()->catalog();
            return $state;
        }
        $pid = (int) $login['principal_id'];
        $state['account'] += [
            'type' => $login['type_desc'], 'locked' => (bool) $login['is_disabled'],
            'default_database' => $login['default_database_name'], 'created' => $login['created'],
        ];
        $state['roles'] = $this->readServerRoles($pid);
        foreach ($this->rows('SELECT state_desc, permission_name FROM sys.server_permissions WHERE grantee_principal_id = ? ORDER BY permission_name', [$pid]) as $p) {
            $state['server_permissions'][] = ['permission' => $p['permission_name'], 'state' => $p['state_desc']];
        }

        $dbUser = $this->rows(
            'SELECT dp.principal_id, dp.name FROM sys.database_principals dp JOIN sys.server_principals sp ON sp.sid = dp.sid WHERE sp.name = ?',
            [$user],
        )[0] ?? null;
        $uid = $dbUser !== null ? (int) $dbUser['principal_id'] : null;
        $state['db_users'][$currentDb] = $dbUser !== null ? (string) $dbUser['name'] : null;
        $state['db_roles'][$currentDb] = $this->readDatabaseRoles($uid);
        if ($uid !== null) {
            $state = array_merge($state, $this->readDatabasePermissions($uid, (string) $dbUser['name'], $currentDb));
            foreach (['databases' => 'database', 'schemas' => 'schema', 'tables' => 'table'] as $key => $level) {
                $this->sp()->learn($level, $state[$key]);
            }
        }
        $state['catalog'] = $this->sp()->catalog();
        try {
            $state['grants'] = $this->db->userGrants($user, null);
        } catch (\Throwable $e) {
        }
        return $state;
    }

    /** Every level is read per database here, and user names and roles differ between databases. */
    protected function referencedDatabases(array $changes): array
    {
        $entries = array_merge((array) ($changes['databases'] ?? []), (array) ($changes['db_roles'] ?? []));
        $created = (array) ($changes['create_db_user'] ?? []);
        $entries = array_merge($entries, isset($created['db']) ? [$created] : $created);
        $dbs = array_filter(array_column(array_filter($entries, 'is_array'), 'db'), static fn($db) => is_string($db) && $db !== '');
        return array_values(array_unique(array_merge(parent::referencedDatabases($changes), $dbs)));
    }

    private static function features(): array
    {
        return [
            'global' => false, 'databases' => true, 'tables' => true, 'columns' => true, 'schemas' => true,
            'roles' => false, 'server_roles' => true, 'db_roles' => true, 'default_roles' => false, 'role_host' => false,
            'limits' => [], 'lock' => true, 'password_expire' => false, 'require_ssl' => false, 'attributes' => [],
            'deny' => true, 'create_role' => true, 'rename' => true, 'clone' => false, 'host' => false,
            'object_db' => true, 'db_user' => true,
        ];
    }

    private function readServerRoles(int $loginId): array
    {
        $roles = ['granted' => [], 'available' => [], 'default' => []];
        foreach ($this->rows(
            'SELECT r.name FROM sys.server_role_members m JOIN sys.server_principals r ON r.principal_id = m.role_principal_id
             WHERE m.member_principal_id = ? ORDER BY r.name',
            [$loginId],
        ) as $r) {
            $roles['granted'][] = ['name' => $r['name'], 'host' => null];
        }
        foreach ($this->rows("SELECT name, is_fixed_role FROM sys.server_principals WHERE type = 'R' AND name <> 'public' ORDER BY is_fixed_role DESC, name") as $r) {
            $roles['available'][] = ['name' => $r['name'], 'host' => null, 'predefined' => (bool) $r['is_fixed_role']];
        }
        return $roles;
    }

    /** Roles of the connected database and, with a database user, its memberships. */
    private function readDatabaseRoles(?int $userId): array
    {
        $roles = ['granted' => [], 'available' => []];
        foreach ($this->rows("SELECT name, is_fixed_role FROM sys.database_principals WHERE type = 'R' AND name <> 'public' ORDER BY is_fixed_role DESC, name") as $r) {
            $roles['available'][] = ['name' => $r['name'], 'host' => null, 'predefined' => (bool) $r['is_fixed_role']];
        }
        if ($userId !== null) {
            foreach ($this->rows(
                'SELECT r.name FROM sys.database_role_members m JOIN sys.database_principals r ON r.principal_id = m.role_principal_id
                 WHERE m.member_principal_id = ? ORDER BY r.name',
                [$userId],
            ) as $r) {
                $roles['granted'][] = ['name' => $r['name'], 'host' => null];
            }
        }
        return $roles;
    }

    /**
     * GRANTs and DENYs of a database user, per level. Permissions on routines are only shown.
     * @return array{databases:array[],schemas:array[],tables:array[],columns:array[],routines:array[]}
     */
    private function readDatabasePermissions(int $userId, string $userName, string $db): array
    {
        $rows = [];
        $grantable = false;
        foreach ($this->rows(
            "SELECT p.class, p.major_id, p.minor_id, p.state, p.permission_name, SCHEMA_NAME(p.major_id) AS schema_name,
                    OBJECT_SCHEMA_NAME(p.major_id) AS obj_schema, OBJECT_NAME(p.major_id) AS obj, COL_NAME(p.major_id, p.minor_id) AS col,
                    RTRIM(o.type) AS type, CASE WHEN p.grantor_principal_id <> " . self::OWNER . " THEN USER_NAME(p.grantor_principal_id) END AS grantor
             FROM sys.database_permissions p
             LEFT JOIN sys.objects o ON p.class = 1 AND o.object_id = p.major_id
             LEFT JOIN sys.schemas s ON s.schema_id = CASE p.class WHEN 1 THEN o.schema_id WHEN 3 THEN p.major_id END
             WHERE p.grantee_principal_id = ? AND p.class IN (0, 1, 3) AND p.state <> 'R'",
            [$userId],
        ) as $p) {
            $row = self::permissionRow($p, $db);
            if ($row === null) {
                continue;
            }
            $k = $p['class'] . '|' . $p['major_id'] . '|' . $p['minor_id'];
            $rows[$k] = $rows[$k] ?? $row + ['privileges' => [], 'denied' => []];
            $grantable = $grantable || $p['state'] === 'W';
            self::addAclEntry($rows[$k], $p['state'] === 'D' ? 'denied' : 'privileges', (string) $p['permission_name'], $p['grantor'], $p['state'] === 'W');
        }
        $passedOn = $grantable ? self::passedOn($this->grantsOfUsers(), $userName) : [];
        $levels = ['databases' => [], 'schemas' => [], 'tables' => [], 'columns' => [], 'routines' => []];
        foreach ($rows as $k => $row) {
            $level = $row['level'];
            unset($row['level']);
            $levels[$level][] = self::finishAclRow($row) + (isset($passedOn[$k]) ? ['passed_on' => $passedOn[$k]] : []);
        }
        return $levels;
    }

    /** Level and identifying fields of a sys.database_permissions row; null for a dropped object. */
    private static function permissionRow(array $p, string $db): ?array
    {
        if ((int) $p['class'] === 0) {
            return ['level' => 'databases', 'db' => $db];
        }
        if ((int) $p['class'] === 3) {
            return ['level' => 'schemas', 'db' => $db, 'schema' => $p['schema_name']];
        }
        if ($p['obj'] === null) {
            return null;
        }
        if (isset(self::ROUTINES[$p['type']])) {
            return ['level' => 'routines', 'db' => $db, 'schema' => $p['obj_schema'], 'name' => $p['obj'], 'kind' => self::ROUTINES[$p['type']]];
        }
        $table = ['db' => $db, 'schema' => $p['obj_schema'], 'table' => $p['obj']];
        return $p['col'] === null ? ['level' => 'tables'] + $table : ['level' => 'columns'] + $table + ['column' => $p['col']];
    }

    /** Grants in the database not made by its owner, for passedOn(). */
    private function grantsOfUsers(): array
    {
        $out = [];
        foreach ($this->rows(
            "SELECT class, major_id, minor_id, permission_name, USER_NAME(grantor_principal_id) AS grantor, USER_NAME(grantee_principal_id) AS grantee
             FROM sys.database_permissions WHERE state NOT IN ('D', 'R') AND class IN (0, 1, 3) AND grantor_principal_id <> 1",
        ) as $p) {
            $edge = ['object' => $p['class'] . '|' . $p['major_id'] . '|' . $p['minor_id'], 'priv' => $p['permission_name'], 'grantor' => $p['grantor'], 'grantee' => $p['grantee']];
            $out[] = $edge;
            if ((int) $p['minor_id'] !== 0) { // a permission on the table allows to pass on its columns
                $out[] = ['object' => $p['class'] . '|' . $p['major_id'] . '|0'] + $edge;
            }
        }
        return $out;
    }

    public function objects(string $db): array
    {
        if ($db !== $this->db->currentDatabase()) {
            $this->db->select($db);
        }
        $schemas = array_column($this->rows(
            "SELECT name FROM sys.schemas WHERE schema_id < 16384 AND name NOT IN ('sys', 'INFORMATION_SCHEMA', 'guest') ORDER BY name",
        ), 'name');
        $tables = [];
        foreach ($this->rows(
            "SELECT TOP 5000 o.object_id, SCHEMA_NAME(o.schema_id) AS sch, o.name, o.type FROM sys.objects o
             WHERE o.type IN ('U', 'V') AND o.is_ms_shipped = 0 ORDER BY 2, 3",
        ) as $t) {
            $tables[(int) $t['object_id']] = ['schema' => $t['sch'], 'name' => $t['name'], 'kind' => trim((string) $t['type']) === 'V' ? 'view' : 'table', 'columns' => []];
        }
        foreach ($this->rows(
            "SELECT c.object_id, c.name FROM sys.columns c JOIN sys.objects o ON o.object_id = c.object_id
             WHERE o.type IN ('U', 'V') AND o.is_ms_shipped = 0 ORDER BY c.object_id, c.column_id",
        ) as $c) {
            if (isset($tables[(int) $c['object_id']])) {
                $tables[(int) $c['object_id']]['columns'][] = $c['name'];
            }
        }
        return ['db' => $db, 'schemas' => $schemas, 'tables' => array_values($tables)];
    }

    public function createRole(string $name, ?string $host): array
    {
        $db = $this->db->currentDatabase();
        if ($db === null || $db === '') {
            throw ApiException::badRequest('Select a database for the new role');
        }
        return $this->sp()->createRole($name, $db);
    }

    public function dropRole(string $name, ?string $host): array
    {
        $db = $this->db->currentDatabase();
        if ($db === null || $db === '') {
            throw ApiException::badRequest('Select a database');
        }
        return $this->sp()->dropRole($name, $db);
    }
}
