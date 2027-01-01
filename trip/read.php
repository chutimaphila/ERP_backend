<?php

declare(strict_types=1);

// GET /api/trip/read?company=SOLSTICE&date=Y-m-d[&by=shift|date]: a factory's rounds of one day with the drivers' scan
// confirmation. by=shift (2026-12-18) = the shift day: an out round before 12:00 the next morning belongs to this day.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
require_once __DIR__ . '/../objects/TripManagement.php';
$user = requireTripPermission(Permission::TRIP_READ);

try {
    $company = TripManagement::company($_GET['company'] ?? null);
    $date = TripManagement::date($_GET['date'] ?? null);
    $by = TripManagement::by($_GET['by'] ?? null);
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
try {
    require_once __DIR__ . '/../config/erp_database.php';
    require_once __DIR__ . '/../objects/OpAccessScope.php';
    $allowed = OpAccessScope::allowedCompanies(Database::connect('kpattgroup_user'), Database::connect('kpattgroup_mk'), $user);
} catch (Throwable $exception) {
    error_log('[Trip Management] Factory scope is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
if (!OpAccessScope::companyAllowed($allowed, $company)) {
    sendResponse(403, 'error', 'Permission denied.', ['code' => 'PERMISSION_DENIED']);
}
$client = requireKpnDriverService();

try {
    $answer = $client->request('GET', '/trips', ['company' => $company, 'from' => $date, 'to' => $date, 'by' => $by]);
    if ($answer['status'] !== 200) {
        sendResponse(400, 'error', 'Invalid request.', ['code' => 'INVALID_REQUEST']);
    }
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d');
    $trips = TripManagement::rows($answer['data']['trips'] ?? null, $today);
    if ($trips !== []) {
        require_once __DIR__ . '/sent_day_lock.php';
        foreach (tripSentRounds($company, $trips) as $index => $isSent) {
            if ($isSent) {
                $trips[$index] = ['canUnlock' => false, 'canConfirm' => false, 'canCut' => false] + $trips[$index];
            }
        }
    }
    sendResponse(200, 'success', 'Trips retrieved successfully.', [
        'company' => $company,
        'date' => $date,
        'by' => $by,
        'today' => $today,
        'trips' => $trips,
    ]);
} catch (Throwable $exception) {
    error_log('[Trip Management] Trips are unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
