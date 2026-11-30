<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/AuthSession.php';
require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';
require_once __DIR__ . '/../objects/VerifiedMicrosoftIdentity.php';

function profileLogoutAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$_ENV = array_merge($_ENV, [
    'APP_ENV' => 'local',
    'ACCOUNT_PROFILE_LOCAL_M365_ENABLED' => 'true',
    'SESSION_NAME' => 'SAFEOP_ERP_LOGOUT_TEST',
    'AUTH_LOCAL_PROFILE_SESSION_NAME' => 'SAFEOP_PROFILE_LOGOUT_TEST',
    'AUTH_COOKIE_SECURE' => 'false',
]);
$_SERVER['HTTPS'] = 'off';
session_save_path(sys_get_temp_dir());
AuthConfig::startLocalProfileSession();
$nonce = AuthSession::createPreAuthNonce();
profileLogoutAssert(AuthSession::consumePreAuthNonce($nonce), 'Logout fixture challenge was not consumed.');
$identity = new VerifiedMicrosoftIdentity([
    'iss' => 'https://issuer.invalid/tenant/v2.0', 'aud' => 'client', 'tid' => 'tenant',
    'oid' => 'synthetic-oid', 'nonce' => $nonce, 'email' => 'user@example.test',
]);
LocalMicrosoftProfileSession::establish($identity);
$profileSessionId = session_id();
$_SESSION['unrelated_session_state'] = ['value' => 'preserve'];

LocalMicrosoftProfileSession::logout();
profileLogoutAssert(session_id() !== $profileSessionId, 'Logout did not invalidate the old session identifier.');
profileLogoutAssert(LocalMicrosoftProfileSession::identity() === null, 'Profile remained accessible after logout.');
profileLogoutAssert($_SESSION['unrelated_session_state'] === ['value' => 'preserve'], 'Logout removed unrelated session state.');

$rotatedId = session_id();
LocalMicrosoftProfileSession::logout();
profileLogoutAssert(session_id() === $rotatedId, 'Repeated logout unexpectedly changed an unrelated session.');
profileLogoutAssert($_SESSION['unrelated_session_state'] === ['value' => 'preserve'], 'Repeated logout removed unrelated session state.');

unset($_SESSION['unrelated_session_state']);
LocalMicrosoftProfileSession::logout();
profileLogoutAssert(session_status() === PHP_SESSION_NONE, 'Empty profile-only session was not destroyed.');

LocalMicrosoftProfileSession::logout();
profileLogoutAssert(session_status() === PHP_SESSION_NONE, 'Logout was not idempotent when session was missing.');

$source = file_get_contents(__DIR__ . '/../account/logout.php');
profileLogoutAssert(is_string($source), 'Profile logout endpoint source is missing.');
profileLogoutAssert(str_contains($source, "use_local_profile_session.php"), 'Logout endpoint does not select the local profile session namespace.');
profileLogoutAssert(str_contains($source, 'ErpApiConfig::isLocalMicrosoftProfileEnabled()'), 'Logout endpoint is not local-only.');
profileLogoutAssert(str_contains($source, "LocalMicrosoftProfileSession::logout()"), 'Logout endpoint does not invalidate profile session.');
profileLogoutAssert(str_contains($source, "HTTP_ORIGIN"), 'Logout endpoint does not enforce origin.');
profileLogoutAssert(str_contains($source, "application\\/json"), 'Logout endpoint does not require JSON content type for CSRF defense.');

echo "Profile logout tests passed.\n";
