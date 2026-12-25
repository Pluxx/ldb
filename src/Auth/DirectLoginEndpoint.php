<?php

declare(strict_types=1);

namespace Ldb\Auth;

use Ldb\Config;
use Ldb\Db\DriverFactory;
use Ldb\Http\ApiException;
use Ldb\Http\Request;
use Ldb\Http\Response;

/**
 * public/signon.php: direct login with plain credentials posted by a control panel page
 * (see DirectLogin and docs/sso.md). Only POST with application/x-www-form-urlencoded and no
 * query string; the Origin (else Referer) must be one of `direct_login_origins`. Success adds the
 * connection to the browser's session (session id regenerated) and answers 303 → index.php#…;
 * a login with 2FA enabled is sent to the normal code step instead. Every failure shows the
 * generic sign-on page; the reason goes to error_log() only (never the password). Failures after
 * the origin check are rate-limited per client IP (IPv6: /64) with the login limits, under a
 * bucket shared with the login form (both take passwords, so an attacker gets no extra guesses).
 */
final class DirectLoginEndpoint
{
    /** Same bucket as the login form (AuthController::rateKey). */
    public const RATE_PREFIX = 'login|';

    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    public function handle(Request $request): Response
    {
        if ($request->method() !== 'POST') {
            $secrets = DirectLogin::secretsInQuery($request->queryParams());
            self::log($request->method() . ' request refused (only POST is accepted)'
                . ($secrets !== [] ? '; the URL contained ' . implode(', ', $secrets)
                    . ', which may now be in browser history and access logs (change that password)' : ''), $request);
            return SsoEndpoint::page(405, 'Method not allowed.')->withHeader('Allow', 'POST');
        }
        if (!DirectLogin::enabled($this->config)) {
            self::log('direct login is disabled (direct_login is off)', $request);
            return self::disabled();
        }
        [$origins, $invalid] = DirectLogin::origins($this->config);
        if ($invalid !== []) {
            error_log('[ldb] Direct login: ignoring invalid direct_login_origins entries ' . DirectLogin::show(implode(' ', $invalid))
                . ' (expected origins like "https://panel.example.com", without path)');
        }
        if ($origins === []) {
            self::log('direct login is disabled (direct_login_origins has no valid origin)', $request);
            return self::disabled();
        }

        // Cheap request-shape and origin checks first. They do not count as failed logins: any
        // website could otherwise make its visitors' browsers exhaust their IP's limit.
        try {
            $query = $request->queryParams();
            if ($query !== []) {
                $secrets = DirectLogin::secretsInQuery($query);
                throw new SsoException('query-string parameters are not accepted'
                    . ($secrets !== [] ? ' (the URL contained ' . implode(', ', $secrets) . '; change that password)' : ''));
            }
            $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0]));
            if ($type !== 'application/x-www-form-urlencoded') {
                throw new SsoException('content type must be application/x-www-form-urlencoded, got ' . DirectLogin::show($type));
            }
            DirectLogin::checkOrigin($request, $origins);
        } catch (SsoException $e) {
            self::log($e->getMessage(), $request);
            return self::invalid(403);
        }

        $limiter = LoginService::rateLimiter($this->config);
        $key = self::RATE_PREFIX . RateLimiter::ipBucket($request->clientIp());
        if ($limiter->tooManyAttempts($key)) {
            self::log('rate limited', $request);
            return self::rateLimited();
        }

        try {
            [$input, $target] = DirectLogin::loginInput($request->all(), $this->config);
        } catch (SsoException $e) {
            $limiter->hit($key);
            self::log($e->getMessage(), $request);
            return self::invalid();
        }

        try {
            $session = new SessionManager($this->config, $request);
            $hadConnections = $session->connectionIds() !== [];
            $service = new LoginService($this->config, $session, new DriverFactory($this->config), $limiter);
            // Free hosts and SQLite follow the login form's policy ($allowArbitrary = null).
            $result = $service->login($input, $key, null, LoginService::VIA_DIRECT);
            if (!empty($result['twofa_required'])) {
                // Password verified, second factor missing: the pending login is in the session;
                // the login view resumes it with the code step (status.twofa_pending).
                $fragment = Sso::validateFragment('#/login' . ($hadConnections ? '?add=1' : ''));
            } else {
                $conn = (string) ($result['conn'] ?? '');
                $fragment = Sso::redirectFragment(self::sqliteTarget($target, $session, $conn), $conn);
            }
        } catch (ApiException $e) {
            // LoginService already counted the failure.
            self::log('login failed (' . $e->getErrorCode() . '): ' . $e->getMessage(), $request);
            return $e->getErrorCode() === 'rate_limited' ? self::rateLimited() : self::invalid();
        } catch (SsoException $e) {
            self::log($e->getMessage(), $request);
            return self::invalid();
        } catch (\Throwable $e) {
            // e.g. a PHP warning turned into ErrorException while connecting (already counted).
            self::log('login error: ' . get_class($e) . ': ' . $e->getMessage(), $request);
            return self::invalid();
        }

        // Relative to signon.php, i.e. always this application; the fragment was validated.
        return SsoEndpoint::harden(Response::redirect('index.php' . $fragment, 303));
    }

    /**
     * For SQLite, `database` is the file path, while the app names the database after the file
     * (basename): open that one (also used by SsoEndpoint).
     * @param array<string,mixed> $target
     * @return array<string,mixed>
     */
    public static function sqliteTarget(array $target, SessionManager $session, string $conn): array
    {
        if (!isset($target['database'])) {
            return $target;
        }
        foreach ($session->connections() as $meta) {
            if (($meta['id'] ?? null) === $conn && ($meta['driver'] ?? null) === 'sqlite') {
                $target['database'] = (string) ($meta['server'] ?? '');
                unset($target['schema']);
            }
        }
        return $target;
    }

    private static function disabled(): Response
    {
        return SsoEndpoint::page(404, 'Direct login is not enabled on this server.');
    }

    private static function invalid(int $status = 400): Response
    {
        return SsoEndpoint::page($status, 'This sign-on request is invalid.');
    }

    private static function rateLimited(): Response
    {
        return SsoEndpoint::page(429, 'Too many failed sign-on attempts. Please try again later.');
    }

    private static function log(string $reason, Request $request): void
    {
        error_log('[ldb] Direct login rejected: ' . $reason . ' (client ' . RateLimiter::ipBucket($request->clientIp()) . ')');
    }
}
