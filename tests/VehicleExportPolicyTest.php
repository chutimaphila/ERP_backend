<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleExportPolicy.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

function vehicleExportPolicyAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function vehicleExportReject(string $json): void
{
    try {
        VehicleExportPolicy::fromJson($json);
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException('Invalid vehicle export request was accepted.');
}

$expected = [
    'VH_CODE' => 'เบอร์รถ',
    'VH_TYPE' => 'ประเภทรถ',
    'VH_REGIS_PLATE' => 'ทะเบียนรถ',
    'VH_REGIS_PROVINCE' => 'จังหวัดทะเบียน',
    'TAX_EXP_DATE' => 'วันสิ้นอายุป้ายทะเบียนภาษี',
    'ACT_EXP_DATE' => 'วันหมดอายุ พ.ร.บ.',
    'INRC_EXP_DATE' => 'วันหมดอายุประกัน',
    'VH_GPS' => 'GPS',
    'OWNER_NAME' => 'เจ้าของรถ',
    'DRIVER_NAME' => 'ผู้ขับรถ',
    'CUSTOMER_SHORT_NAME' => 'บริษัทที่วิ่งงาน',
    'UDATE' => 'อัปเดตล่าสุด',
];
vehicleExportPolicyAssert(VehicleExportPolicy::columns() === $expected, 'Approved field labels or ordering changed.');

$roles = ['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'];
$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
foreach ($roles as $role) {
    vehicleExportPolicyAssert($policy->allows($role, Permission::VEHICLE_EXPORT), 'Approved role cannot export vehicle information.');
    vehicleExportPolicyAssert($policy->allows($role, Permission::VEHICLE_READ), 'Export permission changed vehicle.read.');
    vehicleExportPolicyAssert($policy->allows($role, Permission::VEHICLE_CREATE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'Export changed vehicle.create.');
    vehicleExportPolicyAssert($policy->allows($role, Permission::VEHICLE_UPDATE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'Export changed vehicle.update.');
    vehicleExportPolicyAssert($policy->allows($role, Permission::VEHICLE_DELETE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'Export changed vehicle.delete.');
}
foreach (['Unknown', 'Safety Preview', 'AdminIT-preview', 'safety', ''] as $role) {
    vehicleExportPolicyAssert(!$policy->allows($role, Permission::VEHICLE_EXPORT), 'Unapproved role obtained export permission.');
}

$selected = VehicleExportPolicy::fromJson(json_encode([
    'scope' => 'SELECTED', 'ids' => [9, '10', 9], 'columns' => ['DRIVER_NAME', 'VH_CODE', 'VH_CODE'],
]));
vehicleExportPolicyAssert($selected['ids'] === [9, 10], 'Selected IDs were not validated and deduplicated.');
vehicleExportPolicyAssert($selected['columns'] === ['VH_CODE', 'DRIVER_NAME'], 'Selected columns did not retain canonical order.');

$filtered = VehicleExportPolicy::fromJson(json_encode([
    'scope' => 'FILTERED', 'page' => 100, 'limit' => 1,
    'filters' => ['keyword' => 'VAN', 'customer' => 'C001', 'gps' => 'GPS-X', 'tax_status' => '30_DAYS', 'owner' => 'OTHER'],
]));
vehicleExportPolicyAssert($filtered['filters'] === ['keyword' => 'VAN', 'customer' => 'C001', 'gps' => 'GPS-X', 'tax_status' => '30_DAYS', 'owner' => 'OTHER'], 'Filtered export criteria were not preserved.');
$all = VehicleExportPolicy::fromJson(json_encode([
    'scope' => 'ALL', 'page' => 99, 'limit' => 1,
    'filters' => ['keyword' => 'ignored', 'customer' => 'INVALID'],
]));
vehicleExportPolicyAssert($all['filters'] === ['keyword' => '', 'customer' => 'ALL', 'gps' => 'ALL', 'tax_status' => 'ALL', 'owner' => 'ALL'], 'ALL scope did not ignore filters.');

foreach ([
    '{"scope":"BOGUS"}', '{"scope":"SELECTED"}', '{"scope":"SELECTED","ids":[]}',
    '{"scope":"SELECTED","ids":[0]}', '{"scope":"SELECTED","ids":[-1]}',
    '{"scope":"SELECTED","ids":["1.5"]}', '{"scope":"SELECTED","ids":["999999999999999999999999"]}',
    '{"scope":"SELECTED","ids":["9223372036854775808"]}',
    '{"scope":"ALL","columns":null}',
    '{"scope":"ALL","columns":["VH_CODE); DROP TABLE vehicles_data;--"]}',
    '{"scope":"ALL","columns":["VH_REGIS_FILENAME"]}', '{"scope":"ALL","role":"Admin"}',
    '{"scope":"FILTERED","filters":{"tax_status":"ANY"}}',
] as $invalid) {
    vehicleExportReject($invalid);
}

vehicleExportPolicyAssert(VehicleExportPolicy::csvValue('=1+1') === "'=1+1", 'Formula prefix was not neutralized.');
vehicleExportPolicyAssert(VehicleExportPolicy::csvValue('+SUM(A1)') === "'+SUM(A1)", 'Plus formula prefix was not neutralized.');
vehicleExportPolicyAssert(VehicleExportPolicy::csvValue('-1+1') === "'-1+1", 'Minus formula prefix was not neutralized.');
vehicleExportPolicyAssert(VehicleExportPolicy::csvValue("  @SUM(A1)") === "'  @SUM(A1)", 'Whitespace-prefixed formula was not neutralized.');
vehicleExportPolicyAssert(VehicleExportPolicy::csvValue('Thai text') === 'Thai text', 'Ordinary text was modified.');
vehicleExportPolicyAssert(VehicleExportPolicy::csvValue(null) === '', 'Null CSV values are not empty.');

$routes = require __DIR__ . '/../config/api_routes.php';
$route = $routes['/api/vehicle/export'] ?? null;
vehicleExportPolicyAssert(is_array($route) && $route['method'] === 'POST' && realpath($route['file']) === realpath(__DIR__ . '/../vehicle/export.php'), 'Vehicle export route is not the fixed POST handler.');
$endpoint = file_get_contents(__DIR__ . '/../vehicle/export.php');
vehicleExportPolicyAssert(strpos($endpoint, 'requireVehicleReadPermission()') !== false && strpos($endpoint, 'Permission::VEHICLE_EXPORT') !== false, 'Export does not use the trusted server principal and permission policy.');
vehicleExportPolicyAssert(strpos($endpoint, 'HTTP_X_ROLE') === false && strpos($endpoint, "\$_GET['role']") === false && strpos($endpoint, 'Role Preview') === false, 'Export trusts client-supplied role state.');
vehicleExportPolicyAssert(strpos($endpoint, 'AuthRequestSecurity::hasTrustedOrigin()') !== false && strpos($endpoint, 'AuthSession::verifyCsrfToken') !== false, 'Export request security controls are missing.');
vehicleExportPolicyAssert(strpos($endpoint, "Database::connect('kpattgroup_admin')") !== false && strpos($endpoint, 'connectVehicleWrite') === false, 'Export does not use the read-only Vehicle database connection.');
vehicleExportPolicyAssert(strpos($endpoint, 'Content-Type: text/csv; charset=UTF-8') !== false && strpos($endpoint, 'Content-Disposition: attachment; filename=') !== false, 'CSV response headers are incomplete.');
vehicleExportPolicyAssert(strpos($endpoint, "'vehicle_information_'") !== false && strpos($endpoint, "->format('Ymd')") !== false && strpos($endpoint, "'Cache-Control: no-store") !== false, 'CSV filename is not fixed/safe or cache controls are missing.');
vehicleExportPolicyAssert(strpos($endpoint, '$maxRequestBytes = 65536;') !== false && strpos($endpoint, 'stream_get_contents($input, $maxRequestBytes + 1)') !== false, 'Export request body is not bounded during stream read.');

echo "VehicleExportPolicy tests passed.\n";
