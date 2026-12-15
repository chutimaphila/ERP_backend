<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../objects/LocalRequestPolicy.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

/** Require the current server-verified ERP principal to hold vehicle.read. */
function requireVehicleReadPermission(bool $requirePrincipal = false): array
{
    header('Cache-Control: private, no-store');
    $stage = 'environment';

    try {
        $environment = ErpApiConfig::getAppEnvironment();
        if ($environment === 'local') {
            $stage = 'local_request_policy';
            if (!LocalRequestPolicy::allowsLoopbackRequest()) {
                vehicleAuthorizationError(403, 'LOCAL_ACCESS_ONLY', 'Vehicle Information is unavailable.');
            }

            // Match Driver Information's loopback-only Local development access for read APIs.
            // Keep all non-GET operations behind the real standalone principal and permissions.
            if (!$requirePrincipal && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
                return [Permission::VEHICLE_READ];
            }

            if ($requirePrincipal && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
                && !empty($GLOBALS['SAFEOP_LOCAL_PROFILE_SESSION_CONTEXT'])
                && ErpApiConfig::isLocalMicrosoftProfileEnabled()) {
                require_once __DIR__ . '/../config/microsoft_auth.php';
                require_once __DIR__ . '/require_driver_read_permission.php';
                return requireLocalDriverProfilePermission(Permission::VEHICLE_READ);
            }
            require_once __DIR__ . '/../objects/AuthSession.php';
            $stage = 'session_validation';
            if (AuthSession::authenticationType() !== 'standalone') {
                vehicleAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
            }

            $stage = 'local_auth_configuration';
            require_once __DIR__ . '/../config/standalone_auth.php';
            StandaloneAuthConfig::assertLocalAvailable();
        } elseif ($environment === 'production') {
            $stage = 'production_auth_configuration';
            require_once __DIR__ . '/../config/standalone_auth.php';
            StandaloneAuthConfig::assertAvailable();

            require_once __DIR__ . '/../objects/AuthSession.php';
            $stage = 'session_validation';
            if (AuthSession::authenticationType() !== 'standalone') {
                vehicleAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
            }
        } else {
            error_log('[Vehicle Authorization] Failure stage=environment; category=unsupported_environment.');
            vehicleAuthorizationError(503, 'VEHICLE_ACCESS_UNAVAILABLE', 'Vehicle Information is unavailable.');
        }

        require_once __DIR__ . '/../config/microsoft_auth.php';
        require_once __DIR__ . '/../config/erp_database.php';
        require_once __DIR__ . '/../objects/AccountProfileLookup.php';
        require_once __DIR__ . '/../objects/StandalonePrincipalResolver.php';

        $stage = 'microsoft_configuration';
        $microsoftConfig = MicrosoftAuthConfig::fromEnvironment();
        $stage = 'principal_database_connection';
        $lookup = new AccountProfileLookup(Database::connect('kpattgroup_user'));
        $stage = 'principal_resolution';
        $principal = StandalonePrincipalResolver::forCurrentSession(
            $lookup,
            $microsoftConfig->tenantId(),
            StandaloneAuthConfig::createEligibilityPolicy()
        )->resolve();

        $stage = 'authorization_policy';
        $policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
    } catch (StandaloneAuthenticationRequired $exception) {
        vehicleAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
    } catch (StandaloneIdentityRejected | StandaloneAccountIneligible $exception) {
        vehicleAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
    } catch (Throwable $exception) {
        $category = 'dependency_failure';
        if ($exception instanceof AccountProfileLookupException) {
            $category = 'principal_lookup_failed';
        } elseif ($exception instanceof PDOException) {
            $category = 'database_operation_failed';
        } elseif ($exception instanceof InvalidArgumentException) {
            $category = 'configuration_or_identity_invalid';
        } elseif ($exception instanceof LogicException) {
            $category = 'authentication_configuration_unavailable';
        }
        error_log('[Vehicle Authorization] Failure stage=' . $stage . '; category=' . $category . '.');
        vehicleAuthorizationError(503, 'VEHICLE_ACCESS_UNAVAILABLE', 'Vehicle Information is unavailable.');
    }

    if (!$policy->allows($principal->role(), Permission::VEHICLE_READ)) {
        vehicleAuthorizationError(403, 'PERMISSION_DENIED', 'Permission denied.');
    }
    return $principal->sessionUser();
}

function vehicleAuthorizationError(int $status, string $code, string $message): void
{
    header('Cache-Control: private, no-store');
    if (function_exists('sendResponse')) {
        sendResponse($status, 'error', $message, ['code' => $code]);
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['status' => 'error', 'message' => $message, 'data' => ['code' => $code]], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
