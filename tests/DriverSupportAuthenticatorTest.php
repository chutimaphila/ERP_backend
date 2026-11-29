<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/driver_support.php';
require_once __DIR__ . '/../objects/DriverSupportAuthenticator.php';
require_once __DIR__ . '/../objects/DriverSupportServiceAuthorization.php';

function driverSupportAuthAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function driverSupportAuthCase(
    DriverSupportAuthenticator $authenticator,
    array $headers,
    int $expectedStatus,
    string $name
): DriverSupportAuthenticationResult {
    $result = $authenticator->authenticate($headers);
    driverSupportAuthAssert($result->statusCode() === $expectedStatus, $name . ' returned an unexpected status.');
    driverSupportAuthAssert(
        $result->isAuthenticated() === ($expectedStatus === 200),
        $name . ' returned an inconsistent service identity.'
    );
    driverSupportAuthAssert(
        !str_contains($result->message(), 'synthetic') && !str_contains($result->message(), str_repeat('a', 64)),
        $name . ' exposed credential data.'
    );
    return $result;
}

$syntheticKey = str_repeat('a', 64);
$disabled = DriverSupportConfig::fromEnvironment([]);
driverSupportAuthAssert($disabled->status() === 'disabled', 'Integration was not disabled by default.');
$disabledAuth = new DriverSupportAuthenticator($disabled);
driverSupportAuthCase($disabledAuth, ['X-API-Key' => $syntheticKey], 503, 'Disabled integration');

foreach ([
    ['APP_ENV' => 'local', 'DRIVER_SUPPORT_ENABLED' => 'true'],
    ['APP_ENV' => 'local', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => ''],
    ['APP_ENV' => 'local', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => 'malformed'],
    ['APP_ENV' => 'production', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => $syntheticKey],
    ['APP_ENV' => 'development', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => $syntheticKey],
    ['APP_ENV' => 'local', 'DRIVER_SUPPORT_ENABLED' => 'perhaps', 'DRIVER_SUPPORT_API_KEY' => $syntheticKey],
] as $invalidConfiguration) {
    $config = DriverSupportConfig::fromEnvironment($invalidConfiguration);
    driverSupportAuthAssert($config->status() === 'unavailable', 'Invalid or non-local configuration did not fail closed.');
    driverSupportAuthCase(new DriverSupportAuthenticator($config), ['X-API-Key' => $syntheticKey], 503, 'Unavailable configuration');
}

$configurationFor = static fn (array $application, array $process = []): DriverSupportConfig =>
    DriverSupportConfig::fromEnvironment($application, $process);
$environmentCases = [
    [
        ['APP_ENV' => 'local', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => $syntheticKey],
        [],
        'ready',
        'Valid local environment',
    ],
    [
        ['APP_ENV' => 'production', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => $syntheticKey],
        [],
        'unavailable',
        'Production environment',
    ],
    [
        ['APP_ENV' => 'staging', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => $syntheticKey],
        [],
        'unavailable',
        'Staging environment',
    ],
    [
        ['DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => $syntheticKey],
        [],
        'unavailable',
        'Missing environment',
    ],
    [
        ['APP_ENV' => '', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => $syntheticKey],
        [],
        'unavailable',
        'Invalid environment',
    ],
    [
        ['APP_ENV' => 'local', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => $syntheticKey],
        ['APP_ENV' => 'production'],
        'unavailable',
        'Process production with local application configuration',
    ],
    [
        ['APP_ENV' => 'production', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => $syntheticKey],
        ['APP_ENV' => 'local'],
        'unavailable',
        'Process local with production application configuration',
    ],
    [
        ['APP_ENV' => 'local', 'DRIVER_SUPPORT_ENABLED' => 'false', 'DRIVER_SUPPORT_API_KEY' => $syntheticKey],
        [],
        'disabled',
        'Disabled integration',
    ],
    [
        ['APP_ENV' => 'local', 'DRIVER_SUPPORT_ENABLED' => 'true'],
        [],
        'unavailable',
        'Missing configured API key',
    ],
    [
        ['APP_ENV' => 'local', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => 'malformed'],
        [],
        'unavailable',
        'Malformed configured API key',
    ],
];
foreach ($environmentCases as [$applicationEnvironment, $processEnvironment, $expectedStatus, $caseName]) {
    $caseConfig = $configurationFor($applicationEnvironment, $processEnvironment);
    driverSupportAuthAssert(
        $caseConfig->status() === $expectedStatus,
        $caseName . ' resolved to an unexpected configuration status.'
    );
}

$readyConfig = DriverSupportConfig::fromEnvironment([
    'APP_ENV' => 'local',
    'DRIVER_SUPPORT_ENABLED' => 'true',
    'DRIVER_SUPPORT_API_KEY' => $syntheticKey,
]);
driverSupportAuthAssert($readyConfig->status() === 'ready', 'Valid local configuration was rejected.');
$authenticator = new DriverSupportAuthenticator($readyConfig);

foreach ([
    [[], 'Missing request credential'],
    [['X-API-Key' => ''], 'Empty request credential'],
    [['X-API-Key' => str_repeat('b', 64)], 'Incorrect request credential'],
    [['X-API-Key' => 'malformed'], 'Malformed request credential'],
    [['X-API-Key' => str_repeat('A', 64)], 'Wrong credential encoding'],
    [['X-API-Key' => [$syntheticKey]], 'Non-scalar request credential'],
    [['X-API-Key' => $syntheticKey, 'x-api-key' => $syntheticKey], 'Ambiguous duplicate header names'],
    [['Authorization' => 'Bearer ' . $syntheticKey], 'No fallback authorization scheme'],
] as [$headers, $name]) {
    driverSupportAuthCase($authenticator, $headers, 401, $name);
}

$success = driverSupportAuthCase(
    $authenticator,
    ['x-aPi-kEy' => $syntheticKey],
    200,
    'Case-insensitive header name'
);
driverSupportAuthAssert($success->isAuthenticated(), 'Valid credential did not authenticate service.');
$identity = $success->identity();
driverSupportAuthAssert(
    $identity !== null && $identity->serviceId() === DriverSupportServiceIdentity::SERVICE_ID,
    'Authenticated identity was not the dedicated Driver Support service.'
);
driverSupportAuthAssert($identity->factoryScope() === 'all', 'Service identity did not carry the approved all-factory scope.');

$oldGet = $_GET;
$oldHeader = $_SERVER['HTTP_X_API_KEY'] ?? null;
$hadHeader = array_key_exists('HTTP_X_API_KEY', $_SERVER);
$_GET = ['X-API-Key' => $syntheticKey, 'api_key' => $syntheticKey];
unset($_SERVER['HTTP_X_API_KEY']);
try {
    $queryCredential = $authenticator->authenticateFromGlobals();
    driverSupportAuthAssert($queryCredential->statusCode() === 401, 'Query-string credential was accepted.');
} finally {
    $_GET = $oldGet;
    if ($hadHeader) {
        $_SERVER['HTTP_X_API_KEY'] = $oldHeader;
    } else {
        unset($_SERVER['HTTP_X_API_KEY']);
    }
}

$oldHeader = $_SERVER['HTTP_X_API_KEY'] ?? null;
$hadHeader = array_key_exists('HTTP_X_API_KEY', $_SERVER);
$_SERVER['HTTP_X_API_KEY'] = $syntheticKey;
try {
    $serverHeader = $authenticator->authenticateFromGlobals();
    driverSupportAuthAssert($serverHeader->statusCode() === 200, 'SAPI HTTP_X_API_KEY fallback failed.');
} finally {
    if ($hadHeader) {
        $_SERVER['HTTP_X_API_KEY'] = $oldHeader;
    } else {
        unset($_SERVER['HTTP_X_API_KEY']);
    }
}

$authorization = new DriverSupportServiceAuthorization();
foreach ([
    DriverSupportServiceAuthorization::DRIVER_READ,
    DriverSupportServiceAuthorization::VEHICLE_READ,
    DriverSupportServiceAuthorization::VEHICLES_READ,
] as $permission) {
    $result = $authorization->authorize($identity, $permission);
    driverSupportAuthAssert($result->isAuthorized() && $result->statusCode() === 200, 'Approved read permission was denied.');
}
foreach (['driver.read', 'driver.search', 'driver.export', 'driver-support.driver.write', 'unknown.permission'] as $permission) {
    $result = $authorization->authorize($identity, $permission);
    driverSupportAuthAssert(!$result->isAuthorized() && $result->statusCode() === 403, 'Unrelated permission was granted.');
}
driverSupportAuthAssert(DriverSupportServiceIdentity::fromCredential($readyConfig, str_repeat('b', 64)) === null, 'Invalid credential created an authenticated identity.');
driverSupportAuthAssert(!$authorization->permits(null, DriverSupportServiceAuthorization::DRIVER_READ), 'Missing identity was authorized.');

driverSupportAuthAssert(session_status() === PHP_SESSION_NONE, 'Authenticator unexpectedly started a PHP session.');
driverSupportAuthAssert(!isset($_SESSION['auth']['erp_access_token']), 'Authenticator created an ERP token.');
$authSource = file_get_contents(__DIR__ . '/../objects/DriverSupportAuthenticator.php');
driverSupportAuthAssert(is_string($authSource) && !str_contains($authSource, 'AuthSession') && !str_contains($authSource, 'MicrosoftIdTokenValidator'), 'Service auth depends on SAFE-OP or Microsoft authentication.');

echo "Driver Support authenticator tests passed.\n";
