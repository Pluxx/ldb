<?php

declare(strict_types=1);

namespace Ldb\Privileges;

use Ldb\Http\ApiException;

/**
 * MySQL / MariaDB / Percona privilege statements. Account and role names are quoted as
 * identifiers (`user`@`host`), which does not depend on NO_BACKSLASH_ESCAPES; the empty
 * (anonymous) user name is written as ''.
 */
final class MySqlPrivilegePlanner extends AbstractPrivilegePlanner
{
    /** Static global privileges (MySQL 5.7/8.0), group data|structure|admin (phpMyAdmin grouping). */
    private const GLOBAL_MYSQL = [
        'SELECT' => 'data', 'INSERT' => 'data', 'UPDATE' => 'data', 'DELETE' => 'data', 'FILE' => 'data',
        'CREATE' => 'structure', 'ALTER' => 'structure', 'INDEX' => 'structure', 'DROP' => 'structure',
        'CREATE TEMPORARY TABLES' => 'structure', 'SHOW VIEW' => 'structure', 'CREATE ROUTINE' => 'structure',
        'ALTER ROUTINE' => 'structure', 'EXECUTE' => 'structure', 'CREATE VIEW' => 'structure',
        'EVENT' => 'structure', 'TRIGGER' => 'structure', 'CREATE TABLESPACE' => 'structure',
        'GRANT OPTION' => 'admin', 'SUPER' => 'admin', 'PROCESS' => 'admin', 'RELOAD' => 'admin',
        'SHUTDOWN' => 'admin', 'SHOW DATABASES' => 'admin', 'LOCK TABLES' => 'admin', 'REFERENCES' => 'admin',
        'REPLICATION CLIENT' => 'admin', 'REPLICATION SLAVE' => 'admin', 'CREATE USER' => 'admin',
    ];
    /** MySQL 8.0 additions (static) */
    private const GLOBAL_MYSQL8 = ['CREATE ROLE' => 'admin', 'DROP ROLE' => 'admin'];
    /** Common MySQL 8 dynamic privileges (more are taken from SHOW PRIVILEGES at runtime). */
    private const DYNAMIC_MYSQL8 = [
        'APPLICATION_PASSWORD_ADMIN', 'AUDIT_ADMIN', 'BACKUP_ADMIN', 'BINLOG_ADMIN', 'BINLOG_ENCRYPTION_ADMIN',
        'CLONE_ADMIN', 'CONNECTION_ADMIN', 'ENCRYPTION_KEY_ADMIN', 'FLUSH_OPTIMIZER_COSTS', 'FLUSH_STATUS',
        'FLUSH_TABLES', 'FLUSH_USER_RESOURCES', 'GROUP_REPLICATION_ADMIN', 'INNODB_REDO_LOG_ARCHIVE',
        'PERSIST_RO_VARIABLES_ADMIN', 'REPLICATION_APPLIER', 'REPLICATION_SLAVE_ADMIN', 'RESOURCE_GROUP_ADMIN',
        'RESOURCE_GROUP_USER', 'ROLE_ADMIN', 'SERVICE_CONNECTION_ADMIN', 'SESSION_VARIABLES_ADMIN', 'SET_USER_ID',
        'SHOW_ROUTINE', 'SYSTEM_USER', 'SYSTEM_VARIABLES_ADMIN', 'TABLE_ENCRYPTION_ADMIN', 'XA_RECOVER_ADMIN',
    ];
    /** MariaDB 10.5+ additions */
    private const GLOBAL_MARIADB = [
        'DELETE HISTORY' => 'data',
        'BINLOG ADMIN' => 'admin', 'BINLOG MONITOR' => 'admin', 'BINLOG REPLAY' => 'admin',
        'CONNECTION ADMIN' => 'admin', 'FEDERATED ADMIN' => 'admin', 'READ_ONLY ADMIN' => 'admin',
        'REPLICATION MASTER ADMIN' => 'admin', 'REPLICATION SLAVE ADMIN' => 'admin', 'SET USER' => 'admin',
        'SLAVE MONITOR' => 'admin',
    ];
    private const DATABASE = [
        'SELECT' => 'data', 'INSERT' => 'data', 'UPDATE' => 'data', 'DELETE' => 'data',
        'CREATE' => 'structure', 'ALTER' => 'structure', 'INDEX' => 'structure', 'DROP' => 'structure',
        'CREATE TEMPORARY TABLES' => 'structure', 'SHOW VIEW' => 'structure', 'CREATE ROUTINE' => 'structure',
        'ALTER ROUTINE' => 'structure', 'EXECUTE' => 'structure', 'CREATE VIEW' => 'structure',
        'EVENT' => 'structure', 'TRIGGER' => 'structure',
        'GRANT OPTION' => 'admin', 'LOCK TABLES' => 'admin', 'REFERENCES' => 'admin',
    ];
    private const TABLE = [
        'SELECT' => 'data', 'INSERT' => 'data', 'UPDATE' => 'data', 'DELETE' => 'data',
        'CREATE' => 'structure', 'ALTER' => 'structure', 'INDEX' => 'structure', 'DROP' => 'structure',
        'SHOW VIEW' => 'structure', 'CREATE VIEW' => 'structure', 'TRIGGER' => 'structure',
        'GRANT OPTION' => 'admin', 'REFERENCES' => 'admin',
    ];
    public const COLUMN = ['SELECT', 'INSERT', 'UPDATE', 'REFERENCES'];
    private const ALIASES = ['GRANT' => 'GRANT OPTION', 'REPLICATION REPLICA' => 'REPLICATION SLAVE', 'SLAVE MONITOR' => 'SLAVE MONITOR', 'REPLICA MONITOR' => 'SLAVE MONITOR', 'DELETE VERSIONING ROWS' => 'DELETE HISTORY'];
    /** Revoking any of these from the login account itself needs confirm_self. */
    private const CRITICAL = ['SUPER', 'CREATE USER', 'GRANT OPTION', 'SYSTEM_USER', 'ROLE_ADMIN', 'CONNECTION_ADMIN', 'CONNECTION ADMIN', 'SET USER', 'SET_USER_ID'];
    public const LIMITS = ['max_queries_per_hour', 'max_updates_per_hour', 'max_connections_per_hour', 'max_user_connections'];

    private bool $mariaDb;
    private string $version;
    /** @var array<string,string> name => group */
    private array $global;

    /**
     * @param string[] $extraGlobal further global privilege names reported by SHOW PRIVILEGES
     */
    public function __construct(bool $mariaDb, string $version, array $extraGlobal = [])
    {
        $this->mariaDb = $mariaDb;
        $this->version = $version;
        $g = self::GLOBAL_MYSQL;
        if ($mariaDb) {
            $g += self::GLOBAL_MARIADB + $this->showCreateRoutine();
        } elseif ($this->atLeast('8.0.0')) {
            $g += self::GLOBAL_MYSQL8;
            foreach (self::DYNAMIC_MYSQL8 as $p) {
                $g[$p] = 'admin';
            }
        }
        foreach ($extraGlobal as $p) {
            $p = self::canon((string) $p);
            if (preg_match('/^[A-Z][A-Z_]*( [A-Z_]+)*$/', $p) && !in_array($p, ['USAGE', 'PROXY', 'ALL', 'ALL PRIVILEGES'], true) && !isset($g[$p])) {
                $g[$p] = 'admin';
            }
        }
        $this->global = $g;
    }

    /** @return array<string,string> SHOW CREATE ROUTINE, a privilege of MariaDB 11.3+ */
    private function showCreateRoutine(): array
    {
        return $this->mariaDb && $this->atLeast('11.3.0') ? ['SHOW CREATE ROUTINE' => 'structure'] : [];
    }

    /** Dynamic privileges of MySQL 8 are the ones written with underscores. */
    public function isDynamic(string $privilege): bool
    {
        return !$this->mariaDb && strpos($privilege, '_') !== false;
    }

    private function atLeast(string $v): bool
    {
        $num = preg_match('/^(\d+\.\d+\.\d+)/', $this->version, $m) ? $m[1] : '0.0.0';
        return version_compare($num, $v, '>=');
    }

    public function supportsRoles(): bool
    {
        return $this->mariaDb ? $this->atLeast('10.0.5') : $this->atLeast('8.0.0');
    }

    /** ALTER USER … ACCOUNT LOCK / UNLOCK: MySQL 5.7.6+, MariaDB 10.4.2+. */
    public function supportsAccountLock(): bool
    {
        return $this->mariaDb ? $this->atLeast('10.4.2') : $this->atLeast('5.7.6');
    }

    /** ALTER USER … PASSWORD EXPIRE [NEVER|DEFAULT|INTERVAL n DAY]: MySQL 5.7.4+, MariaDB 10.4.3+. */
    public function supportsPasswordExpire(): bool
    {
        return $this->mariaDb ? $this->atLeast('10.4.3') : $this->atLeast('5.7.4');
    }

    /** MariaDB roles have no host part; MySQL 8 roles are `name`@`host`. */
    public function rolesHaveHost(): bool
    {
        return !$this->mariaDb;
    }

    public function catalog(): array
    {
        $db = self::DATABASE;
        $tb = self::TABLE;
        if ($this->mariaDb) {
            $db['DELETE HISTORY'] = 'data';
            $tb['DELETE HISTORY'] = 'data';
            $db += $this->showCreateRoutine();
        }
        return [
            'global' => self::catalogLevel($this->global + $this->learnedAt('global')),
            'database' => self::catalogLevel($db + $this->learnedAt('database')),
            'table' => self::catalogLevel($tb + $this->learnedAt('table')),
            'column' => self::catalogLevel(array_fill_keys(self::COLUMN, 'data')),
        ];
    }

    /** All privileges of a level that ALL PRIVILEGES stands for (GRANT OPTION excluded). */
    public function allOf(string $level): array
    {
        $c = $this->catalog();
        $names = array_column($c[$level] ?? [], 'name');
        if ($level === 'global') {
            // ALL on *.* means the static privileges only (dynamic ones are listed separately)
            $static = array_keys(self::GLOBAL_MYSQL + ($this->mariaDb ? self::GLOBAL_MARIADB + $this->showCreateRoutine() : ($this->atLeast('8.0.0') ? self::GLOBAL_MYSQL8 : [])));
            $names = array_values(array_intersect($names, $static));
        }
        return array_values(array_filter($names, static fn($n) => $n !== 'GRANT OPTION'));
    }

    protected function allowedKeys(): array
    {
        return ['global', 'databases', 'tables', 'columns', 'roles', 'limits', 'account', 'rename'];
    }

    // ------------------------------------------------------------------ quoting

    public function ident(string $name, string $what = 'name', int $max = 64): string
    {
        $this->assertName($name, $what, $max);
        return '`' . str_replace('`', '``', $name) . '`';
    }

    public function account(string $user, ?string $host): string
    {
        $this->assertName($user, 'user name', 128, true);
        $host = $host === null || $host === '' ? '%' : $host;
        $this->assertName($host, 'host', 255);
        return ($user === '' ? "''" : '`' . str_replace('`', '``', $user) . '`') . '@`' . str_replace('`', '``', $host) . '`';
    }

    public function role(array $ref): string
    {
        if ($this->mariaDb) {
            return $this->ident($ref['name'], 'role name', 128);
        }
        return $this->account($ref['name'], $ref['host'] ?? '%');
    }

    /**
     * `db`.* — a database-level grant target is a pattern (`_` and `%` are wildcards), so a literal
     * name is escaped; an existing wildcard pattern ($pattern) is used exactly as stored.
     */
    private function onDb(string $db, bool $pattern = false): string
    {
        $this->assertName($db, 'database name', 64);
        return $this->ident($pattern ? $db : MySqlGrantParser::escapePattern($db), 'database name', 192) . '.*';
    }

    private function onTable(string $db, string $table): string
    {
        return $this->ident($db, 'database name') . '.' . $this->ident($table, 'table name');
    }

    // ------------------------------------------------------------------ plan

    public function plan(string $user, ?string $host, array $changes, ?array $current = null): array
    {
        $this->checkKeys($changes);
        // MariaDB roles are plain names (no host part)
        $acct = $this->mariaDb && !empty($current['account']['is_role'])
            ? $this->ident($user, 'role name', 128)
            : $this->account($user, $host);
        $plan = new PrivilegePlan($acct, $current);
        $this->planAccountOptions($plan, $this->section($changes, 'account'), $changes);
        $roles = $this->section($changes, 'roles');
        $this->planRoles($plan, $roles);
        $this->planGlobal($plan, $this->section($changes, 'global'));
        $this->planDatabases($plan, $this->entries($changes, 'databases'));
        $revoked = $this->planTables($plan, $this->entries($changes, 'tables'));
        $this->planColumns($plan, $this->entries($changes, 'columns'), $revoked);
        $this->planDefaultRoles($plan, $roles); // after the role grants
        $this->planRename($plan, $user, $host, $this->section($changes, 'rename')); // last
        return $plan->toArray();
    }

    /** One ALTER USER for REQUIRE, WITH limits, ACCOUNT LOCK and PASSWORD EXPIRE. */
    private function planAccountOptions(PrivilegePlan $plan, array $account, array $changes): void
    {
        self::checkOptions($account, ['lock', 'unlock', 'password_expire', 'require_ssl'], 'account');
        $parts = array_filter([
            $this->requireClause($plan, $account),
            $this->limitsClause($plan, $this->section($changes, 'limits')),
            $this->lockClause($plan, $account),
            $this->passwordExpireClause($plan, $account),
        ]);
        if ($parts) {
            $plan->add('ALTER USER ' . $plan->grantee . ' ' . implode(' ', $parts));
        }
    }

    private function requireClause(PrivilegePlan $plan, array $account): ?string
    {
        $r = $account['require_ssl'] ?? null;
        if ($r === null) {
            return null;
        }
        $r = $r === true ? 'SSL' : ($r === false ? 'NONE' : strtoupper((string) $r));
        if (!in_array($r, ['NONE', 'SSL', 'X509'], true)) {
            throw ApiException::badRequest('require_ssl must be NONE, SSL or X509');
        }
        if ($plan->current !== null && strtoupper((string) ($plan->current['account']['require_ssl'] ?? '')) === $r) {
            return null;
        }
        if ($r !== 'NONE') {
            $plan->lockoutRisk('require_ssl_self');
        }
        return 'REQUIRE ' . $r;
    }

    private function limitsClause(PrivilegePlan $plan, array $limits): ?string
    {
        $current = $plan->current;
        $with = [];
        foreach ($limits as $k => $v) {
            if ($k === 'max_statement_time' && $this->mariaDb) {
                if ($v === null || $v === '') {
                    continue;
                }
                if (!is_numeric($v) || (float) $v < 0 || (float) $v > 31536000) {
                    throw ApiException::badRequest('Invalid value for max_statement_time');
                }
                $num = rtrim(rtrim(sprintf('%.6F', (float) $v), '0'), '.');
                if ($current === null || (float) ($current['account']['limits'][$k] ?? -1) !== (float) $v) {
                    $with[] = 'MAX_STATEMENT_TIME ' . ($num === '' ? '0' : $num);
                }
                continue;
            }
            if (!in_array($k, self::LIMITS, true)) {
                throw ApiException::badRequest('Unknown resource limit: ' . $k);
            }
            $n = $this->optInt($limits, $k, 0, 2147483647);
            if ($n === null) {
                continue;
            }
            if ($current === null || (int) ($current['account']['limits'][$k] ?? -1) !== $n) {
                $with[] = strtoupper($k) . ' ' . $n;
            }
        }
        return $with ? 'WITH ' . implode(' ', $with) : null;
    }

    private function lockClause(PrivilegePlan $plan, array $account): ?string
    {
        $lock = $this->optBool($account, 'lock');
        if ($this->optBool($account, 'unlock') === true) {
            if ($lock === true) {
                throw ApiException::badRequest('lock and unlock at once');
            }
            $lock = false;
        }
        if ($lock === null) {
            return null;
        }
        if (!$this->supportsAccountLock()) {
            throw ApiException::unsupported('ACCOUNT LOCK needs MySQL 5.7.6 or MariaDB 10.4.2');
        }
        if ($plan->current !== null && (bool) ($plan->current['account']['locked'] ?? !$lock) === $lock) {
            return null;
        }
        if ($lock) {
            $plan->lockoutRisk('lock_self');
        }
        return $lock ? 'ACCOUNT LOCK' : 'ACCOUNT UNLOCK';
    }

    private function passwordExpireClause(PrivilegePlan $plan, array $account): ?string
    {
        $pe = $account['password_expire'] ?? null;
        if ($pe === null || $pe === false) {
            return null;
        }
        if (!$this->supportsPasswordExpire()) {
            throw ApiException::unsupported('PASSWORD EXPIRE needs MySQL 5.7.4 or MariaDB 10.4.3');
        }
        if ($pe === true || $pe === 'now') {
            $plan->lockoutRisk('expire_self');
            return 'PASSWORD EXPIRE';
        }
        if ($pe === 'never') {
            return 'PASSWORD EXPIRE NEVER';
        }
        if ($pe === 'default') {
            return 'PASSWORD EXPIRE DEFAULT';
        }
        if ((is_int($pe) || (is_string($pe) && ctype_digit($pe))) && (int) $pe >= 1 && (int) $pe <= 65535) {
            return 'PASSWORD EXPIRE INTERVAL ' . (int) $pe . ' DAY';
        }
        throw ApiException::badRequest('Invalid password_expire');
    }

    private function planRoles(PrivilegePlan $plan, array $roles): void
    {
        self::checkOptions($roles, ['add', 'remove', 'default'], 'roles');
        if (!$roles) {
            return;
        }
        if (!$this->supportsRoles()) {
            throw ApiException::unsupported('Roles need MySQL 8.0 or MariaDB 10.0.5');
        }
        $available = $plan->current['roles']['available'] ?? null;
        $granted = $plan->current['roles']['granted'] ?? null;
        $add = [];
        $remove = [];
        foreach ((array) ($roles['add'] ?? []) as $r) {
            $ref = $this->roleRef($r, $this->rolesHaveHost());
            if ($available !== null && !self::hasRole($available, $ref)) {
                throw ApiException::badRequest('Unknown role: ' . $ref['name']);
            }
            if ($granted === null || !self::hasRole($granted, $ref)) {
                $add[] = $this->role($ref);
            }
        }
        foreach ((array) ($roles['remove'] ?? []) as $r) {
            $ref = $this->roleRef($r, $this->rolesHaveHost());
            if ($granted === null || self::hasRole($granted, $ref)) {
                $remove[] = $this->role($ref);
            }
        }
        foreach ($this->roleLists($remove) as $list) {
            $plan->add('REVOKE ' . $list . ' FROM ' . $plan->grantee);
        }
        foreach ($this->roleLists($add) as $list) {
            $plan->add('GRANT ' . $list . ' TO ' . $plan->grantee);
        }
    }

    /**
     * Role lists to GRANT / REVOKE, one per statement: MariaDB takes a single role at a time.
     * @param string[] $roles quoted names
     * @return string[]
     */
    private function roleLists(array $roles): array
    {
        return $this->mariaDb || !$roles ? $roles : [implode(', ', $roles)];
    }

    private function planGlobal(PrivilegePlan $plan, array $global): void
    {
        $ar = $this->addRemove($global, $this->whitelist('global'), 'global', self::ALIASES);
        $now = $plan->current !== null ? array_map([self::class, 'canon'], (array) ($plan->current['global'] ?? [])) : null;
        $ar = self::effective($ar, $now);
        if (array_intersect($ar['remove'], self::CRITICAL)) {
            $plan->lockoutRisk('revoke_admin');
        }
        if ($ar['remove'] && $now && !array_diff($now, $ar['remove'])) {
            $plan->lockoutRisk('revoke_all');
        }
        $this->grantRevoke($plan, '*.*', $ar);
        // MySQL 8 takes the grant option of dynamic privileges out of its tables only and keeps it in effect,
        // together with the privileges, until they are read again
        $dynamic = $plan->current['grant_option']['dynamic'] ?? [];
        if ($dynamic && array_intersect($ar['remove'], array_merge($dynamic, ['GRANT OPTION']))) {
            $plan->add('FLUSH PRIVILEGES');
        }
    }

    private function planDatabases(PrivilegePlan $plan, array $entries): void
    {
        $whitelist = $this->whitelist('database');
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db', 64);
            $pat = !empty($e['pattern']);
            $ar = $this->addRemove($e, $whitelist, 'database ' . $db, self::ALIASES);
            $now = self::findPrivs($plan->current['databases'] ?? null, ['db' => $db, 'pattern' => $pat]);
            $ar = self::effective($ar, $now);
            if ($ar['remove'] && $now && !array_diff($now, $ar['remove'])) {
                $plan->lockoutRisk('revoke_database');
            }
            $this->grantRevoke($plan, $this->onDb($db, $pat), $ar);
        }
    }

    /** @return array<string,string[]> table (objectKey) => revoked privileges */
    private function planTables(PrivilegePlan $plan, array $entries): array
    {
        $revoked = [];
        $whitelist = $this->whitelist('table');
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db', 64);
            $table = $this->nameField($e, 'table', 64);
            $ar = $this->addRemove($e, $whitelist, 'table ' . $table, self::ALIASES);
            $ar = self::effective($ar, self::findPrivs($plan->current['tables'] ?? null, ['db' => $db, 'table' => $table]));
            $this->grantRevoke($plan, $this->onTable($db, $table), $ar);
            $revoked[self::objectKey($e, ['db', 'table'])] = $ar['remove'];
        }
        return $revoked;
    }

    /** @param array<string,string[]> $revoked of planTables */
    private function planColumns(PrivilegePlan $plan, array $entries, array $revoked): void
    {
        $byTable = [];
        $changed = [];
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db', 64);
            $table = $this->nameField($e, 'table', 64);
            $col = $this->nameField($e, 'column', 64);
            $ar = $this->addRemove($e, self::COLUMN, 'column ' . $col, self::ALIASES);
            $ar = self::effective($ar, self::findPrivs($plan->current['columns'] ?? null, ['db' => $db, 'table' => $table, 'column' => $col]));
            $key = $db . "\0" . $table;
            $byTable[$key]['on'] = $this->onTable($db, $table);
            $byTable[$key]['db'] = null;
            $this->ident($col, 'column name');
            foreach (['add', 'remove'] as $op) {
                foreach ($ar[$op] as $p) {
                    $byTable[$key][$op][$p][] = $col;
                    $changed[$key . "\0" . $col . "\0" . $p] = true;
                }
            }
        }
        foreach (self::keptColumns($plan->current['columns'] ?? null, $revoked, $changed, ['db', 'table']) as $kept) {
            $row = $kept['row'];
            $key = self::objectKey($row, ['db', 'table']);
            $byTable[$key] = ($byTable[$key] ?? []) + ['on' => $this->onTable($row['db'], $row['table']), 'db' => null];
            foreach ($kept['privileges'] as $p) {
                $byTable[$key]['add'][$p][] = $row['column'];
            }
        }
        $this->planColumnGrants($plan, $byTable, self::COLUMN);
    }

    private function planDefaultRoles(PrivilegePlan $plan, array $roles): void
    {
        if (!isset($roles['default'])) {
            return;
        }
        if (!is_array($roles['default'])) {
            throw ApiException::badRequest('roles.default must be a list');
        }
        $defs = array_map(fn($r) => $this->roleRef($r, $this->rolesHaveHost()), $roles['default']);
        if ($this->mariaDb && count($defs) > 1) {
            throw ApiException::badRequest('MariaDB supports only one default role');
        }
        $now = $plan->current['roles']['default'] ?? null;
        if ($now !== null && count($now) === count($defs)
            && !array_filter($defs, static fn($d) => !self::hasRole($now, $d))) {
            return;
        }
        $list = $defs ? implode(', ', array_map([$this, 'role'], $defs)) : 'NONE';
        $plan->add('SET DEFAULT ROLE ' . $list . ($this->mariaDb ? ' FOR ' : ' TO ') . $plan->grantee);
    }

    private function planRename(PrivilegePlan $plan, string $user, ?string $host, array $rename): void
    {
        if (!$rename) {
            return;
        }
        if ($this->mariaDb && !empty($plan->current['account']['is_role'])) {
            // RENAME USER fails, or renames a user that has the name of the role
            throw ApiException::unsupported('MariaDB cannot rename roles');
        }
        $newUser = isset($rename['user']) && is_string($rename['user']) ? $rename['user'] : $user;
        $newHost = isset($rename['host']) && is_string($rename['host']) && $rename['host'] !== '' ? $rename['host'] : ($host ?? '%');
        $to = $this->account($newUser, $newHost);
        if ($to !== $plan->grantee) {
            $plan->add('RENAME USER ' . $plan->grantee . ' TO ' . $to);
            $plan->lockoutRisk('rename_self');
        }
    }

    /** REVOKE then GRANT on one object; GRANT OPTION becomes WITH GRANT OPTION. */
    private function grantRevoke(PrivilegePlan $plan, string $on, array $ar): void
    {
        if ($ar['remove']) {
            $plan->add('REVOKE ' . implode(', ', $ar['remove']) . ' ON ' . $on . ' FROM ' . $plan->grantee);
        }
        if ($ar['add']) {
            $go = in_array('GRANT OPTION', $ar['add'], true);
            $privs = array_values(array_diff($ar['add'], ['GRANT OPTION']));
            $plan->add('GRANT ' . ($privs ? implode(', ', $privs) : 'USAGE') . ' ON ' . $on . ' TO ' . $plan->grantee . ($go ? ' WITH GRANT OPTION' : ''));
        }
    }

    public function createRole(string $name, ?string $host): array
    {
        if (!$this->supportsRoles()) {
            throw ApiException::unsupported('Roles need MySQL 8.0 or MariaDB 10.0.5');
        }
        return [self::stmt('CREATE ROLE ' . $this->role(['name' => $name, 'host' => $host ?: '%']))];
    }

    public function dropRole(string $name, ?string $host): array
    {
        if (!$this->supportsRoles()) {
            throw ApiException::unsupported('Roles need MySQL 8.0 or MariaDB 10.0.5');
        }
        return [self::stmt('DROP ROLE ' . $this->role(['name' => $name, 'host' => $host ?: '%']))];
    }
}
