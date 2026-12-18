<?php

declare(strict_types=1);

// GET /api/conduct/history?employeeCode=KPN030: one driver's points and every entry (newest first, with who recorded it).
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
$user = requireTripPermission(Permission::CONDUCT_READ);
require_once __DIR__ . '/conduct_common.php';

try {
    $employeeCode = ConductScore::employeeCode($_GET['employeeCode'] ?? null);
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
list($directory, $allowed) = conductDirectoryAndScope($user);
$driver = conductDriverInScope($directory, $allowed, $employeeCode);
$client = requireKpnDriverService();

try {
    $answer = $client->request('GET', '/conduct', ['employeeCode' => $driver['employeeCode']]);
    if ($answer['status'] !== 200) {
        throw new UnexpectedValueException('Invalid history.');
    }
    $history = ConductScore::history($answer['data']);
    sendResponse(200, 'success', 'History retrieved successfully.', [
        'employeeCode' => $driver['employeeCode'],
        'name' => $driver['name'],
        'company' => $driver['company'],
        'fullPoints' => ConductScore::FULL_POINTS,
        'points' => $history['points'],
        'entries' => $history['entries'],
    ]);
} catch (Throwable $exception) {
    error_log('[Conduct Score] History is unavailable.');
    sendResponse(503, 'error', 'Conduct score is unavailable.', ['code' => 'CONDUCT_SERVICE_UNAVAILABLE']);
}
