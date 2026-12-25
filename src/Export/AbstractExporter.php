<?php

declare(strict_types=1);

namespace Ldb\Export;

use Ldb\Db\ColumnKind;
use Ldb\Db\DriverInterface;
use Ldb\Db\PdoAttr;
use Ldb\Db\PgSqlDriver;
use Ldb\Db\SqliteDriver;
use Ldb\Db\SqliteNumbers;
use PDO;

/**
 * Shared plumbing for exporters: option access, safe writing, streaming row reads, value helpers.
 */
abstract class AbstractExporter implements ExporterInterface
{
    /** @var DriverInterface */
    protected $db;

    /** @var array */
    protected $options;

    /** @var string */
    protected $driverId;

    public function __construct(DriverInterface $db, array $options)
    {
        $this->db = $db;
        $this->options = $options;
        $this->driverId = $db::id();
    }

    /**
     * Option specs ([{name,type,label,default,choices?}]) of this exporter.
     *
     * @return array
     */
    public static function optionSpecs(): array
    {
        return [];
    }

    /** @param mixed $default */
    protected function opt(string $key, $default = null)
    {
        if (array_key_exists($key, $this->options) && $this->options[$key] !== null) {
            return $this->options[$key];
        }
        return $default;
    }

    protected function flag(string $key, bool $default): bool
    {
        $v = $this->opt($key, $default);
        if (is_string($v)) {
            return !in_array(strtolower(trim($v)), ['', '0', 'false', 'no', 'off'], true);
        }
        return (bool) $v;
    }

    /** @var bool */
    private $written = false;

    public function hasWritten(): bool
    {
        return $this->written;
    }

    /**
     * Default trailer (CSV, Markdown): a final "# LDB EXPORT FAILED: ..." line.
     */
    public function writeFailure($out, string $message): void
    {
        $this->write($out, "\n# LDB EXPORT FAILED: " . self::failureMessage($message) . "\n");
    }

    /**
     * Single-line, UTF-8 safe, credential-free text of at most $max characters for failure trailers.
     */
    public static function failureMessage(string $message, int $max = 300): string
    {
        if (!mb_check_encoding($message, 'UTF-8')) {
            $message = (string) mb_convert_encoding($message, 'UTF-8', 'UTF-8');
        }
        // Credentials: key=value pairs, user:pass@ in URLs/DSNs, IDENTIFIED BY '...'.
        $message = (string) preg_replace('/\b(password|passwd|pwd|pass|secret|token|api[_-]?key)(\s*[=:]\s*)(\'[^\']*\'|"[^"]*"|[^\s,;&]+)/i', '$1$2***', $message);
        $message = (string) preg_replace('~(://[^/\s:@]*):[^/\s@]*@~', '$1:***@', $message);
        $message = (string) preg_replace('/\bIDENTIFIED\s+(?:WITH\s+\w+\s+)?BY\s+(?:\'[^\']*\'|"[^"]*")/i', 'IDENTIFIED BY ***', $message);
        // One line: control characters (incl. newlines) and Unicode line/paragraph separators become spaces.
        $message = (string) preg_replace('/[\x00-\x1F\x7F\x{0085}\x{2028}\x{2029}]+/u', ' ', $message);
        $message = trim((string) preg_replace('/\s{2,}/u', ' ', $message));
        if ($message === '') {
            $message = 'unknown error';
        }
        if (mb_strlen($message, 'UTF-8') > $max) {
            $message = rtrim(mb_substr($message, 0, $max - 1, 'UTF-8')) . "\u{2026}";
        }
        return $message;
    }

    /** @param resource $out */
    protected function write($out, string $s): void
    {
        $this->written = $this->written || $s !== '';
        $len = strlen($s);
        $done = 0;
        while ($done < $len) {
            $w = fwrite($out, $done === 0 ? $s : substr($s, $done));
            if ($w === false || $w === 0) {
                throw new \RuntimeException('Writing export output failed');
            }
            $done += $w;
        }
    }

    /**
     * @param string[] $tables
     * @return array list of ['name'=>string,'sql'=>string,'table'=>?string,'where'=>string]; a source may name its
     *         columns ('columns' => string[]), otherwise they are those of the table
     */
    protected function sources(array $tables): array
    {
        $query = trim((string) $this->opt('query', ''));
        if ($query !== '') {
            $query = rtrim($query, "; \t\r\n");
            return [['name' => 'query', 'sql' => $query, 'table' => null, 'where' => '']];
        }
        $where = trim((string) $this->opt('where', ''));
        $list = [];
        foreach ($tables as $t) {
            $t = (string) $t;
            $filter = $where !== '' && count($tables) === 1 ? ' WHERE ' . $where : '';
            $list[] = ['name' => $t, 'sql' => 'SELECT * FROM ' . $this->db->quoteTable($t) . $filter, 'table' => $t, 'where' => $filter];
        }
        return $list;
    }

    /**
     * Stream rows of a source. $onColumns(string[] $names) is called once before the first row.
     * Rows are lists, because the columns of a query may share a name.
     *
     * @param array    $source
     * @param callable $onColumns
     * @param callable $onRow function(array $values, string[] $kinds ColumnKind of every value): void
     */
    protected function stream(array $source, callable $onColumns, callable $onRow): void
    {
        // looked up first: nothing else may run on the connection while rows are streamed
        $tableColumns = $this->driverId === 'mysql' && $source['table'] !== null
            ? $this->tableInfoSafe($source['table'])['columns'] ?? []
            : [];
        [$sql, $columnCount] = $this->exactSql($source);
        $pdo = $this->db->pdo();
        $restore = null;
        $buffered = $this->driverId === 'mysql' ? PdoAttr::mysql('ATTR_USE_BUFFERED_QUERY') : null;
        if ($buffered !== null) {
            try {
                $cur = $pdo->getAttribute($buffered);
                $restore = $cur === null ? true : (bool) $cur;
                $pdo->setAttribute($buffered, false);
            } catch (\Throwable $e) {
                $restore = null;
            }
        }
        try {
            $st = $this->open($sql);
            $meta = $this->columnMeta($st);
            if ($columnCount !== null) {
                $meta = array_slice($meta, 0, SqliteNumbers::visible(count($meta), $columnCount));
            }
            $names = array_column($meta, 'name');
            $kinds = $this->columnKinds($meta, $tableColumns);
            $shortFloats = $this->db instanceof PgSqlDriver && $this->db->sendsLongFloats()
                ? array_intersect(array_column($meta, 'native_type'), ['float4', 'float8'])
                : [];
            $started = false;
            if ($names) {
                $onColumns($names);
                $started = true;
            }
            while (($row = $st->fetch(PDO::FETCH_NUM)) !== false) {
                if (!$started) {
                    $onColumns(self::uniqueNames(array_fill(0, count($row), '')));
                    $kinds = array_fill(0, count($row), ColumnKind::PLAIN);
                    $started = true;
                }
                if ($shortFloats !== []) {
                    $row = $this->shortFloats($row, $shortFloats);
                }
                if ($this->driverId === 'sqlite') {
                    $row = $columnCount === null ? $row : SqliteNumbers::decode($row, $columnCount);
                    $kinds = $this->sqliteKinds($st, $row);
                }
                $onRow($row, $kinds);
            }
            $st->closeCursor();
            if (!$started) {
                $onColumns([]);
            }
        } finally {
            if ($restore !== null) {
                try {
                    $pdo->setAttribute($buffered, $restore);
                } catch (\Throwable $e) {
                    // ignore
                }
            }
        }
    }

    protected function open(string $sql): \PDOStatement
    {
        $statement = $this->db->pdo()->query($sql);
        if ($statement === false) {
            throw new \RuntimeException('Query failed: ' . $sql);
        }
        return $statement;
    }

    /** @return array{0:string,1:?int} [query, columns of it to export; null = all] */
    private function exactSql(array $source): array
    {
        if (!$this->db instanceof SqliteDriver || $source['table'] === null || PHP_VERSION_ID >= 80100) {
            return [$source['sql'], null];
        }
        $columns = array_map(
            [$this->db, 'quoteIdentifier'],
            $source['columns'] ?? array_column($this->tableInfoSafe($source['table'])['columns'] ?? [], 'name'),
        );
        $selected = isset($source['columns']) ? implode(', ', $columns) : '*';
        return $columns === [] ? [$source['sql'], null] : [SqliteNumbers::select($source['sql'], $selected, $columns), count($columns)];
    }

    /** @param array<int,string> $types position => float type */
    private function shortFloats(array $row, array $types): array
    {
        foreach ($types as $i => $type) {
            $row[$i] = is_string($row[$i]) ? PgSqlDriver::shortFloat($row[$i], $type) : $row[$i];
        }
        return $row;
    }

    /** @return array<int,array> metadata of every result column, empty when the driver cannot tell */
    private function columnMeta(\PDOStatement $st): array
    {
        $columns = [];
        try {
            for ($i = 0, $n = $st->columnCount(); $i < $n; $i++) {
                $meta = $st->getColumnMeta($i);
                if (!is_array($meta) || !isset($meta['name'])) {
                    return [];
                }
                $meta['name'] = (string) $meta['name'];
                $columns[] = $meta;
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $columns;
    }

    /**
     * MySQL reports TEXT and BLOB alike, so there the types come from the table (if there is one).
     * @param array<int,array> $meta
     * @param array<int,array> $tableColumns
     * @return array<int,string>
     */
    private function columnKinds(array $meta, array $tableColumns): array
    {
        $types = array_column($tableColumns, 'type', 'name');
        $kinds = [];
        foreach ($meta as $column) {
            $type = (string) ($types[$column['name']] ?? $column['sqlsrv:decl_type'] ?? $column['native_type'] ?? '');
            if ($this->driverId === 'mysql' && $types === [] && $type !== 'BIT') {
                $type = '';
            }
            $kinds[] = ColumnKind::of($this->driverId, ['type' => $type]);
        }
        return $kinds;
    }

    /**
     * SQLite types belong to values, not columns. PHP before 8.1 also returns every value as text and
     * an empty blob as NULL.
     * @param array $row corrected in place
     * @return array<int,string>
     */
    private function sqliteKinds(\PDOStatement $st, array &$row): array
    {
        $isOldPhp = PHP_VERSION_ID < 80100;
        $kinds = [];
        foreach ($row as $i => $value) {
            $kinds[$i] = ColumnKind::PLAIN;
            if (!is_string($value) && !($isOldPhp && $value === null)) {
                continue;
            }
            $meta = $st->getColumnMeta($i);
            if (in_array('blob', (array) ($meta['flags'] ?? []), true)) {
                $kinds[$i] = ColumnKind::BINARY;
                $row[$i] = (string) $value;
            } elseif ($isOldPhp && ($meta['native_type'] ?? null) === 'integer') {
                $row[$i] = (int) $value;
            } elseif ($isOldPhp && ($meta['native_type'] ?? null) === 'double') {
                $row[$i] = stripos((string) $value, 'inf') === false ? (float) $value : ($value[0] === '-' ? -INF : INF);
            }
        }
        return $kinds;
    }

    /**
     * Names for formats that cannot repeat or omit one: "a", "a_2", "column_3".
     * @param string[] $names
     * @return string[]
     */
    protected static function uniqueNames(array $names): array
    {
        $taken = array_fill_keys($names, true);
        $used = [];
        $out = [];
        foreach ($names as $i => $name) {
            $candidate = $base = $name === '' ? 'column_' . ($i + 1) : $name;
            for ($n = 2; isset($used[$candidate]) || ($candidate !== $name && isset($taken[$candidate])); $n++) {
                $candidate = $base . '_' . $n;
            }
            $used[$candidate] = true;
            $out[] = $candidate;
        }
        return $out;
    }

    /**
     * Resolve LOB streams (pgsql bytea).
     *
     * @param mixed $v
     * @return mixed
     */
    protected function scalar($v)
    {
        if (is_resource($v)) {
            $c = stream_get_contents($v);
            return $c === false ? '' : $c;
        }
        return $v;
    }

    /** @param mixed $v */
    protected function isBinary($v): bool
    {
        return is_string($v) && $v !== '' && !mb_check_encoding($v, 'UTF-8');
    }

    protected function floatStr(float $f): string
    {
        if (is_nan($f)) {
            return 'NaN';
        }
        if (is_infinite($f)) {
            return $f > 0 ? 'Infinity' : '-Infinity';
        }
        $s = var_export($f, true);
        return substr($s, -2) === '.0' ? substr($s, 0, -2) : $s;
    }

    /**
     * Text form of a cell for text formats; null stays null, binary becomes base64.
     *
     * @param mixed $v
     */
    protected function textCell($v): ?string
    {
        $v = $this->scalar($v);
        if ($v === null) {
            return null;
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            return $this->floatStr($v);
        }
        $v = (string) $v;
        if ($this->isBinary($v)) {
            return base64_encode($v);
        }
        return $v;
    }

    /** TableInfo, empty on failure */
    protected function tableInfoSafe(string $table): array
    {
        try {
            $info = $this->db->tableInfo($table);
            return is_array($info) ? $info : [];
        } catch (\Throwable $e) {
            return [];
        }
    }
}
