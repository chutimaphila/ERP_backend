<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/TripBilling.php';

function billingAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function billingExpect(string $class, callable $call, string $message): void
{
    try {
        $call();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return;
        }
        throw $e;
    }
    throw new RuntimeException($message);
}

$assertions = 0;

// the cycle asked for
billingAssert(TripBilling::start(null) === null && TripBilling::start('') === null && TripBilling::start('2026-11-26') === '2026-11-26', 'The cycle start is not read.');
billingExpect(InvalidArgumentException::class, static function (): void { TripBilling::start('26/11/2026'); }, 'A bad start is accepted.');
$assertions += 2;

// the body of confirm-many
$round = ['date' => '2026-12-24', 'busNo' => 'UV03', 'roundTime' => '08:00', 'direction' => 'in'];
$body = ['company' => 'UNIVANCE', 'reason' => "  คนขับยังไม่ได้เริ่ม\u{0007}ใช้แอป ", 'rounds' => [$round, ['direction' => 'out', 'roundTime' => '17:00'] + $round]];
$request = TripBilling::confirmRequest($body);
billingAssert($request['company'] === 'UNIVANCE' && $request['reason'] === 'คนขับยังไม่ได้เริ่ม ใช้แอป' && count($request['rounds']) === 2, 'A valid body is rejected or not cleaned.');
billingAssert(array_keys($request['rounds'][1]) === ['date', 'busNo', 'roundTime', 'direction'] && $request['rounds'][1]['direction'] === 'out', 'A round is not passed on as it is.');
billingAssert(count(TripBilling::confirmRequest(['rounds' => array_fill(0, 100, $round)] + $body)['rounds']) === 100, '100 rounds are rejected.');
billingAssert(strlen((string) json_encode(['rounds' => array_fill(0, 100, ['busNo' => str_repeat('A', 20)] + $round), 'reason' => str_repeat('ก', 255)] + $body)) < TripBilling::MAX_BODY_BYTES, 'The largest valid body is over the limit.');
$assertions += 4;
foreach ([
    null,
    'x',
    ['reason' => ' '] + $body,
    ['reason' => null] + $body,
    ['reason' => str_repeat('ก', 256)] + $body,
    ['company' => 'A;DROP'] + $body,
    ['by' => 'someone else'] + $body, // who confirmed comes from the session only
    ['rounds' => []] + $body,
    ['rounds' => ['a' => $round]] + $body,
    ['rounds' => $round] + $body,
    ['rounds' => array_fill(0, 101, $round)] + $body,
    ['rounds' => [['date' => '2026-02-30'] + $round]] + $body,
    ['rounds' => [['direction' => 'up'] + $round]] + $body,
    ['rounds' => [$round + ['reason' => 'x']]] + $body,
    ['rounds' => [$round + ['company' => 'AFT']]] + $body, // one factory per request: the one whose scope is checked
] as $index => $bad) {
    billingExpect(InvalidArgumentException::class, static function () use ($bad): void { TripBilling::confirmRequest($bad); }, "Bad body {$index} is accepted.");
    $assertions++;
}

// the answer of confirm-many
$result = TripBilling::confirmResult(['confirmed' => 1, 'results' => [$round + ['error' => null], $round + ['error' => 'already_confirmed'], $round + ['error' => 'new_reason']]]);
billingAssert($result['confirmed'] === 1 && array_column($result['failed'], 'code') === ['TRIP_ALREADY_CONFIRMED', 'INVALID_REQUEST'] && $result['failed'][0]['busNo'] === 'UV03', 'The failed rounds are wrong.');
billingExpect(UnexpectedValueException::class, static function (): void { TripBilling::confirmResult(['message' => 'x']); }, 'An invalid answer is accepted.');
$assertions += 2;

// the page
$cycle = ['start' => '2026-11-26', 'end' => '2026-12-25', 'until' => '2026-12-28', 'state' => 'open', 'editable' => true];
$driver = [
    'name' => 'Driver A', 'employeeCode' => 'KPN001', 'busNos' => ['UV01'], 'received' => 2, 'counted' => 1, 'unconfirmed' => 1, 'phone' => '0800000000',
    'state' => 'changed', 'confirmed' => ['count' => 3, 'at' => '2026-12-26T02:00:00Z'], 'appCount' => 1, 'confirmsAt' => null,
    'trips' => [
        $round + ['shiftDate' => '2026-12-24', 'route' => 'ระยอง', 'status' => 'confirmed', 'by' => 'op'],
        $round + ['shiftDate' => '2026-12-24', 'route' => null, 'status' => 'missed', 'by' => null],
        $round + ['status' => 'strange'],
    ],
];
$page = TripBilling::page([
    'company' => 'UNIVANCE', 'today' => '2026-12-26', 'source' => 'factory', 'available' => true, 'cycles' => [$cycle, ['start' => 'x'] + $cycle], 'cycle' => $cycle,
    'drivers' => [$driver, ['state' => 'strange'] + $driver, 'x'], 'extra' => ['received' => 4, 'counted' => 3],
]);
billingAssert($page['cycles'] === [$cycle] && $page['cycle'] === $cycle && $page['available'] === true && $page['source'] === 'factory', 'The cycles are wrong.');
billingAssert(count($page['drivers']) === 1 && !isset($page['drivers'][0]['phone']) && $page['drivers'][0]['confirmed'] === ['count' => 3, 'at' => '2026-12-26T02:00:00Z', 'signature' => null], 'The drivers are wrong.');
billingAssert(count($page['drivers'][0]['trips']) === 2 && $page['drivers'][0]['trips'][0]['by'] === 'op' && $page['drivers'][0]['trips'][1]['route'] === null, 'The trips are wrong.');
billingAssert($page['extra'] === ['received' => 4, 'counted' => 3], 'The extra vehicles are wrong.');
$assertions += 4;
foreach ([['message' => 'x'], ['cycle' => $cycle, 'cycles' => [$cycle]], ['cycle' => null, 'cycles' => [], 'drivers' => []]] as $bad) {
    billingExpect(UnexpectedValueException::class, static function () use ($bad): void { TripBilling::page($bad); }, 'An invalid billing answer is accepted.');
    $assertions++;
}

echo "TripBilling tests passed ({$assertions} assertions).\n";
