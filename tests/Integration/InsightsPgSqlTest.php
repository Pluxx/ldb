<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\PgSqlDriver;
use Ldb\Insights\IndexHealth;
use PHPUnit\Framework\TestCase;

/**
 * Database insights on PostgreSQL (env LDB_TEST_PGSQL_DSN / _USER / _PASS): index catalog, usage
 * statistics and index health in a throwaway schema "ldb_ins_<random>" of the test database.
 */
final class InsightsPgSqlTest extends TestCase
{
    private ?PgSqlDriver $d = null;
    private string $schema = '';

    protected function setUp(): void
    {
        $dsn = getenv('LDB_TEST_PGSQL_DSN');
        if (!$dsn || !extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('Set LDB_TEST_PGSQL_DSN/USER/PASS to run PostgreSQL integration tests');
        }
        $parts = [];
        foreach (explode(';', (string) preg_replace('/^pgsql:/', '', (string) $dsn)) as $kv) {
            if (strpos($kv, '=') !== false) {
                [$k, $v] = explode('=', $kv, 2);
                $parts[strtolower(trim($k))] = trim($v);
            }
        }
        $db = $parts['dbname'] ?? 'postgres';
        $this->d = new PgSqlDriver();
        $this->d->connect([
            'driver' => 'pgsql',
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => (int) ($parts['port'] ?? 5432),
            'user' => (string) getenv('LDB_TEST_PGSQL_USER'),
            'password' => (string) getenv('LDB_TEST_PGSQL_PASS'),
            'database' => $db,
            'options' => [],
        ]);
        $this->schema = 'ldb_ins_' . bin2hex(random_bytes(4));
        $s = '"' . $this->schema . '"';
        $pdo = $this->d->pdo();
        $pdo->exec("CREATE SCHEMA $s");
        $pdo->exec("CREATE TABLE $s.parent (id int PRIMARY KEY, code text CONSTRAINT parent_code_key UNIQUE)");
        $pdo->exec("ALTER TABLE $s.parent ADD CONSTRAINT uq_code_again UNIQUE (code)");
        $pdo->exec("CREATE TABLE $s.child (id int PRIMARY KEY, parent_id int REFERENCES $s.parent (id), a int, b int, c int, d int)");
        $pdo->exec("CREATE INDEX by_a ON $s.child (a)");
        $pdo->exec("CREATE INDEX by_a_b ON $s.child (a, b)");
        $pdo->exec("CREATE INDEX by_a_dup ON $s.child (a)");
        $pdo->exec("CREATE INDEX by_b_incl ON $s.child (b) INCLUDE (c)");
        $pdo->exec("CREATE INDEX by_c_partial ON $s.child (c) WHERE c > 0");
        $pdo->exec("CREATE INDEX by_d_desc ON $s.child (d DESC, lower(a::text))");
        $pdo->exec("CREATE UNIQUE INDEX child_id_again ON $s.child (id)");
        $pdo->exec("CREATE TABLE $s.nopk (x int)");
        $pdo->exec("CREATE VIEW $s.v_child AS SELECT id FROM $s.child");
        $this->d->select($db, $this->schema);
    }

    protected function tearDown(): void
    {
        if ($this->d !== null) {
            $this->d->pdo()->exec('DROP SCHEMA IF EXISTS "' . $this->schema . '" CASCADE');
            $this->d = null;
        }
    }

    private function health(): array
    {
        $d = $this->d;
        return IndexHealth::analyze(
            $d->indexCatalog(),
            $d->indexUsage(),
            'pgsql',
            fn(string $n): string => $d->quoteIdentifier($n),
            $this->schema,
        );
    }

    public function testIndexCatalog(): void
    {
        $catalog = array_column($this->d->indexCatalog(), null, 'name');
        $this->assertSame(['child', 'nopk', 'parent'], array_keys($catalog));
        $ix = array_column($catalog['child']['indexes'], null, 'name');
        $this->assertTrue($ix['child_pkey']['primary']);
        $this->assertTrue($ix['child_pkey']['constraint']);
        $this->assertFalse($ix['child_id_again']['constraint'], 'a unique index is no constraint');
        $this->assertSame(['b'], $ix['by_b_incl']['columns']);
        $this->assertSame(['c'], $ix['by_b_incl']['include']);
        $this->assertSame('c > 0', $ix['by_c_partial']['predicate']);
        $this->assertSame(['d', 'lower(a::text)'], $ix['by_d_desc']['columns']);
        $this->assertSame([true, false], $ix['by_d_desc']['desc']);
        $this->assertSame('btree', $ix['by_a']['type']);
        $this->assertSame([['name' => 'child_parent_id_fkey', 'columns' => ['parent_id'], 'ref_table' => 'parent']], $catalog['child']['foreign_keys']);
    }

    /** Indexes for other queries or with another rule are no duplicates. */
    public function testIndexesThatOnlyLookAlike(): void
    {
        $s = '"' . $this->schema . '"';
        $pdo = $this->d->pdo();
        $pdo->exec("CREATE TABLE $s.alike (a text, b int);
            CREATE INDEX a1 ON $s.alike (a); CREATE INDEX a2 ON $s.alike (a text_pattern_ops); CREATE INDEX a3 ON $s.alike (a COLLATE \"C\");
            CREATE INDEX a4 ON $s.alike (a NULLS FIRST); CREATE INDEX a5 ON $s.alike (a text_pattern_ops);
            INSERT INTO $s.alike VALUES ('x', 1), ('x', 1)");
        try {
            $pdo->exec("CREATE UNIQUE INDEX CONCURRENTLY a0_broken ON $s.alike (a)");
            $this->fail('the rows are not unique');
        } catch (\PDOException $e) {
            $pdo->exec("TRUNCATE $s.alike"); // leaves the index behind, invalid
        }
        if (version_compare($this->d->serverVersion(), '15', '>=')) {
            $pdo->exec("CREATE UNIQUE INDEX b1 ON $s.alike (b); CREATE UNIQUE INDEX b2 ON $s.alike (b) NULLS NOT DISTINCT");
        }
        $duplicates = array_filter($this->health()['duplicates'], static fn(array $x): bool => $x['table'] === 'alike');
        $this->assertSame(['a5' => 'a2'], array_column($duplicates, 'duplicate_of', 'index'));
        $this->assertSame(['a text_pattern_ops'], array_values($duplicates)[0]['columns']);
    }

    public function testIndexHealth(): void
    {
        $h = $this->health();
        $dups = [];
        foreach ($h['duplicates'] as $x) {
            $dups[$x['index']] = $x['duplicate_of'];
        }
        ksort($dups);
        $this->assertSame(['by_a_dup' => 'by_a', 'child_id_again' => 'child_pkey', 'uq_code_again' => 'parent_code_key'], $dups);
        $this->assertSame(['by_a'], array_column($h['redundant'], 'index'));
        $this->assertSame([['table' => 'nopk', 'unique_index' => null]], $h['no_primary_key']);
        $this->assertSame(['child_parent_id_fkey'], array_column($h['unindexed_foreign_keys'], 'name'));

        $u = $h['unused'];
        $this->assertTrue($u['available']);
        $this->assertSame('pg_stat_user_indexes', $u['source']);
        $this->assertFalse($u['resets_on_restart']);
        $names = array_column($u['items'], 'index');
        $this->assertContains('by_a_b', $names);
        $this->assertNotContains('child_pkey', $names);
        $this->assertNotContains('child_id_again', $names, 'unique indexes are never reported as unused');

        // every suggested statement is valid on this server (index and constraint variants)
        $sql = array_column($h['duplicates'], 'drop_sql', 'index');
        $this->assertSame('ALTER TABLE "' . $this->schema . '"."parent" DROP CONSTRAINT "uq_code_again";', $sql['uq_code_again']);
        foreach ($h['duplicates'] as $x) {
            $this->d->pdo()->exec((string) $x['drop_sql']);
        }
        $this->d->pdo()->exec((string) $h['redundant'][0]['drop_sql']);
        $after = $this->health();
        $this->assertSame([], $after['duplicates']);
        $this->assertSame([], $after['redundant']);
    }
}
