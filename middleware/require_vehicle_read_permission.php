<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

/** Require the current server-verified ERP principal to hold vehicle.read. */
function requireVehicleReadPermission(): array
{
    header('Cache-Control: private, no-store');
    try {
        if (ErpApiConfig::getAppEnvironment() !== 'production') {
            vehicleAuthorizationError(503, 'VEHICLE_ACCESS_UNAVAILABLE', 'Vehicle Information is unavailable.');
        }
        require_once __DIR__ . '/../config/standalone_auth.php';
        StandaloneAuthConfig::assertAvailable();
        require_once __DIR__ . '/../objects/AuthSession.php';
        if (AuthSession::authenticationType() !== 'standalone') {
            vehicleAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
        }
        require_once __DIR__ . '/../config/microsoft_auth.php';
        require_once __DIR__ . '/../config/erp_database.php';
        require_once __DIR__ . '/../objects/AccountProfileLookup.php';
        require_once __DIR__ . '/../objects/StandalonePrincipalResolver.php';
        $principal = StandalonePrincipalResolver::forCurrentSession(
            new AccountProfileLookup(Database::connect('kpattgroup_user')),
            MicrosoftAuthConfig::fromEnvironment()->tenantId(),
            StandaloneAuthConfig::createEligibilityPolicy()
        )->resolve();
        $policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
    } catch (StandaloneAuthenticationRequired $exception) {
        vehicleAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
    } catch (StandaloneIdentityRejected | StandaloneAccountIneligible $exception) {
        vehicleAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
    } catch (Throwable $exception) {
        error_log('[Vehicle Authorization] Authorization dependencies are unavailable.');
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
