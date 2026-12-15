<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../middleware/require_vehicle_read_permission.php';
requireVehicleReadPermission();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}

require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/VehicleInspectionRepository.php';
require_once __DIR__ . '/../objects/VehicleInspectionRequest.php';
require_once __DIR__ . '/../objects/DriverApiErrorLogger.php';

try {
    $plate = VehicleInspectionRequest::registrationPlate($_GET, (string) ($_SERVER['QUERY_STRING'] ?? ''));
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', 'Invalid plate query parameter.');
}

try {
    $vehicle = VehicleInspectionRequest::lookup($plate, static function (string $plate): ?array {
        $repository = new VehicleInspectionRepository(
            Database::connect('kpattgroup_admin'),
            Database::connect('kpattgroup_mk')
        );
        return $repository->findByRegistrationPlate($plate);
    });

    if ($vehicle === null) {
        sendResponse(404, 'error', 'Vehicle not found.');
    }

    sendResponse(200, 'success', 'Vehicle retrieved successfully.', $vehicle);
} catch (Throwable $e) {
    DriverApiErrorLogger::logFailure('vehicle', $e);
    sendResponse(500, 'error', 'Unable to retrieve vehicle information.');
}
