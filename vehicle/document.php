<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/standalone_auth.php';
if (ErpApiConfig::getAppEnvironment() === 'local' && !StandaloneAuthConfig::isEnabled()) {
    require_once __DIR__ . '/../config/use_local_profile_session.php';
}
require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../objects/DriverFileResponseSender.php';
require_once __DIR__ . '/../objects/VehicleFileConfig.php';
require_once __DIR__ . '/../objects/VehicleFileRequest.php';
require_once __DIR__ . '/../objects/VehicleFileRepository.php';
require_once __DIR__ . '/../objects/ErpFileClient.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    DriverFileHttpError::send(405, 'METHOD_NOT_ALLOWED', 'Method not allowed.');
}

try {
    $request = VehicleFileRequest::fromQuery(
        $_GET,
        is_string($_SERVER['QUERY_STRING'] ?? null) ? $_SERVER['QUERY_STRING'] : ''
    );
} catch (InvalidArgumentException $exception) {
    DriverFileHttpError::send(400, 'INVALID_REQUEST', 'Invalid vehicle document request.');
}

$configuration = VehicleFileConfig::fromEnvironment();
if (!$configuration->isEnabledLocally() && !$configuration->isEnabledInProduction()) {
    DriverFileHttpError::send(503, 'FILE_INTEGRATION_UNAVAILABLE', 'Vehicle document access is unavailable.');
}

require_once __DIR__ . '/../middleware/require_vehicle_read_permission.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';
$sessionUser = requireVehicleReadPermission(true);
if (ErpApiConfig::getAppEnvironment() === 'local'
    && !StandaloneAuthConfig::isEnabled()
    && !empty($GLOBALS['SAFEOP_LOCAL_PROFILE_SESSION_CONTEXT'])) {
    requireLocalDriverProfilePermission(Permission::VEHICLE_DOCUMENT_READ);
} else {
    $policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
    if (!$policy->allows($sessionUser['role'] ?? null, Permission::VEHICLE_DOCUMENT_READ)) {
        vehicleAuthorizationError(403, 'PERMISSION_DENIED', 'Permission denied.');
    }
}
// Authorization is done: release the session lock so this user's other requests do not queue.
session_write_close();

try {
    require_once __DIR__ . '/../config/erp_database.php';
    $reference = (new VehicleFileRepository(Database::connect('kpattgroup_admin')))
        ->reference($request['id'], $request['type']);
    if ($reference === null) {
        DriverFileHttpError::send(404, 'FILE_NOT_FOUND', 'Requested vehicle document was not found.');
    }

    require_once __DIR__ . '/../objects/VehicleDocumentStorage.php';
    if (VehicleDocumentStorage::isPrivateReference($reference)) {
        header("Content-Security-Policy: sandbox; default-src 'none'");
        DriverFileResponseSender::send((new VehicleDocumentStorage())->read($reference));
    }
    $client = new ErpFileClient(null, ErpApiConfig::getBaseUrl());
    if ($request['type'] === 'registration') {
        $file = $client->vehicleRegistrationDocument($reference);
    } elseif ($request['type'] === 'insurance') {
        $file = $client->vehicleInsuranceDocument($reference);
    } elseif ($request['type'] === 'act') {
        $file = $client->vehicleActDocument($reference);
    } else {
        $file = $client->vehicleTaxDocument($reference);
    }
    header("Content-Security-Policy: sandbox; default-src 'none'");
    DriverFileResponseSender::send($file);
} catch (ErpFileException $exception) {
    if ($exception->reason() === 'file_not_found') {
        DriverFileHttpError::send(404, 'FILE_NOT_FOUND', 'Requested vehicle document was not found.');
    }
    $diagnostic = $exception->reason();
    if ($exception->upstreamStatus() !== null) {
        $diagnostic .= '; upstream_http=' . $exception->upstreamStatus();
    }
    if ($exception->upstreamContentType() !== null) {
        $diagnostic .= '; upstream_content_type=' . $exception->upstreamContentType();
    }
    if ($exception->transportErrorCode() !== null) {
        $diagnostic .= '; curl_errno=' . $exception->transportErrorCode();
    }
    error_log('[Vehicle File API] upstream operation failed (' . $diagnostic . ').');
    DriverFileHttpError::send(502, 'FILE_UNAVAILABLE', 'Requested vehicle document is unavailable.');
} catch (Throwable $exception) {
    error_log('[Vehicle File API] document retrieval failed.');
    DriverFileHttpError::send(500, 'FILE_UNAVAILABLE', 'Requested vehicle document is unavailable.');
}
