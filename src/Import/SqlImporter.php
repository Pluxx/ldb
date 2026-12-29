<?php

declare(strict_types=1);

namespace Ldb\Import;

use Ldb\Db\DriverInterface;
use Ldb\Http\ApiException;
use Ldb\Sql\SqlSplitter;

class SqlImporter
{
    /** @var DriverInterface */
    private $db;
    /** @var array */
    private $options;

    public function __construct(DriverInterface $db, array $options = [])
    {
        $this->db = $db;
        $this->options = $options;
    }

    /**
     * Counted as statements: the ones that ran without an error. Position: how many statements of the
     * file were reached, the failed one included; errors[].number counts the same way.
     * @return array{statements:int,skipped:int,position:int,aborted:bool,errors:array,time_ms:float}
     */
    public function importFile(string $path): array
    {
        @set_time_limit(0);
        $start = microtime(true);
        $stopOnError = !empty($this->options['stop_on_error']);
        $skip = max(0, (int) ($this->options['skip_statements'] ?? 0));
        $maxErrors = max(1, (int) ($this->options['max_errors'] ?? 50));
        $id = $this->db::id();

        $handle = $this->open($path);
        // Import semantics: leading comments stay with their statement; "GO" separators only for SQL Server.
        $splitter = new SqlSplitter($id, [
            'keepLeadingComments' => true,
            'stripBom' => true,
            'go' => $id === 'sqlsrv',
            'wholeBatches' => false, // keep splitting at ";" inside GO batches (bounded memory, per-statement errors)
        ]);

        $pdo = $this->db->pdo();
        $position = 0;
        $executed = 0;
        $skipped = 0;
        $errors = [];
        $aborted = false;
        try {
            foreach ($splitter->splitReader($handle['read']) as $sql) {
                $position++;
                if ($skipped < $skip) {
                    $skipped++;
                    continue;
                }
                try {
                    $this->run($pdo, $sql);
                    $executed++;
                } catch (\Throwable $e) {
                    $errors[] = ['number' => $position, 'statement' => $this->preview($sql), 'message' => $e->getMessage()];
                    if ($stopOnError || count($errors) >= $maxErrors) {
                        $aborted = true;
                        break;
                    }
                }
            }
        } catch (ApiException $e) { // from the splitter
            $errors[] = ['statement' => 'GO', 'message' => $e->getMessage()];
            $aborted = true;
        } finally {
            call_user_func($handle['close']);
        }

        return [
            'statements' => $executed,
            'skipped' => $skipped,
            'position' => $position,
            'aborted' => $aborted,
            'errors' => $errors,
            'time_ms' => round((microtime(true) - $start) * 1000, 2),
        ];
    }

    private function preview(string $sql): string
    {
        if (!mb_check_encoding($sql, 'UTF-8')) {
            $sql = (string) mb_convert_encoding($sql, 'UTF-8', 'UTF-8');
        }
        return mb_substr($sql, 0, 300, 'UTF-8');
    }

    private function run(\PDO $pdo, string $sql): void
    {
        if ($this->returnsRows($sql)) {
            $st = $pdo->query($sql);
            if ($st === false) {
                $ei = $pdo->errorInfo();
                throw new \RuntimeException((string) ($ei[2] ?? 'Statement failed'));
            }
            try {
                do {
                    // drain
                } while ($st->nextRowset());
            } catch (\PDOException $e) {
                if (($e->errorInfo[0] ?? null) !== 'IM001') { // else: a driver without multiple rowsets
                    throw $e;
                }
            }
            $st->closeCursor();
            return;
        }
        if ($pdo->exec($sql) === false) {
            $ei = $pdo->errorInfo();
            if (($ei[2] ?? null) !== null) { // pdo_dblib returns false for successful DDL as well
                throw new \RuntimeException((string) $ei[2]);
            }
        }
    }

    private function returnsRows(string $sql): bool
    {
        if (!preg_match('/^(?:\s+|--[^\n]*(?:\n|$)|#[^\n]*(?:\n|$)|\/\*(?!\!).*?\*\/)*([A-Za-z]+)/s', $sql, $m)) {
            return false;
        }
        return in_array(strtolower($m[1]), ['select', 'show', 'describe', 'desc', 'explain', 'with', 'pragma', 'call', 'values', 'table', 'exec', 'execute'], true);
    }

    /**
     * Chunk reader for a plain, gzip, zip or bzip2 file (told apart by its magic bytes).
     * @return array{read:callable,close:callable}
     */
    private function open(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('Import file not readable: ' . $path);
        }
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('Cannot open import file');
        }
        $magic = (string) fread($fh, 4);
        fclose($fh);

        if (strncmp($magic, "\x1f\x8b", 2) === 0) {
            return $this->openGzip($path);
        }
        if (strncmp($magic, "PK\x03\x04", 4) === 0) {
            return $this->openZip($path);
        }
        if (strncmp($magic, 'BZh', 3) === 0) {
            return $this->openBzip2($path);
        }
        return $this->readStream($path);
    }

    /** @return array{read:callable,close:callable} */
    private function readStream(string $path): array
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('Cannot open import file');
        }
        return [
            'read' => static function (int $n) use ($fh) {
                return feof($fh) ? '' : fread($fh, $n);
            },
            'close' => static function () use ($fh) {
                fclose($fh);
            },
        ];
    }

    /** @return array{read:callable,close:callable} */
    private function openGzip(string $path): array
    {
        if (!function_exists('gzopen')) {
            throw new \RuntimeException('zlib extension is required for .gz files');
        }
        $gz = gzopen($path, 'rb');
        if ($gz === false) {
            throw new \RuntimeException('Cannot open gzip file');
        }
        return [
            'read' => static function (int $n) use ($gz) {
                return gzeof($gz) ? '' : gzread($gz, $n);
            },
            'close' => static function () use ($gz) {
                gzclose($gz);
            },
        ];
    }

    /** First file in the archive. @return array{read:callable,close:callable} */
    private function openZip(string $path): array
    {
        if (!class_exists('ZipArchive')) {
            throw new \RuntimeException('ZipArchive (ext-zip) is required for .zip files');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('Cannot open zip file');
        }
        $entry = CompressedFile::zipEntry($zip);
        $stream = $entry === null ? false : $zip->getStream((string) $zip->getNameIndex($entry));
        if (!is_resource($stream)) {
            $zip->close();
            throw new \RuntimeException('The zip file contains no file that can be read');
        }
        return [
            'read' => static function (int $n) use ($stream) {
                return feof($stream) ? '' : fread($stream, $n);
            },
            'close' => static function () use ($stream, $zip) {
                fclose($stream);
                $zip->close();
            },
        ];
    }

    /** @return array{read:callable,close:callable} */
    private function openBzip2(string $path): array
    {
        if (!function_exists('bzopen')) {
            throw new \RuntimeException('bz2 extension is required for .bz2 files');
        }
        $bz = CompressedFile::openBzip2($path);
        return [
            'read' => static function (int $n) use ($bz) {
                $data = '';
                while ($data === '' && !feof($bz)) { // the filter may need more input before it has output
                    $data = (string) fread($bz, $n);
                }
                return $data;
            },
            'close' => static function () use ($bz) {
                fclose($bz);
            },
        ];
    }
}
