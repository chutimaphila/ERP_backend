<?php

declare(strict_types=1);

function httpSessionAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function httpSessionRequest(string $url, string $method, array &$cookies, ?string $origin = null): array
{
    $headers = ['Accept: application/json'];
    if ($origin !== null) {
        $headers[] = 'Origin: ' . $origin;
    }
    if ($cookies !== []) {
        $parts = [];
        foreach ($cookies as $name => $value) {
            $parts[] = $name . '=' . rawurlencode($value);
        }
        $headers[] = 'Cookie: ' . implode('; ', $parts);
    }
    if ($method === 'POST') {
        $headers[] = 'Content-Length: 0';
    }

    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'ignore_errors' => true,
        'timeout' => 3,
    ]]);
    $body = file_get_contents($url, false, $context);
    $responseHeaders = $http_response_header ?? [];
    httpSessionAssert(is_string($body), 'Loopback HTTP request failed.');

    $status = 0;
    foreach ($responseHeaders as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})/', $header, $matches) === 1) {
            $status = (int) $matches[1];
        }
        if (preg_match('/\ASet-Cookie:\s*([^=;]+)=([^;]*)/i', $header, $matches) === 1) {
            $cookies[$matches[1]] = rawurldecode($matches[2]);
        }
    }

    return ['status' => $status, 'headers' => $responseHeaders, 'body' => $body];
}

$sessionDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-profile-http-' . bin2hex(random_bytes(8));
if (!mkdir($sessionDir, 0700)) {
    throw new RuntimeException('Unable to create isolated HTTP test session directory.');
}

// A stable high loopback port avoids Windows excluded ephemeral port ranges.
$port = 18882;
$router = __DIR__ . '/fixtures/local_profile_session_http_router.php';
$command = [
    PHP_BINARY, '-d', 'session.save_path=' . $sessionDir,
    '-d', 'session.gc_probability=0',
    '-S', '127.0.0.1:' . $port,
    '-t', __DIR__ . '/fixtures',
    $router,
];
$inheritedEnvironment = getenv();
$environment = array_merge(is_array($inheritedEnvironment) ? $inheritedEnvironment : [], $_ENV, [
    'APP_ENV' => 'local',
    'SAFEOP_HTTP_SESSION_TEST' => '1',
    'ACCOUNT_PROFILE_LOCAL_M365_ENABLED' => 'true',
    'SESSION_NAME' => 'SAFEOP_HTTP_ERP',
    'AUTH_LOCAL_PROFILE_SESSION_NAME' => 'SAFEOP_HTTP_PROFILE',
    'AUTH_COOKIE_PATH' => '/',
    'AUTH_COOKIE_DOMAIN' => '',
    'AUTH_COOKIE_SAMESITE' => 'Lax',
    'AUTH_COOKIE_SECURE' => 'false',
    'FRONTEND_URL' => 'http://localhost:3000',
    'ERP_API_BASE_URL' => 'https://erp.example.invalid',
]);
$pipes = [];
$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__ . '/..', $environment);
if (!is_resource($process)) {
    throw new RuntimeException('Unable to start isolated PHP loopback server.');
}
fclose($pipes[0]);
stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);

try {
    $baseUrl = 'http://127.0.0.1:' . $port;
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $probe = @file_get_contents($baseUrl . '/not-found', false, stream_context_create(['http' => ['timeout' => 0.2, 'ignore_errors' => true]]));
        if (is_string($probe)) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        $serverError = stream_get_contents($pipes[2]);
        throw new RuntimeException('Loopback PHP server did not become ready. ' . trim((string) $serverError));
    }

    $cookies = [];
    $challenge = httpSessionRequest($baseUrl . '/auth/challenge.php', 'POST', $cookies, 'http://localhost:3000');
    httpSessionAssert($challenge['status'] === 200, 'Actual authentication challenge did not return HTTP 200.');
    $challengeData = json_decode($challenge['body'], true, 8, JSON_THROW_ON_ERROR);
    httpSessionAssert(
        ($challengeData['status'] ?? null) === 'success' &&
        is_string($challengeData['data']['nonce'] ?? null) &&
        preg_match('/\A[a-f0-9]{64}\z/', $challengeData['data']['nonce']) === 1,
        'Actual authentication challenge did not return a nonce.'
    );
    httpSessionAssert(isset($cookies['SAFEOP_HTTP_PROFILE']), 'Actual challenge did not set the profile cookie.');
    $preauthRestore = httpSessionRequest($baseUrl . '/preauth-restore', 'GET', $cookies);
    $preauthRestoreData = json_decode($preauthRestore['body'], true, 8, JSON_THROW_ON_ERROR);
    httpSessionAssert(
        $preauthRestore['status'] === 200 && $preauthRestoreData['ok'] === true &&
        $preauthRestoreData['session_name'] === 'SAFEOP_HTTP_PROFILE',
        'Actual challenge nonce state did not persist in the selected profile namespace.'
    );

    $rotated = httpSessionRequest($baseUrl . '/rotate', 'POST', $cookies);
    httpSessionAssert($rotated['status'] === 200, 'Profile session rotation did not return HTTP 200.');
    $rotatedData = json_decode($rotated['body'], true, 8, JSON_THROW_ON_ERROR);
    httpSessionAssert($rotatedData['ok'] === true, 'Profile session rotation failed.');
    httpSessionAssert(
        $rotatedData['session_name'] === 'SAFEOP_HTTP_PROFILE',
        'Request selected the wrong session namespace: ' . (string) ($rotatedData['session_name'] ?? '(missing)')
    );
    httpSessionAssert(isset($cookies['SAFEOP_HTTP_PROFILE']), 'Rotated profile cookie was not returned to the client.');
    httpSessionAssert(!isset($cookies['SAFEOP_HTTP_ERP']), 'Local endpoint issued the ERP session cookie.');
    httpSessionAssert($rotatedData['cookie']['path'] === '/', 'Unexpected cookie path.');
    httpSessionAssert($rotatedData['cookie']['domain'] === '', 'Local cookie unexpectedly specifies a domain.');
    httpSessionAssert($rotatedData['cookie']['secure'] === false, 'HTTP local cookie was unexpectedly Secure.');
    httpSessionAssert($rotatedData['cookie']['httponly'] === true, 'Profile cookie is not HttpOnly.');
    httpSessionAssert($rotatedData['cookie']['samesite'] === 'Lax', 'Unexpected SameSite cookie policy.');
    $setCookieHeaders = array_values(array_filter(
        $rotated['headers'],
        static fn(string $header): bool => stripos($header, 'Set-Cookie: SAFEOP_HTTP_PROFILE=') === 0
    ));
    httpSessionAssert(count($setCookieHeaders) === 1, 'Expected exactly one profile Set-Cookie header after rotation.');
    $setCookie = $setCookieHeaders[0];
    httpSessionAssert(stripos($setCookie, 'Path=/') !== false, 'HTTP Set-Cookie omitted its path.');
    httpSessionAssert(stripos($setCookie, 'HttpOnly') !== false, 'HTTP Set-Cookie omitted HttpOnly.');
    httpSessionAssert(stripos($setCookie, 'SameSite=Lax') !== false, 'HTTP Set-Cookie omitted SameSite=Lax.');
    httpSessionAssert(stripos($setCookie, 'Secure') === false, 'HTTP local Set-Cookie unexpectedly has Secure.');
    httpSessionAssert(stripos($setCookie, 'Domain=') === false, 'HTTP local Set-Cookie unexpectedly has Domain.');

    $restored = httpSessionRequest($baseUrl . '/restore', 'GET', $cookies);
    httpSessionAssert($restored['status'] === 200, 'Profile restore did not return HTTP 200.');
    $restoredData = json_decode($restored['body'], true, 8, JSON_THROW_ON_ERROR);
    httpSessionAssert($restoredData['ok'] === true, 'Session data did not persist across HTTP requests.');
    httpSessionAssert($restoredData['local_profile_only'] === true, 'Profile-only request contains ERP auth state.');

    $erpCookies = [];
    $erpStart = httpSessionRequest($baseUrl . '/erp-start', 'POST', $erpCookies);
    httpSessionAssert($erpStart['status'] === 200, 'ERP namespace fixture did not start.');
    $erpStartData = json_decode($erpStart['body'], true, 8, JSON_THROW_ON_ERROR);
    httpSessionAssert($erpStartData['ok'] === true, 'ERP endpoint selected the wrong session namespace.');
    httpSessionAssert(isset($erpCookies['SAFEOP_HTTP_ERP']), 'ERP endpoint did not issue its own cookie.');
    httpSessionAssert(!isset($erpCookies['SAFEOP_HTTP_PROFILE']), 'ERP endpoint issued the profile cookie.');
    $erpRestore = httpSessionRequest($baseUrl . '/erp-restore', 'GET', $erpCookies);
    $erpRestoreData = json_decode($erpRestore['body'], true, 8, JSON_THROW_ON_ERROR);
    httpSessionAssert($erpRestore['status'] === 200 && $erpRestoreData['ok'] === true, 'ERP session did not persist independently.');

    // The local cookie still restores after requests in the ERP namespace.
    $restoredAgain = httpSessionRequest($baseUrl . '/restore', 'GET', $cookies);
    $restoredAgainData = json_decode($restoredAgain['body'], true, 8, JSON_THROW_ON_ERROR);
    httpSessionAssert($restoredAgain['status'] === 200 && $restoredAgainData['ok'] === true, 'ERP requests disturbed the profile session.');

    echo "Local profile HTTP session integration tests passed (cookie rotation, attributes, and cross-request restore).\n";
} finally {
    proc_terminate($process);
    foreach ([1, 2] as $pipeIndex) {
        fclose($pipes[$pipeIndex]);
    }
    proc_close($process);
    foreach (glob($sessionDir . DIRECTORY_SEPARATOR . '*') ?: [] as $sessionFile) {
        if (is_file($sessionFile) && dirname($sessionFile) === $sessionDir) {
            unlink($sessionFile);
        }
    }
    rmdir($sessionDir);
}
