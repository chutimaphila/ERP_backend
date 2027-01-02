<?php

declare(strict_types=1);

// POST /api/trip/compare/edit { company, code, reason, cells: [{ day, route, bus, from, to }] }: Account corrects วางบิล and พขร.
// of a vehicle on a sent day; its route follows, with the Managing Director's code. Only in the ERP: KPN DRIVER and the booking system keep theirs.
require_once __DIR__ . '/compare_common.php';
require_once __DIR__ . '/../objects/TripEditStore.php';
['actor' => $actor, 'allowed' => $allowed] = tripCompareScope('POST', Permission::TRIP_COMPARE_EDIT);

try {
    $raw = file_get_contents('php://input', false, null, 0, 524289);
    if (!is_string($raw) || strlen($raw) > 524288) {
        throw new InvalidArgumentException('Invalid request body.');
    }
    $request = TripEditStore::request(json_decode($raw, true));
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
if (!OpAccessScope::companyAllowed($allowed, $request['company'])) {
    sendResponse(403, 'error', 'Permission denied.', ['code' => 'PERMISSION_DENIED']);
}
try {
    (new TripEditStore(Database::connectAccount()))->save($request, $actor);
} catch (TripSubmissionConflict $exception) {
    sendResponse(409, 'error', 'The totals were not changed.', ['code' => $exception->getMessage()]);
} catch (Throwable $exception) {
    tripCompareUnavailable($exception);
}
sendResponse(200, 'success', 'The totals were changed.', ['cells' => count($request['cells'])]);
