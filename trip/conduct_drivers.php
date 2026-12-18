<?php

declare(strict_types=1);

// GET /api/conduct/drivers?company=SOLSTICE: a factory's drivers (from the ERP) with their behaviour points (from KPN DRIVER).
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
require_once __DIR__ . '/../objects/TripManagement.php';
$user = requireTripPermission(Permission::CONDUCT_READ);
require_once __DIR__ . '/conduct_common.php';

try {
    $company = strtoupper(trim(TripManagement::company($_GET['company'] ?? null)));
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
list($directory, $allowed) = conductDirectoryAndScope($user);
if (!OpAccessScope::companyAllowed($allowed, $company)) {
    sendResponse(403, 'error', 'Permission denied.', ['code' => 'PERMISSION_DENIED']);
}
$drivers = $directory->driversOf($company);
$client = requireKpnDriverService();

try {
    $people = [];
    foreach (array_chunk(array_column($drivers, 'employeeCode'), ConductScore::BATCH) as $codes) {
        $answer = $client->request('GET', '/conduct/scores', ['employeeCodes' => implode(',', $codes)]);
        if ($answer['status'] !== 200 || !is_array($answer['data']['people'] ?? null)) {
            throw new UnexpectedValueException('Invalid score list.');
        }
        $people = array_merge($people, array_values($answer['data']['people']));
    }
    sendResponse(200, 'success', 'Drivers retrieved successfully.', [
        'company' => $company,
        'fullPoints' => ConductScore::FULL_POINTS,
        'drivers' => ConductScore::driverRows($drivers, $people),
    ]);
} catch (Throwable $exception) {
    error_log('[Conduct Score] Scores are unavailable.');
    sendResponse(503, 'error', 'Conduct score is unavailable.', ['code' => 'CONDUCT_SERVICE_UNAVAILABLE']);
}
