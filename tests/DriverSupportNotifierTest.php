<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../objects/DriverSupportNotifier.php';

function dsnAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$token = str_repeat('a1B2', 12);
$message = ['id' => 'x', 'audience' => ['type' => 'EMPLOYEE', 'codes' => ['001234']], 'body' => ['สวัสดี']];
$configure = static function (array $values): void {
    foreach (['DRIVER_SUPPORT_NOTIFY_ENABLED', 'DRIVER_SUPPORT_NOTIFY_URL', 'DRIVER_SUPPORT_NOTIFY_TOKEN', 'DRIVER_SUPPORT_NOTIFY_TIMEOUT'] as $key) {
        unset($_ENV[$key]);
    }
    foreach ($values as $key => $value) {
        $_ENV[$key] = $value;
    }
};
$answer = static function (int $status, string $body, array &$captured): callable {
    return static function (...$args) use ($status, $body, &$captured): array {
        $captured[] = $args;
        return ['status' => $status, 'body' => $body];
    };
};
$on = ['DRIVER_SUPPORT_NOTIFY_ENABLED' => 'true', 'DRIVER_SUPPORT_NOTIFY_URL' => 'https://ds.invalid/api/erp/notifications', 'DRIVER_SUPPORT_NOTIFY_TOKEN' => $token];

// no driver wins over everything and sends nothing
$captured = [];
$configure($on);
$result = (new DriverSupportNotifier($answer(201, '{}', $captured)))->deliver(['audience' => ['type' => 'EMPLOYEE', 'codes' => []]] + $message);
dsnAssert($result === ['status' => 'NO_DRIVER', 'error' => null] && $captured === [], 'A message without a driver must not be sent.');

// off by default
$configure([]);
$result = (new DriverSupportNotifier($answer(201, '{}', $captured)))->deliver($message);
dsnAssert($result === ['status' => 'DISABLED', 'error' => null] && $captured === [], 'Disabled must not send.');

// sent: POST to the configured URL with the Bearer token, the JSON body and the 5 s default timeout
$configure($on);
$result = (new DriverSupportNotifier($answer(201, '{"status":"success"}', $captured)))->deliver($message);
dsnAssert($result === ['status' => 'SENT', 'error' => null], 'A 201 must be SENT.');
dsnAssert($captured[0][0] === 'https://ds.invalid/api/erp/notifications' && $captured[0][1] === 'POST' && $captured[0][4] === 5, 'URL/method/timeout is wrong.');
dsnAssert(in_array('Authorization: Bearer ' . $token, $captured[0][2], true), 'Bearer token missing.');
dsnAssert(json_decode($captured[0][3], true) === $message, 'Body is not the message.');

// a duplicate id answered 200 is delivered too
$result = (new DriverSupportNotifier($answer(200, '{"status":"success"}', $captured)))->deliver($message);
dsnAssert($result['status'] === 'SENT', 'A 200 (already received) must be SENT.');

// business errors keep the HTTP status and the contract code
$result = (new DriverSupportNotifier($answer(400, '{"status":"error","code":"INVALID_FIELD"}', $captured)))->deliver($message);
dsnAssert($result === ['status' => 'FAILED', 'error' => 'HTTP 400 INVALID_FIELD'], 'A 400 must be FAILED with its code.');

// 401 / 5xx / not JSON: FAILED, never the token or the body
foreach ([[401, '{}'], [503, 'down'], [201, 'not json']] as [$status, $body]) {
    $result = (new DriverSupportNotifier($answer($status, $body, $captured)))->deliver($message);
    dsnAssert($result['status'] === 'FAILED' && strpos((string) $result['error'], $token) === false && strpos((string) $result['error'], 'down') === false, 'HTTP ' . $status . ' must be FAILED.');
}
$result = (new DriverSupportNotifier(static function (): array { throw new RuntimeException('timeout'); }))->deliver($message);
dsnAssert($result['status'] === 'FAILED', 'A transport failure must be FAILED.');

// bad configuration: FAILED (CONFIGURATION), nothing sent
$before = count($captured);
foreach ([
    ['DRIVER_SUPPORT_NOTIFY_URL' => 'http://ds.invalid/api/erp/notifications'],
    ['DRIVER_SUPPORT_NOTIFY_URL' => 'https://ds.invalid/api/erp/notifications?x=1'],
    ['DRIVER_SUPPORT_NOTIFY_URL' => 'https://ds.invalid/'],
    ['DRIVER_SUPPORT_NOTIFY_TOKEN' => 'short'],
    ['DRIVER_SUPPORT_NOTIFY_TIMEOUT' => '0'],
] as $bad) {
    $configure($bad + $on);
    $result = (new DriverSupportNotifier($answer(201, '{}', $captured)))->deliver($message);
    dsnAssert($result === ['status' => 'FAILED', 'error' => 'CONFIGURATION'], 'Bad configuration must fail: ' . json_encode($bad));
}
dsnAssert(count($captured) === $before, 'Bad configuration must not send.');

$configure([]);
echo "DriverSupportNotifierTest: ok\n";
