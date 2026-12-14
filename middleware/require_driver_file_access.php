<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';
require_once __DIR__ . '/../objects/DriverFileLocalIdentityPolicy.php';
require_once __DIR__ . '/../objects/DriverFileAccessPolicy.php';
require_once __DIR__ . '/require_driver_read_permission.php';

/** Authorize local file reads through the isolated profile session, otherwise retain ERP policy. */
function requireDriverFileAccess(string $fileKind): void
{
    try {
        $environment = ErpApiConfig::getAppEnvironment();
    } catch (Throwable $compatException) {
        DriverFileHttpError::send(503, 'FILE_ACCESS_UNAVAILABLE', 'Driver file access is unavailable.');
    }

    require_once __DIR__ . '/../config/standalone_auth.php';
    if ($environment === 'local' && StandaloneAuthConfig::isEnabled()) {
        requireDriverPermission(DriverFileAccessPolicy::requiredPermission($fileKind), true);
        return;
    }

    if ($environment !== 'local') {
        requireDriverPermission(DriverFileAccessPolicy::requiredPermission($fileKind));
        return;
    }

    if (!DriverFileLocalIdentityPolicy::localProfileFlowEnabled()) {
        DriverFileHttpError::send(503, 'FILE_ACCESS_UNAVAILABLE', 'Driver file access is unavailable.');
    }

    try {
        $identity = LocalMicrosoftProfileSession::identity();
    } catch (Throwable $compatException) {
        DriverFileHttpError::send(503, 'FILE_ACCESS_UNAVAILABLE', 'Driver file access is unavailable.');
    }

    if ($identity === null) {
        DriverFileHttpError::send(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
    }

    if (!DriverFileLocalIdentityPolicy::isConfigured()) {
        DriverFileHttpError::send(503, 'FILE_ACCESS_UNAVAILABLE', 'Driver file access is unavailable.');
    }

    if (!DriverFileLocalIdentityPolicy::allows($identity)) {
        DriverFileHttpError::send(403, 'PERMISSION_DENIED', 'Permission denied.');
    }
}
