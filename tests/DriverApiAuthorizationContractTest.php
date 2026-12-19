<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';

function driverApiAuthorizationAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$routes = require __DIR__ . '/../config/api_routes.php';
$driverPaths = [
    '/api/driver/read' => 'driver/read.php',
    '/api/driver/read.php' => 'driver/read.php',
    '/driver/read.php' => 'driver/read.php',
    '/api/driver/search' => 'driver/read.php',
    '/driver/search.php' => 'driver/read.php',
    '/api/driver/get' => 'driver/get.php',
    '/driver/get.php' => 'driver/get.php',
    '/api/driver/export' => 'driver/export.php',
    '/driver/export.php' => 'driver/export.php',
];
foreach ($driverPaths as $path => $file) {
    driverApiAuthorizationAssert(is_string($routes[$path]['file'] ?? null) && realpath($routes[$path]['file']) === realpath(__DIR__ . '/../' . $file), 'Canonical/legacy route does not use the protected endpoint: ' . $path);
    driverApiAuthorizationAssert(($routes[$path]['method'] ?? null) === 'GET', 'Protected Driver Information route method changed: ' . $path);
}

$documentRoute = $routes['/api/driver/document'] ?? null;
driverApiAuthorizationAssert(is_array($documentRoute) && realpath($documentRoute['file']) === realpath(__DIR__ . '/../driver/document.php') && $documentRoute['method'] === 'GET', 'Employee document route is not mapped to its fixed backend handler.');
$fixedDocumentRoutes = [
    '/api/download/employee_drivinglicense' => ['driver/driving-license-document.php', "DriverFileEndpoint::dispatch('drivinglicense')"],
    '/api/download/employee_criminalrecord' => ['driver/criminal-record-document.php', "DriverFileEndpoint::dispatch('criminalrecord')"],
    '/api/download/employee_idcard' => ['driver/id-card-document.php', "DriverFileEndpoint::dispatch('idcard')"],
];
foreach ($fixedDocumentRoutes as $path => [$file, $dispatch]) {
    $route = $routes[$path] ?? null;
    driverApiAuthorizationAssert(is_array($route) && realpath($route['file']) === realpath(__DIR__ . '/../' . $file) && $route['method'] === 'GET', 'Fixed employee document route mapping is incorrect: ' . $path);
    $handler = file_get_contents(__DIR__ . '/../' . $file);
    driverApiAuthorizationAssert(is_string($handler) && str_contains($handler, $dispatch), 'Fixed employee document handler does not use the shared file pipeline: ' . $path);
}
$documentHandler = file_get_contents(__DIR__ . '/../driver/document.php');
driverApiAuthorizationAssert(is_string($documentHandler) && str_contains($documentHandler, "DriverFileEndpoint::dispatch('document')"), 'Employee document route does not use the shared employee file pipeline.');

foreach (['read.php', 'get.php'] as $filename) {
    $source = file_get_contents(__DIR__ . '/../driver/' . $filename);
    driverApiAuthorizationAssert(is_string($source) && str_contains($source, 'requireDriverReadPermission();'), 'Driver endpoint omitted the shared authorization guard: ' . $filename);
    $guardPosition = strpos($source, 'requireDriverReadPermission();');
    $queryPosition = strpos($source, 'Database::connect(');
    driverApiAuthorizationAssert($queryPosition === false || $guardPosition < $queryPosition, 'Driver endpoint reaches database access before authorization: ' . $filename);
    $sessionPosition = strpos($source, "require_once __DIR__ . '/../config/use_local_profile_session.php';");
    driverApiAuthorizationAssert($sessionPosition !== false && $sessionPosition < strpos($source, "require_once __DIR__ . '/../config/core.php';"), 'Driver endpoint does not select the local profile session before core.php: ' . $filename);
}
$exportSource = file_get_contents(__DIR__ . '/../driver/export.php');
driverApiAuthorizationAssert(is_string($exportSource) && str_contains($exportSource, 'requireDriverPermission(Permission::DRIVER_EXPORT);'), 'Driver CSV endpoint omitted its dedicated export permission gate.');
driverApiAuthorizationAssert(strpos($exportSource, 'requireDriverPermission(Permission::DRIVER_EXPORT);') < strpos($exportSource, 'Database::connect('), 'CSV endpoint reaches database access before export authorization.');

$fileEndpoint = file_get_contents(__DIR__ . '/../objects/DriverFileEndpoint.php');
$fileMiddleware = file_get_contents(__DIR__ . '/../middleware/require_driver_file_access.php');
driverApiAuthorizationAssert(is_string($fileEndpoint) && is_string($fileMiddleware), 'Employee file authorization sources are missing.');
driverApiAuthorizationAssert(strpos($fileEndpoint, 'requireDriverFileAccess($route[\'reference_method\']);') < strpos($fileEndpoint, '$referenceResolver('), 'File reference lookup occurs before authorization.');
driverApiAuthorizationAssert(strpos($fileEndpoint, 'requireDriverFileAccess($route[\'reference_method\']);') < strpos($fileEndpoint, 'new ErpFileClient(null, ErpApiConfig::getBaseUrl())'), 'Upstream file retrieval occurs before authorization.');
driverApiAuthorizationAssert(str_contains($fileMiddleware, 'DriverFileAccessPolicy::requiredPermission($fileKind)'), 'Production document APIs do not enforce kind-specific file permissions.');
driverApiAuthorizationAssert(str_contains($fileMiddleware, 'DriverFileLocalIdentityPolicy::allows($identity)'), 'Local file identity allowlist was removed.');

// Company employee registry routes reuse the driver pipeline with the employee scope and employee.read.
$employeeRoutes = [
    '/api/employee/read' => ['employee/read.php', "require __DIR__ . '/../driver/read.php';"],
    '/api/employee/get' => ['employee/get.php', "require __DIR__ . '/../driver/get.php';"],
    '/api/employee/profile-image' => ['employee/profile-image.php', "DriverFileEndpoint::dispatch('profile', null, null, true);"],
    '/api/employee/health-check-document' => ['employee/health-check-document.php', "DriverFileEndpoint::dispatch('healthcheck', null, null, true);"],
    '/api/employee/driving-license-document' => ['employee/driving-license-document.php', "DriverFileEndpoint::dispatch('drivinglicense', null, null, true);"],
    '/api/employee/criminal-record-document' => ['employee/criminal-record-document.php', "DriverFileEndpoint::dispatch('criminalrecord', null, null, true);"],
    '/api/employee/id-card-document' => ['employee/id-card-document.php', "DriverFileEndpoint::dispatch('idcard', null, null, true);"],
];
foreach ($employeeRoutes as $path => [$file, $entry]) {
    $route = $routes[$path] ?? null;
    driverApiAuthorizationAssert(is_array($route) && realpath($route['file']) === realpath(__DIR__ . '/../' . $file) && $route['method'] === 'GET', 'Employee route mapping is incorrect: ' . $path);
    $handler = (string) file_get_contents(__DIR__ . '/../' . $file);
    driverApiAuthorizationAssert(str_contains($handler, $entry), 'Employee handler does not use the shared pipeline: ' . $path);
    if (str_contains($entry, 'require __DIR__')) {
        driverApiAuthorizationAssert(str_contains($handler, "\$registryScope = 'employee';"), 'Employee handler does not set the employee scope: ' . $path);
    }
}
foreach (['driver/read.php', 'driver/get.php'] as $file) {
    $handler = (string) file_get_contents(__DIR__ . '/../' . $file);
    driverApiAuthorizationAssert(str_contains($handler, 'requireDriverPermission(Permission::EMPLOYEE_READ)'), 'Employee scope does not require employee.read: ' . $file);
    driverApiAuthorizationAssert(str_contains($handler, 'new Driver($db, $companyEmployees)'), 'Employee scope does not reach the query: ' . $file);
}
$fileEndpoint = (string) file_get_contents(__DIR__ . '/../objects/DriverFileEndpoint.php');
driverApiAuthorizationAssert(str_contains($fileEndpoint, 'requireDriverPermission(Permission::EMPLOYEE_READ, true)'), 'Employee files do not require employee.read.');

echo "Driver API authorization contract tests passed.\n";
