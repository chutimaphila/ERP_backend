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
require_once __DIR__ . '/../objects/VehicleSearchCriteria.php';

try {
    $criteria = VehicleSearchCriteria::fromQuery($_GET);
    $result = (new VehicleInformationRepository(
        Database::connect('kpattgroup_admin'),
        Database::connect('kpattgroup_mk')
    ))->search($criteria['filters'], $criteria['page'], $criteria['limit']);
    $totalPages = $result['total'] > 0 ? (int) ceil($result['total'] / $criteria['limit']) : 0;
    http_response_code(200);
    echo json_encode([
        'status' => 'success',
        'success' => true,
        'message' => 'Vehicles retrieved successfully.',
        'data' => $result['data'],
        'pagination' => ['total' => $result['total'], 'page' => $criteria['page'], 'limit' => $criteria['limit'], 'totalPages' => $totalPages],
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage());
} catch (Throwable $exception) {
    error_log('[Vehicle API] Vehicle search failed.');
    sendResponse(500, 'error', 'Unable to retrieve vehicle information.');
}
