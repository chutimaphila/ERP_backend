<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (is_string($requestPath) && str_starts_with($requestPath, '/new-erp/api/__test/')) {
    require_once __DIR__ . '/../../objects/ApiRouteDispatcher.php';
    $testRoutes = [
        '/api/__test/echo' => ['file' => __DIR__ . '/production_api_echo_endpoint.php', 'method' => 'POST'],
        '/api/__test/binary' => ['file' => __DIR__ . '/production_api_binary_endpoint.php', 'method' => 'GET'],
        '/api/__test/outside' => ['file' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'unapproved-endpoint.php', 'method' => 'GET'],
    ];
    ApiRouteDispatcher::dispatch(
        is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '',
        $testRoutes,
        '/new-erp',
        true
    );
}

require __DIR__ . '/../../production_api.php';
