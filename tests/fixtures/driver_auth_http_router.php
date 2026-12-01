<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}

// Pin the test server's synthetic Production configuration in every PHP env source.
foreach ([
    'APP_ENV', 'STANDALONE_ERP_AUTH_ENABLED', 'DRIVER_FILE_INTEGRATION_ENABLED',
    'FRONTEND_URL', 'ERP_API_BASE_URL', 'MICROSOFT_TENANT_ID', 'MICROSOFT_CLIENT_ID',
    'MICROSOFT_JWKS_CACHE_DIR', 'AUTH_COOKIE_SECURE', 'SESSION_NAME',
] as $name) {
    $value = getenv($name);
    if ($value !== false) {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv($name . '=' . $value);
    }
}

require __DIR__ . '/../../router.php';
