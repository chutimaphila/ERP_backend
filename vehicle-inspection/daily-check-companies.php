<?php

declare(strict_types=1);

// GET /api/vehicle-inspection/daily-checks/companies: the factory short names (from KPN DRIVER) for the daily check report.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_daily_check_access.php';
$client = requireDailyCheckAccess();

try {
    $answer = $client->request('GET', '/companies');
    $list = $answer['data']['companies'] ?? null;
    if ($answer['status'] !== 200 || !is_array($list)) {
        throw new UnexpectedValueException('Invalid factory list.');
    }
    $companies = array_values(array_filter($list, 'is_string'));
    sort($companies, SORT_NATURAL | SORT_FLAG_CASE);
    sendResponse(200, 'success', 'Factories retrieved successfully.', ['companies' => $companies]);
} catch (Throwable $exception) {
    error_log('[Daily Check] Factory list is unavailable.');
    sendResponse(503, 'error', 'Daily checks are unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
