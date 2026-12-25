<?php

declare(strict_types=1);

namespace Ldb\Setup;

/** Writes config/config.php for bin/setup and the web installer. */
final class ConfigFile
{
    /**
     * @param array<string,mixed> $values
     * @param string $writtenBy tool named in the file header
     */
    public static function render(array $values, string $writtenBy): string
    {
        $out = "<?php\n\ndeclare(strict_types=1);\n\n/*\n * LDB configuration written by $writtenBy on " . date('Y-m-d')
            . ".\n * All options and their defaults: config/config.sample.php. Check with: php bin/setup --check\n"
            . " * Keep this file out of version control and readable only by the PHP user.\n */\nreturn [\n";
        foreach ($values as $key => $value) {
            $out .= '    ' . self::export($key) . ' => ' . self::export($value) . ",\n";
        }
        return $out . "];\n";
    }

    /**
     * Write the file atomically: a new private temp file next to it (created 0600, so the secrets are
     * never readable by others, even when an older config was 0644), chmod 0640, renamed over the
     * target. rename() replaces a symlink at the target instead of writing through it.
     */
    public static function write(string $file, string $php): bool
    {
        $tmp = dirname($file) . DIRECTORY_SEPARATOR . '.' . basename($file) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $umask = umask(0177);
        $fh = @fopen($tmp, 'x');
        umask($umask);
        $ok = $fh !== false && fwrite($fh, $php) === strlen($php);
        if ($fh !== false) {
            $ok = fclose($fh) && $ok;
        }
        if (!$ok || !@chmod($tmp, 0640) || !@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /**
     * Options that open SQLite files in $dir for everyone who knows $password.
     * @return array{sqlite_paths:list<string>,sqlite_password_hash:string}
     */
    public static function sqliteOptions(string $dir, string $password): array
    {
        return ['sqlite_paths' => [$dir], 'sqlite_password_hash' => (string) password_hash($password, PASSWORD_DEFAULT)];
    }

    /** @param mixed $value */
    private static function export($value, int $level = 1): string
    {
        if (is_string($value)) {
            return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
        }
        if (!is_array($value)) {
            return var_export($value, true);
        }
        if ($value === []) {
            return '[]';
        }
        $isList = array_keys($value) === range(0, count($value) - 1);
        $items = [];
        foreach ($value as $key => $item) {
            $items[] = ($isList ? '' : self::export($key) . ' => ') . self::export($item, $level + 1);
        }
        if ($level > 1 && array_filter($value, 'is_array') === []) {
            return '[' . implode(', ', $items) . ']';
        }
        $pad = str_repeat('    ', $level + 1);
        return "[\n" . $pad . implode(",\n" . $pad, $items) . ",\n" . str_repeat('    ', $level) . ']';
    }
}
