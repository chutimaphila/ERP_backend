<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../middleware/require_vehicle_read_permission.php';

final class VehicleLocalTestResponse extends RuntimeException
{
    public $statusCode;
    public $responseMessage;

    public function __construct(int $statusCode, string $responseMessage)
    {
        $this->statusCode = $statusCode;
        $this->responseMessage = $responseMessage;
        parent::__construct($responseMessage);
    }
}

function sendResponse(int $statusCode, string $status, string $message, $data = null): never
{
    throw new VehicleLocalTestResponse($statusCode, $message);
}

function vehicleLocalAuthAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function vehicleLocalHttpRequest(string $url, array $headers = []): array
{
    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'header' => implode("\r\n", $headers),
        'ignore_errors' => true,
        'timeout' => 3,
    ]]);
    $body = @file_get_contents($url, false, $context);
    vehicleLocalAuthAssert(is_string($body), 'Loopback local authorization request failed.');
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})/', $header, $matches) === 1) {
            $status = (int) $matches[1];
        }
    }
    return [$status, $body, $http_response_header ?? []];
}

function vehicleLocalStartServer(string $sessionDirectory, bool $profileEnabled): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    vehicleLocalAuthAssert($socket !== false, 'Could not reserve a local authorization port.');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr(strrchr((string) $address, ':'), 1);
    $environment = array_merge(getenv() ?: [], [
        'APP_ENV' => 'local',
        'ACCOUNT_PROFILE_LOCAL_M365_ENABLED' => $profileEnabled ? 'true' : 'false',
        'FRONTEND_URL' => 'http://localhost:3000',
        'MICROSOFT_TENANT_ID' => '11111111-1111-4111-8111-111111111111',
        'MICROSOFT_CLIENT_ID' => '33333333-3333-4333-8333-333333333333',
        'SESSION_NAME' => 'VEHICLE_ERP_TEST',
        'AUTH_LOCAL_PROFILE_SESSION_NAME' => 'VEHICLE_PROFILE_TEST',
        'AUTH_COOKIE_SECURE' => 'false',
    ]);
    $command = [
        PHP_BINARY, '-d', 'display_errors=0', '-d', 'session.save_path=' . $sessionDirectory,
        '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__),
        __DIR__ . '/fixtures/vehicle_local_auth_http_router.php',
    ];
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $environment);
    vehicleLocalAuthAssert(is_resource($process), 'Could not start local authorization server.');
    fclose($pipes[0]);
    stream_set_blocking($pipes[2], false);
    $baseUrl = 'http://127.0.0.1:' . $port;
    $ready = false;
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $probe = @file_get_contents($baseUrl . '/missing', false, stream_context_create(['http' => ['timeout' => 0.2, 'ignore_errors' => true]]));
        if (is_string($probe)) { $ready = true; break; }
        usleep(100000);
    }
    vehicleLocalAuthAssert($ready, 'Local authorization server did not become ready.');
    return [$process, $pipes, $baseUrl];
}

function vehicleLocalStopServer($process, array $pipes): void
{
    proc_terminate($process);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
}

$tenant = '11111111-1111-4111-8111-111111111111';
$objectId = '22222222-2222-4222-8222-222222222222';
$identity = ['email' => 'synthetic@example.test', 'tenant' => $tenant, 'oid' => $objectId];
$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');

foreach (['Admin', 'AdminIT', 'Maintenance'] as $role) {
    $profile = resolveVehicleLocalProfile(
        $identity,
        $tenant,
        static function (string $resolvedEmail, string $resolvedObject) use ($role, $identity): array {
            vehicleLocalAuthAssert($resolvedEmail === $identity['email'] && $resolvedObject === $identity['oid'], 'Resolver did not use the trusted session email/object ID mapping.');
            return ['fullname' => null, 'role' => $role, 'posit' => 'Synthetic'];
        }
    );
    vehicleLocalAuthAssert($policy->allows($profile['role'], Permission::VEHICLE_READ), 'Allowed local ERP role was rejected.');
}
foreach (['Safety', 'AdminHR', 'Unknown Role'] as $role) {
    $profile = resolveVehicleLocalProfile(
        $identity,
        $tenant,
        static fn(string $resolvedEmail, string $resolvedObject): array => [
            'fullname' => null, 'role' => $role, 'posit' => 'Synthetic',
        ]
    );
    vehicleLocalAuthAssert(!$policy->allows($profile['role'], Permission::VEHICLE_READ), 'Unapproved local ERP role was granted vehicle.read.');
}
$spoofedIdentity = $identity + ['role' => 'Admin', 'permissions' => [Permission::VEHICLE_READ]];
$spoofedProfile = resolveVehicleLocalProfile(
    $spoofedIdentity,
    $tenant,
    static fn(string $resolvedEmail, string $resolvedObject): array => [
        'fullname' => null, 'role' => 'Safety', 'posit' => 'Synthetic',
    ]
);
vehicleLocalAuthAssert(!$policy->allows($spoofedProfile['role'], Permission::VEHICLE_READ), 'Frontend role data overrode the backend-resolved role.');
foreach ([null, ''] as $missingRole) {
    vehicleLocalAuthAssert(!$policy->allows($missingRole, Permission::VEHICLE_READ), 'Missing backend role was granted vehicle.read.');
}

$originalAppEnvironment = $_ENV['APP_ENV'] ?? null;
$_ENV['APP_ENV'] = 'unsupported';
try {
    requireVehicleReadPermission();
    throw new RuntimeException('Unknown APP_ENV was accepted.');
} catch (VehicleLocalTestResponse $response) {
    vehicleLocalAuthAssert($response->statusCode === 503, 'Unknown APP_ENV did not fail closed with a generic service error.');
} finally {
    if ($originalAppEnvironment === null) unset($_ENV['APP_ENV']);
    else $_ENV['APP_ENV'] = $originalAppEnvironment;
}

$lookupCalled = false;
try {
    resolveVehicleLocalProfile($identity, '99999999-1111-4111-8111-111111111111', static function () use (&$lookupCalled): never {
        $lookupCalled = true;
        throw new RuntimeException('Lookup must not run for an untrusted tenant.');
    });
    throw new RuntimeException('Tenant mismatch was accepted.');
} catch (VehicleLocalIdentityRejected $exception) {
}
vehicleLocalAuthAssert(!$lookupCalled, 'ERP lookup ran before tenant validation.');
try {
    resolveVehicleLocalProfile($identity, $tenant, static function (): never { throw new AccountProfileAmbiguousException('synthetic'); });
    throw new RuntimeException('Ambiguous ERP identity mapping was accepted.');
} catch (VehicleLocalIdentityRejected $exception) {
}
try {
    resolveVehicleLocalProfile($identity, $tenant, static function (): never { throw new AccountProfileNotFoundException('synthetic'); });
    throw new RuntimeException('Missing ERP identity mapping was accepted.');
} catch (VehicleLocalIdentityRejected $exception) {
}
try {
    resolveVehicleLocalProfile($identity, $tenant, static function (): never { throw new AccountProfileLookupException('synthetic backend failure'); });
    throw new RuntimeException('Backend role lookup failure was swallowed.');
} catch (AccountProfileLookupException $exception) {
    vehicleLocalAuthAssert($exception->getMessage() === 'synthetic backend failure', 'Backend lookup failure was transformed.');
}

$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.77';
vehicleLocalAuthAssert(isVehicleLocalLoopbackAddress('127.0.0.1'), 'Loopback REMOTE_ADDR was rejected.');
vehicleLocalAuthAssert(isVehicleLocalLoopbackAddress('::1'), 'IPv6 loopback REMOTE_ADDR was rejected.');
vehicleLocalAuthAssert(!isVehicleLocalLoopbackAddress('203.0.113.77'), 'Non-loopback REMOTE_ADDR was accepted.');
vehicleLocalAuthAssert(!isVehicleLocalLoopbackAddress($_SERVER['HTTP_X_FORWARDED_FOR']), 'Forwarded client header was accepted as loopback proof.');
unset($_SERVER['HTTP_X_FORWARDED_FOR']);

$sessionDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vehicle-local-auth-' . bin2hex(random_bytes(8));
vehicleLocalAuthAssert(mkdir($sessionDirectory, 0700), 'Could not create isolated local authorization session storage.');
try {
    [$localProcess, $localPipes, $localBase] = vehicleLocalStartServer($sessionDirectory, true);
    try {
        [$missingStatus, $missingBody] = vehicleLocalHttpRequest($localBase . '/vehicle');
        vehicleLocalAuthAssert($missingStatus === 401 && str_contains($missingBody, 'AUTHENTICATION_REQUIRED'), 'Missing Local Profile session was not rejected.');
        [$invalidStatus, $invalidBody] = vehicleLocalHttpRequest($localBase . '/vehicle', ['Cookie: VEHICLE_PROFILE_TEST=invalidsessionidentifier000000']);
        vehicleLocalAuthAssert($invalidStatus === 401 && str_contains($invalidBody, 'AUTHENTICATION_REQUIRED'), 'Invalid Local Profile session was not rejected.');
        [$spoofedStatus] = vehicleLocalHttpRequest($localBase . '/vehicle?role=Admin&permission=vehicle.read', [
            'X-Role: Admin', 'X-Permission: vehicle.read', 'X-Forwarded-For: 203.0.113.77',
        ]);
        vehicleLocalAuthAssert($spoofedStatus === 401, 'Client-supplied role/permission or forwarding headers granted access.');
        [$profileStatus, , $profileHeaders] = vehicleLocalHttpRequest($localBase . '/__test/profile?expired=1');
        vehicleLocalAuthAssert($profileStatus === 200, 'Could not establish isolated synthetic Local Profile fixture.');
        $cookieHeaders = array_values(array_filter($profileHeaders, static fn(string $header): bool => stripos($header, 'Set-Cookie: VEHICLE_PROFILE_TEST=') === 0));
        vehicleLocalAuthAssert($cookieHeaders !== [], 'Synthetic profile fixture did not return its isolated cookie.');
        preg_match('/Set-Cookie: VEHICLE_PROFILE_TEST=([^;]+)/i', end($cookieHeaders), $cookieMatch);
        vehicleLocalAuthAssert(isset($cookieMatch[1]), 'Could not extract synthetic profile session identifier.');
        [$expiredStatus, $expiredBody] = vehicleLocalHttpRequest($localBase . '/vehicle', ['Cookie: VEHICLE_PROFILE_TEST=' . $cookieMatch[1]]);
        vehicleLocalAuthAssert($expiredStatus === 401 && str_contains($expiredBody, 'AUTHENTICATION_REQUIRED'), 'Expired Local Profile session was accepted.');

        // Keep the valid profile cookie and session file, then prove the Production guard ignores it.
        [$profileStatus, , $profileHeaders] = vehicleLocalHttpRequest($localBase . '/__test/profile');
        vehicleLocalAuthAssert($profileStatus === 200, 'Could not establish valid Local Profile isolation fixture.');
        $cookieHeaders = array_values(array_filter($profileHeaders, static fn(string $header): bool => stripos($header, 'Set-Cookie: VEHICLE_PROFILE_TEST=') === 0));
        preg_match('/Set-Cookie: VEHICLE_PROFILE_TEST=([^;]+)/i', end($cookieHeaders), $cookieMatch);
        vehicleLocalAuthAssert(isset($cookieMatch[1]), 'Could not extract valid Local Profile cookie.');
    } finally {
        vehicleLocalStopServer($localProcess, $localPipes);
    }

    // Production environment uses the ERP cookie namespace; a valid profile-only cookie cannot authenticate it.
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    vehicleLocalAuthAssert($socket !== false, 'Could not reserve Production isolation test port.');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr(strrchr((string) $address, ':'), 1);
    $environment = array_merge(getenv() ?: [], [
        'APP_ENV' => 'production', 'STANDALONE_ERP_AUTH_ENABLED' => 'true',
        'ERP_ACCOUNT_ELIGIBILITY_POLICY' => 'mapped_user', 'FRONTEND_URL' => 'https://frontend.example.test',
        'MICROSOFT_TENANT_ID' => $tenant, 'MICROSOFT_CLIENT_ID' => '33333333-3333-4333-8333-333333333333',
        'MICROSOFT_JWKS_CACHE_DIR' => sys_get_temp_dir(), 'AUTH_COOKIE_SECURE' => 'true',
        'SESSION_NAME' => 'VEHICLE_PRODUCTION_TEST',
    ]);
    $command = [PHP_BINARY, '-d', 'display_errors=0', '-d', 'session.save_path=' . $sessionDirectory, '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__), __DIR__ . '/fixtures/vehicle_auth_http_router.php'];
    $prodPipes = [];
    $prodProcess = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $prodPipes, dirname(__DIR__), $environment);
    vehicleLocalAuthAssert(is_resource($prodProcess), 'Could not start Production isolation test server.');
    fclose($prodPipes[0]);
    stream_set_blocking($prodPipes[2], false);
    $prodBase = 'http://127.0.0.1:' . $port;
    try {
        $ready = false;
        for ($attempt = 0; $attempt < 40; $attempt++) {
            $probe = @file_get_contents($prodBase . '/probe', false, stream_context_create(['http' => ['timeout' => 0.2, 'ignore_errors' => true]]));
            if (is_string($probe)) { $ready = true; break; }
            usleep(100000);
        }
        vehicleLocalAuthAssert($ready, 'Production isolation test server did not become ready.');
        [$status, $body] = vehicleLocalHttpRequest($prodBase . '/vehicle', ['Cookie: VEHICLE_PROFILE_TEST=' . $cookieMatch[1]]);
        vehicleLocalAuthAssert($status === 401 && str_contains($body, 'AUTHENTICATION_REQUIRED'), 'Local Profile session authenticated a Production Vehicle request.');
    } finally {
        vehicleLocalStopServer($prodProcess, $prodPipes);
    }

    [$disabledProcess, $disabledPipes, $disabledBase] = vehicleLocalStartServer($sessionDirectory, false);
    try {
        [$status, $body] = vehicleLocalHttpRequest($disabledBase . '/vehicle');
        vehicleLocalAuthAssert($status === 503 && str_contains($body, 'VEHICLE_ACCESS_UNAVAILABLE'), 'Disabled Local Profile functionality did not fail closed.');
    } finally {
        vehicleLocalStopServer($disabledProcess, $disabledPipes);
    }
} finally {
    foreach (scandir($sessionDirectory) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..' && is_file($sessionDirectory . DIRECTORY_SEPARATOR . $entry)) {
            unlink($sessionDirectory . DIRECTORY_SEPARATOR . $entry);
        }
    }
    rmdir($sessionDirectory);
}

echo "Vehicle local authorization tests passed.\n";
