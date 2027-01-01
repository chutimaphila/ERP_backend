<?php

declare(strict_types=1);

// GET /api/trip/billing?company=UNIVANCE&start=Y-m-d: one billing cycle of a factory, person by person, for
// "ยืนยันรอบบิล" on "สรุปเที่ยววิ่ง" (2026-12-24). start = the first day of one of the cycles; left out = the finished
// cycle drivers may still confirm, else the running one.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
require_once __DIR__ . '/../objects/TripBilling.php';
$user = requireTripPermission(Permission::TRIP_READ);

try {
    $company = TripManagement::company($_GET['company'] ?? null);
    $start = TripBilling::start($_GET['start'] ?? null);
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

$notFound = false;
try {
    $answer = $client->request('GET', '/billing', ['company' => $company] + ($start === null ? [] : ['start' => $start]));
    $notFound = $answer['status'] === 404 && ($answer['data']['message'] ?? null) === 'unknown_cycle';
    if (!$notFound && $answer['status'] !== 200) {
        throw new UnexpectedValueException('Unexpected billing answer.'); // e.g. an older KPN DRIVER without /billing
    }
    $page = $notFound ? [] : TripBilling::page($answer['data']);
} catch (Throwable $exception) {
    error_log('[Trip Billing] The billing cycle is unavailable.');
    sendResponse(503, 'error', 'The billing cycle is unavailable.', ['code' => 'TRIP_BILLING_UNAVAILABLE']);
}
if ($notFound) {
    sendResponse(404, 'error', 'Billing cycle not found.', ['code' => 'TRIP_BILLING_CYCLE_NOT_FOUND']);
}
sendResponse(200, 'success', 'Billing cycle retrieved successfully.', ['company' => $company] + $page);
