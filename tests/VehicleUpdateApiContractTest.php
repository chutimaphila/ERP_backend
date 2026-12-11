<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

function vehicleUpdateApiAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$routes = require __DIR__ . '/../config/api_routes.php';
$expected = [
    '/api/vehicle/get' => ['file' => __DIR__ . '/../vehicle/get.php', 'method' => 'GET'],
    '/api/vehicle/customers' => ['file' => __DIR__ . '/../vehicle/customers.php', 'method' => 'GET'],
    '/api/vehicle/update' => ['file' => __DIR__ . '/../vehicle/update.php', 'method' => 'ANY'],
];
foreach ($expected as $path => $route) {
    vehicleUpdateApiAssert(isset($routes[$path]), 'Vehicle endpoint is missing from the fixed route allowlist.');
    vehicleUpdateApiAssert($routes[$path]['method'] === $route['method'], 'Vehicle endpoint method contract changed.');
    vehicleUpdateApiAssert(realpath($routes[$path]['file']) === realpath($route['file']), 'Vehicle route is not mapped to its fixed handler.');
}
vehicleUpdateApiAssert(!isset($routes['/api/vehicle/create']) && !isset($routes['/api/vehicle/delete']), 'Out-of-phase CRUD route was added.');

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
$roles = ['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'];
foreach ($roles as $role) {
    vehicleUpdateApiAssert($policy->allows($role, Permission::VEHICLE_READ), 'Vehicle read access was removed for an office role.');
    vehicleUpdateApiAssert($policy->allows($role, Permission::VEHICLE_UPDATE) === ($role === 'Admin'), 'Vehicle update access is not exclusive to Admin.');
}

$updateSource = file_get_contents(__DIR__ . '/../vehicle/update.php');
vehicleUpdateApiAssert(is_string($updateSource), 'Vehicle update handler could not be inspected.');
foreach ([
    'requireVehicleReadPermission()',
    'Permission::VEHICLE_UPDATE',
    'AuthRequestSecurity::hasTrustedOrigin()',
    'AuthRequestSecurity::hasJsonContentType()',
    'AuthSession::verifyCsrfToken',
    'Database::connectVehicleWrite()',
    'Database::connect(\'kpattgroup_mk\')',
] as $required) {
    vehicleUpdateApiAssert(strpos($updateSource, $required) !== false, 'Update handler is missing a required trust or connection gate.');
}
vehicleUpdateApiAssert(strpos($updateSource, 'HTTP_X_ROLE') === false && strpos($updateSource, '$_GET[\'role\']') === false, 'Update handler trusts a client-supplied role.');
$corsSource = file_get_contents(__DIR__ . '/../config/core.php');
vehicleUpdateApiAssert(strpos($corsSource, 'GET, POST, PUT, PATCH, OPTIONS') !== false, 'CORS methods omit PUT or PATCH.');

echo "VehicleUpdateApiContract tests passed.\n";
