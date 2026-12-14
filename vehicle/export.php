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
    requireLocalDriverProfilePermission(Permission::VEHICLE_EXPORT);
} else {
    $sessionUser = requireVehicleReadPermission();
    try {
        $policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
    } catch (Throwable $exception) {
        error_log('[Vehicle Authorization] Export policy is unavailable.');
        vehicleAuthorizationError(503, 'VEHICLE_ACCESS_UNAVAILABLE', 'Vehicle Information is unavailable.');
    }
    if (!$policy->allows($sessionUser['role'] ?? null, Permission::VEHICLE_EXPORT)) {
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

$maxRequestBytes = 65536;
if (isset($_SERVER['CONTENT_LENGTH']) && (int) $_SERVER['CONTENT_LENGTH'] > $maxRequestBytes) {
    sendResponse(400, 'error', 'Export request is too large.');
}
$input = fopen('php://input', 'rb');
$body = $input === false ? false : stream_get_contents($input, $maxRequestBytes + 1);
if (is_resource($input)) {
    fclose($input);
}
if (!is_string($body) || strlen($body) > $maxRequestBytes) {
    sendResponse(400, 'error', 'Export request is invalid.');
}

require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/VehicleExportPolicy.php';
require_once __DIR__ . '/../objects/VehicleExportRepository.php';

try {
    $request = VehicleExportPolicy::fromJson($body);
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage());
}

$stream = fopen('php://temp/maxmemory:2097152', 'w+b');
if ($stream === false) {
    sendResponse(500, 'error', 'Unable to export vehicle information.');
}
try {
    (new VehicleExportRepository(
        Database::connect('kpattgroup_admin'),
        Database::connect('kpattgroup_mk')
    ))->writeCsv($stream, $request);
    rewind($stream);
    $filename = 'vehicle_information_' . (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Ymd') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    fpassthru($stream);
    fclose($stream);
    exit;
} catch (Throwable $exception) {
    fclose($stream);
    error_log('[Vehicle API] Vehicle export failed.');
    sendResponse(500, 'error', 'Unable to export vehicle information.');
}
