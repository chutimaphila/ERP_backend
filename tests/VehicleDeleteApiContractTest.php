<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

function vehicleDeleteApiAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$routes = require __DIR__ . '/../config/api_routes.php';
$route = $routes['/api/vehicle/delete'] ?? null;
vehicleDeleteApiAssert(is_array($route) && $route['method'] === 'DELETE', 'DELETE route is missing or has an incorrect method.');
vehicleDeleteApiAssert(realpath($route['file']) === realpath(__DIR__ . '/../vehicle/delete.php'), 'DELETE route does not resolve to the fixed handler.');

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
$roles = ['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'];
foreach ($roles as $role) {
    vehicleDeleteApiAssert($policy->allows($role, Permission::VEHICLE_DELETE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'vehicle.delete must belong to Admin, AdminHR and AdminIT only.');
    vehicleDeleteApiAssert($policy->allows($role, Permission::VEHICLE_READ), 'vehicle.read was removed for an office role.');
}
vehicleDeleteApiAssert(Permission::isKnown(Permission::VEHICLE_EXPORT), 'Vehicle export permission is not registered.');

$endpoint = file_get_contents(__DIR__ . '/../vehicle/delete.php');
$repository = file_get_contents(__DIR__ . '/../objects/VehicleDeleteRepository.php');
$validator = file_get_contents(__DIR__ . '/../objects/VehicleDeleteValidator.php');
foreach (['requireVehicleReadPermission()', 'Permission::VEHICLE_DELETE', 'requireLocalDriverProfilePermission(Permission::VEHICLE_DELETE)', 'LocalMicrosoftProfileSession::verifyCsrfToken', 'AuthRequestSecurity::hasTrustedOrigin()', 'AuthRequestSecurity::hasJsonContentType()', 'AuthSession::verifyCsrfToken', 'Database::connectVehicleWrite()', 'sendResponse(404,', 'sendResponse(409,'] as $control) {
    vehicleDeleteApiAssert(strpos($endpoint, $control) !== false, 'DELETE handler is missing a required security or error control.');
}
vehicleDeleteApiAssert(strpos($endpoint, 'HTTP_X_ROLE') === false && strpos($endpoint, '$_GET[\'role\']') === false && strpos($endpoint, 'Role Preview') === false, 'DELETE trusts client role state.');
vehicleDeleteApiAssert(strpos($repository, 'SELECT *') === false && strpos($repository, 'INSERT SELECT *') === false, 'Archive SQL uses a wildcard column mapping.');
vehicleDeleteApiAssert(strpos($repository, 'REPLACE INTO') === false && strpos($repository, 'INSERT IGNORE') === false && strpos($repository, 'ON DUPLICATE KEY UPDATE') === false, 'Archive SQL can overwrite historical records.');
vehicleDeleteApiAssert(strpos($repository, 'WHERE ID = :vehicle_id') !== false, 'Source lock/delete is not constrained to ID.');
vehicleDeleteApiAssert(strpos($validator, 'VehicleUpdateValidator::parseId') !== false, 'Delete ID validation does not use the strict positive-ID parser.');

echo "VehicleDeleteApiContract tests passed.\n";
