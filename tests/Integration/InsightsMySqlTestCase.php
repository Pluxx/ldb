<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\MySqlDriver;
use Ldb\Insights\IndexHealth;
use PHPUnit\Framework\TestCase;

/**
 * Database insights (db.objects free_size, db.indexHealth) against MySQL-family servers. Env prefix per
 * subclass (<PREFIX>_DSN / _USER / _PASS, see MySqlDriverTestCase). Works on a throwaway database
 * "ldb_ins_<random>" with its own fixture tables.
 */
abstract class InsightsMySqlTestCase extends TestCase
{
    private ?MySqlDriver $d = null;
    private string $db = '';

    abstract protected static function envPrefix(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::envPrefix() . '_DSN');
        if (!$dsn || !extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('Set ' . static::envPrefix() . '_DSN/USER/PASS to run these integration tests');
        }
        $parts = [];
        foreach (explode(';', (string) preg_replace('/^mysql:/', '', (string) $dsn)) as $kv) {
            if (strpos($kv, '=') !== false) {
                [$k, $v] = explode('=', $kv, 2);
                $parts[strtolower(trim($k))] = trim($v);
            }
        }
        $this->d = new MySqlDriver();
        $this->d->connect([
            'driver' => 'mysql',
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => (int) ($parts['port'] ?? 3306),
            'user' => (string) getenv(static::envPrefix() . '_USER'),
            'password' => (string) getenv(static::envPrefix() . '_PASS'),
            'database' => null,
            'options' => [],
        ]);
        $this->db = 'ldb_ins_' . bin2hex(random_bytes(4));
        $this->d->createDatabase($this->db, 'utf8mb4_unicode_ci');
        $this->d->select($this->db);
        $pdo = $this->d->pdo();
        $pdo->exec('CREATE TABLE parent (id INT PRIMARY KEY, code VARCHAR(20), UNIQUE KEY uq_code (code)) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE child (id INT PRIMARY KEY, parent_id INT, a INT, b INT, c INT,
            KEY by_a (a), KEY by_a_b (a, b), KEY by_a_dup (a), KEY by_c_desc (c DESC),
            CONSTRAINT fk_parent FOREIGN KEY (parent_id) REFERENCES parent (id)) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE nopk (x INT, y INT) ENGINE=InnoDB');
        $pdo->exec('CREATE VIEW v_child AS SELECT id FROM child');
        $pdo->exec("INSERT INTO parent VALUES (1, 'a'), (2, 'b')");
        $pdo->exec('INSERT INTO child VALUES (1, 1, 1, 1, 1), (2, 2, 2, 2, 2)');
    }

    protected function tearDown(): void
    {
        if ($this->d !== null) {
            $this->d->pdo()->exec('DROP DATABASE IF EXISTS `' . $this->db . '`');
            $this->d = null;
        }
    }

    private function health(): array
    {
        $d = $this->d;
        return IndexHealth::analyze(
            $d->indexCatalog(),
            $d->indexUsage(),
            'mysql',
            fn(string $n): string => $d->quoteIdentifier($n),
            $this->db,
        );
    }

    public function testListTablesReportsFreeSize(): void
    {
        $byName = array_column($this->d->listTables(), null, 'name');
        $this->assertIsInt($byName['child']['free_size']);
        $this->assertNull($byName['v_child']['free_size']);
    }

    public function testIndexCatalog(): void
    {
        $catalog = array_column($this->d->indexCatalog(), null, 'name');
        $this->assertSame(['child', 'nopk', 'parent'], array_keys($catalog), 'base tables only');
        $child = array_column($catalog['child']['indexes'], null, 'name');
        $this->assertTrue($child['PRIMARY']['primary']);
        $this->assertSame(['a', 'b'], $child['by_a_b']['columns']);
        $this->assertSame(['parent_id'], $child['fk_parent']['columns'], 'InnoDB created the foreign key index');
        $this->assertSame([['name' => 'fk_parent', 'columns' => ['parent_id'], 'ref_table' => 'parent']], $catalog['child']['foreign_keys']);
        $this->assertTrue(array_column($catalog['parent']['indexes'], null, 'name')['uq_code']['unique']);
    }

    public function testIndexHealth(): void
    {
        $h = $this->health();
        $this->assertSame(3, $h['tables']);
        $this->assertSame(['by_a_dup'], array_column($h['duplicates'], 'index'));
        $this->assertSame('by_a', $h['duplicates'][0]['duplicate_of']);
        $this->assertSame(['by_a'], array_column($h['redundant'], 'index'));
        $this->assertSame('by_a_b', $h['redundant'][0]['covered_by']);
        $this->assertSame([['table' => 'nopk', 'unique_index' => null]], $h['no_primary_key']);
        $this->assertSame([], $h['unindexed_foreign_keys'], 'InnoDB indexes foreign keys itself');

        $u = $h['unused'];
        if ($u['available']) {
            $this->assertSame('performance_schema', $u['source']);
            $this->assertTrue($u['resets_on_restart']);
            $this->assertNotNull($u['since']);
            $this->assertNotContains('PRIMARY', array_column($u['items'], 'index'));
            $this->assertNotContains('uq_code', array_column($u['items'], 'index'));
        } else {
            $this->assertContains($u['reason'], ['disabled', 'no_privilege']);
        }

        // the suggested statement is valid SQL for this server (copied by the user, run here to prove it)
        $this->d->pdo()->exec((string) $h['duplicates'][0]['drop_sql']);
        $after = $this->health();
        $this->assertSame([], $after['duplicates']);
        $this->assertNotContains('by_a_dup', array_column(array_column($this->d->indexCatalog(), null, 'name')['child']['indexes'], 'name'));
    }

    public function testIndexUsageNeverThrows(): void
    {
        $u = $this->d->indexUsage();
        $this->assertSame(['available', 'reason', 'source', 'since', 'resets_on_restart', 'rows'], array_keys($u));
        foreach ($u['rows'] as $r) {
            $this->assertIsInt($r['scans']);
        }
    }
}
