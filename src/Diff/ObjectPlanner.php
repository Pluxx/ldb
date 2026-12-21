<?php

declare(strict_types=1);

namespace Ldb\Diff;

use Ldb\Db\DriverInterface;
use Ldb\Support\DependencyOrder;

/** Plans views, routines, triggers and events: removed / changed ones are dropped before the table changes, new ones created after. */
final class ObjectPlanner
{
    private DriverInterface $db;
    private string $driver;
    private SchemaSnapshot $src;
    private SchemaSnapshot $tgt;
    private ChangeSelection $changes;
    private TargetDefinitions $definitions;
    private MigrationScript $script;
    /** @var array<string,string> view name => DDL of target views that dropViews() dropped only for their dependencies */
    private array $recreateViews = [];

    public function __construct(
        DriverInterface $target,
        SchemaSnapshot $source,
        SchemaSnapshot $targetSnapshot,
        ChangeSelection $changes,
        TargetDefinitions $definitions,
        MigrationScript $script
    ) {
        $this->db = $target;
        $this->driver = $target::id();
        $this->src = $source;
        $this->tgt = $targetSnapshot;
        $this->changes = $changes;
        $this->definitions = $definitions;
        $this->script = $script;
    }

    /** @param string $type routine | trigger | event */
    public function drop(string $type): void
    {
        // PostgreSQL routines are replaced in place (CREATE OR REPLACE): dropping would fail while triggers use them.
        $actions = $type === 'routine' && $this->driver === 'pgsql' ? ['removed'] : ['removed', 'changed'];
        foreach ($actions as $action) {
            foreach ($this->changes->objects($type, $action) as $key => $c) {
                $obj = self::find($this->tgt, $type, (string) $key);
                if ($obj === null) {
                    continue;
                }
                if ($type === 'trigger' && $this->driver === 'sqlite' && isset($this->changes->tablesRemoved()[(string) $obj['table']])) {
                    continue; // dropped with its table
                }
                $this->script->emit('drop_' . $type, [$this->dropSql($type, $obj)], [(string) $c['id']]);
            }
        }
    }

    /** @param string $type routine | trigger | event */
    public function create(string $type): void
    {
        foreach (['added', 'changed'] as $action) {
            foreach ($this->changes->objects($type, $action) as $key => $c) {
                $obj = self::find($this->src, $type, (string) $key);
                if ($obj !== null && $obj['ddl'] !== null) {
                    $this->script->emit('create_' . $type, $this->definitions->adaptDdl((string) $obj['ddl']), [(string) $c['id']]);
                }
            }
        }
    }

    /**
     * Drop removed/changed views (+ PostgreSQL views depending on structurally changed tables,
     * and views depending on dropped views), dependents first.
     */
    public function dropViews(): void
    {
        $views = $this->tgt->views();
        $ddl = [];
        $ids = [];
        foreach (['removed', 'changed'] as $action) {
            foreach ($this->changes->objects('view', $action) as $key => $c) {
                if (isset($views[$key])) {
                    $ddl[$key] = $views[$key]['ddl'];
                    $ids[$key] = (string) $c['id'];
                }
            }
        }
        if ($this->driver === 'pgsql') {
            $this->recreateViews = $this->dependentViews(array_keys($ids));
        }
        foreach (array_reverse($this->orderViews($ddl + $this->recreateViews)) as $name) {
            $this->script->emit('drop_view', [$this->dropSql('view', $views[$name])], isset($ids[$name]) ? [$ids[$name]] : []);
        }
    }

    public function createViews(): void
    {
        $ddl = [];
        $ids = [];
        foreach (['added', 'changed'] as $action) {
            foreach ($this->changes->objects('view', $action) as $key => $c) {
                $view = self::find($this->src, 'view', (string) $key);
                if ($view !== null && $view['ddl'] !== null) {
                    $ddl[$key] = $view['ddl'];
                    $ids[$key] = (string) $c['id'];
                }
            }
        }
        foreach ($this->orderViews($ddl + $this->recreateViews) as $name) {
            if (isset($ids[$name])) {
                $this->script->emit('create_view', $this->definitions->adaptDdl($ddl[$name]), [$ids[$name]]);
            } else {
                $this->script->emit('create_view', $this->definitions->split($this->recreateViews[$name]));
            }
        }
    }

    /**
     * Target views that must be dropped too because they use a structurally changed table or one of
     * the dropped views, directly or through another view.
     * @param array<int,int|string> $dropped view names
     * @return array<string,string> view name => DDL
     */
    private function dependentViews(array $dropped): array
    {
        $touched = array_keys($this->changes->tablesRemoved());
        foreach ($this->changes->changedTables() as $table) {
            if ($this->changes->affectedColumns($table)) {
                $touched[] = $table;
            }
        }
        $dropped = array_flip($dropped);
        $dependents = [];
        do {
            $found = false;
            foreach ($this->tgt->views() as $name => $v) {
                if (isset($dropped[$name]) || $v['ddl'] === null) {
                    continue;
                }
                $body = self::viewBody($v['ddl']);
                foreach (array_merge($touched, array_keys($dropped)) as $dep) {
                    if (Normalizer::mentions($body, (string) $dep)) {
                        $dropped[$name] = true;
                        $dependents[$name] = $v['ddl'];
                        $this->script->warn('view_recreated', ['view' => $name]);
                        $found = true;
                        break;
                    }
                }
            }
        } while ($found);
        return $dependents;
    }

    /**
     * View names ordered so that a view comes after the views its definition mentions.
     * @param array<string,?string> $ddl view name => DDL
     * @return string[]
     */
    private function orderViews(array $ddl): array
    {
        $names = array_map('strval', array_keys($ddl));
        $deps = [];
        foreach ($names as $name) {
            $body = self::viewBody((string) $ddl[$name]);
            $deps[$name] = array_filter($names, static fn(string $other): bool => $other !== $name && Normalizer::mentions($body, $other));
        }
        return DependencyOrder::sort($names, $deps);
    }

    private static function viewBody(string $ddl): string
    {
        return (string) preg_replace('/^.*?\bAS\b/is', '', $ddl);
    }

    private static function find(SchemaSnapshot $snapshot, string $type, string $key): ?array
    {
        switch ($type) {
            case 'view':
                return $snapshot->views()[$key] ?? null;
            case 'routine':
                return $snapshot->routines()[$key] ?? null;
            case 'trigger':
                return $snapshot->triggers()[$key] ?? null;
            case 'event':
                return $snapshot->events()[$key] ?? null;
        }
        return null;
    }

    private function dropSql(string $type, array $obj): string
    {
        $db = $this->db;
        $name = (string) $obj['name'];
        switch ($type) {
            case 'view':
                $mat = $this->driver === 'pgsql' && preg_match('/^\s*CREATE\s+MATERIALIZED\s+VIEW/i', (string) ($obj['ddl'] ?? ''));
                return 'DROP ' . ($mat ? 'MATERIALIZED VIEW ' : 'VIEW ') . $db->quoteTable($name);
            case 'routine':
                $kind = strtoupper((string) $obj['type']) === 'PROCEDURE' ? 'PROCEDURE' : 'FUNCTION';
                if ($this->driver === 'pgsql') {
                    return 'DROP ' . $kind . ' ' . $db->quoteTable($name) . '(' . (string) ($obj['arguments'] ?? '') . ')';
                }
                return 'DROP ' . $kind . ' ' . $db->quoteTable($name);
            case 'trigger':
                if ($this->driver === 'pgsql') {
                    return 'DROP TRIGGER ' . $db->quoteIdentifier($name) . ' ON ' . $db->quoteTable((string) $obj['table']);
                }
                return 'DROP TRIGGER ' . ($this->driver === 'mysql' ? $db->quoteTable($name) : $db->quoteIdentifier($name));
            case 'event':
                return 'DROP EVENT ' . $db->quoteTable($name);
        }
        return '';
    }
}
