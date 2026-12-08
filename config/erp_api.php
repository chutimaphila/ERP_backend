<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

class ErpApiConfig
{
    public static function getAppEnvironment(): string
    {
        $environment = $_ENV['APP_ENV'] ?? 'production';
        if (!is_string($environment) || !in_array($environment, ['local', 'production'], true)) {
            throw new InvalidArgumentException('Invalid configuration: APP_ENV.');
        }

        return $environment;
    }

    public static function getBaseUrl(): string
    {
        $url = $_ENV['ERP_API_BASE_URL'] ?? null;
        if (!is_string($url) || trim($url) !== $url || !self::isHttpsOrigin($url)) {
            throw new InvalidArgumentException('Invalid or missing configuration: ERP_API_BASE_URL.');
        }

        return rtrim($url, '/');
    }

    public static function getTimeout(): int
    {
        $value = $_ENV['ERP_API_TIMEOUT'] ?? '15';
        if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,2}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid configuration: ERP_API_TIMEOUT.');
        }

        $timeout = (int) $value;
        if ($timeout > 300) {
            throw new InvalidArgumentException('Invalid configuration: ERP_API_TIMEOUT.');
        }

        return $timeout;
    }

    public static function getFrontendUrl(): string
    {
        $environment = self::getAppEnvironment();
        $url = $_ENV['FRONTEND_URL'] ?? ($environment === 'local' ? 'http://localhost:3000' : null);
        if (!is_string($url) || trim($url) !== $url || !self::isFrontendOrigin($url, $environment)) {
            throw new InvalidArgumentException('Invalid or missing configuration: FRONTEND_URL.');
        }

        return rtrim($url, '/');
    }

    public static function getSessionName(): string
    {
        require_once __DIR__ . '/auth.php';
        return AuthConfig::sessionName();
    }

    public static function getSessionLifetime(): int
    {
        require_once __DIR__ . '/auth.php';
        return AuthConfig::sessionAbsoluteTimeout();
    }

    /** Local account-profile auth must never be enabled outside local development. */
    public static function isLocalMicrosoftProfileEnabled(): bool
    {
        try {
            if (self::getAppEnvironment() !== 'local') {
                return false;
            }
        } catch (InvalidArgumentException $compatException) {
            return false;
        }

        $enabled = $_ENV['ACCOUNT_PROFILE_LOCAL_M365_ENABLED'] ?? 'false';
        return is_string($enabled) && $enabled === 'true';
    }

    private static function isHttpsOrigin(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7f]/', $url) || strpbrk($url, "\\") !== false) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && self::isValidHost((string) ($parts['host'] ?? ''))
            && !self::hasAnyComponent($parts, ['user', 'pass', 'query', 'fragment'])
            && (!isset($parts['path']) || $parts['path'] === '' || $parts['path'] === '/')
            && (!isset($parts['port']) || ($parts['port'] >= 1 && $parts['port'] <= 65535));
    }

    private static function isFrontendOrigin(string $url, string $environment): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7f]/', $url) || strpbrk($url, "\\") !== false) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !self::isValidHost((string) ($parts['host'] ?? ''))) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $secureScheme = $scheme === 'https';
        $normalizedHost = strtolower(trim((string) $parts['host'], '[]'));
        $localHttp = $environment === 'local'
            && $scheme === 'http'
            && in_array($normalizedHost, ['localhost', '127.0.0.1', '::1'], true);

        return ($secureScheme || $localHttp)
            && !self::hasAnyComponent($parts, ['user', 'pass', 'query', 'fragment'])
            && (!isset($parts['path']) || $parts['path'] === '' || $parts['path'] === '/')
            && (!isset($parts['port']) || ($parts['port'] >= 1 && $parts['port'] <= 65535));
    }

    private static function isValidHost(string $host): bool
    {
        $candidate = trim($host, '[]');
        if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        return preg_match(
            '/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*\.?\z/i',
            $host
        ) === 1;
    }

    private static function hasAnyComponent(array $parts, array $names): bool
    {
        foreach ($names as $name) {
            if (array_key_exists($name, $parts)) {
                return true;
            }
        }
        return false;
    }
}
