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
    'audience' => 'driver', 'customerCodes' => ['CL075', 'CL037'],
], 'Valid session not normalized: ' . json_encode($session, JSON_UNESCAPED_UNICODE));
$assertions++;

// staff have no factory: the filter is dropped
$staff = CheckinInput::session(['title' => 'x', 'sessionDate' => '2026-12-18', 'audience' => 'staff', 'customerCodes' => ['CL075']]);
ckAssert($staff['customerCodes'] === [], 'Staff round kept a factory filter.');
$assertions++;

$valid = ['title' => 'x', 'sessionDate' => '2026-12-18', 'audience' => 'all'];
foreach ([
    'missing title' => ['title' => '  '] + $valid,
    'bad audience' => ['audience' => 'everyone'] + $valid,
    'bad date' => ['sessionDate' => '2026-02-30'] + $valid,
    'Buddhist year' => ['sessionDate' => '2569-12-18'] + $valid,
    'codes not a list' => ['customerCodes' => 'CL075'] + $valid,
    'bad code' => ['customerCodes' => ["CL'1"]] + $valid,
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

echo "CheckinInputTest passed ({$assertions} assertions).\n";
