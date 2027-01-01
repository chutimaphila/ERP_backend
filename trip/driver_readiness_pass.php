<?php

declare(strict_types=1);

// POST /api/trip/driver-readiness-pass {} (2026-12-30): the menu "เช็คความพร้อมคนขับ" asks for the address of KPN DRIVER's
// OP readiness board with a 12-hour pass for the user who clicked: Operation gets the factories assigned to them,
// AdminIT every factory (driver_readiness.read). POST (Origin + CSRF): the answer is a key to that board.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
require_once __DIR__ . '/../objects/DriverReadinessPass.php';
require_once __DIR__ . '/../objects/TripManagement.php';
$user = requireTripPermission(Permission::DRIVER_READINESS_READ);
if (!AuthRequestSecurity::hasTrustedOrigin()) {
    sendResponse(403, 'error', 'Origin not allowed.');
}
if (!AuthSession::verifyCsrfToken(AuthRequestSecurity::submittedCsrfToken())) {
    sendResponse(403, 'error', 'Invalid request security token.');
}
try {
    require_once __DIR__ . '/../config/erp_database.php';
    require_once __DIR__ . '/../objects/OpAccessScope.php';
    // null = no restriction (not an Operation user)
    $allowed = OpAccessScope::allowedCompanies(Database::connect('kpattgroup_user'), Database::connect('kpattgroup_mk'), $user);
    $factories = $allowed === null ? null : DriverReadinessPass::factories(OpAccessScope::busMasterNames($allowed));
} catch (Throwable $exception) {
    error_log('[Driver Readiness] Factory scope is unavailable.');
    sendResponse(503, 'error', 'Driver readiness is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
if ($factories === []) {
    sendResponse(403, 'error', 'No factory is assigned to you.', ['code' => 'NO_FACTORY_ASSIGNED']);
}
$client = requireKpnDriverService();
try {
    if ($factories === null) {
        $factories = DriverReadinessPass::allFactories($client->request('GET', '/companies'));
    }
    $pass = DriverReadinessPass::result(
        $client->request('POST', '/op-pass', [], ['name' => TripManagement::unlockedBy($user), 'factories' => $factories]),
        KpnDriverConfig::getBaseUrl()
    );
} catch (Throwable $exception) {
    error_log('[Driver Readiness] The readiness board is unavailable.');
    sendResponse(503, 'error', 'Driver readiness is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
if ($pass === null) {
    sendResponse(404, 'error', 'None of your factories is on the readiness board.', ['code' => 'NO_FACTORY_ON_BOARD']);
}
sendResponse(200, 'success', 'Driver readiness board.', $pass);
