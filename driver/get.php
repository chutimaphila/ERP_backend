<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/standalone_auth.php';
if (ErpApiConfig::getAppEnvironment() === 'local' && !StandaloneAuthConfig::isEnabled()) {
    require_once __DIR__ . '/../config/use_local_profile_session.php';
}
require_once __DIR__ . '/../config/core.php';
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

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}

try {
    $code = $_GET['code'] ?? '';

    if (!is_string($code)) {
        sendResponse(400, 'error', 'Invalid driver code.');
    }

    $code = trim($code);

    if ($code === '') {
        sendResponse(400, 'error', 'Driver code is required.');
    }

    if (strlen($code) > 64 || !preg_match('/^[a-zA-Z0-9\-_]+$/', $code)) {
        sendResponse(400, 'error', 'Invalid driver UUID/GUID format.');
    }

    $db = Database::connect('kpattgroup_admin');
    $driver = new Driver($db, $companyEmployees);
    $result = $driver->getByCode($code);

    if ($result === false) {
        sendResponse(404, 'error', 'Driver not found.');
    }

    if (!$companyEmployees) {
        $result = (new DriverRelatedData(
            Database::connect('kpattgroup_mk'),
            $db
        ))->enrich([$result])[0];
    }

    sendResponse(
        200,
        'success',
        'Driver retrieved successfully.',
        DriverFieldPolicy::toDetailApiResponse($result, $driverPermissions)
    );
} catch (Throwable $e) {
    DriverApiErrorLogger::logFailure('get', $e);
    sendResponse(500, 'error', 'Unable to retrieve driver information.');
}
