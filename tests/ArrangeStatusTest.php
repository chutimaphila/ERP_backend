<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../objects/ArrangeStatus.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';
require_once __DIR__ . '/../config/booking_status.php';

function arrangeAssert(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

// who may read, and who is the head of Operation (sees every factory): the highest position held now
$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
foreach (['Operation', 'Managing Director', 'AdminIT', 'Marketing', 'Admin', 'AdminHR', 'Account', 'Maintenance', 'Safety'] as $index => $role) {
    arrangeAssert(in_array(Permission::ARRANGE_STATUS_READ, $policy->permissionsForRole($role), true) === ($index < 3), "{$role}: wrong right.");
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE users (ID INTEGER PRIMARY KEY, fullname TEXT, role TEXT, posit TEXT)');
$db->exec("INSERT INTO users VALUES (1, 'Head', 'Operation', 'Assist Manager'), (2, 'Lead', 'Operation', 'Supervisor'), (3, 'Staff', 'Operation', 'Staff'), "
    . "(4, '', 'Operation', 'Manager'), (5, 'Other', 'Marketing', 'Manager')");
$isHead = static function (string $role, ?string $posit) use ($db): bool {
    return ArrangeStatus::isOperationHead($role, $posit, static function () use ($db): PDO { return $db; });
};
arrangeAssert($isHead('Operation', ' Assist Manager '), 'The head of Operation is not found; an unnamed account is nobody\'s head.');
foreach ([['Operation', 'Supervisor'], ['Operation', 'Staff'], ['Operation', null], ['Marketing', 'Manager'], ['', null]] as [$role, $posit]) {
    arrangeAssert(!$isHead($role, $posit), "{$role} / {$posit} is not the head.");
}
$db->exec("UPDATE users SET fullname = 'New Manager' WHERE ID = 4");
arrangeAssert($isHead('Operation', 'Manager') && !$isHead('Operation', 'Assist Manager'), 'The head must move to the new highest position.');

// the booking system's answer
$answer = [
    'date' => '2026-12-29', 'asOf' => '2026-12-29T08:40:00+07:00',
    'summary' => ['factories' => 1, 'mustArrange' => 1, 'arranged' => 0, 'partial' => 1, 'waitingConfirm' => 0, 'notArranged' => 0, 'noWork' => 0, 'notStarted' => 0, 'unknown' => 0],
    'factories' => [['factory' => 'demo', 'name' => 'DEMO', 'status' => 'partial', 'rounds' => []]],
];
$sent = [];
$client = static function (int $status, $body) use (&$sent): KpnDriverClient {
    return new KpnDriverClient('https://booking.invalid/api/erp', 'secret-token', 5, static function (...$args) use (&$sent, $status, $body): array {
        $sent = $args;
        return ['status' => $status, 'body' => (string) json_encode($body)];
    });
};
arrangeAssert(ArrangeStatus::fetch($client(200, $answer), '2026-12-29') === $answer, 'A good answer must pass unchanged.');
arrangeAssert($sent[0] === 'https://booking.invalid/api/erp/arrange-status?date=2026-12-29', 'Wrong URL.');
arrangeAssert(in_array('Authorization: Bearer secret-token', $sent[2], true) && in_array('User-Agent: KPATT-ERP/1.0', $sent[2], true), 'Token or User-Agent is missing.');
ArrangeStatus::fetch($client(200, $answer), null);
arrangeAssert($sent[0] === 'https://booking.invalid/api/erp/arrange-status', 'No date must mean today.');

$without = static function (string $key) use ($answer): array { unset($answer[$key]); return $answer; };
$noCount = $answer;
unset($noCount['summary']['unknown']);
$badRow = $answer;
$badRow['factories'][] = ['factory' => 'x'];
foreach ([
    [401, [], 'BOOKING_STATUS_NOT_READY'], [403, [], 'BOOKING_STATUS_NOT_READY'], [503, [], 'BOOKING_STATUS_NOT_READY'],
    [429, [], 'BOOKING_STATUS_BUSY'], [500, [], 'BOOKING_STATUS_UNAVAILABLE'], [422, ['message' => 'x'], 'BOOKING_STATUS_UNAVAILABLE'],
    [200, [], 'BOOKING_STATUS_UNAVAILABLE'], [200, $without('summary'), 'BOOKING_STATUS_UNAVAILABLE'], [200, $without('factories'), 'BOOKING_STATUS_UNAVAILABLE'],
    [200, $noCount, 'BOOKING_STATUS_UNAVAILABLE'], [200, $badRow, 'BOOKING_STATUS_UNAVAILABLE'], [200, ['date' => '2026-12-28'] + $answer, 'BOOKING_STATUS_UNAVAILABLE'],
] as $case => [$status, $body, $code]) {
    try {
        ArrangeStatus::fetch($client($status, $body), '2026-12-29');
    } catch (ArrangeStatusUnavailable $exception) {
        arrangeAssert($exception->getMessage() === $code, "Case {$case}: wrong code {$exception->getMessage()}.");
        continue;
    }
    throw new RuntimeException("Case {$case}: a failure passed as an answer.");
}

// Operation: only its own factories, counted again; names as the booking system spells them
$rows = [];
foreach (['bph' => ['BPH', 'arranged'], 'gkn-ra' => ['GKN-RMF-2', 'partial'], 'gkn-rt' => ['GKN-RMF-3', 'waiting_confirm'], 'vitorial' => ['VITORIAL', 'not_arranged'], 'essilor' => ['ESSILOR', 'no_work'], 'arakawa' => ['ARAKAWA', 'not_started'], 'archem' => ['ACT', 'arranged'], 'bipt' => ['BIPT', 'new_status']] as $code => [$name, $state]) {
    $rows[] = ['factory' => $code, 'name' => $name, 'status' => $state, 'rounds' => []];
}
$every = ['factories' => $rows] + $answer;
$names = static function (?array $allowed) use ($every): array { return array_column(ArrangeStatus::onlyFactories($every, $allowed)['factories'], 'name'); };
arrangeAssert(ArrangeStatus::onlyFactories($every, null) === $every, 'Without a limit the answer must pass unchanged.');
arrangeAssert($names(['BPH']) === ['BPH'] && $names(['GKN']) === ['GKN-RMF-2', 'GKN-RMF-3'] && $names(['VITTORIA', 'EOLT']) === ['VITORIAL', 'ESSILOR'] && $names(['ACT']) === ['ARAKAWA'] && $names(['BSNCR']) === ['BIPT'], 'Wrong factories.');
$none = ArrangeStatus::onlyFactories($every, []);
arrangeAssert($none['factories'] === [] && array_sum($none['summary']) === 0, 'Somebody without factories must see none.');
arrangeAssert(ArrangeStatus::onlyFactories($every, ['BPH', 'GKN', 'VITTORIA', 'EOLT', 'ACT', 'BSNCR'])['summary']
    === ['factories' => 7, 'mustArrange' => 4, 'arranged' => 1, 'partial' => 1, 'waitingConfirm' => 1, 'notArranged' => 1, 'noWork' => 1, 'notStarted' => 1, 'unknown' => 1], 'Wrong counts.');

// configuration
$saved = $_ENV;
$_ENV['BOOKING_STATUS_API_BASE_URL'] = 'https://booking.invalid/api/erp';
$_ENV['BOOKING_STATUS_TOKEN'] = 'secret-token';
arrangeAssert(BookingStatusConfig::getBaseUrl() === 'https://booking.invalid/api/erp' && BookingStatusConfig::getToken() === 'secret-token', 'Valid configuration rejected.');
foreach ([['BOOKING_STATUS_API_BASE_URL', 'http://booking.invalid', 'getBaseUrl'], ['BOOKING_STATUS_API_BASE_URL', 'https://u:p@booking.invalid', 'getBaseUrl'], ['BOOKING_STATUS_API_BASE_URL', '', 'getBaseUrl'], ['BOOKING_STATUS_TOKEN', '', 'getToken'], ['BOOKING_STATUS_TOKEN', "a\nb", 'getToken']] as [$key, $value, $method]) {
    $_ENV[$key] = $value;
    try {
        BookingStatusConfig::$method();
    } catch (InvalidArgumentException $exception) {
        continue;
    }
    throw new RuntimeException("{$key} accepted an invalid value.");
}
$_ENV = $saved;

// the endpoint checks the permission before it reaches the booking system
$route = (require __DIR__ . '/../config/api_routes.php')['/api/trip/arrange-status'];
$source = (string) file_get_contents($route['file']);
$steps = array_map(static function (string $step) use ($source) { return strpos($source, $step); }, ['requireVehicleInspectionPermission(Permission::ARRANGE_STATUS_READ)', 'OpAccessScope::companiesWithHead(', 'BookingStatusConfig::getToken()', 'ArrangeStatus::fetch(', 'ArrangeStatus::onlyFactories($status, $allowed)']);
$sorted = $steps;
sort($sorted);
arrangeAssert($route['method'] === 'GET' && !in_array(false, $steps, true) && $steps === $sorted, 'The endpoint runs its checks in the wrong order.');

echo "ArrangeStatus tests passed.\n";
