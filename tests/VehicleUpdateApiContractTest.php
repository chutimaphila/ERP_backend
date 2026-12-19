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
    '/api/vehicle/create' => ['file' => __DIR__ . '/../vehicle/create.php', 'method' => 'POST'],
    '/api/vehicle/delete' => ['file' => __DIR__ . '/../vehicle/delete.php', 'method' => 'DELETE'],
];
foreach ($expected as $path => $route) {
    vehicleUpdateApiAssert(isset($routes[$path]), 'Vehicle endpoint is missing from the fixed route allowlist.');
    vehicleUpdateApiAssert($routes[$path]['method'] === $route['method'], 'Vehicle endpoint method contract changed.');
    vehicleUpdateApiAssert(realpath($routes[$path]['file']) === realpath($route['file']), 'Vehicle route is not mapped to its fixed handler.');
}

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
$roles = ['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'];
foreach ($roles as $role) {
    vehicleUpdateApiAssert($policy->allows($role, Permission::VEHICLE_READ), 'Vehicle read access was removed for an office role.');
    vehicleUpdateApiAssert($policy->allows($role, Permission::VEHICLE_UPDATE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'Vehicle update access must belong to Admin, AdminHR and AdminIT only.');
    vehicleUpdateApiAssert($policy->allows($role, Permission::VEHICLE_CREATE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'Vehicle create access must belong to Admin, AdminHR and AdminIT only.');
    vehicleUpdateApiAssert($policy->allows($role, Permission::VEHICLE_DELETE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'Vehicle delete access must belong to Admin, AdminHR and AdminIT only.');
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
vehicleUpdateApiAssert(strpos($corsSource, 'GET, POST, PUT, PATCH, DELETE, OPTIONS') !== false, 'CORS methods omit PUT, PATCH, or DELETE.');
$createSource = file_get_contents(__DIR__ . '/../vehicle/create.php');
vehicleUpdateApiAssert(is_string($createSource), 'Vehicle create handler could not be inspected.');
foreach ([
    'requireVehicleReadPermission()',
    'Permission::VEHICLE_CREATE',
    'AuthRequestSecurity::hasTrustedOrigin()',
    'AuthRequestSecurity::hasJsonContentType()',
    'AuthSession::verifyCsrfToken',
    'Database::connectVehicleWrite()',
    "Database::connect('kpattgroup_mk')",
    "sendResponse(201, 'success'",
    'sendResponse(409,',
] as $required) {
    vehicleUpdateApiAssert(strpos($createSource, $required) !== false, 'Create handler is missing a required security or response control.');
}
vehicleUpdateApiAssert(strpos($createSource, 'HTTP_X_ROLE') === false && strpos($createSource, '$_GET[\'role\']') === false, 'Create handler trusts a client-supplied role.');
vehicleUpdateApiAssert(strpos($createSource, 'Role Preview') === false, 'Create handler accepts role-preview state.');

echo "VehicleUpdateApiContract tests passed.\n";
