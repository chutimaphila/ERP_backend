<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/ApiRouteDispatcher.php';

function apiRouteDispatcherAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$routes = require __DIR__ . '/../config/api_routes.php';
$canonical = ApiRouteDispatcher::resolve('/api/driver/read?keyword=synthetic', $routes);
apiRouteDispatcherAssert(
    is_array($canonical) && $canonical['path'] === '/api/driver/read',
    'Local canonical API path did not resolve.'
);

$production = ApiRouteDispatcher::resolve(
    '/new-erp/api/driver/read?keyword=synthetic',
    $routes,
    '/new-erp',
    true
);
apiRouteDispatcherAssert(
    is_array($production) && $production['path'] === '/api/driver/read',
    'Production subdirectory API path did not normalize to the internal contract.'
);

$directInternal = ApiRouteDispatcher::resolve('/api/driver/read', $routes, '/new-erp', true);
apiRouteDispatcherAssert(
    is_array($directInternal) && $directInternal['path'] === '/api/driver/read',
    'Internal API path did not remain compatible.'
);

foreach ([
    ['/new-erpx/api/driver/read', '/new-erp', true],
    ['/new-erp/api/../config/api_routes.php', '/new-erp', true],
    ['/new-erp/api/%2e%2e/config/api_routes.php', '/new-erp', true],
    ['/new-erp/api/%2Fdriver/read', '/new-erp', true],
    ['/new-erp/api/not-allowlisted', '/new-erp', true],
    ['/new-erp/driver/read.php', '/new-erp', true],
    ['/driver/read.php', '', true],
    ['/router.php', '', false],
] as [$uri, $prefix, $canonicalOnly]) {
    apiRouteDispatcherAssert(
        ApiRouteDispatcher::resolve($uri, $routes, $prefix, $canonicalOnly) === null,
        'Unapproved path resolved: ' . $uri
    );
}

echo "API route dispatcher tests passed.\n";
