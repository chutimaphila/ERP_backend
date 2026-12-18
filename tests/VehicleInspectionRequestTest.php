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
    } catch (InvalidArgumentException $exception) {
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
    'vehicleType' => 'BUS',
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
vehicleInspectionRequestAssert(count($lookupResult) === 7, 'Vehicle lookup did not preserve the existing fields and add vehicleType.');
vehicleInspectionRequestReject(['plate' => ['ambiguous']], 'plate%5B%5D=ambiguous');
try {
    VehicleInspectionRequest::lookup('SYNTHETIC-001', static function (): never {
        throw new InvalidArgumentException('Synthetic backend configuration failure.');
    });
    throw new RuntimeException('Backend invalid-argument failure was swallowed.');
} catch (InvalidArgumentException $e) {
    vehicleInspectionRequestAssert($e->getMessage() === 'Synthetic backend configuration failure.', 'Backend failure was changed during lookup.');
}

function vehicleInspectionSearchReject(array $query, string $rawQuery): void
{
    try {
        VehicleInspectionRequest::vehicleSearch($query, $rawQuery);
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException('Invalid vehicle search query was accepted.');
}

vehicleInspectionSearchReject([], '');
vehicleInspectionSearchReject(['keyword' => '  '], 'keyword=++');
vehicleInspectionSearchReject(['keyword' => ['TEST']], 'keyword%5B%5D=TEST');
vehicleInspectionSearchReject(['keyword' => str_repeat('A', 51)], 'keyword=' . str_repeat('A', 51));
vehicleInspectionSearchReject(['keyword' => "bad\nvalue"], 'keyword=bad%0Avalue');
vehicleInspectionSearchReject(['keyword' => "\xFF"], 'keyword=%FF');
vehicleInspectionSearchReject(['keyword' => 'TEST'], 'keyword=TEST&keyword=OTHER');
vehicleInspectionSearchReject(['keyword' => 'TEST', 'page' => '1'], 'keyword=TEST&page=1&page=2');
vehicleInspectionSearchReject(['keyword' => 'TEST', 'limit' => '0'], 'keyword=TEST&limit=0');
$searchParameters = VehicleInspectionRequest::vehicleSearch(
    ['keyword' => '  TEST  ', 'page' => '2', 'limit' => '20'],
    'keyword=++TEST++&page=2&limit=20'
);
vehicleInspectionRequestAssert($searchParameters === [
    'keyword' => 'TEST', 'page' => 2, 'limit' => 20, 'offset' => 20,
], 'Search parameters were not normalized/paginated correctly.');
$capped = VehicleInspectionRequest::vehicleSearch(
    ['keyword' => 'TEST', 'limit' => '9999'],
    'keyword=TEST&limit=9999'
);
vehicleInspectionRequestAssert($capped['limit'] === 1000, 'Search limit was not bounded by the existing maximum.');
$defaults = VehicleInspectionRequest::vehicleSearch(['keyword' => 'TEST'], 'keyword=TEST');
vehicleInspectionRequestAssert($defaults['page'] === 1 && $defaults['limit'] === 1000, 'Search defaults did not follow Driver Search conventions.');
$thaiKeyword = "\xE0\xB8\x97\xE0\xB8\xB0\xE0\xB9\x80\xE0\xB8\x9A\xE0\xB8\xB5\xE0\xB8\xA2\xE0\xB8\x99";
vehicleInspectionRequestAssert(
    VehicleInspectionRequest::vehicleSearch(['keyword' => $thaiKeyword], 'keyword=thai')['keyword'] === $thaiKeyword,
    'Valid UTF-8 Thai keyword was rejected.'
);

echo "VehicleInspectionRequest tests passed.\n";
