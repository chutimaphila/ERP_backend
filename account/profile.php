<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../config/standalone_auth.php';
$localStandaloneAuth = ErpApiConfig::getAppEnvironment() === 'local' && StandaloneAuthConfig::isEnabled();
if (!$localStandaloneAuth) {
    require_once __DIR__ . '/../config/use_local_profile_session.php';
}
require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../config/microsoft_auth.php';
require_once __DIR__ . '/../config/standalone_auth.php';
require_once __DIR__ . '/../objects/AuthSession.php';
require_once __DIR__ . '/../objects/AccountProfileLookup.php';
require_once __DIR__ . '/../objects/StandalonePrincipalResolver.php';
require_once __DIR__ . '/../objects/AccountDutyStore.php';
require_once __DIR__ . '/../objects/ArrangeStatus.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';
require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

$localProfileMode = ErpApiConfig::isLocalMicrosoftProfileEnabled() && !$localStandaloneAuth;
if (!$localProfileMode) {
    try {
        if ($localStandaloneAuth) {
            require_once __DIR__ . '/../objects/LocalRequestPolicy.php';
            if (!LocalRequestPolicy::allowsLoopbackRequest()) {
                sendResponse(403, 'error', 'Request is not allowed.');
            }
            StandaloneAuthConfig::assertLocalAvailable();
        } else {
            StandaloneAuthConfig::assertAvailable();
        }
    } catch (LogicException $compatException) {
        sendResponse(404, 'error', 'Endpoint not available.');
    } catch (Throwable $compatException) {
        error_log('[Account Profile API] Standalone configuration is unavailable.');
        sendResponse(503, 'error', 'Authentication service is unavailable.');
    }
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    sendResponse(405, 'error', 'Method not allowed.');
}

try {
    if (!$localProfileMode) {
        if (AuthSession::authenticationType() !== 'standalone') {
            sendResponse(401, 'error', 'Authentication required.');
        }
        $microsoftConfig = MicrosoftAuthConfig::fromEnvironment();
        $resolver = StandalonePrincipalResolver::forCurrentSession(
            new AccountProfileLookup(Database::connect('kpattgroup_user')),
            $microsoftConfig->tenantId(),
            StandaloneAuthConfig::createEligibilityPolicy()
        );
        $principal = $resolver->resolve();
        $rolePolicy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
        sendResponse(200, 'success', 'Account profile retrieved successfully.', [
            'id' => $principal->userId(),
            'fullname' => $principal->displayName(),
            'role' => $principal->role(),
            'posit' => $principal->posit(),
            'csrfToken' => AuthSession::csrfToken(),
            'permissions' => ArrangeStatus::withHeadPermission(AccountDutyStore::withDutyPermissions(
                $rolePolicy->permissionsFor($principal->role(), $principal->posit()),
                $principal->role(),
                static function () use ($principal): int { return (int) $principal->userId(); }
            ), $principal->role(), $principal->posit(), static function (): PDO { return Database::connect('kpattgroup_user'); }),
        ]);
    }
    $identity = LocalMicrosoftProfileSession::identity();
    if ($identity === null) {
        sendResponse(401, 'error', 'Authentication required.');
    }
    $tenant = MicrosoftAuthConfig::fromEnvironment()->tenantId();
    if (!hash_equals($tenant, $identity['tenant'])) {
        sendResponse(401, 'error', 'Authentication required.');
    }
    $profile = (new AccountProfileLookup(Database::connect('kpattgroup_user')))
        ->findForTrustedIdentity($identity['email'], $identity['oid']);
    $profile['csrfToken'] = LocalMicrosoftProfileSession::csrfToken();
    $rolePolicy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
    $profile['permissions'] = $rolePolicy->permissionsFor($profile['role'], $profile['posit'] ?? null);
    $profile['permissions'] = AccountDutyStore::withDutyPermissions($profile['permissions'], $profile['role'], static function () use ($identity): int {
        return AccountDutyStore::userIdByEmail(Database::connect('kpattgroup_user'), $identity['email']);
    });
    $profile['permissions'] = ArrangeStatus::withHeadPermission($profile['permissions'], $profile['role'], $profile['posit'] ?? null, static function (): PDO {
        return Database::connect('kpattgroup_user');
    });
    sendResponse(200, 'success', 'Account profile retrieved successfully.', $profile);
} catch (AccountProfileNotFoundException $compatException) {
    if (!$localProfileMode) {
        AuthSession::destroy();
        sendResponse(401, 'error', 'Authentication required.');
    }
    sendResponse(404, 'error', 'Account profile not found.');
} catch (StandaloneAuthenticationRequired | StandaloneIdentityRejected | StandaloneAccountIneligible $compatException) {
    sendResponse(401, 'error', 'Authentication required.');
} catch (AccountProfileAmbiguousException $compatException) {
    if (!$localProfileMode) {
        AuthSession::destroy();
        sendResponse(401, 'error', 'Authentication required.');
    }
    sendResponse(409, 'error', 'Account profile mapping is ambiguous.');
} catch (AccountProfileIdentityMismatchException $compatException) {
    if (!$localProfileMode) {
        AuthSession::destroy();
        sendResponse(401, 'error', 'Authentication required.');
    }
    sendResponse(403, 'error', 'Account profile identity does not match.');
} catch (AccountProfileLookupException $compatException) {
    sendResponse(500, 'error', 'Unable to retrieve account profile.');
} catch (Throwable $exception) {
    error_log('[Account Profile API] Request failed.');
    sendResponse(500, 'error', 'Unable to retrieve account profile.');
}
