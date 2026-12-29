<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit\Import;

use Ldb\Import\CompressedFile;
use Ldb\Import\SqlImporter;
use Ldb\Tests\Unit\Support\FakeSqliteDriver;
use PHPUnit\Framework\TestCase;

final class CompressedFileTest extends TestCase
{
    private const SQL = "CREATE TABLE t (id INTEGER);\nINSERT INTO t VALUES (1);\n";
    private const MORE = "INSERT INTO t VALUES (2);\n";

    private string $file;

    protected function setUp(): void
    {
        foreach (['zip', 'bz2', 'zlib', 'pdo_sqlite'] as $extension) {
            if (!extension_loaded($extension)) {
                $this->markTestSkipped($extension . ' missing');
            }
        }
        $this->file = (string) tempnam(sys_get_temp_dir(), 'ldb');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    /** @param array<string,string> $entries */
    private static function zip(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ldb');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            substr($name, -1) === '/' ? $zip->addEmptyDir($name) : $zip->addFromString($name, $content);
        }
        $zip->close();
        $data = (string) file_get_contents($path);
        unlink($path);
        return $data;
    }

    /** Hardly compressible, so that a cut leaves a part that can be read. */
    private static function long(): string
    {
        $sql = '';
        for ($i = 0; $i < 3000; $i++) {
            $sql .= '-- ' . sha1((string) $i) . "\n";
        }
        return $sql;
    }

    /** @return array<string,array{0:string}> */
    public function complete(): array
    {
        return [
            'gzip' => [(string) gzencode(self::SQL . self::MORE)],
            'gzip in parts (bgzip)' => [gzencode(self::SQL) . gzencode(self::MORE)],
            'gzip with zeros after it' => [gzencode(self::SQL . self::MORE) . str_repeat("\0", 600)],
            'bzip2' => [(string) bzcompress(self::SQL . self::MORE)],
            'bzip2 in parts (pbzip2)' => [bzcompress(self::SQL) . bzcompress(self::MORE)],
            'zip with a folder' => [self::zip(['dump/' => '', '__MACOSX/x' => 'x', 'dump/a.sql' => self::SQL . self::MORE])],
        ];
    }

    /** @dataProvider complete */
    public function testCompleteFilesAreImportedCompletely(string $data): void
    {
        file_put_contents($this->file, $data);
        CompressedFile::verify($this->file, 1000);
        $db = new FakeSqliteDriver();
        $result = (new SqlImporter($db, []))->importFile($this->file);
        $this->assertSame([3, []], [$result['statements'], $result['errors']]);
    }

    /** @return array<string,array{0:string}> */
    public function damaged(): array
    {
        $long = self::long();
        $gzip = (string) gzencode($long);
        $bzip2 = (string) bzcompress($long);
        $zip = self::zip(['a.sql' => $long]);
        $flip = static fn(string $data, int $at): string => substr_replace($data, chr(ord($data[$at]) ^ 0x55), $at, 1);
        return [
            'gzip cut' => [substr($gzip, 0, 30000)],
            'gzip without its checksum' => [substr($gzip, 0, -4)],
            'gzip with a wrong checksum' => [$flip($gzip, strlen($gzip) - 6)],
            'gzip with a cut second part' => [$gzip . substr($gzip, 0, 30000)],
            'bzip2 cut' => [substr($bzip2, 0, 30000)],
            'bzip2 with a wrong byte' => [$flip($bzip2, 20000)],
            'bzip2 with a cut second part' => [$bzip2 . substr($bzip2, 0, 30000)],
            'zip with a wrong byte' => [$flip($zip, 20000)],
            'zip cut' => [substr($zip, 0, 30000)],
        ];
    }

    /** @dataProvider damaged */
    public function testDamagedFilesAreRefused(string $data): void
    {
        file_put_contents($this->file, $data);
        $this->expectExceptionMessage('damaged or incomplete');
        CompressedFile::verify($this->file, 0);
    }

    /** @return array<string,array{0:string}> */
    public function bombs(): array
    {
        $zeros = str_repeat('0', 3000000);
        return ['gzip' => [(string) gzencode($zeros)], 'bzip2' => [(string) bzcompress($zeros)], 'zip' => [self::zip(['a.sql' => $zeros])]];
    }

    /** @dataProvider bombs */
    public function testLimitOfTheUnpackedSize(string $data): void
    {
        file_put_contents($this->file, $data);
        CompressedFile::verify($this->file, 3000000);
        $this->expectExceptionMessage('import_max_unpacked');
        CompressedFile::verify($this->file, 2999999);
    }

    public function testOtherFilesAreLeftAlone(): void
    {
        file_put_contents($this->file, self::SQL);
        CompressedFile::verify($this->file, 1);
        $this->addToAssertionCount(1);
    }
}
