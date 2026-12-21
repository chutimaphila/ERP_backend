<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/standalone_auth.php';
$localProfileMode = ErpApiConfig::isLocalMicrosoftProfileEnabled() && !StandaloneAuthConfig::isEnabled();
if ($localProfileMode) {
    require_once __DIR__ . '/../config/use_local_profile_session.php';
}
require_once __DIR__ . '/../config/core.php';
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['PUT', 'PATCH'], true)) {
    header('Allow: PUT, PATCH, OPTIONS');
    sendResponse(405, 'error', 'Method not allowed.');
}

require_once __DIR__ . '/../middleware/require_vehicle_read_permission.php';
require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
require_once __DIR__ . '/../objects/AuthSession.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

if ($localProfileMode) {
    require_once __DIR__ . '/../config/microsoft_auth.php';
    require_once __DIR__ . '/../middleware/require_driver_read_permission.php';
    requireLocalDriverProfilePermission(Permission::VEHICLE_READ);
    requireLocalDriverProfilePermission(Permission::VEHICLE_UPDATE);
} else {
    $sessionUser = requireVehicleReadPermission();
    try {
        $policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
    } catch (Throwable $exception) {
        error_log('[Vehicle Authorization] Update policy is unavailable.');
        vehicleAuthorizationError(503, 'VEHICLE_ACCESS_UNAVAILABLE', 'Vehicle Information is unavailable.');
    }
    if (!$policy->allows($sessionUser['role'] ?? null, Permission::VEHICLE_UPDATE)) {
        vehicleAuthorizationError(403, 'PERMISSION_DENIED', 'Permission denied.');
    }
}
if (!AuthRequestSecurity::hasTrustedOrigin()) {
    sendResponse(403, 'error', 'Origin not allowed.');
}
if (!AuthRequestSecurity::hasJsonContentType()) {
    sendResponse(415, 'error', 'Content-Type must be application/json.');
}
$csrfValid = $localProfileMode
    ? LocalMicrosoftProfileSession::verifyCsrfToken(AuthRequestSecurity::submittedCsrfToken())
    : AuthSession::verifyCsrfToken(AuthRequestSecurity::submittedCsrfToken());
if (!$csrfValid) {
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
require_once __DIR__ . '/../objects/VehicleUpdateValidator.php';
require_once __DIR__ . '/../objects/VehicleUpdateRepository.php';

try {
    $request = VehicleUpdateValidator::fromJson($body);
} catch (VehicleFieldValidationException $exception) {
    sendResponse(422, 'error', $exception->getMessage());
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage());
}

try {
    $repository = new VehicleUpdateRepository(
        Database::connectVehicleWrite(),
        Database::connect('kpattgroup_mk'),
        null,
        isset($request['fields']['DRIVER_CODE']) ? Database::connect('kpattgroup_admin') : null
    );
    if (!$repository->update($request['id'], $request['fields'])) {
        sendResponse(404, 'error', 'Vehicle not found.');
    }
    sendResponse(200, 'success', 'Vehicle updated successfully.', ['id' => $request['id']]);
} catch (VehicleFieldValidationException $exception) {
    sendResponse(422, 'error', $exception->getMessage());
} catch (PDOException $exception) {
    $sqlState = (string) $exception->getCode();
    $driverCode = is_array($exception->errorInfo ?? null) ? (int) ($exception->errorInfo[1] ?? 0) : 0;
    if (strncmp($sqlState, '23', 2) === 0 || in_array($driverCode, [1062, 1451, 1452], true)) {
        sendResponse(409, 'error', 'Vehicle update conflicts with an existing database constraint.');
    }
    error_log('[Vehicle API] Vehicle update failed during database operation.');
    sendResponse(500, 'error', 'Unable to update vehicle information.');
} catch (Throwable $exception) {
    error_log('[Vehicle API] Vehicle update failed.');
    sendResponse(500, 'error', 'Unable to update vehicle information.');
}
