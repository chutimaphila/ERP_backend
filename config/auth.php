<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/**
 * Authentication and session settings.
 *
 * Session durations are expressed in seconds. Cookie security defaults to
 * HTTPS detection, with Secure forced whenever SameSite=None is selected.
 */
final class AuthConfig
{
    private static function env(string $name, ?string $default = null): ?string
    {
        if (array_key_exists($name, $_ENV)) {
            if (!is_string($_ENV[$name])) {
                throw new InvalidArgumentException('Invalid configuration: ' . $name . '.');
            }
            return trim($_ENV[$name]);
        }

        $value = getenv($name);

        return $value === false ? $default : trim($value);
    }

    private static function positiveInt(string $name, int $default, int $maximum): int
    {
        $value = self::env($name);

        if ($value === null) {
            return $default;
        }
        if (preg_match('/\A[1-9][0-9]*\z/', $value) !== 1 || strlen($value) > 9) {
            throw new InvalidArgumentException('Invalid configuration: ' . $name . '.');
        }

        $parsed = (int) $value;

        if ($parsed > $maximum) {
            throw new InvalidArgumentException('Invalid configuration: ' . $name . '.');
        }

        return $parsed;
    }

    private static function nonNegativeInt(string $name, int $default, int $maximum): int
    {
        $value = self::env($name);

        if ($value === null) {
            return $default;
        }
        if (preg_match('/\\A(?:0|[1-9][0-9]*)\\z/', $value) !== 1 || strlen($value) > 9) {
            throw new InvalidArgumentException('Invalid configuration: ' . $name . '.');
        }

        $parsed = (int) $value;
        if ($parsed > $maximum) {
            throw new InvalidArgumentException('Invalid configuration: ' . $name . '.');
        }

        return $parsed;
    }

    public static function sessionIdleTimeout(): int
    {
        return self::nonNegativeInt('AUTH_SESSION_IDLE_TIMEOUT', 1800, 86400);
    }

    public static function sessionAbsoluteTimeout(): int
    {
        return self::positiveInt('AUTH_SESSION_ABSOLUTE_TIMEOUT', 3600, 604800);
    }

    public static function preAuthTimeout(): int
    {
        return self::positiveInt('AUTH_PREAUTH_TIMEOUT', 300, 900);
    }

    public static function sessionName(): string
    {
        $name = self::env(
            'SESSION_NAME',
            self::env('AUTH_SESSION_NAME', 'SAFEOP_SESSION')
        );

        if ($name === null || !preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/', $name)) {
            throw new InvalidArgumentException('Invalid configuration: SESSION_NAME.');
        }

        return $name;
    }

    public static function localProfileSessionName(): string
    {
        $name = self::env('AUTH_LOCAL_PROFILE_SESSION_NAME', 'SAFEOP_PROFILE_SESSION');
        if (
            $name === null ||
            !preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/', $name) ||
            hash_equals(self::sessionName(), $name)
        ) {
            throw new InvalidArgumentException('Invalid configuration: AUTH_LOCAL_PROFILE_SESSION_NAME.');
        }

        return $name;
    }

    public static function cookieOptions(): array
    {
        $path = self::env('AUTH_COOKIE_PATH', '/');
        if ($path === null || $path === '' || $path[0] !== '/' || preg_match('/[\x00-\x1f\x7f;]/', $path)) {
            throw new InvalidArgumentException('Invalid configuration: AUTH_COOKIE_PATH.');
        }

        $domain = self::env('AUTH_COOKIE_DOMAIN', '');
        if ($domain === null || ($domain !== '' && preg_match('/\A\.?[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?\z/', $domain) !== 1)) {
            throw new InvalidArgumentException('Invalid configuration: AUTH_COOKIE_DOMAIN.');
        }

        $sameSite = self::env('AUTH_COOKIE_SAMESITE', 'Lax');
        $sameSiteOptions = [
            'lax' => 'Lax',
            'strict' => 'Strict',
            'none' => 'None'
        ];
        $sameSiteValue = strtolower((string) $sameSite);
        if (!isset($sameSiteOptions[$sameSiteValue])) {
            throw new InvalidArgumentException('Invalid configuration: AUTH_COOKIE_SAMESITE.');
        }
        $sameSite = $sameSiteOptions[$sameSiteValue];

        $https = isset($_SERVER['HTTPS']) && !in_array(
            strtolower((string) $_SERVER['HTTPS']),
            ['', '0', 'off'],
            true
        );
        $secureOverride = strtolower((string) self::env('AUTH_COOKIE_SECURE', 'auto'));
        if (!in_array($secureOverride, ['true', 'false', 'auto'], true)) {
            throw new InvalidArgumentException('Invalid configuration: AUTH_COOKIE_SECURE.');
        }

        $appEnvironment = self::env('APP_ENV', 'production');
        if (!in_array($appEnvironment, ['local', 'production'], true)) {
            throw new InvalidArgumentException('Invalid configuration: APP_ENV.');
        }
        if ($appEnvironment === 'production' && $secureOverride === 'false') {
            throw new InvalidArgumentException('Insecure cookie configuration is not allowed in production.');
        }

        $secure = $appEnvironment === 'production'
            || $https
            || $secureOverride === 'true'
            || $sameSite === 'None';

        return [
            'lifetime' => 0,
            'path' => $path,
            'domain' => $domain,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => $sameSite
        ];
    }

    /** Configure and start the shared PHP session once for this request. */
    public static function startSession(): void
    {
        self::startNamedSession(self::sessionName(), false);
    }

    /** Start the isolated local Microsoft profile cookie namespace. */
    public static function startLocalProfileSession(): void
    {
        if (
            self::env('APP_ENV', 'production') !== 'local' ||
            self::env('ACCOUNT_PROFILE_LOCAL_M365_ENABLED', 'false') !== 'true'
        ) {
            throw new LogicException('Local Microsoft profile sessions are disabled.');
        }

        self::startNamedSession(self::localProfileSessionName(), true);
    }

    private static function startNamedSession(string $name, bool $requireMatchingActiveSession): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            if ($requireMatchingActiveSession && session_name() !== $name) {
                throw new LogicException('A different session namespace is already active.');
            }
            return;
        }

        if (session_status() !== PHP_SESSION_NONE) {
            throw new RuntimeException('PHP sessions are not available.');
        }

        if (headers_sent()) {
            throw new RuntimeException('Session cannot start after response output.');
        }

        session_name($name);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', (string) self::sessionGcMaxLifetime());

        if (ini_get('session.use_cookies') !== '1') {
            throw new RuntimeException('Session cookies are not enabled.');
        }

        if (!session_set_cookie_params(self::cookieOptions())) {
            throw new RuntimeException('Unable to configure authentication cookie.');
        }

        if (!session_start()) {
            throw new RuntimeException('Unable to start authentication session.');
        }
    }

    public static function csrfHeaderName(): string
    {
        $name = self::env('AUTH_CSRF_HEADER', 'X-CSRF-Token');

        return $name !== null && preg_match('/^[A-Za-z0-9-]{1,64}$/', $name)
            ? $name
            : 'X-CSRF-Token';
    }

    public static function sessionGcMaxLifetime(): int
    {
        return max(
            self::sessionIdleTimeout(),
            self::sessionAbsoluteTimeout(),
            self::preAuthTimeout()
        );
    }

    public static function sessionIdleExpiresAt(int $now, int $absoluteExpiresAt): int
    {
        $idleTimeout = self::sessionIdleTimeout();
        return $idleTimeout === 0
            ? $absoluteExpiresAt
            : min($now + $idleTimeout, $absoluteExpiresAt);
    }
}
