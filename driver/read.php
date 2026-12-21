<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/standalone_auth.php';
// Same local Microsoft profile session as get.php, so list and detail share one permission set.
if (ErpApiConfig::getAppEnvironment() === 'local' && !StandaloneAuthConfig::isEnabled()) {
    require_once __DIR__ . '/../config/use_local_profile_session.php';
}
require_once __DIR__ . '/../config/core.php';

// Reject unsupported methods before authentication; no data is touched either way.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}

// employee/*.php set $registryScope = 'employee' before including this file.
$companyEmployees = ($registryScope ?? 'driver') === 'employee';
require_once __DIR__ . '/../middleware/require_driver_read_permission.php';
$driverPermissions = $companyEmployees
    ? requireDriverPermission(Permission::EMPLOYEE_READ)
    : requireDriverReadPermission();
// Authorization is done: release the session lock so this user's other requests do not queue.
session_write_close();

require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/Driver.php';
require_once __DIR__ . '/../objects/DriverFieldPolicy.php';
require_once __DIR__ . '/../objects/DriverRelatedData.php';
require_once __DIR__ . '/../objects/DriverApiErrorLogger.php';

try {
    $keyword = trim($_GET['keyword'] ?? '');

    if (mb_strlen($keyword, 'UTF-8') > 100) {
        sendResponse(400, 'error', 'Keyword must not exceed 100 characters.');
    }

    $pageInput = $_GET['page'] ?? '1';
    $limitInput = $_GET['limit'] ?? '1000';

    if (
        !is_string($pageInput) ||
        !ctype_digit($pageInput) ||
        (int) $pageInput < 1
    ) {
        sendResponse(400, 'error', 'Page must be a positive integer.');
    }

    if (
        !is_string($limitInput) ||
        !ctype_digit($limitInput) ||
        (int) $limitInput < 1
    ) {
        sendResponse(400, 'error', 'Limit must be a positive integer.');
    }

    $page = (int) $pageInput;
    $limit = max(1, min((int) $limitInput, 1000));
    $offset = ($page - 1) * $limit;

    if ($offset < 0 || $offset > PHP_INT_MAX - $limit) {
        sendResponse(400, 'error', 'Pagination value is too large.');
    }

    $db = Database::connect('kpattgroup_admin');
    $driver = new Driver($db, $companyEmployees);

    $total = $driver->count($keyword);
    $drivers = array_map(
        static function (array $row) use ($driverPermissions): array {
            return DriverFieldPolicy::toApiResponse($row, $driverPermissions);
        },
        // Customer and linked vehicles belong to drivers only.
        $companyEmployees
            ? $driver->search($keyword, $limit, $offset)
            : (new DriverRelatedData(
                Database::connect('kpattgroup_mk'),
                $db
            ))->enrich($driver->search($keyword, $limit, $offset))
    );
    $totalPages = $total > 0 ? (int) ceil($total / $limit) : 0;

    http_response_code(200);
    echo json_encode([
        'status' => 'success',
        'success' => true,
        'message' => 'Drivers retrieved successfully.',
        'data' => $drivers,
        'pagination' => [
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'totalPages' => $totalPages
        ]
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
} catch (Throwable $e) {
    DriverApiErrorLogger::logFailure('search', $e);
    sendResponse(500, 'error', 'Unable to retrieve driver information.');
}
