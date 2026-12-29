<?php

declare(strict_types=1);

namespace Ldb\Import;

/**
 * Unpacks a gzip, zip or bzip2 file once before anything of it is imported: PHP reads a cut off or damaged
 * archive like one that ends there, so half of a dump would count as a complete import.
 */
final class CompressedFile
{
    private const CHUNK = 8192;
    /** Small, as 512 bytes of bzip2 can already unpack to 10 MB. */
    private const BZIP2_CHUNK = 512;

    private string $path;
    private int $maxBytes;
    private int $unpacked = 0;

    /** @param int $maxBytes largest unpacked size, 0 = no limit */
    private function __construct(string $path, int $maxBytes)
    {
        $this->path = $path;
        $this->maxBytes = $maxBytes;
    }

    /** Does nothing for other files. @throws \RuntimeException when it is damaged or unpacks to more than $maxBytes */
    public static function verify(string $path, int $maxBytes): void
    {
        $file = new self($path, $maxBytes);
        $magic = (string) @file_get_contents($path, false, null, 0, 4);
        if (strncmp($magic, "\x1f\x8b", 2) === 0 && function_exists('inflate_init')) {
            $file->verifyGzip();
        } elseif ($magic === "PK\x03\x04" && class_exists('ZipArchive')) {
            $file->verifyZip();
        } elseif (strncmp($magic, 'BZh', 3) === 0 && function_exists('bzopen')) {
            $file->verifyBzip2();
        }
    }

    /** Index of the file to import: the first entry that is no folder and no metadata of macOS. */
    public static function zipEntry(\ZipArchive $zip): ?int
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($name !== '' && substr($name, -1) !== '/' && strncmp($name, '__MACOSX/', 9) !== 0) {
                return $i;
            }
        }
        return null;
    }

    /**
     * bzread() would stop after the first part of a file that pbzip2 wrote.
     * @return resource
     */
    public static function openBzip2(string $path)
    {
        $file = self::open($path);
        stream_set_chunk_size($file, self::BZIP2_CHUNK);
        if (@stream_filter_append($file, 'bzip2.decompress', STREAM_FILTER_READ, ['concatenated' => true]) === false) {
            fclose($file);
            throw new \RuntimeException('Cannot open bzip2 file');
        }
        return $file;
    }

    /** @return resource */
    private static function open(string $path)
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new \RuntimeException('Cannot open import file');
        }
        return $file;
    }

    private function count(string $data): void
    {
        $this->unpacked += strlen($data);
        if ($this->maxBytes > 0 && $this->unpacked > $this->maxBytes) {
            throw new \RuntimeException('The unpacked file is larger than import_max_unpacked allows (' . $this->maxBytes . ' bytes). Nothing was imported.');
        }
    }

    private static function damaged(): \RuntimeException
    {
        return new \RuntimeException('The compressed file is damaged or incomplete. Nothing was imported.');
    }

    /** One or more gzip members; as gzip does, anything else after them is ignored. */
    private function verifyGzip(): void
    {
        $file = self::open($this->path);
        try {
            $context = null;
            $rest = '';
            while (($chunk = $rest !== '' ? $rest : (string) fread($file, self::CHUNK)) !== '') {
                $rest = '';
                if ($context === null) {
                    if ($this->unpacked > 0 && strncmp($chunk, "\x1f\x8b", strlen($chunk) > 1 ? 2 : 1) !== 0) {
                        return;
                    }
                    $context = inflate_init(ZLIB_ENCODING_GZIP);
                }
                $before = inflate_get_read_len($context);
                $data = @inflate_add($context, $chunk);
                if ($data === false) {
                    throw self::damaged();
                }
                $this->count($data);
                if (inflate_get_status($context) === ZLIB_STREAM_END) {
                    $rest = (string) substr($chunk, inflate_get_read_len($context) - $before);
                    $context = null;
                }
            }
            if ($context !== null) {
                throw self::damaged();
            }
        } finally {
            fclose($file);
        }
    }

    private function verifyZip(): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($this->path) !== true) {
            throw self::damaged();
        }
        try {
            $index = self::zipEntry($zip);
            $entry = $index === null ? false : $zip->statIndex($index);
            $stream = $entry === false ? false : $zip->getStream((string) $entry['name']);
            if (!is_resource($stream)) {
                throw new \RuntimeException('The zip file contains no file that can be read');
            }
            $hash = hash_init('crc32b');
            while (is_string($data = @fread($stream, self::CHUNK)) && $data !== '') {
                $this->count($data);
                hash_update($hash, $data);
            }
            fclose($stream);
            if ($this->unpacked !== $entry['size'] || hexdec(hash_final($hash)) !== ($entry['crc'] & 0xFFFFFFFF)) {
                throw self::damaged();
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * PHP 7.4 does not report damaged data and no version a cut off file. So another part follows the file:
     * it only comes out at the end when everything before it could be unpacked.
     */
    private function verifyBzip2(): void
    {
        $file = self::open($this->path);
        $unpacked = fopen('php://memory', 'w+b');
        $end = random_bytes(16);
        $tail = '';
        set_error_handler(static fn(): bool => true); // damage is noticed below
        try {
            stream_filter_append($unpacked, 'bzip2.decompress', STREAM_FILTER_WRITE, ['concatenated' => true]);
            do {
                $chunk = (string) fread($file, self::BZIP2_CHUNK);
                fwrite($unpacked, $chunk === '' ? (string) bzcompress($end) : $chunk);
                rewind($unpacked);
                $data = (string) stream_get_contents($unpacked);
                ftruncate($unpacked, 0);
                rewind($unpacked);
                $this->count($chunk === '' ? (string) substr($data, 0, -strlen($end)) : $data);
                $tail = substr($tail . $data, -strlen($end));
            } while ($chunk !== '');
        } finally {
            restore_error_handler();
            fclose($file);
            fclose($unpacked);
        }
        if ($tail !== $end) {
            throw self::damaged();
        }
    }
}
