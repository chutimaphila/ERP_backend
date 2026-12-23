<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/GpsVehicleRepository.php';

function assertGpsRepo(bool $passed, string $message): void
{
    if (!$passed) throw new RuntimeException('GPS vehicle repository assertion failed: ' . $message);
}

$port = getenv('NEWERP_SYNTHETIC_MARIADB_PORT');
if (!$port) {
    echo "Skipped: set NEWERP_SYNTHETIC_MARIADB_PORT for GPS vehicle repository fixtures.\n";
    exit;
}
if (!ctype_digit($port) || (int) $port < 10000 || (int) $port > 65535) throw new RuntimeException('Invalid fixture port.');
$db = new PDO("mysql:host=127.0.0.1;port={$port};dbname=kpattgroup_admin;charset=utf8mb4", 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false
]);
$db->exec('CREATE TEMPORARY TABLE kpattgroup_admin.vehicles_data (ID INT PRIMARY KEY, VH_CODE VARCHAR(15) NOT NULL,
    VH_REGIS_PLATE VARCHAR(50) NOT NULL, VH_REGIS_PROVINCE VARCHAR(50) NOT NULL, DRIVER_CODE VARCHAR(6) NULL,
    DRIVER_NAME VARCHAR(100) NULL, UDATE DATETIME NULL) ENGINE=InnoDB');
$db->exec('CREATE TEMPORARY TABLE kpattgroup_admin.employee_mt (ID INT PRIMARY KEY, EMPLOYEE_CODE VARCHAR(6),
    TEL VARCHAR(11) NOT NULL, RESIGN DATE NULL, UDATE DATETIME NULL) ENGINE=InnoDB');
$db->exec("INSERT INTO vehicles_data VALUES
    (1, 'V1', 'SYN-1', 'Test', '000001', 'Synthetic A', NULL),
    (2, 'V2', 'SYN-2', 'Test', '000002', 'Synthetic B', NULL),
    (3, 'V3', 'SYN-3', 'Test', '', NULL, NULL)");
$db->exec("INSERT INTO employee_mt VALUES (10, '000001', '0800000001', NULL, NULL),
    (20, '000002', '0800000002', NULL, NULL), (21, '000002', '0800000003', NULL, NULL), (30, '000003', '0800000009', '2026-01-01', NULL)");
// Temporary tables are visible only to their own connection, so read and write share it here.
$repo = new GpsVehicleRepository($db, $db);
$now = '2026-12-23 10:00:00';

$page = $repo->page(1, 2);
assertGpsRepo($page['total'] === 3 && array_column($page['items'], 'ID') === [1, 2], 'paging');
assertGpsRepo($page['items'][0]['TEL'] === '0800000001', 'TEL joined');
assertGpsRepo($page['items'][1]['TEL'] === null, 'ambiguous driver code gives no TEL');
assertGpsRepo($repo->find(3)['TEL'] === null && $repo->find(99) === null, 'blank code and missing vehicle');

$row = $repo->update(1, ['VH_REGIS_PLATE' => 'SYN-9', 'DRIVER_NAME' => 'Synthetic Z', 'TEL' => '0899999999'], $now);
assertGpsRepo($row['VH_REGIS_PLATE'] === 'SYN-9' && $row['DRIVER_NAME'] === 'Synthetic Z' && $row['TEL'] === '0899999999'
    && $row['DRIVER_CODE'] === '000001', 'update returns new row');
assertGpsRepo($db->query('SELECT UDATE FROM employee_mt WHERE ID = 10')->fetchColumn() === $now, 'employee UDATE');
assertGpsRepo($repo->update(99, ['VH_CODE' => 'X'], $now) === null, 'missing vehicle');

try {
    $repo->update(2, ['VH_REGIS_PLATE' => 'SYN-9'], $now);
    throw new RuntimeException('Duplicate plate accepted.');
} catch (GpsVehicleException $expected) {
    assertGpsRepo($expected->status() === 409, 'duplicate is 409');
}
try {
    $repo->update(2, ['VH_CODE' => 'CHANGED', 'TEL' => '0811111111'], $now);
    throw new RuntimeException('TEL on ambiguous driver accepted.');
} catch (GpsVehicleException $expected) {
    assertGpsRepo($expected->status() === 422, 'ambiguous TEL is 422');
}
assertGpsRepo($db->query('SELECT VH_CODE FROM vehicles_data WHERE ID = 2')->fetchColumn() === 'V2', 'failed TEL rolls back vehicle change');

echo "GPS vehicle repository checks passed.\n";
