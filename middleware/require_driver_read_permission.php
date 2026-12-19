<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

/** Require one current, trusted ERP principal with the shared Driver Information permission. */
function requireDriverReadPermission(): array
{
    return requireDriverPermission(Permission::DRIVER_READ);
}

/** Require one permission for the current trusted ERP role and return its effective grants. */
function requireDriverPermission(string $requiredPermission, bool $forFile = false): array
{
    header('Cache-Control: private, no-store');

    try {
        $environment = ErpApiConfig::getAppEnvironment();
    } catch (Throwable $compatException) {
        driverAuthorizationError(503, 'DRIVER_ACCESS_UNAVAILABLE', 'Driver Information is unavailable.');
    }

    require_once __DIR__ . '/../config/standalone_auth.php';
    $localStandalone = $environment === 'local' && StandaloneAuthConfig::isEnabled();
    // Existing local Driver Information development workflow is loopback-only.
    // It does not create or claim an authenticated ERP identity.
    if ($environment === 'local' && !$localStandalone) {
        if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
            driverAuthorizationError(403, 'LOCAL_ACCESS_ONLY', 'Driver Information is unavailable.');
        }
        if (!empty($GLOBALS['SAFEOP_LOCAL_PROFILE_SESSION_CONTEXT']) && ErpApiConfig::isLocalMicrosoftProfileEnabled()) {
            return requireLocalDriverProfilePermission($requiredPermission);
        }
        // Keep loopback read/export development, while denying sensitive access by default.
        $localPermissions = [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::EMPLOYEE_READ];
        if (!in_array($requiredPermission, $localPermissions, true)) {
            driverAuthorizationError(403, 'PERMISSION_DENIED', 'Permission denied.');
        }
        return $localPermissions;
    }

    if ($environment !== 'production' && !$localStandalone) {
        driverAuthorizationError(503, 'DRIVER_ACCESS_UNAVAILABLE', 'Driver Information is unavailable.');
    }

    try {
        if ($localStandalone) {
            require_once __DIR__ . '/../objects/LocalRequestPolicy.php';
            if (!LocalRequestPolicy::allowsLoopbackRequest()) {
                driverAuthorizationError(403, 'LOCAL_ACCESS_ONLY', 'Driver Information is unavailable.');
            }
            StandaloneAuthConfig::assertLocalAvailable();
        } else {
            StandaloneAuthConfig::assertAvailable();
        }
        require_once __DIR__ . '/../objects/AuthSession.php';
        if (AuthSession::authenticationType() !== 'standalone') {
            driverAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
        }

        require_once __DIR__ . '/../config/microsoft_auth.php';
        require_once __DIR__ . '/../config/erp_database.php';
        require_once __DIR__ . '/../objects/AccountProfileLookup.php';
        require_once __DIR__ . '/../objects/StandalonePrincipalResolver.php';

        $microsoftConfig = MicrosoftAuthConfig::fromEnvironment();
        $resolver = StandalonePrincipalResolver::forCurrentSession(
            new AccountProfileLookup(Database::connect('kpattgroup_user')),
            $microsoftConfig->tenantId(),
            StandaloneAuthConfig::createEligibilityPolicy()
        );
        $principal = $resolver->resolve();
        if ($localStandalone && $forFile) {
            require_once __DIR__ . '/../objects/DriverFileLocalIdentityPolicy.php';
            if (!DriverFileLocalIdentityPolicy::isConfigured()) {
                driverAuthorizationError(503, 'FILE_ACCESS_UNAVAILABLE', 'Driver file access is unavailable.');
            }
            if (!DriverFileLocalIdentityPolicy::allows(['tenant' => $principal->tenantId(), 'oid' => $principal->objectId()])) {
                driverAuthorizationError(403, 'PERMISSION_DENIED', 'Permission denied.');
            }
        }
    } catch (StandaloneAuthenticationRequired $compatException) {
        driverAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
    } catch (StandaloneIdentityRejected | StandaloneAccountIneligible $compatException) {
        driverAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
    } catch (AccountProfileLookupException $compatException) {
        error_log('[Driver Authorization] ERP identity refresh failed.');
        driverAuthorizationError(503, 'DRIVER_ACCESS_UNAVAILABLE', 'Driver Information is unavailable.');
    } catch (Throwable $compatException) {
        error_log('[Driver Authorization] Authorization dependencies are unavailable.');
        driverAuthorizationError(503, 'DRIVER_ACCESS_UNAVAILABLE', 'Driver Information is unavailable.');
    }

    try {
        $rolePolicy = RoleAuthorizationPolicy::fromArray(
            require __DIR__ . '/../config/authorization.php'
        );
    } catch (Throwable $compatException) {
        error_log('[Driver Authorization] Policy configuration is invalid.');
        driverAuthorizationError(503, 'DRIVER_ACCESS_UNAVAILABLE', 'Driver Information is unavailable.');
    }

    if (!$rolePolicy->allows($principal->role(), $requiredPermission)) {
        driverAuthorizationError(403, 'PERMISSION_DENIED', 'Permission denied.');
    }

    return $rolePolicy->permissionsForRole($principal->role());
}

function requireLocalDriverProfilePermission(string $permission): array
{
    require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';
    require_once __DIR__ . '/../objects/LocalRequestPolicy.php';
    require_once __DIR__ . '/../objects/AccountProfileLookup.php';
    require_once __DIR__ . '/../config/erp_database.php';
    try {
        if (!LocalRequestPolicy::allowsLoopbackRequest()) {
            driverAuthorizationError(403, 'LOCAL_ACCESS_ONLY', 'Driver Information is unavailable.');
        }
        $identity = LocalMicrosoftProfileSession::identity();
        if (!$identity || !hash_equals(MicrosoftAuthConfig::fromEnvironment()->tenantId(), $identity['tenant'])) {
            driverAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
        }
        $profile = (new AccountProfileLookup(Database::connect('kpattgroup_user')))
            ->findForTrustedIdentity($identity['email'], $identity['oid']);
        $policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
        if (!$policy->allows($profile['role'], $permission)) {
            driverAuthorizationError(403, 'PERMISSION_DENIED', 'Permission denied.');
        }
        return $policy->permissionsForRole($profile['role']);
    } catch (AccountProfileNotFoundException | AccountProfileAmbiguousException | AccountProfileIdentityMismatchException $error) {
        driverAuthorizationError(403, 'PERMISSION_DENIED', 'Permission denied.');
    } catch (Throwable $error) {
        driverAuthorizationError(503, 'DRIVER_ACCESS_UNAVAILABLE', 'Driver Information is unavailable.');
    }
}

function driverAuthorizationError(int $status, string $code, string $message): void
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
