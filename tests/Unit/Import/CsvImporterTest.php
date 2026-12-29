<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit\Import;

use Ldb\Export\CsvExporter;
use Ldb\Import\CsvImporter;
use Ldb\Tests\Unit\Support\FakeSqliteDriver;
use PHPUnit\Framework\TestCase;

final class CsvImporterTest extends TestCase
{
    /** @var FakeSqliteDriver */
    private $db;

    protected function setUp(): void
    {
        $this->db = new FakeSqliteDriver();
        $this->db->pdo()->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT, note TEXT)');
    }

    private function imp(string $content, array $opts = []): array
    {
        $f = tempnam(sys_get_temp_dir(), 'oph');
        file_put_contents($f, $content);
        try {
            return (new CsvImporter($this->db, $opts))->importFile($f, 't');
        } finally {
            unlink($f);
        }
    }

    private function names(): array
    {
        return $this->db->pdo()->query('SELECT name FROM t ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testHeaderQuotesNullAndBom(): void
    {
        $r = $this->imp("\xEF\xBB\xBFid,name,note\n1,\"a,\"\"b\"\"\",\"line1\nline2\"\n2,x,\\N\n");
        $this->assertSame(2, $r['rows']);
        $this->assertSame([], $r['errors']);
        $this->assertSame('a,"b"', $this->names()[0]);
        $this->assertNull($this->db->pdo()->query('SELECT note FROM t WHERE id=2')->fetchColumn());
        $this->assertSame("line1\nline2", $this->db->pdo()->query('SELECT note FROM t WHERE id=1')->fetchColumn());
    }

    public function testUnknownHeaderColumnThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('bogus');
        $this->imp("id,bogus\n1,2\n");
    }

    public function testNoHeaderSkipRowsAndSemicolon(): void
    {
        $r = $this->imp("junk\n1;a;n\n2;b;m\n", ['header' => false, 'skip_rows' => 1, 'delimiter' => ';']);
        $this->assertSame(2, $r['rows']);
        $this->assertSame(['a', 'b'], $this->names());
    }

    public function testExplicitColumnsMappingWithIgnoredColumn(): void
    {
        $r = $this->imp("a,b,c\nIGNORED,5,five\n", ['columns' => ['', 'id', 'name']]);
        $this->assertSame(1, $r['rows']);
        $this->assertSame(['five'], $this->names());
    }

    public function testErrorsAreReportedPerLine(): void
    {
        $r = $this->imp("id,name\n1,a\n1,dup\n2,b\n3\n", ['batch_size' => 10]);
        $this->assertSame(2, $r['rows']);
        $this->assertCount(2, $r['errors']);
        $this->assertSame(3, $r['errors'][0]['line']);
        $this->assertSame(5, $r['errors'][1]['line']);
        $this->assertSame(['a', 'b'], $this->names());
    }

    public function testTruncateFirstAndBatches(): void
    {
        $this->db->pdo()->exec("INSERT INTO t VALUES (99,'old',NULL)");
        $csv = "id,name\n";
        for ($i = 1; $i <= 25; $i++) {
            $csv .= "$i,n$i\n";
        }
        $r = $this->imp($csv, ['truncate_first' => true, 'batch_size' => 7]);
        $this->assertSame(25, $r['rows']);
        $this->assertSame('deleted', $r['old_rows']);
        $this->assertSame(25, (int) $this->db->pdo()->query('SELECT COUNT(*) FROM t')->fetchColumn());
    }

    /** @dataProvider failingReplacements */
    public function testFailedReplacementKeepsTheOldRows(string $csv, int $expectedErrors): void
    {
        $this->db->pdo()->exec("INSERT INTO t VALUES (99,'old',NULL)");
        $r = $this->imp($csv, ['truncate_first' => true, 'batch_size' => 2]);
        $this->assertSame([0, 'kept', $expectedErrors], [$r['rows'], $r['old_rows'], count($r['errors'])]);
        $this->assertSame(['old'], $this->names());
    }

    /** @return array<string,array{0:string,1:int}> */
    public function failingReplacements(): array
    {
        return ['some rows fail' => ["id,name\n1,a\n1,b\n2,c\nx,d\n3,e\n", 2], 'no rows' => ["id,name\n", 0]];
    }

    /** @dataProvider delimiters */
    public function testDetectsTheDelimiter(string $delimiter): void
    {
        $csv = str_replace('|', $delimiter, "id|name|note\n1|\"a,b;c,\nd,e\"|x\n2|\"q\"\"|\t\"|y,z\n");
        $r = $this->imp((string) gzencode($csv), ['delimiter' => 'auto']);
        $this->assertSame([2, []], [$r['rows'], $r['errors']]);
        $this->assertSame("a,b;c,\nd,e", $this->names()[0]);
    }

    /** @return array<int,array{0:string}> */
    public function delimiters(): array
    {
        return [[';'], ["\t"], ['|']];
    }

    public function testZippedCsvIsRefused(): void
    {
        $this->expectExceptionMessage('gzip');
        $this->imp("PK\x03\x04\x14\0\0\0");
    }

    /** @return array<string,array{0:string,1:string}> */
    public function wrongEncodings(): array
    {
        return [
            'Latin 1 as UTF-8' => ["id,name\n1,M\xfcller\n", 'UTF-8'],
            'Shift_JIS with an invalid byte' => ["id,name\n1,a\n2,b\x81\n3,c\n", 'SJIS-win'],
            'half a UTF-16 character' => [mb_convert_encoding("id,name\n1,a\n", 'UTF-16LE', 'UTF-8') . 'A', 'UTF-16LE'],
            'cut UTF-8 character' => ["id,name\n1,\xe6\x97", 'UTF-8'],
        ];
    }

    /**
     * Each would lose characters or all following rows without an error.
     * @dataProvider wrongEncodings
     */
    public function testWrongEncodingChangesNothing(string $csv, string $encoding): void
    {
        $this->db->pdo()->exec("INSERT INTO t VALUES (99,'old',NULL)");
        try {
            $this->imp($csv, ['encoding' => $encoding, 'truncate_first' => true]);
            $this->fail('accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not valid ' . $encoding, $e->getMessage());
        }
        $this->assertSame(['old'], $this->names());
    }

    public function testCharactersOnTheEdgeOfAChunk(): void
    {
        $csv = "id,name\n";
        for ($i = 1; $i <= 9000; $i++) {
            $csv .= $i . ",日本語😀\n";
        }
        foreach (['', 'x', 'xx', 'xxx'] as $shift) {
            $this->db->pdo()->exec('DELETE FROM t');
            $this->assertSame([9000, []], array_values(array_intersect_key($this->imp($shift . "\n" . $csv, ['skip_rows' => 1]), ['rows' => 1, 'errors' => 1])));
        }
    }

    public function testUnknownEncodingIsRefused(): void
    {
        $this->expectExceptionMessage('Unsupported encoding');
        $this->imp("id\n1\n", ['encoding' => 'UTF-8/../x']);
    }

    public function testShiftJis(): void
    {
        $utf = "id,name\n1,日本語のテスト\n2,表計算\n";
        $r = $this->imp(mb_convert_encoding($utf, 'SJIS-win', 'UTF-8'), ['encoding' => 'SJIS-win']);
        $this->assertSame(2, $r['rows']);
        $this->assertSame(['日本語のテスト', '表計算'], $this->names());
    }

    public function testCp1251(): void
    {
        $utf = "id,name\n1,Привет мир\n2,Москва\n";
        $r = $this->imp(mb_convert_encoding($utf, 'Windows-1251', 'UTF-8'), ['encoding' => 'Windows-1251']);
        $this->assertSame(2, $r['rows']);
        $this->assertSame(['Привет мир', 'Москва'], $this->names());
    }

    public function testUtf16WithBom(): void
    {
        $utf = "id,name\n1,한국어\n2,中文\n";
        $r = $this->imp("\xFF\xFE" . mb_convert_encoding($utf, 'UTF-16LE', 'UTF-8'), ['encoding' => 'UTF-16']);
        $this->assertSame(2, $r['rows']);
        $this->assertSame(['한국어', '中文'], $this->names());
    }

    public function testEncodingListHasIds(): void
    {
        $ids = array_column(CsvImporter::encodings(), 'id');
        foreach (['UTF-8', 'UTF-16LE', 'SJIS-win', 'eucJP-win', 'GB18030', 'BIG-5', 'UHC', 'Windows-1258', 'Windows-1251', 'KOI8-R', 'ISO-8859-15'] as $id) {
            $this->assertContains($id, $ids);
        }
    }

    public function testExportedCellsComeBackUnchanged(): void
    {
        $values = ['', "'", "'x", '-abc', "'-abc", "''=1", '-5', "'-5", '=1+1', "\tx", "\r", 'base64:AA==', "a,\"b\"\n"];
        $pdo = $this->db->pdo();
        $pdo->exec('CREATE TABLE source (name TEXT)');
        foreach ($values as $value) {
            $pdo->prepare('INSERT INTO source VALUES (?)')->execute([$value]);
        }
        $out = fopen('php://memory', 'w+');
        (new CsvExporter($this->db, []))->export(['source'], $out);
        rewind($out);
        $csv = (string) stream_get_contents($out);

        $this->assertSame([], $this->imp($csv)['errors']);
        $this->assertSame($values, $this->names());
        $this->assertStringContainsString("\n'=1+1\n", $csv, 'still protected against formulas');
        $this->imp("id,name\n99,'-abc\n", ['excel_safe' => false]);
        $this->assertSame("'-abc", $pdo->query('SELECT name FROM t WHERE id = 99')->fetchColumn());
    }
}
