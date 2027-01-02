<?php

declare(strict_types=1);

// GET /api/trip/compare?company=&from=Y-m-d&to=Y-m-d&by=shift|date: planned and driven rounds per route and day, at most 31 days.
// Days sent to Account show what was sent. sent=1 (always for Account): only those days.
require_once __DIR__ . '/compare_common.php';
require_once __DIR__ . '/../objects/TripEditStore.php';
['actor' => $actor, 'allowed' => $allowed] = tripCompareScope();
$sentOnly = tripCompareSentOnly($actor);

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

// null = can't be read: the live numbers still show, but the page must say so and not offer to send
$sent = null;
$edits = [];
$fixedBy = null;
try {
    $store = new TripSubmissionStore(Database::connectAccount());
    $sent = $store->between($company, $period['from'], $period['to']);
    $fixedBy = $store->countMode($company, $period['to']);
    $edits = (new TripEditStore(Database::connectAccount()))->between($company, $period['from'], $period['to']);
} catch (Throwable $exception) {
    if ($sentOnly) {
        tripCompareUnavailable($exception);
    }
    $sent = null;
    error_log('[Trip Compare] Submissions are unavailable: ' . get_class($exception));
}

$table = ['rounds' => [], 'waitingDays' => []];
$vehicles = [];
if ($sentOnly) {
    $by = $fixedBy ?? (array_values($sent)[0]['by'] ?? $by);
} else {
    $client = requireKpnDriverService();
    try {
        $table = tripCompareTable($client, $company, $by, $period['from'], $period['to']);
    } catch (Throwable $exception) {
        tripCompareUnavailable($exception);
    }
    $vehicles = tripCompareVehicles($client, $company, $table['rounds']);
}
sendResponse(200, 'success', 'Trip comparison retrieved successfully.', [
    'company' => $company, 'from' => $period['from'], 'to' => $period['to'], 'by' => $by, 'fixedBy' => $fixedBy, 'submissionsAvailable' => $sent !== null,
] + TripCompare::withSubmissions($table, $vehicles, $sent ?? [], $edits));
