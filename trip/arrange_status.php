<?php

declare(strict_types=1);

// GET /api/trip/arrange-status?date=Y-m-d (no date = today): arranging status per factory from the booking system.
// Operation sees its own factories, its head and the other roles all of them (user decision 2027-01-01).
require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../config/core.php';
// Resolves the signed-in ERP user, on the local site too; not specific to vehicles.
require_once __DIR__ . '/../middleware/require_vehicle_inspection_permission.php';
require_once __DIR__ . '/../config/booking_status.php';
require_once __DIR__ . '/../objects/ArrangeStatus.php';
require_once __DIR__ . '/../objects/OpAccessScope.php';
require_once __DIR__ . '/../objects/TripManagement.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    sendResponse(405, 'error', 'Method not allowed.');
}
$actor = requireVehicleInspectionPermission(Permission::ARRANGE_STATUS_READ);

try {
    $date = isset($_GET['date']) ? TripManagement::date($_GET['date']) : null;
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}

try {
    $allowed = OpAccessScope::companiesWithHead(Database::connect('kpattgroup_user'), Database::connect('kpattgroup_mk'), $actor);
} catch (Throwable $exception) {
    error_log('[Arrange Status] Factory scope failed: ' . get_class($exception));
    sendResponse(503, 'error', 'Arrange status is unavailable.', ['code' => 'BOOKING_STATUS_UNAVAILABLE']);
}
try {
    // the same kind of partner API as KPN DRIVER (Bearer token, JSON, HTTPS), so the same client
    $client = new KpnDriverClient(BookingStatusConfig::getBaseUrl(), BookingStatusConfig::getToken(), 20);
} catch (InvalidArgumentException $exception) {
    error_log('[Arrange Status] ' . $exception->getMessage());
    sendResponse(503, 'error', 'Arrange status is unavailable.', ['code' => 'BOOKING_STATUS_NOT_READY']);
}
try {
    $status = ArrangeStatus::fetch($client, $date);
} catch (ArrangeStatusUnavailable $exception) {
    error_log('[Arrange Status] ' . $exception->getMessage());
    sendResponse(503, 'error', 'Arrange status is unavailable.', ['code' => $exception->getMessage()]);
}
sendResponse(200, 'success', 'Arrange status retrieved successfully.', ArrangeStatus::onlyFactories($status, $allowed));
