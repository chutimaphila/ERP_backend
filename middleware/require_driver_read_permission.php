<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

/** Resolve and authorize one current ERP principal for a trusted backend permission. */
function requireProtectedErpPermission(
    string $permission,
    string $resourceName,
    string $unavailableCode,
    callable $sendAuthorizationError,
    bool $allowLocalDriverBypass = false
): array
{
    header('Cache-Control: private, no-store');
    $logResourceName = $resourceName === 'Driver Information' ? 'Driver' : 'Vehicle';

    try {
        $environment = ErpApiConfig::getAppEnvironment();
    } catch (Throwable) {
        $sendAuthorizationError(503, $unavailableCode, $resourceName . ' is unavailable.');
    }

    if ($environment === 'local') {
        if ($allowLocalDriverBypass) {
            // Preserve the existing Driver Information loopback development workflow.
            // This bypass does not create or claim an authenticated ERP identity.
            if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
                $sendAuthorizationError(403, 'LOCAL_ACCESS_ONLY', $resourceName . ' is unavailable.');
            }
            return [];
        }

        $sendAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
    }

    if ($environment !== 'production') {
        $sendAuthorizationError(503, $unavailableCode, $resourceName . ' is unavailable.');
    }

    try {
        require_once __DIR__ . '/../config/standalone_auth.php';
        StandaloneAuthConfig::assertAvailable();
        require_once __DIR__ . '/../objects/AuthSession.php';
        if (AuthSession::authenticationType() !== 'standalone') {
            $sendAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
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
    } catch (StandaloneAuthenticationRequired) {
        $sendAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
    } catch (StandaloneIdentityRejected | StandaloneAccountIneligible) {
        $sendAuthorizationError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
    } catch (AccountProfileLookupException) {
        error_log('[' . $logResourceName . ' Authorization] ERP identity refresh failed.');
        $sendAuthorizationError(503, $unavailableCode, $resourceName . ' is unavailable.');
    } catch (Throwable) {
        error_log('[' . $logResourceName . ' Authorization] Authorization dependencies are unavailable.');
        $sendAuthorizationError(503, $unavailableCode, $resourceName . ' is unavailable.');
    }

    try {
        $rolePolicy = RoleAuthorizationPolicy::fromArray(
            require __DIR__ . '/../config/authorization.php'
        );
    } catch (Throwable) {
        error_log('[' . $logResourceName . ' Authorization] Policy configuration is invalid.');
        $sendAuthorizationError(503, $unavailableCode, $resourceName . ' is unavailable.');
    }

    if (!$rolePolicy->allows($principal->role(), $permission)) {
        $sendAuthorizationError(403, 'PERMISSION_DENIED', 'Permission denied.');
    }

    return $principal->sessionUser();
}

/** Require the existing Driver Information permission and development policy. */
function requireDriverReadPermission(): array
{
    return requireProtectedErpPermission(
        Permission::DRIVER_READ,
        'Driver Information',
        'DRIVER_ACCESS_UNAVAILABLE',
        'driverAuthorizationError',
        true
    );
}

function driverAuthorizationError(int $status, string $code, string $message): never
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
