<?php

declare(strict_types=1);

function driverAuthHttpAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function driverAuthHttpRequest(string $url): array
{
    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'ignore_errors' => true,
        'timeout' => 3,
    ]]);
    $body = @file_get_contents($url, false, $context);
    driverAuthHttpAssert(is_string($body), 'Loopback HTTP request failed.');
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})/', $header, $matches) === 1) $status = (int) $matches[1];
    }
    return [$status, $body];
}

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
driverAuthHttpAssert($socket !== false, 'Could not reserve a loopback port.');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int) substr(strrchr((string) $address, ':'), 1);
$sessionPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-driver-auth-' . bin2hex(random_bytes(8));
driverAuthHttpAssert(mkdir($sessionPath, 0700), 'Could not create isolated PHP session directory.');
$command = [PHP_BINARY, '-d', 'display_errors=0', '-d', 'session.save_path=' . $sessionPath, '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__), __DIR__ . '/fixtures/driver_auth_http_router.php'];
$environment = array_merge(getenv() ?: [], [
    'APP_ENV' => 'production',
    'STANDALONE_ERP_AUTH_ENABLED' => 'true',
    'DRIVER_FILE_INTEGRATION_ENABLED' => 'true',
    'FRONTEND_URL' => 'https://frontend.example.test',
    'ERP_API_BASE_URL' => 'https://erp.example.test',
    'MICROSOFT_TENANT_ID' => '11111111-1111-4111-8111-111111111111',
    'MICROSOFT_CLIENT_ID' => '22222222-2222-4222-8222-222222222222',
    'MICROSOFT_JWKS_CACHE_DIR' => sys_get_temp_dir(),
    'AUTH_COOKIE_SECURE' => 'true',
    'SESSION_NAME' => 'ERP_DRIVER_AUTH_TEST',
]);
$pipes = [];
$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $environment);
driverAuthHttpAssert(is_resource($process), 'Could not start isolated PHP server.');
fclose($pipes[0]);
stream_set_blocking($pipes[2], false);
$base = 'http://127.0.0.1:' . $port;
try {
    $ready = false;
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $probe = @file_get_contents($base . '/missing-route', false, stream_context_create(['http' => ['timeout' => 0.2, 'ignore_errors' => true]]));
        if (is_string($probe)) { $ready = true; break; }
        usleep(100000);
    }
    driverAuthHttpAssert($ready, 'PHP server did not become ready.');

    foreach ([
        '/api/driver/read?keyword=synthetic',
        '/api/driver/read.php?keyword=synthetic',
        '/driver/read.php?keyword=synthetic',
        '/api/driver/search?keyword=synthetic',
        '/driver/search.php?keyword=synthetic',
        '/api/driver/get?code=synthetic-code',
        '/driver/get.php?code=synthetic-code',
        '/api/driver/document?employeeCode=000123&type=criminalrecord',
        '/api/driver/export?keyword=synthetic',
        '/driver/export.php?keyword=synthetic',
        '/api/driver/profile-image?code=synthetic-code',
        '/driver/health-check-document.php?code=synthetic-code',
    ] as $path) {
        [$status, $body] = driverAuthHttpRequest($base . $path);
        driverAuthHttpAssert($status === 401, 'Unauthenticated Production route did not stop before ERP data/file lookup (' . $path . ', HTTP ' . $status . ', ' . $body . ').');
        driverAuthHttpAssert(strpos($body, 'AUTHENTICATION_REQUIRED') !== false, 'Authentication response code changed for ' . $path . '.');
        driverAuthHttpAssert(strpos($body, 'synthetic-code') === false && strpos($body, 'healthcheck_file') === false, 'Unauthorized response exposed employee data or file reference.');
    }
} finally {
    proc_terminate($process);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    foreach (scandir($sessionPath) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..' && is_file($sessionPath . DIRECTORY_SEPARATOR . $entry)) {
            unlink($sessionPath . DIRECTORY_SEPARATOR . $entry);
        }
    }
    rmdir($sessionPath);
}

echo "Driver API authorization HTTP integration tests passed.\n";
