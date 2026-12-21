<?php

declare(strict_types=1);

namespace Ldb\Import;

/**
 * Reads the records of a CSV file (optionally gzipped, any encoding of CsvImporter::encodings())
 * as UTF-8 and counts them.
 */
final class CsvReader
{
    /** @var resource */
    private $fh;
    private string $delimiter;
    private string $enclosure;
    private string $escape;
    private int $line = 0;

    /** Only the first character of $delimiter, $enclosure and $escape counts; `\t` and `tab` are a tab. */
    public function __construct(string $path, string $encoding, string $delimiter, string $enclosure, string $escape)
    {
        if ($delimiter === '\\t' || strtolower($delimiter) === 'tab') {
            $delimiter = "\t";
        }
        $this->delimiter = $delimiter === '' ? ',' : $delimiter[0];
        $this->enclosure = $enclosure === '' ? '"' : $enclosure[0];
        $this->escape = $escape === '' ? '' : $escape[0];
        $this->fh = self::open($path, $encoding);
    }

    /** @return array|false fields of the next record; [null] for a blank line, false at the end */
    public function read()
    {
        $record = fgetcsv($this->fh, 0, $this->delimiter, $this->enclosure, $this->escape);
        if ($record !== false) {
            $this->line++;
        }
        return $record;
    }

    /** Number of records read so far. */
    public function line(): int
    {
        return $this->line;
    }

    public function close(): void
    {
        fclose($this->fh);
    }

    /**
     * The file as an UTF-8 stream: gunzipped, byte order mark skipped, converted from $encoding.
     * @return resource
     */
    private static function open(string $path, string $encoding)
    {
        $plain = fopen($path, 'rb');
        if ($plain === false) {
            throw new \RuntimeException('Cannot open import file');
        }
        $magic = (string) fread($plain, 2);
        fclose($plain);
        $uri = strncmp($magic, "\x1f\x8b", 2) === 0 ? 'compress.zlib://' . $path : $path;

        $fh = fopen($uri, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('Cannot open import file');
        }
        $iconv = CsvImporter::iconvName($encoding);
        $isUtf16 = stripos($iconv, 'UTF-16') === 0;

        $head = (string) fread($fh, 3);
        $skip = 0;
        if ($isUtf16) {
            $b2 = substr($head, 0, 2);
            if ($b2 === "\xFF\xFE") {
                $skip = 2;
                if ($iconv === 'UTF-16') {
                    $iconv = 'UTF-16LE';
                }
            } elseif ($b2 === "\xFE\xFF") {
                $skip = 2;
                if ($iconv === 'UTF-16') {
                    $iconv = 'UTF-16BE';
                }
            } elseif ($iconv === 'UTF-16') {
                $iconv = 'UTF-16LE';
            }
        } elseif ($head === "\xEF\xBB\xBF") {
            $skip = 3;
        }
        fseek($fh, $skip, SEEK_SET);
        if ($fh && ftell($fh) !== $skip) {
            // non-seekable edge case: re-open and discard
            fclose($fh);
            $fh = fopen($uri, 'rb');
            if ($skip > 0) {
                fread($fh, $skip);
            }
        }

        if (strcasecmp($iconv, 'UTF-8') !== 0 && strcasecmp($iconv, 'UTF8') !== 0) {
            if (!function_exists('iconv')) {
                throw new \RuntimeException('The iconv extension is required for encoding conversion');
            }
            $f = @stream_filter_append($fh, 'convert.iconv.' . $iconv . '/UTF-8', STREAM_FILTER_READ);
            if ($f === false) {
                throw new \RuntimeException('Unsupported encoding: ' . $encoding);
            }
        }
        return $fh;
    }
}
