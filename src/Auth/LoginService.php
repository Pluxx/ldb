<?php

declare(strict_types=1);

namespace Ldb\Auth;

use Ldb\Config;
use Ldb\Db\DriverFactory;
use Ldb\Db\DriverInterface;
use Ldb\Db\MySqlDriver;
use Ldb\Db\SqlSrvDriver;
use Ldb\Http\ApiException;

/**
 * The one code path that turns login input into a stored connection — used by `auth.login`,
 * SSO links (public/sso.php) and direct logins (public/signon.php), so all apply exactly the
 * same policy: rate limit, DriverFactory::resolveLogin() (presets, allow_arbitrary_server,
 * host checks, SQLite password/paths, forced read-only), a real connection test, the
 * two-factor check, then session-id regeneration.
 */
final class LoginService
{
    private Config $config;
    private SessionManager $session;
    private DriverFactory $factory;
    private RateLimiter $limiter;
    private RateLimiter $identityLimiter;
    private TwoFactor $twoFactor;

    /** Session slot of the pending (second factor missing) login. */
    public const PENDING = 'pending_2fa';
    public const PENDING_TTL = 300;
    public const MAX_CODE_ATTEMPTS = 5;

    /** Old MySQL servers cut longer names to as many characters. */
    private const MYSQL_SHORTEST_LIMIT = 16;

    /** Login channels (login() $via): the login form, an SSO token, a direct (plain credentials) login. */
    public const VIA_FORM = 'form';
    public const VIA_SSO = 'sso';
    public const VIA_DIRECT = 'direct';

    public function __construct(
        Config $config,
        SessionManager $session,
        DriverFactory $factory,
        ?RateLimiter $limiter = null,
        ?TwoFactor $twoFactor = null,
        ?RateLimiter $identityLimiter = null
    ) {
        $this->config = $config;
        $this->session = $session;
        $this->factory = $factory;
        $this->limiter = $limiter ?? self::rateLimiter($config);
        $this->twoFactor = $twoFactor ?? new TwoFactor($config);
        $this->identityLimiter = $identityLimiter ?? self::identityLimiter($config);
    }

    /** Login rate limiter configured from `login_max_attempts`, `login_window`, `rate_limit_dir`. */
    public static function rateLimiter(Config $config): RateLimiter
    {
        $dir = $config->get('rate_limit_dir');
        return new RateLimiter(
            $config->int('login_max_attempts', 5),
            $config->int('login_window', 300),
            is_string($dir) && $dir !== '' ? $dir : null,
        );
    }

    /**
     * Validate, connect and store a connection. Failures count against $rateKey.
     *
     * Two-factor authentication (TwoFactor): when the login has 2FA enabled, nothing is stored
     * yet — the verified parameters are kept as an encrypted, short-lived pending login and
     * ['twofa_required' => true] is returned; verifySecondFactor() completes it. SSO logins
     * (VIA_SSO) of 2FA-enabled identities are refused unless `sso_bypass_2fa` is set; direct
     * logins (VIA_DIRECT) always get the normal code step (and the twofa_required setup), because
     * nothing proves that a direct login comes from the panel.
     * @param array<string,mixed> $input auth.login parameters
     * @param bool|null $allowArbitrary override for free host entry (null = login-page policy)
     * @param string $via login channel (VIA_* constant)
     * @return array{conn?:string,twofa_required?:bool,twofa_enroll?:bool}
     * @throws ApiException
     */
    public function login(array $input, string $rateKey, ?bool $allowArbitrary = null, string $via = self::VIA_FORM): array
    {
        // Counted up front, so policy failures (wrong SQLite password, bad preset …) count too.
        $rateTag = self::rateTag($input);
        if (!$this->limiter->reserve($rateKey, $rateTag, 2.0)) {
            throw ApiException::rateLimited();
        }
        try {
            $params = $this->factory->resolveLogin($input, $allowArbitrary);
            $db = $this->factory->connect(['create' => true] + $params);
            $params += self::account($db, (string) $params['user']);
            $info = $db->serverInfo();
            $state = $this->bypassesTwoFactor($via) ? TwoFactor::OFF : $this->twoFactor->loginState($params);
            if ($via === self::VIA_SSO && $state === TwoFactor::ENABLED) {
                error_log('[ldb] SSO login of ' . TwoFactor::describe(TwoFactor::identity($params))
                    . ' rejected: two-factor authentication is enabled for it (set sso_bypass_2fa to let the panel vouch for the user)');
                throw new ApiException('Two-factor authentication is enabled for this login; SSO is not allowed', 'twofa_required', 403);
            }
        } catch (ApiException $e) {
            $this->limiter->settle($rateKey, $rateTag);
            throw $e;
        } catch (\PDOException $e) {
            $this->limiter->settle($rateKey, $rateTag);
            $reason = self::failureReason($e);
            throw (new ApiException('Login failed: ' . self::preview($e->getMessage(), 300), 'db_error', 401, null, $e))
                ->withDetails($reason === null ? [] : ['reason' => $reason]);
        } catch (\Throwable $e) {
            $this->limiter->settle($rateKey, $rateTag);
            throw $e;
        }
        $meta = $this->meta($input, $params, $info);

        if ($state === TwoFactor::ENABLED) {
            // Password was right, but earlier failures are only forgiven after the second factor.
            $this->limiter->release($rateKey, $rateTag);
            $pending = ['params' => $params, 'meta' => $meta, 'rate_tag' => $rateTag];
            $this->session->putTransient(self::PENDING, $pending, self::PENDING_TTL);
            return ['twofa_required' => true];
        }
        $this->limiter->forgive($rateKey, $rateTag);
        $this->session->forgetTransient(self::PENDING); // an abandoned code step of another login
        if ($state === TwoFactor::ENROLL) {
            $meta['twofa_enroll'] = true;
        }
        $conn = $this->session->addConnection($params, $meta);
        $this->session->csrf()->regenerate();
        return ['conn' => $conn] + ($state === TwoFactor::ENROLL ? ['twofa_enroll' => true] : []);
    }

    /** 'unreachable' (no database server answered), 'denied' (wrong user or password) or null. */
    private static function failureReason(\PDOException $e): ?string
    {
        $state = (string) ($e->errorInfo[0] ?? '');
        $code = (int) ($e->errorInfo[1] ?? 0);
        if ($code === 1045 || $code === 18456 || $state === '28P01' || strpos($e->getMessage(), 'password authentication failed') !== false) {
            return 'denied';
        }
        // MySQL client errors, ODBC timeout, FreeTDS; libpq reports everything as 08006.
        if (in_array($code, [2002, 2003, 2005, 20009], true) || in_array($state, ['HYT00', '08001'], true)
            || preg_match('/Connection refused|could not translate host name|timeout expired|timed out|Network is unreachable|No route to host|No such file or directory/', $e->getMessage()) === 1) {
            return 'unreachable';
        }
        return null;
    }

    /**
     * Which login the input is for: everything resolveLogin() derives server and user from.
     * @param array<string,mixed> $input
     */
    private static function rateTag(array $input): string
    {
        $parts = [];
        foreach (['preset', 'driver', 'host', 'port', 'user', 'file', 'database'] as $k) {
            $parts[] = is_scalar($input[$k] ?? null) ? (string) $input[$k] : '';
        }
        return hash('sha256', (string) json_encode($parts, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * No second factor: only SSO with `sso_bypass_2fa` (the token, created with the shared secret,
     * proves that the panel vouches for the user). Direct logins never skip it.
     */
    private function bypassesTwoFactor(string $via): bool
    {
        return $via === self::VIA_SSO && $this->config->bool('sso_bypass_2fa');
    }

    /**
     * Second step of a 2FA login: check a TOTP code or a recovery code against the pending
     * login and store the connection (session id regenerated). Every failure counts against
     * the login limiter ($rateKey, per IP) and a per-identity limiter; the pending login is
     * discarded after MAX_CODE_ATTEMPTS failures or PENDING_TTL seconds.
     * @return string new connection id
     * @throws ApiException codes: twofa_expired, twofa_invalid (details.remaining), rate_limited
     */
    public function verifySecondFactor(?string $code, ?string $recoveryCode, string $rateKey): string
    {
        $pending = $this->session->transient(self::PENDING);
        if ($pending === null || !is_array($pending['data']['params'] ?? null) || $pending['attempts'] >= self::MAX_CODE_ATTEMPTS) {
            $this->session->forgetTransient(self::PENDING);
            throw new ApiException('The sign-in has expired. Please log in again.', 'twofa_expired', 401);
        }
        $params = $pending['data']['params'];
        $meta = is_array($pending['data']['meta'] ?? null) ? $pending['data']['meta'] : [];
        $identity = TwoFactor::identity($params);
        $idKey = 'twofa|' . hash('sha256', $identity);
        $rateTag = is_string($pending['data']['rate_tag'] ?? null) ? $pending['data']['rate_tag'] : '';
        if (!$this->limiter->reserve($rateKey, $rateTag)) {
            throw ApiException::rateLimited();
        }
        if (!$this->identityLimiter->reserve($idKey)) {
            $this->limiter->release($rateKey, $rateTag); // no code was checked
            throw ApiException::rateLimited();
        }
        $method = (($code ?? '') === '' && ($recoveryCode ?? '') === '')
            ? null : $this->twoFactor->verify($identity, $code, $recoveryCode);
        if ($method === null) {
            $this->limiter->settle($rateKey, $rateTag);
            $attempts = $this->session->bumpTransientAttempts(self::PENDING);
            $remaining = max(0, self::MAX_CODE_ATTEMPTS - $attempts);
            if ($remaining === 0) {
                $this->session->forgetTransient(self::PENDING);
                error_log('[ldb] 2FA: too many wrong codes for ' . TwoFactor::describe($identity) . ', pending login discarded');
                throw (new ApiException('Too many wrong codes. Please log in again.', 'twofa_expired', 401))->withDetails(['remaining' => 0]);
            }
            throw (new ApiException('Invalid authentication code', 'twofa_invalid', 401))->withDetails(['remaining' => $remaining]);
        }
        $this->session->forgetTransient(self::PENDING);
        $this->limiter->forgive($rateKey, $rateTag);
        $this->identityLimiter->clear($idKey);
        if ($method === 'recovery') {
            error_log('[ldb] 2FA: recovery code used for ' . TwoFactor::describe($identity));
        }
        $conn = $this->session->addConnection($params, $meta);
        $this->session->csrf()->regenerate();
        return $conn;
    }

    /**
     * Per-identity limiter for second-factor failures (login, disable, regenerate):
     * `twofa_max_failures` per `twofa_window` seconds.
     */
    public static function identityLimiter(Config $config): RateLimiter
    {
        $dir = $config->get('rate_limit_dir');
        return new RateLimiter(
            $config->int('twofa_max_failures', 10),
            $config->int('twofa_window', 900),
            is_string($dir) && $dir !== '' ? $dir : null,
        );
    }

    /**
     * The account as the server names it: two spellings of one login must not be two logins for two-factor
     * authentication. The connection itself keeps the name that worked.
     * @return array{account?:string,case_sensitive?:bool} for TwoFactor::identity()
     */
    private static function account(DriverInterface $db, string $user): array
    {
        if ($db instanceof SqlSrvDriver) {
            return $user === '' ? [] : $db->loginAccount(); // '' = the Windows account of the web server
        }
        if (!$db instanceof MySqlDriver) {
            return [];
        }
        $name = $db->loginName();
        $typed = (string) preg_replace("/^'(.*)'$/sD", '$1', $user); // MariaDB takes the quotes off before it cuts
        $isCut = strlen($name) >= self::MYSQL_SHORTEST_LIMIT && strncmp($typed, $name, strlen($name)) === 0;
        return $isCut ? ['account' => $name] : [];
    }

    /**
     * Public connection metadata.
     * @param array<string,mixed> $input
     * @param array<string,mixed> $params
     * @param array<string,mixed> $info
     * @return array<string,mixed>
     */
    private function meta(array $input, array $params, array $info): array
    {
        $label = isset($input['label']) && is_scalar($input['label']) && (string) $input['label'] !== ''
            ? (string) $input['label'] : null;
        return [
            'driver' => $params['driver'],
            'host' => $params['driver'] === 'sqlite' ? null : $params['host'],
            'user' => $params['driver'] === 'sqlite' ? null : $params['user'],
            'server' => $params['server'],
            // Tells files of the same name apart; the browser is not told the path.
            'file_id' => $params['driver'] === 'sqlite' ? substr(hash('sha256', $params['file']), 0, 16) : null,
            'label' => $label !== null ? self::preview($label, 80)
                : ($params['driver'] === 'sqlite' ? $params['server'] : $params['user'] . '@' . $params['server']),
            'version' => isset($info['version']) ? (string) $info['version'] : null,
            // Support policy (Ldb\Db\ServerVersion): older servers connect, the UI shows a warning.
            'version_supported' => !isset($info['version_supported']) || (bool) $info['version_supported'],
            'min_version' => isset($info['min_version']) ? (string) $info['min_version'] : null,
            'version_flavor' => isset($info['version_flavor']) ? (string) $info['version_flavor'] : null,
            'version_number' => isset($info['version_number']) ? (string) $info['version_number'] : null,
            'database' => $params['database'],
            'preset' => $params['preset'],
            'read_only' => !empty($params['read_only']),
        ];
    }

    private static function preview(string $s, int $max): string
    {
        return mb_strlen($s, 'UTF-8') <= $max ? $s : mb_substr($s, 0, $max, 'UTF-8') . '…';
    }
}
