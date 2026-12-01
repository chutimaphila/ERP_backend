<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = is_string($requestUri) ? parse_url($requestUri, PHP_URL_PATH) : null;
$routes = require __DIR__ . '/config/api_routes.php';

if (!is_string($path) || !isset($routes[$path])) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"status":"error","message":"Not found."}';
    exit;
}

$route = $routes[$path];
if (!is_file($route['file'])) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"status":"error","message":"Not found."}';
    exit;
}

// Keep endpoint-owned method, CORS, OPTIONS, body, query, header and response behavior.
require $route['file'];
