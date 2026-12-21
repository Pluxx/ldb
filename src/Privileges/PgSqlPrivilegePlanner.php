<?php

declare(strict_types=1);

namespace Ldb\Privileges;

use Ldb\Http\ApiException;

/**
 * PostgreSQL role attributes, memberships and object privileges. Schema / table / column /
 * sequence statements carry the database they must run in.
 */
final class PgSqlPrivilegePlanner extends AbstractPrivilegePlanner
{
    public const DATABASE = ['CONNECT' => 'admin', 'CREATE' => 'structure', 'TEMPORARY' => 'structure'];
    public const SCHEMA = ['USAGE' => 'data', 'CREATE' => 'structure'];
    private const TABLE = [
        'SELECT' => 'data', 'INSERT' => 'data', 'UPDATE' => 'data', 'DELETE' => 'data', 'TRUNCATE' => 'data',
        'REFERENCES' => 'structure', 'TRIGGER' => 'structure',
    ];
    public const SEQUENCE = ['USAGE' => 'data', 'SELECT' => 'data', 'UPDATE' => 'data'];
    public const COLUMN = ['SELECT', 'INSERT', 'UPDATE', 'REFERENCES'];
    public const ATTRIBUTES = ['superuser', 'createdb', 'createrole', 'login', 'replication', 'bypassrls', 'inherit'];
    private const ALIASES = ['TEMP' => 'TEMPORARY'];

    private int $version;

    /** @param int $version server_version_num, e.g. 170002 */
    public function __construct(int $version)
    {
        $this->version = $version;
    }

    private function table(): array
    {
        $t = self::TABLE;
        if ($this->version >= 170000) {
            $t['MAINTAIN'] = 'structure';
        }
        return $t;
    }

    public function catalog(): array
    {
        return [
            'global' => [],
            'database' => self::catalogLevel(self::DATABASE),
            'schema' => self::catalogLevel(self::SCHEMA),
            'table' => self::catalogLevel($this->table()),
            'sequence' => self::catalogLevel(self::SEQUENCE),
            'column' => self::catalogLevel(array_fill_keys(self::COLUMN, 'data')),
        ];
    }

    protected function allowedKeys(): array
    {
        return ['attributes', 'databases', 'schemas', 'tables', 'columns', 'roles', 'rename', 'account'];
    }

    public function ident(string $name, string $what = 'name'): string
    {
        $this->assertName($name, $what, 63);
        if (strlen($name) > 63) {
            throw ApiException::badRequest('Invalid ' . $what . ' (longer than 63 bytes)');
        }
        return '"' . str_replace('"', '""', $name) . '"';
    }

    private function rel(array $e): array
    {
        $schema = isset($e['schema']) && is_string($e['schema']) && $e['schema'] !== '' ? $e['schema'] : 'public';
        $table = $this->nameField($e, 'table', 63);
        return [$schema, $table, $this->ident($schema, 'schema name') . '.' . $this->ident($table, 'table name')];
    }

    public function plan(string $user, ?string $host, array $changes, ?array $current = null): array
    {
        $this->checkKeys($changes);
        $plan = new PrivilegePlan($this->ident($user, 'role name'), $current);
        $this->planAttributes($plan, $this->requestedAttributes($changes));
        $this->planMemberships($plan, $user, $this->section($changes, 'roles'));
        $this->planDatabases($plan, $this->entries($changes, 'databases'));
        $this->planSchemas($plan, $this->entries($changes, 'schemas'));
        $this->planTables($plan, $this->entries($changes, 'tables'));
        $this->planColumns($plan, $this->entries($changes, 'columns'));
        $this->planRename($plan, $user, $this->section($changes, 'rename'));
        return $plan->toArray();
    }

    /** The attributes section with account lock/unlock turned into NOLOGIN/LOGIN. */
    private function requestedAttributes(array $changes): array
    {
        $attrs = $this->section($changes, 'attributes');
        $account = $this->section($changes, 'account');
        self::checkOptions($account, ['lock', 'unlock'], 'account');
        if ($this->optBool($account, 'lock') === true) {
            $attrs['login'] = false;
        } elseif ($this->optBool($account, 'unlock') === true) {
            $attrs['login'] = true;
        }
        return $attrs;
    }

    /** One ALTER ROLE with every changed attribute. */
    private function planAttributes(PrivilegePlan $plan, array $attrs): void
    {
        $opts = [];
        foreach (array_keys($attrs) as $k) {
            if (in_array($k, self::ATTRIBUTES, true)) {
                $opts[] = $this->flagOption($plan, $attrs, $k);
            } elseif ($k === 'connection_limit') {
                $opts[] = $this->connectionLimitOption($plan, $attrs);
            } elseif ($k === 'valid_until') {
                $opts[] = $this->validUntilOption($plan, $attrs[$k]);
            } else {
                throw ApiException::badRequest('Unknown role attribute: ' . $k);
            }
        }
        $opts = array_filter($opts);
        if ($opts) {
            $plan->add('ALTER ROLE ' . $plan->grantee . ' WITH ' . implode(' ', $opts));
        }
    }

    /** SUPERUSER / NOSUPERUSER …; null when unchanged. */
    private function flagOption(PrivilegePlan $plan, array $attrs, string $k): ?string
    {
        $on = $this->optBool($attrs, $k);
        $now = $plan->current['account']['attributes'] ?? null;
        if ($on === null || ($now !== null && array_key_exists($k, $now) && (bool) $now[$k] === $on)) {
            return null;
        }
        if (!$on && in_array($k, ['superuser', 'createrole', 'login'], true)) {
            $plan->lockoutRisk('revoke_' . $k);
        }
        return ($on ? '' : 'NO') . strtoupper($k);
    }

    private function connectionLimitOption(PrivilegePlan $plan, array $attrs): ?string
    {
        $n = $this->optInt($attrs, 'connection_limit', -1, 2147483647);
        $now = $plan->current['account']['attributes'] ?? null;
        if ($n === null || ($now !== null && (int) ($now['connection_limit'] ?? -2) === $n)) {
            return null;
        }
        if ($n >= 0 && $n < 2) {
            $plan->lockoutRisk('limit_self');
        }
        return 'CONNECTION LIMIT ' . $n;
    }

    /** @param mixed $v date/time string; null and '' = no expiry */
    private function validUntilOption(PrivilegePlan $plan, $v): ?string
    {
        $v = $v === null || $v === '' ? 'infinity' : $v;
        if (!is_string($v) || !preg_match('/^(infinity|\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?)?( ?(Z|[+-]\d{2}(:?\d{2})?))?)$/i', $v)) {
            throw ApiException::badRequest('valid_until must be a date/time (YYYY-MM-DD[ HH:MM[:SS]][±TZ]) or empty');
        }
        $never = strtolower($v) === 'infinity';
        $attrs = $plan->current['account']['attributes'] ?? null;
        $now = $attrs['valid_until'] ?? null;
        if ($attrs !== null && (($now === null && $never) || (string) $now === $v)) {
            return null;
        }
        if (!$never) {
            $plan->lockoutRisk('expire_self');
        }
        // validated above: digits, '-', ':', '.', ' ', 'T', 'Z', '+' only → a plain literal is safe
        return "VALID UNTIL '" . $v . "'";
    }

    private function planMemberships(PrivilegePlan $plan, string $user, array $roles): void
    {
        self::checkOptions($roles, ['add', 'remove'], 'roles');
        $available = $plan->current['roles']['available'] ?? null;
        $granted = $plan->current['roles']['granted'] ?? null;
        $add = [];
        $remove = [];
        foreach ((array) ($roles['add'] ?? []) as $r) {
            $ref = $this->roleRef($r, false);
            if ($ref['name'] === $user) {
                throw ApiException::badRequest('A role cannot be a member of itself');
            }
            if ($available !== null && !self::hasRole($available, $ref)) {
                throw ApiException::badRequest('Unknown role: ' . $ref['name']);
            }
            if ($granted === null || !self::hasRole($granted, $ref)) {
                $add[] = $this->ident($ref['name'], 'role name');
            }
        }
        foreach ((array) ($roles['remove'] ?? []) as $r) {
            $ref = $this->roleRef($r, false);
            if ($granted === null || self::hasRole($granted, $ref)) {
                $remove[] = $this->ident($ref['name'], 'role name');
            }
        }
        if ($remove) {
            $plan->add('REVOKE ' . implode(', ', array_unique($remove)) . ' FROM ' . $plan->grantee);
        }
        if ($add) {
            $plan->add('GRANT ' . implode(', ', array_unique($add)) . ' TO ' . $plan->grantee);
        }
    }

    /** Database privileges live in the cluster-wide catalog: the statements run anywhere. */
    private function planDatabases(PrivilegePlan $plan, array $entries): void
    {
        $whitelist = $this->whitelist('database');
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db', 63);
            $ar = $this->addRemove($e, $whitelist, 'database ' . $db, self::ALIASES);
            $ar = self::effective($ar, self::findPrivs($plan->current['databases'] ?? null, ['db' => $db]));
            if (in_array('CONNECT', $ar['remove'], true)) {
                $plan->lockoutRisk('revoke_connect');
            }
            $this->grantRevoke($plan, 'DATABASE ' . $this->ident($db, 'database name'), $ar, null);
        }
    }

    private function planSchemas(PrivilegePlan $plan, array $entries): void
    {
        $whitelist = $this->whitelist('schema');
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db', 63);
            $schema = $this->nameField($e, 'schema', 63);
            $ar = $this->addRemove($e, $whitelist, 'schema ' . $schema, self::ALIASES);
            $ar = self::effective($ar, self::findPrivs($plan->current['schemas'] ?? null, ['db' => $db, 'schema' => $schema]));
            if (in_array('USAGE', $ar['remove'], true)) {
                $plan->lockoutRisk('revoke_usage');
            }
            $this->grantRevoke($plan, 'SCHEMA ' . $this->ident($schema, 'schema name'), $ar, $db);
        }
    }

    /** Tables, views and sequences. */
    private function planTables(PrivilegePlan $plan, array $entries): void
    {
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db', 63);
            [$schema, $table, $q] = $this->rel($e);
            $kind = ($e['kind'] ?? 'table') === 'sequence' ? 'sequence' : 'table';
            $ar = $this->addRemove($e, $this->whitelist($kind), $kind . ' ' . $table, self::ALIASES);
            $ar = self::effective($ar, self::findPrivs($plan->current['tables'] ?? null, ['db' => $db, 'schema' => $schema, 'table' => $table]));
            $this->grantRevoke($plan, strtoupper($kind) . ' ' . $q, $ar, $db);
        }
    }

    private function planColumns(PrivilegePlan $plan, array $entries): void
    {
        $byTable = [];
        foreach ($entries as $e) {
            $db = $this->nameField($e, 'db', 63);
            [$schema, $table, $q] = $this->rel($e);
            $col = $this->nameField($e, 'column', 63);
            $this->ident($col, 'column name');
            $ar = $this->addRemove($e, self::COLUMN, 'column ' . $col, self::ALIASES);
            $ar = self::effective($ar, self::findPrivs($plan->current['columns'] ?? null, ['db' => $db, 'schema' => $schema, 'table' => $table, 'column' => $col]));
            $key = $db . "\0" . $q;
            $byTable[$key]['db'] = $db;
            $byTable[$key]['on'] = 'TABLE ' . $q;
            foreach (['add', 'remove'] as $op) {
                foreach ($ar[$op] as $p) {
                    $byTable[$key][$op][$p][] = $col;
                }
            }
        }
        $this->planColumnGrants($plan, $byTable, self::COLUMN);
    }

    private function planRename(PrivilegePlan $plan, string $user, array $rename): void
    {
        $new = isset($rename['user']) && is_string($rename['user']) ? $rename['user'] : '';
        if ($new !== '' && $new !== $user) {
            $plan->add('ALTER ROLE ' . $plan->grantee . ' RENAME TO ' . $this->ident($new, 'role name'));
            $plan->warn('pg_rename_md5');
            $plan->lockoutRisk('rename_self');
        }
    }

    private function grantRevoke(PrivilegePlan $plan, string $on, array $ar, ?string $db): void
    {
        if ($ar['remove']) {
            $plan->add('REVOKE ' . implode(', ', $ar['remove']) . ' ON ' . $on . ' FROM ' . $plan->grantee, $db);
        }
        if ($ar['add']) {
            $plan->add('GRANT ' . implode(', ', $ar['add']) . ' ON ' . $on . ' TO ' . $plan->grantee, $db);
        }
    }

    public function createRole(string $name, bool $login = false): array
    {
        return [self::stmt('CREATE ROLE ' . $this->ident($name, 'role name') . ($login ? ' WITH LOGIN' : ''))];
    }

    public function dropRole(string $name): array
    {
        return [self::stmt('DROP ROLE ' . $this->ident($name, 'role name'))];
    }
}
