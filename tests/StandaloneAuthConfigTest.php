<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/StandaloneAuthConfig.php';
require_once __DIR__ . '/../objects/ErpUserPrincipal.php';

function standaloneConfigAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$original = $_ENV;
try {
    unset($_ENV['STANDALONE_ERP_AUTH_ENABLED']);
    standaloneConfigAssert(!StandaloneAuthConfig::isEnabled(), 'Standalone authentication did not default to disabled.');
    unset($_ENV['ERP_ACCOUNT_ELIGIBILITY_POLICY']);
    standaloneConfigAssert(
        StandaloneAuthConfig::createEligibilityPolicy() instanceof DenyAllErpAccountEligibilityPolicy,
        'Missing eligibility policy did not default to deny_all.'
    );
    try {
        StandaloneAuthConfig::assertAvailable();
        throw new RuntimeException('Disabled standalone authentication was available.');
    } catch (LogicException $exception) {
    }

    $_ENV = [
        'APP_ENV' => 'production',
        'STANDALONE_ERP_AUTH_ENABLED' => 'true',
    ];
    try {
        StandaloneAuthConfig::assertAvailable();
        throw new RuntimeException('Incomplete Production authentication configuration was accepted.');
    } catch (InvalidArgumentException $exception) {
    }

    $_ENV['APP_ENV'] = 'local';
    $_ENV['FRONTEND_URL'] = 'http://localhost:3000';
    try {
        StandaloneAuthConfig::assertAvailable();
        throw new RuntimeException('Local mode enabled Production standalone authentication.');
    } catch (LogicException $exception) {
    }

    $_ENV = [
        'APP_ENV' => 'local',
        'STANDALONE_ERP_AUTH_ENABLED' => 'true',
        'ERP_ACCOUNT_ELIGIBILITY_POLICY' => 'mapped_user',
        'FRONTEND_URL' => 'http://localhost:3000',
        'MICROSOFT_TENANT_ID' => '11111111-2222-4333-8444-555555555555',
        'MICROSOFT_CLIENT_ID' => '22222222-3333-4444-8555-666666666666',
        'AUTH_COOKIE_SECURE' => 'false',
    ];
    StandaloneAuthConfig::assertLocalAvailable();
    standaloneConfigAssert(StandaloneAuthConfig::isEnabled(), 'Explicit Local standalone auth enablement was ignored.');
    $_ENV['FRONTEND_URL'] = 'http://dev.example.test';
    try {
        StandaloneAuthConfig::assertLocalAvailable();
        throw new RuntimeException('Non-loopback Local frontend origin was accepted.');
    } catch (InvalidArgumentException $exception) {
    }
    $_ENV['APP_ENV'] = 'production';
    try {
        StandaloneAuthConfig::assertLocalAvailable();
        throw new RuntimeException('Local standalone auth configuration was accepted in Production.');
    } catch (LogicException $exception) {
    }

    $_ENV = [
        'APP_ENV' => 'production',
        'STANDALONE_ERP_AUTH_ENABLED' => 'true',
        'FRONTEND_URL' => 'https://erp.example.test',
        'MICROSOFT_TENANT_ID' => '11111111-2222-4333-8444-555555555555',
        'MICROSOFT_CLIENT_ID' => '22222222-3333-4444-8555-666666666666',
        'MICROSOFT_JWKS_CACHE_DIR' => sys_get_temp_dir(),
        'AUTH_COOKIE_SECURE' => 'false',
    ];
    try {
        StandaloneAuthConfig::assertAvailable();
        throw new RuntimeException('Insecure Production cookie configuration was accepted.');
    } catch (InvalidArgumentException $exception) {
    }
    $_ENV['AUTH_COOKIE_SECURE'] = 'true';
    StandaloneAuthConfig::assertAvailable();

    $_ENV['ERP_ACCOUNT_ELIGIBILITY_POLICY'] = 'deny_all';
    standaloneConfigAssert(StandaloneAuthConfig::createEligibilityPolicy() instanceof DenyAllErpAccountEligibilityPolicy, 'Explicit deny_all policy was not selected.');
    $_ENV['ERP_ACCOUNT_ELIGIBILITY_POLICY'] = 'mapped_user';
    $mappedPolicy = StandaloneAuthConfig::createEligibilityPolicy();
    standaloneConfigAssert($mappedPolicy instanceof MappedUserErpAccountEligibilityPolicy, 'mapped_user policy was not selected.');
    $nonDriver = new ErpUserPrincipal('73', 'Managing Director', '11111111-2222-4333-8444-555555555555', 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee');
    standaloneConfigAssert($mappedPolicy->isEligible($nonDriver), 'Mapped non-driver account was rejected by the eligibility policy.');
    $invalidId = new ErpUserPrincipal('0', 'Safety', '11111111-2222-4333-8444-555555555555', 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee');
    standaloneConfigAssert(!$mappedPolicy->isEligible($invalidId), 'Mapped-user policy accepted a non-positive ERP record ID.');

    foreach (['unsupported', '', 'DENY_ALL', true] as $invalidPolicy) {
        $_ENV['ERP_ACCOUNT_ELIGIBILITY_POLICY'] = $invalidPolicy;
        try {
            StandaloneAuthConfig::createEligibilityPolicy();
            throw new RuntimeException('Invalid eligibility policy was accepted.');
        } catch (InvalidArgumentException $exception) {
        }
    }
    $_ENV['ERP_ACCOUNT_ELIGIBILITY_POLICY'] = 'unsupported';
    try {
        StandaloneAuthConfig::assertAvailable();
        throw new RuntimeException('Production authentication accepted an unsupported eligibility policy.');
    } catch (InvalidArgumentException $exception) {
    }
} finally {
    $_ENV = $original;
}

echo "Standalone auth configuration tests passed.\n";
