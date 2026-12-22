<?php

declare(strict_types=1);

// GET /api/vehicle-inspection/daily-checks?company=SOLSTICE&date=Y-m-d: one factory's daily vehicle checks of one day.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_daily_check_access.php';
require_once __DIR__ . '/../objects/TripManagement.php';
$client = requireDailyCheckAccess();

try {
    $company = TripManagement::company($_GET['company'] ?? null);
    $date = TripManagement::date($_GET['date'] ?? null);
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}

try {
    $answer = $client->request('GET', '/inspections', ['company' => $company, 'date' => $date]);
    if ($answer['status'] !== 200) {
        sendResponse(400, 'error', 'Invalid request.', ['code' => 'INVALID_REQUEST']);
    }
    sendResponse(200, 'success', 'Daily checks retrieved successfully.', [
        'company' => $company,
        'date' => $date,
        'inspections' => DailyCheckReport::rows($answer['data']['inspections'] ?? null),
    ]);
} catch (Throwable $exception) {
    error_log('[Daily Check] Daily checks are unavailable.');
    sendResponse(503, 'error', 'Daily checks are unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
