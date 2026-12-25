<?php

declare(strict_types=1);

namespace Ldb\Privileges;

use Ldb\Db\PgSqlDriver;
use Ldb\Http\ApiException;
use PDO;

/**
 * PostgreSQL: role attributes (pg_roles), memberships (pg_auth_members), database ACLs (shared
 * catalog) and — for one database at a time — schema, table, sequence, column, function and
 * default privileges (aclexplode of the ACL columns, owner defaults via acldefault()).
 */
final class PgSqlPrivileges extends PrivilegeManager
{
    /** Condition on pg_namespace n: no system schemas. */
    private const USER_SCHEMAS = "n.nspname NOT LIKE 'pg\\_%' AND n.nspname <> 'information_schema'";

    private ?PgSqlPrivilegePlanner $planner = null;

    private function value(string $sql, array $params = [])
    {
        $st = $this->db->pdo()->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        return $v === false ? null : $v;
    }

    public function planner(): AbstractPrivilegePlanner
    {
        if ($this->planner === null) {
            $this->planner = new PgSqlPrivilegePlanner((int) $this->value('SELECT current_setting(\'server_version_num\')::int'));
        }
        return $this->planner;
    }

    private function pp(): PgSqlPrivilegePlanner
    {
        /** @var PgSqlPrivilegePlanner $p */
        $p = $this->planner();
        return $p;
    }

    public function read(string $user, ?string $host, ?string $db = null): array
    {
        if ($db !== null && $db !== '' && $db !== $this->db->currentDatabase()) {
            $this->db->select($db);
        }
        $p = $this->pp();
        $current = (string) $this->value('SELECT current_user');
        $currentDb = (string) $this->value('SELECT current_database()');
        $r = $this->rows('SELECT oid, * FROM pg_roles WHERE rolname = ?', [$user]);
        $r = $r[0] ?? null;
        $state = [
            'driver' => 'pgsql',
            'flavor' => 'pgsql',
            'version' => (string) $this->value('SHOW server_version'),
            'account' => ['user' => $user, 'host' => null, 'exists' => $r !== null, 'is_role' => $r !== null && !$r['rolcanlogin']],
            'self' => $current === $user,
            'current_user' => ['user' => $current, 'host' => null],
            'current_database' => $currentDb,
            'global' => [],
            'databases' => [],
            'schemas' => [],
            'tables' => [],
            'columns' => [],
            'routines' => [],
            'default_privileges' => [],
            'roles' => ['granted' => [], 'available' => [], 'default' => [], 'members' => []],
            'grants' => [],
            'catalog' => $p->catalog(),
            'descriptions' => [],
            'features' => self::features(),
        ];
        if ($r === null) {
            return $state;
        }
        $oid = (int) $r['oid'];
        $state['account'] += [
            'attributes' => [
                'superuser' => (bool) $r['rolsuper'], 'createdb' => (bool) $r['rolcreatedb'], 'createrole' => (bool) $r['rolcreaterole'],
                'login' => (bool) $r['rolcanlogin'], 'replication' => (bool) $r['rolreplication'], 'bypassrls' => (bool) $r['rolbypassrls'],
                'inherit' => (bool) $r['rolinherit'], 'connection_limit' => (int) $r['rolconnlimit'],
                'valid_until' => $r['rolvaliduntil'] === null ? null : (string) $r['rolvaliduntil'],
            ],
            'locked' => !$r['rolcanlogin'],
        ];
        $state['roles'] = $this->readMemberships($oid);
        $state['databases'] = $this->readDatabases($oid);
        $state['schemas'] = $this->readSchemas($oid, $currentDb);
        $state['tables'] = $this->readTables($oid, $currentDb);
        $state['columns'] = $this->readColumns($oid, $currentDb);
        $state['routines'] = $this->readRoutines($oid, $currentDb);
        $state['default_privileges'] = $this->readDefaultPrivileges($oid, $currentDb);
        $state = $this->withPassedOn($state, $user, $currentDb);
        try {
            $state['grants'] = $this->db->userGrants($user, null);
        } catch (\Throwable $e) {
        }
        return $state;
    }

    private static function features(): array
    {
        return [
            'global' => false, 'databases' => true, 'tables' => true, 'columns' => true, 'schemas' => true,
            'roles' => true, 'default_roles' => false, 'role_host' => false, 'limits' => [], 'lock' => true,
            'password_expire' => false, 'require_ssl' => false, 'attributes' => array_merge(PgSqlPrivilegePlanner::ATTRIBUTES, ['connection_limit', 'valid_until']),
            'deny' => false, 'server_roles' => false, 'db_roles' => false, 'create_role' => true, 'rename' => true,
            'clone' => true, 'host' => false, 'object_db' => true,
        ];
    }

    /** Mark privileges the role passed on: revoking them needs CASCADE and takes them from those accounts too. */
    private function withPassedOn(array $state, string $user, string $db): array
    {
        $fields = ['databases' => ['db'], 'schemas' => ['schema'], 'tables' => ['schema', 'table'], 'columns' => ['schema', 'table', 'column']];
        $key = static fn(string $level, array $row): string => json_encode([$level, array_map(static fn($f) => $row[$f], $fields[$level])]);
        $grantable = false;
        foreach (array_keys($fields) as $level) {
            $grantable = $grantable || array_column($state[$level], 'grantable');
        }
        if (!$grantable) {
            return $state;
        }
        $grants = [];
        foreach ($this->rows(
            "SELECT o.level, o.a, o.b, o.c, e.privilege_type AS priv, pg_get_userbyid(e.grantor) AS grantor,
                    CASE WHEN e.grantee = 0 THEN 'PUBLIC' ELSE pg_get_userbyid(e.grantee)::text END AS grantee
             FROM (
                SELECT 'databases' AS level, datname::text AS a, NULL::text AS b, NULL::text AS c, datacl AS acl, datdba AS owner FROM pg_database
                UNION ALL SELECT 'schemas', nspname::text, NULL, NULL, nspacl, nspowner FROM pg_namespace
                UNION ALL SELECT 'tables', n.nspname::text, c.relname::text, NULL, c.relacl, c.relowner
                    FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relacl IS NOT NULL
                UNION ALL SELECT 'columns', n.nspname::text, c.relname::text, a.attname::text, a.attacl, c.relowner
                    FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE a.attacl IS NOT NULL
             ) o CROSS JOIN LATERAL aclexplode(o.acl) e
             WHERE e.grantor <> o.owner",
        ) as $g) {
            $names = array_values(array_filter([$g['a'], $g['b'], $g['c']], static fn($n) => $n !== null));
            $edge = ['object' => json_encode([$g['level'], $names]), 'priv' => $g['priv'], 'grantor' => $g['grantor'], 'grantee' => $g['grantee']];
            $grants[] = $edge;
            if ($g['level'] === 'columns') { // a privilege on the table allows to pass on its columns
                $grants[] = ['object' => json_encode(['tables', array_slice($names, 0, 2)])] + $edge;
            }
        }
        $passedOn = self::passedOn($grants, $user);
        foreach (array_keys($fields) as $level) {
            foreach ($state[$level] as &$row) {
                if (isset($passedOn[$key($level, $row)])) {
                    $row['passed_on'] = $passedOn[$key($level, $row)];
                }
            }
            unset($row);
        }
        return $state;
    }

    /** PrivilegeState.roles: roles the role is in, roles it could be granted, and its members. */
    private function readMemberships(int $oid): array
    {
        $roles = ['granted' => [], 'available' => [], 'default' => [], 'members' => []];
        // PostgreSQL 16+: a membership per grantor, with options; the server assumes the bootstrap superuser
        // (oid 10) as the grantor when a superuser revokes
        $perGrantor = $this->pp()->atLeast(160000);
        foreach ($this->rows(
            'SELECT g.rolname, m.admin_option, pg_get_userbyid(m.grantor) AS grantor, ' . ($perGrantor
                ? 'm.inherit_option, m.set_option, m.grantor = 10 AND (SELECT rolsuper FROM pg_roles WHERE rolname = current_user) AS is_default'
                : 'true AS inherit_option, true AS set_option, true AS is_default') . '
             FROM pg_auth_members m JOIN pg_roles g ON g.oid = m.roleid WHERE m.member = ? ORDER BY g.rolname',
            [$oid],
        ) as $m) {
            $name = $m['rolname'];
            $role = $granted[$name] ?? ['name' => $name, 'host' => null, 'admin' => false, 'inherit' => false, 'set' => false];
            foreach (['admin', 'inherit', 'set'] as $option) {
                $role[$option] = $role[$option] || $m[$option . '_option'];
            }
            $role['grantors'][] = $m['is_default'] ? null : $m['grantor'];
            $granted[$name] = $role;
        }
        foreach ($granted ?? [] as $role) {
            if ($perGrantor && $role['admin']) {
                $role['passed_on'] = $this->membersAddedBy($oid, $role['name']);
            }
            $roles['granted'][] = array_filter($role, static fn($v) => $v !== [] && $v !== [null]);
        }
        foreach ($this->rows(
            'SELECT u.rolname FROM pg_auth_members m JOIN pg_roles u ON u.oid = m.member WHERE m.roleid = ? ORDER BY u.rolname',
            [$oid],
        ) as $m) {
            $roles['members'][] = $m['rolname'];
        }
        foreach ($this->rows('SELECT rolname, rolcanlogin FROM pg_roles WHERE oid <> ? ORDER BY rolname LIKE \'pg\\_%\', rolname', [$oid]) as $m) {
            $roles['available'][] = ['name' => $m['rolname'], 'host' => null, 'login' => (bool) $m['rolcanlogin'], 'predefined' => strpos($m['rolname'], 'pg_') === 0];
        }
        return $roles;
    }

    /** Members of $role that $oid added, directly or through others. @return string[] */
    private function membersAddedBy(int $oid, string $role): array
    {
        return array_column($this->rows(
            'WITH RECURSIVE added(oid) AS (
                SELECT m.member FROM pg_auth_members m WHERE m.grantor = ? AND m.roleid = (SELECT oid FROM pg_roles WHERE rolname = ?)
                UNION SELECT m.member FROM pg_auth_members m JOIN added a ON a.oid = m.grantor
                    WHERE m.roleid = (SELECT oid FROM pg_roles WHERE rolname = ?)
             ) SELECT r.rolname FROM added a JOIN pg_roles r ON r.oid = a.oid WHERE r.oid <> ? ORDER BY 1',
            [$oid, $role, $role, $oid],
        ), 'rolname');
    }

    protected function cloneable(array $from, array $to): array
    {
        [$from, $rest] = parent::cloneable($from, $to);
        $flags = array_diff(PgSqlPrivilegePlanner::ATTRIBUTES, ['login', 'inherit']);
        foreach ($flags as $flag) {
            if ($from['account']['attributes'][$flag] && !$to['account']['attributes'][$flag]) {
                $rest[] = strtoupper($flag);
            }
        }
        foreach (['databases', 'schemas', 'tables', 'columns'] as $level) {
            foreach ($from[$level] as $row) {
                if (!empty($row['grantable']) && empty($row['is_owner'])) {
                    $name = implode('.', array_filter([$row['schema'] ?? ($row['db'] ?? null), $row['table'] ?? null, $row['column'] ?? null]));
                    $rest[] = 'GRANT ' . implode(', ', array_unique($row['grantable'])) . ' ON ' . $name . ' … WITH GRANT OPTION';
                }
            }
        }
        return [$from, array_merge($rest, $this->otherDependencies($from['account']['user']))];
    }

    /**
     * What the role has besides the levels of the editor, as described by the server: owned objects, functions,
     * types, default privileges, policies, system tables; and the other databases in which it has anything.
     * @return string[]
     */
    private function otherDependencies(string $user): array
    {
        return array_column($this->rows(
            "SELECT DISTINCT CASE
                WHEN s.dbid NOT IN (0, d.oid) THEN 'DATABASE ' || quote_ident(o.datname)
                WHEN s.deptype = 'o' THEN 'OWNER: ' || pg_describe_object(s.classid, s.objid, s.objsubid)
                ELSE pg_describe_object(s.classid, s.objid, s.objsubid) END AS what
             FROM pg_shdepend s JOIN pg_database d ON d.datname = current_database() LEFT JOIN pg_database o ON o.oid = s.dbid
             WHERE s.refclassid = 'pg_authid'::regclass AND s.refobjid = (SELECT oid FROM pg_roles WHERE rolname = ?)
               AND s.classid <> 'pg_auth_members'::regclass
               AND NOT (s.deptype = 'a' AND s.dbid IN (0, d.oid) AND (s.classid IN ('pg_database'::regclass, 'pg_namespace'::regclass)
                    OR s.classid = 'pg_class'::regclass AND EXISTS (SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                        WHERE c.oid = s.objid AND " . self::USER_SCHEMAS . ')))
             ORDER BY 1',
            [$user],
        ), 'what');
    }

    /** Privileges on all databases of the cluster (shared catalog), own and via PUBLIC. */
    private function readDatabases(int $oid): array
    {
        $dbs = [];
        foreach ($this->rows(
            "SELECT d.datname, pg_get_userbyid(d.datdba) AS owner, d.datdba = ? AS is_owner FROM pg_database d
             WHERE NOT d.datistemplate AND d.datallowconn ORDER BY d.datname",
            [$oid],
        ) as $d) {
            $dbs[$d['datname']] = ['db' => $d['datname'], 'owner' => $d['owner'], 'is_owner' => (bool) $d['is_owner'], 'privileges' => [], 'public' => []];
        }
        foreach ($this->rows(
            "SELECT d.datname, a.privilege_type, a.grantee, a.is_grantable AND a.grantee <> d.datdba AS grantable,
                    CASE WHEN a.grantor <> d.datdba THEN pg_get_userbyid(a.grantor) END AS grantor FROM pg_database d
             CROSS JOIN LATERAL aclexplode(COALESCE(d.datacl, acldefault('d', d.datdba))) a
             WHERE (a.grantee = ? OR a.grantee = 0) AND NOT d.datistemplate AND d.datallowconn",
            [$oid],
        ) as $a) {
            if ((int) $a['grantee'] === 0) {
                $dbs[$a['datname']]['public'][] = $a['privilege_type'];
            } else {
                self::addAclEntry($dbs[$a['datname']], 'privileges', $a['privilege_type'], $a['grantor'], (bool) $a['grantable']);
            }
        }
        return array_map([self::class, 'finishAclRow'], array_values($dbs));
    }

    private function readSchemas(int $oid, string $db): array
    {
        $out = [];
        foreach ($this->rows(
            "SELECT n.nspname, n.nspowner = a.grantee AS is_owner, a.privilege_type, a.is_grantable AND a.grantee <> n.nspowner AS grantable,
                    CASE WHEN a.grantor <> n.nspowner THEN pg_get_userbyid(a.grantor) END AS grantor
             FROM pg_namespace n CROSS JOIN LATERAL aclexplode(COALESCE(n.nspacl, acldefault('n', n.nspowner))) a
             WHERE a.grantee = ? AND " . self::USER_SCHEMAS . " ORDER BY n.nspname",
            [$oid],
        ) as $s) {
            $k = $s['nspname'];
            $out[$k] = $out[$k] ?? ['db' => $db, 'schema' => $k, 'is_owner' => (bool) $s['is_owner'], 'privileges' => []];
            self::addAclEntry($out[$k], 'privileges', $s['privilege_type'], $s['grantor'], (bool) $s['grantable']);
        }
        return array_map([self::class, 'finishAclRow'], array_values($out));
    }

    /** Tables, views and sequences. */
    private function readTables(int $oid, string $db): array
    {
        $tables = [];
        foreach ($this->rows(
            "SELECT n.nspname, c.relname, c.relkind, a.privilege_type, a.is_grantable AND a.grantee <> c.relowner AS grantable,
                    CASE WHEN a.grantor <> c.relowner THEN pg_get_userbyid(a.grantor) END AS grantor
             FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             CROSS JOIN LATERAL aclexplode(COALESCE(c.relacl, acldefault((CASE WHEN c.relkind = 'S' THEN 's' ELSE 'r' END)::\"char\", c.relowner))) a
             WHERE a.grantee = ? AND c.relkind IN ('r','p','v','m','f','S') AND " . self::USER_SCHEMAS . "
             ORDER BY 1, 2",
            [$oid],
        ) as $t) {
            $k = $t['nspname'] . "\0" . $t['relname'];
            $tables[$k]['db'] = $db;
            $tables[$k]['schema'] = $t['nspname'];
            $tables[$k]['table'] = $t['relname'];
            $tables[$k]['kind'] = $t['relkind'] === 'S' ? 'sequence' : 'table';
            self::addAclEntry($tables[$k], 'privileges', $t['privilege_type'], $t['grantor'], (bool) $t['grantable']);
        }
        return array_map([self::class, 'finishAclRow'], array_values($tables));
    }

    private function readColumns(int $oid, string $db): array
    {
        $out = [];
        foreach ($this->rows(
            "SELECT n.nspname, c.relname, att.attname, a.privilege_type, a.is_grantable AND a.grantee <> c.relowner AS grantable,
                    CASE WHEN a.grantor <> c.relowner THEN pg_get_userbyid(a.grantor) END AS grantor
             FROM pg_attribute att JOIN pg_class c ON c.oid = att.attrelid JOIN pg_namespace n ON n.oid = c.relnamespace
             CROSS JOIN LATERAL aclexplode(att.attacl) a
             WHERE att.attacl IS NOT NULL AND a.grantee = ? AND att.attnum > 0 AND NOT att.attisdropped AND " . self::USER_SCHEMAS . "
             ORDER BY 1, 2, 3",
            [$oid],
        ) as $c) {
            $k = $c['nspname'] . "\0" . $c['relname'] . "\0" . $c['attname'];
            $out[$k] = $out[$k] ?? ['db' => $db, 'schema' => $c['nspname'], 'table' => $c['relname'], 'column' => $c['attname'], 'privileges' => []];
            self::addAclEntry($out[$k], 'privileges', $c['privilege_type'], $c['grantor'], (bool) $c['grantable']);
        }
        return array_map([self::class, 'finishAclRow'], array_values($out));
    }

    private function readRoutines(int $oid, string $db): array
    {
        $out = [];
        foreach ($this->rows(
            "SELECT n.nspname, p.proname, pg_get_function_identity_arguments(p.oid) AS args, array_to_json(array_agg(a.privilege_type)) AS privs
             FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace CROSS JOIN LATERAL aclexplode(p.proacl) a
             WHERE p.proacl IS NOT NULL AND a.grantee = ? AND " . self::USER_SCHEMAS . " GROUP BY 1, 2, 3 ORDER BY 1, 2",
            [$oid],
        ) as $f) {
            $out[] = ['db' => $db, 'schema' => $f['nspname'], 'name' => $f['proname'] . '(' . $f['args'] . ')', 'kind' => 'FUNCTION', 'privileges' => json_decode((string) $f['privs'], true) ?: []];
        }
        return $out;
    }

    /** ALTER DEFAULT PRIVILEGES entries; [] when the catalog cannot be read. */
    private function readDefaultPrivileges(int $oid, string $db): array
    {
        $types = ['r' => 'TABLES', 'S' => 'SEQUENCES', 'f' => 'FUNCTIONS', 'T' => 'TYPES', 'n' => 'SCHEMAS'];
        $out = [];
        try {
            foreach ($this->rows(
                "SELECT pg_get_userbyid(d.defaclrole) AS owner, n.nspname, d.defaclobjtype, array_to_json(array_agg(a.privilege_type)) AS privs
                 FROM pg_default_acl d LEFT JOIN pg_namespace n ON n.oid = d.defaclnamespace CROSS JOIN LATERAL aclexplode(d.defaclacl) a
                 WHERE a.grantee = ? GROUP BY 1, 2, 3 ORDER BY 1, 2, 3",
                [$oid],
            ) as $d) {
                $out[] = [
                    'db' => $db, 'owner' => $d['owner'], 'schema' => $d['nspname'],
                    'object_type' => $types[$d['defaclobjtype']] ?? $d['defaclobjtype'], 'privileges' => json_decode((string) $d['privs'], true) ?: [],
                ];
            }
        } catch (\PDOException $e) {
        }
        return $out;
    }

    public function objects(string $db): array
    {
        if ($db !== $this->db->currentDatabase()) {
            $this->db->select($db);
        }
        $schemas = array_column($this->rows("SELECT n.nspname FROM pg_namespace n WHERE " . self::USER_SCHEMAS . " ORDER BY 1"), 'nspname');
        $tables = [];
        foreach ($this->rows(
            "SELECT n.nspname, c.relname, c.relkind,
                    (SELECT array_to_json(array_agg(a.attname ORDER BY a.attnum)) FROM pg_attribute a
                     WHERE a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped) AS cols
             FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE c.relkind IN ('r','p','v','m','f','S') AND " . self::USER_SCHEMAS . " ORDER BY 1, 2 LIMIT 5000",
        ) as $t) {
            $kind = $t['relkind'] === 'S' ? 'sequence' : (in_array($t['relkind'], ['v', 'm'], true) ? 'view' : 'table');
            $tables[] = ['schema' => $t['nspname'], 'name' => $t['relname'], 'kind' => $kind, 'columns' => $kind === 'sequence' ? [] : (json_decode((string) $t['cols'], true) ?: [])];
        }
        return ['db' => $db, 'schemas' => $schemas, 'tables' => $tables];
    }

    public function createRole(string $name, ?string $host): array
    {
        return $this->pp()->createRole($name);
    }

    public function dropRole(string $name, ?string $host): array
    {
        if ($name === (string) $this->value('SELECT current_user')) {
            throw ApiException::badRequest('Cannot drop the role you are logged in with');
        }
        return $this->pp()->dropRole($name);
    }
}
