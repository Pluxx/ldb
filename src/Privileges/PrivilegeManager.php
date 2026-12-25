<?php

declare(strict_types=1);

namespace Ldb\Privileges;

use Ldb\Db\DriverInterface;
use Ldb\Db\MySqlDriver;
use Ldb\Db\PgSqlDriver;
use Ldb\Db\SqlSrvDriver;
use Ldb\Http\ApiException;
use PDO;

/**
 * Structured privileges of one account (server.privileges*, ARCHITECTURE.md "Privileges").
 * Reads the state from the server, plans changes with the driver's planner (validated, quoted,
 * no-ops dropped) and applies them statement by statement.
 */
abstract class PrivilegeManager
{
    protected DriverInterface $db;

    public function __construct(DriverInterface $db)
    {
        $this->db = $db;
    }

    /** Manager for a connected driver; 'unsupported' for SQLite. */
    public static function for(DriverInterface $db): self
    {
        if ($db instanceof MySqlDriver) {
            return new MySqlPrivileges($db);
        }
        if ($db instanceof PgSqlDriver) {
            return new PgSqlPrivileges($db);
        }
        if ($db instanceof SqlSrvDriver) {
            return new SqlSrvPrivileges($db);
        }
        throw ApiException::unsupported('Privileges are not supported by this driver');
    }

    abstract public function planner(): AbstractPrivilegePlanner;

    /**
     * PrivilegeState of an account. $db: database whose object-level privileges are read
     * (PostgreSQL / SQL Server; MySQL always returns all levels).
     */
    abstract public function read(string $user, ?string $host, ?string $db = null): array;

    /** Tables (with columns) and schemas of a database, for the object pickers. */
    abstract public function objects(string $db): array;

    /** @return array<int,array{sql:string,db:?string}> */
    abstract public function createRole(string $name, ?string $host): array;

    /** @return array<int,array{sql:string,db:?string}> */
    abstract public function dropRole(string $name, ?string $host): array;

    protected function rows(string $sql, array $params = []): array
    {
        $st = $this->db->pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Databases referenced by a change spec (object-level state must be read there). */
    protected function referencedDatabases(array $changes): array
    {
        $dbs = [];
        foreach (['schemas', 'tables', 'columns'] as $k) {
            foreach ((array) ($changes[$k] ?? []) as $e) {
                if (is_array($e) && isset($e['db']) && is_string($e['db']) && $e['db'] !== '') {
                    $dbs[$e['db']] = true;
                }
            }
        }
        return array_keys($dbs);
    }

    /**
     * Current state for planning: account-level state plus object-level state of every
     * referenced database (merged).
     */
    protected function stateFor(string $user, ?string $host, array $changes): array
    {
        $dbs = $this->referencedDatabases($changes);
        $state = $this->read($user, $host, $dbs[0] ?? null);
        foreach (array_slice($dbs, 1) as $d) {
            $more = $this->read($user, $host, $d);
            // (PostgreSQL already has the privileges on all databases, the first row of an object counts)
            foreach (['databases', 'schemas', 'tables', 'columns'] as $k) {
                $state[$k] = array_merge($state[$k] ?? [], $more[$k] ?? []);
            }
            $state['db_users'] = ($state['db_users'] ?? []) + ($more['db_users'] ?? []);
            $state['db_roles'] = ($state['db_roles'] ?? []) + ($more['db_roles'] ?? []);
        }
        return $state;
    }

    /**
     * @return array{statements:array<int,array{sql:string,db:?string}>,warnings:array<int,string|array<string,mixed>>,
     *     self_lockout:string[],self:bool,fingerprint:string}
     */
    public function plan(string $user, ?string $host, array $changes): array
    {
        $orig = $this->db->currentDatabase();
        try {
            [$changes, $notCopied] = $this->expandClone($user, $host, $changes);
            $state = $this->stateFor($user, $host, $changes);
            if (empty($state['account']['exists'])) {
                throw ApiException::notFound('Account not found');
            }
            $plan = $this->planner()->plan($user, $host, $changes, $state);
            $plan['self'] = !empty($state['self']);
            if ($notCopied) {
                $plan['warnings'][] = ['code' => 'not_copied', 'items' => $notCopied];
            }
            if (preg_grep('/(^|; )REVOKE /', array_column($plan['statements'], 'sql'))) {
                $plan['warnings'][] = 'revoke_direct';
            }
            $plan['fingerprint'] = hash('sha256', serialize($plan['statements']));
            return $plan;
        } finally {
            $this->restoreDb($orig);
        }
    }

    /**
     * Re-plan and execute; refuses (code self_lockout) when the plan could lock the login
     * account out unless $confirmSelf, and (code stale) when it is no longer the plan the user
     * reviewed ($fingerprint of it). Every statement runs (errors are collected) unless $stopOnError.
     * @return array{results:array<int,array{sql:string,db:?string,ok:bool,error:?string}>,executed:int,failed:int,
     *     warnings:array<int,string|array<string,mixed>>}
     */
    public function apply(string $user, ?string $host, array $changes, bool $confirmSelf, bool $stopOnError = false, ?string $fingerprint = null): array
    {
        $plan = $this->plan($user, $host, $changes);
        if ($fingerprint !== null && !hash_equals($plan['fingerprint'], $fingerprint)) {
            throw new ApiException('The privileges changed in the meantime. Review the changes again.', 'stale', 409);
        }
        if ($plan['self_lockout'] && !$confirmSelf) {
            throw (new ApiException(
                'These changes could lock your own login out of the server. Confirm to apply them anyway.',
                'self_lockout',
                409,
            ))->withDetails(['reasons' => $plan['self_lockout']]);
        }
        $out = $this->run($plan['statements'], $stopOnError);
        $out['warnings'] = $plan['warnings'];
        return $out;
    }

    /** Execute planned statements in order (switching databases where needed). */
    public function run(array $statements, bool $stopOnError = false): array
    {
        $orig = $this->db->currentDatabase();
        $results = [];
        $ok = 0;
        $failed = 0;
        try {
            foreach ($statements as $s) {
                $r = ['sql' => $s['sql'], 'db' => $s['db'], 'ok' => true, 'error' => null];
                try {
                    if ($s['db'] !== null && $s['db'] !== $this->db->currentDatabase()) {
                        $this->db->select($s['db']);
                    }
                    $this->db->pdo()->exec($s['sql']);
                    $ok++;
                } catch (\PDOException $e) {
                    $r['ok'] = false;
                    $r['error'] = $e->getMessage();
                    $failed++;
                } catch (ApiException $e) {
                    $r['ok'] = false;
                    $r['error'] = $e->getMessage();
                    $failed++;
                }
                $results[] = $r;
                if (!$r['ok'] && $stopOnError) {
                    break;
                }
            }
        } finally {
            $this->restoreDb($orig);
        }
        return ['results' => $results, 'executed' => $ok, 'failed' => $failed];
    }

    protected function restoreDb(?string $orig): void
    {
        if ($orig !== null && $orig !== '' && $orig !== $this->db->currentDatabase()) {
            try {
                $this->db->select($orig);
            } catch (\Throwable $e) {
            }
        }
    }

    /**
     * clone_from {user, host?}: add every privilege the source account has and the target
     * lacks (nothing is removed). Replaced by the equivalent add lists.
     * @return array{0:array,1:string[]} the changes, and what the source has that is not copied
     */
    protected function expandClone(string $user, ?string $host, array $changes): array
    {
        if (!isset($changes['clone_from'])) {
            return [$changes, []];
        }
        $src = $changes['clone_from'];
        unset($changes['clone_from']);
        if (!is_array($src) || !isset($src['user']) || !is_string($src['user'])) {
            throw ApiException::badRequest('clone_from needs a user');
        }
        $srcHost = isset($src['host']) && is_string($src['host']) && $src['host'] !== '' ? $src['host'] : null;
        $db = isset($src['db']) && is_string($src['db']) && $src['db'] !== '' ? $src['db'] : null;
        $from = $this->read($src['user'], $srcHost, $db);
        if (empty($from['features']['clone'])) {
            throw ApiException::unsupported('Copying privileges is not supported by this driver');
        }
        if (empty($from['account']['exists'])) {
            throw ApiException::notFound('Source account not found');
        }
        $to = $this->read($user, $host, $db);
        if (empty($to['account']['exists'])) {
            throw ApiException::notFound('Account not found');
        }
        [$from, $notCopied] = $this->cloneable($from, $to);
        return [$this->mergeClone($changes, $from, $to), $notCopied];
    }

    /**
     * The part of the source state that can be granted to another account, and the rest as SQL-like text.
     * The target must never get more than the source has: what cannot be copied exactly is left out.
     * @return array{0:array,1:string[]}
     */
    protected function cloneable(array $from, array $to): array
    {
        $rest = [];
        $granted = [];
        foreach ($from['roles']['granted'] as $role) {
            if ($role['name'] === $to['account']['user'] && ($role['host'] ?? null) === ($to['account']['host'] ?? null)) {
                $rest[] = 'GRANT ' . self::label($role); // the target itself
                continue;
            }
            if (!empty($role['admin'])) {
                $rest[] = 'GRANT ' . self::label($role) . ' … WITH ADMIN OPTION';
            }
            $granted[] = $role;
        }
        $from['roles']['granted'] = $granted;
        if (!empty($from['roles']['default'])) {
            $rest[] = 'SET DEFAULT ROLE ' . implode(', ', array_map([self::class, 'label'], $from['roles']['default']));
        }
        return [$from, $rest];
    }

    /** @param array{name:string,host?:?string} $role */
    private static function label(array $role): string
    {
        return isset($role['host']) ? $role['name'] . '@' . $role['host'] : $role['name'];
    }

    /** Add lists for everything $from has that $to has not (object levels + roles). */
    protected function mergeClone(array $changes, array $from, array $to): array
    {
        $global = array_values(array_diff((array) ($from['global'] ?? []), (array) ($to['global'] ?? [])));
        if ($global) {
            $changes['global']['add'] = array_values(array_unique(array_merge((array) ($changes['global']['add'] ?? []), $global)));
        }
        $levels = ['databases' => ['db', 'pattern'], 'schemas' => ['db', 'schema'], 'tables' => ['db', 'schema', 'table'], 'columns' => ['db', 'schema', 'table', 'column']];
        foreach ($levels as $k => $keys) {
            foreach ((array) ($from[$k] ?? []) as $row) {
                $match = [];
                foreach ($keys as $kk) {
                    if (array_key_exists($kk, $row)) {
                        $match[$kk] = $row[$kk];
                    }
                }
                $have = self::findRow($to[$k] ?? [], $match);
                $add = array_values(array_diff((array) ($row['privileges'] ?? []), $have));
                if ($add) {
                    $entry = $match + ['add' => $add];
                    if (isset($row['kind'])) {
                        $entry['kind'] = $row['kind'];
                    }
                    $changes[$k][] = $entry;
                }
            }
        }
        $roles = [];
        foreach ((array) ($from['roles']['granted'] ?? []) as $r) {
            $roles[] = ['name' => $r['name'], 'host' => $r['host'] ?? null] + array_intersect_key($r, ['inherit' => 1, 'set' => 1]);
        }
        if ($roles) {
            $changes['roles']['add'] = array_merge((array) ($changes['roles']['add'] ?? []), $roles);
        }
        return $changes;
    }

    /**
     * Accounts that hold a privilege because $user passed it on, directly or through others.
     * @param array<int,array{object:string,priv:string,grantor:string,grantee:string}> $grants
     * @return array<string,array<string,string[]>> object => privilege => accounts
     */
    protected static function passedOn(array $grants, string $user): array
    {
        $next = [];
        foreach ($grants as $g) {
            $next[$g['object']][$g['priv']][$g['grantor']][] = $g['grantee'];
        }
        $out = [];
        foreach ($next as $object => $privileges) {
            foreach ($privileges as $priv => $edges) {
                $found = [];
                $todo = [$user];
                while ($todo) {
                    foreach ($edges[array_pop($todo)] ?? [] as $grantee) {
                        if ($grantee !== $user && !in_array($grantee, $found, true)) {
                            $found[] = $grantee;
                            $todo[] = $grantee;
                        }
                    }
                }
                if ($found) {
                    $out[$object][$priv] = $found;
                }
            }
        }
        return $out;
    }

    /**
     * Add one ACL entry to a state row. grantors is only filled when somebody else than the owner of the
     * object granted the privilege (null in the list = the owner).
     */
    protected static function addAclEntry(array &$row, string $field, string $priv, ?string $grantor, bool $grantable): void
    {
        if (!in_array($priv, $row[$field] ?? [], true)) {
            $row[$field][] = $priv;
        }
        if ($grantable) {
            $row['grantable'][] = $priv;
        }
        $row['grantors'][$priv][] = $grantor;
    }

    /** Drop the grantors that are only the owner; a state row without peculiarities stays short. */
    protected static function finishAclRow(array $row): array
    {
        $row['grantors'] = array_filter($row['grantors'] ?? [], static fn($g) => $g !== [null]);
        if (!$row['grantors']) {
            unset($row['grantors']);
        }
        return $row;
    }

    /** Privileges of the first row matching all $match fields ([] when none). */
    protected static function findRow(array $list, array $match): array
    {
        foreach ($list as $row) {
            $ok = true;
            foreach ($match as $k => $v) {
                if ((string) ($row[$k] ?? '') !== (string) $v) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return (array) ($row['privileges'] ?? []);
            }
        }
        return [];
    }
}
