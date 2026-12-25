<?php

declare(strict_types=1);

namespace Ldb\Privileges;

/**
 * Collects the SHOW GRANTS lines of one account into the per-level privilege lists of a
 * PrivilegeState (ARCHITECTURE.md).
 */
final class MySqlGrantCollector
{
    private MySqlPrivilegePlanner $planner;
    private ?string $mariaDbRole;
    /** @var string[] */
    private array $global = [];
    /** @var array<string,string[]> 'p' / 'l' (pattern / literal name) . shown name => privileges */
    private array $databases = [];
    /** @var array<string,array{db:string,pattern:bool}> same keys as $databases */
    private array $databaseNames = [];
    /** @var array<string,array{db:?string,table:string,privileges:string[]}> */
    private array $tables = [];
    /** @var array<string,array{db:?string,table:string,column:string,privileges:string[]}> */
    private array $columns = [];
    /** @var array<int,array{db:?string,name:string,kind:string,privileges:string[]}> */
    private array $routines = [];
    /** @var array<int,array{name:string,host:?string,admin:bool}> */
    private array $roles = [];
    private bool $staticGrantOption = false;
    /** @var string[] dynamic privileges the account may pass on (MySQL 8 keeps that per privilege) */
    private array $grantableDynamic = [];
    /** @var array<int,array{privileges:string[],grant:string}> partial revokes (MySQL 8) */
    private array $restrictions = [];
    /** @var string[] */
    private array $proxies = [];

    /** @param string|null $mariaDbRole SHOW GRANTS of a MariaDB role also lists what it inherits from its roles */
    public function __construct(MySqlPrivilegePlanner $planner, ?string $mariaDbRole = null)
    {
        $this->planner = $planner;
        $this->mariaDbRole = $mariaDbRole;
    }

    /** Add one SHOW GRANTS line; lines the parser does not understand are skipped. */
    public function add(string $line): void
    {
        $grant = MySqlGrantParser::parse($line);
        if ($grant === null) {
            $this->addOther($line);
            return;
        }
        if ($this->mariaDbRole !== null && $grant['grantee'] !== $this->mariaDbRole) {
            return;
        }
        if ($grant['type'] === 'roles') {
            foreach ($grant['roles'] as $r) {
                $host = $this->planner->rolesHaveHost() ? ($r['host'] ?? '%') : null;
                $this->roles[] = ['name' => $r['name'], 'host' => $host, 'admin' => $grant['admin_option']];
            }
            return;
        }
        $on = $grant['on'];
        switch ($on['level']) {
            case 'global':
                $privs = $this->objectPrivileges($grant);
                if ($grant['grant_option']) {
                    $dynamic = array_values(array_filter($privs, [$this->planner, 'isDynamic']));
                    $this->grantableDynamic = self::union($this->grantableDynamic, $dynamic);
                    $this->staticGrantOption = $this->staticGrantOption || !$dynamic;
                }
                $this->global = self::union($this->global, $privs);
                break;
            case 'database':
                $this->addDatabase($on['db'], $this->objectPrivileges($grant));
                break;
            case 'table':
                $this->addColumns($grant);
                $k = $on['db'] . "\0" . $on['table'];
                $privs = self::union($this->tables[$k]['privileges'] ?? [], $this->objectPrivileges($grant));
                $this->tables[$k] = ['db' => $on['db'], 'table' => $on['table'], 'privileges' => $privs];
                break;
            case 'routine':
                $this->addRoutine($grant);
                break;
        }
    }

    /** @return array{global:string[],databases:array[],tables:array[],columns:array[],routines:array[]} */
    public function levels(): array
    {
        $databases = [];
        foreach ($this->databases as $k => $privs) {
            if ($privs) {
                $databases[] = $this->databaseNames[$k] + ['privileges' => $privs];
            }
        }
        $columns = [];
        foreach ($this->columns as $c) {
            $c['privileges'] = array_values(array_unique($c['privileges']));
            $columns[] = $c;
        }
        return [
            'global' => $this->global,
            'databases' => $databases,
            'tables' => array_values(array_filter($this->tables, static fn($t) => (bool) $t['privileges'])),
            'columns' => $columns,
            'routines' => $this->routines,
        ];
    }

    /** @return array<int,array{name:string,host:?string,admin:bool}> granted roles */
    public function roles(): array
    {
        return $this->roles;
    }

    /** What the state only names, because the editor cannot change it. */
    private function addOther(string $line): void
    {
        if (preg_match('/^REVOKE (.+?) ON /', $line, $m)) {
            $names = array_map([AbstractPrivilegePlanner::class, 'canon'], explode(',', $m[1]));
            $this->restrictions[] = ['privileges' => $names, 'grant' => $line];
        } elseif (stripos($line, 'GRANT PROXY ') === 0) {
            $this->proxies[] = $line;
        }
    }

    /** @return array<int,array{privileges:string[],grant:string}> partial revokes (MySQL 8) */
    public function restrictions(): array
    {
        return $this->restrictions;
    }

    /** @return string[] GRANT PROXY lines */
    public function proxies(): array
    {
        return $this->proxies;
    }

    /** What the global GRANT OPTION covers. @return array{static:bool,dynamic:string[]} */
    public function grantOption(): array
    {
        return ['static' => $this->staticGrantOption, 'dynamic' => $this->grantableDynamic];
    }

    private function addDatabase(string $stored, array $names): void
    {
        // stored form is a pattern: unescape literal names for display, keep wildcard patterns as stored
        $pattern = MySqlGrantParser::hasWildcard($stored);
        $shown = $pattern ? $stored : MySqlGrantParser::unescapePattern($stored);
        $k = ($pattern ? 'p' : 'l') . $shown;
        $this->databaseNames[$k] = ['db' => $shown, 'pattern' => $pattern];
        $this->databases[$k] = self::union($this->databases[$k] ?? [], $names);
    }

    private function addColumns(array $grant): void
    {
        $on = $grant['on'];
        foreach ($grant['privileges'] as $priv) {
            foreach ($priv['columns'] ?? [] as $c) {
                $k = $on['db'] . "\0" . $on['table'] . "\0" . $c;
                $this->columns[$k]['db'] = $on['db'];
                $this->columns[$k]['table'] = $on['table'];
                $this->columns[$k]['column'] = $c;
                $this->columns[$k]['privileges'][] = self::privilegeName($priv['name']);
            }
        }
    }

    private function addRoutine(array $grant): void
    {
        $on = $grant['on'];
        $names = array_map(static fn($p) => AbstractPrivilegePlanner::canon($p['name']), $grant['privileges']);
        $names = array_values(array_filter($names, static fn($n) => $n !== 'USAGE'));
        $this->routines[] = ['db' => $on['db'], 'name' => $on['name'], 'kind' => $on['routine_type'], 'privileges' => $names];
    }

    /**
     * Privileges of a grant on the object as a whole: ALL is spelled out, USAGE (= none) and column
     * privileges are left out.
     * @return string[]
     */
    private function objectPrivileges(array $grant): array
    {
        $level = $grant['on']['level'];
        $names = [];
        foreach ($grant['privileges'] as $priv) {
            $name = self::privilegeName($priv['name']);
            if ($name === 'USAGE' || ($priv['columns'] !== null && $level === 'table')) {
                continue;
            }
            if ($name === 'ALL' || $name === 'ALL PRIVILEGES') {
                $names = array_merge($names, $this->planner->allOf($level));
                continue;
            }
            $names[] = $name;
        }
        if ($grant['grant_option']) {
            $names[] = 'GRANT OPTION';
        }
        return $names;
    }

    private static function privilegeName(string $raw): string
    {
        $name = AbstractPrivilegePlanner::canon($raw);
        if ($name === 'GRANT') {
            return 'GRANT OPTION';
        }
        return $name === 'DELETE VERSIONING ROWS' ? 'DELETE HISTORY' : $name;
    }

    /** @return string[] */
    private static function union(array $a, array $b): array
    {
        return array_values(array_unique(array_merge($a, $b)));
    }
}
