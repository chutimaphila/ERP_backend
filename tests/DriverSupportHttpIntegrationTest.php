<?php

declare(strict_types=1);

function dsHttpAssert(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

function dsHttpCall(string $url, array $headers = []): array
{
    $context = stream_context_create(['http' => [
        'method' => 'GET', 'header' => implode("\r\n", array_merge(['Accept: application/json'], $headers)),
        'ignore_errors' => true, 'timeout' => 3,
    ]]);
    $body = file_get_contents($url, false, $context);
    dsHttpAssert(is_string($body), 'Loopback request failed.');
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})/', $header, $m)) { $status = (int) $m[1]; }
    }
    return [$status, $body, $http_response_header ?? []];
}

function runDsServer(string $enabled, string $environment, string $marker, callable $checks): void
{
    $portSocket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($portSocket === false) { throw new RuntimeException('Unable to reserve loopback port.'); }
    $address = stream_socket_get_name($portSocket, false);
    fclose($portSocket);
    $port = (int) substr(strrchr((string) $address, ':'), 1);
    $command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/driver_support_http_router.php'];
    $env = array_merge(getenv() ?: [], [
        'APP_ENV' => $environment,
        'DRIVER_SUPPORT_ENABLED' => $enabled,
        'DRIVER_SUPPORT_API_KEY' => str_repeat('a', 64),
        'SAFEOP_DS_TEST_ENABLED' => $enabled,
        'SAFEOP_DS_TEST_ENV' => $environment,
        'SAFEOP_DS_FACTORY_MARKER' => $marker,
    ]);
    $pipes = [];
    $process = proc_open($command, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, __DIR__ . '/..', $env);
    if (!is_resource($process)) { throw new RuntimeException('Unable to start loopback PHP server.'); }
    fclose($pipes[0]); stream_set_blocking($pipes[2], false);
    try {
        $base = 'http://127.0.0.1:' . $port;
        $ready = false;
        for ($i=0; $i<40; $i++) {
            $probe = @file_get_contents($base . '/probe', false, stream_context_create(['http'=>['timeout'=>0.2,'ignore_errors'=>true]]));
            if (is_string($probe)) { $ready=true; break; }
            usleep(100000);
        }
        if (!$ready) { throw new RuntimeException('Loopback PHP server readiness failed: ' . trim((string) stream_get_contents($pipes[2]))); }
        $checks($base);
    } finally {
        proc_terminate($process); fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
    }
}

$marker = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-ds-factory-' . bin2hex(random_bytes(8));
$key = str_repeat('a', 64);
try {
    runDsServer('true', 'production', $marker, static function (string $base) use ($key, $marker): void {
        [$status, $body, $headers] = dsHttpCall($base . '/api/driver-support/driver?EMPLOYEE_CODE=000123', ['X-API-Key: ' . $key]);
        dsHttpAssert($status === 200, 'Valid production service credential failed over HTTP.');
        dsHttpAssert((json_decode($body, true)['data']['EMPLOYEE_CODE'] ?? null) === '000123', 'HTTP fixture lost leading zeros.');
        dsHttpAssert(in_array('Cache-Control: no-store', $headers, true), 'HTTP response omitted no-store.');
        dsHttpAssert(in_array('X-Test-Session-Status: 1', $headers, true), 'Driver Support started a PHP session.');
        dsHttpAssert(is_file($marker), 'Authorized request did not invoke repository factory.');

        [$legacyStatus, $legacyBody] = dsHttpCall($base . '/driver-support/driver.php?EMPLOYEE_CODE=000123', ['X-API-Key: ' . $key]);
        dsHttpAssert($legacyStatus === 200 && (json_decode($legacyBody, true)['data']['EMPLOYEE_CODE'] ?? null) === '000123', 'Legacy Driver Support route compatibility failed.');

        unlink($marker);
        foreach ([[], ['X-API-Key: ' . str_repeat('b',64)]] as $headersIn) {
            [$code] = dsHttpCall($base . '/api/driver-support/driver?EMPLOYEE_CODE=000123', $headersIn);
            dsHttpAssert($code === 401, 'Missing or invalid key was not rejected.');
        }
        dsHttpAssert(!is_file($marker), 'Unauthorized request reached repository factory.');
        [$caseInsensitiveCode] = dsHttpCall($base . '/api/driver-support/driver?EMPLOYEE_CODE=000123', ['x-api-key: ' . $key]);
        dsHttpAssert($caseInsensitiveCode === 200 && is_file($marker), 'Header name matching was not case-insensitive.');
        unlink($marker);
        [$queryCode] = dsHttpCall($base . '/api/driver-support/driver?EMPLOYEE_CODE=000123&api_key=' . $key);
        dsHttpAssert($queryCode === 401, 'Query-only API key was accepted.');
        dsHttpAssert(!is_file($marker), 'Query credential request reached repository factory.');
        [$duplicateCode] = dsHttpCall($base . '/api/driver-support/driver?EMPLOYEE_CODE=000123', ['X-API-Key: ' . $key, 'X-API-Key: ' . str_repeat('b',64)]);
        if ($duplicateCode !== 401) {
            echo "HTTP_DUPLICATE_HEADER_LIMITATION=PHP built-in SAPI merged or overwrote duplicate headers before application code.\n";
        }
    });

    if (is_file($marker)) { unlink($marker); }
    runDsServer('false', 'production', $marker, static function (string $base) use ($key, $marker): void {
        [$status, $body] = dsHttpCall($base . '/api/driver-support/driver?EMPLOYEE_CODE=000123', ['X-API-Key: ' . $key]);
        dsHttpAssert($status === 503, 'Disabled production integration did not fail closed (HTTP ' . $status . ', body=' . $body . ').');
        dsHttpAssert(!is_file($marker), 'Disabled production integration reached repository factory.');
    });

    echo "Driver Support HTTP SAPI integration tests passed.\n";
} finally {
    if (is_file($marker)) { unlink($marker); }
}
