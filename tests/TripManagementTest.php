<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/TripManagement.php';

function tripAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function tripExpectInvalid(callable $call): void
{
    try {
        $call();
    } catch (InvalidArgumentException $e) {
        return;
    }
    throw new RuntimeException('Expected InvalidArgumentException was not thrown.');
}

$assertions = 0;

// factory + date
tripAssert(TripManagement::company('SOLSTICE') === 'SOLSTICE' && TripManagement::company('LCB,LCMT') === 'LCB,LCMT' && TripManagement::company('Daikin (Rayong)') === 'Daikin (Rayong)', 'Valid factory rejected.');
foreach ([null, '', ' SOLSTICE', 'A;DROP', str_repeat('A', 101), ['SOLSTICE'], 5] as $bad) {
    tripExpectInvalid(static function () use ($bad): void {
        TripManagement::company($bad);
    });
    $assertions++;
}
tripAssert(TripManagement::date('2026-12-10') === '2026-12-10', 'Valid date rejected.');
foreach ([null, '', '2026-02-30', '10/12/2026', '2026-12-10 00:00', '2569-13-01'] as $bad) {
    tripExpectInvalid(static function () use ($bad): void {
        TripManagement::date($bad);
    });
    $assertions++;
}
$assertions += 2;

// unlock body
$ok = ['company' => 'SOLSTICE', 'date' => '2026-12-10', 'busNo' => 'S05', 'roundTime' => '17:00', 'direction' => 'out', 'reason' => "  ลืมสแกน\u{0007}โทรมาแจ้ง  "];
$request = TripManagement::unlockRequest($ok);
tripAssert($request === ['company' => 'SOLSTICE', 'date' => '2026-12-10', 'busNo' => 'S05', 'roundTime' => '17:00', 'direction' => 'out', 'reason' => 'ลืมสแกน โทรมาแจ้ง'], 'Unlock body is not cleaned.');
tripAssert(TripManagement::unlockRequest(['reason' => '   '] + $ok)['reason'] === null, 'Blank reason must become null.');
$noReason = $ok;
unset($noReason['reason']);
tripAssert(TripManagement::unlockRequest($noReason)['reason'] === null, 'Missing reason must be allowed.');
$assertions += 3;
$badBodies = [
    null,
    'text',
    [],
    ['busNo' => ' S05'] + $ok,
    ['busNo' => "S05\n"] + $ok,
    ['busNo' => "S\u{200B}05"] + $ok,
    ['busNo' => "S05\xff"] + $ok,
    ['busNo' => str_repeat('ก', 21)] + $ok,
    ['busNo' => ''] + $ok,
    ['busNo' => 5] + $ok,
    ['roundTime' => '1700'] + $ok,
    ['roundTime' => '17:00:00'] + $ok,
    ['direction' => 'IN'] + $ok,
    ['direction' => null] + $ok,
    ['reason' => str_repeat('ก', 256)] + $ok,
    ['reason' => ['x']] + $ok,
    ['reason' => "\xff\xfe"] + $ok,
    ['company' => ''] + $ok,
    ['date' => '2026-12-32'] + $ok,
];
foreach ($badBodies as $body) {
    tripExpectInvalid(static function () use ($body): void {
        TripManagement::unlockRequest($body);
    });
    $assertions++;
}
tripAssert(TripManagement::unlockRequest(['reason' => str_repeat('ก', 255)] + $ok)['reason'] === str_repeat('ก', 255), '255 Thai characters must fit.');
// OP may type a plate, or any other name, as the bus number in the queue system (2026-12-25)
foreach (['ฮธ5759', '1นค8055', '30-2255', '27', 'D01/D02', 'รถเสริม 1', str_repeat('ก', 20)] as $typed) {
    tripAssert(TripManagement::unlockRequest(['busNo' => $typed] + $ok)['busNo'] === $typed, "The bus number {$typed} must be accepted.");
    $assertions++;
}
$assertions++;

// who unlocked
tripAssert(TripManagement::unlockedBy(['id' => 'abc', 'displayName' => 'OP Somchai']) === 'OP Somchai', 'Display name not used.');
tripAssert(TripManagement::unlockedBy(['id' => 42]) === 'ERP user 42', 'Id fallback not used.');
tripAssert(TripManagement::unlockedBy([]) === 'ERP user', 'Empty fallback not used.');
tripAssert(mb_strlen(TripManagement::unlockedBy(['displayName' => str_repeat('ข', 150)])) === 100, 'Name not cut at 100.');
$assertions += 4;

// by: the shift day or the calendar day (2026-12-18); nothing sent = the calendar day, as before
tripAssert(TripManagement::by(null) === 'date' && TripManagement::by('') === 'date', 'Nothing sent must mean date.');
tripAssert(TripManagement::by('shift') === 'shift' && TripManagement::by('date') === 'date', 'Valid modes must pass.');
$assertions += 2;
foreach (['SHIFT', 'calendar', ['shift'], 1] as $bad) {
    tripExpectInvalid(static function () use ($bad): void {
        TripManagement::by($bad);
    });
    $assertions++;
}

// rows: whitelist + canUnlock
$base = [
    'date' => '2026-12-09',
    'busNo' => 'S05',
    'roundTime' => '17:00',
    'direction' => 'out',
    'route' => ['code' => 'R1', 'name' => 'Route 1'],
    'passengerCount' => 12,
    'out' => '17:00',
    'arrive' => '18:10',
    'from' => 'Factory',
    'to' => 'Stop 9',
    'removedFromPlan' => false,
    'driver' => ['name' => 'Driver A', 'employeeCode' => 'SUB001', 'phone' => '0800000000'],
    'status' => 'missed',
    'scanUntil' => '2026-12-09T12:10:00Z',
    'confirmedAt' => null,
    'confirmedAtThai' => null,
    'confirmedBy' => null,
    'location' => null,
    'unlock' => null,
    'lineUserId' => 'Uxxxxxxxx',
];
$rows = TripManagement::rows([$base], '2026-12-11');
tripAssert(count($rows) === 1 && $rows[0]['canUnlock'] === true, 'A missed round with a driver must be unlockable.');
tripAssert(!array_key_exists('lineUserId', $rows[0]) && !array_key_exists('phone', $rows[0]['driver']), 'Unlisted fields leaked.');
tripAssert($rows[0]['route'] === 'Route 1' && $rows[0]['passengerCount'] === 12 && $rows[0]['driver'] === ['name' => 'Driver A', 'employeeCode' => 'SUB001'], 'Row fields are wrong.');
$assertions += 3;
tripAssert($rows[0]['shiftDate'] === null, 'An answer without shiftDate must give null.');
$early = TripManagement::rows([['date' => '2026-12-10', 'shiftDate' => '2026-12-09', 'roundTime' => '05:00'] + $base], '2026-12-11')[0];
tripAssert($early['date'] === '2026-12-10' && $early['shiftDate'] === '2026-12-09', 'The shift day is not passed on.');
$assertions += 2;

$location = ['status' => 'at_vehicle', 'distanceM' => 40, 'nearMeters' => 300, 'phone' => ['lat' => 13.1, 'lng' => 100.9, 'accuracyM' => 10], 'vehicle' => ['lat' => 13.1, 'lng' => 100.9, 'at' => 'x']];
$confirmed = TripManagement::rows([['status' => 'confirmed', 'confirmedAt' => '2026-12-09T10:05:00Z', 'confirmedAtThai' => '17:05', 'confirmedBy' => ['name' => 'Driver A', 'employeeCode' => 'SUB001'], 'location' => $location] + $base], '2026-12-11')[0];
tripAssert($confirmed['location']['phone'] === ['lat' => 13.1, 'lng' => 100.9, 'accuracyM' => 10], 'Scan coordinates must be preserved.');
// the vehicle's GPS at the scan, for the map in the round's panel (2026-12-16)
tripAssert($confirmed['location']['vehicle'] === ['lat' => 13.1, 'lng' => 100.9, 'at' => 'x'] && $confirmed['location']['nearMeters'] === 300, 'Vehicle point at the scan must be passed on.');
$noPoints = TripManagement::rows([['status' => 'confirmed', 'location' => ['status' => 'no_phone_location', 'phone' => null, 'vehicle' => ['lat' => 'x', 'lng' => 100.9], 'distanceM' => null]] + $base], '2026-12-11')[0];
tripAssert($noPoints['location']['phone'] === null && $noPoints['location']['vehicle'] === null && $noPoints['location']['nearMeters'] === null, 'Invalid points must be dropped.');
$assertions += 1;
tripAssert($confirmed['flags'] === [], 'No flags means an empty list.');
$flagged = TripManagement::rows([['status' => 'confirmed', 'flags' => ['away', 'made_up', ['x'], 'shared_code']] + $base], '2026-12-11')[0];
tripAssert($flagged['flags'] === ['away', 'shared_code'], 'Only known scan flags may pass.');
tripAssert($confirmed['canUnlock'] === false && $confirmed['confirmedAtThai'] === '17:05', 'Confirmed row is wrong.');
$assertions += 2;

$unlock = ['at' => '2026-12-10T02:00:00Z', 'by' => 'OP', 'until' => '2026-12-11T02:00:00Z', 'reason' => null, 'active' => true];
$unlocked = TripManagement::rows([['status' => 'unlocked', 'unlock' => $unlock] + $base], '2026-12-11')[0];
tripAssert($unlocked['canUnlock'] === false && $unlocked['unlock'] === $unlock, 'Unlocked row is wrong.');
$assertions++;

$cases = [
    'pending' => ['status' => 'pending'],
    'removed' => ['removedFromPlan' => true],
    'future' => ['date' => '2026-12-12'],
];
foreach ($cases as $name => $change) {
    tripAssert(TripManagement::rows([$change + $base], '2026-12-11')[0]['canUnlock'] === false, "canUnlock must be false: {$name}.");
    $assertions++;
}
tripAssert(TripManagement::rows([['date' => '2026-11-01'] + $base], '2026-12-11')[0]['canUnlock'] === true, 'Any day back must be unlockable.');
tripAssert(TripManagement::rows([['driver' => null] + $base], '2026-12-11')[0]['canUnlock'] === true, 'A round with no driver must be unlockable.');
$assertions++;
tripAssert(TripManagement::rows(['junk', 5, null], '2026-12-11') === [], 'Non-array rows must be skipped.');
$assertions += 2;
try {
    TripManagement::rows(null, '2026-12-11');
    throw new RuntimeException('Invalid trips answer accepted.');
} catch (UnexpectedValueException $e) {
    $assertions++;
}

// unlock answers
[$s, $code, $data] = TripManagement::unlockResult(['status' => 201, 'data' => ['duplicate' => false, 'unlock' => $unlock, 'driver' => ['name' => 'Driver A', 'employeeCode' => 'SUB001']]]);
tripAssert($s === 200 && $code === 'TRIP_UNLOCKED' && $data === ['duplicate' => false, 'until' => '2026-12-11T02:00:00Z', 'driver' => ['name' => 'Driver A', 'employeeCode' => 'SUB001']], 'Unlock success is wrong.');
tripAssert(TripManagement::unlockResult(['status' => 200, 'data' => ['duplicate' => true]])[2]['duplicate'] === true, 'Duplicate unlock is wrong.');
$assertions += 2;
$errors = [
    'not_found' => [404, 'TRIP_NOT_FOUND'],
    'too_old' => [422, 'TRIP_TOO_OLD'],
    'already_confirmed' => [409, 'TRIP_ALREADY_CONFIRMED'],
    'still_open' => [409, 'TRIP_STILL_OPEN'],
    'removed_from_plan' => [409, 'TRIP_REMOVED_FROM_PLAN'],
    'no_driver' => [409, 'TRIP_NO_DRIVER'],
    'something else' => [422, 'INVALID_REQUEST'],
];
foreach ($errors as $message => [$status, $expected]) {
    $result = TripManagement::unlockResult(['status' => $status === 422 && $message === 'something else' ? 422 : $status, 'data' => ['message' => $message]]);
    tripAssert($result === [$status, $expected, null], "Unlock error mapping is wrong: {$message}.");
    $assertions++;
}

// unlock: a round OP cut (2026-12-14)
tripAssert(TripManagement::unlockResult(['status' => 409, 'data' => ['message' => 'cut']]) === [409, 'TRIP_CUT', null], 'Unlock of a cut round is wrong.');
$assertions++;

// confirm / cut body: the reason is required (2026-12-14)
$action = TripManagement::actionRequest(['reason' => "  มือถือคนขับพัง\u{0007} "] + $ok);
tripAssert($action['reason'] === 'มือถือคนขับพัง' && $action['busNo'] === 'S05' && $action['direction'] === 'out', 'Action body is not cleaned.');
$assertions++;
foreach ([$noReason, ['reason' => '   '] + $ok, ['reason' => null] + $ok, ['reason' => str_repeat('ก', 256)] + $ok, ['by' => 'Someone'] + $ok, ['busNo' => 'S05 '] + $ok] as $body) {
    tripExpectInvalid(static function () use ($body): void {
        TripManagement::actionRequest($body);
    });
    $assertions++;
}

// rows: opConfirm / cut + canConfirm / canCut (2026-12-14)
$by = ['at' => '2026-12-09T03:00:00Z', 'by' => 'OP', 'reason' => 'มือถือพัง', 'extra' => 'x'];
$opRow = TripManagement::rows([['status' => 'confirmed', 'opConfirm' => $by] + $base], '2026-12-11')[0];
tripAssert($opRow['opConfirm'] === ['at' => '2026-12-09T03:00:00Z', 'by' => 'OP', 'reason' => 'มือถือพัง', 'signature' => null] && $opRow['cut'] === null, 'opConfirm row is wrong.');
tripAssert($opRow['canConfirm'] === false && $opRow['canCut'] === true && $opRow['canUnlock'] === false, 'A confirmed round can be cut, not confirmed again.');
$cutRow = TripManagement::rows([['status' => 'cut', 'cut' => $by] + $base], '2026-12-11')[0];
tripAssert($cutRow['cut']['reason'] === 'มือถือพัง' && $cutRow['canConfirm'] === false && $cutRow['canCut'] === false && $cutRow['canUnlock'] === false, 'A cut round allows nothing.');
$assertions += 3;
foreach (['missed', 'pending', 'unlocked'] as $status) {
    $row = TripManagement::rows([['status' => $status] + $base], '2026-12-11')[0];
    tripAssert($row['canConfirm'] === true && $row['canCut'] === true, "OP may confirm and cut a {$status} round.");
    $assertions++;
}
foreach (['removed' => ['removedFromPlan' => true], 'future' => ['date' => '2026-12-12']] as $name => $change) {
    $row = TripManagement::rows([$change + $base], '2026-12-11')[0];
    tripAssert($row['canConfirm'] === false && $row['canCut'] === false, "canConfirm / canCut must be false: {$name}.");
    $assertions++;
}

// confirm / cut answers
[$s, $code, $data] = TripManagement::confirmResult(['status' => 201, 'data' => ['opConfirm' => $by, 'driver' => ['name' => 'Driver A', 'employeeCode' => 'SUB001', 'phone' => '080']]]);
tripAssert($s === 200 && $code === 'TRIP_CONFIRMED' && $data === ['opConfirm' => ['at' => '2026-12-09T03:00:00Z', 'by' => 'OP', 'reason' => 'มือถือพัง', 'signature' => null], 'driver' => ['name' => 'Driver A', 'employeeCode' => 'SUB001'], 'signature' => null], 'Confirm success is wrong.');
tripAssert(TripManagement::confirmResult(['status' => 201, 'data' => ['opConfirm' => $by, 'driver' => null]])[2]['driver'] === null, 'Confirm with no driver is wrong.');
[$s, $code, $data] = TripManagement::cutResult(['status' => 201, 'data' => ['cut' => $by]]);
tripAssert($s === 200 && $code === 'TRIP_CUT_DONE' && $data === ['cut' => ['at' => '2026-12-09T03:00:00Z', 'by' => 'OP', 'reason' => 'มือถือพัง']], 'Cut success is wrong.');
$assertions += 3;
$actionErrors = [
    'not_found' => [404, 'TRIP_NOT_FOUND'],
    'already_confirmed' => [409, 'TRIP_ALREADY_CONFIRMED'],
    'not_yet' => [409, 'TRIP_NOT_YET'],
    'cut' => [409, 'TRIP_CUT'],
    'removed_from_plan' => [409, 'TRIP_REMOVED_FROM_PLAN'],
    'outside_billing_cycle' => [409, 'TRIP_OUTSIDE_BILLING_CYCLE'],
    'something else' => [422, 'INVALID_REQUEST'],
];
foreach ($actionErrors as $message => [$status, $expected]) {
    $answer = ['status' => $status, 'data' => ['message' => $message]];
    tripAssert(TripManagement::confirmResult($answer) === [$status, $expected, null] && TripManagement::cutResult($answer) === [$status, $expected, null], "Action error mapping is wrong: {$message}.");
    $assertions++;
}

echo "TripManagement tests passed ({$assertions} assertions).\n";
