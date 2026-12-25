<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/TripSummary.php';

function summaryAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function summaryExpect(string $class, callable $call): void
{
    try {
        $call();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return;
        }
        throw $e;
    }
    throw new RuntimeException("Expected {$class} was not thrown.");
}

$assertions = 0;

// period: from ≤ to, at most 31 days
summaryAssert(TripSummary::period('2026-12-01', '2026-12-31') === ['from' => '2026-12-01', 'to' => '2026-12-31'], 'A calendar month is rejected.');
summaryAssert(TripSummary::period('2026-08-21', '2026-09-20') === ['from' => '2026-08-21', 'to' => '2026-09-20'], 'A 21–20 cycle is rejected.');
summaryAssert(TripSummary::period('2026-12-15', '2026-12-15')['to'] === '2026-12-15', 'One day is rejected.');
summaryAssert(TripSummary::period('2026-02-01', '2026-03-03')['to'] === '2026-03-03', '31 days over February are rejected.');
$assertions += 4;
foreach ([
    ['2026-12-31', '2026-12-01'],
    ['2026-12-15', '2027-01-15'],
    ['2026-12-01', '2027-01-01'],
    [null, '2026-12-31'],
    ['2026-12-01', ''],
    ['2026-12-01', '2026-12-32'],
    [['2026-12-01'], '2026-12-31'],
] as [$from, $to]) {
    summaryExpect(InvalidArgumentException::class, static function () use ($from, $to): void {
        TripSummary::period($from, $to);
    });
    $assertions++;
}

// rows
$base = [
    'date' => '2026-12-04', 'shiftDate' => '2026-12-04', 'busNo' => 'BE01', 'roundTime' => '07:10', 'direction' => 'in',
    'route' => ['code' => 'R01', 'name' => 'บางแสน (รถบัส)'], 'passengerCount' => 30,
    'status' => 'confirmed', 'scanUntil' => '2026-12-04T02:00:00Z',
    'confirmedAt' => '2026-12-04T00:20:00Z', 'confirmedAtThai' => '07:20',
    'confirmedBy' => ['name' => 'Driver A', 'employeeCode' => 'KPN001'],
    'driver' => ['name' => 'Driver A', 'employeeCode' => 'KPN001', 'source' => 'scan'],
    'location' => ['status' => 'at_vehicle', 'distanceM' => 12, 'phone' => ['lat' => 13.1, 'lng' => 100.9, 'accuracyM' => 5]],
    'unlock' => null, 'opConfirm' => null, 'cut' => null, 'removedFromPlan' => false,
];
$rows = TripSummary::rows([
    $base,
    ['busNo' => 'BE02', 'status' => 'confirmed', 'confirmedBy' => null, 'confirmedAtThai' => null,
        'opConfirm' => ['at' => '2026-12-04T05:00:00Z', 'by' => 'OP A', 'reason' => 'โทรศัพท์พัง']] + $base,
    ['busNo' => 'VE01', 'status' => 'cut', 'cut' => ['at' => '2026-12-04T05:00:00Z', 'by' => 'OP B', 'reason' => 'ไม่ได้วิ่ง']] + $base,
    ['busNo' => 'VE02', 'status' => 'missed', 'route' => ['code' => 'R09', 'name' => '']] + $base,
    ['busNo' => 'VE03', 'status' => 'missed', 'removedFromPlan' => true] + $base,
    ['busNo' => 'VE04', 'status' => 'confirmed', 'removedFromPlan' => true] + $base,
    ['status' => 'unknown'] + $base,
    ['direction' => 'IN'] + $base,
    ['busNo' => ''] + $base,
    'not a row',
]);
summaryAssert(count($rows) === 5, 'Wrong rows kept: ' . count($rows));
summaryAssert($rows[0] === [
    'date' => '2026-12-04', 'shiftDate' => '2026-12-04', 'busNo' => 'BE01', 'roundTime' => '07:10', 'direction' => 'in',
    'route' => 'บางแสน (รถบัส)', 'status' => 'confirmed',
    'driver' => ['name' => 'Driver A', 'employeeCode' => 'KPN001'],
    'confirmedBy' => ['name' => 'Driver A', 'employeeCode' => 'KPN001'],
    'confirmedAtThai' => '07:20', 'opConfirm' => null, 'cut' => null,
    'extraVehicle' => false, 'extraNo' => null, 'extraLink' => null,
], 'A scanned round is not passed on as expected.');
summaryAssert($rows[1]['opConfirm'] === ['by' => 'OP A', 'reason' => 'โทรศัพท์พัง'] && $rows[1]['confirmedBy'] === null, 'An OP confirm is lost.');
summaryAssert($rows[2]['status'] === 'cut' && $rows[2]['cut'] === ['by' => 'OP B', 'reason' => 'ไม่ได้วิ่ง'], 'A cut is lost.');
summaryAssert($rows[3]['route'] === 'R09', 'The route code must stand in for an empty name.');
summaryAssert($rows[4]['busNo'] === 'VE04', 'A confirmed round taken out of the plan later must stay.');
$assertions += 6;
// the shift day (2026-12-18): an early out round keeps its calendar date and carries the day before as shiftDate
$early = TripSummary::rows([['date' => '2026-12-05', 'shiftDate' => '2026-12-04', 'roundTime' => '05:00', 'direction' => 'out'] + $base])[0];
summaryAssert($early['date'] === '2026-12-05' && $early['shiftDate'] === '2026-12-04', 'The shift day is not passed on.');
$older = $base;
unset($older['shiftDate']);
summaryAssert(TripSummary::rows([$older])[0]['shiftDate'] === null, 'An answer without shiftDate must give null.');
$assertions += 2;
// an extra vehicle (2026-12-22): flagged, with the link's driver name and plate (never the code)
$extra = TripSummary::rows([['busNo' => 'S12', 'extraVehicle' => true, 'extraNo' => 2, 'extraLink' => ['id' => 7, 'driverName' => 'สมชาย', 'plate' => '', 'code' => '123456']] + $base])[0];
summaryAssert($extra['extraVehicle'] === true && $extra['extraNo'] === 2 && $extra['extraLink'] === ['id' => 7, 'driverName' => 'สมชาย', 'plate' => null], 'An extra vehicle is not passed on.');
summaryAssert(TripSummary::rows([['extraVehicle' => 'yes', 'extraLink' => ['id' => '7']] + $base])[0]['extraLink'] === null, 'A bad extra link must give null.');
foreach ([null, 0, -1, '2', 2.0] as $bad) {
    summaryAssert(TripSummary::rows([['extraVehicle' => true, 'extraNo' => $bad] + $base])[0]['extraNo'] === null, 'A bad extra number must give null.');
    $assertions++;
}
$assertions += 2;
foreach ($rows as $row) {
    summaryAssert(!array_key_exists('location', $row) && !array_key_exists('passengerCount', $row) && !array_key_exists('unlock', $row), 'A field the tables do not need is passed on.');
    $assertions++;
}
summaryExpect(UnexpectedValueException::class, static function (): void {
    TripSummary::rows(null);
});
$assertions++;

// vehicles: every bus once, natural order, the driver bound now
$vehicles = TripSummary::vehicles([
    ['busNo' => 'VE10', 'driver' => null, 'boundAt' => null],
    ['busNo' => 'BE01', 'plate' => '30-3201', 'plateProvince' => 'ชบ', 'driver' => ['name' => 'Driver A', 'employeeCode' => 'KPN001'], 'boundAt' => '2026-12-01T00:00:00Z'],
    ['busNo' => 'VE02', 'plate' => '', 'driver' => ['name' => '', 'employeeCode' => '']],
    ['busNo' => 'BE01', 'driver' => null],
    ['busNo' => 'S12', 'extraVehicle' => true, 'driver' => null],
    ['busNo' => '27', 'driver' => null], // digits only: an integer key in PHP
    ['busNo' => ''],
    'x',
]);
summaryAssert($vehicles === [
    ['busNo' => '27', 'plate' => null, 'plateProvince' => null, 'extraVehicle' => false, 'driver' => null],
    ['busNo' => 'BE01', 'plate' => '30-3201', 'plateProvince' => 'ชบ', 'extraVehicle' => false, 'driver' => ['name' => 'Driver A', 'employeeCode' => 'KPN001']],
    ['busNo' => 'S12', 'plate' => null, 'plateProvince' => null, 'extraVehicle' => true, 'driver' => null],
    ['busNo' => 'VE02', 'plate' => null, 'plateProvince' => null, 'extraVehicle' => false, 'driver' => null],
    ['busNo' => 'VE10', 'plate' => null, 'plateProvince' => null, 'extraVehicle' => false, 'driver' => null],
], 'Vehicle list is wrong.');
$assertions++;
summaryExpect(UnexpectedValueException::class, static function (): void {
    TripSummary::vehicles('x');
});
$assertions++;

echo "TripSummary tests passed ({$assertions} assertions).\n";
