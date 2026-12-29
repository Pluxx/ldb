<?php

declare(strict_types=1);

namespace Ldb\Privileges;

use Ldb\Http\ApiException;

/**
 * SQL Server: server role membership of a login, database user / role membership and
 * GRANT / DENY / REVOKE on database, schema, table and column level (basic editing).
 * Database-level statements run in their database (`db`).
 */
final class SqlSrvPrivilegePlanner extends AbstractPrivilegePlanner
{
    private const DATABASE = [
        'SELECT' => 'data', 'INSERT' => 'data', 'UPDATE' => 'data', 'DELETE' => 'data', 'EXECUTE' => 'data',
        'CREATE TABLE' => 'structure', 'CREATE VIEW' => 'structure', 'CREATE PROCEDURE' => 'structure',
        'CREATE FUNCTION' => 'structure', 'CREATE SCHEMA' => 'structure', 'CREATE TYPE' => 'structure',
        'ALTER' => 'structure', 'REFERENCES' => 'structure', 'ALTER ANY SCHEMA' => 'structure',
        'CONNECT' => 'admin', 'CONTROL' => 'admin', 'VIEW DEFINITION' => 'admin', 'SHOWPLAN' => 'admin',
        'VIEW DATABASE STATE' => 'admin', 'BACKUP DATABASE' => 'admin', 'BACKUP LOG' => 'admin',
        'ALTER ANY USER' => 'admin', 'ALTER ANY ROLE' => 'admin', 'TAKE OWNERSHIP' => 'admin',
    ];
    private const SCHEMA = [
        'SELECT' => 'data', 'INSERT' => 'data', 'UPDATE' => 'data', 'DELETE' => 'data', 'EXECUTE' => 'data',
        'REFERENCES' => 'structure', 'ALTER' => 'structure', 'CREATE SEQUENCE' => 'structure',
        'CONTROL' => 'admin', 'VIEW DEFINITION' => 'admin', 'TAKE OWNERSHIP' => 'admin', 'VIEW CHANGE TRACKING' => 'admin',
    ];
    private const TABLE = [
        'SELECT' => 'data', 'INSERT' => 'data', 'UPDATE' => 'data', 'DELETE' => 'data',
        'REFERENCES' => 'structure', 'ALTER' => 'structure',
        'CONTROL' => 'admin', 'VIEW DEFINITION' => 'admin', 'TAKE OWNERSHIP' => 'admin', 'VIEW CHANGE TRACKING' => 'admin',
    ];
    public const COLUMN = ['SELECT', 'UPDATE', 'REFERENCES'];
    /** PrivilegeChanges key => [catalog level, fields that identify an entry in the state] */
    private const PERMISSION_LEVELS = [
        'databases' => ['database', ['db']],
        'schemas' => ['schema', ['db', 'schema']],
        'tables' => ['table', ['db', 'schema', 'table']],
    ];

    public function catalog(): array
    {
        return [
            'global' => [],
            'database' => self::catalogLevel(self::DATABASE + $this->learnedAt('database')),
            'schema' => self::catalogLevel(self::SCHEMA + $this->learnedAt('schema')),
            'table' => self::catalogLevel(self::TABLE + $this->learnedAt('table')),
            'column' => self::catalogLevel(array_fill_keys(self::COLUMN, 'data')),
        ];
    }

    protected function allowedKeys(): array
    {
        return ['server_roles', 'db_roles', 'databases', 'schemas', 'tables', 'columns', 'account', 'create_db_user', 'rename', 'roles'];
    }

    public function ident(string $name, string $what = 'name'): string
    {
        $this->assertName($name, $what, 128);
        return '[' . str_replace(']', ']]', $name) . ']';
    }

    /** Quoted database user mapped to the login in $db (state db_users) or the login name. */
    private function dbUser(PrivilegePlan $plan, string $login, string $db): string
    {
        $users = $plan->current['db_users'] ?? [];
        if (array_key_exists($db, $users) && $users[$db] === null) {
            throw ApiException::badRequest('The login has no user in database ' . $db . ' (create one first)');
        }
        $u = $users[$db] ?? '';
        return $this->ident(is_string($u) && $u !== '' ? $u : $login, 'user name');
    }

    public function plan(string $user, ?string $host, array $changes, ?array $current = null): array
    {
        $this->checkKeys($changes);
        $plan = new PrivilegePlan($this->ident($user, 'login name'), $current);
        $this->planLock($plan, $this->section($changes, 'account'));
        // "roles" is an alias
        $this->planServerRoles($plan, array_merge_recursive($this->section($changes, 'server_roles'), $this->section($changes, 'roles')));
        $this->planNewDbUsers($plan, $user, $changes['create_db_user'] ?? []);
        $this->planDbRoles($plan, $user, $this->entries($changes, 'db_roles'));
        $changed = [];
        foreach (array_keys(self::PERMISSION_LEVELS) as $key) {
            $changed = $this->planPermissions($plan, $user, $key, $this->entries($changes, $key));
        }
        $this->planColumns($plan, $user, $this->entries($changes, 'columns'), $changed); // of the tables
        $this->planRename($plan, $user, $this->section($changes, 'rename'));
        return $plan->toArray();
    }

    private function planLock(PrivilegePlan $plan, array $account): void
    {
        self::checkOptions($account, ['lock', 'unlock'], 'account');
        $lock = $this->optBool($account, 'lock');
        if ($this->optBool($account, 'unlock') === true) {
            $lock = false;
        }
        if ($lock === null || ($plan->current !== null && (bool) ($plan->current['account']['locked'] ?? !$lock) === $lock)) {
            return;
        }
        $plan->add('ALTER LOGIN ' . $plan->grantee . ($lock ? ' DISABLE' : ' ENABLE'));
        if ($lock) {
            $plan->lockoutRisk('lock_self');
        }
    }

    /**
     * Role membership changes of {add, remove} that are not in effect yet, removals first.
     * @param array|null $state {available, granted} of the server or database; null = unknown
     * @return array<int,array{string,string}> [DROP|ADD, role name]
     */
    private function roleChanges(array $spec, ?array $state, string $what): array
    {
        $available = $state['available'] ?? null;
        $granted = $state['granted'] ?? null;
        $out = [];
        foreach (['remove' => 'DROP', 'add' => 'ADD'] as $op => $verb) {
            foreach ((array) ($spec[$op] ?? []) as $r) {
                $ref = $this->roleRef($r, false);
                if ($op === 'add' && $available !== null && !self::hasRole($available, $ref)) {
                    throw ApiException::badRequest('Unknown ' . $what . ': ' . $ref['name']);
                }
                if ($granted === null || self::hasRole($granted, $ref) !== ($op === 'add')) {
                    $out[] = [$verb, $ref['name']];
                }
            }
        }
        return $out;
    }

    private function planServerRoles(PrivilegePlan $plan, array $spec): void
    {
        foreach ($this->roleChanges($spec, $plan->current['roles'] ?? null, 'server role') as [$verb, $role]) {
            if ($verb === 'DROP' && in_array($role, ['sysadmin', 'securityadmin'], true)) {
                $plan->lockoutRisk('revoke_admin');
            }
            $plan->add('ALTER SERVER ROLE ' . $this->ident($role, 'role name') . ' ' . $verb . ' MEMBER ' . $plan->grantee);
        }
    }

    /** @param mixed $spec {db} or a list of them */
    private function planNewDbUsers(PrivilegePlan $plan, string $user, $spec): void
    {
        if (is_array($spec) && isset($spec['db'])) {
            $spec = [$spec];
        }
        $created = [];
        foreach ($this->entries(['create_db_user' => $spec], 'create_db_user') as $e) {
            $db = $this->nameField($e, 'db');
            if (!empty($plan->current['db_users'][$db])) {
                continue;
            }
            $plan->add('CREATE USER ' . $plan->grantee . ' FOR LOGIN ' . $plan->grantee, $db);
            $created[$db] = $user;
        }
        if ($plan->current !== null && $created) {
            // the statements that follow can count on these users
            $plan->current['db_users'] = $created + ($plan->current['db_users'] ?? []);
        }
    }

    private function planDbRoles(PrivilegePlan $plan, string $user, array $entries): void
    {
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db');
            $member = $this->dbUser($plan, $user, $db);
            foreach ($this->roleChanges($e, $plan->current['db_roles'][$db] ?? null, 'database role') as [$verb, $role]) {
                if ($verb === 'DROP' && $role === 'db_owner') {
                    $plan->lockoutRisk('revoke_db_owner');
                }
                $plan->add('ALTER ROLE ' . $this->ident($role, 'role name') . ' ' . $verb . ' MEMBER ' . $member, $db);
            }
        }
    }

    /**
     * GRANT / DENY / REVOKE on databases, schemas or tables ($key of PERMISSION_LEVELS).
     * @return array<string,array{add:string[],remove:string[],deny:string[]}> object (objectKey) => changes
     */
    private function planPermissions(PrivilegePlan $plan, string $user, string $key, array $entries): array
    {
        $changed = [];
        [$level, $fields] = self::PERMISSION_LEVELS[$key];
        $whitelist = $this->whitelist($level);
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db');
            if ($key === 'tables') {
                $e = self::withSchema($e);
            }
            $dbUser = $this->dbUser($plan, $user, $db);
            $ar = $this->addRemove($e, $whitelist, $level, [], true);
            $match = [];
            foreach ($fields as $f) {
                $match[$f] = $e[$f] ?? '';
            }
            $ar = self::effectiveIn($plan->current[$key] ?? null, $match, $ar);
            if ($key === 'databases' && (in_array('CONNECT', $ar['remove'], true) || in_array('CONNECT', $ar['deny'], true))) {
                $plan->lockoutRisk('revoke_connect');
            }
            $changed[self::objectKey($match, $fields)] = $ar;
            $on = $this->onClause($key, $e);
            $this->revokeOrDeny($plan, $ar, $on, $dbUser, $db, self::findState($plan->current[$key] ?? null, $match), implode('.', array_slice($match, -2)));
            if ($ar['add']) {
                $plan->add('GRANT ' . implode(', ', $ar['add']) . $on . ' TO ' . $dbUser, $db);
            }
        }
        return $changed;
    }

    /**
     * REVOKE and DENY. A permission held WITH GRANT OPTION can only be taken away with CASCADE, i.e. together
     * with what the account passed on; one granted by somebody else than the owner is only revoked AS that grantor.
     * @param array $row state row of the object, $label its name in warnings
     * @param string $columns " ([col])" for column permissions
     */
    private function revokeOrDeny(PrivilegePlan $plan, array $ar, string $on, string $dbUser, string $db, array $row, string $label, string $columns = ''): void
    {
        self::warnPassedOn($plan, array_merge($ar['remove'], $ar['deny']), $row, $label);
        $list = static fn(array $names): string => implode(', ', array_map(static fn($p) => $p . $columns, $names));
        $cascade = static fn(array $names): string => array_intersect($names, $row['grantable'] ?? []) ? ' CASCADE' : '';
        foreach (self::byGrantor($ar['remove'], $row) as $grantor => $names) {
            $as = (string) $grantor === '' ? '' : ' AS ' . $this->ident((string) $grantor, 'user name');
            $plan->add('REVOKE ' . $list($names) . $on . ' FROM ' . $dbUser . $cascade($names) . $as, $db);
        }
        if ($ar['deny']) {
            $plan->add('DENY ' . $list($ar['deny']) . $on . ' TO ' . $dbUser . $cascade($ar['deny']), $db);
        }
    }

    /**
     * Column permissions: one statement per table, state and privilege.
     * @param array<string,array{add:string[],remove:string[],deny:string[]}> $tables of planPermissions
     */
    private function planColumns(PrivilegePlan $plan, string $user, array $entries, array $tables): void
    {
        $fields = ['db', 'schema', 'table'];
        $byTable = [];
        $changed = [];
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db');
            $e = self::withSchema($e);
            $col = $this->nameField($e, 'column');
            $this->ident($col, 'column name');
            $ar = $this->addRemove($e, self::COLUMN, 'column ' . $col, [], true);
            $match = ['db' => $db, 'schema' => $e['schema'], 'table' => $e['table'] ?? '', 'column' => $col];
            $ar = self::effectiveIn($plan->current['columns'] ?? null, $match, $ar);
            $on = $this->objName($e);
            $dbUser = $this->dbUser($plan, $user, $db);
            $k = self::objectKey($match, $fields);
            foreach (array_merge(...array_values($ar)) as $p) {
                $changed[$k . "\0" . $col . "\0" . $p] = true;
            }
            $row = self::findState($plan->current['columns'] ?? null, $match);
            if (isset($row['grantable']) || isset($row['grantors'])) {
                $this->revokeOrDeny($plan, $ar, ' ON OBJECT::' . $on, $dbUser, $db, $row, $match['table'] . '.' . $col, ' (' . $this->ident($col) . ')');
                $ar['remove'] = $ar['deny'] = [];
            }
            $byTable[$k] = ($byTable[$k] ?? []) + ['db' => $db, 'on' => $on, 'user' => $dbUser];
            foreach (['add', 'remove', 'deny'] as $op) {
                foreach ($ar[$op] as $p) {
                    $byTable[$k][$op][$p][] = $col;
                }
            }
        }
        $dropped = array_map(static fn(array $ar): array => array_merge(...array_values($ar)), $tables);
        foreach (self::keptColumns($plan->current['columns'] ?? null, $dropped, $changed, $fields) as $kept) {
            $row = $kept['row'];
            $k = self::objectKey($row, $fields);
            $dbUser = $this->dbUser($plan, $user, $row['db']);
            $byTable[$k] = ($byTable[$k] ?? []) + ['db' => $row['db'], 'on' => $this->objName($row), 'user' => $dbUser];
            foreach ($kept['denied'] as $p) {
                $byTable[$k]['deny'][$p][] = $row['column'];
            }
            // a DENY on the table is meant for all columns: a column grant would override it
            foreach (array_diff($kept['privileges'], $tables[$k]['deny'], $kept['denied']) as $p) {
                if (in_array($p, $row['grantable'] ?? [], true)) {
                    $plan->add('GRANT ' . $p . ' (' . $this->ident($row['column']) . ') ON OBJECT::' . $byTable[$k]['on'] . ' TO ' . $dbUser . ' WITH GRANT OPTION', $row['db']);
                } else {
                    $byTable[$k]['add'][$p][] = $row['column'];
                }
            }
        }
        foreach ($byTable as $t) {
            foreach (['remove' => ['REVOKE', ' FROM '], 'deny' => ['DENY', ' TO '], 'add' => ['GRANT', ' TO ']] as $op => [$verb, $prep]) {
                foreach (self::COLUMN as $p) {
                    if (!empty($t[$op][$p])) {
                        $plan->add($verb . ' ' . $p . ' (' . $this->columnList($t[$op][$p]) . ') ON OBJECT::' . $t['on'] . $prep . $t['user'], $t['db']);
                    }
                }
            }
        }
    }

    private function planRename(PrivilegePlan $plan, string $user, array $rename): void
    {
        $new = isset($rename['user']) && is_string($rename['user']) ? $rename['user'] : '';
        if ($new !== '' && $new !== $user) {
            $plan->add('ALTER LOGIN ' . $plan->grantee . ' WITH NAME = ' . $this->ident($new, 'login name'));
            $plan->lockoutRisk('rename_self');
        }
    }

    /** $ar without what the state list already grants or denies on the matching object. */
    private static function effectiveIn(?array $list, array $match, array $ar): array
    {
        return self::effective($ar, self::findPrivs($list, $match), self::findPrivs($list, $match, 'denied'));
    }

    private static function withSchema(array $e): array
    {
        if (!isset($e['schema']) || $e['schema'] === '') {
            $e['schema'] = 'dbo';
        }
        return $e;
    }

    /** Securable of an entry; database permissions name none. */
    private function onClause(string $key, array $e): string
    {
        switch ($key) {
            case 'schemas':
                return ' ON SCHEMA::' . $this->ident($this->nameField($e, 'schema'), 'schema name');
            case 'tables':
                return ' ON OBJECT::' . $this->objName($e);
            default:
                return '';
        }
    }

    private function objName(array $e): string
    {
        $schema = isset($e['schema']) && is_string($e['schema']) && $e['schema'] !== '' ? $e['schema'] : 'dbo';
        return $this->ident($schema, 'schema name') . '.' . $this->ident($this->nameField($e, 'table'), 'table name');
    }

    public function createRole(string $name, string $db): array
    {
        return [self::stmt('CREATE ROLE ' . $this->ident($name, 'role name'), $db)];
    }

    public function dropRole(string $name, string $db): array
    {
        return [self::stmt('DROP ROLE ' . $this->ident($name, 'role name'), $db)];
    }
}
