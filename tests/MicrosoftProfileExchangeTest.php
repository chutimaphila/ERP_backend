<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../objects/MicrosoftProfileExchange.php';

function profileExchangeAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function profileExchangeIdentity(?string $email = 'display@example.test'): VerifiedMicrosoftIdentity
{
    $claims = [
        'iss' => 'https://issuer.invalid/tenant/v2.0', 'aud' => 'client',
        'tid' => 'tenant', 'oid' => 'synthetic-oid', 'nonce' => 'synthetic-nonce',
        'preferred_username' => 'different-username@example.test',
    ];
    if ($email !== null) $claims['email'] = $email;
    return new VerifiedMicrosoftIdentity($claims);
}

$calls = [];
$exchange = new MicrosoftProfileExchange(
    static function (string $token) use (&$calls): VerifiedMicrosoftIdentity {
        $calls[] = 'validate:' . $token;
        return profileExchangeIdentity();
    },
    static function (string $nonce) use (&$calls): bool {
        $calls[] = 'consume:' . $nonce;
        return true;
    },
    static function (VerifiedMicrosoftIdentity $identity) use (&$calls): array {
        $calls[] = 'lookup:' . $identity->email();
        return ['fullname' => 'Example User', 'role' => 'Managing Director', 'posit' => 'General Manager'];
    },
    static function (VerifiedMicrosoftIdentity $identity) use (&$calls): void {
        $calls[] = 'session:' . $identity->objectId();
    }
);
$response = $exchange->exchange('synthetic-id-token');
profileExchangeAssert($response === ['fullname' => 'Example User', 'role' => 'Managing Director', 'posit' => 'General Manager'], 'Exchange changed actual profile values or exposed extra fields.');
profileExchangeAssert($calls === ['validate:synthetic-id-token', 'consume:synthetic-nonce', 'lookup:display@example.test', 'session:synthetic-oid'], 'Exchange order did not validate and consume nonce before database lookup/session creation.');

$dbCalls = 0;
$invalid = new MicrosoftProfileExchange(
    static function () { throw new RuntimeException('bad token'); },
    static function () { throw new RuntimeException('nonce must not be checked'); },
    static function () use (&$dbCalls): array { $dbCalls++; return []; },
    static function (): void {}
);
try {
    $invalid->exchange('invalid-token');
    throw new RuntimeException('Invalid token was accepted.');
} catch (MicrosoftProfileAuthenticationException $exception) {
    profileExchangeAssert($dbCalls === 0, 'Invalid authentication reached profile lookup.');
}

$replayed = new MicrosoftProfileExchange(
    static fn(): VerifiedMicrosoftIdentity => profileExchangeIdentity(),
    static fn(): bool => false,
    static function () use (&$dbCalls): array { $dbCalls++; return []; },
    static function (): void {}
);
try {
    $replayed->exchange('replayed-token');
    throw new RuntimeException('Replayed nonce was accepted.');
} catch (MicrosoftProfileAuthenticationException $exception) {
    profileExchangeAssert($dbCalls === 0, 'Nonce replay reached profile lookup.');
}

$emailMissing = new MicrosoftProfileExchange(
    static fn(): VerifiedMicrosoftIdentity => profileExchangeIdentity(null),
    static fn(string $nonce): bool => true,
    static function () use (&$dbCalls): array { $dbCalls++; return []; },
    static function () { return null; }
);
try {
    $emailMissing->exchange('no-email-token');
    throw new RuntimeException('Identity without email claim was accepted.');
} catch (AccountProfileMissingEmailException $exception) {
    profileExchangeAssert($dbCalls === 0, 'Missing email claim reached database lookup.');
}

$source = file_get_contents(__DIR__ . '/../auth/microsoft-profile-exchange.php');
profileExchangeAssert(is_string($source), 'Exchange endpoint source is missing.');
profileExchangeAssert(str_contains($source, 'AuthSession::consumePreAuthNonce($nonce)'), 'Endpoint does not consume the challenge nonce.');
profileExchangeAssert(str_contains($source, 'ErpApiConfig::isLocalMicrosoftProfileEnabled()'), 'Endpoint is not explicitly local-mode gated.');
profileExchangeAssert(str_contains($source, 'use_local_profile_session.php'), 'Endpoint does not select the isolated local profile session.');
profileExchangeAssert(!str_contains($source, "HTTP_AUTHORIZATION"), 'Endpoint accepts reusable bearer authorization.');

echo "Microsoft profile exchange tests passed.\n";
