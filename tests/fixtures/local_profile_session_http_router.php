<?php

declare(strict_types=1);

$action = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (getenv('SAFEOP_HTTP_SESSION_TEST') === '1') {
    // Pin a harmless test configuration before the real dotenv bootstrap loads.
    $_ENV = array_merge($_ENV, [
        'APP_ENV' => 'local',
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
}
if ($action === '/auth/challenge.php') {
    require __DIR__ . '/../../auth/challenge.php';
}
if (str_starts_with((string) $action, '/erp')) {
    require_once __DIR__ . '/../../config/core.php';
} else {
    require_once __DIR__ . '/../../config/use_local_profile_session.php';
    require_once __DIR__ . '/../../config/core.php';
}

header('Cache-Control: no-store');

if ($action === '/erp-start' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['erp_http_probe'] = 'separate';
    echo json_encode(['ok' => session_name() === AuthConfig::sessionName()], JSON_THROW_ON_ERROR);
    exit;
}
if ($action === '/erp-restore' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode([
        'ok' => ($_SESSION['erp_http_probe'] ?? null) === 'separate',
        'session_name' => session_name(),
    ], JSON_THROW_ON_ERROR);
    exit;
}

if ($action === '/rotate' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (session_name() !== AuthConfig::localProfileSessionName()) {
        http_response_code(500);
        echo '{"ok":false}';
        exit;
    }
    if (!@session_regenerate_id(true)) {
        http_response_code(500);
        echo '{"ok":false}';
        exit;
    }
    $_SESSION = ['http_integration_probe' => 'persisted'];
    echo json_encode([
        'ok' => true,
        'session_name' => session_name(),
        'cookie' => session_get_cookie_params(),
    ], JSON_THROW_ON_ERROR);
    exit;
}

if ($action === '/restore' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode([
        'ok' => ($_SESSION['http_integration_probe'] ?? null) === 'persisted',
        'session_name' => session_name(),
        'local_profile_only' => !isset($_SESSION['auth']),
    ], JSON_THROW_ON_ERROR);
    exit;
}

if ($action === '/preauth-restore' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    require_once __DIR__ . '/../../objects/AuthSession.php';
    echo json_encode([
        'ok' => AuthSession::isPreAuthSessionValid(),
        'session_name' => session_name(),
    ], JSON_THROW_ON_ERROR);
    exit;
}

http_response_code(404);
echo '{"ok":false}';
