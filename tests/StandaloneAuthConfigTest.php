<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/StandaloneAuthConfig.php';

function standaloneConfigAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$original = $_ENV;
try {
    unset($_ENV['STANDALONE_ERP_AUTH_ENABLED']);
    standaloneConfigAssert(!StandaloneAuthConfig::isEnabled(), 'Standalone authentication did not default to disabled.');
    try {
        StandaloneAuthConfig::assertAvailable();
        throw new RuntimeException('Disabled standalone authentication was available.');
    } catch (LogicException) {
    }

    $_ENV = [
        'APP_ENV' => 'production',
        'STANDALONE_ERP_AUTH_ENABLED' => 'true',
    ];
    try {
        StandaloneAuthConfig::assertAvailable();
        throw new RuntimeException('Incomplete Production authentication configuration was accepted.');
    } catch (InvalidArgumentException) {
    }

    $_ENV['APP_ENV'] = 'local';
    $_ENV['FRONTEND_URL'] = 'http://localhost:3000';
    try {
        StandaloneAuthConfig::assertAvailable();
        throw new RuntimeException('Local mode enabled Production standalone authentication.');
    } catch (LogicException) {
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
    } catch (InvalidArgumentException) {
    }
    $_ENV['AUTH_COOKIE_SECURE'] = 'true';
    StandaloneAuthConfig::assertAvailable();
} finally {
    $_ENV = $original;
}

echo "Standalone auth configuration tests passed.\n";
