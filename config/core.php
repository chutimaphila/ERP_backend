<?php

declare(strict_types=1);

require_once __DIR__ . '/erp_api.php';
require_once __DIR__ . '/auth.php';

// CORS Configuration
try {
    $allowedOrigin = ErpApiConfig::getFrontendUrl();
} catch (Throwable $exception) {
    error_log('[Backend Configuration] Frontend origin configuration is invalid.');
    http_response_code(500);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'status' => 'error',
        'message' => 'Service configuration is unavailable.'
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($requestOrigin === $allowedOrigin) {
    header("Access-Control-Allow-Origin: {$allowedOrigin}");
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}

header('Content-Type: application/json; charset=UTF-8');

header(
    'Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS'
);

header(
    'Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, ' . AuthConfig::csrfHeaderName()
);

// Handle Preflight Request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Shared session settings are applied before session_start() by AuthConfig.
try {
    if (($GLOBALS['SAFEOP_LOCAL_PROFILE_SESSION_CONTEXT'] ?? false) === true) {
        AuthConfig::startLocalProfileSession();
    } else {
        AuthConfig::startSession();
    }
} catch (Throwable $exception) {
    error_log('[Backend Configuration] Session configuration is invalid.');
    http_response_code(500);
    header('Cache-Control: no-store');
    echo json_encode([
        'status' => 'error',
        'message' => 'Service configuration is unavailable.'
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Standard API Response
function sendResponse(
    int $statusCode,
    string $status,
    string $message,
    $data = null
): void {
    http_response_code($statusCode);

    $response = [
        'status' => $status,
        'message' => $message
    ];

    if ($data !== null) {
        $response['data'] = $data;
    }

    echo json_encode(
        $response,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}
