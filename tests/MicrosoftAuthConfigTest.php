<?php

declare(strict_types=1);
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/microsoft_auth.php';
function mcAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function mcReject(array $environment, string $key, ?string $rejectedValue = null): void
{
    try {
        MicrosoftAuthConfig::fromEnvironment($environment);
    } catch (InvalidArgumentException $exception) {
        mcAssert(str_contains($exception->getMessage(), $key), 'Wrong configuration failure.');
        if ($rejectedValue !== null && $rejectedValue !== '') {
            mcAssert(!str_contains($exception->getMessage(), $rejectedValue), 'Rejected value leaked.');
        }
        return;
    }

    throw new RuntimeException('Invalid configuration was accepted.');
}
$tenantId = 'AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA';
$clientId = 'BBBBBBBB-BBBB-4BBB-8BBB-BBBBBBBBBBBB';
$baseEnvironment = [
    'MICROSOFT_TENANT_ID' => $tenantId,
    'MICROSOFT_CLIENT_ID' => $clientId,
];
$initialSession = $_SESSION ?? null;
$initialSessionStatus = session_status();
$initialSessionId = session_id();
$repositoryRoot = dirname(__DIR__);

$configuration = MicrosoftAuthConfig::fromEnvironment($baseEnvironment);
$normalizedTenantId = strtolower($tenantId);
$normalizedClientId = strtolower($clientId);
mcAssert($configuration->tenantId() === $normalizedTenantId, 'Tenant ID normalization mismatch.');
mcAssert($configuration->clientId() === $normalizedClientId, 'Client ID normalization mismatch.');
mcAssert($configuration->issuer() === "https://login.microsoftonline.com/$normalizedTenantId/v2.0", 'Issuer mismatch.');
mcAssert($configuration->jwksUri() === "https://login.microsoftonline.com/$normalizedTenantId/discovery/v2.0/keys", 'JWKS URI mismatch.');
mcAssert($configuration->audience() === $normalizedClientId, 'Audience mismatch.');
mcAssert($configuration->cacheTtl() === 21600, 'Default cache TTL mismatch.');
mcAssert($configuration->refreshInterval() === 60, 'Default refresh interval mismatch.');
mcAssert($configuration->timeout() === 5, 'Default JWKS timeout mismatch.');
mcAssert($configuration->maxResponseBytes() === 1048576, 'Default response size mismatch.');
mcAssert($configuration->clockSkew() === 60, 'Default clock skew mismatch.');
mcAssert($configuration->maxTokenBytes() === 16384, 'Default token size mismatch.');
mcAssert($configuration->cacheDirectory() === $repositoryRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'microsoft-jwks', 'Default cache directory mismatch.');

$componentCachePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-config-' . bin2hex(random_bytes(8));
$componentEnvironment = $baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => $componentCachePath];
$componentsConfiguration = MicrosoftAuthConfig::fromEnvironment($componentEnvironment);
$provider = $componentsConfiguration->createJwksProvider();
$validator = $componentsConfiguration->createTokenValidator(static fn (): int => 1700000000);
mcAssert($provider instanceof MicrosoftJwksProvider, 'Provider construction failed.');
mcAssert($validator instanceof MicrosoftIdTokenValidator, 'Validator construction failed.');
mcAssert(!file_exists($componentCachePath), 'Component construction created a cache path.');
mcAssert(($_SESSION ?? null) === $initialSession, 'Session data changed.');
mcAssert(session_status() === $initialSessionStatus, 'Session status changed.');
mcAssert(session_id() === $initialSessionId, 'Session ID changed.');

$overrideEnvironment = $baseEnvironment + [
    'MICROSOFT_JWKS_CACHE_TTL' => '300',
    'MICROSOFT_JWKS_REFRESH_INTERVAL' => '30',
    'MICROSOFT_JWKS_TIMEOUT' => '10',
    'MICROSOFT_JWKS_MAX_RESPONSE_BYTES' => '2048',
    'MICROSOFT_CLOCK_SKEW' => '0',
    'MICROSOFT_MAX_TOKEN_BYTES' => '1024',
    'MICROSOFT_JWKS_CACHE_DIR' => 'storage/custom-cache',
];
$overrideConfiguration = MicrosoftAuthConfig::fromEnvironment($overrideEnvironment);
mcAssert($overrideConfiguration->cacheTtl() === 300, 'Cache TTL override mismatch.');
mcAssert($overrideConfiguration->refreshInterval() === 30, 'Refresh interval override mismatch.');
mcAssert($overrideConfiguration->timeout() === 10, 'Timeout override mismatch.');
mcAssert($overrideConfiguration->maxResponseBytes() === 2048, 'Response size override mismatch.');
mcAssert($overrideConfiguration->clockSkew() === 0, 'Clock skew override mismatch.');
mcAssert($overrideConfiguration->maxTokenBytes() === 1024, 'Token size override mismatch.');
mcAssert($overrideConfiguration->cacheDirectory() === dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'custom-cache', 'Cache directory override mismatch.');
foreach (['MICROSOFT_TENANT_ID', 'MICROSOFT_CLIENT_ID'] as $identifierKey) {
    $validIdentifier = $identifierKey === 'MICROSOFT_TENANT_ID' ? $tenantId : $clientId;
    $missingEnvironment = $baseEnvironment;
    unset($missingEnvironment[$identifierKey]);
    mcReject($missingEnvironment, $identifierKey);

    $emptyEnvironment = $baseEnvironment;
    $emptyEnvironment[$identifierKey] = '';
    mcReject($emptyEnvironment, $identifierKey);

    foreach (["{$validIdentifier}\n", "{$validIdentifier}\r", "{$validIdentifier}x"] as $invalidIdentifier) {
        $invalidEnvironment = $baseEnvironment;
        $invalidEnvironment[$identifierKey] = $invalidIdentifier;
        mcReject($invalidEnvironment, $identifierKey, $invalidIdentifier);
    }
}

foreach (['common', 'organizations', 'consumers', 'bad-guid', 'secret-synthetic-value'] as $invalidIdentifier) {
    $invalidEnvironment = $baseEnvironment;
    $invalidEnvironment['MICROSOFT_TENANT_ID'] = $invalidIdentifier;
    mcReject($invalidEnvironment, 'MICROSOFT_TENANT_ID', $invalidIdentifier);
}

$invalidNumericValues = [
    'MICROSOFT_JWKS_CACHE_TTL' => ['1e3', '0', '99999999999', 'bad', "21600\n"],
    'MICROSOFT_JWKS_REFRESH_INTERVAL' => ['-1', '0', '1.5', "60\n"],
    'MICROSOFT_JWKS_TIMEOUT' => ['31', '2e1', "5\n"],
    'MICROSOFT_JWKS_MAX_RESPONSE_BYTES' => ['100', '99999999999', "1048576\n"],
    'MICROSOFT_CLOCK_SKEW' => ['-1', '301', "60\n"],
    'MICROSOFT_MAX_TOKEN_BYTES' => ['1023', '65537', "16384\n"],
];
foreach ($invalidNumericValues as $configurationKey => $values) {
    foreach ($values as $invalidValue) {
        $invalidEnvironment = $baseEnvironment;
        $invalidEnvironment[$configurationKey] = $invalidValue;
        mcReject($invalidEnvironment, $configurationKey, $invalidValue);
    }
}

$invalidRelationshipEnvironment = $baseEnvironment + [
    'MICROSOFT_JWKS_CACHE_TTL' => '10',
    'MICROSOFT_JWKS_REFRESH_INTERVAL' => '20',
];
mcReject($invalidRelationshipEnvironment, 'MICROSOFT_JWKS_CACHE_TTL');

// Cache paths are validated lexically; configuration loading must not create them.
$relativePath = 'storage/c2-path-test-' . bin2hex(random_bytes(8));
$expectedRelativePath = $repositoryRoot . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath);
mcAssert(!file_exists($expectedRelativePath), 'Unique test cache path already exists.');

$originalWorkingDirectory = getcwd();
try {
    chdir(sys_get_temp_dir());
    $relativeEnvironment = $baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => $relativePath];
    $relativeConfiguration = MicrosoftAuthConfig::fromEnvironment($relativeEnvironment);
} finally {
    chdir($originalWorkingDirectory);
}
mcAssert($relativeConfiguration->cacheDirectory() === $expectedRelativePath, 'Relative path resolution depends on current directory.');
mcAssert(!file_exists($expectedRelativePath), 'Configuration loading created a cache path.');

$windowsNativePath = 'C:\\safeop\\cache';
$windowsForwardPath = 'C:/safeop/cache';
$posixAbsolutePath = '/var/cache/safeop';
if (DIRECTORY_SEPARATOR === '\\') {
    mcAssert(MicrosoftAuthConfig::fromEnvironment($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => $windowsNativePath])->cacheDirectory() === $windowsNativePath, 'Native Windows absolute path rejected or changed.');
    mcAssert(MicrosoftAuthConfig::fromEnvironment($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => $windowsForwardPath])->cacheDirectory() === str_replace('/', DIRECTORY_SEPARATOR, $windowsForwardPath), 'Windows forward-slash absolute path was not normalized.');
    $windowsRelativePath = 'storage\\relative-cache';
    $expectedWindowsRelativePath = $repositoryRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'relative-cache';
    mcAssert(MicrosoftAuthConfig::fromEnvironment($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => $windowsRelativePath])->cacheDirectory() === $expectedWindowsRelativePath, 'Windows relative path separators were not normalized.');
    mcReject($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => $posixAbsolutePath], 'MICROSOFT_JWKS_CACHE_DIR');
    foreach (['\\rooted', '/rooted'] as $rootedWithoutDrive) {
        mcReject($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => $rootedWithoutDrive], 'MICROSOFT_JWKS_CACHE_DIR');
    }
} else {
    mcAssert(MicrosoftAuthConfig::fromEnvironment($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => $posixAbsolutePath])->cacheDirectory() === $posixAbsolutePath, 'Native POSIX absolute path rejected or changed.');
    mcReject($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => $windowsNativePath], 'MICROSOFT_JWKS_CACHE_DIR');
    mcReject($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => $windowsForwardPath], 'MICROSOFT_JWKS_CACHE_DIR');
}

$invalidCachePaths = [
    '',
    '   ',
    "cache\0dir",
    "cache\rdir",
    "cache\ndir",
    "cache\x01dir",
    'https://host/cache',
    'http://host/cache',
    'php://memory',
    'file:///tmp/cache',
    'file:/tmp/cache',
    'C:cache',
    '\\\\server\\share',
    '//server/share',
    '\\\\server/share',
    '\\\\?\\C:\\cache',
    '\\\\.\\device',
    '../outside',
    'cache/../outside',
];
foreach ($invalidCachePaths as $invalidCachePath) {
    mcReject($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => $invalidCachePath], 'MICROSOFT_JWKS_CACHE_DIR', $invalidCachePath);
}

mcReject($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => null], 'MICROSOFT_JWKS_CACHE_DIR');
mcReject($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => 123], 'MICROSOFT_JWKS_CACHE_DIR');
mcReject($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => []], 'MICROSOFT_JWKS_CACHE_DIR');

if (DIRECTORY_SEPARATOR === '\\') {
    foreach (['cache/name.', 'cache/name ', 'cache/name:stream'] as $ambiguousWindowsPath) {
        mcReject($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => $ambiguousWindowsPath], 'MICROSOFT_JWKS_CACHE_DIR', $ambiguousWindowsPath);
    }
} else {
    mcReject($baseEnvironment + ['MICROSOFT_JWKS_CACHE_DIR' => 'relative\\path'], 'MICROSOFT_JWKS_CACHE_DIR');
}

echo "MicrosoftAuthConfig tests passed.\n";
