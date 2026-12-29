<?php

declare(strict_types=1);

namespace Ldb\Import;

use Ldb\Db\ColumnKind;
use Ldb\Db\DriverInterface;
use Ldb\Export\CsvExporter;

class CsvImporter
{
    /** @var DriverInterface */
    private $db;
    /** @var array */
    private $options;

    /** id => [label, iconv name] */
    private static $encodings = [
        'UTF-8' => ['Unicode (UTF-8)', 'UTF-8'],
        'UTF-16' => ['Unicode (UTF-16, BOM detected)', 'UTF-16'],
        'UTF-16LE' => ['Unicode (UTF-16LE)', 'UTF-16LE'],
        'UTF-16BE' => ['Unicode (UTF-16BE)', 'UTF-16BE'],
        'SJIS-win' => ['Japanese (Shift_JIS / CP932)', 'CP932'],
        'eucJP-win' => ['Japanese (EUC-JP)', 'EUC-JP'],
        'GB18030' => ['Chinese Simplified (GB18030)', 'GB18030'],
        'BIG-5' => ['Chinese Traditional (Big5)', 'BIG5'],
        'EUC-KR' => ['Korean (EUC-KR)', 'EUC-KR'],
        'UHC' => ['Korean (CP949 / UHC)', 'CP949'],
        'Windows-1258' => ['Vietnamese (Windows-1258)', 'CP1258'],
        'Windows-1251' => ['Cyrillic (Windows-1251)', 'CP1251'],
        'KOI8-R' => ['Cyrillic (KOI8-R)', 'KOI8-R'],
        'KOI8-U' => ['Cyrillic, Ukrainian (KOI8-U)', 'KOI8-U'],
        'Windows-1256' => ['Arabic (Windows-1256)', 'CP1256'],
        'Windows-1250' => ['Central European (Windows-1250)', 'CP1250'],
        'Windows-1252' => ['Western European (Windows-1252)', 'CP1252'],
        'Windows-1253' => ['Greek (Windows-1253)', 'CP1253'],
        'Windows-1254' => ['Turkish (Windows-1254)', 'CP1254'],
        'Windows-1255' => ['Hebrew (Windows-1255)', 'CP1255'],
        'Windows-1257' => ['Baltic (Windows-1257)', 'CP1257'],
        'ISO-8859-1' => ['ISO-8859-1 Latin 1', 'ISO-8859-1'],
        'ISO-8859-2' => ['ISO-8859-2 Latin 2', 'ISO-8859-2'],
        'ISO-8859-3' => ['ISO-8859-3 Latin 3', 'ISO-8859-3'],
        'ISO-8859-4' => ['ISO-8859-4 Latin 4', 'ISO-8859-4'],
        'ISO-8859-5' => ['ISO-8859-5 Cyrillic', 'ISO-8859-5'],
        'ISO-8859-6' => ['ISO-8859-6 Arabic', 'ISO-8859-6'],
        'ISO-8859-7' => ['ISO-8859-7 Greek', 'ISO-8859-7'],
        'ISO-8859-8' => ['ISO-8859-8 Hebrew', 'ISO-8859-8'],
        'ISO-8859-9' => ['ISO-8859-9 Latin 5 (Turkish)', 'ISO-8859-9'],
        'ISO-8859-10' => ['ISO-8859-10 Latin 6', 'ISO-8859-10'],
        'ISO-8859-11' => ['ISO-8859-11 Thai', 'ISO-8859-11'],
        'ISO-8859-13' => ['ISO-8859-13 Latin 7 (Baltic)', 'ISO-8859-13'],
        'ISO-8859-14' => ['ISO-8859-14 Latin 8', 'ISO-8859-14'],
        'ISO-8859-15' => ['ISO-8859-15 Latin 9', 'ISO-8859-15'],
    ];

    public function __construct(DriverInterface $db, array $options = [])
    {
        $this->db = $db;
        $this->options = $options;
    }

    /** @return array list of {id,label} for the UI */
    public static function encodings(): array
    {
        $out = [];
        foreach (self::$encodings as $id => $e) {
            $out[] = ['id' => $id, 'label' => $e[0]];
        }
        return $out;
    }

    /**
     * iconv charset name for an encoding id (case-insensitive, aliases accepted).
     * @throws \RuntimeException for others: the name becomes part of a stream filter
     */
    public static function iconvName(string $enc): string
    {
        $e = trim($enc);
        foreach (self::$encodings as $id => $v) {
            if (strcasecmp($id, $e) === 0 || strcasecmp($v[1], $e) === 0) {
                return $v[1];
            }
        }
        $alias = [
            'shift_jis' => 'CP932', 'sjis' => 'CP932', 'cp932' => 'CP932', 'shift-jis' => 'CP932',
            'euc-jp' => 'EUC-JP', 'big5' => 'BIG5', 'cp949' => 'CP949', 'utf8' => 'UTF-8',
            'cp1251' => 'CP1251', 'cp1258' => 'CP1258',
        ];
        $name = $alias[strtolower($e)] ?? null;
        if ($name === null) {
            throw new \RuntimeException('Unsupported encoding: ' . $enc);
        }
        return $name;
    }

    private function opt(string $k, $default)
    {
        return array_key_exists($k, $this->options) && $this->options[$k] !== null ? $this->options[$k] : $default;
    }

    private function bool(string $k, bool $default): bool
    {
        $v = $this->opt($k, $default);
        if (is_string($v)) {
            return !in_array(strtolower(trim($v)), ['', '0', 'false', 'no', 'off'], true);
        }
        return (bool) $v;
    }

    /**
     * With `truncate_first` the file replaces the rows of the table, all or nothing: old_rows tells
     * whether they are "deleted" or, after any error, "kept".
     * @return array{rows:int,errors:array,aborted:bool,time_ms:float,old_rows?:string}
     */
    public function importFile(string $path, string $table): array
    {
        @set_time_limit(0);
        $start = microtime(true);
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('Import file not readable');
        }

        $header = $this->bool('header', true);
        $skipRows = max(0, (int) $this->opt('skip_rows', 0));
        $batchSize = max(1, (int) ($this->options['batch_size'] ?? $this->options['batch'] ?? 500));
        $maxErrors = max(1, (int) $this->opt('max_errors', 50));
        $tableCols = $this->tableColumns($table);

        CsvReader::verify($path, (string) $this->opt('encoding', 'UTF-8'));
        $csv = new CsvReader(
            $path,
            (string) $this->opt('encoding', 'UTF-8'),
            (string) $this->opt('delimiter', ','),
            (string) $this->opt('enclosure', '"'),
            (string) $this->opt('escape', ''),
        );
        try {
            for ($i = 0; $i < $skipRows; $i++) {
                if ($csv->read() === false) {
                    break;
                }
            }
            $mapping = $this->columnMapping($csv, $header, $tableCols);
            if ($mapping === null) {
                return $this->result(0, [], false, $start);
            }
            // values of generated columns are ignored: the server computes them again
            $mapped = array_filter($mapping, fn(?array $c): bool => $c !== null && ColumnKind::isWritable($this->db::id(), $c));
            if (!$mapped) {
                throw new \RuntimeException('No CSV column maps to a table column');
            }

            $inserter = new BatchInserter($this->db, $table, array_values($mapped), $batchSize, $maxErrors);
            $isBinary = array_map(fn(array $c): bool => ColumnKind::of($this->db::id(), $c) === ColumnKind::BINARY, $mapped);
            $insert = function (?callable $restart = null) use ($csv, $inserter, $mapping, $isBinary): void {
                $inserter->start($restart);
                try {
                    $this->insertRecords($csv, $inserter, count($mapping), $isBinary);
                } finally {
                    $inserter->finish();
                }
            };
            if (!$this->bool('truncate_first', false)) {
                $insert();
                return $this->result($inserter->rows(), $inserter->errors(), $inserter->aborted(), $start);
            }
            $oldRows = $this->replaceRows($table, $insert, static fn(): bool => $inserter->rows() > 0 && $inserter->errors() === []);
            $rows = $oldRows === TableReplacement::KEPT ? 0 : $inserter->rows();
            return $this->result($rows, $inserter->errors(), $inserter->aborted(), $start) + ['old_rows' => $oldRows];
        } finally {
            $csv->close();
        }
    }

    /** @return string TableReplacement::KEPT or DELETED */
    private function replaceRows(string $table, callable $insert, callable $isComplete): string
    {
        $replacement = new TableReplacement($this->db, $table);
        $replacement->start();
        try {
            $insert($this->db::id() === 'sqlsrv' ? [$replacement, 'emptyAgain'] : null);
            return $replacement->finish($isComplete());
        } catch (\Throwable $e) {
            $replacement->undo();
            throw $e;
        }
    }

    /** @return array<string,array> lower-case name => TableInfo column */
    private function tableColumns(string $table): array
    {
        $cols = [];
        foreach (($this->db->tableInfo($table)['columns'] ?? []) as $c) {
            $cols[strtolower((string) $c['name'])] = $c;
        }
        if (!$cols) {
            throw new \RuntimeException('Table has no columns: ' . $table);
        }
        return $cols;
    }

    /**
     * Table column of every CSV field, null = ignore the field: from the `columns` option, else
     * the header line, else the table's column order. Reads the header line if there is one.
     * @param array<string,array> $tableCols
     * @return array<int,?array>|null null when the file ends before the header
     */
    private function columnMapping(CsvReader $csv, bool $header, array $tableCols): ?array
    {
        $first = $header ? $csv->read() : null;
        $explicit = $this->opt('columns', null);
        if (is_array($explicit) && $explicit) {
            return array_map(fn($name) => $this->resolveColumn($name, $tableCols), array_values($explicit));
        }
        if (!$header) {
            return array_values($tableCols);
        }
        if ($first === false) {
            return null;
        }
        $mapping = [];
        $unknown = [];
        foreach ($first as $name) {
            $name = trim($this->convert((string) $name));
            $col = $tableCols[strtolower($name)] ?? $tableCols[strtolower($this->restoreFormula($name))] ?? null;
            if ($name !== '' && $col === null) {
                $unknown[] = $name;
            }
            $mapping[] = $name === '' ? null : $col;
        }
        if ($unknown) {
            throw new \RuntimeException('Unknown column(s) in CSV header: ' . implode(', ', $unknown));
        }
        return $mapping;
    }

    /** @param array<int,bool> $fields index of each field to insert => whether its column is binary, in column order */
    private function insertRecords(CsvReader $csv, BatchInserter $inserter, int $expectedFields, array $fields): void
    {
        $nullAs = $this->opt('null_as', '\\N');
        $emptyAsNull = $this->bool('empty_as_null', false);
        while (!$inserter->aborted() && ($rec = $csv->read()) !== false) {
            if ($rec === [null]) {
                continue; // blank line
            }
            $n = count($rec);
            if ($n !== $expectedFields) {
                $inserter->reject($csv->line(), 'Expected ' . $expectedFields . ' fields, got ' . $n);
                continue;
            }
            $vals = [];
            foreach ($fields as $i => $isBinary) {
                $v = $rec[$i];
                if ($v !== null) {
                    $v = $this->convert((string) $v);
                }
                if (($nullAs !== null && $v === (string) $nullAs) || ($emptyAsNull && $v === '')) {
                    $v = null;
                }
                $vals[] = $v === null ? null : $this->cellValue($v, $isBinary);
            }
            $inserter->add($csv->line(), $vals);
        }
        if (!$inserter->aborted()) {
            $inserter->flush();
        }
    }

    /**
     * Undoes what CsvExporter does to a cell.
     * @return string|BinaryValue
     */
    private function cellValue(string $cell, bool $isBinary)
    {
        $cell = $this->restoreFormula($cell);
        if (!$isBinary) {
            return $cell;
        }
        if (strpos($cell, CsvExporter::BINARY_PREFIX) === 0) {
            $bytes = base64_decode(substr($cell, strlen(CsvExporter::BINARY_PREFIX)), true);
            if ($bytes !== false) {
                return new BinaryValue($bytes);
            }
        }
        // SQLite: other values in such a column are numbers or text
        return $this->db::id() === 'sqlite' ? $cell : new BinaryValue($cell);
    }

    /** Files that were not protected against formulas can be imported literally with excel_safe = false. */
    private function restoreFormula(string $cell): string
    {
        return $this->bool('excel_safe', true) ? CsvExporter::restoreFormula($cell) : $cell;
    }

    private function result(int $rows, array $errors, bool $aborted, float $start): array
    {
        usort($errors, function ($a, $b) {
            return $a['line'] <=> $b['line'];
        });
        return [
            'rows' => $rows,
            'errors' => $errors,
            'aborted' => $aborted,
            'time_ms' => round((microtime(true) - $start) * 1000, 2),
        ];
    }

    /**
     * @param mixed $name
     * @param array $tableCols
     */
    private function resolveColumn($name, array $tableCols): ?array
    {
        if ($name === null || $name === false) {
            return null;
        }
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }
        $col = $tableCols[strtolower($name)] ?? null;
        if ($col === null) {
            throw new \RuntimeException('Unknown column in mapping: ' . $name);
        }
        return $col;
    }

    /** Fields are already UTF-8 (stream filter); only guard against invalid sequences. */
    private function convert(string $s): string
    {
        if ($s === '' || mb_check_encoding($s, 'UTF-8')) {
            return $s;
        }
        return (string) mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    }
}
