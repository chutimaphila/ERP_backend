<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/AuthRequestSecurity.php';

function standaloneRequestAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$originalEnv = $_ENV;
$originalServer = $_SERVER;
try {
    $_ENV['APP_ENV'] = 'production';
    $_ENV['FRONTEND_URL'] = 'https://erp.example.test';
    $_ENV['AUTH_CSRF_HEADER'] = 'X-CSRF-Token';
    $_SERVER['HTTP_ORIGIN'] = 'https://erp.example.test';
    $_SERVER['CONTENT_TYPE'] = 'application/json; charset=utf-8';
    $_SERVER['HTTP_X_CSRF_TOKEN'] = str_repeat('a', 64);
    standaloneRequestAssert(AuthRequestSecurity::hasTrustedOrigin(), 'Configured frontend origin was rejected.');
    standaloneRequestAssert(AuthRequestSecurity::hasJsonContentType(), 'Valid JSON content type was rejected.');
    standaloneRequestAssert(AuthRequestSecurity::submittedCsrfToken() === str_repeat('a', 64), 'Configured CSRF header was not read.');
    $_SERVER['HTTP_ORIGIN'] = 'https://attacker.example.test';
    standaloneRequestAssert(!AuthRequestSecurity::hasTrustedOrigin(), 'Untrusted origin was accepted.');
    $_SERVER['HTTP_ORIGIN'] = 'https://erp.example.test/path';
    standaloneRequestAssert(!AuthRequestSecurity::hasTrustedOrigin(), 'Origin with a path was accepted.');
} finally {
    $_ENV = $originalEnv;
    $_SERVER = $originalServer;
}

echo "Standalone authentication request security tests passed.\n";
