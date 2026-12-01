<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../config/auth.php';

/** Shared browser request checks for cookie-authenticated authentication APIs. */
final class AuthRequestSecurity
{
    public static function hasTrustedOrigin(): bool
    {
        return self::normalizeOrigin($_SERVER['HTTP_ORIGIN'] ?? null)
            === self::normalizeOrigin(ErpApiConfig::getFrontendUrl());
    }

    public static function hasJsonContentType(): bool
    {
        return preg_match('/\Aapplication\/json(?:\s*;|\z)/i', trim($_SERVER['CONTENT_TYPE'] ?? '')) === 1;
    }

    public static function submittedCsrfToken(): ?string
    {
        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', AuthConfig::csrfHeaderName()));
        $value = $_SERVER[$serverKey] ?? null;
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function normalizeOrigin($value): ?string
    {
        if (!is_string($value) || $value === '' || trim($value) !== $value) {
            return null;
        }
        $parts = parse_url($value);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
            (isset($parts['path']) && $parts['path'] !== '')) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' ||
            (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))) {
            return null;
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        return $scheme . '://' . $host . ':' . $port;
    }
}
