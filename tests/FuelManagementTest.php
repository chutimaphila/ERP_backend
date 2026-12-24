<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/FuelManagement.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

$assertions = 0;
function fuelAssert(bool $ok, string $message): void
{
    global $assertions;
    $assertions++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
function fuelThrows(callable $call, string $class, string $message): void
{
    try {
        $call();
    } catch (Throwable $exception) {
        fuelAssert($exception instanceof $class, $message . ' (' . get_class($exception) . ')');
        return;
    }
    fuelAssert(false, $message);
}

// list query
fuelAssert(FuelManagement::listQuery(['state' => 'waiting']) === ['state' => 'waiting'], 'Waiting needs no dates.');
fuelAssert(FuelManagement::listQuery(['state' => 'waiting', 'from' => '', 'to' => '2026-12-24']) === ['state' => 'waiting', 'to' => '2026-12-24'], 'One date is enough for waiting.');
fuelAssert(FuelManagement::listQuery(['state' => 'done', 'from' => '2026-12-01', 'to' => '2026-12-24']) === ['state' => 'done', 'from' => '2026-12-01', 'to' => '2026-12-24'], 'Done range changed.');
foreach ([[], ['state' => 'x'], ['state' => 'done'], ['state' => 'done', 'from' => '2026-12-24', 'to' => '2026-12-01'], ['state' => 'done', 'from' => '2026-01-01', 'to' => '2026-12-01'], ['state' => 'done', 'from' => '2026-02-30', 'to' => '2026-03-01'], ['state' => 'waiting', 'from' => ['x']]] as $bad) {
    fuelThrows(static function () use ($bad): void { FuelManagement::listQuery($bad); }, InvalidArgumentException::class, 'Bad list query accepted: ' . json_encode($bad));
}

// bill
$bill = ['id' => 5, 'billNo' => " 000965\t", 'cardId' => 2];
fuelAssert(FuelManagement::billRequest($bill) === ['id' => 5, 'billNo' => '000965', 'cardId' => 2], 'Bill was not cleaned.');
foreach ([null, 'x', ['id' => '5'] + $bill, ['id' => 0] + $bill, ['billNo' => ' '] + $bill, ['billNo' => str_repeat('1', 31)] + $bill, ['cardId' => null] + $bill, ['by' => 'someone else'] + $bill, ['replace' => true] + $bill] as $bad) {
    fuelThrows(static function () use ($bad): void { FuelManagement::billRequest($bad); }, InvalidArgumentException::class, 'Bad bill accepted: ' . json_encode($bad));
}

// card
$card = ['id' => null, 'name' => 'VIP05', 'number' => '1234 5678 9012 3456', 'issuedOn' => '2025-01-05', 'expiresOn' => '2028-01-31', 'amount' => 50000, 'note' => ''];
$clean = FuelManagement::cardRequest($card);
fuelAssert(!array_key_exists('id', $clean) && $clean['note'] === null && $clean['number'] === '1234 5678 9012 3456', 'New card was not cleaned.');
fuelAssert(FuelManagement::cardRequest(['id' => 7, 'amount' => 10.5] + $card)['id'] === 7, 'Card id lost.');
foreach ([['pin' => '1234'] + $card, ['name' => 'บัตร'] + $card, ['number' => '12ab'] + $card, ['expiresOn' => '2025-01-05'] + $card, ['amount' => '50000'] + $card, ['amount' => -1] + $card, ['id' => 'x'] + $card] as $bad) {
    fuelThrows(static function () use ($bad): void { FuelManagement::cardRequest($bad); }, InvalidArgumentException::class, 'Bad card accepted: ' . json_encode($bad));
}

// answers
$row = ['id' => 1, 'filledAt' => '2026-12-24 15:29', 'driver' => ['name' => 'สมชาย ตัวอย่าง', 'employeeCode' => 'KPN901', 'phone' => 'x'], 'card' => null, 'secret' => 'x'];
$record = FuelManagement::records(['records' => [$row]])[0];
fuelAssert(!isset($record['secret'], $record['driver']['phone']) && $record['driver']['employeeCode'] === 'KPN901' && $record['card'] === null, 'Unlisted fields were passed on.');
fuelThrows(static function (): void { FuelManagement::records(['message' => 'x']); }, UnexpectedValueException::class, 'Invalid answer accepted.');
fuelAssert(FuelManagement::cards(['cards' => [['id' => 1, 'name' => 'VIP01', 'pin' => '1']]]) === [['id' => 1, 'name' => 'VIP01']], 'Card fields were not limited.');
fuelAssert(FuelManagement::refusal(['status' => 409, 'data' => ['message' => 'already_billed']]) === [409, 'FUEL_ALREADY_BILLED'], 'Refusal code changed.');
fuelAssert(FuelManagement::refusal(['status' => 422, 'data' => ['message' => 'x']])[0] === 422, 'Validation answer changed.');
fuelThrows(static function (): void { FuelManagement::refusal(['status' => 404, 'data' => ['message' => 'The route could not be found.']]); }, UnexpectedValueException::class, 'A missing route must mean unavailable.');

// routes, permissions and browser checks
$routes = require __DIR__ . '/../config/api_routes.php';
foreach ([
    '/api/fuel/records' => ['GET', 'fuel_records.php', 'Permission::FUEL_READ'],
    '/api/fuel/bill' => ['POST', 'fuel_bill.php', 'Permission::FUEL_WRITE'],
    '/api/fuel/rebill' => ['POST', 'fuel_rebill.php', 'Permission::FUEL_UNLOCK'],
    '/api/fuel/cards' => ['GET', 'fuel_cards.php', 'Permission::FUEL_READ'],
    '/api/fuel/card' => ['POST', 'fuel_card_save.php', 'Permission::FUEL_WRITE'],
] as $path => [$method, $file, $permission]) {
    fuelAssert(($routes[$path]['method'] ?? null) === $method, "$path is missing or has the wrong method.");
    fuelAssert(realpath($routes[$path]['file']) === realpath(__DIR__ . '/../trip/' . $file), "$path is not mapped to its handler.");
    $source = (string) file_get_contents(__DIR__ . '/../trip/' . $file);
    fuelAssert(strpos($source, "requireTripPermission($permission)") !== false, "$file does not require $permission.");
    fuelAssert($method === 'GET' || strpos($source, 'fuelPostBody()') !== false || strpos($source, 'fuelSaveBill(') !== false, "$file skips the browser checks.");
}
$common = (string) file_get_contents(__DIR__ . '/../trip/fuel_common.php');
foreach (['hasTrustedOrigin()', 'hasJsonContentType()', 'verifyCsrfToken(', "'by' => TripManagement::unlockedBy(\$user)"] as $needle) {
    fuelAssert(strpos($common, $needle) !== false, "fuel_common.php is missing $needle.");
}
fuelAssert(strpos($common, 'billRequest(fuelPostBody())') < strpos($common, "->request('POST'"), 'The bill is sent before the checks.');

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
$expected = [
    Permission::FUEL_READ => ['Account', 'Admin', 'AdminHR', 'Managing Director', 'AdminIT'],
    Permission::FUEL_WRITE => ['Account', 'Admin', 'AdminHR', 'Managing Director', 'AdminIT'],
    Permission::FUEL_UNLOCK => ['Admin', 'Managing Director'],
];
foreach ($expected as $permission => $roles) {
    fuelAssert(Permission::isKnown($permission), "$permission is not a known permission.");
    foreach (['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT', 'Unknown', ''] as $role) {
        fuelAssert($policy->allows($role, $permission) === in_array($role, $roles, true), "Wrong $permission for role '$role'.");
    }
}

echo "FuelManagement tests passed ({$assertions} assertions).\n";
