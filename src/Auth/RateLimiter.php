<?php

declare(strict_types=1);

namespace Ldb\Auth;

use Ldb\Support\PrivateDir;

/**
 * File-based sliding-window rate limiter (no external storage required).
 */
final class RateLimiter
{
    /** After this time an attempt that nobody settled or took back counts as failed. */
    private const IN_FLIGHT_SECONDS = 3;

    private string $dir;
    private int $maxAttempts;
    private int $window;

    public function __construct(int $maxAttempts = 5, int $window = 300, ?string $dir = null)
    {
        $this->maxAttempts = max(1, $maxAttempts);
        $this->window = max(1, $window);
        $this->dir = $dir ?? PrivateDir::tempPath('ldb_ratelimit_', __DIR__);
    }

    /**
     * Rate-limit bucket for a client address: IPv6 clients usually control a whole /64, so
     * they are grouped by prefix (otherwise every attempt could come from a fresh address).
     * IPv4-mapped addresses (::ffff:a.b.c.d, reported by dual-stack sockets) count as the IPv4
     * address: as a /64 they would put every IPv4 client into one shared bucket.
     */
    public static function ipBucket(string $ip): string
    {
        $bin = @inet_pton($ip);
        if (is_string($bin) && strlen($bin) === 16) {
            if (strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0) {
                return (string) inet_ntop(substr($bin, 12));
            }
            return bin2hex(substr($bin, 0, 8)) . '::/64';
        }
        return $ip;
    }

    public function tooManyAttempts(string $key): bool
    {
        return count($this->attempts($key)) >= $this->maxAttempts;
    }

    public function hit(string $key): void
    {
        $this->modify($key, static function (array $attempts): array {
            $attempts[] = [time(), '', false];
            return $attempts;
        });
    }

    /**
     * Count an attempt before it is checked, so parallel requests cannot all pass the limit
     * first. False = limit reached. Take it back with release() or forgive() when it succeeds.
     * @param string $tag what is being tried (e.g. a hash of the login)
     * @param float $wait seconds to wait while attempts that are still running fill the limit: other people
     *   behind the same address may be signing in right now. Needs settle() after a failure.
     */
    public function reserve(string $key, string $tag = '', float $wait = 0.0): bool
    {
        $until = microtime(true) + $wait;
        do {
            $allowed = true; // stays so on storage problems, see modify()
            $failed = 0;
            $this->modify($key, function (array $attempts) use ($tag, &$allowed, &$failed): array {
                $allowed = count($attempts) < $this->maxAttempts;
                $failed = count(array_filter($attempts, static fn(array $a): bool => !$a[2] || $a[0] < time() - self::IN_FLIGHT_SECONDS));
                if ($allowed) {
                    $attempts[] = [time(), $tag, true];
                }
                return $attempts;
            });
            if ($allowed || $failed >= $this->maxAttempts || microtime(true) >= $until) {
                return $allowed;
            }
            usleep(100000);
        } while (true);
    }

    /** One reserved attempt has failed: it stays counted and nobody waits for it. */
    public function settle(string $key, string $tag = ''): void
    {
        $this->modify($key, static function (array $attempts) use ($tag): array {
            foreach ($attempts as $i => [, $attemptTag, $isRunning]) {
                if ($isRunning && $attemptTag === $tag) {
                    $attempts[$i][2] = false;
                    break;
                }
            }
            return $attempts;
        });
    }

    /** Take back one reserved attempt. */
    public function release(string $key, string $tag = ''): void
    {
        $this->modify($key, static function (array $attempts) use ($tag): array {
            for ($i = count($attempts) - 1; $i >= 0; $i--) {
                if ($attempts[$i][1] === $tag) {
                    array_splice($attempts, $i, 1);
                    break;
                }
            }
            return $attempts;
        });
    }

    /**
     * Forget the attempts with this tag only: a successful login must not erase the failed
     * guesses the same client made at other logins.
     */
    public function forgive(string $key, string $tag): void
    {
        $this->modify($key, static function (array $attempts) use ($tag): array {
            return array_values(array_filter($attempts, static fn(array $a): bool => $a[1] !== $tag));
        });
    }

    public function clear(string $key): void
    {
        // Emptied under the lock: deleting the file would let the next request lock another one.
        $this->modify($key, static fn(): array => []);
    }

    /** @return list<array{0:int,1:string,2:bool}> [time, tag, still running] inside the current window */
    private function attempts(string $key): array
    {
        $file = $this->file($key);
        if (!is_file($file) || !$this->dirIsSafe()) {
            return [];
        }
        $raw = @file_get_contents($file);
        return $this->prune($raw === false ? [] : (array) json_decode($raw, true));
    }

    private function modify(string $key, callable $fn): void
    {
        if (!PrivateDir::ensure($this->dir, 'rate limiter')) {
            return;
        }
        $fh = @fopen($this->file($key), 'c+');
        if ($fh === false) {
            return; // fail open on storage problems rather than locking everybody out
        }
        try {
            flock($fh, LOCK_EX);
            $raw = stream_get_contents($fh);
            $attempts = $fn($this->prune($raw ? (array) json_decode($raw, true) : []));
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) json_encode($attempts));
            fflush($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }
    }

    /**
     * @param array<mixed> $stored attempts, or plain times written by LDB 0.1.0
     * @return list<array{0:int,1:string,2:bool}>
     */
    private function prune(array $stored): array
    {
        $cutoff = time() - $this->window;
        $attempts = array_map(
            static fn($a): array => is_array($a) ? [(int) ($a[0] ?? 0), (string) ($a[1] ?? ''), !empty($a[2])] : [(int) $a, '', false],
            array_values($stored),
        );
        return array_values(array_filter($attempts, static fn(array $a): bool => $a[0] > $cutoff));
    }

    /** Unsafe (shared/foreign) directory → limiter disabled (logged), see PrivateDir. */
    private function dirIsSafe(): bool
    {
        return PrivateDir::isSafe($this->dir, 'rate limiter');
    }

    private function file(string $key): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
    }
}
