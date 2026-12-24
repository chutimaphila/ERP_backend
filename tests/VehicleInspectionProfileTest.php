<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleInspectionRepository.php';

// Vehicle data added to the inspection detail. In-memory SQLite, synthetic data only.

function viProfileAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$admin = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec('CREATE TABLE vehicles_data (ID INTEGER PRIMARY KEY, VH_CODE TEXT, VH_REGIS_PROVINCE TEXT, DRIVER_CODE TEXT NULL, DRIVER_NAME TEXT NULL)');
$admin->exec('CREATE TABLE employee_mt (EMPLOYEE_CODE TEXT, FNAME TEXT, LNAME TEXT, DRIVER_LC_TYPE TEXT NULL)');
$admin->exec("INSERT INTO vehicles_data VALUES (1, 'V1', 'Test Province', 'D1', 'Test Driver'), (2, 'V2', '', NULL, NULL), (3, 'V3', 'Test Province', 'D1', 'Other Name')");
$admin->exec("INSERT INTO employee_mt VALUES ('D1', 'Test', 'Driver', 'T2')");
$repository = new VehicleInspectionRepository($admin, new PDO('sqlite::memory:'));

viProfileAssert($repository->profile(1) === [
    'vehicleCode' => 'V1', 'province' => 'Test Province', 'driverName' => 'Test Driver', 'drivingLicenseType' => 'T2',
], 'Complete vehicle data was not returned.');
viProfileAssert($repository->profile(2) === [
    'vehicleCode' => 'V2', 'province' => null, 'driverName' => null, 'drivingLicenseType' => null,
], 'Blank vehicle data must be null.');
viProfileAssert($repository->profile(3)['drivingLicenseType'] === null, 'A licence must not be shown for a driver whose name differs.');
viProfileAssert(array_filter($repository->profile(99)) === [], 'A deleted vehicle must return nulls.');

echo "VehicleInspectionProfileTest passed (4 assertions).\n";
