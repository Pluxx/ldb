<?php

declare(strict_types=1);

namespace Ldb\Diff;

use Ldb\Db\DriverInterface;

/**
 * Turns selected SchemaComparer changes into an ordered SQL script for the TARGET, using the
 * target driver's own DDL builders (buildCreateTable / buildAlterTable with an AlterSpec) and the
 * source's DDL text for views, routines, triggers and events (DEFINER stripped unless kept,
 * qualifiers moved to the target database/schema).
 *
 * Phases (in this order):
 *   drop_fk        foreign keys that are removed/changed, reference dropped tables, or use columns
 *                  that change type/are dropped/renamed (re-added in add_fk) — not on SQLite
 *   drop_trigger, drop_routine, drop_event, drop_view (removed/changed; on PostgreSQL also views
 *                  that depend on tables whose columns change, recreated afterwards)
 *   drop_check, drop_table, create_table, alter_table (one AlterSpec per table; SQLite rebuilds),
 *   add_index (raw index DDL: PostgreSQL, SQLite expression/partial indexes), add_check, add_fk,
 *   create_routine, create_view (dependency order), create_trigger, create_event
 *   PostgreSQL: routines come before the tables, checks and views that can use them (bodies unchecked), or after the
 *   tables, columns or views they need themselves; removed ones go once nothing uses them any more.
 *
 * The driver must have the target database/schema selected. buildAlterTable() of PostgreSQL
 * (modify / drop_index) and SQLite reads the target's current structure, so each table gets one
 * AlterSpec (SQLite: including its foreign keys).
 */
final class MigrationPlanner
{
    private DriverInterface $db;
    private string $driver;
    private SchemaSnapshot $src;
    private SchemaSnapshot $tgt;
    private array $opts;

    public function __construct(DriverInterface $target, SchemaSnapshot $source, SchemaSnapshot $targetSnapshot, array $options = [])
    {
        $this->db = $target;
        $this->driver = $target::id();
        $this->src = $source;
        $this->tgt = $targetSnapshot;
        $this->opts = SchemaComparer::options($options) + ['exclude_destructive' => !empty($options['exclude_destructive'])];
    }

    /**
     * @param array<int,array<string,mixed>> $changes  from SchemaComparer::compare()
     * @param string[]|null $selected change ids to include (null = all)
     * @return array{statements:array<int,array{sql:string,phase:string,changes:string[],tx_control:bool,destructive:bool}>,
     *               sql:string[],warnings:array<int,array<string,mixed>>,included:string[],excluded:string[]}
     */
    public function plan(array $changes, ?array $selected = null): array
    {
        $sel = $selected === null ? null : array_flip(array_map('strval', $selected));
        $included = [];
        $excluded = [];
        foreach ($changes as $c) {
            $skip = ($sel !== null && !isset($sel[$c['id']])) || ($this->opts['exclude_destructive'] && !empty($c['destructive']));
            if ($skip) {
                $excluded[] = $c['id'];
                continue;
            }
            $included[] = $c;
        }
        $script = new MigrationScript($this->driver);
        foreach (SchemaComparer::notCompared($this->src, $this->tgt, $this->opts) as $w) {
            $script->warn($w['code'], $w['params']);
        }
        foreach ($included as $c) {
            $this->changeWarnings($c, $script);
        }

        // without a readable source definition there is nothing to create, so nothing may be dropped for it
        $selection = new ChangeSelection(array_filter($included, static fn(array $c): bool => !in_array('definition_missing', (array) ($c['warnings'] ?? []), true)));
        $definitions = new TargetDefinitions($this->db, $this->src, $this->tgt, $this->opts['ignore']);
        $constraints = new ConstraintPlanner($this->db, $this->src, $this->tgt, $selection, $definitions, $script);
        $tables = new TablePlanner($this->db, $this->src, $this->tgt, $selection, $definitions, $script);
        $objects = new ObjectPlanner($this->db, $this->src, $this->tgt, $selection, $definitions, $script);
        $separateConstraints = $this->driver !== 'sqlite';

        if ($separateConstraints) {
            $constraints->dropForeignKeys();
        }
        $isPg = $this->driver === 'pgsql';
        $objects->drop('trigger');
        if (!$isPg) {
            $objects->drop('routine');
        }
        $objects->drop('event');
        $objects->dropViews();
        if ($separateConstraints) {
            $constraints->dropChecks();
        }
        if ($isPg) {
            $objects->dropReplacedRoutines();
            $objects->dropRoutines(true);
        }
        $tables->drop();
        if ($isPg) {
            $objects->createRoutines(ObjectPlanner::BEFORE_TABLES);
        }
        $tables->create();
        if ($isPg) {
            $objects->createRoutines(ObjectPlanner::AFTER_NEW_TABLES);
        }
        $tables->alter();
        if ($isPg) {
            $objects->createRoutines(ObjectPlanner::AFTER_TABLES);
        }
        if ($separateConstraints) {
            $constraints->addChecks();
            $constraints->addForeignKeys();
        }
        if (!$isPg) {
            $objects->create('routine'); // a view must find its functions
        }
        $objects->createViews();
        if ($isPg) {
            $objects->dropRoutines(false);
        }
        $objects->create('trigger');
        $objects->create('event');
        $objects->finish();

        $statements = $script->statements();
        return [
            'statements' => $statements,
            'sql' => array_column($statements, 'sql'),
            'warnings' => $script->warnings(),
            'included' => array_map(static fn(array $c): string => (string) $c['id'], $included),
            'excluded' => $excluded,
        ];
    }

    /** Warnings about a selected change itself (data loss, unsupported or unreadable definitions). */
    private function changeWarnings(array $c, MigrationScript $script): void
    {
        $id = (string) $c['id'];
        $table = (string) ($c['table'] ?? '');
        switch ($c['kind']) {
            case 'table_removed':
                $script->warn('drop_table', ['table' => $table], $id);
                return;
            case 'column_removed':
                $script->warn('drop_column', ['table' => $table, 'column' => $c['object']], $id);
                return;
            case 'column_changed':
                if (in_array('narrowing', (array) $c['warnings'], true)) {
                    $script->warn('narrowing', ['table' => $table, 'column' => $c['object'], 'from' => $c['before']['type'] ?? '', 'to' => $c['after']['type'] ?? ''], $id);
                }
                if (in_array('not_null', (array) $c['warnings'], true)) {
                    $rows = $c['null_rows'] ?? null;
                    if ($rows === null || $rows > 0) {
                        $script->warn($rows === null ? 'not_null' : 'not_null_nulls', ['table' => $table, 'column' => $c['object'], 'rows' => $rows], $id);
                    }
                }
                if ($this->driver === 'pgsql' && in_array('generated', (array) $c['fields'], true)) {
                    $script->warn('generated_unsupported', ['table' => $table, 'column' => $c['object']], $id);
                }
                return;
            case 'option_changed':
                if (in_array('partitioning', (array) $c['fields'], true)) {
                    $script->warn('partitioning_unsupported', ['table' => $table], $id);
                }
                return;
            case 'column_added':
                $col = $this->src->column($table, (string) $c['object']);
                if ($this->driver === 'pgsql' && $col !== null && Normalizer::generated($col) !== null) {
                    $script->warn('generated_unsupported', ['table' => $table, 'column' => $c['object']], $id);
                }
                return;
        }
        if (in_array('definition_missing', (array) ($c['warnings'] ?? []), true)) {
            $script->warn('definition_missing', ['object' => $c['object'], 'type' => $c['object_type']], $id);
        }
    }
}
