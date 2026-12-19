<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

function vehicleAuthorizationAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$routes = require __DIR__ . '/../config/api_routes.php';
$canonical = $routes['/api/vehicle/read'] ?? null;
$search = $routes['/api/vehicle/search'] ?? null;
$filters = $routes['/api/vehicle/filters'] ?? null;
vehicleAuthorizationAssert(is_array($canonical) && is_array($search) && is_array($filters), 'Vehicle API routes are incomplete.');
vehicleAuthorizationAssert($canonical['method'] === 'GET' && $search['method'] === 'GET' && $filters['method'] === 'GET', 'Vehicle API methods are not read-only GET.');
vehicleAuthorizationAssert(realpath($canonical['file']) === realpath($search['file']), 'Read and search aliases use different implementations.');
vehicleAuthorizationAssert(realpath($filters['file']) === realpath(__DIR__ . '/../vehicle/filters.php'), 'Filter route is not mapped to the fixed handler.');

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
$approvedRoles = ['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'];
foreach ($approvedRoles as $role) {
    vehicleAuthorizationAssert($policy->allows($role, Permission::VEHICLE_READ), 'Approved role is missing vehicle.read.');
    vehicleAuthorizationAssert($policy->allows($role, Permission::DRIVER_READ), 'Approved role lost driver.read.');
    vehicleAuthorizationAssert($policy->allows($role, Permission::DRIVER_EXPORT), 'Approved role lost driver.export.');
    vehicleAuthorizationAssert($policy->allows($role, Permission::VEHICLE_UPDATE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'vehicle.update must belong to Admin, AdminHR and AdminIT only.');
    vehicleAuthorizationAssert($policy->allows($role, Permission::VEHICLE_CREATE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'vehicle.create must belong to Admin, AdminHR and AdminIT only.');
    vehicleAuthorizationAssert($policy->allows($role, Permission::VEHICLE_DELETE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'vehicle.delete must belong to Admin, AdminHR and AdminIT only.');
}
foreach (['Unknown', 'Safety Preview', 'AdminIT-preview', 'safety', ''] as $role) {
    vehicleAuthorizationAssert(!$policy->allows($role, Permission::VEHICLE_READ), 'Unapproved/preview role obtained vehicle.read.');
}

$middleware = file_get_contents(__DIR__ . '/../middleware/require_vehicle_read_permission.php');
vehicleAuthorizationAssert(is_string($middleware) && strpos($middleware, 'StandalonePrincipalResolver::forCurrentSession') !== false, 'Vehicle authorization does not resolve the current server-side principal.');
vehicleAuthorizationAssert(strpos($middleware, '$principal->role()') !== false && strpos($middleware, 'Permission::VEHICLE_READ') !== false, 'Vehicle authorization does not check the trusted principal role and vehicle.read.');
vehicleAuthorizationAssert(strpos($middleware, '$_GET') === false && strpos($middleware, '$_POST') === false && strpos($middleware, 'HTTP_X_ROLE') === false, 'Client-supplied role state is referenced by Vehicle authorization.');

echo "VehicleAuthorizationContract tests passed (" . (count($approvedRoles) * 2 + 12) . " assertions).\n";
