<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}

// Keep synthetic child-process settings consistent across Dotenv and process sources.
foreach ([
    'APP_ENV', 'DRIVER_FILE_INTEGRATION_ENABLED', 'FRONTEND_URL', 'ERP_API_BASE_URL',
    'STANDALONE_ERP_AUTH_ENABLED', 'MICROSOFT_TENANT_ID', 'MICROSOFT_CLIENT_ID',
    'MICROSOFT_JWKS_CACHE_DIR', 'AUTH_COOKIE_SECURE', 'ACCOUNT_PROFILE_LOCAL_M365_ENABLED',
] as $name) {
    $value = getenv($name);
    if ($value !== false) {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$routes = require __DIR__ . '/../../config/api_routes.php';
if (is_string($path) && strpos($_SERVER['QUERY_STRING'] ?? '', '__synthetic=1') !== false && isset($routes[$path]) && in_array($path, [
    '/api/driver/health-check-document',
    '/driver/health-check-document.php',
], true)) {
    // Test-only substitution for the real upstream call; production router never loads this fixture.
    require_once __DIR__ . '/../../objects/DriverFileResponseSender.php';
    require_once __DIR__ . '/synthetic_employee_files.php';
    $client = new ErpFileClient(static fn(string $url, array $options): array => [
        'status' => 200,
        'content_type' => 'application/pdf',
        'body' => safeopSyntheticPdf(),
    ]);
    DriverFileResponseSender::send($client->healthCheckDocument('synthetic-http-reference'));
}
if ($path === '/__synthetic/health') {
    require_once __DIR__ . '/../../objects/DriverFileResponseSender.php';
    require_once __DIR__ . '/synthetic_employee_files.php';
    $client = new ErpFileClient(static function (string $url, array $options): array {
        return [
            'status' => 200,
            'content_type' => 'application/pdf',
            'body' => safeopSyntheticPdf(),
        ];
    });
    DriverFileResponseSender::send($client->healthCheckDocument('synthetic-http-reference'));
}

if (is_string($path) && preg_match('#\A/__synthetic/profile/(jpeg|png|webp)\z#', $path, $matches) === 1) {
    require_once __DIR__ . '/../../objects/DriverFileResponseSender.php';
    require_once __DIR__ . '/synthetic_employee_files.php';
    if ($matches[1] === 'jpeg') { $mimeType = 'image/jpeg'; }
    elseif ($matches[1] === 'png') { $mimeType = 'image/png'; }
    else { $mimeType = 'image/webp'; }
    $client = new ErpFileClient(static function (string $url, array $options) use ($mimeType): array {
        return ['status' => 200, 'content_type' => $mimeType, 'body' => safeopSyntheticImage($mimeType)];
    });
    DriverFileResponseSender::send($client->profileImage('synthetic-http-reference'));
}

$entrypoints = [
    '/api/driver/health-check-document' => __DIR__ . '/../../driver/health-check-document.php',
    '/api/driver/profile-image' => __DIR__ . '/../../driver/profile-image.php',
    '/driver/health-check-document.php' => __DIR__ . '/../../driver/health-check-document.php',
    '/driver/profile-image.php' => __DIR__ . '/../../driver/profile-image.php',
];
if (is_string($path) && isset($entrypoints[$path])) {
    require $entrypoints[$path];
}

http_response_code(404);
header('Cache-Control: no-store');
