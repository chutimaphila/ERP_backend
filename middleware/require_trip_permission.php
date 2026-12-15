<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

/**
 * Require the current server-verified ERP principal to hold a trip permission (trip.read / trip.unlock / trip.confirm / trip.cut).
 * Same rules as Vehicle Information: Production standalone session only, the role comes from the server, never the client.
 */
function requireTripPermission(string $permission): array
{
    header('Cache-Control: private, no-store');
    try {
        if (ErpApiConfig::getAppEnvironment() !== 'production') {
            tripAuthorizationError(503, 'TRIP_ACCESS_UNAVAILABLE', 'Trip management is unavailable.');
        }
        require_once __DIR__ . '/../config/standalone_auth.php';
        StandaloneAuthConfig::assertAvailable();
        require_once __DIR__ . '/../objects/AuthSession.php';
        if (AuthSession::authenticationType() !== 'standalone') {
            tripAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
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
        tripAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
    } catch (StandaloneIdentityRejected | StandaloneAccountIneligible $exception) {
        tripAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
    } catch (Throwable $exception) {
        error_log('[Trip Authorization] Authorization dependencies are unavailable.');
        tripAuthorizationError(503, 'TRIP_ACCESS_UNAVAILABLE', 'Trip management is unavailable.');
    }

    if (!$policy->allows($principal->role(), $permission)) {
        tripAuthorizationError(403, 'PERMISSION_DENIED', 'Permission denied.');
    }
    return $principal->sessionUser();
}

/** The KPN DRIVER connection is switched on and configured, else 503 (checked after authorization). */
function requireKpnDriverService(): KpnDriverClient
{
    require_once __DIR__ . '/../config/kpn_driver.php';
    require_once __DIR__ . '/../objects/KpnDriverClient.php';
    try {
        if (!KpnDriverConfig::isEnabled()) {
            tripAuthorizationError(503, 'TRIP_SERVICE_UNAVAILABLE', 'Trip management is unavailable.');
        }
        return KpnDriverClient::fromConfig();
    } catch (Throwable $exception) {
        error_log('[Trip Management] KPN DRIVER configuration is invalid.');
        tripAuthorizationError(503, 'TRIP_SERVICE_UNAVAILABLE', 'Trip management is unavailable.');
    }
}

function tripAuthorizationError(int $status, string $code, string $message): void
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
