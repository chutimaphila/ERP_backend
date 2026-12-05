<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/AuthSession.php';
require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';
require_once __DIR__ . '/../objects/VerifiedMicrosoftIdentity.php';

function localProfileSessionAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function localProfileIdentity(string $email, string $oid, string $nonce): VerifiedMicrosoftIdentity
{
    return new VerifiedMicrosoftIdentity([
        'iss' => 'https://issuer.invalid/tenant/v2.0', 'aud' => 'client', 'tid' => 'tenant',
        'oid' => $oid, 'nonce' => $nonce, 'email' => $email,
    ]);
}

$originalEnvironment = $_ENV;
$originalServer = $_SERVER;
$_ENV = array_merge($_ENV, [
    'APP_ENV' => 'local',
    'ACCOUNT_PROFILE_LOCAL_M365_ENABLED' => 'true',
    'SESSION_NAME' => 'SAFEOP_ERP_TEST',
    'AUTH_LOCAL_PROFILE_SESSION_NAME' => 'SAFEOP_PROFILE_TEST',
    'AUTH_COOKIE_SECURE' => 'false',
    'AUTH_SESSION_IDLE_TIMEOUT' => '0',
    'AUTH_SESSION_ABSOLUTE_TIMEOUT' => '604800',
    'AUTH_PREAUTH_TIMEOUT' => '300',
]);
$_SERVER['HTTPS'] = 'off';
session_save_path(sys_get_temp_dir());

try {
    // Preserve an existing ERP namespace marker without creating ERP auth state or a token.
    AuthConfig::startSession();
    $erpSessionId = session_id();
    $_SESSION['namespace_marker'] = 'erp-session-preserved';
    session_write_close();
    session_id('');

    AuthConfig::startLocalProfileSession();
    localProfileSessionAssert((int) ini_get('session.gc_maxlifetime') === 604800, 'Local profile PHP GC lifetime mismatch.');
    localProfileSessionAssert(session_name() === 'SAFEOP_PROFILE_TEST', 'Local profile did not use its isolated cookie name.');
    localProfileSessionAssert(LocalMicrosoftProfileSession::identity() === null, 'Missing profile session was accepted.');

    $now = time();
    $expiredNonce = AuthSession::createPreAuthNonce($now - AuthConfig::preAuthTimeout());
    localProfileSessionAssert(!AuthSession::consumePreAuthNonce($expiredNonce, $now), 'Expired challenge nonce was accepted.');

    $preAuthNonce = AuthSession::createPreAuthNonce();
    localProfileSessionAssert(!AuthSession::consumePreAuthNonce('wrong-nonce'), 'Mismatched nonce was accepted.');
    localProfileSessionAssert(AuthSession::consumePreAuthNonce($preAuthNonce), 'Fresh challenge nonce was not consumed.');
    localProfileSessionAssert(!AuthSession::consumePreAuthNonce($preAuthNonce), 'Challenge nonce was reusable.');

    $identity = localProfileIdentity('user@example.test', 'synthetic-oid', $preAuthNonce);
    LocalMicrosoftProfileSession::establish($identity);
    $profileCsrf = LocalMicrosoftProfileSession::csrfToken();
    localProfileSessionAssert(is_string($profileCsrf) && preg_match('/\A[a-f0-9]{64}\z/', $profileCsrf) === 1, 'Local profile CSRF token was not generated.');
    localProfileSessionAssert(LocalMicrosoftProfileSession::verifyCsrfToken($profileCsrf), 'Local profile CSRF token did not validate.');
    localProfileSessionAssert(!LocalMicrosoftProfileSession::verifyCsrfToken('invalid-token'), 'Invalid Local profile CSRF token was accepted.');
    $profileSessionId = session_id();
    localProfileSessionAssert($profileSessionId !== $erpSessionId, 'Profile session reused the ERP session identifier.');
    localProfileSessionAssert(LocalMicrosoftProfileSession::identity() === [
        'email' => 'user@example.test', 'oid' => 'synthetic-oid', 'tenant' => 'tenant',
    ], 'Profile session identity does not match verified claims.');
    localProfileSessionAssert(LocalMicrosoftProfileSession::identity(time() + 2 * 86400) !== null, 'Idle-disabled profile session expired from inactivity before its absolute timeout.');
    $_SESSION['local_microsoft_profile']['last_activity_at'] = $now;
    $_SESSION['local_microsoft_profile']['idle_expires_at'] = $_SESSION['local_microsoft_profile']['absolute_expires_at'];
    localProfileSessionAssert(!isset($_SESSION['auth']['erp_access_token']), 'Profile session fabricated or stored an ERP token.');
    localProfileSessionAssert(AuthSession::authenticatedUser() === null, 'Profile-only session authorized an ERP-protected API.');

    // Simulate refresh/new request by reopening only the profile cookie namespace.
    session_write_close();
    session_id($profileSessionId);
    AuthConfig::startLocalProfileSession();
    localProfileSessionAssert(LocalMicrosoftProfileSession::identity()['oid'] === 'synthetic-oid', 'Valid profile did not restore after refresh.');

    // A structurally invalid profile is rejected and can recover through a fresh nonce.
    $_SESSION['local_microsoft_profile'] = ['state' => 'authenticated', 'email' => 'invalid'];
    localProfileSessionAssert(LocalMicrosoftProfileSession::identity() === null, 'Invalid profile state was accepted.');
    localProfileSessionAssert(!array_key_exists('local_microsoft_profile', $_SESSION), 'Invalid profile state was retained.');

    // A valid local user context must not bypass the ERP-session conflict guard.
    try {
        LocalMicrosoftProfileSession::assertNoErpAuthenticatedUser(['id' => 'synthetic-id', 'role' => 'SyntheticRole']);
        throw new RuntimeException('Existing ERP-authenticated context was accepted.');
    } catch (LogicException $exception) {
        localProfileSessionAssert(
            $exception->getMessage() === 'An ERP-authenticated session already exists.',
            'ERP conflict guard returned an unexpected error.'
        );
    }
    LocalMicrosoftProfileSession::assertNoErpAuthenticatedUser(null);

    $coreSource = file_get_contents(__DIR__ . '/../config/core.php');
    $challengeSource = file_get_contents(__DIR__ . '/../auth/challenge.php');
    localProfileSessionAssert(
        is_string($coreSource) && str_contains($coreSource, 'SAFEOP_LOCAL_PROFILE_SESSION_CONTEXT'),
        'Core bootstrap does not honor the selected local profile namespace.'
    );
    localProfileSessionAssert(
        is_string($challengeSource) && str_contains($challengeSource, 'use_local_profile_session.php'),
        'Authentication challenge does not select the local profile namespace.'
    );

    // Expired profile state is rejected; a new challenge and verified identity recover it.
    $expiredNonce = AuthSession::createPreAuthNonce();
    localProfileSessionAssert(AuthSession::consumePreAuthNonce($expiredNonce), 'Recovery challenge nonce was not consumed.');
    LocalMicrosoftProfileSession::establish(localProfileIdentity('recovered@example.test', 'recovered-oid', $expiredNonce));
    localProfileSessionAssert(LocalMicrosoftProfileSession::identity()['email'] === 'recovered@example.test', 'Profile did not recover after stale state.');
    localProfileSessionAssert(LocalMicrosoftProfileSession::identity(time() + AuthConfig::sessionAbsoluteTimeout() + 1) === null, 'Expired profile session remained authenticated.');

    $expiryRecoveryNonce = AuthSession::createPreAuthNonce();
    localProfileSessionAssert(AuthSession::consumePreAuthNonce($expiryRecoveryNonce), 'Expired-session recovery challenge was not consumed.');
    LocalMicrosoftProfileSession::establish(localProfileIdentity('expiry-recovered@example.test', 'expiry-recovered-oid', $expiryRecoveryNonce));
    localProfileSessionAssert(LocalMicrosoftProfileSession::identity()['email'] === 'expiry-recovered@example.test', 'Expired profile session did not recover through a fresh challenge.');

    $profileSource = file_get_contents(__DIR__ . '/../objects/LocalMicrosoftProfileSession.php');
    localProfileSessionAssert(is_string($profileSource), 'Profile session source is missing.');
    localProfileSessionAssert(str_contains($profileSource, 'AuthSession::authenticatedUser($now)'), 'ERP session conflict check was removed.');

    // Logout destroys only the profile namespace. A subsequent challenge/login works again.
    LocalMicrosoftProfileSession::logout();
    localProfileSessionAssert(session_status() === PHP_SESSION_NONE, 'Profile logout did not destroy the isolated profile session.');
    AuthConfig::startLocalProfileSession();
    $loginNonce = AuthSession::createPreAuthNonce();
    localProfileSessionAssert(AuthSession::consumePreAuthNonce($loginNonce), 'Post-logout login challenge was not consumed.');
    LocalMicrosoftProfileSession::establish(localProfileIdentity('after-logout@example.test', 'after-logout-oid', $loginNonce));
    localProfileSessionAssert(LocalMicrosoftProfileSession::identity()['email'] === 'after-logout@example.test', 'Login after logout did not restore profile.');

    // Reopen the ERP namespace and confirm the local profile flow left it untouched.
    session_write_close();
    session_id($erpSessionId);
    AuthConfig::startSession();
    localProfileSessionAssert($_SESSION['namespace_marker'] === 'erp-session-preserved', 'Local profile flow changed the separate ERP session.');
    $_SESSION = [];
    session_destroy();
    session_id('');

    // Clean the local profile fixture without calling AuthSession::destroy on the ERP namespace.
    AuthConfig::startLocalProfileSession();
    LocalMicrosoftProfileSession::logout();
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $_ENV = $originalEnvironment;
    $_SERVER = $originalServer;
}

echo "Local Microsoft profile session tests passed.\n";
