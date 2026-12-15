<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

function tripContractAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$routes = require __DIR__ . '/../config/api_routes.php';
$expected = [
    '/api/trip/companies' => ['GET', 'companies.php', 'Permission::TRIP_READ'],
    '/api/trip/read' => ['GET', 'read.php', 'Permission::TRIP_READ'],
    '/api/trip/unlock' => ['POST', 'unlock.php', 'Permission::TRIP_UNLOCK'],
    '/api/trip/summary' => ['GET', 'summary.php', 'Permission::TRIP_READ'],
];
$assertions = 0;
foreach ($expected as $path => [$method, $file, $permission]) {
    $route = $routes[$path] ?? null;
    tripContractAssert(is_array($route) && $route['method'] === $method, "Trip route {$path} is missing or has the wrong method.");
    tripContractAssert(realpath($route['file']) === realpath(__DIR__ . '/../trip/' . $file), "Trip route {$path} is not mapped to its handler.");
    $source = file_get_contents(__DIR__ . '/../trip/' . $file);
    tripContractAssert(is_string($source) && strpos($source, 'requireTripPermission(' . $permission . ')') !== false, "{$file} does not require {$permission}.");
    // authorization runs before the KPN DRIVER connection is used
    tripContractAssert(strpos($source, 'requireTripPermission(') < strpos($source, 'requireKpnDriverService()'), "{$file} reaches KPN DRIVER before authorization.");
    tripContractAssert(strpos($source, 'KPN_DRIVER_API_TOKEN') === false && strpos($source, '$_ENV') === false, "{$file} reads the token itself.");
    $assertions += 5;
}

$unlock = (string) file_get_contents(__DIR__ . '/../trip/unlock.php');
foreach (['AuthRequestSecurity::hasTrustedOrigin()', 'AuthRequestSecurity::hasJsonContentType()', 'AuthSession::verifyCsrfToken('] as $check) {
    tripContractAssert(strpos($unlock, $check) !== false, "Unlock is missing {$check}.");
    tripContractAssert(strpos($unlock, $check) < strpos($unlock, "->request('POST'"), "Unlock calls KPN DRIVER before {$check}.");
    $assertions += 2;
}
tripContractAssert(strpos($unlock, "'by' => TripManagement::unlockedBy(\$user)") !== false, 'Unlock must take "by" from the server session, not the client.');
$assertions++;

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
tripContractAssert($policy->allows('Operation', Permission::TRIP_READ) && $policy->allows('Operation', Permission::TRIP_UNLOCK), 'Operation lacks trip permissions.');
foreach (['Account', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Safety', 'Unknown', 'operation', ''] as $role) {
    tripContractAssert(!$policy->allows($role, Permission::TRIP_READ) && !$policy->allows($role, Permission::TRIP_UNLOCK), "Role {$role} obtained a trip permission.");
    $assertions++;
}
$assertions++;

foreach (['AdminIT', 'Managing Director'] as $role) { tripContractAssert($policy->allows($role, Permission::TRIP_READ) && $policy->allows($role, Permission::TRIP_UNLOCK), 'Approved role denied.'); }
$middleware = (string) file_get_contents(__DIR__ . '/../middleware/require_trip_permission.php');
tripContractAssert(strpos($middleware, 'StandalonePrincipalResolver::forCurrentSession') !== false, 'Trip authorization does not resolve the server-side principal.');
tripContractAssert(strpos($middleware, '$principal->role()') !== false && strpos($middleware, "!== 'production'") !== false, 'Trip authorization does not check the trusted role in production only.');
tripContractAssert(strpos($middleware, '$_GET') === false && strpos($middleware, '$_POST') === false && strpos($middleware, 'HTTP_X_ROLE') === false, 'Client-supplied role state is referenced by trip authorization.');
$assertions += 3;

echo "TripAuthorizationContract tests passed ({$assertions} assertions).\n";
