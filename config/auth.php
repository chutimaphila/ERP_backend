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
        if (isset($_ENV[$name]) && is_string($_ENV[$name])) {
            return trim($_ENV[$name]);
        }

        $value = getenv($name);

        return $value === false ? $default : trim($value);
    }

    private static function positiveInt(string $name, int $default, int $maximum): int
    {
        $value = self::env($name);

        if ($value === null || $value === '' || !ctype_digit($value)) {
            return $default;
        }

        $parsed = (int) $value;

        return $parsed > 0 ? min($parsed, $maximum) : $default;
    }

    public static function sessionIdleTimeout(): int
    {
        return self::positiveInt('AUTH_SESSION_IDLE_TIMEOUT', 1800, 86400);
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

        if ($name === null || !preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $name)) {
            return 'SAFEOP_SESSION';
        }

        return $name;
    }

    public static function cookieOptions(): array
    {
        $path = self::env('AUTH_COOKIE_PATH', '/');
        if ($path === null || $path === '' || $path[0] !== '/' || preg_match('/[\r\n;]/', $path)) {
            $path = '/';
        }

        $domain = self::env('AUTH_COOKIE_DOMAIN', '');
        if ($domain === null || ($domain !== '' && !preg_match('/^\.?[A-Za-z0-9.-]+$/', $domain))) {
            $domain = '';
        }

        $sameSite = self::env('AUTH_COOKIE_SAMESITE', 'Lax');
        $sameSiteOptions = [
            'lax' => 'Lax',
            'strict' => 'Strict',
            'none' => 'None'
        ];
        $sameSite = $sameSiteOptions[strtolower((string) $sameSite)] ?? 'Lax';

        $https = isset($_SERVER['HTTPS']) && !in_array(
            strtolower((string) $_SERVER['HTTPS']),
            ['', '0', 'off'],
            true
        );
        $secureOverride = strtolower((string) self::env('AUTH_COOKIE_SECURE', 'auto'));
        $secure = $https || $secureOverride === 'true' || $sameSite === 'None';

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
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (session_status() !== PHP_SESSION_NONE) {
            throw new RuntimeException('PHP sessions are not available.');
        }

        if (headers_sent()) {
            throw new RuntimeException('Session cannot start after response output.');
        }

        session_name(self::sessionName());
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
}
