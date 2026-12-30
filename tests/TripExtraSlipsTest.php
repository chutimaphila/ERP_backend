<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/TripExtraSlips.php';
require_once __DIR__ . '/../objects/TripExtraLinks.php';

$assertions = 0;
$check = static function (bool $ok, string $message) use (&$assertions): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    $assertions++;
};
$refused = static function (string $class, callable $call) use ($check): void {
    try {
        $call();
    } catch (Throwable $e) {
        $check($e instanceof $class, 'Expected ' . $class . ', got ' . get_class($e) . '.');

        return;
    }
    throw new RuntimeException('Expected ' . $class . ' was not thrown.');
};

$day = ['company' => 'AFT', 'date' => '2026-12-28', 'busNo' => 'ฮธ5759'];
$body = $day + ['bank' => 'กสิกรไทย', 'accountNumber' => '123-4-56789-0', 'accountName' => "  อำนาจ\u{200B} ตัวอย่าง ", 'phone' => '081-234 5678'];
$none = ['branchCode' => null, 'driverId' => null, 'useBankBook' => false];
$check(TripExtraSlips::saveRequest($body) === $day + ['bank' => 'กสิกรไทย', 'accountNumber' => '1234567890', 'accountName' => 'อำนาจ  ตัวอย่าง', 'phone' => '0812345678'] + $none, 'A valid slip is read wrong.');
// 2026-12-30: branch code, the saved driver OP picked, and "attach the bank book page"
$more = TripExtraSlips::saveRequest(['branchCode' => '01-23', 'driverId' => 7, 'useBankBook' => true] + $body);
$check($more['branchCode'] === '0123' && $more['driverId'] === 7 && $more['useBankBook'] === true, 'The 2026-12-30 fields are read wrong.');
$check(TripExtraSlips::saveRequest(['branchCode' => ''] + $body)['branchCode'] === null, 'The branch code must be optional.');
$check(TripExtraSlips::saveRequest(['phone' => ''] + $body)['phone'] === null, 'The phone must be optional.');
$check(TripExtraSlips::showRequest($day) === $day, 'A valid show request is read wrong.');
foreach ([null, 'x', $day, ['by' => 'someone else'] + $body, ['tripCount' => 9] + $body, ['date' => '28/12/2026'] + $body, ['busNo' => ' x'] + $body, ['bank' => ''] + $body,
    ['accountNumber' => '12345'] + $body, ['accountNumber' => 1234567890] + $body, ['accountNumber' => str_repeat('1', 16)] + $body, ['accountNumber' => '12345678x0'] + $body,
    ['accountName' => ' '] + $body, ['accountName' => str_repeat('ก', 201)] + $body, ['phone' => '12'] + $body, ['phone' => ['0812345678']] + $body,
    ['branchCode' => 'ก1'] + $body, ['branchCode' => str_repeat('1', 11)] + $body, ['driverId' => '7'] + $body, ['driverId' => 0] + $body, ['useBankBook' => 'yes'] + $body] as $bad) {
    $refused(InvalidArgumentException::class, static function () use ($bad): void {
        TripExtraSlips::saveRequest($bad);
    });
}
$refused(InvalidArgumentException::class, static function () use ($body): void {
    TripExtraSlips::showRequest($body);
});

// answers
$slip = $day + ['tripCount' => 2, 'bank' => 'กสิกรไทย', 'accountNumber' => '1234567890', 'accountName' => 'อำนาจ ตัวอย่าง', 'phone' => null, 'by' => 'OP A', 'at' => '2026-12-28T11:30:00Z'];
[$status, , $data, $driver] = TripExtraSlips::result(['status' => 200, 'data' => ['slip' => $slip + ['id' => 5]]]);
$check($status === 200 && $data == $slip + ['branchCode' => null, 'files' => [], 'signature' => null] && !array_key_exists('id', $data) && $driver === null, 'A slip is passed on wrong.');
$file = ['id' => 3, 'name' => 'สมุด.jpg', 'mime' => 'image/jpeg', 'size' => 100, 'by' => 'OP A', 'at' => '2026-12-30T01:00:00Z'];
$saved = ['id' => 9, 'name' => 'สมชาย', 'plate' => '70-1234', 'phone' => null, 'bank' => 'กสิกรไทย', 'branchCode' => '0123', 'accountName' => 'สมชาย',
    'accountLast4' => '7890', 'hasBankBook' => true, 'lastCompany' => 'AFT', 'lastDate' => '2026-12-28', 'accountNumber' => '1234567890'];
[, , $data, $driver] = TripExtraSlips::result(['status' => 200, 'data' => ['slip' => $slip + ['branchCode' => '0123', 'files' => [$file, ['id' => 'x']]], 'driver' => $saved + ['secret' => 1]]]);
$check($data['branchCode'] === '0123' && $data['files'] === [$file], 'Branch code and files are passed on wrong.');
$check($driver === $saved, 'The saved driver is passed on wrong.');
$check(TripExtraSlips::result(['status' => 404, 'data' => ['message' => 'not_found']]) === [404, 'EXTRA_SLIP_NOT_FOUND', null, null], 'not_found is mapped wrong.');
$check(TripExtraSlips::result(['status' => 409, 'data' => ['message' => 'no_trips']]) === [409, 'EXTRA_SLIP_NO_TRIPS', null, null], 'no_trips is mapped wrong.');
$check(TripExtraSlips::result(['status' => 422, 'data' => ['message' => 'The bank field is invalid.']]) === [422, 'INVALID_REQUEST', null, null], 'Other errors are mapped wrong.');
foreach ([[], ['slip' => 'x'], ['slip' => ['tripCount' => 0] + $slip], ['slip' => ['accountNumber' => null] + $slip]] as $broken) {
    $refused(UnexpectedValueException::class, static function () use ($broken): void {
        TripExtraSlips::result(['status' => 200, 'data' => $broken]);
    });
}

// the day's list: that a slip was made, never the account
$vehicles = TripExtraLinks::vehicles([['busNo' => 'A1', 'slip' => $slip], ['busNo' => 'A2', 'slip' => null], ['busNo' => 'A3']]);
$check($vehicles[0]['slip'] === ['tripCount' => 2, 'by' => 'OP A', 'at' => '2026-12-28T11:30:00Z'], 'The list must say a slip was made, without the account.');
$check($vehicles[1]['slip'] === null && $vehicles[2]['slip'] === null, 'No slip must read as null.');

echo "TripExtraSlips tests passed ({$assertions} assertions).\n";
