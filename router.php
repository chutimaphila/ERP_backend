<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$requestUri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
$routes = require __DIR__ . '/config/api_routes.php';
require_once __DIR__ . '/objects/ApiRouteDispatcher.php';

// Keep endpoint-owned method, CORS, OPTIONS, body, query, header and response behavior.
ApiRouteDispatcher::dispatch($requestUri, $routes);
