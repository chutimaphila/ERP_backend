<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/TripCompare.php';
require_once __DIR__ . '/../objects/TripEditStore.php';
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
compareAssert(count($shift['rounds']) === 9, 'Every counted round must be listed, and no other.');
foreach ($shift['routes'] as $row) {
    $mine = array_filter($shift['rounds'], static function (array $round) use ($row): bool { return $round['route'] === $row['route']; });
    compareAssert($row['days']['2026-12-28'] === ['planned' => count(array_filter(array_column($mine, 'planned'))), 'ran' => count(array_filter(array_column($mine, 'ran')))], 'The rounds do not add up to the route.');
}
$full = TripCompare::table([$trip('missed', ['busNo' => 'D01', 'roundTime' => '08:00', 'direction' => 'out', 'driver' => ['name' => 'Driver A', 'employeeCode' => 'X1', 'phone' => '0000000000']])], 'shift', '2026-12-28', '2026-12-28')['rounds'][0];
compareAssert($full['busNo'] === 'D01' && $full['day'] === '2026-12-28' && $full['planned'] && !$full['ran'], 'The round lost its vehicle or its counting.');
compareAssert($full['driver'] === ['name' => 'Driver A', 'employeeCode' => 'X1'], 'Only the name and code of a driver may leave the server.');
$date = TripCompare::table($trips, 'date', '2026-12-28', '2026-12-29');
compareAssert($date['routes'][1]['days'] === ['2026-12-29' => ['planned' => 1, 'ran' => 1]], 'By date, the round must count on its calendar day.');
compareAssert(count(TripCompare::table($trips, 'date', '2026-12-28', '2026-12-28')['routes']) === 2, 'A round outside the period was counted.');
compareAssert(TripCompare::table([], 'shift', '2026-12-28', '2026-12-28') === ['routes' => [], 'waiting' => 0, 'waitingDays' => [], 'rounds' => []], 'An empty plan must be an empty table.');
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
compareAssert(OpAccessScope::companiesWithHead($db, $db, ['id' => 2, 'role' => 'Operation', 'posit' => 'Supervisor']) === ['DEMO'], 'Operation must read only its active factories.');
compareAssert(OpAccessScope::companiesWithHead($db, $db, ['id' => 2, 'role' => 'Operation']) === ['DEMO'], 'Without a position nobody is the head.');
compareAssert(OpAccessScope::companiesWithHead($db, $db, ['id' => 1, 'role' => 'Operation', 'posit' => 'Assist Manager']) === null, 'The head of Operation must read every factory.');
compareAssert(OpAccessScope::allowedCompanies($db, $db, ['id' => 1, 'role' => 'Operation', 'posit' => 'Assist Manager']) === [], 'The head of Operation keeps the assigned factories on the other trip pages.');
foreach (['summary' => 'companiesWithHead', 'billing' => 'companiesWithHead', 'confirm' => 'companiesWithHead', 'confirm_many' => 'companiesWithHead', 'cut' => 'companiesWithHead', 'unlock' => 'allowedCompanies', 'read' => 'allowedCompanies'] as $file => $scope) {
    compareAssert(strpos((string) file_get_contents(__DIR__ . "/../trip/{$file}.php"), "OpAccessScope::{$scope}(") !== false, "trip/{$file}.php uses the wrong factory scope.");
}
compareAssert(OpAccessScope::allowedCompanies($db, $db, ['id' => 9, 'role' => 'Account']) === null, 'Account must see every factory.');

// permission, then factory scope, then KPN DRIVER
$routes = require __DIR__ . '/../config/api_routes.php';
$common = (string) file_get_contents(__DIR__ . '/../trip/compare_common.php');
compareAssert(strpos($common, 'requireVehicleInspectionPermission(Permission::TRIP_COMPARE_READ)') < strpos($common, 'OpAccessScope::companiesWithHead('), 'The permission must come first.');
foreach (['/api/trip/compare' => 'sendResponse(403', '/api/trip/compare/companies' => null, '/api/trip/compare/cycles' => 'sendResponse(403', '/api/trip/compare/submit' => 'sendResponse(403'] as $path => $refusal) {
    $source = (string) file_get_contents($routes[$path]['file']);
    $steps = array_values(array_filter(['= tripCompareScope(', $refusal, '= requireKpnDriverService()']));
    $found = array_map(static function (string $step) use ($source) { return strpos($source, $step); }, $steps);
    $sorted = $found;
    sort($sorted);
    compareAssert($routes[$path]['method'] === ($path === '/api/trip/compare/submit' ? 'POST' : 'GET') && !in_array(false, $found, true) && $found === $sorted && strpos($source, 'OpAccessScope::companyAllowed($allowed') !== false, "{$path} runs its checks in the wrong order.");
}

compareAssert(strpos((string) file_get_contents($routes['/api/trip/compare/submit']['file']), "tripCompareScope('POST', Permission::TRIP_COMPARE_SUBMIT)") !== false, 'Sending needs its own permission.');

// a vehicle of another factory, written as a plate in the plan
$admin = new PDO('sqlite::memory:');
$admin->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$admin->exec('CREATE TABLE vehicles_data (VH_CODE TEXT, VH_REGIS_PLATE TEXT, VH_REGIS_PROVINCE TEXT, DRIVER_CODE TEXT, DRIVER_NAME TEXT)');
$admin->exec("INSERT INTO vehicles_data VALUES ('X05', '1กก 1234', 'P', 'K1', 'Driver X'), ('Y1', '30-0001', 'P', '', ''), ('Y1', '30-0002', 'P', '', '')");
$own = [['busNo' => 'D01', 'plate' => null, 'plateProvince' => null, 'extraVehicle' => false, 'driver' => null]];
$named = TripCompare::withBorrowedVehicles([['busNo' => 'D01'], ['busNo' => '1กก1234'], ['busNo' => '1กก1234'], ['busNo' => 'x05'], ['busNo' => 'Y1'], ['busNo' => 'E1', 'extraVehicle' => true], ['route' => null]], $own, $admin);
compareAssert(array_column($named, 'busNo') === ['D01', '1กก1234', 'x05'], 'Only vehicles the ERP knows exactly once may be named.');
compareAssert($named[1]['code'] === 'X05' && $named[1]['plate'] === '1กก 1234' && $named[1]['driver'] === ['name' => 'Driver X', 'employeeCode' => 'K1'], 'The borrowed vehicle lost its bus number or driver.');

// sending a day to Account
$account = new PDO('sqlite::memory:');
$account->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$account->exec('CREATE TABLE trip_submissions (id INTEGER PRIMARY KEY, company TEXT, day TEXT, count_by TEXT, cycle_start TEXT, cycle_end TEXT, planned INT, ran INT, sent INT, detail TEXT, submitted_by_user_id INT, submitted_by_name TEXT, submitted_at TEXT, UNIQUE (company, day))');
$store = new TripSubmissionStore($account);
$round = static function (string $day, string $status, string $busNo = 'D01') use ($trip): array {
    return $trip($status, ['date' => $day, 'shiftDate' => $day, 'busNo' => $busNo, 'roundTime' => '08:00', 'direction' => 'in']);
};
$live = TripCompare::table([$round('2026-12-26', 'confirmed'), $round('2026-12-26', 'missed', 'D02'), $round('2026-12-27', 'pending'), $round('2026-12-28', 'confirmed')], 'shift', '2026-12-25', '2026-12-28');
$page = TripCompare::withSubmissions($live, $own, []);
$versions = (array) $page['versions'];
compareAssert(array_keys($versions) === ['2026-12-26', '2026-12-27', '2026-12-28'] && $page['submissions'] === [], 'Each day with rounds needs its version.');
$cycles = [['start' => '2026-12-26', 'end' => '2027-01-25']];
$ask = static function (array $days, string $by = 'shift'): array {
    return TripCompare::submissionRequest(['company' => 'demo', 'by' => $by, 'days' => $days]);
};
$refused = static function (string $code, callable $work): void {
    try {
        $work();
    } catch (TripSubmissionConflict $exception) {
        compareAssert($exception->getMessage() === $code, "Expected {$code}, got {$exception->getMessage()}.");
        return;
    }
    throw new RuntimeException("{$code} was not refused.");
};
$first = [['day' => '2026-12-26', 'version' => $versions['2026-12-26']]];
$today = '2026-12-29';
$ready = TripCompare::submission($ask($first), $live, $own, $cycles, $today);
compareAssert([$ready['2026-12-26']['planned'], $ready['2026-12-26']['ran'], $ready['2026-12-26']['sent']] === [2, 1, 1], 'The sent total must be the system\'s own.');
compareAssert($ready['2026-12-26']['detail']['vehicles'] === $own, 'The vehicles of the day must be kept.');
$refused('TRIP_DAY_STILL_OPEN', static function () use ($ask, $live, $own, $cycles, $today, $versions): void { TripCompare::submission($ask([['day' => '2026-12-27', 'version' => $versions['2026-12-27']]]), $live, $own, $cycles, $today); });
$refused('TRIP_DAY_STILL_OPEN', static function () use ($ask, $live, $own, $cycles, $versions): void { TripCompare::submission($ask([['day' => '2026-12-28', 'version' => $versions['2026-12-28']]]), $live, $own, $cycles, '2026-12-28'); });
$refused('TRIP_BILLING_CYCLE_UNKNOWN', static function () use ($ask, $live, $own, $cycles, $today): void { TripCompare::submission($ask([['day' => '2026-12-25', 'version' => '']]), $live, $own, $cycles, $today); });
// one vehicle scanned instead of the other: same totals, other numbers
$swapped = TripCompare::table([$round('2026-12-26', 'missed'), $round('2026-12-26', 'confirmed', 'D02')], 'shift', '2026-12-26', '2026-12-26');
$refused('TRIP_NUMBERS_CHANGED', static function () use ($ask, $first, $swapped, $own, $cycles, $today): void { TripCompare::submission($ask($first), $swapped, $own, $cycles, $today); });
try {
    TripCompare::submissionRequest(['company' => 'demo', 'by' => 'shift', 'days' => $first, 'adjustments' => []]);
    throw new RuntimeException('A request that changes totals was accepted.');
} catch (InvalidArgumentException $exception) {
}

$actor = ['id' => 2, 'name' => 'OP A'];
$store->submit('demo', 'shift', $ready, $actor);
compareAssert($store->companies() === ['DEMO'] && $store->countMode('DEMO', '2027-01-25') === 'shift' && $store->countMode('DEMO', '2027-01-26') === null, 'The way of counting must be fixed for the cycle only.');

// a round that counts on a sent day can't change any more
$shiftDays = $store->sentDays('demo', '2026-12-25', '2026-12-28');
compareAssert($shiftDays === ['2026-12-26' => 'shift'] && $store->sentDays('OTHER', '2026-12-25', '2026-12-28') === [], 'Wrong sent days.');
compareAssert(TripSubmissionStore::isSent($shiftDays, '2026-12-26', '08:00', 'in') && TripSubmissionStore::isSent($shiftDays, '2026-12-27', '8:00', 'out'), 'A round of the sent shift day must be locked.');
compareAssert(!TripSubmissionStore::isSent($shiftDays, '2026-12-26', '08:00', 'out') && !TripSubmissionStore::isSent($shiftDays, '2026-12-27', '12:00', 'out') && !TripSubmissionStore::isSent($shiftDays, '2026-12-27', '08:00', 'in'), 'A round of another shift day must stay open.');
compareAssert(TripSubmissionStore::isSent(['2026-12-26' => 'date'], '2026-12-26', '08:00', 'out') && !TripSubmissionStore::isSent(['2026-12-26' => 'date'], '2026-12-27', '08:00', 'out'), 'By date the calendar day counts.');
foreach (['confirm' => 'tripRefuseSentRound($request)', 'cut' => 'tripRefuseSentRound($request)', 'unlock' => 'tripRefuseSentRound($request)', 'confirm_many' => 'tripSentRounds(', 'extra_link_create' => 'tripRefuseSentRound('] as $file => $check) {
    $source = (string) file_get_contents(__DIR__ . "/../trip/{$file}.php");
    compareAssert(strpos($source, $check) !== false && strpos($source, $check) > strpos($source, 'OpAccessScope::companyAllowed(') && strpos($source, $check) < strpos($source, '->request('), "trip/{$file}.php must refuse a sent day first.");
}

$refused('TRIP_DAY_ALREADY_SENT', static function () use ($store, $ready, $actor): void { $store->submit('DEMO', 'shift', $ready, $actor); });
$other = TripCompare::submission($ask([['day' => '2026-12-28', 'version' => $versions['2026-12-28']]], 'date'), $live, $own, $cycles, $today);
$refused('TRIP_COUNT_MODE_FIXED', static function () use ($store, $other, $actor): void { $store->submit('DEMO', 'date', $other, $actor); });
$refused('TRIP_DAY_ALREADY_SENT', static function () use ($store, $other, $ready, $actor): void { $store->submit('DEMO', 'shift', $other + $ready, $actor); });
compareAssert(count($store->between('DEMO', '2026-12-01', '2026-12-31')) === 1, 'A refused request must save none of its days.');

// sent days stay as they were sent
$sent = $store->between('demo', '2026-12-25', '2026-12-28');
$later = TripCompare::table([$round('2026-12-26', 'confirmed'), $round('2026-12-26', 'confirmed', 'D02'), $round('2026-12-28', 'confirmed')], 'shift', '2026-12-25', '2026-12-28');
$merged = TripCompare::withSubmissions($later, [], $sent);
$days = array_column($merged['routes'], 'days', 'route')['Route 1'];
compareAssert($days['2026-12-26'] === ['planned' => 2, 'ran' => 1] && $days['2026-12-28'] === ['planned' => 1, 'ran' => 1], 'A sent day changed after it was sent.');
compareAssert($merged['vehicles'] === $own && !isset(((array) $merged['versions'])['2026-12-26']), 'The sent day lost its vehicles.');
compareAssert($merged['submissions'][0]['sent'] === 1 && $merged['submissions'][0]['submittedBy'] === 'OP A' && !isset($merged['submissions'][0]['detail']), 'Wrong submission summary.');
$only = TripCompare::withSubmissions(['rounds' => [], 'waitingDays' => []], [], $sent);
compareAssert(count($only['rounds']) === 2 && $only['waiting'] === 0, 'Account must get the sent day alone.');

// Account corrects a sent total with the director's code
$account->exec('CREATE TABLE trip_edit_codes (id INTEGER PRIMARY KEY, code TEXT, created_by_user_id INT, created_by_name TEXT, created_at TEXT)');
$account->exec('CREATE TABLE trip_submission_edits (id INTEGER PRIMARY KEY, company TEXT, day TEXT, route TEXT, bus TEXT, planned_before INT, ran_before INT, planned INT, ran INT, reason TEXT, code_id INT, edited_by_user_id INT, edited_by_name TEXT, edited_at TEXT)');
$editStore = new TripEditStore($account);
$accountant = ['id' => 5, 'name' => 'ACC A'];
$correct = static function (string $code, array $from, array $to, array $more = []): array {
    return TripEditStore::request(['company' => 'demo', 'code' => $code, 'reason' => 'wrong plan', 'cells' => [$more + ['day' => '2026-12-26', 'route' => 'Route 1', 'bus' => 'D02', 'from' => $from, 'to' => $to]]]);
};
$counts = static function (int $planned, int $ran): array { return ['planned' => $planned, 'ran' => $ran]; };
$refused('TRIP_EDIT_CODE_MISSING', static function () use ($editStore, $correct, $counts, $accountant): void { $editStore->save($correct('000', $counts(1, 0), $counts(1, 1)), $accountant); });
$oldCode = $editStore->newCode(['id' => 1, 'name' => 'MD']);
$code = $editStore->newCode(['id' => 1, 'name' => 'MD']);
compareAssert(preg_match('/\A[0-9]{3}\z/', $code) === 1 && $code !== $oldCode && $editStore->currentCode()['code'] === $code, 'The code must be 3 new digits that can be looked up.');
$refused('TRIP_EDIT_CODE_WRONG', static function () use ($editStore, $correct, $counts, $accountant, $oldCode): void { $editStore->save($correct($oldCode, $counts(1, 0), $counts(1, 1)), $accountant); });
$editStore->save($correct($code, $counts(1, 0), $counts(0, 0)), $accountant);
$refused('TRIP_NUMBERS_EDITED', static function () use ($editStore, $correct, $counts, $accountant, $code): void { $editStore->save($correct($code, $counts(1, 0), $counts(3, 1)), $accountant); });
$editStore->save($correct($code, $counts(0, 0), $counts(3, 2)), $accountant);
foreach ([['day' => '2026-12-28'], ['route' => 'Nowhere'], ['bus' => 'D09'], ['bus' => null]] as $more) {
    $refused('TRIP_DAY_NOT_SENT', static function () use ($editStore, $correct, $counts, $accountant, $code, $more): void { $editStore->save($correct($code, $counts(0, 0), $counts(1, 1), $more), $accountant); });
}
$edited = TripCompare::withSubmissions($later, [], $store->between('demo', '2026-12-25', '2026-12-28'), $editStore->between('demo', '2026-12-25', '2026-12-28'));
$cell = array_column($edited['routes'], 'days', 'route')['Route 1'];
compareAssert([$cell['2026-12-26']['planned'], $cell['2026-12-26']['ran'], $cell['2026-12-26']['edit']['planned'], $cell['2026-12-26']['edit']['ran']] === [4, 3, 2, 1], 'The route must follow its corrected vehicle and keep what Operation sent.');
compareAssert([$edited['edits'][0]['bus'], $edited['edits'][0]['planned'], $edited['edits'][0]['ran'], $edited['edits'][0]['sent'], $edited['edits'][0]['by']] === ['D02', 3, 2, $counts(1, 0), 'ACC A'], 'The correction must name its vehicle and what Operation sent.');
compareAssert(array_column(TripCompare::withBus(['rounds' => [['busNo' => '1กก1234'], ['busNo' => '12'], []], 'vehicles' => [['busNo' => '1กก1234', 'code' => 'X05'], ['busNo' => '12']]]), 'bus') === ['X05', '12', null], 'A vehicle must be named as on the page.');
compareAssert($cell['2026-12-28'] === ['planned' => 1, 'ran' => 1] && count($edited['rounds']) === 3, 'Other days and the rounds must stay.');
compareAssert((int) $account->query('SELECT COUNT(*) FROM trip_submission_edits')->fetchColumn() === 2 && $store->between('demo', '2026-12-26', '2026-12-26')['2026-12-26']['planned'] === 2, 'The history and what was sent must be kept.');
foreach ([['1234', $counts(1, 1), $counts(2, 1)], ['123', $counts(1, 1), $counts(1, 1)], ['123', $counts(1, 1), $counts(-1, 1)], ['123', $counts(1, 1), ['planned' => '2', 'ran' => 1]], ['123', $counts(1, 1), $counts(2, 1), ['route' => '']], ['123', $counts(1, 1), $counts(2, 1), ['bus' => 7]]] as $bad) {
    try {
        $correct(...$bad);
    } catch (InvalidArgumentException $exception) {
        continue;
    }
    throw new RuntimeException('An invalid correction was accepted.');
}
foreach (['/api/trip/compare/edit' => ['POST', 'TRIP_COMPARE_EDIT'], '/api/trip/edit-code' => ['GET', 'TRIP_EDIT_CODE'], '/api/trip/edit-code/new' => ['POST', 'TRIP_EDIT_CODE']] as $path => [$method, $permission]) {
    $source = (string) file_get_contents($routes[$path]['file']);
    compareAssert($routes[$path]['method'] === $method && strpos($source, "tripCompareScope('{$method}', Permission::{$permission})") !== false && strpos($source, "tripCompareScope(") < strpos($source, 'new TripEditStore('), "{$path} needs its own permission first.");
}

echo "TripCompare tests passed.\n";
