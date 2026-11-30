<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';

function erpConfigAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function erpConfigReject(callable $call, string $key): void
{
    try {
        $call();
    } catch (InvalidArgumentException $exception) {
        erpConfigAssert(str_contains($exception->getMessage(), $key), 'Wrong ERP configuration error.');
        return;
    }
    throw new RuntimeException('Invalid ERP configuration was accepted.');
}

$originalEnvironment = $_ENV;
try {
    $_ENV = array_merge($originalEnvironment, [
        'APP_ENV' => 'local',
        'ERP_API_BASE_URL' => 'https://erp.example.test/',
        'ERP_API_TIMEOUT' => '20',
        'FRONTEND_URL' => 'http://localhost:3000',
        'ACCOUNT_PROFILE_LOCAL_M365_ENABLED' => 'true',
    ]);
    erpConfigAssert(ErpApiConfig::getAppEnvironment() === 'local', 'Local application environment mismatch.');
    erpConfigAssert(ErpApiConfig::getBaseUrl() === 'https://erp.example.test', 'ERP base URL normalization mismatch.');
    erpConfigAssert(ErpApiConfig::getTimeout() === 20, 'ERP timeout parsing mismatch.');
    erpConfigAssert(ErpApiConfig::getFrontendUrl() === 'http://localhost:3000', 'Local frontend origin mismatch.');
    erpConfigAssert(ErpApiConfig::isLocalMicrosoftProfileEnabled(), 'Local profile feature gate did not enable.');

    $_ENV['APP_ENV'] = 'production';
    erpConfigAssert(!ErpApiConfig::isLocalMicrosoftProfileEnabled(), 'Local profile feature enabled in production.');
    erpConfigReject(static fn() => ErpApiConfig::getFrontendUrl(), 'FRONTEND_URL');

    $_ENV['FRONTEND_URL'] = 'https://frontend.example.test';
    erpConfigAssert(ErpApiConfig::getFrontendUrl() === 'https://frontend.example.test', 'Production frontend origin mismatch.');

    foreach ([
        'http://frontend.example.test',
        'https://user:password@frontend.example.test',
        'https://frontend.example.test/path',
        'https://frontend.example.test?x=1',
    ] as $invalidOrigin) {
        $_ENV['FRONTEND_URL'] = $invalidOrigin;
        erpConfigReject(static fn() => ErpApiConfig::getFrontendUrl(), 'FRONTEND_URL');
    }

    $_ENV['ERP_API_BASE_URL'] = 'http://erp.example.test';
    erpConfigReject(static fn() => ErpApiConfig::getBaseUrl(), 'ERP_API_BASE_URL');
    $_ENV['ERP_API_BASE_URL'] = 'https://erp.example.test/path';
    erpConfigReject(static fn() => ErpApiConfig::getBaseUrl(), 'ERP_API_BASE_URL');
    $_ENV['ERP_API_TIMEOUT'] = '301';
    erpConfigReject(static fn() => ErpApiConfig::getTimeout(), 'ERP_API_TIMEOUT');
    $_ENV['APP_ENV'] = 'staging';
    erpConfigReject(static fn() => ErpApiConfig::getAppEnvironment(), 'APP_ENV');
} finally {
    $_ENV = $originalEnvironment;
}

echo "ErpApiConfig tests passed.\n";
