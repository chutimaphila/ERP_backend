<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/core.php';
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'POST') {
    header('Allow: POST, OPTIONS');
    sendResponse(405, 'error', 'Method not allowed.');
}

require_once __DIR__ . '/../middleware/require_vehicle_read_permission.php';
require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
require_once __DIR__ . '/../objects/AuthSession.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

$sessionUser = requireVehicleReadPermission();
try {
    $policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
} catch (Throwable $exception) {
    error_log('[Vehicle Authorization] Create policy is unavailable.');
    vehicleAuthorizationError(503, 'VEHICLE_ACCESS_UNAVAILABLE', 'Vehicle Information is unavailable.');
}
if (!$policy->allows($sessionUser['role'] ?? null, Permission::VEHICLE_CREATE)) {
    vehicleAuthorizationError(403, 'PERMISSION_DENIED', 'Permission denied.');
}
if (!AuthRequestSecurity::hasTrustedOrigin()) {
    sendResponse(403, 'error', 'Origin not allowed.');
}
if (!AuthRequestSecurity::hasJsonContentType()) {
    sendResponse(415, 'error', 'Content-Type must be application/json.');
}
if (!AuthSession::verifyCsrfToken(AuthRequestSecurity::submittedCsrfToken())) {
    sendResponse(403, 'error', 'Invalid request security token.');
}

$contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
if ($contentLength > 16384) {
    sendResponse(400, 'error', 'Request body is too large.');
}
$body = file_get_contents('php://input');
if (!is_string($body) || strlen($body) > 16384) {
    sendResponse(400, 'error', 'Request body is invalid.');
}

require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/VehicleCreateValidator.php';
require_once __DIR__ . '/../objects/VehicleCreateRepository.php';

try {
    $fields = VehicleCreateValidator::fromJson($body);
} catch (VehicleCreateValidationException $exception) {
    sendResponse(422, 'error', $exception->getMessage());
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage());
}

try {
    $repository = new VehicleCreateRepository(
        Database::connectVehicleWrite(),
        Database::connect('kpattgroup_mk')
    );
    $id = $repository->create($fields);
    sendResponse(201, 'success', 'Vehicle created successfully.', ['id' => $id]);
} catch (VehicleCreateValidationException $exception) {
    sendResponse(422, 'error', $exception->getMessage());
} catch (PDOException $exception) {
    $sqlState = (string) $exception->getCode();
    $driverCode = is_array($exception->errorInfo ?? null) ? (int) ($exception->errorInfo[1] ?? 0) : 0;
    if (strncmp($sqlState, '23', 2) === 0 || in_array($driverCode, [1062, 1451, 1452], true)) {
        sendResponse(409, 'error', 'Vehicle creation conflicts with an existing database constraint.');
    }
    error_log('[Vehicle API] Vehicle creation failed during database operation.');
    sendResponse(500, 'error', 'Unable to create vehicle information.');
} catch (Throwable $exception) {
    error_log('[Vehicle API] Vehicle creation failed.');
    sendResponse(500, 'error', 'Unable to create vehicle information.');
}
