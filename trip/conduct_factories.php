<?php

declare(strict_types=1);

// GET /api/conduct/factories: the factories of the "คะแนนความประพฤติ" picker with their number of drivers (from the ERP),
// plus the suggested incidents (from KPN DRIVER).
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
$user = requireTripPermission(Permission::CONDUCT_READ);
require_once __DIR__ . '/conduct_common.php';

list($directory, $allowed) = conductDirectoryAndScope($user);
$client = requireKpnDriverService();

try {
    $answer = $client->request('GET', '/conduct/cases');
    if ($answer['status'] !== 200) {
        throw new UnexpectedValueException('Invalid case list.');
    }
    sendResponse(200, 'success', 'Factories retrieved successfully.', [
        'fullPoints' => ConductScore::FULL_POINTS,
        'factories' => $directory->factories($allowed),
        'cases' => ConductScore::cases($answer['data']),
        'today' => conductToday(),
    ]);
} catch (Throwable $exception) {
    error_log('[Conduct Score] Suggested cases are unavailable.');
    sendResponse(503, 'error', 'Conduct score is unavailable.', ['code' => 'CONDUCT_SERVICE_UNAVAILABLE']);
}
