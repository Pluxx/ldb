<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\SqliteDriver;
use Ldb\Insights\IndexHealth;
use PHPUnit\Framework\TestCase;

/** Database insights on a temporary SQLite file; always runs with pdo_sqlite. */
final class InsightsSqliteTest extends TestCase
{
    private string $file = '';
    private ?SqliteDriver $d = null;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite not available');
        }
        $this->file = (string) tempnam(sys_get_temp_dir(), 'ldb_ins_');
        $this->d = new SqliteDriver();
        $this->d->connect(['driver' => 'sqlite', 'file' => $this->file, 'options' => []]);
        $pdo = $this->d->pdo();
        $pdo->exec('CREATE TABLE parent (id INTEGER PRIMARY KEY, code TEXT UNIQUE)');
        $pdo->exec('CREATE TABLE child (id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES parent (id), a INT, b INT)');
        $pdo->exec('CREATE INDEX by_a ON child (a)');
        $pdo->exec('CREATE INDEX by_a_b ON child (a, b)');
        $pdo->exec('CREATE INDEX by_a_dup ON child (a)');
        $pdo->exec('CREATE UNIQUE INDEX ux_code ON parent (code)');
        $pdo->exec('CREATE INDEX by_lower ON child (lower(a))');
        $pdo->exec('CREATE INDEX by_upper ON child (upper(a))');
        $pdo->exec('CREATE INDEX by_b_partial ON child (b) WHERE b > 0');
        $pdo->exec('CREATE TABLE nopk (x)');
        $pdo->exec('CREATE TABLE textpk (code TEXT PRIMARY KEY, n INT)');
        $pdo->exec('CREATE VIEW v_child AS SELECT id FROM child');
    }

    protected function tearDown(): void
    {
        $this->d = null;
        foreach ([$this->file, $this->file . '-wal', $this->file . '-shm'] as $f) {
            if ($f !== '' && is_file($f)) {
                @unlink($f);
            }
        }
    }

    private function health(): array
    {
        $d = $this->d;
        return IndexHealth::analyze($d->indexCatalog(), $d->indexUsage(), 'sqlite', fn(string $n): string => $d->quoteIdentifier($n), null);
    }

    public function testIndexCatalog(): void
    {
        $this->assertFalse($this->d->capabilities()['index_usage']);
        $catalog = array_column($this->d->indexCatalog(), null, 'name');
        $this->assertSame(['child', 'nopk', 'parent', 'textpk'], array_keys($catalog));
        $parent = array_column($catalog['parent']['indexes'], null, 'name');
        $this->assertTrue($parent['PRIMARY']['primary'], 'INTEGER PRIMARY KEY is reported as PRIMARY');
        $this->assertFalse($parent['PRIMARY']['droppable']);
        $this->assertFalse($parent['sqlite_autoindex_parent_1']['droppable']);
        $this->assertTrue($parent['ux_code']['droppable']);
        $child = array_column($catalog['child']['indexes'], null, 'name');
        $this->assertSame('b > 0', $child['by_b_partial']['predicate']);
        $this->assertTrue($child['by_lower']['opaque']);
        $this->assertSame(['parent_id'], $catalog['child']['foreign_keys'][0]['columns']);
        $this->assertTrue(array_column($catalog['textpk']['indexes'], null, 'name')['PRIMARY']['primary']);
    }

    public function testIndexHealth(): void
    {
        $h = $this->health();
        $dups = array_column($h['duplicates'], 'duplicate_of', 'index');
        ksort($dups);
        $this->assertSame(['by_a_dup' => 'by_a', 'ux_code' => 'sqlite_autoindex_parent_1'], $dups);
        $this->assertSame(['by_a'], array_column($h['redundant'], 'index'));
        $this->assertSame([['table' => 'nopk', 'unique_index' => null]], $h['no_primary_key']);
        $this->assertSame(['child'], array_column($h['unindexed_foreign_keys'], 'table'));
        $this->assertFalse($h['unused']['available']);
        $this->assertSame('unsupported', $h['unused']['reason']);

        foreach ($h['duplicates'] as $x) {
            $this->d->pdo()->exec((string) $x['drop_sql']);
        }
        $this->d->pdo()->exec((string) $h['redundant'][0]['drop_sql']);
        $after = $this->health();
        $this->assertSame([], $after['duplicates']);
        $this->assertSame([], $after['redundant']);
    }

    public function testListTablesFreeSizeIsNull(): void
    {
        foreach ($this->d->listTables() as $t) {
            $this->assertArrayHasKey('free_size', $t);
            $this->assertNull($t['free_size']);
        }
    }
}
