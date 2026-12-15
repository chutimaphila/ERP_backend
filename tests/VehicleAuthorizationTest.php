<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

function vehicleAuthorizationAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function vehicleAuthorizationHttpRequest(string $url, array $headers = []): array
{
    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'header' => implode("\r\n", $headers),
        'ignore_errors' => true,
        'timeout' => 3,
    ]]);
    $body = @file_get_contents($url, false, $context);
    vehicleAuthorizationAssert(is_string($body), 'Loopback authorization request failed.');
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})/', $header, $matches) === 1) {
            $status = (int) $matches[1];
        }
    }
    return [$status, $body, $http_response_header ?? []];
}

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
// Mirrors config/authorization.php on main: the nine approved system roles hold vehicle.read and driver.read.
$approvedRoles = ['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'];
foreach ($approvedRoles as $role) {
    vehicleAuthorizationAssert($policy->allows($role, Permission::VEHICLE_READ), $role . ' was denied vehicle.read.');
}
foreach (['Unknown Role', '', null] as $role) {
    vehicleAuthorizationAssert(!$policy->allows($role, Permission::VEHICLE_READ), 'A denied or missing role received vehicle.read.');
}
foreach (['maintenance', ' Maintenance', 'Maintenance '] as $role) {
    vehicleAuthorizationAssert(!$policy->allows($role, Permission::VEHICLE_READ), 'Vehicle authorization stopped using exact role matching.');
}
vehicleAuthorizationAssert(!$policy->allows('Admin', 'vehicle.write'), 'Unknown permission was granted.');

foreach ($approvedRoles as $role) {
    vehicleAuthorizationAssert($policy->allows($role, Permission::DRIVER_READ), $role . ' lost driver.read.');
}
foreach (['Unknown Role', '', null] as $role) {
    vehicleAuthorizationAssert(!$policy->allows($role, Permission::DRIVER_READ), 'An unapproved role gained driver.read.');
}

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
vehicleAuthorizationAssert($socket !== false, 'Could not reserve an authorization test port.');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int) substr(strrchr((string) $address, ':'), 1);
$sessionDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vehicle-auth-' . bin2hex(random_bytes(8));
vehicleAuthorizationAssert(mkdir($sessionDirectory, 0700), 'Could not create isolated authorization session storage.');
$command = [
    PHP_BINARY,
    '-d',
    'display_errors=0',
    '-d',
    'session.save_path=' . $sessionDirectory,
    '-S',
    '127.0.0.1:' . $port,
    '-t',
    dirname(__DIR__),
    __DIR__ . '/fixtures/vehicle_auth_http_router.php',
];
$environment = array_merge(getenv() ?: [], [
    'APP_ENV' => 'production',
    'STANDALONE_ERP_AUTH_ENABLED' => 'true',
    'ERP_ACCOUNT_ELIGIBILITY_POLICY' => 'mapped_user',
    'FRONTEND_URL' => 'https://frontend.example.test',
    'MICROSOFT_TENANT_ID' => '11111111-1111-4111-8111-111111111111',
    'MICROSOFT_CLIENT_ID' => '22222222-2222-4222-8222-222222222222',
    'MICROSOFT_JWKS_CACHE_DIR' => sys_get_temp_dir(),
    'AUTH_COOKIE_SECURE' => 'true',
    'SESSION_NAME' => 'VEHICLE_AUTH_TEST',
]);
$pipes = [];
$process = proc_open(
    $command,
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    dirname(__DIR__),
    $environment
);
vehicleAuthorizationAssert(is_resource($process), 'Could not start isolated authorization server.');
fclose($pipes[0]);
stream_set_blocking($pipes[2], false);
$baseUrl = 'http://127.0.0.1:' . $port;

try {
    $ready = false;
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $probe = @file_get_contents($baseUrl . '/probe', false, stream_context_create(['http' => [
            'timeout' => 0.2,
            'ignore_errors' => true,
        ]]));
        if (is_string($probe)) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    vehicleAuthorizationAssert($ready, 'Authorization test server did not become ready.');

    [$status, $body] = vehicleAuthorizationHttpRequest($baseUrl . '/vehicle');
    vehicleAuthorizationAssert($status === 401 && str_contains($body, 'AUTHENTICATION_REQUIRED'), 'Missing authentication was not rejected with 401.');

    [$invalidStatus, $invalidBody] = vehicleAuthorizationHttpRequest(
        $baseUrl . '/vehicle',
        ['Cookie: VEHICLE_AUTH_TEST=invalidsessionidentifier000000']
    );
    vehicleAuthorizationAssert($invalidStatus === 401 && str_contains($invalidBody, 'AUTHENTICATION_REQUIRED'), 'Invalid session was not rejected with 401.');

    [$spoofedStatus] = vehicleAuthorizationHttpRequest(
        $baseUrl . '/vehicle?role=Admin&permission=vehicle.read',
        ['X-Role: Admin', 'X-Permission: vehicle.read']
    );
    vehicleAuthorizationAssert($spoofedStatus === 401, 'Frontend-supplied role or permission bypassed session authentication.');
} finally {
    proc_terminate($process);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    foreach (scandir($sessionDirectory) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..' && is_file($sessionDirectory . DIRECTORY_SEPARATOR . $entry)) {
            unlink($sessionDirectory . DIRECTORY_SEPARATOR . $entry);
        }
    }
    rmdir($sessionDirectory);
}

echo "Vehicle authorization tests passed.\n";
