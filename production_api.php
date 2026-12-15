<?php

declare(strict_types=1);

require_once __DIR__ . '/objects/ApiRouteDispatcher.php';

$routes = require __DIR__ . '/config/api_routes.php';
$requestUri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '';

ApiRouteDispatcher::dispatch($requestUri, $routes, '/new-erp', true);
