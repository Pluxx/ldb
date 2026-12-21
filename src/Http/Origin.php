<?php

declare(strict_types=1);

namespace Ldb\Http;

use Ldb\Config;

/**
 * Web origins ("scheme://host[:port]") as used by the Origin header, `direct_login_origins` and
 * `frame_ancestors`. Normalised form: lower-case http/https scheme and host, no default port,
 * no path, user info, query or fragment. Anything else is rejected (null), so a configured value
 * can never smuggle extra CSP directives or wildcards into a header.
 */
final class Origin
{
    private const MAX_LENGTH = 512;
    private const HOST = '/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*|\[[0-9a-f:.]+\])$/D';

    /** Normalised origin, or null when $origin is not exactly an http(s) origin (a trailing "/" is allowed). */
    public static function normalize(string $origin): ?string
    {
        if ($origin === '' || strlen($origin) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7F\\\\]/', $origin)) {
            return null;
        }
        $p = parse_url($origin);
        if (!is_array($p) || !isset($p['scheme'], $p['host'])) {
            return null;
        }
        foreach (['user', 'pass', 'query', 'fragment'] as $k) {
            if (isset($p[$k])) {
                return null;
            }
        }
        if (isset($p['path']) && $p['path'] !== '/') {
            return null;
        }
        if (substr($origin, -1) === '?' || substr($origin, -1) === '#') {
            return null;
        }
        return self::build((string) $p['scheme'], (string) $p['host'], $p['port'] ?? null);
    }

    /** Origin of a full URL (e.g. a Referer): scheme, host and port only; null when unusable. */
    public static function ofUrl(string $url): ?string
    {
        if ($url === '' || strlen($url) > 8192 || preg_match('/[\x00-\x20\x7F]/', $url)) {
            return null;
        }
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['scheme'], $p['host']) || isset($p['user']) || isset($p['pass'])) {
            return null;
        }
        return self::build((string) $p['scheme'], (string) $p['host'], $p['port'] ?? null);
    }

    /**
     * Normalise a configured list (array of strings, or one string).
     * @param mixed $value
     * @return array{0:string[],1:string[]} [valid origins (unique), invalid entries]
     */
    public static function parseList($value): array
    {
        $items = is_string($value) ? [$value] : (is_array($value) ? $value : []);
        $valid = [];
        $invalid = [];
        foreach ($items as $item) {
            $o = is_string($item) ? self::normalize(trim($item)) : null;
            if ($o === null) {
                $invalid[] = is_scalar($item) ? (string) $item : gettype($item);
            } elseif (!in_array($o, $valid, true)) {
                $valid[] = $o;
            }
        }
        return [$valid, $invalid];
    }

    /**
     * Source list for `Content-Security-Policy: frame-ancestors` from `frame_ancestors`, or null
     * when no valid origin is configured (default: LDB may not be framed by other origins).
     */
    public static function frameAncestors(Config $config): ?string
    {
        [$valid] = self::parseList($config->get('frame_ancestors'));
        return $valid === [] ? null : implode(' ', $valid);
    }

    /** @param int|string|null $port */
    private static function build(string $scheme, string $host, $port): ?string
    {
        $scheme = strtolower($scheme);
        $host = strtolower($host);
        if (($scheme !== 'https' && $scheme !== 'http') || !preg_match(self::HOST, $host)) {
            return null;
        }
        if ($port !== null) {
            $port = (int) $port;
            if ($port < 1 || $port > 65535) {
                return null;
            }
            if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
                $port = null;
            }
        }
        return $scheme . '://' . $host . ($port !== null ? ':' . $port : '');
    }
}
