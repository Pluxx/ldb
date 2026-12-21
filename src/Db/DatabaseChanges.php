<?php

declare(strict_types=1);

namespace Ldb\Db;

use Ldb\Http\ApiException;

/** Typed access to the user-supplied changes of db.alter; invalid values are bad requests. */
final class DatabaseChanges
{
    private array $changes;

    /**
     * Rejects keys outside $allowed so a typo never silently does nothing.
     * @param string[] $allowed
     */
    public function __construct(array $changes, array $allowed)
    {
        foreach (array_keys($changes) as $k) {
            if (!in_array((string) $k, $allowed, true)) {
                throw ApiException::badRequest('Unknown database change: ' . $k);
            }
        }
        $this->changes = $changes;
    }

    /** Non-empty string or null for an optional change value. */
    public function string(string $key): ?string
    {
        $v = $this->changes[$key] ?? null;
        if ($v === null) {
            return null;
        }
        if (!is_string($v) && !is_int($v)) {
            throw ApiException::badRequest('Invalid value for ' . $key);
        }
        $v = trim((string) $v);
        return $v === '' ? null : $v;
    }

    /** Integer change value within [$min, $max] or null when absent. */
    public function int(string $key, int $min, int $max): ?int
    {
        $v = $this->changes[$key] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (is_string($v) && preg_match('/^-?\d{1,10}$/', trim($v))) {
            $v = (int) trim($v);
        }
        if (!is_int($v) || $v < $min || $v > $max) {
            throw ApiException::badRequest('Invalid value for ' . $key . " (expected an integer between $min and $max)");
        }
        return $v;
    }

    /** Boolean change value (true/false, 1/0, "on"/"off") or null when absent. */
    public function bool(string $key): ?bool
    {
        $v = $this->changes[$key] ?? null;
        if ($v === null || is_bool($v)) {
            return $v;
        }
        $s = strtolower(trim((string) (is_scalar($v) ? $v : '')));
        if (in_array($s, ['1', 'true', 'on', 'yes'], true)) {
            return true;
        }
        if (in_array($s, ['0', 'false', 'off', 'no'], true)) {
            return false;
        }
        throw ApiException::badRequest('Invalid value for ' . $key);
    }
}
