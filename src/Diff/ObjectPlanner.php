<?php

declare(strict_types=1);

namespace Ldb\Diff;

use Ldb\Db\DriverInterface;
use Ldb\Support\DependencyOrder;

/** Plans views, routines, triggers and events: removed / changed ones are dropped before the table changes, new ones created after. */
final class ObjectPlanner
{
    /** When a PostgreSQL routine can be created, by the tables, columns and views it needs. */
    public const BEFORE_TABLES = 0;
    public const AFTER_NEW_TABLES = 1;
    public const AFTER_TABLES = 2;
    private const WITH_VIEWS = 3;

    private DriverInterface $db;
    private string $driver;
    private SchemaSnapshot $src;
    private SchemaSnapshot $tgt;
    private ChangeSelection $changes;
    private TargetDefinitions $definitions;
    private MigrationScript $script;
    /** @var array<string,string> view name => DDL of target views that dropViews() dropped only for their dependencies */
    private array $recreateViews = [];
    private bool $areBodiesUnchecked = false;
    /** @var array<string,true> keys of dropped PostgreSQL routines */
    private array $droppedRoutines = [];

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
        foreach (['removed', 'changed'] as $action) {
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

    /**
     * PostgreSQL: removed routines that need a removed table or changed column go before it, all others last.
     * Changed ones are replaced in place (CREATE OR REPLACE) where that works, see dropReplacedRoutines(); those
     * that name a dropped view went with it.
     */
    public function dropRoutines(bool $beforeTables): void
    {
        $removed = array_keys($this->changes->tablesRemoved());
        foreach ($this->changes->objects('routine', 'removed') as $key => $c) {
            $routine = $this->tgt->routines()[$key] ?? null;
            if ($routine === null || isset($this->droppedRoutines[$key])) {
                continue;
            }
            $ddl = (string) $routine['ddl'];
            if ((self::headNames($ddl, $removed) || $this->bindsChangedColumns($ddl)) === $beforeTables) {
                $this->dropRoutine((string) $key, (string) $c['id']);
            }
        }
    }

    /** PostgreSQL: routines that CREATE OR REPLACE cannot turn into the new ones. After the views, which may use them. */
    public function dropReplacedRoutines(): void
    {
        foreach ($this->replacedRoutines() as $key => $id) {
            if (!isset($this->droppedRoutines[$key])) {
                $this->dropRoutine((string) $key, $id);
            }
        }
    }

    private function dropRoutine(string $key, string $changeId): void
    {
        $this->droppedRoutines[$key] = true;
        $this->script->emit('drop_routine', [$this->dropSql('routine', $this->tgt->routines()[$key])], [$changeId]);
        if (isset($this->replacedRoutines()[$key])) {
            $this->script->warn('routine_recreated', ['routine' => $this->tgt->routines()[$key]['name']], $changeId);
        }
    }

    /** @return array<string,string> key => change id: another result type, fewer defaults, or other argument names or modes */
    private function replacedRoutines(): array
    {
        $out = [];
        foreach ($this->changes->objects('routine', 'changed') as $key => $c) {
            [$oldHead, $oldResult] = self::routineHead($this->tgt, (string) $key);
            [$newHead, $newResult] = self::routineHead($this->src, (string) $key);
            if ($oldResult !== $newResult || substr_count($newHead, ' DEFAULT ') < substr_count($oldHead, ' DEFAULT ')) {
                $out[(string) $key] = (string) $c['id'];
            }
        }
        $added = array_map(fn($key): string => (string) $this->src->routines()[$key]['name'], array_keys($this->changes->objects('routine', 'added')));
        foreach ($this->changes->objects('routine', 'removed') as $key => $c) {
            if (in_array((string) ($this->tgt->routines()[$key]['name'] ?? ''), $added, true)) {
                $out[(string) $key] = (string) $c['id'];
            }
        }
        return $out;
    }

    /** @return array{0:string,1:string} pg_get_functiondef() up to LANGUAGE, and its RETURNS line */
    private static function routineHead(SchemaSnapshot $snapshot, string $key): array
    {
        $ddl = Normalizer::unqualify((string) ($snapshot->routines()[$key]['ddl'] ?? ''), 'pgsql', null, $snapshot->schema());
        $head = (string) preg_replace('/\n LANGUAGE .*$/s', '', $ddl);
        return [$head, preg_match('/\n RETURNS (.*)$/s', $head, $m) ? $m[1] : ''];
    }

    /** PostgreSQL: added and changed routines whose turn it is; createViews() does those that need a view. @param int $stage one of the constants */
    public function createRoutines(int $stage): void
    {
        foreach ($this->newRoutines($stage) as $key => $ddl) {
            $this->createRoutine((string) $key, $ddl);
        }
    }

    /** @return array<string,string> key => DDL */
    private function newRoutines(int $stage): array
    {
        $views = array_merge(array_keys($this->changes->objects('view', 'added')), array_keys($this->changes->objects('view', 'changed')), array_keys($this->recreateViews));
        $tables = array_keys($this->changes->tablesAdded());
        return array_filter($this->newDefinitions('routine'), function (string $ddl) use ($stage, $views, $tables): bool {
            if (self::headNames($ddl, $views)) {
                return $stage === self::WITH_VIEWS;
            }
            if ($this->bindsChangedColumns($ddl)) {
                return $stage === self::AFTER_TABLES;
            }
            return $stage === (self::headNames($ddl, $tables) ? self::AFTER_NEW_TABLES : self::BEFORE_TABLES);
        });
    }

    private function createRoutine(string $key, string $ddl): void
    {
        if (!$this->areBodiesUnchecked) {
            $this->areBodiesUnchecked = true; // the bodies may use tables and views that come later
            $this->script->emit('create_routine', ['SET check_function_bodies = off']);
        }
        $this->script->emit('create_routine', $this->definitions->adaptDdl($ddl), [$this->changeId('routine', $key)]);
    }

    /** The script may be run in a session that goes on. */
    public function finish(): void
    {
        if ($this->areBodiesUnchecked) {
            $this->script->emit('create_routine', ['RESET check_function_bodies']);
        }
    }

    /** Whether a PostgreSQL routine without a quoted body, which is bound to the columns it uses, names a table whose columns change. */
    private function bindsChangedColumns(string $ddl): bool
    {
        $tables = array_filter(
            $this->changes->changedTables(),
            fn(string $table): bool => $this->changes->in($table, 'column_added', 'column_removed', 'column_renamed', 'column_changed') !== [],
        );
        return self::withoutQuotedBody($ddl) === $ddl && self::headNames($ddl, $tables);
    }

    private static function withoutQuotedBody(string $ddl): string
    {
        return (string) preg_replace('/\bAS\s+(\$\w*\$|\').*$/is', '', $ddl);
    }

    /**
     * Whether a PostgreSQL routine needs one of the relations to exist: named before its body, or anywhere
     * without a quoted body (BEGIN ATOMIC, RETURN).
     * @param array<int,int|string> $relations
     */
    private static function headNames(string $ddl, array $relations): bool
    {
        $head = self::withoutQuotedBody($ddl);
        foreach ($relations as $relation) {
            if (Normalizer::mentions($head, (string) $relation)) {
                return true;
            }
        }
        return false;
    }

    /** @param string $type routine | trigger | event */
    public function create(string $type): void
    {
        foreach ($this->newDefinitions($type) as $key => $ddl) {
            $statements = $this->definitions->adaptDdl($ddl);
            if ($type === 'trigger' && $this->driver === 'mysql') {
                $statements = $this->inOrder($statements, $key);
            }
            $this->script->emit('create_' . $type, $statements, [$this->changeId($type, $key)]);
        }
    }

    /** @return array<string,string> key => DDL of the added and changed objects, in source order */
    private function newDefinitions(string $type): array
    {
        $out = [];
        foreach ($type === 'routine' ? $this->src->routines() : ($type === 'trigger' ? $this->src->triggers() : $this->src->events()) as $key => $object) {
            if ($object['ddl'] !== null && $this->changeId($type, (string) $key) !== '') {
                $out[(string) $key] = (string) $object['ddl'];
            }
        }
        return $out;
    }

    /** Id of the change that adds or replaces an object, empty without one. */
    private function changeId(string $type, string $key): string
    {
        return (string) ($this->changes->objects($type, 'added')[$key]['id'] ?? $this->changes->objects($type, 'changed')[$key]['id'] ?? '');
    }

    /**
     * MySQL runs triggers of the same event in the order of their creation: put a new one before those that stay.
     * @param string[] $statements
     * @return string[]
     */
    private function inOrder(array $statements, string $key): array
    {
        $trigger = $this->src->triggers()[$key];
        $isLater = false;
        foreach ($this->src->triggers() as $other => $t) {
            $other = (string) $other;
            if ($isLater && $t['table'] === $trigger['table'] && $t['event'] === $trigger['event']
                && isset($this->tgt->triggers()[$other]) && $this->changeId('trigger', $other) === '') {
                $precedes = '$0 PRECEDES ' . str_replace(['\\', '$'], ['\\\\', '\\$'], $this->db->quoteIdentifier($t['name']));
                return array_map(static fn(string $sql): string => (string) preg_replace('/\bFOR\s+EACH\s+ROW\b/i', $precedes, $sql, 1), $statements);
            }
            $isLater = $isLater || $other === $key;
        }
        return $statements;
    }

    /**
     * Drop removed/changed views (+ PostgreSQL views depending on structurally changed tables,
     * and views depending on dropped views), dependents first; with them the dropped PostgreSQL routines that name such a view.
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
        $ddl += $this->recreateViews;
        $routines = [];
        if ($this->driver === 'pgsql') {
            foreach (array_map(static fn(array $c): string => (string) $c['id'], $this->changes->objects('routine', 'removed')) + $this->replacedRoutines() as $key => $id) {
                $routine = $this->tgt->routines()[$key] ?? null;
                if ($routine !== null && self::headNames((string) $routine['ddl'], array_keys($ddl))) {
                    $routines[$key] = (string) $routine['ddl'];
                    $ids['routine ' . $key] = $id;
                }
            }
        }
        foreach (array_reverse($this->orderViews($ddl, $routines, $this->tgt)) as $name) {
            if (isset($routines[self::routineKey($name)])) {
                $this->dropRoutine(self::routineKey($name), $ids[$name]);
                continue;
            }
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
        $routines = $this->driver === 'pgsql' ? $this->newRoutines(self::WITH_VIEWS) : [];
        foreach ($this->orderViews($ddl + $this->recreateViews, $routines, $this->src) as $name) {
            if (isset($routines[self::routineKey($name)])) {
                $this->createRoutine(self::routineKey($name), $routines[self::routineKey($name)]);
            } elseif (isset($ids[$name])) {
                $this->script->emit('create_view', $this->definitions->adaptDdl($ddl[$name]), [$ids[$name]]);
            } else {
                $this->script->emit('create_view', $this->definitions->split($this->recreateViews[$name]));
            }
        }
    }

    /**
     * Target views that must be dropped too because they use a structurally changed table, a routine
     * that is created anew or one of the dropped views, directly or through another view.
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
        foreach (array_keys($this->replacedRoutines()) as $key) {
            $touched[] = $this->tgt->routines()[$key]['name'];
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
     * Names of the views, and "routine <key>", ordered so that each comes after those its definition mentions.
     * @param array<string,?string> $ddl view name => DDL
     * @param array<string,string> $routines key => DDL
     * @return string[]
     */
    private function orderViews(array $ddl, array $routines, SchemaSnapshot $snapshot): array
    {
        $names = array_map('strval', array_keys($ddl));
        $deps = [];
        foreach ($names as $name) {
            $body = self::viewBody((string) $ddl[$name]);
            $deps[$name] = array_filter($names, static fn(string $other): bool => $other !== $name && Normalizer::mentions($body, $other));
            foreach (array_keys($routines) as $key) {
                if (Normalizer::mentions($body, (string) $snapshot->routines()[$key]['name'])) {
                    $deps[$name][] = 'routine ' . $key;
                }
            }
        }
        foreach ($routines as $key => $routine) {
            $deps['routine ' . $key] = array_filter($names, static fn(string $name): bool => self::headNames($routine, [$name]));
        }
        return DependencyOrder::sort(array_map('strval', array_keys($deps)), $deps);
    }

    private static function routineKey(string $name): string
    {
        return (string) substr($name, strlen('routine ')); // false before PHP 8 for a short view name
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
