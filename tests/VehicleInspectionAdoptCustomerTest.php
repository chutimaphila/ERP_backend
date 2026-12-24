<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleInspectionStore.php';

// Entries saved without a factory: the "อื่นๆ" filter, and moving under the factory once the vehicle gets one.
// In-memory SQLite copies of the columns the store reads; synthetic data only.

function viAdoptAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE vi_inspections (id INTEGER PRIMARY KEY, round_id INTEGER, parent_id INTEGER NULL, vehicle_id INTEGER,
    registration_plate TEXT, customer_code TEXT NULL, form_type TEXT, inspection_date TEXT, status TEXT, reinspection_date TEXT NULL,
    recorded_by_name TEXT, created_at TEXT, updated_at TEXT NULL, updated_by_name TEXT NULL)');
$vehicles = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$vehicles->exec('CREATE TABLE vehicles_data (ID INTEGER PRIMARY KEY, VH_REGIS_PLATE TEXT, VH_CODE TEXT, VH_TYPE TEXT, M_CUSTOMER TEXT NULL)');
$customers = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$customers->exec('CREATE TABLE customer_data (CODE TEXT, SHORT_NAME TEXT, FULL_NAME TEXT)');
$customers->exec("INSERT INTO customer_data VALUES ('A01', 'ALPHA', 'Alpha Co.'), ('B02', 'BETA', 'Beta Co.')");

// vehicle 1: no factory yet; vehicle 2: factory set later by Admin; vehicle 3: entry already under B02
$vehicles->exec("INSERT INTO vehicles_data VALUES (1, 'T-1', 'V1', 'VAN', NULL), (2, 'T-2', 'V2', 'VAN', ' A01 '), (3, 'T-3', 'V3', 'BUS', 'A01')");
$insert = $db->prepare("INSERT INTO vi_inspections VALUES (?, 1, ?, ?, ?, ?, 'VAN', '2026-12-20', 'PASSED', NULL, 'Tester', '2026-12-20 09:00:00', NULL, NULL)");
foreach ([[1, null, 1, 'T-1', null], [2, null, 2, 'T-2', null], [3, 2, 2, 'T-2', null], [4, null, 3, 'T-3', 'B02']] as $row) {
    $insert->execute($row);
}

$store = new VehicleInspectionStore($db, $vehicles, $customers);
$filters = ['roundId' => 1, 'dateFrom' => null, 'dateTo' => null, 'customerCode' => null, 'noCustomer' => true, 'status' => null,
    'firstOnly' => false, 'findings' => false];
$others = $store->searchInspections($filters, null);
viAdoptAssert(array_column($others, 'id') === [1], 'Only the vehicle still without a factory belongs to "อื่นๆ".');

$codes = $db->query('SELECT id, customer_code FROM vi_inspections ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
viAdoptAssert($codes[2] === 'A01' && $codes[3] === 'A01', 'Entries (and their correction) did not move to the new factory.');
viAdoptAssert($codes[4] === 'B02', 'An entry that already had a factory lost its snapshot.');

$alpha = $store->searchInspections(['noCustomer' => false, 'customerCode' => 'A01'] + $filters, null);
viAdoptAssert(array_column($alpha, 'id') === [2, 3] && $alpha[0]['customerShortName'] === 'ALPHA', 'Moved entries are not listed under the factory.');

// an Operation user's search still adopts, but sees only its own factories
viAdoptAssert($store->searchInspections(['noCustomer' => false] + $filters, ['B02']) !== [], 'Scoped search failed.');

echo "VehicleInspectionAdoptCustomerTest passed (5 assertions).\n";
