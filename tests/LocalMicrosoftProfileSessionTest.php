<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/AuthSession.php';
require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';
require_once __DIR__ . '/../objects/VerifiedMicrosoftIdentity.php';

function localProfileSessionAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

session_save_path(sys_get_temp_dir());
localProfileSessionAssert(LocalMicrosoftProfileSession::identity() === null, 'Missing profile session was accepted.');
$now = time();
$expiredNonce = AuthSession::createPreAuthNonce($now - AuthConfig::preAuthTimeout());
localProfileSessionAssert(!AuthSession::consumePreAuthNonce($expiredNonce, $now), 'Expired challenge nonce was accepted.');
$preAuthNonce = AuthSession::createPreAuthNonce();
$preAuthSessionId = session_id();
localProfileSessionAssert(!AuthSession::consumePreAuthNonce('wrong-nonce'), 'Mismatched nonce was accepted.');
localProfileSessionAssert(AuthSession::consumePreAuthNonce($preAuthNonce), 'Fresh challenge nonce was not consumed.');
localProfileSessionAssert(!AuthSession::consumePreAuthNonce($preAuthNonce), 'Challenge nonce was reusable.');
$identity = new VerifiedMicrosoftIdentity([
    'iss' => 'https://issuer.invalid/tenant/v2.0', 'aud' => 'client', 'tid' => 'tenant',
    'oid' => 'synthetic-oid', 'nonce' => $preAuthNonce, 'email' => 'user@example.test',
]);
LocalMicrosoftProfileSession::establish($identity);
$authenticatedSessionId = session_id();
localProfileSessionAssert($authenticatedSessionId !== $preAuthSessionId, 'Profile exchange did not rotate the session identifier.');
localProfileSessionAssert(LocalMicrosoftProfileSession::identity() === [
    'email' => 'user@example.test', 'oid' => 'synthetic-oid', 'tenant' => 'tenant',
], 'Profile session identity does not match verified claims.');
localProfileSessionAssert(!isset($_SESSION['auth']['erp_access_token']), 'Profile session fabricated or stored an ERP token.');
localProfileSessionAssert(AuthSession::authenticatedUser() === null, 'Profile-only session authorized an ERP-protected API.');

LocalMicrosoftProfileSession::clearForNewSignIn();
localProfileSessionAssert(LocalMicrosoftProfileSession::identity() === null, 'Previous profile remained available during account switching.');
$newNonce = AuthSession::createPreAuthNonce();
localProfileSessionAssert(AuthSession::consumePreAuthNonce($newNonce), 'Account-switch challenge nonce was not consumed.');
$newIdentity = new VerifiedMicrosoftIdentity([
    'iss' => 'https://issuer.invalid/tenant/v2.0', 'aud' => 'client', 'tid' => 'tenant',
    'oid' => 'synthetic-new-oid', 'nonce' => $newNonce, 'email' => 'new-user@example.test',
]);
LocalMicrosoftProfileSession::establish($newIdentity);
localProfileSessionAssert(LocalMicrosoftProfileSession::identity()['email'] === 'new-user@example.test', 'New account profile session was not established.');
localProfileSessionAssert(LocalMicrosoftProfileSession::identity(time() + AuthConfig::sessionAbsoluteTimeout() + 1) === null, 'Expired profile session remained authenticated.');
AuthSession::destroy();

echo "Local Microsoft profile session tests passed.\n";
