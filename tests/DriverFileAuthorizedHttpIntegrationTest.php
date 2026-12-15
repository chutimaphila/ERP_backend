<?php

declare(strict_types=1);

function authorizedFileHttpAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function authorizedFileHttpContains(string $haystack, string $needle): bool
{
    return strpos($haystack, $needle) !== false;
}

function authorizedFileHttpRequest(string $url, ?string $cookie = null, string $method = 'GET', array $headers = [], string $requestBody = ''): array
{
    if ($cookie !== null) $headers[] = 'Cookie: ' . $cookie;
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $requestBody,
        'ignore_errors' => true,
        'timeout' => 4,
    ]]);
    $body = @file_get_contents($url, false, $context);
    authorizedFileHttpAssert(is_string($body), 'Loopback HTTP request failed.');
    $responseHeaders = $http_response_header ?? [];
    $status = 0;
    foreach ($responseHeaders as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})/', $header, $matches) === 1) $status = (int) $matches[1];
    }
    return [$status, $body, $responseHeaders];
}

function authorizedFileCookie(array $headers): ?string
{
    $cookie = null;
    foreach ($headers as $header) {
        if (preg_match('/\ASet-Cookie:\s*(SAFEOP_PROFILE_SESSION=[^;]+)/i', $header, $matches) === 1) $cookie = $matches[1];
    }
    return $cookie;
}

$sessionPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-auth-file-' . bin2hex(random_bytes(8));
if (!mkdir($sessionPath, 0700)) throw new RuntimeException('Could not create isolated test session directory.');
$marker = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-file-marker-' . bin2hex(random_bytes(8));
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($socket === false) {
    rmdir($sessionPath);
    throw new RuntimeException('Could not reserve a loopback port.');
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int) substr(strrchr((string) $address, ':'), 1);
$command = [PHP_BINARY, '-d', 'session.save_path=' . $sessionPath, '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__), __DIR__ . '/fixtures/driver_file_authorized_http_router.php'];
$environment = [];
foreach (['PATH', 'SystemRoot', 'SystemDrive', 'WINDIR', 'TEMP', 'TMP', 'ComSpec'] as $name) {
    $value = getenv($name);
    if ($value !== false) $environment[$name] = $value;
}
$environment = array_merge($environment, [
    'APP_ENV' => 'local',
    'FRONTEND_URL' => 'http://localhost:3000',
    'ERP_API_BASE_URL' => 'https://kpattgroup.com',
    'DRIVER_FILE_INTEGRATION_ENABLED' => 'true',
    'ACCOUNT_PROFILE_LOCAL_M365_ENABLED' => 'true',
    'SESSION_NAME' => 'SAFEOP_ERP_TEST',
    'AUTH_LOCAL_PROFILE_SESSION_NAME' => 'SAFEOP_PROFILE_SESSION',
    'AUTH_COOKIE_SECURE' => 'false',
    'DRIVER_FILE_LOCAL_M365_TENANT_ID' => '11111111-1111-4111-8111-111111111111',
    'DRIVER_FILE_LOCAL_M365_OBJECT_ID' => '22222222-2222-4222-8222-222222222222',
    'SAFEOP_DRIVER_FILE_TEST_MARKER' => $marker,
]);
$pipes = [];
$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $environment);
if (!is_resource($process)) {
    rmdir($sessionPath);
    throw new RuntimeException('Could not start loopback PHP server.');
}
fclose($pipes[0]);
stream_set_blocking($pipes[2], false);
$base = 'http://127.0.0.1:' . $port;
$markerFiles = [$marker . '.lookup', $marker . '.upstream'];
try {
    $ready = false;
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $probe = @file_get_contents($base . '/__probe', false, stream_context_create(['http' => ['timeout' => 0.2, 'ignore_errors' => true]]));
        if (is_string($probe)) { $ready = true; break; }
        usleep(100000);
    }
    authorizedFileHttpAssert($ready, 'Loopback PHP server did not start.');

    foreach ([
        '/api/driver/health-check-document?code=EMP001',
        '/api/download/employee_criminalrecord?criminalrecord_file=KPN006',
        '/api/download/employee_drivinglicense?drivinglicense=000123',
        '/api/download/employee_idcard?idcard=000123',
    ] as $protectedPath) {
        [$status] = authorizedFileHttpRequest($base . $protectedPath);
        authorizedFileHttpAssert($status === 401, 'Missing profile session was not rejected for ' . $protectedPath . '.');
    }
    authorizedFileHttpAssert(!file_exists($markerFiles[0]) && !file_exists($markerFiles[1]), 'Unauthenticated request reached reference lookup/upstream.');

    [$loginStatus, $loginBody, $loginHeaders] = authorizedFileHttpRequest($base . '/__test/session?variant=approved');
    authorizedFileHttpAssert($loginStatus === 200 && authorizedFileHttpContains($loginBody, '"profile_key_present":true'), 'Synthetic login did not establish profile state in its request (HTTP ' . $loginStatus . ', ' . $loginBody . ').');
    $cookie = authorizedFileCookie($loginHeaders);
    authorizedFileHttpAssert(is_string($cookie), 'Synthetic profile session cookie was not issued.');
    [$checkStatus, $checkBody] = authorizedFileHttpRequest($base . '/__test/session-check', $cookie);
    authorizedFileHttpAssert($checkStatus === 200 && authorizedFileHttpContains($checkBody, '"identity_present":true'), 'Synthetic profile session did not persist across HTTP requests (HTTP ' . $checkStatus . ', ' . $checkBody . ', cookie=' . substr($cookie, 0, strpos($cookie, '=') ?: 0) . ').');

    foreach ([
        ['/api/driver/health-check-document?code=EMP001', 'application/pdf'],
        ['/api/download/employee_healthcheckup?healthcheck_file=synthetic-health-reference', 'application/pdf'],
        ['/driver/health-check-document.php?code=EMP001', 'application/pdf'],
        ['/api/driver/document?employeeCode=000123&type=criminalrecord', 'application/pdf'],
        ['/api/driver/document?employeeCode=000123&type=drivinglicense', 'image/png'],
        ['/api/download/employee_criminalrecord?criminalrecord_file=KPN006', 'application/pdf'],
        ['/api/download/employee_drivinglicense?drivinglicense=000123', 'image/png'],
        ['/api/download/employee_idcard?idcard=000123', 'image/png'],
        ['/api/download/employee_criminalrecord?criminalrecord_file=MISSNG', 'application/pdf', 404],
        ['/api/download/employee_idcard?idcard=MISSNG', 'image/png', 404],
        ['/api/driver/profile-image?code=EMP001', 'image/png'],
        ['/api/download/employee_profile?profile=synthetic-profile-reference', 'image/png'],
        ['/driver/profile-image.php?code=EMP001', 'image/png'],
    ] as $fileCase) {
        [$path, $mime] = $fileCase;
        $expectedStatus = $fileCase[2] ?? 200;
        [$status, $body, $headers] = authorizedFileHttpRequest($base . $path, $cookie);
        authorizedFileHttpAssert($status === $expectedStatus, 'Authorized local endpoint failed for ' . $path . ' (HTTP ' . $status . ', body=' . $body . ').');
        if ($status === 404) {
            authorizedFileHttpAssert(authorizedFileHttpContains($body, 'FILE_NOT_FOUND'), 'Missing document did not use the existing file-not-found contract.');
            continue;
        }
        authorizedFileHttpAssert(in_array('Content-Type: ' . $mime, $headers, true), 'Synthetic file MIME type mismatch.');
        authorizedFileHttpAssert(in_array('Cache-Control: private, no-store', $headers, true), 'Authorized file response omitted no-store.');
        authorizedFileHttpAssert(in_array('X-Content-Type-Options: nosniff', $headers, true), 'Authorized file response omitted nosniff.');
        authorizedFileHttpAssert($mime === 'application/pdf' ? strpos($body, '%PDF-1.4') === 0 : strpos($body, "\x89PNG") === 0, 'Synthetic binary body was invalid.');
    }
    authorizedFileHttpAssert(file_exists($markerFiles[0]) && file_exists($markerFiles[1]), 'Authorized request did not use the synthetic repository/client.');
    $lookupCalls = file_get_contents($markerFiles[0]);
    authorizedFileHttpAssert(authorizedFileHttpContains($lookupCalls, "criminalrecord:KPN006\n") && authorizedFileHttpContains($lookupCalls, "drivinglicense:000123\n") && authorizedFileHttpContains($lookupCalls, "idcard:000123\n"), 'Fixed document routes did not resolve their expected references using string employee codes.');

    unlink($markerFiles[0]);
    unlink($markerFiles[1]);
    [, , $otherHeaders] = authorizedFileHttpRequest($base . '/__test/session?variant=other');
    $otherCookie = authorizedFileCookie($otherHeaders);
    [$status] = authorizedFileHttpRequest($base . '/api/driver/profile-image?code=EMP001', $otherCookie);
    authorizedFileHttpAssert($status === 403, 'Non-allowlisted profile identity was accepted.');
    [$documentDeniedStatus] = authorizedFileHttpRequest($base . '/api/download/employee_drivinglicense?drivinglicense=000123', $otherCookie);
    authorizedFileHttpAssert($documentDeniedStatus === 403, 'Non-allowlisted identity was accepted by the driving-license route.');
    [$idCardDeniedStatus] = authorizedFileHttpRequest($base . '/api/download/employee_idcard?idcard=000123', $otherCookie);
    authorizedFileHttpAssert($idCardDeniedStatus === 403, 'Non-allowlisted identity was accepted by the ID-card route.');
    authorizedFileHttpAssert(!file_exists($markerFiles[0]) && !file_exists($markerFiles[1]), 'Denied identity reached reference lookup/upstream.');

    [, , $expiredHeaders] = authorizedFileHttpRequest($base . '/__test/session?variant=expired');
    $expiredCookie = authorizedFileCookie($expiredHeaders);
    [$status] = authorizedFileHttpRequest($base . '/api/driver/health-check-document?code=EMP001', $expiredCookie);
    authorizedFileHttpAssert($status === 401, 'Expired profile identity was accepted.');
    authorizedFileHttpAssert(!file_exists($markerFiles[0]) && !file_exists($markerFiles[1]), 'Expired profile reached reference lookup/upstream.');

    [, , $logoutHeaders] = authorizedFileHttpRequest($base . '/__test/session?variant=approved');
    $logoutCookie = authorizedFileCookie($logoutHeaders);
    [$logoutStatus] = authorizedFileHttpRequest($base . '/api/account/logout', $logoutCookie, 'POST', [
        'Origin: http://localhost:3000', 'Content-Type: application/json',
    ], '{}');
    authorizedFileHttpAssert($logoutStatus === 200, 'Local profile logout failed.');
    [$afterLogout] = authorizedFileHttpRequest($base . '/api/driver/profile-image?code=EMP001', $logoutCookie);
    authorizedFileHttpAssert($afterLogout === 401, 'Logout did not invalidate file access.');

    [$spoofStatus] = authorizedFileHttpRequest($base . '/api/driver/profile-image?code=EMP001&oid=22222222-2222-4222-8222-222222222222&tenant=11111111-1111-4111-8111-111111111111');
    authorizedFileHttpAssert($spoofStatus === 400 || $spoofStatus === 401, 'Frontend-supplied identity unexpectedly authorized a request.');
} finally {
    proc_terminate($process);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    foreach ($markerFiles as $file) if (is_file($file)) unlink($file);
    foreach (scandir($sessionPath) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..' && is_file($sessionPath . DIRECTORY_SEPARATOR . $entry)) unlink($sessionPath . DIRECTORY_SEPARATOR . $entry);
    }
    rmdir($sessionPath);
}

echo "Authorized driver file HTTP integration tests passed.\n";
