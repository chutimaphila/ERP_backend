<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}

foreach ([
    'APP_ENV', 'ACCOUNT_PROFILE_LOCAL_M365_ENABLED', 'FRONTEND_URL',
    'MICROSOFT_TENANT_ID', 'MICROSOFT_CLIENT_ID', 'SESSION_NAME',
    'AUTH_LOCAL_PROFILE_SESSION_NAME', 'AUTH_COOKIE_SECURE',
] as $name) {
    $value = getenv($name);
    if ($value !== false) {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv($name . '=' . $value);
    }
}

require_once __DIR__ . '/../../config/use_local_profile_session.php';
require_once __DIR__ . '/../../config/core.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === '/__test/profile') {
    require_once __DIR__ . '/../../objects/AuthSession.php';
    require_once __DIR__ . '/../../objects/LocalMicrosoftProfileSession.php';
    require_once __DIR__ . '/../../objects/VerifiedMicrosoftIdentity.php';
    $nonce = AuthSession::createPreAuthNonce();
    if (!AuthSession::consumePreAuthNonce($nonce)) {
        sendResponse(500, 'error', 'Synthetic profile setup failed.');
    }
    LocalMicrosoftProfileSession::establish(new VerifiedMicrosoftIdentity([
        'iss' => 'https://issuer.example.test/tenant/v2.0',
        'aud' => 'synthetic-client',
        'tid' => '11111111-1111-4111-8111-111111111111',
        'oid' => '22222222-2222-4222-8222-222222222222',
        'nonce' => $nonce,
        'email' => 'synthetic@example.test',
    ]));
    if (($_GET['expired'] ?? null) === '1') {
        $_SESSION['local_microsoft_profile']['absolute_expires_at'] = time() - 1;
    }
    sendResponse(200, 'success', 'Synthetic local profile fixture established.');
}

if ($path === '/vehicle') {
    require_once __DIR__ . '/../../middleware/require_vehicle_read_permission.php';
    $user = requireVehicleReadPermission();
    sendResponse(200, 'success', 'Vehicle authorization passed.', ['user' => $user]);
}

http_response_code(404);
header('Cache-Control: no-store');
