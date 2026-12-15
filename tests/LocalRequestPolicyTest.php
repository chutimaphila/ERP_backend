<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/LocalRequestPolicy.php';

function localRequestPolicyAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$originalEnvironment = $_ENV;
$originalServer = $_SERVER;
try {
    $_ENV['APP_ENV'] = 'local';
    $_ENV['FRONTEND_URL'] = 'http://localhost:3000';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_X_FORWARDED_FOR']);
    localRequestPolicyAssert(LocalRequestPolicy::allowsLoopbackRequest(), 'Direct loopback GET without Origin was rejected.');
    localRequestPolicyAssert(!LocalRequestPolicy::allowsLoopbackRequest(true), 'Origin-required request accepted a missing Origin.');

    $_SERVER['HTTP_ORIGIN'] = 'http://localhost:3000';
    localRequestPolicyAssert(LocalRequestPolicy::allowsLoopbackRequest(true), 'Exact configured loopback Origin was rejected.');
    $_SERVER['HTTP_ORIGIN'] = 'http://attacker.example';
    localRequestPolicyAssert(!LocalRequestPolicy::allowsLoopbackRequest(), 'Untrusted Origin was accepted.');

    $_SERVER['HTTP_ORIGIN'] = 'http://localhost:3000';
    $_SERVER['REMOTE_ADDR'] = '192.0.2.25';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '127.0.0.1';
    localRequestPolicyAssert(!LocalRequestPolicy::allowsLoopbackRequest(), 'Forwarded loopback address bypassed peer validation.');

    $_SERVER['REMOTE_ADDR'] = '::1';
    unset($_SERVER['HTTP_X_FORWARDED_FOR']);
    localRequestPolicyAssert(LocalRequestPolicy::allowsLoopbackRequest(true), 'IPv6 loopback with exact Origin was rejected.');
} finally {
    $_ENV = $originalEnvironment;
    $_SERVER = $originalServer;
}

echo "Local request policy tests passed.\n";
