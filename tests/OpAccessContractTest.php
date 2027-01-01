<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';
require_once __DIR__ . '/../objects/OpAccessRequest.php';
require_once __DIR__ . '/../objects/OpAccessScope.php';

function opAccessAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$routes = require __DIR__ . '/../config/api_routes.php';
foreach (['/api/op-access/users' => ['users.php', 'GET'], '/api/op-access/user' => ['user.php', 'PUT']] as $path => [$file, $method]) {
    opAccessAssert(isset($routes[$path]) && $routes[$path]['method'] === $method, "Route $path is missing or has the wrong method.");
    opAccessAssert(realpath($routes[$path]['file']) === realpath(__DIR__ . '/../op-access/' . $file), "Route $path is not mapped to its fixed handler.");
}

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
foreach (['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'] as $role) {
    opAccessAssert(
        $policy->allows($role, Permission::OP_ACCESS_MANAGE) === in_array($role, ['AdminIT', 'Managing Director'], true),
        'op_access.manage must belong to AdminIT and Managing Director only.'
    );
}

foreach (['users.php', 'user.php'] as $file) {
    $source = (string) file_get_contents(__DIR__ . '/../op-access/' . $file);
    opAccessAssert(strpos($source, 'Permission::OP_ACCESS_MANAGE') !== false, "$file does not require op_access.manage.");
}
$writeSource = (string) file_get_contents(__DIR__ . '/../op-access/user.php');
foreach (['hasTrustedOrigin', 'verifyCsrfToken', 'connectUserAccessWrite'] as $needle) {
    opAccessAssert(strpos($writeSource, $needle) !== false, "user.php is missing $needle.");
}

$ok = OpAccessRequest::fromJson('{"user_id":5,"customer_ids":[3,3,4]}');
opAccessAssert($ok === ['user_id' => 5, 'customer_ids' => [3, 4]], 'Valid request was not normalized.');
opAccessAssert(OpAccessRequest::fromJson('{"user_id":5,"customer_ids":[]}')['customer_ids'] === [], 'Empty access set must be allowed.');
foreach (['', '[]', '{}', '{"user_id":"5","customer_ids":[]}', '{"user_id":5}', '{"user_id":5,"customer_ids":[0]}', '{"user_id":5,"customer_ids":["1"]}', '{"user_id":5,"customer_ids":[],"role":"x"}'] as $bad) {
    try {
        OpAccessRequest::fromJson($bad);
    } catch (InvalidArgumentException $exception) {
        continue;
    }
    throw new RuntimeException('Invalid OP access request was accepted: ' . $bad);
}
$routes = require __DIR__ . '/../config/api_routes.php';
opAccessAssert(isset($routes['/api/booking/customers']) && $routes['/api/booking/customers']['method'] === 'GET', 'Booking customers route is missing.');
$bookingSource = (string) file_get_contents(__DIR__ . '/../booking/customers.php');
foreach (['read', 'unlock', 'companies', 'confirm', 'cut', 'summary', 'billing', 'confirm_many'] as $tripFile) {
    opAccessAssert(strpos((string) file_get_contents(__DIR__ . "/../trip/$tripFile.php"), 'OpAccessScope::') !== false, "trip/$tripFile.php must apply the factory scope.");
}
opAccessAssert(OpAccessScope::companyAllowed(null, 'ANY'), 'No restriction must allow every factory.');
opAccessAssert(OpAccessScope::companyAllowed(['KMCT'], ' kmct '), 'Company match must ignore case and spaces.');
opAccessAssert(!OpAccessScope::companyAllowed([], 'KMCT') && !OpAccessScope::companyAllowed(['KMCT'], 'DAIKIN'), 'Other factories must be refused.');
// Bus Master and ERP spell some factories differently; Bus Master's EXEDY is ERP's EFM
foreach (['Dauch' => 'AAM', 'EXEDY' => 'EFM', 'EXEDYTHAI' => 'EXEDY', 'TK' => 'THAI TOHKEN', 'MICHELIN' => 'MICHELIN-RY', 'ESSILOR' => 'EOLT', 'LCMT' => 'LCB,LCMT', 'MOLY' => 'MOLNLYCKE', 'POSCO Rayong' => 'POSCO', 'Well Grow' => 'POSCO', 'Vittoria' => 'VITTORIA', 'BSNCR' => 'BSNCR'] as $busMaster => $erp) {
    opAccessAssert(OpAccessScope::companyAllowed([$erp], $busMaster), "{$busMaster} must belong to {$erp}.");
}
opAccessAssert(!OpAccessScope::companyAllowed(['EXEDY'], 'EXEDY') && !OpAccessScope::companyAllowed(['MICHELIN-LA'], 'MICHELIN'), 'Another factory with a similar name must be refused.');
opAccessAssert(OpAccessScope::erpCompanyAllowed(['EXEDY'], 'exedy') && !OpAccessScope::erpCompanyAllowed(['EFM'], 'EXEDY'), 'ERP names must be compared as they are.');
opAccessAssert(OpAccessScope::busMasterNames(['EXEDY', 'EFM', 'POSCO', 'GKN']) === ['EXEDYTHAI', 'EXEDY', 'POSCO RAYONG', 'WELL GROW', 'GKN'], 'Wrong Bus Master names.');
foreach (['requireVehicleReadPermission(true)', 'OpAccessScope::allowedCustomerIds', 'uniqueCustomers($allowed)'] as $needle) {
    opAccessAssert(strpos($bookingSource, $needle) !== false, "booking/customers.php is missing $needle.");
}
echo "OpAccessContractTest passed\n";
