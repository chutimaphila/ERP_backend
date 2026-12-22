<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/**
 * Outbound notifications to Driver Support (docs/driver-notification-contract.md).
 * Separate from DRIVER_SUPPORT_API_KEY, which Driver Support uses to call ERP.
 */
final class DriverSupportNotifyConfig
{
    public static function isEnabled(): bool
    {
        return ($_ENV['DRIVER_SUPPORT_NOTIFY_ENABLED'] ?? 'false') === 'true';
    }

    /** Full endpoint URL, HTTPS only, e.g. https://driver-support.example/api/erp/notifications */
    public static function getUrl(): string
    {
        $url = $_ENV['DRIVER_SUPPORT_NOTIFY_URL'] ?? null;
        if (!is_string($url) || !self::isHttpsUrl($url)) {
            throw new InvalidArgumentException('Invalid or missing configuration: DRIVER_SUPPORT_NOTIFY_URL.');
        }
        return $url;
    }

    public static function getToken(): string
    {
        $token = $_ENV['DRIVER_SUPPORT_NOTIFY_TOKEN'] ?? null;
        if (!is_string($token) || preg_match('/\A[\x21-\x7e]{32,512}\z/', $token) !== 1) {
            throw new InvalidArgumentException('Invalid or missing configuration: DRIVER_SUPPORT_NOTIFY_TOKEN.');
        }
        return $token;
    }

    /** Short on purpose: the send runs inside the inspection save request. */
    public static function getTimeout(): int
    {
        $value = $_ENV['DRIVER_SUPPORT_NOTIFY_TIMEOUT'] ?? '5';
        if (!is_string($value) || preg_match('/\A[1-9][0-9]?\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid configuration: DRIVER_SUPPORT_NOTIFY_TIMEOUT.');
        }
        return (int) $value;
    }

    public static function isHttpsUrl(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && ($parts['host'] ?? '') !== ''
            // the last path segment becomes the client path, which KpnDriverClient limits to [a-z/-]
            && preg_match('#\A(/[A-Za-z0-9._~-]+)*/[a-z-]+\z#', (string) ($parts['path'] ?? '')) === 1
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment']);
    }
}
