<?php

declare(strict_types=1);

// POST /api/trip/extra-link/revoke { id } (2026-12-22): the link and its code stop working at once (sent to the wrong
// person, the driver changed). Only for a link of a factory the user may act on.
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

$raw = file_get_contents('php://input', false, null, 0, 257);
try {
    if (!is_string($raw) || strlen($raw) > 256) {
        throw new InvalidArgumentException('Invalid request body.');
    }
    $id = TripExtraLinks::idRequest(json_decode($raw, true));
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
$client = requireKpnDriverService();

// the link's factory first: the user's factory scope decides whether they may see or cancel it
try {
    $answer = $client->request('GET', '/extra-vehicles/link', ['id' => $id]);
    list($status, $code, $data) = TripExtraLinks::linkResult($answer, 'EXTRA_LINK_SHOWN');
} catch (Throwable $exception) {
    error_log('[Trip Management] Extra link is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
if ($status !== 200) {
    sendResponse($status, 'error', 'Extra link is not available.', ['code' => $code]);
}
try {
    require_once __DIR__ . '/../config/erp_database.php';
    require_once __DIR__ . '/../objects/OpAccessScope.php';
    $allowed = OpAccessScope::allowedCompanies(Database::connect('kpattgroup_user'), Database::connect('kpattgroup_mk'), $user);
} catch (Throwable $exception) {
    error_log('[Trip Management] Factory scope is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
if (!OpAccessScope::companyAllowed($allowed, (string) $data['link']['company'])) {
    sendResponse(403, 'error', 'Permission denied.', ['code' => 'PERMISSION_DENIED']);
}

try {
    $answer = $client->request('POST', '/extra-vehicles/revoke', [], ['id' => $id]);
} catch (Throwable $exception) {
    error_log('[Trip Management] Extra link is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
if ($answer['status'] === 200 && ($answer['data']['revoked'] ?? null) === true) {
    sendResponse(200, 'success', 'Extra link cancelled.', ['revoked' => true, 'id' => $id]);
}
if ($answer['status'] === 404) {
    sendResponse(404, 'error', 'Extra link is not available.', ['code' => 'EXTRA_NOT_FOUND']);
}
sendResponse(422, 'error', 'Extra link cannot be cancelled.', ['code' => 'INVALID_REQUEST']);
