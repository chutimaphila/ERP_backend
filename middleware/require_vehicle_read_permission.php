<?php

declare(strict_types=1);

require_once __DIR__ . '/require_driver_read_permission.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';
require_once __DIR__ . '/../objects/AccountProfileLookup.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

final class VehicleLocalIdentityRejected extends RuntimeException {}

/** Use only the server-established profile identity; roles are resolved from ERP on every request. */
function resolveVehicleLocalProfile(array $identity, string $trustedTenantId, callable $lookup): array
{
    $tenantId = strtolower(trim($trustedTenantId));
    $identityTenant = $identity['tenant'] ?? null;
    $identityObjectId = $identity['oid'] ?? null;
    $identityEmail = $identity['email'] ?? null;
    if (!is_string($identityTenant) || !is_string($identityObjectId) || !is_string($identityEmail)) {
        throw new VehicleLocalIdentityRejected('Local profile identity is invalid.');
    }
    $identityTenantId = strtolower(trim($identityTenant));
    $objectId = strtolower(trim($identityObjectId));
    $email = strtolower(trim($identityEmail));
    $guidPattern = '/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/i';
    if (
        preg_match($guidPattern, $tenantId) !== 1 ||
        preg_match($guidPattern, $identityTenantId) !== 1 ||
        preg_match($guidPattern, $objectId) !== 1 ||
        filter_var($email, FILTER_VALIDATE_EMAIL) === false ||
        !hash_equals($tenantId, $identityTenantId)
    ) {
        throw new VehicleLocalIdentityRejected('Local profile identity is invalid.');
    }

    try {
        $profile = $lookup($email, $objectId);
    } catch (AccountProfileNotFoundException | AccountProfileAmbiguousException | AccountProfileIdentityMismatchException | InvalidArgumentException) {
        throw new VehicleLocalIdentityRejected('Local profile identity is not mapped.');
    }

    if (
        !is_array($profile) ||
        !is_string($profile['role'] ?? null) ||
        trim($profile['role']) === '' ||
        (($profile['fullname'] ?? null) !== null && !is_string($profile['fullname'])) ||
        !is_string($profile['posit'] ?? null)
    ) {
        throw new VehicleLocalIdentityRejected('Local profile identity is not mapped.');
    }

    return $profile;
}

function isVehicleLocalLoopbackAddress(mixed $remoteAddress): bool
{
    return is_string($remoteAddress) && in_array($remoteAddress, ['127.0.0.1', '::1'], true);
}

/** Require a current, eligible ERP principal with the Vehicle Inspection read permission. */
function requireVehicleReadPermission(): array
{
    try {
        $environment = ErpApiConfig::getAppEnvironment();
    } catch (Throwable) {
        vehicleAuthorizationError(503, 'VEHICLE_ACCESS_UNAVAILABLE', 'Vehicle Inspection is unavailable.');
    }

    if ($environment === 'local') {
        if (!ErpApiConfig::isLocalMicrosoftProfileEnabled()) {
            vehicleAuthorizationError(503, 'VEHICLE_ACCESS_UNAVAILABLE', 'Vehicle Inspection is unavailable.');
        }
        if (!isVehicleLocalLoopbackAddress($_SERVER['REMOTE_ADDR'] ?? null)) {
            vehicleAuthorizationError(403, 'LOCAL_ACCESS_ONLY', 'Vehicle Inspection is unavailable.');
        }

        try {
            $identity = LocalMicrosoftProfileSession::identity();
        } catch (Throwable) {
            error_log('[Vehicle Authorization] Local profile session is unavailable.');
            vehicleAuthorizationError(503, 'VEHICLE_ACCESS_UNAVAILABLE', 'Vehicle Inspection is unavailable.');
        }
        if ($identity === null) {
            vehicleAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
        }

        try {
            require_once __DIR__ . '/../config/microsoft_auth.php';
            require_once __DIR__ . '/../config/erp_database.php';
            $microsoftConfig = MicrosoftAuthConfig::fromEnvironment();
            $profile = resolveVehicleLocalProfile(
                $identity,
                $microsoftConfig->tenantId(),
                static fn(string $email, string $objectId): array =>
                    (new AccountProfileLookup(Database::connect('kpattgroup_user')))
                        ->findForTrustedIdentity($email, $objectId)
            );
            $rolePolicy = RoleAuthorizationPolicy::fromArray(
                require __DIR__ . '/../config/authorization.php'
            );
        } catch (VehicleLocalIdentityRejected) {
            vehicleAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
        } catch (AccountProfileLookupException) {
            error_log('[Vehicle Authorization] Local ERP identity lookup failed.');
            vehicleAuthorizationError(503, 'VEHICLE_ACCESS_UNAVAILABLE', 'Vehicle Inspection is unavailable.');
        } catch (Throwable) {
            error_log('[Vehicle Authorization] Local authorization dependencies are unavailable.');
            vehicleAuthorizationError(503, 'VEHICLE_ACCESS_UNAVAILABLE', 'Vehicle Inspection is unavailable.');
        }

        if (!$rolePolicy->allows($profile['role'], Permission::VEHICLE_READ)) {
            vehicleAuthorizationError(403, 'PERMISSION_DENIED', 'Permission denied.');
        }

        return $profile;
    }

    if ($environment !== 'production') {
        vehicleAuthorizationError(503, 'VEHICLE_ACCESS_UNAVAILABLE', 'Vehicle Inspection is unavailable.');
    }

    return requireProtectedErpPermission(
        Permission::VEHICLE_READ,
        'Vehicle Inspection',
        'VEHICLE_ACCESS_UNAVAILABLE',
        'vehicleAuthorizationError'
    );
}

function vehicleAuthorizationError(int $status, string $code, string $message): never
{
    header('Cache-Control: private, no-store');
    if (function_exists('sendResponse')) {
        sendResponse($status, 'error', $message, ['code' => $code]);
    }

    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'status' => 'error',
        'message' => $message,
        'data' => ['code' => $code],
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
