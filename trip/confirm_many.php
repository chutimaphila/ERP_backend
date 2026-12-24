<?php

declare(strict_types=1);

// POST /api/trip/confirm-many { company, reason, rounds: [{ date, busNo, roundTime, direction }] } (2026-12-24): OP
// confirms up to 100 rounds for their drivers with one reason ("ยืนยันรอบบิล" on "สรุปเที่ยววิ่ง"). Each round on its own:
// the answer says how many were confirmed and why the others were not (docs/trip-management-api.md).
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
require_once __DIR__ . '/../objects/TripBilling.php';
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

$raw = file_get_contents('php://input', false, null, 0, TripBilling::MAX_BODY_BYTES + 1);
try {
    if (!is_string($raw) || strlen($raw) > TripBilling::MAX_BODY_BYTES) {
        throw new InvalidArgumentException('Invalid request body.');
    }
    $request = TripBilling::confirmRequest(json_decode($raw, true));
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
// Operation users may act only on the factories assigned to them (same check as read / unlock).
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
$client = requireKpnDriverService();

try {
    $answer = $client->request('POST', '/trips/op-confirm-many', [], [
        'company' => $request['company'],
        'by' => TripManagement::unlockedBy($user),
        'reason' => $request['reason'],
        'rounds' => $request['rounds'],
    ]);
    $data = $answer['status'] === 200 ? TripBilling::confirmResult($answer['data']) : null;
} catch (Throwable $exception) {
    error_log('[Trip Management] Confirm is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
if ($data === null) {
    sendResponse(422, 'error', 'Trips cannot be confirmed.', ['code' => 'INVALID_REQUEST']);
}
sendResponse(200, 'success', 'Trips confirmed.', $data);
