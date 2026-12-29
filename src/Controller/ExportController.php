<?php

declare(strict_types=1);

namespace Ldb\Controller;

use Ldb\Db\DriverInterface;
use Ldb\Export\ExporterFactory;
use Ldb\Export\ExporterInterface;
use Ldb\Http\ApiException;
use Ldb\Http\Response;
use Ldb\Sql\ReadOnlyGuard;
use Ldb\Sql\SqlSplitter;

final class ExportController extends AbstractController
{
    /** @return array{formats:array,compression:string[]} */
    public function formats(): array
    {
        return [
            'formats' => ExporterFactory::formats(),
            'compression' => $this->compressions(),
        ];
    }

    public function download(): Response
    {
        $db = $this->db();
        $database = $this->request->optString('db');
        $options = $this->request->arr('options');
        $compression = (string) ($options['compression'] ?? $this->request->param('compression', 'none'));
        if (!in_array($compression, $this->compressions(), true)) {
            throw ApiException::badRequest('Unsupported compression: ' . $compression);
        }
        unset($options['compression']);
        $options += ['database' => $database, 'schema' => $this->request->optString('schema')];

        $query = trim((string) ($options['query'] ?? ''));
        $isQuery = $query !== '';
        $filter = trim((string) ($options['where'] ?? ''));
        if ($isQuery || $filter !== '') {
            self::readOnly($db, $isQuery ? $query : 'SELECT * FROM t WHERE ' . $filter);
        }
        $tables = $this->stringList('tables', false);
        if ($tables === [] && $this->request->optString('table') !== null) {
            $tables = [$this->table()];
        }
        if ($tables === [] && !$isQuery) {
            if ($database === null) {
                throw ApiException::badRequest('Missing parameter: db');
            }
            foreach ($db->listTables() as $t) {
                $tables[] = (string) $t['name'];
            }
        }

        try {
            $exporter = ExporterFactory::create($this->request->string('format'), $db, $options);
        } catch (\InvalidArgumentException $e) {
            throw ApiException::badRequest($e->getMessage());
        }

        $isMulti = !in_array(strtolower(trim((string) ($options['multi'] ?? ''))), ['', '0', 'false', 'no', 'off'], true); // as AbstractExporter::flag()
        if (strtolower($this->request->string('format')) === 'csv' && !$isQuery && count($tables) > 1 && !$isMulti) {
            // Fail as a proper 400 here: once streaming started the exporter's exception becomes a broken 500 download.
            throw ApiException::badRequest('CSV export supports a single table (enable "multi" for several).');
        }

        $name = self::fileBase(
            $database ?? 'export',
            count($tables) === 1 ? $tables[0] : ($isQuery ? 'query' : null),
            $this->request->optString('stamp') ?? '',
        );
        $ext = $exporter->extension();
        $limit = $this->config->int('export_time_limit', 0);
        @set_time_limit($limit);
        $memory = $this->config->get('export_memory_limit');
        if (is_string($memory) && $memory !== '' || is_int($memory) && $memory !== 0) {
            @ini_set('memory_limit', (string) $memory);
        }

        switch ($compression) {
            case 'gzip':
                return Response::download(
                    static function ($out) use ($exporter, $tables): void {
                        self::exportGzip($exporter, $tables, $out);
                    },
                    "$name.$ext.gz",
                    'application/gzip',
                );
            case 'zip':
                return $this->zipDownload($exporter, $tables, "$name.$ext", "$name.zip");
            default:
                return Response::download(
                    static function ($out) use ($exporter, $tables): void {
                        self::runExport($exporter, $tables, $out);
                    },
                    "$name.$ext",
                    $exporter->mimeType(),
                );
        }
    }

    /**
     * Whether a query can be exported, asked before the download: once that runs, an error could only
     * end up in the file.
     * @return array{ok:true}
     */
    public function check(): array
    {
        $db = $this->db();
        $query = trim($this->request->string('query'));
        self::readOnly($db, $query);
        if (!empty($db->capabilities()['explain']) && preg_match('/^[\s(]*(SELECT|WITH)\b/i', $query) === 1) {
            try {
                $db->explain($query);
            } catch (\PDOException $e) {
                throw ApiException::dbError($e->getMessage(), $query, $e);
            }
        }
        return ['ok' => true];
    }

    /**
     * An export must never change data, whatever the connection may do: it asks nothing beforehand and
     * the file would not show it. The guard reads the SQL, the read-only session also stops functions
     * that write (SQL Server has no such session, but its functions cannot write).
     */
    private static function readOnly(DriverInterface $db, string $sql): void
    {
        $reason = (new ReadOnlyGuard($db::id()))->violation($sql);
        if ($reason !== null) {
            throw new ApiException('Only queries that read data can be exported: ' . $reason, 'read_only', 403);
        }
        if (count((new SqlSplitter($db::id(), ['wholeBatches' => false]))->split($sql)) !== 1) {
            throw ApiException::badRequest('Only a single statement can be exported');
        }
        $db->setReadOnly(true);
    }

    /** @return string[] */
    private function compressions(): array
    {
        $list = ['none'];
        if (function_exists('gzencode') || in_array('zlib.*', stream_get_filters(), true)) {
            $list[] = 'gzip';
        }
        if (class_exists('ZipArchive')) {
            $list[] = 'zip';
        }
        return $list;
    }

    /**
     * Run an export into $out. If it fails after output started (the download is already under way
     * and the file would just be cut off), log the error, append the format's failure marker to the
     * same stream (inside any compression filter) and end normally. If nothing was written yet the
     * exception propagates so the client gets a proper JSON error.
     *
     * @param string[] $tables
     * @param resource $out
     */
    public static function runExport(ExporterInterface $exporter, array $tables, $out): void
    {
        try {
            $exporter->export($tables, $out);
        } catch (\Throwable $e) {
            if (!$exporter->hasWritten()) {
                throw $e;
            }
            error_log('[ldb] download failed: ' . get_class($e) . ': ' . $e->getMessage());
            try {
                $exporter->writeFailure($out, $e->getMessage());
            } catch (\Throwable $ignored) {
                // the stream is gone as well: nothing more to do
            }
        }
    }

    /**
     * Stream through the zlib.deflate filter (window 31 = gzip framing) so the download starts
     * immediately with constant memory; falls back to gzencode of a temp copy.
     * @param string[] $tables
     * @param resource $out
     */
    private static function exportGzip(ExporterInterface $exporter, array $tables, $out): void
    {
        $filter = @stream_filter_append($out, 'zlib.deflate', STREAM_FILTER_WRITE, ['level' => 6, 'window' => 31]);
        if (is_resource($filter)) {
            try {
                self::runExport($exporter, $tables, $out);
            } catch (\Throwable $e) {
                ob_start(); // drop the empty archive the filter leaves behind: the error follows as JSON
                stream_filter_remove($filter);
                ob_end_clean();
                throw $e;
            }
            stream_filter_remove($filter); // flushes the gzip trailer
            return;
        }
        $tmp = fopen('php://temp/maxmemory:8388608', 'w+b');
        if ($tmp === false) {
            throw new \RuntimeException('Could not create a temporary stream');
        }
        try {
            self::runExport($exporter, $tables, $tmp);
        } catch (\Throwable $e) {
            fclose($tmp);
            throw $e;
        }
        rewind($tmp);
        fwrite($out, (string) gzencode((string) stream_get_contents($tmp), 6));
        fclose($tmp);
    }

    /** @param string[] $tables */
    private function zipDownload(ExporterInterface $exporter, array $tables, string $innerName, string $zipName): Response
    {
        $dir = sys_get_temp_dir();
        $plain = tempnam($dir, 'ldb_exp_');
        $zipPath = tempnam($dir, 'ldb_zip_');
        // Also runs when the visitor cancels the download, unlike the code after the output.
        register_shutdown_function(static function () use ($plain, $zipPath): void {
            foreach (array_filter([$plain, $zipPath]) as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        });
        if ($plain === false || $zipPath === false) {
            throw new ApiException('Could not create a temporary file', 'internal', 500);
        }
        try {
            $fh = fopen($plain, 'wb');
            if ($fh === false) {
                throw new ApiException('Could not write a temporary file', 'internal', 500);
            }
            try {
                $exporter->export($tables, $fh);
            } finally {
                fclose($fh);
            }
            $zip = new \ZipArchive();
            if ($zip->open($zipPath, \ZipArchive::OVERWRITE) !== true) {
                throw new ApiException('Could not create zip archive', 'internal', 500);
            }
            if (!$zip->addFile($plain, $innerName) || !$zip->close()) {
                throw new ApiException('Could not create zip archive', 'internal', 500);
            }
        } catch (\Throwable $e) {
            @unlink($plain);
            @unlink($zipPath);
            throw $e;
        }
        @unlink($plain);

        return Response::download(
            static function ($out) use ($zipPath): void {
                $in = fopen($zipPath, 'rb');
                if ($in !== false) {
                    stream_copy_to_stream($in, $out);
                    fclose($in);
                }
                @unlink($zipPath);
            },
            $zipName,
            'application/zip',
        )->withHeader('Content-Length', (string) filesize($zipPath));
    }

    /**
     * {db}[_{table}]_{Ymd_His}; Unicode kept, filesystem-hostile characters replaced.
     * @param string $stamp Ymd_His of the user's clock, which the server does not know
     */
    private static function fileBase(string $database, ?string $table, string $stamp): string
    {
        $parts = [$database];
        if ($table !== null) {
            $parts[] = $table;
        }
        $parts[] = preg_match('/^\d{8}_\d{6}$/D', $stamp) === 1 ? $stamp : date('Ymd_His');
        $name = (string) mb_convert_encoding(implode('_', $parts), 'UTF-8', 'UTF-8'); // a name can have any bytes
        $name = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', '_', $name);
        if (mb_strlen($name, 'UTF-8') > 150) {
            $name = mb_substr($name, 0, 150, 'UTF-8');
        }
        return $name;
    }
}
