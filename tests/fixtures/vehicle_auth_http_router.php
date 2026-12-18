<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}

foreach ([
    'APP_ENV', 'STANDALONE_ERP_AUTH_ENABLED', 'ERP_ACCOUNT_ELIGIBILITY_POLICY',
    'FRONTEND_URL', 'MICROSOFT_TENANT_ID', 'MICROSOFT_CLIENT_ID',
    'MICROSOFT_JWKS_CACHE_DIR', 'AUTH_COOKIE_SECURE', 'SESSION_NAME',
] as $name) {
    $value = getenv($name);
    if ($value !== false) {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv($name . '=' . $value);
    }
}

require_once __DIR__ . '/../../middleware/require_vehicle_read_permission.php';
$user = requireVehicleReadPermission();

http_response_code(200);
header('Content-Type: application/json; charset=UTF-8');
echo json_encode(['authorized' => true, 'user' => $user], JSON_UNESCAPED_SLASHES);
