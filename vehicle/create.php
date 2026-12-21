<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/standalone_auth.php';
$localProfileMode = ErpApiConfig::isLocalMicrosoftProfileEnabled() && !StandaloneAuthConfig::isEnabled();
if ($localProfileMode) {
    require_once __DIR__ . '/../config/use_local_profile_session.php';
}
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

if ($localProfileMode) {
    require_once __DIR__ . '/../config/microsoft_auth.php';
    require_once __DIR__ . '/../middleware/require_driver_read_permission.php';
    requireLocalDriverProfilePermission(Permission::VEHICLE_READ);
    requireLocalDriverProfilePermission(Permission::VEHICLE_CREATE);
} else {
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
}
if (!AuthRequestSecurity::hasTrustedOrigin()) {
    sendResponse(403, 'error', 'Origin not allowed.');
}
$multipart = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) === 'multipart/form-data';
if (!$multipart && !AuthRequestSecurity::hasJsonContentType()) {
    sendResponse(415, 'error', 'Content-Type must be application/json or multipart/form-data.');
}
$csrfValid = $localProfileMode
    ? LocalMicrosoftProfileSession::verifyCsrfToken(AuthRequestSecurity::submittedCsrfToken())
    : AuthSession::verifyCsrfToken(AuthRequestSecurity::submittedCsrfToken());
if (!$csrfValid) {
    sendResponse(403, 'error', 'Invalid request security token.');
}

$contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
if ($contentLength > ($multipart ? 42 * 1024 * 1024 : 16384)) {
    sendResponse(413, 'error', 'Request body is too large.');
}
if ($multipart) {
    if (count($_POST) !== 2 || !isset($_POST['fields'], $_POST['documents']) || !is_string($_POST['fields']) || !$_FILES) {
        sendResponse(422, 'error', 'Missing fields or documents. Check the server upload limits.');
    }
    $expected = json_decode(is_string($_POST['documents']) ? $_POST['documents'] : '', true);
    if (!is_array($expected) || count($expected) !== count($_FILES) || $expected !== array_keys($_FILES)) {
        sendResponse(422, 'error', 'One or more document uploads did not arrive.');
    }
    $body = '{"fields":' . $_POST['fields'] . '}';
} else {
    $body = file_get_contents('php://input');
}
if (!is_string($body) || strlen($body) > 16384) {
    sendResponse(400, 'error', 'Request body is invalid.');
}

require_once __DIR__ . '/../objects/VehicleDocumentStorage.php';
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

$references = [];
$storage = null;
try {
    $repository = new VehicleCreateRepository(
        Database::connectVehicleWrite(),
        isset($fields['M_CUSTOMER']) ? Database::connect('kpattgroup_mk') : null,
        null,
        isset($fields['DRIVER_CODE']) ? Database::connect('kpattgroup_admin') : null
    );
    if ($multipart) {
        $storage = new LegacyDocumentStorage('vehicles');
        $references = $storage->store($_FILES);
    }
    try {
        $id = $repository->create($fields, $references);
    } catch (Throwable $error) {
        if ($storage !== null) $storage->discard();
        throw $error;
    }
    sendResponse(201, 'success', 'Vehicle created successfully.', ['id' => $id]);
} catch (VehicleCreateValidationException $exception) {
    sendResponse(422, 'error', $exception->getMessage());
} catch (InvalidArgumentException $exception) {
    if ($multipart && $storage !== null) {
        sendResponse(422, 'error', 'Invalid document. Use PDF, JPG or PNG up to 10 MiB.');
    }
    sendResponse(503, 'error', 'Vehicle write configuration is unavailable.');
} catch (PDOException $exception) {
    $sqlState = (string) $exception->getCode();
    $driverCode = is_array($exception->errorInfo ?? null) ? (int) ($exception->errorInfo[1] ?? 0) : 0;
    if (strncmp($sqlState, '23', 2) === 0 || in_array($driverCode, [1062, 1451, 1452], true)) {
        sendResponse(409, 'error', 'Vehicle creation conflicts with an existing database constraint.');
    }
    error_log('[Vehicle API] Create database failure. SQLSTATE=' . preg_replace('/[^A-Z0-9]/', '', $sqlState) . ' driver=' . $driverCode);
    sendResponse(500, 'error', 'Unable to create vehicle information.');
} catch (Throwable $exception) {
    error_log('[Vehicle API] Vehicle creation failed.');
    sendResponse(500, 'error', 'Unable to create vehicle information.');
}
