<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/**
 * KPN DRIVER partner API (trip management: driver scan times + OP unlock of a missed round).
 * Server-to-server only: the token stays in the Backend .env and never reaches the browser.
 */
final class KpnDriverConfig
{
    public static function isEnabled(): bool
    {
        return ($_ENV['KPN_DRIVER_API_ENABLED'] ?? 'false') === 'true';
    }

    /**
     * Partner API base, including its path, e.g. https://staging.khungpattana.com/kpndriver/api/partner/v1
     */
    public static function getBaseUrl(): string
    {
        $url = $_ENV['KPN_DRIVER_API_BASE_URL'] ?? null;
        if (!is_string($url) || trim($url) !== $url || !self::isHttpsBase($url)) {
            throw new InvalidArgumentException('Invalid or missing configuration: KPN_DRIVER_API_BASE_URL.');
        }

        return rtrim($url, '/');
    }

    public static function getToken(): string
    {
        $token = $_ENV['KPN_DRIVER_API_TOKEN'] ?? null;
        if (!is_string($token) || preg_match('/\A[\x21-\x7e]{32,512}\z/', $token) !== 1) {
            throw new InvalidArgumentException('Invalid or missing configuration: KPN_DRIVER_API_TOKEN.');
        }

        return $token;
    }

    public static function getTimeout(): int
    {
        $value = $_ENV['KPN_DRIVER_API_TIMEOUT'] ?? '15';
        if (!is_string($value) || preg_match('/\A[1-9][0-9]?\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid configuration: KPN_DRIVER_API_TIMEOUT.');
        }

        return (int) $value;
    }

    private static function isHttpsBase(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && ($parts['host'] ?? '') === 'staging.khungpattana.com'
            && ($parts['port'] ?? 443) === 443
            && rtrim($parts['path'] ?? '', '/') === '/kpndriver/api/partner/v1'
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment']);
    }
}
