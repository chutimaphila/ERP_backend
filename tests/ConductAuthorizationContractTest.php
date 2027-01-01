<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

function conductContractAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$routes = require __DIR__ . '/../config/api_routes.php';
$expected = [
    '/api/conduct/factories' => ['GET', 'conduct_factories.php', 'Permission::CONDUCT_READ'],
    '/api/conduct/drivers' => ['GET', 'conduct_drivers.php', 'Permission::CONDUCT_READ'],
    '/api/conduct/history' => ['GET', 'conduct_history.php', 'Permission::CONDUCT_READ'],
    '/api/conduct/record' => ['POST', 'conduct_record.php', 'Permission::CONDUCT_WRITE'],
    '/api/conduct/cancel' => ['POST', 'conduct_cancel.php', 'Permission::CONDUCT_WRITE'],
];
$assertions = 0;
foreach ($expected as $path => [$method, $file, $permission]) {
    $route = $routes[$path] ?? null;
    conductContractAssert(is_array($route) && $route['method'] === $method, "Conduct route {$path} is missing or has the wrong method.");
    conductContractAssert(realpath($route['file']) === realpath(__DIR__ . '/../trip/' . $file), "Conduct route {$path} is not mapped to its handler.");
    $source = (string) file_get_contents(__DIR__ . '/../trip/' . $file);
    conductContractAssert(strpos($source, 'requireTripPermission(' . $permission . ')') !== false, "{$file} does not require {$permission}.");
    // authorization, then the user's factory scope, then KPN DRIVER
    conductContractAssert(strpos($source, 'requireTripPermission(') < strpos($source, 'conductDirectoryAndScope($user)'), "{$file} reads ERP data before authorization.");
    $kpnDriver = strpos($source, 'requireKpnDriverService()'); // the factory list comes from the ERP alone
    conductContractAssert($kpnDriver === false ? $file === 'conduct_factories.php' : strpos($source, 'conductDirectoryAndScope($user)') < $kpnDriver, "{$file} reaches KPN DRIVER before the scope check.");
    conductContractAssert(strpos($source, 'KPN_DRIVER_API_TOKEN') === false && strpos($source, '$_ENV') === false, "{$file} reads the token itself.");
    $assertions += 6;
}

// a driver is always checked against the user's scope before KPN DRIVER is asked about them
foreach (['conduct_history.php', 'conduct_record.php', 'conduct_cancel.php'] as $file) {
    $source = (string) file_get_contents(__DIR__ . '/../trip/' . $file);
    conductContractAssert(strpos($source, 'conductDriverInScope(') !== false && strpos($source, 'conductDriverInScope(') < strpos($source, 'requireKpnDriverService()'), "{$file} skips the driver scope check.");
    conductContractAssert(strpos($source, "\$driver['employeeCode']") !== false, "{$file} must send the checked driver's code, not the client's.");
    $assertions += 2;
}
$drivers = (string) file_get_contents(__DIR__ . '/../trip/conduct_drivers.php');
conductContractAssert(strpos($drivers, 'OpAccessScope::erpCompanyAllowed($allowed, $company)') !== false, 'conduct_drivers.php skips the factory scope check.');
$assertions++;

foreach (['conduct_record.php', 'conduct_cancel.php'] as $file) {
    $source = (string) file_get_contents(__DIR__ . '/../trip/' . $file);
    foreach (['AuthRequestSecurity::hasTrustedOrigin()', 'AuthRequestSecurity::hasJsonContentType()', 'AuthSession::verifyCsrfToken('] as $check) {
        conductContractAssert(strpos($source, $check) !== false, "{$file} is missing {$check}.");
        conductContractAssert(strpos($source, $check) < strpos($source, 'conductDirectoryAndScope($user)'), "{$file} reads data before {$check}.");
        conductContractAssert(strpos($source, $check) < strpos($source, "->request('POST'"), "{$file} calls KPN DRIVER before {$check}.");
        $assertions += 3;
    }
}
$record = (string) file_get_contents(__DIR__ . '/../trip/conduct_record.php');
conductContractAssert(strpos($record, "'givenBy' => TripManagement::unlockedBy(\$user)") !== false, 'conduct_record.php must take "givenBy" from the server session, not the client.');
conductContractAssert(strpos($record, "'ref' => \$request['ref']") !== false, 'conduct_record.php must send the ref made from the request id.');
$assertions += 2;

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
$permissions = [Permission::CONDUCT_READ, Permission::CONDUCT_WRITE];
foreach ($permissions as $permission) {
    conductContractAssert(Permission::isKnown($permission), "{$permission} is not a known permission.");
    foreach (['Operation', 'Managing Director', 'AdminIT'] as $role) {
        conductContractAssert($policy->allows($role, $permission), "{$role} lacks {$permission}.");
    }
    foreach (['Account', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Safety', 'Unknown', 'operation', ''] as $role) {
        conductContractAssert(!$policy->allows($role, $permission), "Role {$role} obtained {$permission}.");
    }
    $assertions += 13;
}

echo "ConductAuthorizationContract tests passed ({$assertions} assertions).\n";
