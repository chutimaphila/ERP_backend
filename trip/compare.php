<?php

declare(strict_types=1);

// GET /api/trip/compare?company=&from=Y-m-d&to=Y-m-d&by=shift|date: planned and driven rounds per route and day, at most 31 days.
require_once __DIR__ . '/compare_common.php';
$allowed = tripCompareScope();

try {
    $company = TripManagement::company($_GET['company'] ?? null);
    $period = TripSummary::period($_GET['from'] ?? null, $_GET['to'] ?? null);
    $by = TripManagement::by($_GET['by'] ?? null);
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
if (!OpAccessScope::companyAllowed($allowed, $company)) {
    sendResponse(403, 'error', 'Permission denied.', ['code' => 'PERMISSION_DENIED']);
}
$client = requireKpnDriverService();

try {
    $answer = $client->request('GET', '/trips', ['company' => $company, 'from' => $period['from'], 'to' => $period['to'], 'by' => $by]);
    if ($answer['status'] !== 200) {
        throw new UnexpectedValueException('KPN DRIVER refused the request.');
    }
    $table = TripCompare::table($answer['data']['trips'] ?? null, $by, $period['from'], $period['to']);
} catch (Throwable $exception) {
    tripCompareUnavailable($exception);
}

// Only the plates of the vehicles: when the list can't be read, the numbers still show.
$vehicles = [];
try {
    $answer = $client->request('GET', '/drivers', ['company' => $company]);
    if ($answer['status'] === 200) {
        $vehicles = TripSummary::vehicles($answer['data']['drivers'] ?? null);
    }
} catch (Throwable $exception) {
    error_log('[Trip Compare] Vehicle list is unavailable.');
}
sendResponse(200, 'success', 'Trip comparison retrieved successfully.', ['company' => $company, 'from' => $period['from'], 'to' => $period['to'], 'by' => $by, 'vehicles' => $vehicles] + $table);
