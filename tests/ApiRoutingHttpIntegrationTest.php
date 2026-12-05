<?php

declare(strict_types=1);

function apiRoutingAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array{int, string, list<string>} */
function apiRoutingRequest(string $url, string $method = 'GET', array $headers = [], string $body = ''): array
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 3,
    ]]);
    $response = @file_get_contents($url, false, $context);
    apiRoutingAssert(is_string($response), 'Loopback request failed.');
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})/', $header, $matches) === 1) {
            $status = (int) $matches[1];
        }
    }
    return [$status, $response, $http_response_header ?? []];
}

$routes = require __DIR__ . '/../config/api_routes.php';
foreach ($routes as $path => $route) {
    apiRoutingAssert(str_starts_with($path, '/'), 'Route paths must be absolute.');
    apiRoutingAssert(is_file($route['file']), 'Route target is missing for ' . $path . '.');
    apiRoutingAssert(in_array($route['method'], ['GET', 'POST', 'ANY'], true), 'Unexpected method for ' . $path . '.');
}

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
apiRoutingAssert($socket !== false, 'Could not reserve a loopback port.');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int) substr(strrchr((string) $address, ':'), 1);
$sessionDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-api-routing-' . bin2hex(random_bytes(8));
apiRoutingAssert(mkdir($sessionDirectory, 0700), 'Could not create isolated test session directory.');
$command = [PHP_BINARY, '-d', 'display_errors=0', '-d', 'session.save_path=' . $sessionDirectory, '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__), dirname(__DIR__) . '/router.php'];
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
apiRoutingAssert(is_resource($process), 'Could not start PHP built-in server.');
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
    apiRoutingAssert($ready, 'PHP built-in server did not become ready.');

    foreach ([
        '/api/driver/health-check-document?code=synthetic-code',
        '/driver/health-check-document.php?code=synthetic-code',
        '/api/download/employee_profile?profile=synthetic-profile-reference',
        '/api/download/employee_healthcheckup?healthcheck_file=synthetic-health-reference',
        '/api/download/employee_drivinglicense?drivinglicense=000123',
        '/api/download/employee_criminalrecord?criminalrecord_file=KPN006',
        '/api/download/employee_idcard?idcard=000123',
    ] as $path) {
        [$status, $body] = apiRoutingRequest($base . $path);
        apiRoutingAssert($status === 503 && str_contains($body, 'FILE_INTEGRATION_UNAVAILABLE'), 'Canonical/legacy file route did not reach its existing handler: ' . $path . ' (HTTP ' . $status . ', ' . $body . ').');
    }
    [$signatureStatus, $signatureBody, $signatureHeaders] = apiRoutingRequest($base . '/api/user/signature');
    apiRoutingAssert($signatureStatus === 401 && str_contains($signatureBody, 'AUTHENTICATION_REQUIRED'), 'Signature route bypassed its verified Local profile session requirement.');
    apiRoutingAssert(in_array('Cache-Control: no-store, no-cache, must-revalidate', $signatureHeaders, true), 'Signature route omitted no-store response policy.');
    [$signatureWrongMethod] = apiRoutingRequest($base . '/api/user/signature', 'POST');
    apiRoutingAssert($signatureWrongMethod === 405, 'Signature route accepted an unsupported method.');
    [$duplicateStatus] = apiRoutingRequest($base . '/api/driver/health-check-document?code=first&code=second');
    apiRoutingAssert($duplicateStatus === 400, 'Query parameters were not preserved by router dispatch.');

    [$documentStatus, $documentBody] = apiRoutingRequest($base . '/api/driver/document?employeeCode=000123&type=criminalrecord');
    apiRoutingAssert($documentStatus === 503 && str_contains($documentBody, 'FILE_INTEGRATION_UNAVAILABLE'), 'Document endpoint did not use the shared file feature gate.');
    foreach ([
        '/api/download/employee_drivinglicense',
        '/api/download/employee_criminalrecord?drivinglicense=000123',
        '/api/download/employee_idcard',
    ] as $invalidDocumentPath) {
        [$status] = apiRoutingRequest($base . $invalidDocumentPath);
        apiRoutingAssert($status === 400, 'Fixed document route accepted a missing or incorrect query parameter.');
    }

    foreach ([
        '/api/driver-support/driver',
        '/driver-support/driver.php',
    ] as $path) {
        [$status, $body, $headers] = apiRoutingRequest($base . $path . '?EMPLOYEE_CODE=000123');
        apiRoutingAssert($status === 503 && str_contains($body, 'unavailable'), 'Disabled Driver Support route behavior changed: ' . $path . '.');
        apiRoutingAssert(in_array('Cache-Control: no-store', $headers, true), 'Driver Support route lost no-store header.');
    }

    [$challengeStatus, $challengeBody, $challengeHeaders] = apiRoutingRequest(
        $base . '/api/auth/challenge',
        'POST',
        ['Origin: http://localhost:3000', 'Content-Type: application/json'],
        '{}'
    );
    apiRoutingAssert($challengeStatus === 200 && str_contains($challengeBody, 'nonce'), 'Canonical POST route/body handling failed.');
    apiRoutingAssert(count(array_filter($challengeHeaders, static fn(string $h): bool => stripos($h, 'Set-Cookie:') === 0)) > 0, 'Canonical challenge did not preserve session cookie behavior.');

    [$legacyChallengeStatus, $legacyChallengeBody] = apiRoutingRequest(
        $base . '/auth/challenge.php',
        'POST',
        ['Origin: http://localhost:3000', 'Content-Type: application/json'],
        '{}'
    );
    apiRoutingAssert($legacyChallengeStatus === 200 && str_contains($legacyChallengeBody, 'nonce'), 'Legacy POST route compatibility failed.');

    [$wrongMethod] = apiRoutingRequest($base . '/api/driver/read', 'POST', ['Content-Type: application/json'], '{"keyword":"synthetic"}');
    apiRoutingAssert($wrongMethod === 405, 'Known route with unsupported method did not return 405.');
    [$logoutWrongMethod] = apiRoutingRequest($base . '/api/account/logout', 'GET');
    apiRoutingAssert($logoutWrongMethod === 405, 'Account route method contract changed.');

    [$optionsStatus] = apiRoutingRequest($base . '/api/driver/read', 'OPTIONS', ['Origin: http://localhost:3000']);
    apiRoutingAssert($optionsStatus === 204, 'Existing core OPTIONS handling changed.');
    [$supportOptionsStatus] = apiRoutingRequest($base . '/api/driver-support/driver', 'OPTIONS');
    apiRoutingAssert($supportOptionsStatus === 405, 'Driver Support endpoint-owned OPTIONS behavior changed.');

    [$incidentStatus, $incidentBody] = apiRoutingRequest($base . '/download/incident_report.php');
    apiRoutingAssert($incidentStatus === 200 && $incidentBody === '', 'Legacy empty Incident Report placeholder compatibility changed.');

    foreach ([
        '/not-a-route', '/router.php', '/.env', '/config/api_routes.php', '/objects/Driver.php',
        '/middleware/require_session.php', '/tests/ApiRoutingHttpIntegrationTest.php',
        '/docs/api-routing.md', '/vendor/autoload.php', '/runtime/cache/file',
    ] as $path) {
        [$status] = apiRoutingRequest($base . $path);
        apiRoutingAssert($status === 404, 'Non-allowlisted/internal path was accessible: ' . $path . '.');
    }

    echo "API routing HTTP integration tests passed (" . count($routes) . " allowlisted paths checked).\n";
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
