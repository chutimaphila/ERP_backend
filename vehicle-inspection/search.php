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
    $parameters = VehicleInspectionRequest::vehicleSearch($_GET, (string) ($_SERVER['QUERY_STRING'] ?? ''));
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', 'Invalid vehicle search query parameters.');
}

try {
    $repository = new VehicleInspectionRepository(
        Database::connect('kpattgroup_admin'),
        Database::connect('kpattgroup_mk')
    );
    $result = $repository->searchByRegistrationPlate(
        $parameters['keyword'],
        $parameters['limit'],
        $parameters['offset']
    );
    $totalPages = $result['total'] > 0 ? (int) ceil($result['total'] / $parameters['limit']) : 0;
    http_response_code(200);
    echo json_encode([
        'status' => 'success',
        'success' => true,
        'message' => 'Vehicles retrieved successfully.',
        'data' => $result['records'],
        'pagination' => [
            'total' => $result['total'],
            'page' => $parameters['page'],
            'limit' => $parameters['limit'],
            'totalPages' => $totalPages,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
} catch (Throwable $e) {
    DriverApiErrorLogger::logFailure('search', $e);
    sendResponse(500, 'error', 'Unable to search vehicles.');
}
