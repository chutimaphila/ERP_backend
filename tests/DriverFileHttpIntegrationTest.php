<?php

declare(strict_types=1);

function driverFileHttpAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function driverFileHttpCall(string $url, string $method = 'GET'): array
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'ignore_errors' => true,
        'timeout' => 3,
    ]]);
    $body = @file_get_contents($url, false, $context);
    driverFileHttpAssert(is_string($body), 'Loopback HTTP request failed.');
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})/', $header, $matches) === 1) {
            $status = (int) $matches[1];
        }
    }
    return [$status, $body, $http_response_header ?? []];
}

function driverFileRunServer(string $environment, string $enabled, callable $assertions, array $extraEnvironment = []): void
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($socket === false) {
        throw new RuntimeException('Could not reserve a loopback port.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr(strrchr((string) $address, ':'), 1);
    $sessionPath = dirname(__DIR__) . '/tests/.runtime-driver-file-' . bin2hex(random_bytes(8));
    if (!mkdir($sessionPath, 0700)) {
        throw new RuntimeException('Could not create isolated loopback test session directory.');
    }
    $command = [
        PHP_BINARY,
        '-d',
        'session.save_path=' . $sessionPath,
        '-S',
        '127.0.0.1:' . $port,
        '-t',
        dirname(__DIR__),
        __DIR__ . '/fixtures/driver_file_http_router.php',
    ];
    $environmentValues = array_merge(getenv() ?: [], [
        'APP_ENV' => $environment,
        'FRONTEND_URL' => $environment === 'local' ? 'http://localhost:3000' : 'https://frontend.example.test',
        'ERP_API_BASE_URL' => 'https://kpattgroup.com',
        'DRIVER_FILE_INTEGRATION_ENABLED' => $enabled,
    ], $extraEnvironment);
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $environmentValues);
    if (!is_resource($process)) {
        rmdir($sessionPath);
        throw new RuntimeException('Could not start the loopback PHP server.');
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[2], false);
    $base = 'http://127.0.0.1:' . $port;
    try {
        $ready = false;
        for ($attempt = 0; $attempt < 40; $attempt++) {
            $probe = @file_get_contents($base . '/probe', false, stream_context_create(['http' => ['timeout' => 0.2, 'ignore_errors' => true]]));
            if (is_string($probe)) {
                $ready = true;
                break;
            }
            usleep(100000);
        }
        if (!$ready) {
            throw new RuntimeException('Loopback PHP server did not become ready.');
        }
        $assertions($base);
    } finally {
        proc_terminate($process);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $entries = scandir($sessionPath);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $temporaryFile = $sessionPath . DIRECTORY_SEPARATOR . $entry;
                    if (is_file($temporaryFile)) {
                        unlink($temporaryFile);
                    }
                }
            }
        }
        rmdir($sessionPath);
    }
}

driverFileRunServer('production', 'false', static function (string $base): void {
    [$status, $body, $headers] = driverFileHttpCall($base . '/driver/health-check-document.php?code=synthetic-code');
    driverFileHttpAssert($status === 503, 'Disabled production endpoint was not unavailable (HTTP ' . $status . ', body=' . $body . ').');
    driverFileHttpAssert(strpos($body, 'FILE_INTEGRATION_UNAVAILABLE') !== false, 'Disabled response code changed.');
    driverFileHttpAssert(strpos($body, 'synthetic-code') === false && strpos($body, 'healthcheck_file') === false, 'Endpoint response leaked driver/file reference details.');
    driverFileHttpAssert(in_array('Cache-Control: private, no-store', $headers, true), 'Error response omitted no-store.');

    [$enabledStatus] = driverFileHttpCall($base . '/driver/profile-image.php?code=synthetic-code');
    driverFileHttpAssert($enabledStatus === 503, 'Production file access was enabled by the default configuration.');

    [$duplicateStatus] = driverFileHttpCall($base . '/driver/profile-image.php?code=first&code=second');
    driverFileHttpAssert($duplicateStatus === 400, 'Duplicate CODE parameter was not rejected.');
    [$aliasStatus] = driverFileHttpCall($base . '/driver/profile-image.php?co.de=first');
    driverFileHttpAssert($aliasStatus === 400, 'Noncanonical CODE alias was not rejected.');
    [$methodStatus] = driverFileHttpCall($base . '/driver/profile-image.php?code=synthetic-code', 'POST');
    driverFileHttpAssert($methodStatus === 405, 'Non-GET request was not rejected.');
});

driverFileRunServer('production', 'false', static function (string $base): void {
    foreach ([
        '/api/driver/health-check-document?code=synthetic-code&__synthetic=1',
        '/driver/health-check-document.php?code=synthetic-code&__synthetic=1',
    ] as $path) {
        [$status, $body, $headers] = driverFileHttpCall($base . $path);
        driverFileHttpAssert($status === 200 && strpos($body, '%PDF-1.4') === 0, 'Synthetic binary route response failed for ' . $path . '.');
        driverFileHttpAssert(in_array('Content-Type: application/pdf', $headers, true), 'Synthetic route omitted PDF content type.');
        driverFileHttpAssert(in_array('Cache-Control: private, no-store', $headers, true), 'Synthetic route omitted private no-store.');
    }
});

driverFileRunServer('production', 'true', static function (string $base): void {
    [$status] = driverFileHttpCall($base . '/driver/health-check-document.php?code=synthetic-code');
    driverFileHttpAssert($status === 503, 'Production file endpoint opened before auth integration.');
});

driverFileRunServer('production', 'true', static function (string $base): void {
    foreach ([
        '/api/driver/profile-image?code=synthetic-code',
        '/driver/health-check-document.php?code=synthetic-code',
    ] as $path) {
        [$status, $body] = driverFileHttpCall($base . $path);
        driverFileHttpAssert($status === 401, 'Enabled Production file route did not authenticate before lookup (' . $path . ', HTTP ' . $status . ', ' . $body . ').');
        driverFileHttpAssert(strpos($body, 'synthetic-code') === false && strpos($body, 'healthcheck_file') === false, 'Unauthenticated Production route exposed a file reference.');
    }
}, [
    'STANDALONE_ERP_AUTH_ENABLED' => 'true',
    'MICROSOFT_TENANT_ID' => '11111111-1111-4111-8111-111111111111',
    'MICROSOFT_CLIENT_ID' => '22222222-2222-4222-8222-222222222222',
    'MICROSOFT_JWKS_CACHE_DIR' => sys_get_temp_dir(),
    'AUTH_COOKIE_SECURE' => 'true',
]);

driverFileRunServer('local', 'true', static function (string $base): void {
    [$status, $body] = driverFileHttpCall($base . '/driver/health-check-document.php?code=synthetic-code');
    driverFileHttpAssert($status === 401, 'Local enabled endpoint did not require an ERP-authenticated session (HTTP ' . $status . ', body=' . $body . ').');
    driverFileHttpAssert(strpos($body, 'synthetic-code') === false, 'Unauthorized response leaked CODE.');
}, [
    // Pin the local profile flow so the result does not depend on the checkout's .env.
    'ACCOUNT_PROFILE_LOCAL_M365_ENABLED' => 'true',
    'STANDALONE_ERP_AUTH_ENABLED' => 'false',
]);

driverFileRunServer('local', 'false', static function (string $base): void {
    [$status] = driverFileHttpCall($base . '/driver/health-check-document.php?code=synthetic-code');
    driverFileHttpAssert($status === 503, 'Local file integration was not disabled by default.');
});

driverFileRunServer('production', 'false', static function (string $base): void {
    [$status, $body, $headers] = driverFileHttpCall($base . '/__synthetic/health');
    driverFileHttpAssert($status === 200 && strpos($body, '%PDF-1.4') === 0, 'Synthetic HTTP PDF response failed (HTTP ' . $status . ', bytes=' . strlen($body) . ').');
    driverFileHttpAssert(in_array('Content-Type: application/pdf', $headers, true), 'Binary response MIME header was not set.');
    driverFileHttpAssert(in_array('Content-Disposition: attachment; filename="employee-health-check.pdf"', $headers, true), 'Safe generated filename was not set.');
    driverFileHttpAssert(in_array('Cache-Control: private, no-store', $headers, true), 'Binary response omitted private no-store.');
    driverFileHttpAssert(in_array('X-Content-Type-Options: nosniff', $headers, true), 'Binary response omitted nosniff.');

    $images = [
        'jpeg' => ['image/jpeg', 'employee-profile-image.jpg'],
        'png' => ['image/png', 'employee-profile-image.png'],
        'webp' => ['image/webp', 'employee-profile-image.webp'],
    ];
    foreach ($images as $format => [$mime, $filename]) {
        [$imageStatus, $imageBody, $imageHeaders] = driverFileHttpCall($base . '/__synthetic/profile/' . $format);
        driverFileHttpAssert($imageStatus === 200 && strlen($imageBody) > 12, 'Synthetic image HTTP response failed.');
        driverFileHttpAssert(in_array('Content-Type: ' . $mime, $imageHeaders, true), 'Image MIME header was not set.');
        driverFileHttpAssert(in_array('Content-Disposition: inline; filename="' . $filename . '"', $imageHeaders, true), 'Safe image filename/disposition was not set.');
        driverFileHttpAssert(in_array('Cache-Control: private, no-store', $imageHeaders, true), 'Image response omitted private no-store.');
        driverFileHttpAssert(in_array('X-Content-Type-Options: nosniff', $imageHeaders, true), 'Image response omitted nosniff.');
        $lengthHeader = array_values(array_filter($imageHeaders, static fn(string $header): bool => stripos($header, 'Content-Length:') === 0));
        driverFileHttpAssert($lengthHeader === ['Content-Length: ' . strlen($imageBody)], 'Image content length did not match validated bytes.');
    }
});

echo "Driver file HTTP integration tests passed.\n";
