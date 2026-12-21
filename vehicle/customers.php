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
require_once __DIR__ . '/../objects/VehicleCustomerLookup.php';

try {
    $customers = (new VehicleCustomerLookup(Database::connect('kpattgroup_mk')))->uniqueCustomers();
    sendResponse(200, 'success', 'Vehicle customers retrieved successfully.', $customers);
} catch (Throwable $exception) {
    error_log('[Vehicle API] Customer lookup failed.');
    sendResponse(500, 'error', 'Unable to retrieve vehicle customers.');
}
