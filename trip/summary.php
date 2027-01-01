<?php

declare(strict_types=1);

// GET /api/trip/summary?company=SOLSTICE&from=Y-m-d&to=Y-m-d: a factory's rounds over a period (at most 31 days)
// for "สรุปเที่ยววิ่ง", plus every vehicle of the factory. &by=shift|date (2026-12-18): shift day or calendar day.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
require_once __DIR__ . '/../objects/TripSummary.php';
$user = requireTripPermission(Permission::TRIP_READ);

try {
    $company = TripManagement::company($_GET['company'] ?? null);
    $period = TripSummary::period($_GET['from'] ?? null, $_GET['to'] ?? null);
    $by = TripManagement::by($_GET['by'] ?? null);
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
// Operation users see only the factories assigned to them, the head of Operation every factory.
try {
    require_once __DIR__ . '/../config/erp_database.php';
    require_once __DIR__ . '/../objects/OpAccessScope.php';
    $allowed = OpAccessScope::companiesWithHead(Database::connect('kpattgroup_user'), Database::connect('kpattgroup_mk'), $user);
} catch (Throwable $exception) {
    error_log('[Trip Management] Factory scope is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
if (!OpAccessScope::companyAllowed($allowed, $company)) {
    sendResponse(403, 'error', 'Permission denied.', ['code' => 'PERMISSION_DENIED']);
}
$client = requireKpnDriverService();

try {
    $answer = $client->request('GET', '/trips', ['company' => $company, 'from' => $period['from'], 'to' => $period['to'], 'by' => $by]);
    if ($answer['status'] !== 200) {
        sendResponse(400, 'error', 'Invalid request.', ['code' => 'INVALID_REQUEST']);
    }
    $trips = TripSummary::rows($answer['data']['trips'] ?? null);
} catch (Throwable $exception) {
    error_log('[Trip Summary] Trips are unavailable.');
    sendResponse(503, 'error', 'Trip summary is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}

// The vehicle list only adds columns for vehicles with no round: when it can't be read, the page still shows the rounds.
$vehicles = null;
try {
    $answer = $client->request('GET', '/drivers', ['company' => $company]);
    if ($answer['status'] === 200) {
        $vehicles = TripSummary::vehicles($answer['data']['drivers'] ?? null);
    }
} catch (Throwable $exception) {
    error_log('[Trip Summary] Vehicle list is unavailable.');
}

$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d');
sendResponse(200, 'success', 'Trip summary retrieved successfully.', [
    'company' => $company,
    'from' => $period['from'],
    'to' => $period['to'],
    'by' => $by,
    'today' => $today,
    'vehicles' => $vehicles,
    'trips' => $trips,
]);
