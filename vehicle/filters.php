<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_vehicle_read_permission.php';
requireVehicleReadPermission();
// Authorization is done: release the session lock so this user's other requests do not queue.
session_write_close();

require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/VehicleInformationRepository.php';

try {
    $data = (new VehicleInformationRepository(
        Database::connect('kpattgroup_admin'),
        Database::connect('kpattgroup_mk')
    ))->filters();
    http_response_code(200);
    echo json_encode([
        'status' => 'success',
        'success' => true,
        'message' => 'Vehicle filter options retrieved successfully.',
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $exception) {
    error_log('[Vehicle API] Vehicle filter lookup failed.');
    sendResponse(500, 'error', 'Unable to retrieve vehicle filter options.');
}
