<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit\Insights;

use Ldb\Insights\IndexHealth;
use PHPUnit\Framework\TestCase;

final class IndexHealthTest extends TestCase
{
    private static function ix(string $name, array $columns, array $extra = []): array
    {
        return array_merge([
            'name' => $name,
            'columns' => $columns,
            'unique' => false,
            'primary' => false,
            'constraint' => false,
            'type' => 'BTREE',
            'predicate' => null,
        ], $extra);
    }

    private static function pk(array $columns, string $name = 'PRIMARY'): array
    {
        return self::ix($name, $columns, ['unique' => true, 'primary' => true, 'constraint' => true]);
    }

    private static function table(string $name, array $indexes, array $fks = []): array
    {
        return ['name' => $name, 'indexes' => $indexes, 'foreign_keys' => $fks];
    }

    private static function noUsage(): array
    {
        return ['available' => false, 'reason' => 'unsupported', 'source' => null, 'since' => null, 'resets_on_restart' => false, 'rows' => []];
    }

    private static function analyze(array $catalog, string $driver = 'mysql', ?array $usage = null, ?string $container = 'shop'): array
    {
        $q = $driver === 'mysql'
            ? static fn(string $n): string => '`' . str_replace('`', '``', $n) . '`'
            : ($driver === 'sqlsrv'
                ? static fn(string $n): string => '[' . str_replace(']', ']]', $n) . ']'
                : static fn(string $n): string => '"' . str_replace('"', '""', $n) . '"');
        return IndexHealth::analyze($catalog, $usage ?? self::noUsage(), $driver, $q, $container);
    }

    public function testIdenticalIndexesKeepTheStrongest(): void
    {
        $r = self::analyze([self::table('orders', [
            self::pk(['id']),
            self::ix('a_dup', ['customer_id']),
            self::ix('b_unique', ['customer_id'], ['unique' => true, 'constraint' => true]),
            self::ix('c_dup', ['customer_id']),
        ])]);
        $this->assertCount(2, $r['duplicates']);
        $this->assertSame(['a_dup', 'c_dup'], array_column($r['duplicates'], 'index'));
        $this->assertSame(['b_unique', 'b_unique'], array_column($r['duplicates'], 'duplicate_of'));
        $this->assertSame('ALTER TABLE `shop`.`orders` DROP INDEX `a_dup`;', $r['duplicates'][0]['drop_sql']);
        // the dropped duplicates are not reported again as redundant
        $this->assertSame([], $r['redundant']);
        $this->assertSame(4, $r['indexes']);
    }

    public function testPrimaryKeyIsNeverTheDuplicateToDrop(): void
    {
        $r = self::analyze([self::table('t', [
            self::ix('t_id_unique', ['id'], ['unique' => true, 'constraint' => true]),
            self::pk(['id'], 't_pkey'),
        ])], 'pgsql', null, 'public');
        $this->assertCount(1, $r['duplicates']);
        $d = $r['duplicates'][0];
        $this->assertSame('t_id_unique', $d['index']);
        $this->assertSame('t_pkey', $d['duplicate_of']);
        $this->assertSame('ALTER TABLE "public"."t" DROP CONSTRAINT "t_id_unique";', $d['drop_sql']);
    }

    public function testDifferentOrderDirectionPredicateOrIncludeAreNotDuplicates(): void
    {
        $r = self::analyze([self::table('t', [
            self::pk(['id']),
            self::ix('a', ['x', 'y']),
            self::ix('b', ['y', 'x']),
            self::ix('c', ['x', 'y'], ['desc' => [false, true]]),
            self::ix('d', ['x', 'y'], ['predicate' => 'deleted_at IS NULL']),
            self::ix('e', ['x', 'y'], ['include' => ['z']]),
            self::ix('f', ['x', 'y'], ['type' => 'HASH']),
        ])]);
        $this->assertSame([], $r['duplicates']);
        // equal key lists are never a strict prefix, so nothing is redundant either
        $this->assertSame([], $r['redundant']);
    }

    public function testUniqueIndexIsNeverRedundant(): void
    {
        $r = self::analyze([self::table('t', [
            self::pk(['id']),
            self::ix('by_a', ['a']),
            self::ix('by_a_b', ['a', 'b']),
            self::ix('by_a_b_c', ['a', 'b', 'c']),
            self::ix('uq_a', ['a'], ['unique' => true, 'constraint' => true]),
            self::ix('ft_a', ['a'], ['type' => 'FULLTEXT']),
        ])]);
        // by_a is identical to uq_a: the plain one is the duplicate, the unique one stays
        $this->assertSame(['by_a'], array_column($r['duplicates'], 'index'));
        $this->assertSame('uq_a', $r['duplicates'][0]['duplicate_of']);
        // uq_a is a prefix of by_a_b but enforces a constraint; FULLTEXT is no B-tree
        $this->assertSame(['by_a_b'], array_column($r['redundant'], 'index'));
        $this->assertSame('by_a_b_c', $r['redundant'][0]['covered_by']);
    }

    public function testLeftPrefixRedundancy(): void
    {
        $r = self::analyze([self::table('t', [
            self::pk(['id']),
            self::ix('by_a', ['a']),
            self::ix('by_a_b', ['a', 'b']),
            self::ix('by_a_b_c', ['a', 'b', 'c']),
            self::ix('uq_b', ['b'], ['unique' => true, 'constraint' => true]),
            self::ix('by_b_c', ['b', 'c']),
            self::ix('by_c', ['c'], ['type' => 'FULLTEXT']),
            self::ix('by_c_d', ['c', 'd']),
            self::ix('by_id_x', ['id', 'x']),
        ])]);
        $red = [];
        foreach ($r['redundant'] as $x) {
            $red[$x['index']] = $x['covered_by'];
        }
        // shortest covering index wins
        $this->assertSame(['by_a' => 'by_a_b', 'by_a_b' => 'by_a_b_c'], $red);
        $this->assertSame('ALTER TABLE `shop`.`t` DROP INDEX `by_a`;', $r['redundant'][0]['drop_sql']);
        $this->assertSame(['a', 'b'], $r['redundant'][0]['covered_by_columns']);
    }

    public function testPrefixNeedsSamePredicateAndCoveredIncludes(): void
    {
        $r = self::analyze([self::table('t', [
            self::pk(['id']),
            self::ix('p1', ['a'], ['predicate' => 'x > 0']),
            self::ix('p2', ['a', 'b']),
            self::ix('i1', ['c'], ['include' => ['z']]),
            self::ix('i2', ['c', 'd']),
            self::ix('i3', ['e'], ['include' => ['f']]),
            self::ix('i4', ['e', 'g'], ['include' => ['f']]),
            self::ix('i5', ['h'], ['include' => ['k']]),
            self::ix('i6', ['h', 'k']),
            self::ix('d1', ['m']),
            self::ix('d2', ['m', 'n'], ['desc' => [true, false]]),
        ])], 'sqlsrv', null, 'dbo');
        $this->assertSame(['i3', 'i5'], array_column($r['redundant'], 'index'));
        $this->assertSame('DROP INDEX [i3] ON [dbo].[t];', $r['redundant'][0]['drop_sql']);
        $this->assertSame(['e', 'INCLUDE (f)'], $r['redundant'][0]['columns']);
    }

    public function testClusteredAndNonclusteredCompare(): void
    {
        $r = self::analyze([self::table('t', [
            self::ix('PK_t', ['id'], ['unique' => true, 'primary' => true, 'constraint' => true, 'type' => 'CLUSTERED']),
            self::ix('IX_id', ['id'], ['type' => 'NONCLUSTERED']),
        ])], 'sqlsrv', null, 'sales');
        $this->assertSame('IX_id', $r['duplicates'][0]['index']);
        $this->assertSame('DROP INDEX [IX_id] ON [sales].[t];', $r['duplicates'][0]['drop_sql']);
    }

    /** SQL Server: dropping a clustered index rebuilds the table as a heap, so it is never suggested. */
    public function testClusteredIndexIsNeverSuggestedForDropping(): void
    {
        $usage = [
            'available' => true, 'reason' => null, 'source' => 'dm_db_index_usage_stats', 'since' => null, 'resets_on_restart' => true,
            'rows' => [['table' => 't', 'index' => 'CX_a', 'scans' => 0], ['table' => 't', 'index' => 'IX_b', 'scans' => 0]],
        ];
        $r = self::analyze([self::table('t', [
            self::ix('PK_t', ['id'], ['unique' => true, 'primary' => true, 'constraint' => true, 'type' => 'NONCLUSTERED']),
            self::ix('CX_a', ['a'], ['type' => 'CLUSTERED']),
            self::ix('IX_a_b', ['a', 'b'], ['type' => 'NONCLUSTERED']),
            self::ix('AA_a', ['a'], ['type' => 'NONCLUSTERED']),
            self::ix('IX_b', ['b'], ['type' => 'NONCLUSTERED', 'include' => ['z']]),
            self::ix('UX_c', ['c'], ['type' => 'NONCLUSTERED', 'unique' => true]),
            self::ix('CX_c', ['c'], ['type' => 'CLUSTERED']),
        ]), self::table('u', [
            self::ix('PK_u', ['id'], ['unique' => true, 'primary' => true, 'constraint' => true, 'type' => 'NONCLUSTERED']),
            self::ix('CX_id', ['id'], ['type' => 'CLUSTERED']),
            self::ix('IX_id_x', ['id', 'x'], ['type' => 'NONCLUSTERED']),
        ])], 'sqlsrv', $usage, 'dbo');
        // AA_a duplicates the clustered index (kept despite the name); UX_c (unique) is not dropped
        // for the non-unique clustered CX_c; CX_id (same key as the primary key) stays.
        $this->assertSame([['t', 'AA_a', 'CX_a']], array_map(fn(array $x): array => [$x['table'], $x['index'], $x['duplicate_of']], $r['duplicates']));
        $this->assertSame([], $r['redundant'], 'CX_a / CX_id are prefixes of IX_a_b / IX_id_x but clustered');
        $this->assertSame(['IX_b'], array_column($r['unused']['items'], 'index'));

        // a clustered index covers a nonclustered prefix index, INCLUDE columns too (it holds every column)
        $r = self::analyze([self::table('t', [
            self::ix('IX_a', ['a'], ['type' => 'NONCLUSTERED', 'include' => ['z']]),
            self::ix('CX_a_b', ['a', 'b'], ['type' => 'CLUSTERED']),
        ])], 'sqlsrv', null, 'dbo');
        $this->assertSame([['IX_a', 'CX_a_b']], array_map(fn(array $x): array => [$x['index'], $x['covered_by']], $r['redundant']));
    }

    /** Foreign keys may refer to the constraint, then it cannot be dropped. */
    public function testAConstraintIsNotDroppedForAClusteredIndex(): void
    {
        $r = self::analyze([self::table('t', [
            self::ix('CX_a', ['a'], ['type' => 'CLUSTERED', 'unique' => true]),
            self::ix('UQ_a', ['a'], ['type' => 'NONCLUSTERED', 'unique' => true, 'constraint' => true]),
            self::ix('UX_a', ['a'], ['type' => 'NONCLUSTERED', 'unique' => true]),
        ])], 'sqlsrv', null, 'dbo');
        $this->assertSame(['UX_a'], array_column($r['duplicates'], 'index'));
    }

    public function testOpaqueIndexesAreNotCompared(): void
    {
        $r = self::analyze([self::table('t', [
            self::ix('e1', ['(expression)'], ['opaque' => true, 'type' => null]),
            self::ix('e2', ['(expression)'], ['opaque' => true, 'type' => null]),
        ])], 'sqlite', null, null);
        $this->assertSame([], $r['duplicates']);
    }

    public function testSqliteAutoindexIsKeptAndNotDroppable(): void
    {
        $auto = self::ix('sqlite_autoindex_t_1', ['code'], ['unique' => true, 'constraint' => true, 'droppable' => false, 'type' => null]);
        $mine = self::ix('ux_code', ['code'], ['unique' => true, 'type' => null]);
        $r = self::analyze([self::table('t', [$mine, $auto])], 'sqlite', null, null);
        $this->assertSame('ux_code', $r['duplicates'][0]['index']);
        $this->assertSame('DROP INDEX "ux_code";', $r['duplicates'][0]['drop_sql']);
        // equal rank: the one that cannot be dropped is kept
        $auto2 = self::ix('sqlite_autoindex_t_1', ['code'], ['unique' => true, 'constraint' => false, 'droppable' => false, 'type' => null]);
        $r = self::analyze([self::table('t', [$mine, $auto2])], 'sqlite', null, null);
        $this->assertSame('ux_code', $r['duplicates'][0]['index']);
        $this->assertNull(IndexHealth::dropSql('sqlite', 'strval', null, 't', $auto));
    }

    public function testTablesWithoutPrimaryKey(): void
    {
        $r = self::analyze([
            self::table('has_pk', [self::pk(['id'])]),
            self::table('log', []),
            self::table('codes', [self::ix('ux', ['code'], ['unique' => true, 'constraint' => true]), self::ix('partial', ['x'], ['unique' => true, 'predicate' => 'x > 0'])]),
        ]);
        $this->assertSame([
            ['table' => 'log', 'unique_index' => null],
            ['table' => 'codes', 'unique_index' => 'ux'],
        ], $r['no_primary_key']);
        $this->assertSame(3, $r['tables']);
    }

    public function testForeignKeysWithoutSupportingIndex(): void
    {
        $fk = static fn(string $name, array $cols): array => ['name' => $name, 'columns' => $cols, 'ref_table' => 'parent'];
        $r = self::analyze([self::table('child', [
            self::pk(['id']),
            self::ix('by_b_a', ['b', 'a', 'c']),
            self::ix('by_d_partial', ['d'], ['predicate' => 'd IS NOT NULL']),
            self::ix('by_e_gin', ['e'], ['type' => 'gin']),
            self::ix('by_x_f', ['x', 'f']),
        ], [
            $fk('fk_ab', ['a', 'b']),   // leading columns in another order: supported
            $fk('fk_id', ['id']),       // primary key
            $fk('fk_d', ['d']),         // only a partial index
            $fk('fk_e', ['e']),         // only a GIN index
            $fk('fk_f', ['f']),         // not leading
            $fk('fk_g', ['g']),
        ])], 'pgsql', null, 'public');
        $this->assertSame(['fk_d', 'fk_e', 'fk_f', 'fk_g'], array_column($r['unindexed_foreign_keys'], 'name'));
        $this->assertSame(['table' => 'child', 'name' => 'fk_g', 'columns' => ['g'], 'ref_table' => 'parent'], $r['unindexed_foreign_keys'][3]);
    }

    public function testUnusedIndexesSkipConstraintsAndUnknownRows(): void
    {
        $usage = [
            'available' => true, 'reason' => null, 'source' => 'pg_stat_user_indexes', 'since' => '2026-12-01T00:00:00Z',
            'resets_on_restart' => false,
            'rows' => [
                ['table' => 't', 'index' => 't_pkey', 'scans' => 0],
                ['table' => 't', 'index' => 'ux', 'scans' => 0],
                ['table' => 't', 'index' => 'zz_unused', 'scans' => 0],
                ['table' => 't', 'index' => 'by_a_unused', 'scans' => 0],
                ['table' => 't', 'index' => 'used', 'scans' => 12],
                ['table' => 'part_1', 'index' => 'part_1_idx', 'scans' => 0],
            ],
        ];
        $r = self::analyze([self::table('t', [
            self::pk(['id'], 't_pkey'),
            self::ix('ux', ['u'], ['unique' => true]),
            self::ix('zz_unused', ['z']),
            self::ix('by_a_unused', ['a']),
            self::ix('used', ['b']),
        ])], 'pgsql', $usage, 'public');
        $u = $r['unused'];
        $this->assertTrue($u['available']);
        $this->assertSame('2026-12-01T00:00:00Z', $u['since']);
        $this->assertSame(['by_a_unused', 'zz_unused'], array_column($u['items'], 'index'));
        $this->assertSame('DROP INDEX "public"."by_a_unused";', $u['items'][0]['drop_sql']);
    }

    public function testUnusedNotAvailable(): void
    {
        $r = self::analyze([self::table('t', [self::ix('a', ['a'])])], 'mysql', [
            'available' => false, 'reason' => 'disabled', 'source' => 'performance_schema', 'since' => null, 'resets_on_restart' => false, 'rows' => [],
        ]);
        $this->assertFalse($r['unused']['available']);
        $this->assertSame('disabled', $r['unused']['reason']);
        $this->assertSame([], $r['unused']['items']);
    }

    public function testDropSqlDialects(): void
    {
        $q = static fn(string $n): string => '"' . str_replace('"', '""', $n) . '"';
        $this->assertSame('DROP INDEX "my""schema"."ix";', IndexHealth::dropSql('pgsql', $q, 'my"schema', 't', ['name' => 'ix']));
        $this->assertNull(IndexHealth::dropSql('pgsql', $q, 'public', 't', ['name' => 'p', 'primary' => true]));
        $bt = static fn(string $n): string => '`' . str_replace('`', '``', $n) . '`';
        $this->assertSame('ALTER TABLE `d`.`we``ird` DROP INDEX `i``x`;', IndexHealth::dropSql('mysql', $bt, 'd', 'we`ird', ['name' => 'i`x']));
        $br = static fn(string $n): string => '[' . str_replace(']', ']]', $n) . ']';
        $this->assertSame('ALTER TABLE [dbo].[t] DROP CONSTRAINT [UQ_x];', IndexHealth::dropSql('sqlsrv', $br, 'dbo', 't', ['name' => 'UQ_x', 'constraint' => true, 'unique' => true]));
        $this->assertNull(IndexHealth::dropSql('oracle', $q, null, 't', ['name' => 'i']));
    }
}
