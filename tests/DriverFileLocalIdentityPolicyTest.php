<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/DriverFileLocalIdentityPolicy.php';
require_once __DIR__ . '/../objects/DriverFileEndpoint.php';

function driverFileLocalPolicyAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$originalEnv = $_ENV;
$originalServer = $_SERVER;
$names = ['DRIVER_FILE_LOCAL_M365_TENANT_ID', 'DRIVER_FILE_LOCAL_M365_OBJECT_ID'];
$originalProcess = [];
foreach ($names as $name) {
    $value = getenv($name);
    $originalProcess[$name] = $value === false ? null : $value;
    putenv($name);
}

$tenant = '11111111-1111-4111-8111-111111111111';
$object = '22222222-2222-4222-8222-222222222222';
$identity = ['tenant' => strtoupper($tenant), 'oid' => strtoupper($object)];
try {
    driverFileLocalPolicyAssert(DriverFileEndpoint::isLoopbackAddress('127.0.0.1'), 'IPv4 loopback was rejected.');
    driverFileLocalPolicyAssert(DriverFileEndpoint::isLoopbackAddress('::1'), 'IPv6 loopback was rejected.');
    driverFileLocalPolicyAssert(!DriverFileEndpoint::isLoopbackAddress('192.0.2.10'), 'Non-loopback address was accepted.');

    $_ENV = array_merge($_ENV, [
        'APP_ENV' => 'local',
        'ACCOUNT_PROFILE_LOCAL_M365_ENABLED' => 'true',
        'DRIVER_FILE_LOCAL_M365_TENANT_ID' => $tenant,
        'DRIVER_FILE_LOCAL_M365_OBJECT_ID' => $object,
    ]);
    $_SERVER = array_merge($_SERVER, [
        'APP_ENV' => 'local',
        'ACCOUNT_PROFILE_LOCAL_M365_ENABLED' => 'true',
        'DRIVER_FILE_LOCAL_M365_TENANT_ID' => $tenant,
        'DRIVER_FILE_LOCAL_M365_OBJECT_ID' => $object,
    ]);
    driverFileLocalPolicyAssert(DriverFileLocalIdentityPolicy::localProfileFlowEnabled(), 'Enabled local profile configuration was rejected.');
    driverFileLocalPolicyAssert(DriverFileLocalIdentityPolicy::isConfigured(), 'Valid local allowlist configuration was rejected.');
    driverFileLocalPolicyAssert(DriverFileLocalIdentityPolicy::allows($identity), 'Approved verified tenant/object pair was rejected.');
    driverFileLocalPolicyAssert(!DriverFileLocalIdentityPolicy::allows(['tenant' => $tenant, 'oid' => '33333333-3333-4333-8333-333333333333']), 'Unapproved object ID was accepted.');
    driverFileLocalPolicyAssert(!DriverFileLocalIdentityPolicy::allows(['tenant' => '44444444-4444-4444-8444-444444444444', 'oid' => $object]), 'Unapproved tenant ID was accepted.');
    driverFileLocalPolicyAssert(!DriverFileLocalIdentityPolicy::allows(['tenant' => $tenant]), 'Incomplete verified identity was accepted.');

    $_ENV['DRIVER_FILE_LOCAL_M365_OBJECT_ID'] = '';
    driverFileLocalPolicyAssert(!DriverFileLocalIdentityPolicy::isConfigured(), 'Missing allowlist configuration was considered valid.');
    driverFileLocalPolicyAssert(!DriverFileLocalIdentityPolicy::allows($identity), 'Missing allowlist value was accepted.');
    $_ENV['DRIVER_FILE_LOCAL_M365_OBJECT_ID'] = 'not-a-guid';
    $_SERVER['DRIVER_FILE_LOCAL_M365_OBJECT_ID'] = 'not-a-guid';
    driverFileLocalPolicyAssert(!DriverFileLocalIdentityPolicy::isConfigured(), 'Malformed allowlist configuration was considered valid.');
    driverFileLocalPolicyAssert(!DriverFileLocalIdentityPolicy::allows($identity), 'Malformed allowlist value was accepted.');

    $_ENV['DRIVER_FILE_LOCAL_M365_OBJECT_ID'] = $object;
    $_SERVER['DRIVER_FILE_LOCAL_M365_OBJECT_ID'] = $object;
    $_SERVER['DRIVER_FILE_LOCAL_M365_TENANT_ID'] = '55555555-5555-4555-8555-555555555555';
    driverFileLocalPolicyAssert(!DriverFileLocalIdentityPolicy::allows($identity), 'Conflicting environment sources were accepted.');
    $_SERVER['DRIVER_FILE_LOCAL_M365_TENANT_ID'] = $tenant;
    $_SERVER['APP_ENV'] = 'production';
    driverFileLocalPolicyAssert(!DriverFileLocalIdentityPolicy::localProfileFlowEnabled(), 'Production enabled local profile policy.');
    $_SERVER['APP_ENV'] = 'local';
    $_SERVER['ACCOUNT_PROFILE_LOCAL_M365_ENABLED'] = 'false';
    driverFileLocalPolicyAssert(!DriverFileLocalIdentityPolicy::localProfileFlowEnabled(), 'Disabled local profile authentication was accepted.');
} finally {
    $_ENV = $originalEnv;
    $_SERVER = $originalServer;
    foreach ($originalProcess as $name => $value) putenv($value === null ? $name : $name . '=' . $value);
}

echo "Driver local identity policy tests passed.\n";
