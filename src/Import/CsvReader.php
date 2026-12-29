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

    private const DELIMITERS = [',', ';', "\t", '|'];
    private const SAMPLE_BYTES = 65536;
    private const SAMPLE_LINES = 20;

    /**
     * Only the first character of $delimiter, $enclosure and $escape counts; `\t` and `tab` are a tab,
     * `auto` detects the delimiter from the first lines.
     */
    public function __construct(string $path, string $encoding, string $delimiter, string $enclosure, string $escape)
    {
        if ($delimiter === '\\t' || strtolower($delimiter) === 'tab') {
            $delimiter = "\t";
        }
        $this->enclosure = $enclosure === '' ? '"' : $enclosure[0];
        $this->escape = $escape === '' ? '' : $escape[0];
        if (strtolower($delimiter) === 'auto') {
            $sample = self::open($path, $encoding);
            $delimiter = self::detectDelimiter((string) stream_get_contents($sample, self::SAMPLE_BYTES), $this->enclosure);
            fclose($sample);
        }
        $this->delimiter = $delimiter === '' ? ',' : $delimiter[0];
        $this->fh = self::open($path, $encoding);
    }

    /**
     * Reads the whole file once: PHP's conversion just ends at an invalid character, like at the end of the file.
     * @throws \RuntimeException when the file does not have this encoding
     */
    public static function verify(string $path, string $encoding): void
    {
        $file = self::open($path, $encoding);
        $isValid = true;
        set_error_handler(static function () use (&$isValid): bool {
            $isValid = false;
            return true;
        });
        $lines = 0;
        $rest = '';
        try {
            while ($isValid && !feof($file)) {
                $text = $rest . fread($file, self::SAMPLE_BYTES);
                $rest = !feof($file) && preg_match('/[\xC0-\xFF][\x80-\xBF]*$/D', $text, $m) === 1 ? $m[0] : ''; // maybe cut
                $text = substr($text, 0, strlen($text) - strlen($rest));
                $isValid = $isValid && mb_check_encoding($text, 'UTF-8');
                $lines += $isValid ? substr_count($text, "\n") : 0;
            }
        } finally {
            restore_error_handler();
            fclose($file);
        }
        if (!$isValid) {
            throw new \RuntimeException('The file is not valid ' . $encoding . ' (after line ' . $lines . '). Choose the encoding it was saved in. Nothing was imported.');
        }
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

    /** The one that splits most lines into as many fields as the first (as in views/_import-csv.js). */
    private static function detectDelimiter(string $text, string $enclosure): string
    {
        $quote = preg_quote($enclosure, '/');
        $unquoted = (string) preg_replace("/$quote(?:[^$quote]|$quote$quote)*+(?:$quote|\\z)/s", '', $text);
        $lines = array_slice((array) preg_split('/[\r\n]+/', $unquoted, -1, PREG_SPLIT_NO_EMPTY), 0, self::SAMPLE_LINES);
        $best = ',';
        $bestScore = 0;
        foreach (self::DELIMITERS as $delimiter) {
            $counts = array_map(static fn(string $line): int => substr_count($line, $delimiter), $lines);
            $expected = $counts[0] ?? 0;
            if ($expected === 0) {
                continue;
            }
            $score = count(array_keys($counts, $expected, true)) / count($counts) * 100 + $expected;
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $delimiter;
            }
        }
        return $best;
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
        $magic = (string) fread($plain, 4);
        fclose($plain);
        if ($magic === "PK\x03\x04" || strncmp($magic, 'BZh', 3) === 0) {
            throw new \RuntimeException('CSV files can only be compressed with gzip (.gz)');
        }
        $iconv = CsvImporter::iconvName($encoding);
        $uri = strncmp($magic, "\x1f\x8b", 2) === 0 ? 'compress.zlib://' . $path : $path;

        $fh = fopen($uri, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('Cannot open import file');
        }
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
                fclose($fh);
                throw new \RuntimeException('The iconv extension is required for encoding conversion');
            }
            $f = @stream_filter_append($fh, 'convert.iconv.' . $iconv . '/UTF-8', STREAM_FILTER_READ);
            if ($f === false) {
                fclose($fh);
                throw new \RuntimeException('Unsupported encoding: ' . $encoding);
            }
        }
        return $fh;
    }
}
