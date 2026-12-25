<?php

declare(strict_types=1);

namespace Ldb\Export;

use Ldb\Db\AbstractPdoDriver;
use Ldb\Db\DriverInterface;
use Ldb\Support\DependencyOrder;

/** Orders routines and views for a dump, so that each one is created after those it uses. */
final class ObjectOrder
{
    private DriverInterface $db;

    public function __construct(DriverInterface $db)
    {
        $this->db = $db;
    }

    /**
     * Routines come first (views may call them) unless SQL Server knows that one uses a view.
     * @param string[] $routines
     * @param string[] $views
     * @return array<int,array{0:string,1:string}> ['routine'|'view', name]
     */
    public function sort(array $routines, array $views): array
    {
        $objects = [];
        foreach (['routine' => $routines, 'view' => $views] as $kind => $names) {
            foreach ($names as $name) {
                $objects[$kind . ':' . $name] = [$kind, $name];
            }
        }
        $dependencies = [];
        foreach ($this->dependencies($views) as [$name, $used]) {
            foreach (['view:' . $name, 'routine:' . $name] as $key) {
                $dependencies[$key][] = 'view:' . $used;
                $dependencies[$key][] = 'routine:' . $used;
            }
        }
        return array_map(
            static fn(string $key): array => $objects[$key],
            DependencyOrder::sort(array_keys($objects), $dependencies),
        );
    }

    /**
     * @param string[] $views
     * @return array<int,array{0:string,1:string}> [object, object it uses]
     */
    private function dependencies(array $views): array
    {
        if ($this->db instanceof AbstractPdoDriver) {
            switch ($this->db::id()) {
                case 'pgsql':
                    return $this->pgSqlDependencies($this->db);
                case 'sqlsrv':
                    return $this->sqlSrvDependencies($this->db);
                case 'mysql':
                    return $this->mySqlDependencies($views);
            }
        }
        return []; // SQLite checks a view only when it is used
    }

    private function pgSqlDependencies(AbstractPdoDriver $db): array
    {
        return self::pairs($db->fetchAll(
            "SELECT DISTINCT v.relname AS object, u.relname AS used
             FROM pg_rewrite r JOIN pg_class v ON v.oid = r.ev_class
             JOIN pg_depend d ON d.classid = 'pg_rewrite'::regclass AND d.objid = r.oid AND d.refclassid = 'pg_class'::regclass
             JOIN pg_class u ON u.oid = d.refobjid AND u.relkind IN ('v', 'm') AND u.relnamespace = v.relnamespace AND u.oid <> v.oid
             JOIN pg_namespace n ON n.oid = v.relnamespace
             WHERE n.nspname = ? ORDER BY 1, 2",
            [(string) $db->currentSchema()],
        ));
    }

    private function sqlSrvDependencies(AbstractPdoDriver $db): array
    {
        return self::pairs($db->fetchAll(
            'SELECT DISTINCT o.name AS object, d.referenced_entity_name AS used
             FROM sys.sql_expression_dependencies d JOIN sys.objects o ON o.object_id = d.referencing_id
             JOIN sys.schemas s ON s.schema_id = o.schema_id
             WHERE s.name = ? AND d.referenced_entity_name <> o.name ORDER BY 1, 2',
            [(string) $db->currentSchema()],
        ));
    }

    /** SHOW CREATE VIEW qualifies every column, so a bare name that is no alias is a table or view. */
    private function mySqlDependencies(array $views): array
    {
        $pairs = [];
        foreach ($views as $view) {
            $ddl = $this->db->createStatement($view, 'view');
            foreach ($views as $used) {
                $name = preg_quote($this->db->quoteIdentifier($used), '/');
                if ($used !== $view && preg_match('/(?<!\.)(?<!\bAS )' . $name . '/i', $ddl)) {
                    $pairs[] = [$view, $used];
                }
            }
        }
        return $pairs;
    }

    private static function pairs(array $rows): array
    {
        return array_map(static fn(array $r): array => [(string) $r['object'], (string) $r['used']], $rows);
    }
}
