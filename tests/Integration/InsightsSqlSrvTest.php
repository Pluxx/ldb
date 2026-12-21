<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\SqlSrvDriver;
use Ldb\Insights\IndexHealth;
use PHPUnit\Framework\TestCase;

/**
 * Database insights on SQL Server (env LDB_TEST_SQLSRV_DSN / _USER / _PASS): table sizes, index catalog,
 * usage statistics and index health in a throwaway schema "ldb_ins_<random>" of the test database.
 */
final class InsightsSqlSrvTest extends TestCase
{
    private ?SqlSrvDriver $d = null;
    private string $schema = '';

    protected function setUp(): void
    {
        $this->d = SqlSrvServer::driver();
        if ($this->d === null) {
            $this->markTestSkipped('Set LDB_TEST_SQLSRV_DSN/USER/PASS to run SQL Server integration tests');
        }
        $this->schema = 'ldb_ins_' . bin2hex(random_bytes(4));
        $s = '[' . $this->schema . ']';
        $pdo = $this->d->pdo();
        $pdo->exec("CREATE SCHEMA $s");
        $pdo->exec("CREATE TABLE $s.parent (id int NOT NULL CONSTRAINT PK_parent PRIMARY KEY, code nvarchar(20) NULL CONSTRAINT UQ_parent_code UNIQUE)");
        $pdo->exec("ALTER TABLE $s.parent ADD CONSTRAINT UQ_parent_code_again UNIQUE (code)");
        // primary key NONCLUSTERED, the table is clustered on a non-unique index
        $pdo->exec("CREATE TABLE $s.child (id int NOT NULL CONSTRAINT PK_child PRIMARY KEY NONCLUSTERED,
            parent_id int NULL CONSTRAINT FK_child_parent REFERENCES $s.parent (id), a int, b int, c int, d int, created datetime2 NULL)");
        $pdo->exec("CREATE CLUSTERED INDEX CX_child_created ON $s.child (created)");
        $pdo->exec("CREATE INDEX IX_created_a ON $s.child (created, a)");
        $pdo->exec("CREATE INDEX IX_a ON $s.child (a)");
        $pdo->exec("CREATE INDEX IX_a_b ON $s.child (a, b)");
        $pdo->exec("CREATE INDEX IX_a_dup ON $s.child (a)");
        $pdo->exec("CREATE INDEX IX_b_incl ON $s.child (b) INCLUDE (c)");
        $pdo->exec("CREATE INDEX IX_c_filtered ON $s.child (c) WHERE c > 0");
        $pdo->exec("CREATE INDEX IX_d_desc ON $s.child (d DESC, a)");
        $pdo->exec("CREATE UNIQUE INDEX UX_child_id_again ON $s.child (id)");
        $pdo->exec("CREATE TABLE $s.nopk (x int NOT NULL)");
        $pdo->exec("CREATE UNIQUE INDEX UX_nopk_x ON $s.nopk (x)");
        $pdo->exec("INSERT INTO $s.child (id, a, b, c, d, created) VALUES (1, 1, 1, 1, 1, SYSDATETIME()), (2, 2, 2, 0, 2, SYSDATETIME())");
        $pdo->exec("CREATE VIEW $s.v_child AS SELECT id FROM $s.child");
        $this->d->select(SqlSrvServer::DATABASE, $this->schema);
    }

    protected function tearDown(): void
    {
        if ($this->d !== null) {
            $s = '[' . $this->schema . ']';
            foreach (["VIEW $s.v_child", "TABLE $s.child", "TABLE $s.parent", "TABLE $s.nopk"] as $obj) {
                $this->d->pdo()->exec("DROP $obj");
            }
            $this->d->pdo()->exec("DROP SCHEMA $s");
            $this->d = null;
        }
    }

    private function health(): array
    {
        $d = $this->d;
        return IndexHealth::analyze(
            $d->indexCatalog(),
            $d->indexUsage(),
            'sqlsrv',
            fn(string $n): string => $d->quoteIdentifier($n),
            $this->schema,
        );
    }

    public function testTableSizes(): void
    {
        $tables = array_column($this->d->listTables(), null, 'name');
        $this->assertSame(['child', 'nopk', 'parent', 'v_child'], array_keys($tables));
        $child = $tables['child'];
        $this->assertSame(2, $child['rows']);
        $this->assertGreaterThan(0, $child['data_size']);
        $this->assertGreaterThan(0, $child['index_size']);
        $this->assertIsInt($child['free_size']);
        $this->assertGreaterThanOrEqual(0, $child['free_size']);
        $this->assertSame('view', $tables['v_child']['type']);
        $this->assertNull($tables['v_child']['free_size']);
        $this->assertNull($tables['v_child']['data_size']);
    }

    public function testIndexCatalog(): void
    {
        $catalog = array_column($this->d->indexCatalog(), null, 'name');
        $this->assertSame(['child', 'nopk', 'parent'], array_keys($catalog), 'tables of the selected schema only, no views');
        $ix = array_column($catalog['child']['indexes'], null, 'name');
        $this->assertTrue($ix['PK_child']['primary']);
        $this->assertTrue($ix['PK_child']['constraint']);
        $this->assertSame('NONCLUSTERED', $ix['PK_child']['type']);
        $this->assertSame('CLUSTERED', $ix['CX_child_created']['type']);
        $this->assertFalse($ix['UX_child_id_again']['constraint'], 'a unique index is no constraint');
        $this->assertSame(['b'], $ix['IX_b_incl']['columns']);
        $this->assertSame(['c'], $ix['IX_b_incl']['include']);
        $this->assertSame('([c]>(0))', $ix['IX_c_filtered']['predicate']);
        $this->assertSame(['d', 'a'], $ix['IX_d_desc']['columns']);
        $this->assertSame([true, false], $ix['IX_d_desc']['desc']);
        $this->assertTrue(array_column($catalog['parent']['indexes'], null, 'name')['UQ_parent_code_again']['constraint']);
        $this->assertSame([['name' => 'FK_child_parent', 'columns' => ['parent_id'], 'ref_table' => 'parent']], $catalog['child']['foreign_keys']);
    }

    public function testIndexHealth(): void
    {
        $h = $this->health();
        $dups = [];
        foreach ($h['duplicates'] as $x) {
            $dups[$x['index']] = $x['duplicate_of'];
        }
        ksort($dups);
        $this->assertSame(['IX_a_dup' => 'IX_a', 'UQ_parent_code_again' => 'UQ_parent_code', 'UX_child_id_again' => 'PK_child'], $dups);
        $this->assertSame(['IX_a'], array_column($h['redundant'], 'index'), 'the clustered index is never redundant');
        $this->assertSame([['table' => 'nopk', 'unique_index' => 'UX_nopk_x']], $h['no_primary_key']);
        $this->assertSame(['FK_child_parent'], array_column($h['unindexed_foreign_keys'], 'name'));

        $u = $h['unused'];
        $this->assertTrue($u['available']);
        $this->assertSame('dm_db_index_usage_stats', $u['source']);
        $this->assertTrue($u['resets_on_restart']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $u['since']);
        $names = array_column($u['items'], 'index');
        $this->assertContains('IX_a_b', $names);
        $this->assertNotContains('PK_child', $names);
        $this->assertNotContains('UX_child_id_again', $names, 'unique indexes are never reported as unused');
        $this->assertNotContains('CX_child_created', $names, 'dropping the clustered index would rebuild the table as a heap');

        // every suggested statement is valid on this server (index and constraint variants)
        $sql = array_column($h['duplicates'], 'drop_sql', 'index');
        $this->assertSame('ALTER TABLE [' . $this->schema . '].[parent] DROP CONSTRAINT [UQ_parent_code_again];', $sql['UQ_parent_code_again']);
        $this->assertSame('DROP INDEX [IX_a_dup] ON [' . $this->schema . '].[child];', $sql['IX_a_dup']);
        foreach ($h['duplicates'] as $x) {
            $this->d->pdo()->exec((string) $x['drop_sql']);
        }
        $this->d->pdo()->exec((string) $h['redundant'][0]['drop_sql']);
        $after = $this->health();
        $this->assertSame([], $after['duplicates']);
        $this->assertSame([], $after['redundant']);
    }
}
