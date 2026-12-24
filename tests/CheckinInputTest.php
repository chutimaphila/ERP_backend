<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/CheckinInput.php';

function ckAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function ckRejects(callable $call, string $label): void
{
    try {
        $call();
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException("Accepted invalid input: {$label}");
}

$assertions = 0;

// session: trimmed text, de-duplicated factory codes, empty optional text becomes null
$session = CheckinInput::session([
    'title' => '  ประชุมความปลอดภัย  ', 'sessionDate' => '2026-12-18', 'location' => ' ', 'audience' => 'driver',
    'customerCodes' => ['CL075', ' CL075 ', 'CL037'],
]);
ckAssert($session === [
    'title' => 'ประชุมความปลอดภัย', 'sessionDate' => '2026-12-18', 'location' => null, 'remarks' => null,
    'audience' => 'driver', 'customerCodes' => ['CL075', 'CL037'], 'driverTypes' => [],
], 'Valid session not normalized: ' . json_encode($session, JSON_UNESCAPED_UNICODE));
$assertions++;

// staff have no factory and "all" is everyone: both filters are dropped
foreach (['staff', 'all'] as $audience) {
    $round = CheckinInput::session([
        'title' => 'x', 'sessionDate' => '2026-12-18', 'audience' => $audience, 'customerCodes' => ['CL075'], 'driverTypes' => ['KPN'],
    ]);
    ckAssert($round['customerCodes'] === [] && $round['driverTypes'] === [], "Round for {$audience} kept a driver filter.");
    $assertions++;
}

// driver types: one type filters, both mean no filter; "-" is the no-factory choice
$kpn = CheckinInput::session([
    'title' => 'x', 'sessionDate' => '2026-12-18', 'audience' => 'driver', 'customerCodes' => ['-', 'CL075'], 'driverTypes' => ['KPN', 'KPN'],
]);
ckAssert($kpn['driverTypes'] === ['KPN'] && $kpn['customerCodes'] === ['-', 'CL075'], 'KPN or no-factory filter lost.');
$both = CheckinInput::session(['title' => 'x', 'sessionDate' => '2026-12-18', 'audience' => 'driver', 'driverTypes' => ['SUB', 'KPN']]);
ckAssert($both['driverTypes'] === [], 'Both driver types should mean no filter.');
$assertions += 2;

$valid = ['title' => 'x', 'sessionDate' => '2026-12-18', 'audience' => 'all'];
foreach ([
    'missing title' => ['title' => '  '] + $valid,
    'bad audience' => ['audience' => 'everyone'] + $valid,
    'bad date' => ['sessionDate' => '2026-02-30'] + $valid,
    'Buddhist year' => ['sessionDate' => '2569-12-18'] + $valid,
    'codes not a list' => ['customerCodes' => 'CL075'] + $valid,
    'bad code' => ['customerCodes' => ["CL'1"]] + $valid,
    'no driver type' => ['driverTypes' => []] + $valid,
    'unknown driver type' => ['driverTypes' => ['EMP']] + $valid,
    'driver types not a list' => ['driverTypes' => 'KPN'] + $valid,
    'title too long' => ['title' => str_repeat('a', 256)] + $valid,
    'control char' => ['title' => "a\x01"] + $valid,
    'list body' => [1, 2],
] as $label => $body) {
    ckRejects(static function () use ($body): void { CheckinInput::session($body); }, $label);
    $assertions++;
}

// rfid: whitespace and leading zeros removed so reader and ERP formats compare equal
ckAssert(CheckinInput::rfid(" 0012345678\r\n") === '12345678', 'Leading zeros or whitespace kept.');
ckAssert(CheckinInput::rfid('00AB12') === 'AB12', 'Hex card rejected.');
$assertions += 2;
foreach (['', '0000', 'ab-12', str_repeat('1', 65), 12345, null] as $tag) {
    ckRejects(static function () use ($tag): void { CheckinInput::rfid($tag); }, 'rfid ' . json_encode($tag));
    $assertions++;
}

// ids and flags
ckAssert(CheckinInput::id('42') === 42 && CheckinInput::flag(false, 'open') === false, 'Valid id or flag rejected.');
$assertions++;
foreach ([0, -1, '4x', 1.5, null] as $id) {
    ckRejects(static function () use ($id): void { CheckinInput::id($id); }, 'id ' . json_encode($id));
    $assertions++;
}
ckRejects(static function (): void { CheckinInput::flag('true', 'open'); }, 'string flag');
$assertions++;

// details: only title and location, trimmed; a blank title is rejected
ckAssert(CheckinInput::details(['title' => ' ใหม่ ', 'location' => '', 'audience' => 'all']) === ['title' => 'ใหม่', 'location' => null], 'details not normalized.');
$assertions++;
foreach ([['title' => ' '], ['location' => 'x'], ['title' => str_repeat('a', 256)], ['title' => 'x', 'location' => 5]] as $bad) {
    ckRejects(static function () use ($bad): void { CheckinInput::details($bad); }, 'details ' . json_encode($bad));
    $assertions++;
}

// remark: optional, trimmed, blank is null, at most 255 characters
ckAssert(CheckinInput::remark(' ลืมบัตร ') === 'ลืมบัตร' && CheckinInput::remark('  ') === null && CheckinInput::remark(null) === null, 'remark not normalized.');
$assertions++;
foreach ([str_repeat('a', 256), 5, ['x']] as $bad) {
    ckRejects(static function () use ($bad): void { CheckinInput::remark($bad); }, 'remark ' . json_encode($bad));
    $assertions++;
}

echo "CheckinInputTest passed ({$assertions} assertions).\n";
