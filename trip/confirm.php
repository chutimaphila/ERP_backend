<?php

declare(strict_types=1);

// POST /api/trip/confirm { company, date, busNo, roundTime, direction, reason, signature, signatureName }: OP confirms a round for the driver
// with their own saved signature (2026-12-30; none = 422 SIGNATURE_REQUIRED)
// (e.g. the driver's phone broke). KPN DRIVER counts it for whoever held the vehicle at the round's time; only a day
// in the factory's current billing cycle (docs/trip-management-api.md).
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
require_once __DIR__ . '/../objects/TripManagement.php';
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

$limit = 4096 + UserSignatureRequest::MAX_BODY_BYTES;
$raw = file_get_contents('php://input', false, null, 0, $limit + 1);
try {
    if (!is_string($raw) || strlen($raw) > $limit) {
        throw new InvalidArgumentException('Invalid request body.');
    }
    $body = json_decode($raw, true);
    $request = TripManagement::actionRequest(TripSignatures::without($body));
    $signature = TripSignatures::request(is_array($body) ? $body : []);
} catch (TripSignatureMissing $exception) {
    sendResponse(422, 'error', $exception->getMessage(), ['code' => 'SIGNATURE_REQUIRED']);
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
    $answer = $client->request('POST', '/trips/op-confirm', [], [
        'company' => $request['company'],
        'date' => $request['date'],
        'busNo' => $request['busNo'],
        'roundTime' => $request['roundTime'],
        'direction' => $request['direction'],
        'by' => TripManagement::unlockedBy($user),
        'reason' => $request['reason'],
        'signature' => $signature,
    ]);
} catch (Throwable $exception) {
    error_log('[Trip Management] Confirm is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}

list($status, $code, $data) = TripManagement::confirmResult($answer);
if ($status === 200) {
    sendResponse(200, 'success', 'Trip confirmed.', $data);
}
sendResponse($status, 'error', 'Trip cannot be confirmed.', ['code' => $code]);
