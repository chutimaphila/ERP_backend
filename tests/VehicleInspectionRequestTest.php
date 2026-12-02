<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleInspectionRequest.php';

function vehicleInspectionRequestAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function vehicleInspectionRequestReject(array $query, string $rawQuery): void
{
    try {
        VehicleInspectionRequest::registrationPlate($query, $rawQuery);
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('Invalid plate query was accepted.');
}

vehicleInspectionRequestReject([], '');
vehicleInspectionRequestReject(['plate' => ''], 'plate=');
vehicleInspectionRequestReject(['plate' => '   '], 'plate=+++');
vehicleInspectionRequestReject(['plate' => ['A', 'B']], 'plate%5B0%5D=A&plate%5B1%5D=B');
vehicleInspectionRequestReject(['plate' => 'SECOND'], 'plate=FIRST&plate=SECOND');
vehicleInspectionRequestReject(['plate' => str_repeat('A', 51)], 'plate=' . str_repeat('A', 51));
vehicleInspectionRequestReject(['plate' => "ABC\nDEF"], 'plate=ABC%0ADEF');
vehicleInspectionRequestReject(['plate' => "\xFF"], 'plate=%FF');

$trimmed = VehicleInspectionRequest::registrationPlate(
    ['plate' => '  ทะเบียน-001  '],
    'plate=++%E0%B8%97%E0%B8%B0%E0%B9%80%E0%B8%9A%E0%B8%B5%E0%B8%A2%E0%B8%99-001++'
);
vehicleInspectionRequestAssert($trimmed === 'ทะเบียน-001', 'Plate whitespace was not trimmed.');
$maximum = str_repeat('ท', 50);
vehicleInspectionRequestAssert(
    VehicleInspectionRequest::registrationPlate(['plate' => $maximum], 'plate=synthetic') === $maximum,
    'A valid 50 character UTF-8 plate was rejected.'
);

$thaiOverLimit = str_repeat("\xE0\xB8\x97", 51);
vehicleInspectionRequestReject(['plate' => $thaiOverLimit], 'plate=' . urlencode($thaiOverLimit));

$lookupPlate = null;
$vehicle = [
    'vehicleId' => '42',
    'registrationPlate' => 'SYNTHETIC-001',
    'driverName' => null,
    'customerFactory' => null,
    'customerShortName' => null,
    'drivingLicenseType' => null,
];
$lookupResult = VehicleInspectionRequest::lookup(
    VehicleInspectionRequest::registrationPlate(['plate' => ' SYNTHETIC-001 '], 'plate=+SYNTHETIC-001+'),
    static function (string $plate) use (&$lookupPlate, $vehicle): array {
        $lookupPlate = $plate;
        return $vehicle;
    }
);
vehicleInspectionRequestAssert($lookupPlate === 'SYNTHETIC-001', 'Lookup did not receive the trimmed exact plate.');
vehicleInspectionRequestAssert($lookupResult === $vehicle && is_string($lookupResult['vehicleId']), 'Lookup did not preserve the repository response shape.');
vehicleInspectionRequestAssert(array_keys($lookupResult) === array_keys($vehicle), 'Lookup exposed unexpected fields.');
vehicleInspectionRequestAssert(count($lookupResult) === 6, 'Vehicle lookup did not preserve the six-field response contract.');
vehicleInspectionRequestReject(['plate' => ['ambiguous']], 'plate%5B%5D=ambiguous');
try {
    VehicleInspectionRequest::lookup('SYNTHETIC-001', static function (): never {
        throw new InvalidArgumentException('Synthetic backend configuration failure.');
    });
    throw new RuntimeException('Backend invalid-argument failure was swallowed.');
} catch (InvalidArgumentException $e) {
    vehicleInspectionRequestAssert($e->getMessage() === 'Synthetic backend configuration failure.', 'Backend failure was changed during lookup.');
}

echo "VehicleInspectionRequest tests passed.\n";
