<?php

declare(strict_types=1);

define('DRIVER_SUPPORT_ISOLATED_RUNTIME', true);
require_once __DIR__ . '/config/bootstrap.php';
require_once __DIR__ . '/objects/ApiRouteDispatcher.php';

$allRoutes = require __DIR__ . '/config/api_routes.php';
$allowedPaths = [
    '/api/driver-support/driver',
    '/api/driver-support/vehicle',
    '/api/driver-support/vehicles',
];
$routes = [];
foreach ($allowedPaths as $path) {
    if (isset($allRoutes[$path])) {
        $routes[$path] = $allRoutes[$path];
    }
}

ApiRouteDispatcher::dispatch(
    is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '',
    $routes,
    '/new-erp',
    true
);
