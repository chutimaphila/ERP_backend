<?php

declare(strict_types=1);

// POST /api/conduct/record { employeeCode, kind, score, reason, date, requestId }: OP takes score (1-100) off a driver
// (kind deduct) or gives some back (kind add). The driver sees the reason, never who recorded it (docs/conduct-score-api.md).
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
require_once __DIR__ . '/../objects/TripManagement.php';
$user = requireTripPermission(Permission::CONDUCT_WRITE);
require_once __DIR__ . '/conduct_common.php';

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
    $request = ConductScore::recordRequest(json_decode($raw, true), conductToday());
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
// Operation users may act only on the drivers of the factories assigned to them.
list($directory, $allowed) = conductDirectoryAndScope($user);
$driver = conductDriverInScope($directory, $allowed, $request['employeeCode']);
$client = requireKpnDriverService();

try {
    $answer = $client->request('POST', '/conduct', [], [
        'employeeCode' => $driver['employeeCode'],
        'kind' => $request['kind'],
        'score' => $request['score'],
        'reason' => $request['reason'],
        'date' => $request['date'],
        'givenBy' => TripManagement::unlockedBy($user),
        'ref' => $request['ref'],
    ]);
} catch (Throwable $exception) {
    error_log('[Conduct Score] Recording is unavailable.');
    sendResponse(503, 'error', 'Conduct score is unavailable.', ['code' => 'CONDUCT_SERVICE_UNAVAILABLE']);
}

list($status, $code, $data) = ConductScore::recordResult($answer);
if ($status === 200) {
    sendResponse(200, 'success', 'Conduct entry recorded.', $data);
}
sendResponse($status, 'error', 'Conduct entry cannot be recorded.', ['code' => $code]);
