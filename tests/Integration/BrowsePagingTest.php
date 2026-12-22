<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\AbstractPdoDriver;
use Ldb\Db\MySqlDriver;
use Ldb\Db\PgSqlDriver;
use Ldb\Db\SqliteDriver;
use PHPUnit\Framework\TestCase;

/** Paging of browse(): every row appears exactly once, also when the sort column has equal values. */
final class BrowsePagingTest extends TestCase
{
    private const ROWS = 1000;
    private const PER_PAGE = 50;

    private AbstractPdoDriver $db;
    private string $name = '';
    private string $file = '';

    /** @return array<string,array{string}> */
    public static function engines(): array
    {
        return ['mariadb' => ['MARIADB'], 'mysql' => ['MYSQL'], 'pgsql' => ['PGSQL'], 'sqlite' => ['SQLITE']];
    }

    protected function tearDown(): void
    {
        if ($this->name !== '') {
            $this->db->dropDatabase($this->name);
        }
        if ($this->file !== '') {
            unlink($this->file);
        }
    }

    /** @dataProvider engines */
    public function testSortedPagesShowEveryRowOnce(string $engine): void
    {
        $this->open($engine);
        foreach (['ASC', 'DESC'] as $dir) {
            $ids = [];
            for ($page = 1; $page <= self::ROWS / self::PER_PAGE; $page++) {
                $result = $this->browse(['page' => $page, 'order' => [['column' => 'grp', 'dir' => $dir]]]);
                $ids = array_merge($ids, array_map('intval', array_column($result['rows'], 0)));
            }
            sort($ids);
            $this->assertSame(range(1, self::ROWS), $ids, $dir);
        }
    }

    /** @dataProvider engines */
    public function testLastPageIsFoundByCounting(string $engine): void
    {
        $this->open($engine);
        $this->db->deleteRows('t', [['id' => 1], ['id' => 2]]);
        $last = $this->browse(['page' => 1, 'last_page' => true]);
        $this->assertSame(20, $last['page']);
        $this->assertSame(self::ROWS - 2, $last['total']);
        $this->assertCount(48, $last['rows']);

        $none = $this->browse(['last_page' => true, 'filters' => [['column' => 'id', 'op' => '=', 'value' => 1]]]);
        $this->assertSame([1, 0, []], [$none['page'], $none['total'], $none['rows']]);
    }

    public function testEditedRowKeepsItsPlaceOnPostgreSql(): void
    {
        $this->open('PGSQL');
        $this->db->updateRow('t', ['id' => 3], ['grp' => 99]);
        $this->assertEquals([1, 2, 3], array_slice(array_column($this->browse([])['rows'], 0), 0, 3));
    }

    public function testLargePostgreSqlTableBreaksTiesOnlyWhenFiltered(): void
    {
        $this->open('PGSQL');
        $this->db->pdo()->exec("UPDATE pg_class SET reltuples = 1000000 WHERE oid = 't'::regclass");
        $order = ['order' => [['column' => 'grp', 'dir' => 'DESC']]];
        $this->assertStringContainsString('ORDER BY "grp" DESC LIMIT', $this->browse($order)['sql']);
        $filtered = $this->browse($order + ['filters' => [['column' => 'id', 'op' => '>', 'value' => 5]]]);
        $this->assertStringContainsString('ORDER BY "grp" DESC, "id" DESC LIMIT', $filtered['sql']);
        $this->assertStringNotContainsString('ORDER BY', $this->browse([])['sql']);
    }

    private function browse(array $options): array
    {
        return $this->db->browse('t', $options + ['per_page' => self::PER_PAGE]);
    }

    private function open(string $engine): void
    {
        if ($engine === 'SQLITE') {
            $this->file = (string) tempnam(sys_get_temp_dir(), 'ldb');
            $this->db = new SqliteDriver();
            $this->db->connect(['driver' => 'sqlite', 'file' => $this->file, 'options' => []]);
        } else {
            $this->connect($engine);
        }
        $this->db->pdo()->exec('CREATE TABLE t (id INT PRIMARY KEY, grp INT, pad VARCHAR(200))');
        $rows = array_map(static fn(int $i): string => sprintf("(%d, %d, '%s')", $i, $i % 3, str_repeat('x', $i % 150)), range(1, self::ROWS));
        $this->db->pdo()->exec('INSERT INTO t VALUES ' . implode(',', $rows));
    }

    private function connect(string $engine): void
    {
        $dsn = (string) getenv("LDB_TEST_{$engine}_DSN");
        $isPg = $engine === 'PGSQL';
        if ($dsn === '' || !extension_loaded($isPg ? 'pdo_pgsql' : 'pdo_mysql')) {
            $this->markTestSkipped($engine . ' is not configured');
        }
        parse_str(str_replace(';', '&', (string) preg_replace('/^\w+:/', '', $dsn)), $parts);
        $this->db = $isPg ? new PgSqlDriver() : new MySqlDriver();
        $this->db->connect([
            'driver' => $isPg ? 'pgsql' : 'mysql',
            'host' => $parts['host'],
            'port' => (int) $parts['port'],
            'user' => (string) getenv("LDB_TEST_{$engine}_USER"),
            'password' => (string) getenv("LDB_TEST_{$engine}_PASS"),
            'database' => $isPg ? $parts['dbname'] : null,
            'options' => [],
        ]);
        $name = 'ldb_it_' . bin2hex(random_bytes(4));
        $this->db->createDatabase($name);
        $this->name = $name;
        $this->db->select($name, $isPg ? 'public' : null);
    }
}
