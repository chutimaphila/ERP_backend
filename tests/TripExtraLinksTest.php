<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/TripExtraLinks.php';

function extraAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function extraExpect(string $class, callable $call): void
{
    try {
        $call();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return;
        }
        throw new RuntimeException('Expected ' . $class . ', got ' . get_class($e) . '.');
    }
    throw new RuntimeException('Expected ' . $class . ' was not thrown.');
}

$assertions = 0;

// create: one vehicle's day + optional driver name / plate (cleaned, trimmed, empty = null)
$request = TripExtraLinks::createRequest(['company' => 'AFT', 'date' => '2026-12-22', 'busNo' => 'AFT12', 'driverName' => "  สมชาย\u{200B} ใจดี ", 'plate' => '']);
extraAssert($request === ['company' => 'AFT', 'date' => '2026-12-22', 'busNo' => 'AFT12', 'driverName' => 'สมชาย  ใจดี', 'plate' => null], 'A valid create request is read wrong.');
extraAssert(TripExtraLinks::createRequest(['company' => 'AFT', 'date' => '2026-12-22', 'busNo' => 'AFT12'])['driverName'] === null, 'The driver name must be optional.');
// a Thai plate typed as the bus number in the queue system (2026-12-25)
extraAssert(TripExtraLinks::createRequest(['company' => 'HDMC', 'date' => '2026-12-22', 'busNo' => 'ฮธ5759'])['busNo'] === 'ฮธ5759', 'A plate must be accepted as the bus number.');
$assertions += 3;
foreach ([
    null,
    'x',
    ['company' => 'AFT', 'date' => '2026-12-22', 'busNo' => 'AFT12', 'by' => 'someone else'],
    ['company' => 'AFT', 'date' => '2026-12-22', 'busNo' => 'AFT12 '],
    ['company' => 'AFT', 'date' => '2026-12-22', 'busNo' => ['AFT12']],
    ['company' => 'AFT', 'date' => '2026-12-22'],
    ['company' => 'AFT', 'date' => '22/12/2026', 'busNo' => 'AFT12'],
    ['company' => 'AFT', 'date' => '2026-12-22', 'busNo' => 'AFT12', 'driverName' => str_repeat('ก', 201)],
    ['company' => 'AFT', 'date' => '2026-12-22', 'busNo' => 'AFT12', 'plate' => str_repeat('1', 31)],
    ['company' => 'AFT', 'date' => '2026-12-22', 'busNo' => 'AFT12', 'plate' => 5],
] as $bad) {
    extraExpect(InvalidArgumentException::class, static function () use ($bad): void {
        TripExtraLinks::createRequest($bad);
    });
    $assertions++;
}

// show / revoke: only { id } with a positive whole number
extraAssert(TripExtraLinks::idRequest(['id' => 7]) === 7, 'A valid id is read wrong.');
$assertions++;
foreach ([null, [], ['id' => '7'], ['id' => 0], ['id' => -1], ['id' => 7.0], ['id' => 7, 'company' => 'AFT'], ['link' => 7]] as $bad) {
    extraExpect(InvalidArgumentException::class, static function () use ($bad): void {
        TripExtraLinks::idRequest($bad);
    });
    $assertions++;
}

// vehicles: only the fields the page needs; bad rounds dropped; never a code
$link = ['id' => 7, 'company' => 'AFT', 'date' => '2026-12-22', 'busNo' => 'AFT12', 'driverName' => 'สมชาย', 'plate' => null,
    'state' => 'active', 'validUntil' => '2026-12-23T16:59:59Z', 'lastLoginAt' => null, 'createdBy' => 'OP A', 'createdAt' => '2026-12-22T01:00:00Z', 'code' => '482'];
$vehicles = TripExtraLinks::vehicles([
    ['busNo' => 'AFT12', 'extraNo' => 2, 'passengerCount' => 14, 'confirmed' => 1, 'total' => 2, 'link' => $link, 'rounds' => [
        ['date' => '2026-12-22', 'roundTime' => '08:00', 'direction' => 'in', 'route' => 'R1', 'from' => 'A', 'to' => 'B', 'passengerCount' => 9,
            'opensAt' => '2026-12-22T00:10:00Z', 'status' => 'confirmed', 'confirmedAt' => '2026-12-22T01:05:00Z'],
        ['roundTime' => '17:00', 'direction' => 'out', 'status' => 'nonsense'],
        ['roundTime' => '17:00', 'direction' => 'OUT', 'status' => 'open'],
        'x',
    ]],
    ['busNo' => 'FC02', 'extraNo' => '3', 'rounds' => 'x', 'link' => ['id' => '9'], 'passengerCount' => -3],
    ['busNo' => ''],
    'x',
]);
extraAssert(count($vehicles) === 2, 'Wrong vehicles kept.');
extraAssert($vehicles[0]['extraNo'] === 2 && $vehicles[1]['extraNo'] === null, 'The number of an extra vehicle is passed on wrong.');
extraAssert($vehicles[0]['rounds'] === [['roundTime' => '08:00', 'direction' => 'in', 'route' => 'R1', 'from' => 'A', 'to' => 'B', 'passengerCount' => 9, 'status' => 'confirmed', 'confirmedAt' => '2026-12-22T01:05:00Z']], 'Rounds are passed on wrong.');
extraAssert($vehicles[0]['link']['driverName'] === 'สมชาย' && !array_key_exists('code', $vehicles[0]['link']), 'The list must never carry the code.');
extraAssert($vehicles[1]['link'] === null && $vehicles[1]['rounds'] === [] && $vehicles[1]['passengerCount'] === 0, 'A bad vehicle row is not cleaned.');
extraAssert(TripExtraLinks::link(['id' => 1, 'state' => 'weird'])['state'] === 'expired', 'An unknown state must read as expired.');
$assertions += 6;
extraExpect(UnexpectedValueException::class, static function (): void {
    TripExtraLinks::vehicles(null);
});
$assertions++;

// link answers
[$status, $code, $data] = TripExtraLinks::linkResult(['status' => 201, 'data' => ['link' => $link, 'code' => '482', 'url' => 'https://staging.khungpattana.com/kpndriver/x/abc']], 'EXTRA_LINK_CREATED');
extraAssert($status === 200 && $code === 'EXTRA_LINK_CREATED' && $data['code'] === '482' && $data['url'] === 'https://staging.khungpattana.com/kpndriver/x/abc' && $data['link']['id'] === 7, 'A made link is passed on wrong.');
$assertions++;
foreach ([
    'not_found' => [404, 'EXTRA_NOT_FOUND'],
    'too_old' => [422, 'EXTRA_TOO_OLD'],
    'revoked' => [409, 'EXTRA_LINK_REVOKED'],
    'something_else' => [422, 'INVALID_REQUEST'],
] as $message => [$wantStatus, $wantCode]) {
    extraAssert(TripExtraLinks::linkResult(['status' => 409, 'data' => ['message' => $message]], 'X') === [$wantStatus, $wantCode, null], "Error {$message} is mapped wrong.");
    $assertions++;
}
foreach ([['link' => $link, 'code' => '48', 'url' => 'https://x'], ['link' => $link, 'code' => '482915', 'url' => 'https://x'], ['link' => $link, 'code' => '482', 'url' => 'javascript:alert(1)'], ['code' => '482', 'url' => 'https://x']] as $broken) {
    extraExpect(UnexpectedValueException::class, static function () use ($broken): void {
        TripExtraLinks::linkResult(['status' => 200, 'data' => $broken], 'X');
    });
    $assertions++;
}

// the trip pages: an extra vehicle's round carries the flag and the link's driver (never the code)
$row = TripManagement::rows([['date' => '2026-12-22', 'busNo' => 'S12', 'roundTime' => '08:00', 'direction' => 'in', 'status' => 'confirmed',
    'extraVehicle' => true, 'extraNo' => 3, 'extraLink' => ['id' => 7, 'driverName' => 'สมชาย', 'plate' => '1กข 1234', 'code' => '482']]], '2026-12-22')[0];
extraAssert($row['extraVehicle'] === true && $row['extraNo'] === 3 && $row['extraLink'] === ['id' => 7, 'driverName' => 'สมชาย', 'plate' => '1กข 1234'], 'The trip page loses the extra vehicle.');
$plain = TripManagement::rows([['date' => '2026-12-22', 'busNo' => 'S01', 'status' => 'missed']], '2026-12-22')[0];
extraAssert($plain['extraVehicle'] === false && $plain['extraNo'] === null && $plain['extraLink'] === null, 'A plain round must not be an extra vehicle.');
$assertions += 2;

echo "TripExtraLinks tests passed ({$assertions} assertions).\n";
