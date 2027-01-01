<?php

declare(strict_types=1);

// POST /api/trip/confirm-many { company, reason, signature, signatureName, rounds: [{ date, busNo, roundTime, direction }] } (2026-12-24;
// OP's own saved signature since 2026-12-30, one copy for every round): OP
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
    $body = json_decode($raw, true);
    $request = TripBilling::confirmRequest(TripSignatures::without($body));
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
// rounds of a day already sent to Account are refused one by one, like the ones KPN DRIVER refuses
require_once __DIR__ . '/sent_day_lock.php';
$open = [];
$refused = [];
foreach (tripSentRounds($request['company'], $request['rounds']) as $index => $isSent) {
    if ($isSent) {
        $refused[] = $request['rounds'][$index] + ['code' => 'TRIP_DAY_ALREADY_SENT'];
    } else {
        $open[] = $request['rounds'][$index];
    }
}
if ($open === []) {
    sendResponse(200, 'success', 'No trip confirmed.', ['confirmed' => 0, 'failed' => $refused]);
}
$client = requireKpnDriverService();

try {
    $answer = $client->request('POST', '/trips/op-confirm-many', [], [
        'company' => $request['company'],
        'by' => TripManagement::unlockedBy($user),
        'reason' => $request['reason'],
        'rounds' => $open,
        'signature' => $signature,
    ]);
    $data = $answer['status'] === 200 ? TripBilling::confirmResult($answer['data']) : null;
} catch (Throwable $exception) {
    error_log('[Trip Management] Confirm is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
if ($data === null) {
    // KPN DRIVER couldn't read OP's signature picture (2026-12-30)
    $badSignature = ($answer['data']['message'] ?? null) === 'bad_signature';
    sendResponse(422, 'error', 'Trips cannot be confirmed.', ['code' => $badSignature ? 'SIGNATURE_INVALID' : 'INVALID_REQUEST']);
}
$data['failed'] = array_merge($refused, $data['failed']);
sendResponse(200, 'success', 'Trips confirmed.', $data);
