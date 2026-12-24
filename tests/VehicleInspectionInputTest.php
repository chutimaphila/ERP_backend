<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleInspectionInput.php';

function viAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function viRejects(callable $call, string $label): void
{
    try {
        $call();
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException("Accepted invalid input: {$label}");
}

function viItems(array $failures = []): array
{
    $items = [];
    for ($no = 1; $no <= 32; $no++) {
        $items[] = isset($failures[$no])
            ? ['itemNo' => $no, 'result' => 'FAIL', 'problemType' => 'Broken', 'description' => $failures[$no]]
            : ['itemNo' => $no, 'result' => 'PASS', 'problemType' => 'stale', 'description' => 'stale'];
    }
    return $items;
}

function viBody(array $overrides = []): array
{
    return array_merge([
        'roundId' => 1, 'vehicleId' => 7, 'parentId' => null, 'formType' => 'BUS', 'mileage' => '12000',
        'inspectionDate' => '2026-12-02', 'items' => viItems(), 'additions' => [], 'remarks' => '  ok  ',
    ], $overrides);
}

$assertions = 0;

// rounds
viAssert(VehicleInspectionInput::round(['year' => 2026, 'roundNo' => 4, 'month' => 12]) === ['year' => 2026, 'roundNo' => 4, 'month' => 12, 'remarks' => null], 'Valid round rejected.');
$assertions++;
foreach ([['year' => 2569, 'roundNo' => 1, 'month' => 1], ['year' => 2026, 'roundNo' => 5, 'month' => 1], ['year' => 2026, 'roundNo' => 1, 'month' => 13], ['year' => 2026, 'roundNo' => 1.5, 'month' => 1], 'x', [1, 2, 3]] as $round) {
    viRejects(static function () use ($round): void { VehicleInspectionInput::round($round); }, 'round ' . json_encode($round));
    $assertions++;
}

// all pass, no Addition: PASSED, reinspection date dropped, PASS rows keep no problem type (a note is kept)
$passed = VehicleInspectionInput::inspection(viBody(['reinspectionDate' => '2026-12-01']), true);
viAssert($passed['status'] === 'PASSED' && $passed['reinspectionDate'] === null, 'All-pass inspection is not PASSED.');
viAssert($passed['mileage'] === 12000 && $passed['remarks'] === 'ok', 'Mileage or remarks not normalized.');
viAssert($passed['items'][0]['problemType'] === null && $passed['items'][0]['description'] === 'stale', 'PASS kept a problem type or lost its note.');
$assertions += 3;

// a failed item needs details and a reinspection date on or after the inspection date
$failed = VehicleInspectionInput::inspection(viBody(['items' => viItems([5 => 'Tyre worn']), 'reinspectionDate' => '2026-12-02']), true);
viAssert($failed['status'] === 'PENDING_CORRECTION' && $failed['items'][4]['description'] === 'Tyre worn', 'Failed item not PENDING_CORRECTION.');
$assertions++;
viRejects(static function (): void { VehicleInspectionInput::inspection(viBody(['items' => viItems([5 => 'x'])]), true); }, 'missing reinspectionDate');
viRejects(static function (): void { VehicleInspectionInput::inspection(viBody(['items' => viItems([5 => 'x']), 'reinspectionDate' => '2026-12-01']), true); }, 'reinspection before inspection');
viRejects(static function (): void { VehicleInspectionInput::inspection(viBody(['items' => viItems([5 => '   ']), 'reinspectionDate' => '2026-12-09']), true); }, 'blank failure description');
$assertions += 3;

// any Addition makes it PENDING_CORRECTION even when all 32 pass
$addition = VehicleInspectionInput::inspection(viBody(['additions' => [['name' => 'Seat', 'description' => 'Torn']], 'reinspectionDate' => '2026-12-09']), true);
viAssert($addition['status'] === 'PENDING_CORRECTION' && $addition['additions'][0]['id'] === null, 'Addition does not require correction.');
$assertions++;
viRejects(static function (): void { VehicleInspectionInput::inspection(viBody(['additions' => [['name' => 'Seat', 'description' => '']], 'reinspectionDate' => '2026-12-09']), true); }, 'empty addition description');
$assertions++;

// checklist shape
$items31 = viItems();
array_pop($items31);
$duplicate = viItems();
$duplicate[31]['itemNo'] = 1;
$badResult = viItems();
$badResult[0]['result'] = 'NA';
foreach (['31 items' => $items31, 'duplicate itemNo' => $duplicate, 'N/A result' => $badResult] as $label => $items) {
    viRejects(static function () use ($items): void { VehicleInspectionInput::inspection(viBody(['items' => $items]), true); }, $label);
    $assertions++;
}

// other fields
foreach ([
    'unknown formType' => ['formType' => 'TRUCK'],
    'Buddhist year date' => ['inspectionDate' => '2569-12-02'],
    'impossible date' => ['inspectionDate' => '2026-02-30'],
    'negative mileage' => ['mileage' => -1],
    'missing vehicleId' => ['vehicleId' => null],
    'control character' => ['remarks' => "a\x07b"],
] as $label => $override) {
    viRejects(static function () use ($override): void { VehicleInspectionInput::inspection(viBody($override), true); }, $label);
    $assertions++;
}

// update takes id instead of round/vehicle/parent
$update = VehicleInspectionInput::inspection(['id' => '9'] + viBody(), false);
viAssert($update['id'] === 9 && !array_key_exists('roundId', $update), 'Update shape is wrong.');
$assertions++;

// appointments: codes trimmed and de-duplicated, at least one factory
$appointment = VehicleInspectionInput::appointment(['planId' => 2, 'date' => '2026-12-02', 'location' => ' K-PATT ', 'customerCodes' => ['A01', ' A01', 'B2']], true);
viAssert($appointment === ['planId' => 2, 'date' => '2026-12-02', 'location' => 'K-PATT', 'customerCodes' => ['A01', 'B2']], 'Appointment shape is wrong.');
viAssert(VehicleInspectionInput::appointment(['id' => 4, 'date' => '2026-12-02', 'location' => 'X', 'customerCodes' => ['A']], false)['id'] === 4, 'Appointment update id is wrong.');
$assertions += 2;
foreach ([
    'no factories' => ['customerCodes' => []],
    'code too long' => ['customerCodes' => ['ABCDEF']],
    'non-string code' => ['customerCodes' => [12]],
    'no location' => ['location' => ''],
    'bad date' => ['date' => '2026-13-01'],
    'no plan' => ['planId' => null],
] as $label => $override) {
    viRejects(static function () use ($override): void {
        VehicleInspectionInput::appointment($override + ['planId' => 2, 'date' => '2026-12-02', 'location' => 'K-PATT', 'customerCodes' => ['A01']], true);
    }, $label);
    $assertions++;
}

// plans: vehicle group is an allow-list, title required
$plan = VehicleInspectionInput::plan(['year' => 2026, 'roundNo' => 4, 'month' => 12, 'vehicleGroup' => 'subcontract', 'title' => ' Plan ']);
viAssert($plan === ['year' => 2026, 'roundNo' => 4, 'month' => 12, 'vehicleGroup' => 'subcontract', 'title' => 'Plan', 'open' => false], 'Plan shape is wrong.');
$assertions++;
// a new round starts closed; only a JSON true opens it
foreach ([[true, true], ['true', false], [1, false]] as [$sent, $expected]) {
    viAssert(VehicleInspectionInput::plan(['year' => 2026, 'roundNo' => 4, 'month' => 12, 'vehicleGroup' => 'company', 'title' => 'P', 'open' => $sent])['open'] === $expected, 'Plan open flag is wrong.');
    $assertions++;
}
foreach (['bad group' => ['vehicleGroup' => 'other'], 'no title' => ['title' => ''], 'round 5' => ['roundNo' => 5]] as $label => $override) {
    viRejects(static function () use ($override): void {
        VehicleInspectionInput::plan($override + ['year' => 2026, 'roundNo' => 4, 'month' => 12, 'vehicleGroup' => 'company', 'title' => 'P']);
    }, $label);
    $assertions++;
}

// registrations: required plate, driver, mileage and factory; result derived from the items
$regBase = ['registrationPlate' => 'X', 'driverName' => 'D', 'drivingLicenseType' => 'ท.2', 'formType' => 'VAN', 'inspectionDate' => '2026-12-16',
    'mileage' => '12345', 'customerCode' => ' C01 ', 'customerName' => 'ABC · ABC Co., Ltd.'];
$registration = VehicleInspectionInput::registration(['registrationPlate' => ' 1กข 123 ', 'driverName' => 'Synthetic Driver'] + $regBase + viBody(), true);
viAssert($registration['registrationPlate'] === '1กข 123' && $registration['result'] === 'PASSED', 'Registration shape is wrong.');
viAssert(!array_key_exists('id', $registration) && count($registration['items']) === 32, 'Registration items are wrong.');
viAssert($registration['mileage'] === 12345 && $registration['customerCode'] === 'C01' && $registration['drivingLicenseType'] === 'ท.2',
    'Registration mileage, factory or licence type is wrong.');
$assertions += 3;
foreach (['no plate' => ['registrationPlate' => ''], 'no driver' => ['driverName' => null], 'bad type' => ['formType' => 'TRUCK'],
    'no mileage' => ['mileage' => null], 'negative mileage' => ['mileage' => -1], 'no factory' => ['customerCode' => ''],
    'no factory name' => ['customerName' => null], 'no licence type' => ['drivingLicenseType' => null],
    'unknown licence type' => ['drivingLicenseType' => 'ใบอนุญาตเป็นผู้ขับรถทุกประเภทชนิดที่ 2']] as $label => $override) {
    viRejects(static function () use ($override, $regBase): void {
        VehicleInspectionInput::registration($override + $regBase + viBody(), true);
    }, $label);
    $assertions++;
}
// FAIL without a problem type is accepted (no longer asked for); the description is still required
$failItems = viItems([14 => 'ยางหมด']);
unset($failItems[13]['problemType']);
$noType = VehicleInspectionInput::registration(['items' => $failItems] + $regBase + viBody(), true);
viAssert($noType['items'][13]['problemType'] === null && $noType['result'] === 'PENDING_CORRECTION', 'FAIL without a problem type was not accepted.');
$failItems[13]['description'] = ' ';
viRejects(static function () use ($failItems, $regBase): void {
    VehicleInspectionInput::registration(['items' => $failItems] + $regBase + viBody(), true);
}, 'FAIL without a description');
$assertions += 2;

// search filters: a round or a bounded date range
$filters = VehicleInspectionInput::inspectionFilters(['dateFrom' => '2026-12-01', 'dateTo' => '2026-12-31', 'firstOnly' => '1', 'status' => 'PENDING_CORRECTION']);
viAssert($filters['roundId'] === null && $filters['firstOnly'] && !$filters['findings'] && $filters['status'] === 'PENDING_CORRECTION', 'Filter shape is wrong.');
viAssert(VehicleInspectionInput::inspectionFilters(['roundId' => '3'])['roundId'] === 3, 'Round filter is wrong.');
viAssert(VehicleInspectionInput::inspectionFilters(['customerCode' => ' A01 '])['customerCode'] === 'A01', 'Factory-only filter is wrong.');
$noFactory = VehicleInspectionInput::inspectionFilters(['noCustomer' => '1']);
viAssert($noFactory['noCustomer'] && $noFactory['customerCode'] === null, 'No-factory filter is wrong.');
viAssert(!VehicleInspectionInput::inspectionFilters(['roundId' => '3'])['noCustomer'], 'noCustomer defaulted on.');
viRejects(static function (): void {
    VehicleInspectionInput::inspectionFilters(['noCustomer' => '1', 'customerCode' => 'A01']);
}, 'customerCode and noCustomer together');
$assertions += 6;
foreach ([
    'nothing' => [],
    'blank factory only' => ['customerCode' => '  '],
    'only from' => ['dateFrom' => '2026-12-01'],
    'reversed' => ['dateFrom' => '2026-12-31', 'dateTo' => '2026-12-01'],
    'over a year' => ['dateFrom' => '2025-01-01', 'dateTo' => '2026-12-31'],
    'bad status' => ['roundId' => '1', 'status' => 'X'],
] as $label => $query) {
    viRejects(static function () use ($query): void { VehicleInspectionInput::inspectionFilters($query); }, $label);
    $assertions++;
}

// round window: the round's month or the next one (December rolls into January)
VehicleInspectionInput::assertRoundWindow('2026-12-01', 2026, 12);
VehicleInspectionInput::assertRoundWindow('2027-01-31', 2026, 12);
VehicleInspectionInput::assertRoundWindow('2026-03-31', 2026, 2);
$assertions += 3;
foreach ([['2026-11-30', 2026, 12], ['2027-02-01', 2026, 12], ['2026-04-01', 2026, 2]] as [$date, $year, $month]) {
    viRejects(static function () use ($date, $year, $month): void {
        VehicleInspectionInput::assertRoundWindow($date, $year, $month);
    }, "window {$date}");
    $assertions++;
}

echo "VehicleInspectionInputTest: {$assertions} assertions passed\n";
