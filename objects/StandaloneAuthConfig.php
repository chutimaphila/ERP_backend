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

    /** Return the configured eligibility policy; missing configuration always denies access. */
    public static function createEligibilityPolicy(): ErpAccountEligibilityPolicy
    {
        $value = $_ENV['ERP_ACCOUNT_ELIGIBILITY_POLICY'] ?? 'deny_all';
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid ERP account eligibility policy.');
        }

        if ($value === 'deny_all') {
            return new DenyAllErpAccountEligibilityPolicy();
        }
        if ($value === 'mapped_user') {
            return new MappedUserErpAccountEligibilityPolicy();
        }

        throw new InvalidArgumentException('Invalid ERP account eligibility policy.');
    }

    /** Validate everything required before serving any standalone auth endpoint. */
    public static function assertAvailable(): void
    {
        if (!self::isEnabled()) {
            throw new LogicException('Standalone ERP authentication is disabled.');
        }
        // Validate policy configuration before any Production authentication or protected request.
        self::createEligibilityPolicy();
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

    /** Validate opt-in Local standalone auth without relaxing the Production checks. */
    public static function assertLocalAvailable(): void
    {
        if (ErpApiConfig::getAppEnvironment() !== 'local') {
            throw new LogicException('Local standalone authentication is only available in local development.');
        }
        if (!self::isEnabled()) {
            throw new LogicException('Standalone ERP authentication is disabled.');
        }
        self::createEligibilityPolicy();
        if (!array_key_exists('FRONTEND_URL', $_ENV) || trim((string) $_ENV['FRONTEND_URL']) === '') {
            throw new InvalidArgumentException('Missing required configuration: FRONTEND_URL.');
        }
        ErpApiConfig::getFrontendUrl();
        MicrosoftAuthConfig::fromEnvironment();
        AuthConfig::cookieOptions();
    }
}

/** Account eligibility is checked after server-side Microsoft identity validation and ERP mapping. */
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

/**
 * IT-approved policy option: a uniquely mapped ERP user is eligible.
 * The verified users schema has no status field, so this policy cannot determine whether an
 * account is active or otherwise eligible beyond the validated, unique ERP identity mapping.
 */
final class MappedUserErpAccountEligibilityPolicy implements ErpAccountEligibilityPolicy
{
    public function isEligible(ErpUserPrincipal $principal): bool
    {
        return preg_match('/\\A[1-9][0-9]*\\z/', $principal->userId()) === 1;
    }
}
