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

// who may read: AdminIT and Managing Director by role, in Operation only the highest position held now
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE users (ID INTEGER PRIMARY KEY, fullname TEXT, role TEXT, posit TEXT)');
$db->exec("INSERT INTO users VALUES (1, 'Head', 'Operation', 'Assist Manager'), (2, 'Lead', 'Operation', 'Supervisor'), (3, 'Staff', 'Operation', 'Staff'), "
    . "(4, '', 'Operation', 'Manager'), (5, 'Other', 'Marketing', 'Manager')");
$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
$may = static function (string $role, ?string $posit) use ($policy, $db): bool {
    $permissions = ArrangeStatus::withHeadPermission($policy->permissionsForRole($role), $role, $posit, static function () use ($db): PDO { return $db; });
    return in_array(Permission::ARRANGE_STATUS_READ, $permissions, true);
};
arrangeAssert($may('AdminIT', 'Staff') && $may('Managing Director', null), 'AdminIT and Managing Director must read.');
arrangeAssert($may('Operation', 'Assist Manager') && $may('Operation', ' Assist Manager '), 'The head of Operation must read; an unnamed account is nobody\'s head.');
foreach ([['Operation', 'Supervisor'], ['Operation', 'Staff'], ['Operation', null], ['Marketing', 'Manager'], ['Admin', 'Manager'], ['AdminHR', 'Manager'], ['Account', 'Manager'], ['Maintenance', 'Manager'], ['Safety', 'Manager'], ['', null]] as [$role, $posit]) {
    arrangeAssert(!$may($role, $posit), "{$role} / {$posit} must not read.");
}
$db->exec("UPDATE users SET fullname = 'New Manager' WHERE ID = 4");
arrangeAssert($may('Operation', 'Manager') && !$may('Operation', 'Assist Manager'), 'The right must move to the new highest position.');
$broken = ArrangeStatus::withHeadPermission(['x'], 'Operation', 'Manager', static function (): PDO { throw new RuntimeException('down'); });
arrangeAssert($broken === ['x'], 'A failed lookup must not grant the permission or stop the sign-in.');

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
$steps = array_map(static function (string $step) use ($source) { return strpos($source, $step); }, ['requireVehicleInspectionPermission(', 'ArrangeStatus::withHeadPermission(', "sendResponse(403", 'BookingStatusConfig::getToken()', 'ArrangeStatus::fetch(']);
$sorted = $steps;
sort($sorted);
arrangeAssert($route['method'] === 'GET' && !in_array(false, $steps, true) && $steps === $sorted, 'The endpoint runs its checks in the wrong order.');

echo "ArrangeStatus tests passed.\n";
