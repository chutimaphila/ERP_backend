<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}

// Pin every application configuration source before bootstrap loads any developer .env file.
$syntheticEnvironment = [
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
];
foreach ($syntheticEnvironment as $name => $value) {
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
    putenv($name . '=' . $value);
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === '/__test/session') {
    require_once __DIR__ . '/../../config/use_local_profile_session.php';
    require_once __DIR__ . '/../../config/core.php';
    require_once __DIR__ . '/../../objects/AuthSession.php';
    require_once __DIR__ . '/../../objects/LocalMicrosoftProfileSession.php';
    require_once __DIR__ . '/../../objects/VerifiedMicrosoftIdentity.php';
    $variant = $_GET['variant'] ?? 'approved';
    $oid = $variant === 'other'
        ? '33333333-3333-4333-8333-333333333333'
        : '22222222-2222-4222-8222-222222222222';
    $nonce = AuthSession::createPreAuthNonce();
    if (!AuthSession::consumePreAuthNonce($nonce)) {
        http_response_code(500);
        exit;
    }
    LocalMicrosoftProfileSession::establish(new VerifiedMicrosoftIdentity([
        'iss' => 'https://issuer.example.test/tenant/v2.0',
        'aud' => 'synthetic-client',
        'tid' => '11111111-1111-4111-8111-111111111111',
        'oid' => $oid,
        'nonce' => $nonce,
        'preferred_username' => 'synthetic@example.test',
        'email' => 'synthetic@example.test',
    ]));
    if ($variant === 'expired') {
        $_SESSION['local_microsoft_profile']['absolute_expires_at'] = time() - 1;
    }
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok' => true, 'profile_key_present' => isset($_SESSION['local_microsoft_profile'])]);
    exit;
}
if ($path === '/__test/session-check') {
    require_once __DIR__ . '/../../config/use_local_profile_session.php';
    require_once __DIR__ . '/../../config/core.php';
    require_once __DIR__ . '/../../objects/LocalMicrosoftProfileSession.php';
    $identity = LocalMicrosoftProfileSession::identity();
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['session_name' => session_name(), 'profile_key_present' => isset($_SESSION['local_microsoft_profile']), 'identity_present' => $identity !== null]);
    exit;
}

if ($path === '/api/account/logout' || $path === '/account/logout.php') {
    require __DIR__ . '/../../account/logout.php';
}

$fileRoutes = [
    '/api/driver/profile-image' => 'profile',
    '/api/download/employee_profile' => 'profile',
    '/driver/profile-image.php' => 'profile',
    '/api/driver/health-check-document' => 'healthcheck',
    '/api/download/employee_healthcheckup' => 'healthcheck',
    '/driver/health-check-document.php' => 'healthcheck',
    '/api/driver/document' => 'document',
    '/api/download/employee_drivinglicense' => 'drivinglicense',
    '/api/download/employee_criminalrecord' => 'criminalrecord',
    '/api/download/employee_idcard' => 'idcard',
];
if (is_string($path) && isset($fileRoutes[$path])) {
    require_once __DIR__ . '/../../config/use_local_profile_session.php';
    require_once __DIR__ . '/../../config/core.php';
    require_once __DIR__ . '/../../objects/DriverFileEndpoint.php';
    require_once __DIR__ . '/synthetic_employee_files.php';
    $marker = getenv('SAFEOP_DRIVER_FILE_TEST_MARKER');
    $resolver = static function (string $kind, string $code) use ($marker): ?string {
        file_put_contents($marker . '.lookup', $kind . ':' . $code . "\n", FILE_APPEND);
        if ($code === 'MISSNG') {
            return null;
        }
        return 'synthetic-reference';
    };
    $factory = static function (string $kind) use ($marker): ErpFileClient {
        $mime = in_array($kind, ['healthcheck', 'criminalrecord'], true) ? 'application/pdf' : 'image/png';
        return new ErpFileClient(static function (string $url, array $options) use ($marker, $mime): array {
            file_put_contents($marker . '.upstream', 'called');
            return [
                'status' => 200,
                'content_type' => $mime,
                'body' => $mime === 'application/pdf' ? safeopSyntheticPdf() : safeopSyntheticImage($mime),
            ];
        });
    };
    DriverFileEndpoint::dispatch($fileRoutes[$path], $resolver, $factory);
}

http_response_code(404);
header('Cache-Control: no-store');
