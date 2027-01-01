<?php

declare(strict_types=1);

// POST /api/trip/cut { company, date, busNo, roundTime, direction, reason }: OP cuts a round (the vehicle ran, but it is
// not counted). It can't be undone; the driver sees the reason. Only a day in the factory's current billing cycle
// (docs/trip-management-api.md).
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
require_once __DIR__ . '/../objects/TripManagement.php';
$user = requireTripPermission(Permission::TRIP_CUT);

// cookie session: same browser checks as the other state-changing APIs
if (!AuthRequestSecurity::hasTrustedOrigin()) {
    sendResponse(403, 'error', 'Origin not allowed.');
}
if (!AuthRequestSecurity::hasJsonContentType()) {
    sendResponse(415, 'error', 'Content-Type must be application/json.');
}
if (!AuthSession::verifyCsrfToken(AuthRequestSecurity::submittedCsrfToken())) {
    sendResponse(403, 'error', 'Invalid request security token.');
}

$raw = file_get_contents('php://input', false, null, 0, 4097);
try {
    if (!is_string($raw) || strlen($raw) > 4096) {
        throw new InvalidArgumentException('Invalid request body.');
    }
    $request = TripManagement::actionRequest(json_decode($raw, true));
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
// Operation users may act only on the factories assigned to them (same check as read / unlock).
try {
    require_once __DIR__ . '/../config/erp_database.php';
    require_once __DIR__ . '/../objects/OpAccessScope.php';
    $allowed = OpAccessScope::companiesWithHead(Database::connect('kpattgroup_user'), Database::connect('kpattgroup_mk'), $user);
} catch (Throwable $exception) {
    error_log('[Trip Management] Factory scope is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
if (!OpAccessScope::companyAllowed($allowed, $request['company'])) {
    sendResponse(403, 'error', 'Permission denied.', ['code' => 'PERMISSION_DENIED']);
}
require_once __DIR__ . '/sent_day_lock.php';
tripRefuseSentRound($request);
$client = requireKpnDriverService();

try {
    $answer = $client->request('POST', '/trips/cut', [], [
        'company' => $request['company'],
        'date' => $request['date'],
        'busNo' => $request['busNo'],
        'roundTime' => $request['roundTime'],
        'direction' => $request['direction'],
        'by' => TripManagement::unlockedBy($user),
        'reason' => $request['reason'],
    ]);
} catch (Throwable $exception) {
    error_log('[Trip Management] Cut is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}

list($status, $code, $data) = TripManagement::cutResult($answer);
if ($status === 200) {
    sendResponse(200, 'success', 'Trip cut.', $data);
}
sendResponse($status, 'error', 'Trip cannot be cut.', ['code' => $code]);
