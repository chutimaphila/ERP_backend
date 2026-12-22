<?php

declare(strict_types=1);

// GET /api/vehicle-inspection/daily-check?id=1234: one daily vehicle check with every checklist item.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_daily_check_access.php';
$client = requireDailyCheckAccess();

try {
    $id = DailyCheckReport::id($_GET['id'] ?? null);
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}

try {
    $answer = $client->request('GET', '/inspections/' . $id);
    // The driver may have deleted and resent the check (new id): the page reloads the day.
    if ($answer['status'] === 404) {
        sendResponse(404, 'error', 'Inspection not found.', ['code' => 'NOT_FOUND']);
    }
    $item = $answer['data']['inspection'] ?? null;
    if ($answer['status'] !== 200 || !is_array($item)) {
        throw new UnexpectedValueException('Invalid inspection.');
    }
    sendResponse(200, 'success', 'Daily check retrieved successfully.', ['inspection' => DailyCheckReport::row($item, true)]);
} catch (Throwable $exception) {
    error_log('[Daily Check] Daily check is unavailable.');
    sendResponse(503, 'error', 'Daily checks are unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
