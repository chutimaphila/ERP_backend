<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/microsoft_auth.php';

/** Fail-closed configuration for standalone ERP application authentication. */
final class StandaloneAuthConfig
{
    public static function isEnabled(): bool
    {
        $value = $_ENV['STANDALONE_ERP_AUTH_ENABLED'] ?? 'false';
        return is_string($value) && $value === 'true';
    }

    /** Validate everything required before serving any standalone auth endpoint. */
    public static function assertAvailable(): void
    {
        if (!self::isEnabled()) {
            throw new LogicException('Standalone ERP authentication is disabled.');
        }
        if (ErpApiConfig::getAppEnvironment() !== 'production') {
            throw new LogicException('Standalone ERP authentication is only available in production.');
        }

        // Production config is deployment-specific and must never inherit Local defaults.
        if (!array_key_exists('FRONTEND_URL', $_ENV) || trim((string) $_ENV['FRONTEND_URL']) === '') {
            throw new InvalidArgumentException('Missing required configuration: FRONTEND_URL.');
        }
        ErpApiConfig::getFrontendUrl();
        MicrosoftAuthConfig::fromEnvironment();
        if (AuthConfig::cookieOptions()['secure'] !== true) {
            throw new InvalidArgumentException('Secure Production session cookies are required.');
        }
    }
}

/**
 * Account eligibility is intentionally denied until IT approves a policy
 * backed by an authoritative account eligibility source.
 */
interface ErpAccountEligibilityPolicy
{
    public function isEligible(ErpUserPrincipal $principal): bool;
}

final class DenyAllErpAccountEligibilityPolicy implements ErpAccountEligibilityPolicy
{
    public function isEligible(ErpUserPrincipal $principal): bool
    {
        return false;
    }
}
