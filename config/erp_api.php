<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

class ErpApiConfig
{
    public static function getBaseUrl(): string
    {
        return rtrim(
            trim($_ENV['ERP_API_BASE_URL'] ?? ''),
            '/'
        );
    }

    public static function getTimeout(): int
    {
        $timeout = (int) ($_ENV['ERP_API_TIMEOUT'] ?? 15);

        return $timeout > 0 ? $timeout : 15;
    }

    public static function getFrontendUrl(): string
    {
        return rtrim(
            trim($_ENV['FRONTEND_URL'] ?? 'http://localhost:3000'),
            '/'
        );
    }

    public static function getSessionName(): string
    {
        return trim(
            $_ENV['SESSION_NAME'] ?? 'SAFEOP_SESSION'
        );
    }

    public static function getSessionLifetime(): int
    {
        $lifetime = (int) ($_ENV['SESSION_LIFETIME'] ?? 3600);

        return $lifetime > 0 ? $lifetime : 3600;
    }
}
