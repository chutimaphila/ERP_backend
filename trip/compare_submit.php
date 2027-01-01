<?php

declare(strict_types=1);

// POST /api/trip/compare/submit { company, by, days: [{ day, version }] }:
// sends the totals of these days to Account. A day can be sent once and never changes after that (user decision 2026-12-31).
// The totals are the system's own: a wrong one is corrected at its source, not here (user decision 2027-01-01).
require_once __DIR__ . '/compare_common.php';
require_once __DIR__ . '/../objects/TripBilling.php';
['actor' => $actor, 'allowed' => $allowed] = tripCompareScope('POST', Permission::TRIP_COMPARE_SUBMIT);

try {
    $raw = file_get_contents('php://input', false, null, 0, 524289);
    if (!is_string($raw) || strlen($raw) > 524288) {
        throw new InvalidArgumentException('Invalid request body.');
    }
    $request = TripCompare::submissionRequest(json_decode($raw, true));
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
$company = $request['company'];
if (!OpAccessScope::companyAllowed($allowed, $company)) {
    sendResponse(403, 'error', 'Permission denied.', ['code' => 'PERMISSION_DENIED']);
}
$client = requireKpnDriverService();

try {
    $days = array_keys($request['versions']);
    $answer = $client->request('GET', '/billing', ['company' => $company]);
    $billing = $answer['status'] === 200 ? TripBilling::page($answer['data']) : null;
    // the cut-off days can't be read now: the cycles shown may be wrong, and the way of counting is fixed per cycle
    if ($billing === null || !$billing['available']) {
        throw new TripSubmissionConflict('TRIP_BILLING_CYCLE_UNKNOWN');
    }
    $table = tripCompareTable($client, $company, $request['by'], min($days), max($days));
    $submission = TripCompare::submission(
        $request, $table, tripCompareVehicles($client, $company, $table['rounds']), $billing['cycles'],
        (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d')
    );
    (new TripSubmissionStore(Database::connectAccount()))->submit($company, $request['by'], $submission, $actor);
} catch (TripSubmissionConflict $exception) {
    sendResponse(409, 'error', 'The totals were not sent.', ['code' => $exception->getMessage()]);
} catch (Throwable $exception) {
    tripCompareUnavailable($exception);
}
sendResponse(200, 'success', 'The totals were sent to Account.', ['days' => $days]);
