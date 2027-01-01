<?php

declare(strict_types=1);

// POST /api/trip/extra-link { company, date, busNo, driverName?, plate? } (2026-12-22): OP makes the link + 6-digit
// code for one extra vehicle's day. A link made before for the same vehicle-day stops working.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
require_once __DIR__ . '/../objects/TripExtraLinks.php';
$user = requireTripPermission(Permission::TRIP_CONFIRM);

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
    $request = TripExtraLinks::createRequest(json_decode($raw, true));
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
try {
    require_once __DIR__ . '/../config/erp_database.php';
    require_once __DIR__ . '/../objects/OpAccessScope.php';
    $allowed = OpAccessScope::allowedCompanies(Database::connect('kpattgroup_user'), Database::connect('kpattgroup_mk'), $user);
} catch (Throwable $exception) {
    error_log('[Trip Management] Factory scope is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
if (!OpAccessScope::companyAllowed($allowed, $request['company'])) {
    sendResponse(403, 'error', 'Permission denied.', ['code' => 'PERMISSION_DENIED']);
}
// the link lets its holder confirm the day's rounds
require_once __DIR__ . '/sent_day_lock.php';
tripRefuseSentRound(['roundTime' => '12:00', 'direction' => 'in'] + $request);
$client = requireKpnDriverService();

try {
    $answer = $client->request('POST', '/extra-vehicles/link', [], [
        'company' => $request['company'],
        'date' => $request['date'],
        'busNo' => $request['busNo'],
        'by' => TripManagement::unlockedBy($user),
        'driverName' => $request['driverName'],
        'plate' => $request['plate'],
    ]);
    list($status, $code, $data) = TripExtraLinks::linkResult($answer, 'EXTRA_LINK_CREATED');
} catch (Throwable $exception) {
    error_log('[Trip Management] Extra link is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
if ($status === 200) {
    sendResponse(200, 'success', 'Extra link created.', $data);
}
sendResponse($status, 'error', 'Extra link cannot be created.', ['code' => $code]);
