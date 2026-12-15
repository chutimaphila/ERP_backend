<?php

declare(strict_types=1);

function productionApiAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function productionApiContains(string $haystack, string $needle): bool
{
    return strpos($haystack, $needle) !== false;
}

/** @return array{int, string, list<string>} */
function productionApiRequest(string $url, string $method = 'GET', array $headers = [], string $body = ''): array
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 3,
    ]]);
    $response = @file_get_contents($url, false, $context);
    productionApiAssert(is_string($response), 'Loopback request failed.');
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})/', $header, $matches) === 1) {
            $status = (int) $matches[1];
        }
    }
    return [$status, $response, $http_response_header ?? []];
}

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
productionApiAssert($socket !== false, 'Could not reserve a loopback port.');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int) substr(strrchr((string) $address, ':'), 1);
$sessionDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-production-api-' . bin2hex(random_bytes(8));
productionApiAssert(mkdir($sessionDirectory, 0700), 'Could not create an isolated session directory.');
$command = [
    PHP_BINARY,
    '-d', 'display_errors=0',
    '-d', 'session.save_path=' . $sessionDirectory,
    '-S', '127.0.0.1:' . $port,
    '-t', dirname(__DIR__),
    __DIR__ . '/fixtures/production_api_http_router.php',
];
$environment = array_merge(getenv() ?: [], [
    'APP_ENV' => 'local',
    'ACCOUNT_PROFILE_LOCAL_M365_ENABLED' => 'true',
    'DRIVER_FILE_INTEGRATION_ENABLED' => 'false',
    'DRIVER_SUPPORT_ENABLED' => 'false',
    'DRIVER_SUPPORT_API_KEY' => '',
    'FRONTEND_URL' => 'http://localhost:3000',
    'ERP_API_BASE_URL' => 'https://erp.example.invalid',
    'MICROSOFT_TENANT_ID' => '11111111-1111-4111-8111-111111111111',
    'MICROSOFT_CLIENT_ID' => '22222222-2222-4222-8222-222222222222',
    'AUTH_COOKIE_SECURE' => 'false',
    'AUTH_COOKIE_PATH' => '/',
    'AUTH_COOKIE_DOMAIN' => '',
    'AUTH_COOKIE_SAMESITE' => 'Lax',
]);
$pipes = [];
$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $environment);
productionApiAssert(is_resource($process), 'Could not start the isolated PHP test server.');
fclose($pipes[0]);
stream_set_blocking($pipes[2], false);
$base = 'http://127.0.0.1:' . $port;

try {
    $ready = false;
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $probe = @file_get_contents($base . '/not-a-route', false, stream_context_create(['http' => ['timeout' => 0.2, 'ignore_errors' => true]]));
        if (is_string($probe)) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    productionApiAssert($ready, 'Isolated PHP test server did not become ready.');

    foreach ([
        '/new-erp/api/driver-support/driver?EMPLOYEE_CODE=000123',
        '/api/driver-support/driver?EMPLOYEE_CODE=000123',
    ] as $path) {
        [$status, $body, $headers] = productionApiRequest($base . $path);
        productionApiAssert($status === 503 && productionApiContains($body, 'unavailable'), 'Production entrypoint did not dispatch an allowlisted API: ' . $path . ' (HTTP ' . $status . ', body=' . $body . ').');
        productionApiAssert(in_array('Cache-Control: no-store', $headers, true), 'Endpoint response headers were not preserved.');
    }

    [$methodStatus, $methodBody, $methodHeaders] = productionApiRequest(
        $base . '/new-erp/api/driver-support/driver',
        'POST',
        ['Content-Type: application/json'],
        '{"EMPLOYEE_CODE":"000123"}'
    );
    productionApiAssert($methodStatus === 405 && productionApiContains($methodBody, 'Method not allowed'), 'Endpoint-owned HTTP method handling changed.');
    productionApiAssert(in_array('Allow: GET', $methodHeaders, true), 'Endpoint-owned Allow header was not preserved.');

    foreach ([
        '/new-erp/api/not-allowlisted',
        '/new-erp/api/../config/api_routes.php',
        '/new-erp/api/__test/outside',
        '/new-erp/driver/read.php',
        '/production_api.php',
        '/.env',
    ] as $path) {
        [$status, $body] = productionApiRequest($base . $path);
        productionApiAssert($status === 404 && productionApiContains($body, 'Not found'), 'Production entrypoint exposed a non-allowlisted path: ' . $path);
    }

    [$echoStatus, $echoBody] = productionApiRequest(
        $base . '/new-erp/api/__test/echo?sample=value',
        'POST',
        ['Content-Type: application/json', 'Authorization: Bearer synthetic-token'],
        '{"sample":"body"}'
    );
    $echoData = json_decode($echoBody, true);
    productionApiAssert(
        $echoStatus === 200 &&
        is_array($echoData) &&
        ($echoData['method'] ?? null) === 'POST' &&
        ($echoData['query']['sample'] ?? null) === 'value' &&
        ($echoData['body'] ?? null) === '{"sample":"body"}' &&
        ($echoData['authorization'] ?? null) === 'Bearer synthetic-token',
        'Production dispatch changed the method, query, body, or Authorization header.'
    );

    [$binaryStatus, $binaryBody, $binaryHeaders] = productionApiRequest($base . '/new-erp/api/__test/binary');
    productionApiAssert(
        $binaryStatus === 206 && $binaryBody === "\x00\x01synthetic\xFE\xFF",
        'Production dispatch changed the binary response status or bytes.'
    );
    productionApiAssert(
        in_array('Content-Type: application/octet-stream', $binaryHeaders, true) &&
        in_array('Cache-Control: private, no-store', $binaryHeaders, true),
        'Production dispatch changed binary response headers.'
    );

    echo "Production API entrypoint HTTP integration tests passed.\n";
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
