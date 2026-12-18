<?php

declare(strict_types=1);

// POST /api/conduct/cancel { employeeCode, ref }: cancel an entry recorded by mistake (deleted in KPN DRIVER; the score
// is counted again). KPN DRIVER checks that the entry belongs to this driver, so OP can only cancel within their scope.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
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
    $request = ConductScore::cancelRequest(json_decode($raw, true));
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
list($directory, $allowed) = conductDirectoryAndScope($user);
$driver = conductDriverInScope($directory, $allowed, $request['employeeCode']);
$client = requireKpnDriverService();

try {
    $answer = $client->request('POST', '/conduct/cancel', [], [
        'employeeCode' => $driver['employeeCode'],
        'ref' => $request['ref'],
    ]);
} catch (Throwable $exception) {
    error_log('[Conduct Score] Cancelling is unavailable.');
    sendResponse(503, 'error', 'Conduct score is unavailable.', ['code' => 'CONDUCT_SERVICE_UNAVAILABLE']);
}

list($status, $code, $data) = ConductScore::cancelResult($answer);
if ($status === 200) {
    sendResponse(200, 'success', 'Conduct entry cancelled.', $data);
}
sendResponse($status, 'error', 'Conduct entry cannot be cancelled.', ['code' => $code]);
