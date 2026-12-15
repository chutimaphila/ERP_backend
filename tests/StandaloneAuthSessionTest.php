<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/AuthSession.php';
require_once __DIR__ . '/../objects/ErpUserPrincipal.php';
require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';

function standaloneSessionAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$originalEnvironment = $_ENV;
$originalServer = $_SERVER;
$_ENV = array_merge($_ENV, [
    'APP_ENV' => 'local',
    'ACCOUNT_PROFILE_LOCAL_M365_ENABLED' => 'true',
    'SESSION_NAME' => 'ERP_STANDALONE_TEST',
    'AUTH_LOCAL_PROFILE_SESSION_NAME' => 'ERP_PROFILE_TEST',
    'AUTH_COOKIE_SECURE' => 'false',
    'AUTH_SESSION_IDLE_TIMEOUT' => '0',
    'AUTH_SESSION_ABSOLUTE_TIMEOUT' => '604800',
    'AUTH_PREAUTH_TIMEOUT' => '300',
]);
$_SERVER['HTTPS'] = 'off';
session_save_path(sys_get_temp_dir());

try {
    AuthConfig::startSession();
    standaloneSessionAssert((int) ini_get('session.gc_maxlifetime') === 604800, 'PHP GC lifetime did not match the local absolute session lifetime.');
    $preAuthSessionId = session_id();
    $nonce = AuthSession::createPreAuthNonce();
    standaloneSessionAssert(AuthSession::consumePreAuthNonce($nonce), 'Fresh standalone challenge was not consumed.');

    $principal = new ErpUserPrincipal(
        '42',
        'Operation',
        '11111111-2222-4333-8444-555555555555',
        'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
        'Synthetic ERP User',
        'Staff',
        'verified@example.test'
    );
    $csrfToken = AuthSession::createStandaloneAuthenticatedSession($principal);
    $authenticatedSessionId = session_id();

    standaloneSessionAssert($authenticatedSessionId !== $preAuthSessionId, 'Standalone session ID was not rotated.');
    standaloneSessionAssert($_SESSION['auth']['auth_type'] === 'standalone', 'Standalone session type was not recorded.');
    standaloneSessionAssert(!array_key_exists('erp_access_token', $_SESSION['auth']), 'Standalone session contains an upstream ERP token.');
    standaloneSessionAssert(
        AuthSession::authenticatedApplicationUser() === [
            'id' => '42', 'role' => 'Operation', 'displayName' => 'Synthetic ERP User', 'posit' => 'Staff',
        ],
        'A mapped user without Driver Information role did not get an application session.'
    );
    standaloneSessionAssert(AuthSession::authenticatedUser() === null, 'Legacy ERP-token guard accepted a standalone session.');
    standaloneSessionAssert(session_status() === PHP_SESSION_ACTIVE, 'Legacy ERP-token guard destroyed the standalone session.');
    standaloneSessionAssert(AuthSession::erpAccessToken() === null, 'Standalone session exposed an ERP access token.');
    standaloneSessionAssert(AuthSession::csrfToken() === $csrfToken, 'Standalone CSRF token was not retained.');
    standaloneSessionAssert(AuthSession::standaloneIdentity()['email'] === 'verified@example.test', 'Verified email was not retained in the Production server-side identity.');
    standaloneSessionAssert(AuthSession::verifyCsrfToken($csrfToken), 'Standalone CSRF token did not validate.');
    standaloneSessionAssert(!AuthSession::verifyCsrfToken('wrong-synthetic-csrf-token'), 'Invalid standalone CSRF token was accepted.');

    session_write_close();
    session_id($authenticatedSessionId);
    AuthConfig::startSession();
    standaloneSessionAssert(
        AuthSession::authenticatedApplicationUser(time() + 2 * 86400) !== null,
        'Idle-disabled standalone session expired from inactivity before its absolute timeout.'
    );

    AuthConfig::startSession();
    $nonce = AuthSession::createPreAuthNonce();
    standaloneSessionAssert(AuthSession::consumePreAuthNonce($nonce), 'Absolute-expiry fixture challenge was not consumed.');
    AuthSession::createStandaloneAuthenticatedSession($principal);
    $absoluteExpirySessionId = session_id();
    session_write_close();
    session_id($absoluteExpirySessionId);
    AuthConfig::startSession();
    standaloneSessionAssert(
        AuthSession::authenticatedApplicationUser(time() + AuthConfig::sessionAbsoluteTimeout() + 1) === null,
        'Absolute-expired standalone session remained authenticated.'
    );

    AuthConfig::startSession();
    $_SESSION['auth'] = [
        'auth_type' => 'standalone',
        'state' => 'authenticated',
        'authenticated_at' => time(),
        'last_activity_at' => time(),
        'idle_expires_at' => time() + 300,
        'absolute_expires_at' => time() + 600,
        'identity' => ['provider' => 'microsoft', 'tenant_id' => 'bad', 'object_id' => 'bad'],
        'user' => ['id' => '42'],
        'csrf_token' => str_repeat('a', 64),
    ];
    standaloneSessionAssert(AuthSession::authenticatedApplicationUser() === null, 'Malformed standalone session was accepted.');
    standaloneSessionAssert(!isset($_SESSION['auth']), 'Malformed standalone session was retained.');

    $nonce = AuthSession::createPreAuthNonce();
    standaloneSessionAssert(AuthSession::consumePreAuthNonce($nonce), 'Profile refresh fixture challenge was not consumed.');
    AuthSession::createStandaloneAuthenticatedSession($principal);
    $updatedPrincipal = new ErpUserPrincipal(
        '42', 'Managing Director', '11111111-2222-4333-8444-555555555555',
        'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'Updated Synthetic User', 'Director', 'verified@example.test'
    );
    standaloneSessionAssert(AuthSession::refreshStandalonePrincipal($updatedPrincipal), 'Current mapped profile could not refresh the session.');
    standaloneSessionAssert(
        AuthSession::authenticatedApplicationUser()['role'] === 'Managing Director',
        'Updated ERP role was not reflected on session restoration.'
    );
    $mismatchedPrincipal = new ErpUserPrincipal(
        '99', 'Admin', '11111111-2222-4333-8444-555555555555',
        'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'Different User', 'Staff'
    );
    standaloneSessionAssert(!AuthSession::refreshStandalonePrincipal($mismatchedPrincipal), 'Changed ERP user mapping was accepted into an existing session.');
    $logoutSessionId = session_id();
    AuthSession::destroy();
    standaloneSessionAssert(session_status() === PHP_SESSION_NONE, 'Standalone logout did not destroy the PHP session.');
    session_id($logoutSessionId);
    AuthConfig::startSession();
    standaloneSessionAssert(AuthSession::authenticatedApplicationUser() === null, 'Destroyed standalone session could be reused.');

    // The legacy ERP-token constructor must continue rejecting missing tokens.
    $nonce = AuthSession::createPreAuthNonce();
    standaloneSessionAssert(AuthSession::consumePreAuthNonce($nonce), 'Legacy compatibility challenge was not consumed.');
    try {
        AuthSession::createAuthenticatedSession('', '42', 'Operation');
        throw new RuntimeException('Legacy session accepted a missing ERP access token.');
    } catch (InvalidArgumentException $exception) {
        standaloneSessionAssert(!isset($_SESSION['auth']['erp_access_token']), 'A missing token was replaced with a fabricated value.');
    }

    session_write_close();
    session_id('');
    AuthConfig::startLocalProfileSession();
    try {
        AuthSession::createStandaloneAuthenticatedSession($principal);
        throw new RuntimeException('Local profile session namespace was promoted to a standalone ERP session.');
    } catch (LogicException $exception) {
        standaloneSessionAssert(
            $exception->getMessage() === 'Standalone ERP sessions require the ERP session namespace.',
            'Local profile session was rejected for an unexpected reason.'
        );
    }
    LocalMicrosoftProfileSession::logout();

    session_id('');
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $_ENV = $originalEnvironment;
    $_SERVER = $originalServer;
}

echo "Standalone auth session tests passed.\n";
