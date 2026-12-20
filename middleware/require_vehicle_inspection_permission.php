<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../objects/LocalRequestPolicy.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

/**
 * Require a server-verified ERP user holding $permission (vehicle_inspection.read / .write).
 * Unlike vehicle.read there is no anonymous Local GET: every call needs a real user, because results
 * record who saved them and Operation users only see their own factories.
 * Production: standalone session. Local: loopback only, local Microsoft profile or standalone session.
 * State-changing requests also need a trusted Origin and the session's CSRF token.
 *
 * @return array{id:int, role:string, name:string, posit:?string}
 */
function requireVehicleInspectionPermission(string $permission): array
{
    header('Cache-Control: private, no-store');
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $localProfile = false;
    try {
        $environment = ErpApiConfig::getAppEnvironment();
        if ($environment === 'local') {
            if (!LocalRequestPolicy::allowsLoopbackRequest()) {
                vehicleInspectionError(403, 'LOCAL_ACCESS_ONLY', 'Vehicle inspection is unavailable.');
            }
            $localProfile = !empty($GLOBALS['SAFEOP_LOCAL_PROFILE_SESSION_CONTEXT'])
                && ErpApiConfig::isLocalMicrosoftProfileEnabled();
        } elseif ($environment !== 'production') {
            vehicleInspectionError(503, 'VEHICLE_INSPECTION_UNAVAILABLE', 'Vehicle inspection is unavailable.');
        }

        require_once __DIR__ . '/../config/microsoft_auth.php';
        require_once __DIR__ . '/../config/erp_database.php';
        require_once __DIR__ . '/../objects/AccountProfileLookup.php';
        $userDb = Database::connect('kpattgroup_user');
        $actor = $localProfile ? vehicleInspectionLocalProfileActor($userDb) : vehicleInspectionStandaloneActor($userDb, $environment);
        $policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
    } catch (StandaloneAuthenticationRequired | StandaloneIdentityRejected | StandaloneAccountIneligible $exception) {
        vehicleInspectionError(401, 'AUTHENTICATION_REQUIRED', 'Authentication required.');
    } catch (AccountProfileNotFoundException | AccountProfileAmbiguousException | AccountProfileIdentityMismatchException $exception) {
        vehicleInspectionError(403, 'PERMISSION_DENIED', 'Permission denied.');
    } catch (Throwable $exception) {
        error_log('[Vehicle Inspection Authorization] Authorization dependencies are unavailable.');
        vehicleInspectionError(503, 'VEHICLE_INSPECTION_UNAVAILABLE', 'Vehicle inspection is unavailable.');
    }

    if (!in_array($permission, $policy->permissionsFor($actor['role'], $actor['posit']), true)) {
        vehicleInspectionError(403, 'PERMISSION_DENIED', 'Permission denied.');
    }

    if ($method !== 'GET') {
        require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
        require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';
        $token = AuthRequestSecurity::submittedCsrfToken();
        $csrfValid = $localProfile ? LocalMicrosoftProfileSession::verifyCsrfToken($token) : AuthSession::verifyCsrfToken($token);
        if (!AuthRequestSecurity::hasTrustedOrigin()) {
            vehicleInspectionError(403, 'ORIGIN_NOT_ALLOWED', 'Origin not allowed.');
        }
        if (!$csrfValid) {
            vehicleInspectionError(403, 'INVALID_CSRF', 'Invalid request security token.');
        }
    }
    return $actor;
}

/** @return array{id:int, role:string, name:string, posit:?string} */
function vehicleInspectionStandaloneActor(PDO $userDb, string $environment): array
{
    require_once __DIR__ . '/../config/standalone_auth.php';
    require_once __DIR__ . '/../objects/AuthSession.php';
    require_once __DIR__ . '/../objects/StandalonePrincipalResolver.php';
    if ($environment === 'production') {
        StandaloneAuthConfig::assertAvailable();
    } else {
        StandaloneAuthConfig::assertLocalAvailable();
    }
    if (AuthSession::authenticationType() !== 'standalone') {
        throw new StandaloneAuthenticationRequired();
    }
    $user = StandalonePrincipalResolver::forCurrentSession(
        new AccountProfileLookup($userDb),
        MicrosoftAuthConfig::fromEnvironment()->tenantId(),
        StandaloneAuthConfig::createEligibilityPolicy()
    )->resolve()->sessionUser();
    return vehicleInspectionActor($user['id'] ?? null, $user['role'] ?? null, $user['displayName'] ?? null, $user['posit'] ?? null);
}

/** @return array{id:int, role:string, name:string, posit:?string} */
function vehicleInspectionLocalProfileActor(PDO $userDb): array
{
    require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';
    require_once __DIR__ . '/../objects/StandalonePrincipalResolver.php'; // StandaloneAuthenticationRequired
    $identity = LocalMicrosoftProfileSession::identity();
    if (!$identity || !hash_equals(MicrosoftAuthConfig::fromEnvironment()->tenantId(), $identity['tenant'])) {
        throw new StandaloneAuthenticationRequired();
    }
    // findForTrustedIdentity checks the email/Object ID pairing but returns no ID, so read the ID by the same email.
    $profile = (new AccountProfileLookup($userDb))->findForTrustedIdentity($identity['email'], $identity['oid']);
    $statement = $userDb->prepare('SELECT ID FROM users WHERE LOWER(TRIM(email)) = :e LIMIT 2');
    $statement->execute([':e' => strtolower(trim((string) $identity['email']))]);
    $ids = $statement->fetchAll(PDO::FETCH_COLUMN);
    if (count($ids) !== 1) {
        throw new AccountProfileAmbiguousException('Account profile mapping is not unique.');
    }
    return vehicleInspectionActor($ids[0], $profile['role'], $profile['fullname'], $profile['posit'] ?? null);
}

/**
 * @param mixed $id
 * @param mixed $role
 * @param mixed $name
 * @param mixed $posit
 * @return array{id:int, role:string, name:string, posit:?string}
 */
function vehicleInspectionActor($id, $role, $name, $posit = null): array
{
    if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id < 1 || !is_string($role) || trim($role) === '') {
        throw new UnexpectedValueException('Invalid ERP principal.');
    }
    $name = is_string($name) ? trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $name)) : '';
    return [
        'id' => (int) $id,
        'role' => trim($role),
        'name' => mb_substr($name === '' ? 'ERP user ' . $id : $name, 0, 300),
        'posit' => is_string($posit) ? $posit : null,
    ];
}

function vehicleInspectionError(int $status, string $code, string $message): void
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
