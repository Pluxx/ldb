<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\SqlSrvDriver;
use Ldb\Export\SqlExporter;
use Ldb\Import\CsvImporter;
use Ldb\Import\SqlImporter;
use PHPUnit\Framework\TestCase;

/**
 * SQL export → SQL import round trip and CSV import on SQL Server (env LDB_TEST_SQLSRV_DSN / _USER /
 * _PASS, see SqlSrvServer). Works in two throwaway databases "ldb_ie_<random>" (+ "_copy").
 */
final class SqlSrvImportExportTest extends TestCase
{
    private array $params = [];
    private string $db = '';
    /** @var string[] */
    private array $files = [];

    protected function setUp(): void
    {
        $params = SqlSrvServer::params(null);
        if ($params === null) {
            $this->markTestSkipped('Set LDB_TEST_SQLSRV_DSN/USER/PASS to run SQL Server integration tests');
        }
        $this->params = $params;
        $this->db = 'ldb_ie_' . bin2hex(random_bytes(4));
        $d = $this->driver();
        foreach ([$this->db, $this->db . '_copy'] as $db) {
            $d->createDatabase($db, 'Latin1_General_100_CI_AS_SC_UTF8');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }
        if ($this->params === []) {
            return;
        }
        gc_collect_cycles();
        $d = $this->driver();
        foreach ([$this->db, $this->db . '_copy'] as $db) {
            $q = $d->quoteIdentifier($db);
            $d->pdo()->exec("IF DB_ID(N'$db') IS NOT NULL BEGIN ALTER DATABASE $q SET SINGLE_USER WITH ROLLBACK IMMEDIATE; DROP DATABASE $q; END");
        }
    }

    private function driver(?string $db = null): SqlSrvDriver
    {
        $d = new SqlSrvDriver();
        $d->connect(['database' => $db] + $this->params);
        return $d;
    }

    private function tempFile(string $content): string
    {
        $f = (string) tempnam(sys_get_temp_dir(), 'ldb_ie_');
        file_put_contents($f, $content);
        $this->files[] = $f;
        return $f;
    }

    public function testExportedScriptImportsIntoAnotherDatabase(): void
    {
        $src = $this->driver($this->db);
        $src->pdo()->exec("CREATE TABLE dbo.authors (id int IDENTITY(1,1) PRIMARY KEY, name nvarchar(60) NOT NULL, born date NULL, bio nvarchar(max) NULL)");
        $src->pdo()->exec('CREATE TABLE dbo.books (id int IDENTITY(1,1) PRIMARY KEY, author_id int NOT NULL REFERENCES dbo.authors (id),
            title nvarchar(100) NOT NULL, price decimal(8, 2) NULL, cover varbinary(16) NULL, uid uniqueidentifier NULL)');
        $src->pdo()->exec("INSERT INTO dbo.authors (name, born, bio) VALUES (N'山田 太郎', '1970-01-02', N'It''s 🎉'), (N'Nguyễn', NULL, NULL)");
        $src->pdo()->exec("INSERT INTO dbo.books (author_id, title, price, cover, uid) VALUES
            (1, N'Ein Buch', 12.50, 0x00FF10, 'A0EEBC99-9C0B-4EF8-BB6D-6BB9BD380A11'), (2, N'שלום', NULL, NULL, NULL)");

        $out = fopen('php://temp', 'w+');
        (new SqlExporter($src, ['structure' => true, 'data' => true]))->export(['books', 'authors'], $out);
        rewind($out);
        $script = (string) stream_get_contents($out);
        fclose($out);

        $dst = $this->driver($this->db . '_copy');
        $res = (new SqlImporter($dst, ['stop_on_error' => true]))->importFile($this->tempFile($script));
        $this->assertSame([], $res['errors'], $script);
        $this->assertFalse($res['aborted']);

        $rows = static function (SqlSrvDriver $d, string $sql): array {
            return $d->pdo()->query($sql)->fetchAll(\PDO::FETCH_NUM);
        };
        $q = 'SELECT a.id, a.name, CONVERT(varchar(10), a.born, 23), a.bio, b.title, b.price, CONVERT(varchar(10), b.cover, 2), CAST(b.uid AS char(36))
              FROM dbo.authors a JOIN dbo.books b ON b.author_id = a.id ORDER BY a.id';
        $this->assertSame($rows($src, $q), $rows($dst, $q));
        // identity values were kept and the identity continues after them
        $dst->pdo()->exec("INSERT INTO dbo.authors (name) VALUES (N'next')");
        $this->assertSame(3, (int) $dst->pdo()->query("SELECT id FROM dbo.authors WHERE name = N'next'")->fetchColumn());
    }

    public function testSqlScriptWithGoBatchesAndProcedures(): void
    {
        $d = $this->driver($this->db);
        $script = "CREATE TABLE t (id int PRIMARY KEY, v nvarchar(20));\nGO\n"
            . "CREATE PROCEDURE add_t @id int, @v nvarchar(20) AS\nBEGIN\n  INSERT INTO t VALUES (@id, @v);\n  SELECT 1;\nEND\nGO\n"
            . "EXEC add_t 1, N'ü';\nEXEC add_t 2, N'中';\nGO 1\n"
            . "INSERT INTO t VALUES (1, N'duplicate');\nINSERT INTO t VALUES (3, N'after error');\n";
        $res = (new SqlImporter($d, []))->importFile($this->tempFile($script));
        $this->assertCount(1, $res['errors'], json_encode($res['errors']));
        $this->assertSame([[1, 'ü'], [2, '中'], [3, 'after error']], $d->pdo()->query('SELECT id, v FROM t ORDER BY id')->fetchAll(\PDO::FETCH_NUM));
    }

    public function testSqlScriptWithTransactionIsAtomic(): void
    {
        $src = $this->driver($this->db);
        $src->pdo()->exec('CREATE TABLE t (id int IDENTITY PRIMARY KEY, v int); INSERT INTO t VALUES (1), (2)');
        $out = fopen('php://temp', 'w+');
        (new SqlExporter($src, ['structure' => true, 'data' => true, 'transaction' => true]))->export(['t'], $out);
        rewind($out);
        $script = (string) stream_get_contents($out);
        fclose($out);

        $import = function (string $sql): array {
            return (new SqlImporter($this->driver($this->db . '_copy'), ['stop_on_error' => true]))->importFile($this->tempFile($sql));
        };
        $this->assertCount(1, $import((string) preg_replace('/^COMMIT/m', "SELECT * FROM missing;\n$0", $script))['errors']);
        $dst = $this->driver($this->db . '_copy');
        $this->assertNull($dst->fetchValue("SELECT OBJECT_ID('t')"), 'rolled back');
        $this->assertSame([], $import($script . "\nDECLARE @n int = 5;\nINSERT INTO t (v) VALUES (@n);\n")['errors'], $script);
        $this->assertSame(8, (int) $dst->fetchValue('SELECT SUM(v) FROM t'));
    }

    public function testCsvImport(): void
    {
        $d = $this->driver($this->db);
        $d->select($this->db, 'dbo');
        $d->pdo()->exec('CREATE TABLE people (id int IDENTITY(1,1) PRIMARY KEY, name nvarchar(50) NOT NULL, age int NULL, joined date NULL)');
        $csv = "name,age,joined\n\"Müller, Anna\",42,2024-05-01\n王小明,\\N,\n\"Quote \"\"Q\"\"\",7,2023-12-31\n";
        $res = (new CsvImporter($d, ['header' => true, 'empty_as_null' => true]))->importFile($this->tempFile($csv), 'people');
        $this->assertSame([], $res['errors']);
        $this->assertSame(3, $res['rows']);
        $this->assertSame(
            [['Müller, Anna', 42, '2024-05-01'], ['王小明', null, null], ['Quote "Q"', 7, '2023-12-31']],
            $d->pdo()->query('SELECT name, age, CONVERT(varchar(10), joined, 23) FROM people ORDER BY id')->fetchAll(\PDO::FETCH_NUM),
        );
    }
}
