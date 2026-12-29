<?php

declare(strict_types=1);

namespace Ldb\Privileges;

use Ldb\Db\MySqlDriver;
use Ldb\Http\ApiException;
use PDO;

/**
 * MySQL / MariaDB privileges: object levels from SHOW GRANTS (parsed), account options from
 * mysql.user / mysql.global_priv, roles from mysql.role_edges + default_roles (MySQL 8) or
 * mysql.roles_mapping (MariaDB).
 */
final class MySqlPrivileges extends PrivilegeManager
{
    private ?MySqlPrivilegePlanner $planner = null;
    /** @var array<string,string> privilege => server description (SHOW PRIVILEGES) */
    private array $descriptions = [];

    private function my(): MySqlDriver
    {
        /** @var MySqlDriver $d */
        $d = $this->db;
        return $d;
    }

    /** Rows with lower-case keys (the servers differ in the case of the mysql.* columns). */
    protected function rows(string $sql, array $params = []): array
    {
        return array_map(static fn($r) => array_change_key_case($r, CASE_LOWER), parent::rows($sql, $params));
    }

    public function planner(): AbstractPrivilegePlanner
    {
        if ($this->planner === null) {
            $extra = [];
            try {
                foreach ($this->rows('SHOW PRIVILEGES') as $r) {
                    $name = AbstractPrivilegePlanner::canon((string) ($r['privilege'] ?? ''));
                    $context = (string) ($r['context'] ?? '');
                    if ($name === '') {
                        continue;
                    }
                    if ($name === 'GRANT') {
                        $name = 'GRANT OPTION';
                    }
                    $this->descriptions[$name] = (string) ($r['comment'] ?? '');
                    if (stripos($context, 'Server Admin') !== false || stripos($context, 'File access') !== false) {
                        $extra[] = $name;
                    }
                }
            } catch (\PDOException $e) {
            }
            $this->planner = new MySqlPrivilegePlanner($this->my()->isMariaDb(), $this->my()->serverVersion(), $extra);
        }
        return $this->planner;
    }

    private function mp(): MySqlPrivilegePlanner
    {
        /** @var MySqlPrivilegePlanner $p */
        $p = $this->planner();
        return $p;
    }

    /** CURRENT_USER() split into [user, host]. */
    private function currentAccount(): array
    {
        $cur = (string) $this->db->pdo()->query('SELECT CURRENT_USER()')->fetchColumn();
        $pos = strrpos($cur, '@');
        return $pos === false ? [$cur, '%'] : [substr($cur, 0, $pos), substr($cur, $pos + 1)];
    }

    public function read(string $user, ?string $host, ?string $db = null): array
    {
        $p = $this->mp();
        $maria = $this->my()->isMariaDb();
        // without a host it is the MariaDB role, even when a user of the same name exists
        $roleFirst = $maria && ($host === null || $host === '') && $p->supportsRoles();
        $host = $host === null || $host === '' ? '%' : $host;
        [$cu, $ch] = $this->currentAccount();
        $account = $this->readAccount($user, $host, $roleFirst);
        $isRole = $account['is_role'];

        $state = [
            'driver' => 'mysql',
            'flavor' => $maria ? 'mariadb' : 'mysql',
            'version' => $this->my()->serverVersion(),
            'account' => $account,
            'self' => $cu === $user && strcasecmp($ch, $host) === 0 && !($maria && $isRole),
            'current_user' => ['user' => $cu, 'host' => $ch],
            'global' => [],
            'databases' => [],
            'tables' => [],
            'columns' => [],
            'routines' => [],
            'roles' => ['granted' => [], 'available' => [], 'default' => []],
            'grants' => [],
            'catalog' => [],
            'descriptions' => $this->descriptions,
            'features' => $this->features($maria && $isRole),
        ];
        if (!$account['exists']) {
            $state['catalog'] = $p->catalog();
            return $state;
        }

        $acctSql = $isRole && $maria ? $p->ident($user, 'role name', 128) : $p->account($user, $host);
        $collector = new MySqlGrantCollector($p, $isRole && $maria ? $user : null);
        foreach ($this->db->pdo()->query('SHOW GRANTS FOR ' . $acctSql)->fetchAll(PDO::FETCH_NUM) as $r) {
            $state['grants'][] = (string) $r[0];
            $collector->add((string) $r[0]);
        }
        $state = array_merge($state, $collector->levels());
        $state['grant_option'] = $collector->grantOption();
        $state['restrictions'] = $collector->restrictions();
        $state['proxies'] = $collector->proxies();
        $state['roles']['granted'] = $collector->roles();
        $p->learn('global', [['privileges' => $state['global']]]);
        $p->learn('database', $state['databases']);
        $p->learn('table', $state['tables']);
        $state['catalog'] = $p->catalog();

        if ($p->supportsRoles()) {
            $state['roles']['available'] = $this->availableRoles($user, $maria ? null : $host);
            $state['roles']['default'] = $this->defaultRoles($user, $host, $isRole);
            foreach ($state['roles']['granted'] as &$g) {
                $g['default'] = self::inList($state['roles']['default'], $g);
            }
            unset($g);
        }
        return $state;
    }

    /** PrivilegeState.account: existence, role flag and the account options of mysql.user. */
    private function readAccount(string $user, string $host, bool $roleFirst): array
    {
        $maria = $this->my()->isMariaDb();
        // MariaDB roles live in mysql.user with Host = '' (is_role = Y)
        $findRole = fn(): bool => $maria && (bool) $this->rows("SELECT User FROM mysql.user WHERE User = ? AND is_role = 'Y'", [$user]);
        $isRole = $roleFirst && $findRole();
        $u = $isRole ? null : ($this->rows('SELECT * FROM mysql.user WHERE User = ? AND Host = ?', [$user, $host])[0] ?? null);
        $account = ['user' => $user, 'host' => $host, 'exists' => $u !== null];
        if ($u === null) {
            $isRole = $isRole || $findRole();
            if ($isRole) {
                $account['exists'] = true;
                $account['host'] = null;
            }
            return $account + ['is_role' => $isRole];
        }
        $ssl = strtoupper((string) ($u['ssl_type'] ?? ''));
        $account += [
            'plugin' => $u['plugin'] ?? null,
            'locked' => isset($u['account_locked']) ? strtoupper((string) $u['account_locked']) === 'Y' : null,
            'password_expired' => isset($u['password_expired']) ? strtoupper((string) $u['password_expired']) === 'Y' : null,
            'password_lifetime' => isset($u['password_lifetime']) ? (int) $u['password_lifetime'] : null,
            'password_last_changed' => $u['password_last_changed'] ?? null,
            'require_ssl' => $ssl === '' ? 'NONE' : ($ssl === 'ANY' ? 'SSL' : $ssl),
            'limits' => [
                'max_queries_per_hour' => (int) ($u['max_questions'] ?? 0),
                'max_updates_per_hour' => (int) ($u['max_updates'] ?? 0),
                'max_connections_per_hour' => (int) ($u['max_connections'] ?? 0),
                'max_user_connections' => (int) ($u['max_user_connections'] ?? 0),
            ],
        ];
        if ($maria) {
            $account['limits']['max_statement_time'] = isset($u['max_statement_time']) ? (float) $u['max_statement_time'] : 0.0;
            $account = array_merge($account, $this->mariaDbPasswordState($user, $host));
        }
        return $account + ['is_role' => strtoupper((string) ($u['is_role'] ?? 'N')) === 'Y'];
    }

    /** locked / password_* of mysql.global_priv (MariaDB 10.4+); [] when it cannot be read. */
    private function mariaDbPasswordState(string $user, string $host): array
    {
        try {
            $gp = $this->rows(
                "SELECT JSON_VALUE(Priv, '$.account_locked') AS l, JSON_VALUE(Priv, '$.password_lifetime') AS pl,
                        JSON_VALUE(Priv, '$.password_last_changed') AS plc
                 FROM mysql.global_priv WHERE User = ? AND Host = ?",
                [$user, $host],
            )[0] ?? null;
        } catch (\PDOException $e) {
            return [];
        }
        if ($gp === null) {
            return [];
        }
        return [
            'locked' => in_array((string) $gp['l'], ['true', '1'], true),
            'password_lifetime' => $gp['pl'] === null || (int) $gp['pl'] === -1 ? null : (int) $gp['pl'],
            'password_expired' => (int) ($gp['plc'] ?? 1) === 0,
        ];
    }

    protected function cloneable(array $from, array $to): array
    {
        [$from, $rest] = parent::cloneable($from, $to);
        // a partial revoke limits a global privilege: without it the target would get more
        foreach ($from['restrictions'] as $r) {
            $from['global'] = array_values(array_diff($from['global'], $r['privileges']));
            $rest[] = $r['grant'];
        }
        ['static' => $static, 'dynamic' => $dynamic] = $from['grant_option'];
        $held = array_filter($from['global'], [$this->mp(), 'isDynamic']);
        if (in_array('GRANT OPTION', $from['global'], true) && !($static && !array_diff($held, $dynamic))) {
            // WITH GRANT OPTION covers only some of the privileges, but would be copied for all
            $from['global'] = array_values(array_diff($from['global'], ['GRANT OPTION']));
            $rest[] = 'GRANT ' . ($static ? '…' : implode(', ', $dynamic)) . ' ON *.* … WITH GRANT OPTION';
        }
        foreach ($from['routines'] as $r) {
            $rest[] = 'GRANT ' . implode(', ', $r['privileges']) . ' ON ' . $r['kind'] . ' ' . $r['db'] . '.' . $r['name'];
        }
        return [$from, array_merge($rest, $from['proxies'])];
    }

    private static function inList(array $list, array $ref): bool
    {
        foreach ($list as $r) {
            if ($r['name'] === $ref['name'] && ($r['host'] ?? null) === ($ref['host'] ?? null)) {
                return true;
            }
        }
        return false;
    }

    private function features(bool $mariaDbRole): array
    {
        $p = $this->mp();
        $maria = $this->my()->isMariaDb();
        $limits = MySqlPrivilegePlanner::LIMITS;
        if ($maria) {
            $limits[] = 'max_statement_time';
        }
        return [
            'global' => true, 'databases' => true, 'tables' => true, 'columns' => true, 'schemas' => false,
            'roles' => $p->supportsRoles(), 'default_roles' => $p->supportsRoles() ? ($maria ? 'single' : 'multi') : false,
            'role_host' => !$maria,
            'limits' => $limits, 'lock' => $p->supportsAccountLock(), 'password_expire' => $p->supportsPasswordExpire(), 'require_ssl' => true,
            'attributes' => [], 'deny' => false, 'server_roles' => false, 'db_roles' => false,
            'create_role' => $p->supportsRoles(), 'rename' => !$mariaDbRole, 'clone' => true, 'host' => true,
        ];
    }

    /** Roles that can be granted: MariaDB is_role accounts; MySQL 8 role-like accounts. */
    private function availableRoles(string $user, ?string $host): array
    {
        $out = [];
        try {
            if ($this->my()->isMariaDb()) {
                foreach ($this->rows("SELECT User AS u FROM mysql.user WHERE is_role = 'Y' ORDER BY User") as $r) {
                    if ($r['u'] !== $user) {
                        $out[] = ['name' => $r['u'], 'host' => null];
                    }
                }
            } else {
                // MySQL has no role flag: accounts used as roles (role_edges) or created by
                // CREATE ROLE (locked, no password).
                foreach ($this->rows(
                    "SELECT DISTINCT User AS u, Host AS h FROM mysql.user u
                     WHERE (account_locked = 'Y' AND authentication_string = '')
                        OR EXISTS (SELECT 1 FROM mysql.role_edges e WHERE e.FROM_USER = u.User AND e.FROM_HOST = u.Host)
                     ORDER BY User, Host",
                ) as $r) {
                    if (!($r['u'] === $user && $r['h'] === $host)) {
                        $out[] = ['name' => $r['u'], 'host' => $r['h']];
                    }
                }
            }
        } catch (\PDOException $e) {
        }
        return $out;
    }

    private function defaultRoles(string $user, string $host, bool $isRole): array
    {
        try {
            if ($this->my()->isMariaDb()) {
                if ($isRole) {
                    return [];
                }
                $r = $this->rows('SELECT default_role AS d FROM mysql.user WHERE User = ? AND Host = ?', [$user, $host]);
                return isset($r[0]['d']) && $r[0]['d'] !== '' && $r[0]['d'] !== null ? [['name' => $r[0]['d'], 'host' => null]] : [];
            }
            $out = [];
            foreach ($this->rows(
                'SELECT DEFAULT_ROLE_USER AS u, DEFAULT_ROLE_HOST AS h FROM mysql.default_roles WHERE USER = ? AND HOST = ? ORDER BY 1, 2',
                [$user, $host],
            ) as $r) {
                $out[] = ['name' => $r['u'], 'host' => $r['h']];
            }
            return $out;
        } catch (\PDOException $e) {
            return [];
        }
    }

    public function objects(string $db): array
    {
        $tables = [];
        foreach ($this->rows(
            'SELECT TABLE_NAME AS name, TABLE_TYPE AS type FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME',
            [$db],
        ) as $r) {
            $tables[$r['name']] = ['name' => $r['name'], 'schema' => null, 'kind' => stripos((string) $r['type'], 'VIEW') !== false ? 'view' : 'table', 'columns' => []];
        }
        foreach ($this->rows(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION',
            [$db],
        ) as $r) {
            if (isset($tables[$r['t']])) {
                $tables[$r['t']]['columns'][] = $r['c'];
            }
        }
        return ['db' => $db, 'schemas' => [], 'tables' => array_values($tables)];
    }

    public function createRole(string $name, ?string $host): array
    {
        return $this->mp()->createRole($name, $host);
    }

    public function dropRole(string $name, ?string $host): array
    {
        [$cu, $ch] = $this->currentAccount();
        if ($cu === $name && ($this->my()->isMariaDb() || strcasecmp($ch, $host ?: '%') === 0)) {
            throw ApiException::badRequest('Cannot drop the account you are logged in with');
        }
        return $this->mp()->dropRole($name, $host);
    }
}
