<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/TripCompare.php';
require_once __DIR__ . '/../objects/OpAccessScope.php';
require_once __DIR__ . '/../objects/ArrangeStatus.php';

function compareAssert(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

$trip = static function (string $status, array $more = []): array {
    return $more + ['date' => '2026-12-28', 'shiftDate' => '2026-12-28', 'status' => $status, 'route' => ['name' => 'Route 1', 'code' => 'R1']];
};
$trips = [
    $trip('confirmed'), $trip('confirmed', ['opConfirm' => ['by' => 'OP', 'reason' => 'x']]), $trip('missed'), $trip('cut'), $trip('pending'), $trip('unlocked'),
    $trip('confirmed', ['removedFromPlan' => true]), $trip('missed', ['removedFromPlan' => true]),
    // the night shift goes home the next morning
    $trip('confirmed', ['date' => '2026-12-29', 'route' => ['name' => '12']]),
    $trip('confirmed', ['route' => null, 'shiftDate' => null]),
];
$shift = TripCompare::table($trips, 'shift', '2026-12-28', '2026-12-28');
compareAssert($shift['routes'] === [
    ['route' => 'Route 1', 'days' => ['2026-12-28' => ['planned' => 6, 'ran' => 3]]],
    ['route' => '12', 'days' => ['2026-12-28' => ['planned' => 1, 'ran' => 1]]],
    ['route' => null, 'days' => ['2026-12-28' => ['planned' => 1, 'ran' => 1]]],
], 'Wrong counts by shift day.');
compareAssert($shift['waiting'] === 2, 'Rounds that may still be scanned are not counted.');
$date = TripCompare::table($trips, 'date', '2026-12-28', '2026-12-29');
compareAssert($date['routes'][1]['days'] === ['2026-12-29' => ['planned' => 1, 'ran' => 1]], 'By date, the round must count on its calendar day.');
compareAssert(count(TripCompare::table($trips, 'date', '2026-12-28', '2026-12-28')['routes']) === 2, 'A round outside the period was counted.');
compareAssert(TripCompare::table([], 'shift', '2026-12-28', '2026-12-28') === ['routes' => [], 'waiting' => 0], 'An empty plan must be an empty table.');
foreach ([null, ['x'], [['date' => '2026-12-28']], [['status' => 'confirmed']]] as $bad) {
    try {
        TripCompare::table($bad, 'shift', '2026-12-28', '2026-12-28');
    } catch (UnexpectedValueException $exception) {
        continue;
    }
    throw new RuntimeException('An unreadable row was skipped: the total would be wrong.');
}

// which factories: Operation its own, its head all
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE users (ID INTEGER PRIMARY KEY, fullname TEXT, role TEXT, posit TEXT)');
$db->exec("INSERT INTO users VALUES (1, 'Head', 'Operation', 'Assist Manager'), (2, 'Lead', 'Operation', 'Supervisor')");
$userDb = static function () use ($db): PDO { return $db; };
compareAssert(ArrangeStatus::isOperationHead('Operation', 'Assist Manager', $userDb), 'The head of Operation was not recognised.');
foreach ([['Operation', 'Supervisor'], ['Operation', null], ['Account', 'Assist Manager']] as [$role, $posit]) {
    compareAssert(!ArrangeStatus::isOperationHead($role, $posit, $userDb), "{$role} / {$posit} is not the head of Operation.");
}
$db->exec('CREATE TABLE user_customer_access (user_id INTEGER, customer_id INTEGER, is_active INTEGER)');
$db->exec('CREATE TABLE customer_data (ID INTEGER, SHORT_NAME TEXT)');
$db->exec("INSERT INTO customer_data VALUES (7, 'demo'), (8, 'OTHER')");
$db->exec('INSERT INTO user_customer_access VALUES (2, 7, 1), (2, 8, 0)');
compareAssert(OpAccessScope::allowedCompanies($db, $db, ['id' => 2, 'role' => 'Operation']) === ['DEMO'], 'Operation must see only its active factories.');
compareAssert(OpAccessScope::allowedCompanies($db, $db, ['id' => 9, 'role' => 'Account']) === null, 'Account must see every factory.');

// permission, then factory scope, then KPN DRIVER
$routes = require __DIR__ . '/../config/api_routes.php';
$common = (string) file_get_contents(__DIR__ . '/../trip/compare_common.php');
compareAssert(strpos($common, 'requireVehicleInspectionPermission(Permission::TRIP_COMPARE_READ)') < strpos($common, 'OpAccessScope::allowedCompanies('), 'The permission must come first.');
foreach (['/api/trip/compare' => 'sendResponse(403', '/api/trip/compare/companies' => null] as $path => $refusal) {
    $source = (string) file_get_contents($routes[$path]['file']);
    $steps = array_values(array_filter(['= tripCompareScope()', $refusal, '= requireKpnDriverService()']));
    $found = array_map(static function (string $step) use ($source) { return strpos($source, $step); }, $steps);
    $sorted = $found;
    sort($sorted);
    compareAssert($routes[$path]['method'] === 'GET' && !in_array(false, $found, true) && $found === $sorted && strpos($source, 'OpAccessScope::companyAllowed($allowed') !== false, "{$path} runs its checks in the wrong order.");
}

echo "TripCompare tests passed.\n";
