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
    '/api/trip/confirm' => ['POST', 'confirm.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/cut' => ['POST', 'cut.php', 'Permission::TRIP_CUT'],
    '/api/trip/summary' => ['GET', 'summary.php', 'Permission::TRIP_READ'],
    '/api/trip/billing' => ['GET', 'billing.php', 'Permission::TRIP_READ'],
    '/api/trip/confirm-many' => ['POST', 'confirm_many.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/extra-vehicles' => ['GET', 'extra_vehicles.php', 'Permission::TRIP_READ'],
    '/api/trip/extra-link' => ['POST', 'extra_link_create.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/extra-link/show' => ['POST', 'extra_link_show.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/extra-link/revoke' => ['POST', 'extra_link_revoke.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/extra-slip' => ['POST', 'extra_slip_save.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/extra-slip/show' => ['POST', 'extra_slip_show.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/extra-slip/file' => ['POST', 'extra_slip_file_upload.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/extra-slip/file/show' => ['POST', 'extra_slip_file_show.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/extra-slip/file/delete' => ['POST', 'extra_slip_file_delete.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/extra-drivers' => ['GET', 'extra_drivers.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/extra-drivers/show' => ['POST', 'extra_driver_show.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/extra-drivers/match' => ['POST', 'extra_driver_match.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/extra-drivers/bank-book' => ['POST', 'extra_driver_bank_book.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/extra-drivers/delete' => ['POST', 'extra_driver_delete.php', 'Permission::TRIP_CONFIRM'],
    '/api/trip/driver-readiness-pass' => ['POST', 'driver_readiness_pass.php', 'Permission::DRIVER_READINESS_READ'],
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

foreach (['unlock.php', 'confirm.php', 'confirm_many.php', 'cut.php', 'extra_link_create.php', 'extra_link_show.php', 'extra_link_revoke.php'] as $file) {
    $unlock = (string) file_get_contents(__DIR__ . '/../trip/' . $file);
    foreach (['AuthRequestSecurity::hasTrustedOrigin()', 'AuthRequestSecurity::hasJsonContentType()', 'AuthSession::verifyCsrfToken('] as $check) {
        tripContractAssert(strpos($unlock, $check) !== false, "{$file} is missing {$check}.");
        tripContractAssert(strpos($unlock, $check) < strpos($unlock, '->request('), "{$file} calls KPN DRIVER before {$check}.");
        $assertions += 2;
    }
    if (strpos($file, 'extra_link_s') === 0 || strpos($file, 'extra_link_r') === 0) {
        // show / revoke: the link's factory is checked against the user's scope before the code is passed on or the link cancelled
        tripContractAssert(strpos($unlock, 'OpAccessScope::companyAllowed(') !== false && strpos($unlock, 'OpAccessScope::companyAllowed(') < strrpos($unlock, 'sendResponse(200'), "{$file} must check the factory scope first.");
        $assertions++;
        continue;
    }
    tripContractAssert(strpos($unlock, "'by' => TripManagement::unlockedBy(\$user)") !== false, "{$file} must take \"by\" from the server session, not the client.");
    $assertions++;
}

// the payment slip (2026-12-28): body with the browser checks → factory scope → KPN DRIVER
$common = (string) file_get_contents(__DIR__ . '/../trip/extra_slip_common.php');
foreach (['AuthRequestSecurity::hasTrustedOrigin()', 'AuthRequestSecurity::hasJsonContentType()', 'AuthSession::verifyCsrfToken('] as $check) {
    tripContractAssert(strpos($common, $check) !== false && strpos($common, $check) < strpos($common, "file_get_contents('php://input'"), "extra_slip_common.php is missing {$check}.");
    $assertions++;
}
foreach (['extra_slip_save.php', 'extra_slip_show.php'] as $file) {
    $source = (string) file_get_contents(__DIR__ . '/../trip/' . $file);
    $steps = array_map(static function (string $step) use ($source) { return strpos($source, $step); }, ['requireTripPermission(', 'extraSlipBody()', 'extraSlipRequireFactory(', 'requireKpnDriverService()', 'extraSlipAnswer(']);
    $sorted = $steps;
    sort($sorted);
    tripContractAssert(!in_array(false, $steps, true) && $steps === $sorted, "{$file} runs its checks in the wrong order.");
    $assertions++;
}
tripContractAssert(strpos((string) file_get_contents(__DIR__ . '/../trip/extra_slip_save.php'), "'by' => TripManagement::unlockedBy(\$user)") !== false, 'extra_slip_save.php must take "by" from the server session.');
$assertions++;

// attachments and saved drivers (2026-12-30): permission → body → factory scope (when the request names a day) → KPN DRIVER
foreach (['extra_slip_file_show.php' => true, 'extra_slip_file_delete.php' => true, 'extra_driver_match.php' => true, 'extra_driver_show.php' => false,
    'extra_driver_bank_book.php' => false, 'extra_driver_delete.php' => false] as $file => $scoped) {
    $source = (string) file_get_contents(__DIR__ . '/../trip/' . $file);
    $steps = array_map(static function (string $step) use ($source) { return strpos($source, $step); },
        $scoped ? ['requireTripPermission(', 'extraDriverJsonBody()', 'extraSlipRequireFactory(', 'requireKpnDriverService()', 'extraDriverForward(']
            : ['requireTripPermission(', 'extraDriverJsonBody()', 'requireKpnDriverService()', 'extraDriverForward(']);
    $sorted = $steps;
    sort($sorted);
    tripContractAssert(!in_array(false, $steps, true) && $steps === $sorted, "{$file} runs its checks in the wrong order.");
    $assertions++;
}
$upload = (string) file_get_contents(__DIR__ . '/../trip/extra_slip_file_upload.php');
$steps = array_map(static function (string $step) use ($upload) { return strpos($upload, $step); },
    ['requireTripPermission(', 'extraSlipRequireBrowser()', 'TripExtraDrivers::upload(', 'extraSlipRequireFactory(', 'requireKpnDriverService()', "'by' => TripManagement::unlockedBy(\$user)"]);
$sorted = $steps;
sort($sorted);
tripContractAssert(!in_array(false, $steps, true) && $steps === $sorted, 'extra_slip_file_upload.php runs its checks in the wrong order.');
$assertions++;
$browser = substr($common, (int) strpos($common, 'function extraSlipRequireBrowser'));
foreach (['AuthRequestSecurity::hasTrustedOrigin()', 'AuthSession::verifyCsrfToken('] as $check) {
    tripContractAssert(strpos($browser, $check) !== false, "extraSlipRequireBrowser is missing {$check}.");
    $assertions++;
}
$pass = (string) file_get_contents(__DIR__ . '/../trip/driver_readiness_pass.php');
$steps = array_map(static function (string $step) use ($pass) { return strpos($pass, $step); },
    ['requireTripPermission(Permission::DRIVER_READINESS_READ)', 'AuthRequestSecurity::hasTrustedOrigin()', 'AuthSession::verifyCsrfToken(', 'OpAccessScope::allowedCompanies(', 'requireKpnDriverService()', "'/companies'", "'/op-pass'"]);
$sorted = $steps;
sort($sorted);
tripContractAssert(!in_array(false, $steps, true) && $steps === $sorted, 'driver_readiness_pass.php runs its checks in the wrong order.');
$assertions++;

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
$tripPermissions = [Permission::TRIP_READ, Permission::TRIP_UNLOCK, Permission::TRIP_CONFIRM, Permission::TRIP_CUT];
$allowsAll = static function (string $role) use ($policy, $tripPermissions): bool {
    foreach ($tripPermissions as $permission) {
        if (!$policy->allows($role, $permission)) return false;
    }
    return true;
};
$allowsAny = static function (string $role) use ($policy, $tripPermissions): bool {
    foreach ($tripPermissions as $permission) {
        if ($policy->allows($role, $permission)) return true;
    }
    return false;
};
tripContractAssert($allowsAll('Operation'), 'Operation lacks trip permissions.');
foreach (['Account', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Safety', 'Unknown', 'operation', ''] as $role) {
    tripContractAssert(!$allowsAny($role), "Role {$role} obtained a trip permission.");
    $assertions++;
}
$assertions++;

foreach (['AdminIT', 'Managing Director'] as $role) { tripContractAssert($allowsAll($role), 'Approved role denied.'); }
$middleware = (string) file_get_contents(__DIR__ . '/../middleware/require_trip_permission.php');
tripContractAssert(strpos($middleware, 'StandalonePrincipalResolver::forCurrentSession') !== false, 'Trip authorization does not resolve the server-side principal.');
tripContractAssert(strpos($middleware, '$principal->role()') !== false && strpos($middleware, "!== 'production'") !== false, 'Trip authorization does not check the trusted role in production only.');
tripContractAssert(strpos($middleware, '$_GET') === false && strpos($middleware, '$_POST') === false && strpos($middleware, 'HTTP_X_ROLE') === false, 'Client-supplied role state is referenced by trip authorization.');
$assertions += 3;

echo "TripAuthorizationContract tests passed ({$assertions} assertions).\n";
