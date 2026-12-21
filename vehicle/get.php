<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/core.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET, OPTIONS');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_vehicle_read_permission.php';
requireVehicleReadPermission();
// Authorization is done: release the session lock so this user's other requests do not queue.
session_write_close();

require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/VehicleInformationRepository.php';
require_once __DIR__ . '/../objects/VehicleUpdateValidator.php';

try {
    if (!array_key_exists('id', $_GET)) {
        sendResponse(400, 'error', 'Vehicle ID is required.');
    }
    try {
        $id = VehicleUpdateValidator::parseId($_GET['id']);
    } catch (InvalidArgumentException $exception) {
        sendResponse(400, 'error', 'Vehicle ID is invalid.');
    }
    $vehicle = (new VehicleInformationRepository(
        Database::connect('kpattgroup_admin'),
        Database::connect('kpattgroup_mk')
    ))->getById($id);
    if ($vehicle === null) {
        sendResponse(404, 'error', 'Vehicle not found.');
    }
    sendResponse(200, 'success', 'Vehicle retrieved successfully.', $vehicle);
} catch (Throwable $exception) {
    error_log('[Vehicle API] Vehicle detail lookup failed.');
    sendResponse(500, 'error', 'Unable to retrieve vehicle information.');
}
