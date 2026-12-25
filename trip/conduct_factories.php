<?php

declare(strict_types=1);

// GET /api/conduct/factories: the factories of the "คะแนนความประพฤติ" picker with their number of drivers (from the ERP).
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
$user = requireTripPermission(Permission::CONDUCT_READ);
require_once __DIR__ . '/conduct_common.php';

list($directory, $allowed) = conductDirectoryAndScope($user);
sendResponse(200, 'success', 'Factories retrieved successfully.', [
    'full' => ConductScore::FULL_SCORE,
    'factories' => $directory->factories($allowed),
    'today' => conductToday(),
]);
