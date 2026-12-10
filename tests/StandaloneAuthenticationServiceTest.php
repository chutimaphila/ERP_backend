<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/ErpUserPrincipal.php';
require_once __DIR__ . '/../objects/StandaloneAuthConfig.php';
require_once __DIR__ . '/../objects/StandaloneAuthenticationService.php';

function standaloneServiceAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function standaloneServiceIdentity(string $nonce = 'synthetic-nonce'): VerifiedMicrosoftIdentity
{
    return new VerifiedMicrosoftIdentity([
        'iss' => 'https://issuer.invalid/tenant/v2.0',
        'aud' => 'synthetic-client',
        'tid' => '11111111-2222-4333-8444-555555555555',
        'oid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
        'nonce' => $nonce,
        'preferred_username' => 'synthetic@example.test',
        'name' => 'Synthetic User',
    ]);
}

$principal = new ErpUserPrincipal(
    '73', 'Managing Director', '11111111-2222-4333-8444-555555555555',
    'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'Synthetic ERP User', 'Director'
);
$calls = [];
$service = new StandaloneAuthenticationService(
    static function (string $token) use (&$calls): VerifiedMicrosoftIdentity {
        $calls[] = 'validate';
        if ($token !== 'synthetic-id-token') throw new RuntimeException('invalid token');
        return standaloneServiceIdentity();
    },
    static function (string $nonce) use (&$calls): bool { $calls[] = 'nonce'; return $nonce === 'synthetic-nonce'; },
    static function (VerifiedMicrosoftIdentity $identity) use (&$calls, $principal): ErpUserPrincipal {
        $calls[] = 'lookup';
        standaloneServiceAssert($identity->objectId() === $principal->objectId(), 'Lookup received an unverified identifier.');
        return $principal;
    },
    new MappedUserErpAccountEligibilityPolicy(),
    static function (ErpUserPrincipal $resolved) use (&$calls): string {
        $calls[] = 'session';
        standaloneServiceAssert($resolved->role() === 'Managing Director', 'Non-driver role was filtered during login.');
        return str_repeat('a', 64);
    }
);
$result = $service->authenticate('synthetic-id-token');
standaloneServiceAssert($calls === ['validate', 'nonce', 'lookup', 'session'], 'Authentication orchestration order changed.');
standaloneServiceAssert($result['user']['role'] === 'Managing Director', 'Valid non-driver ERP user could not authenticate.');
standaloneServiceAssert($result['csrfToken'] === str_repeat('a', 64), 'CSRF token missing from authenticated response.');
standaloneServiceAssert(!isset($result['id_token'], $result['erpAccessToken'], $result['sessionId']), 'Authentication response exposed credentials.');
standaloneServiceAssert(
    array_keys($result) === ['user', 'csrfToken'] &&
    array_keys($result['user']) === ['id', 'fullname', 'role', 'posit'],
    'Authentication response included unexpected user or credential fields.'
);

$unknownRolePrincipal = new ErpUserPrincipal(
    '74', 'Unregistered Role', '11111111-2222-4333-8444-555555555555',
    'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'Synthetic ERP User', 'Staff'
);
$unknownRoleSessionCalls = 0;
$unknownRole = new StandaloneAuthenticationService(
    static fn(): VerifiedMicrosoftIdentity => standaloneServiceIdentity(),
    static fn(): bool => true,
    static fn(): ErpUserPrincipal => $unknownRolePrincipal,
    new MappedUserErpAccountEligibilityPolicy(),
    static function () use (&$unknownRoleSessionCalls): string {
        $unknownRoleSessionCalls++;
        return str_repeat('c', 64);
    }
);
try {
    $unknownRole->authenticate('synthetic-id-token');
    throw new RuntimeException('Unknown ERP role was accepted for authentication.');
} catch (StandaloneAuthenticationFailure $exception) {
    standaloneServiceAssert($unknownRoleSessionCalls === 0, 'Unknown ERP role reached session creation.');
}

$lookupCalls = 0;
$sessionCalls = 0;
$wrongNonce = new StandaloneAuthenticationService(
    static fn(): VerifiedMicrosoftIdentity => standaloneServiceIdentity(),
    static fn(): bool => false,
    static function () use (&$lookupCalls): ErpUserPrincipal { $lookupCalls++; return $GLOBALS['principal']; },
    new MappedUserErpAccountEligibilityPolicy(),
    static function () use (&$sessionCalls): string { $sessionCalls++; return str_repeat('b', 64); }
);
try {
    $wrongNonce->authenticate('synthetic-id-token');
    throw new RuntimeException('Replayed nonce was accepted.');
} catch (StandaloneAuthenticationFailure $exception) {
    standaloneServiceAssert($lookupCalls === 0 && $sessionCalls === 0, 'Rejected nonce reached ERP lookup or session creation.');
}

$invalidToken = new StandaloneAuthenticationService(
    static function () { throw new RuntimeException('invalid token'); },
    static function (): bool { throw new RuntimeException('nonce called for invalid token'); },
    static function (): ErpUserPrincipal { throw new RuntimeException('lookup called for invalid token'); },
    new MappedUserErpAccountEligibilityPolicy(),
    static function (): string { throw new RuntimeException('session called for invalid token'); }
);
try {
    $invalidToken->authenticate('invalid');
    throw new RuntimeException('Invalid Microsoft token was accepted.');
} catch (StandaloneAuthenticationFailure $exception) {
}

$denied = new StandaloneAuthenticationService(
    static fn(): VerifiedMicrosoftIdentity => standaloneServiceIdentity(),
    static fn(): bool => true,
    static fn(): ErpUserPrincipal => $GLOBALS['principal'],
    new DenyAllErpAccountEligibilityPolicy(),
    static function (): string { throw new RuntimeException('Denied account created a session.'); }
);
try {
    $denied->authenticate('synthetic-id-token');
    throw new RuntimeException('Account without an approved eligibility policy was accepted.');
} catch (StandaloneAuthenticationFailure $exception) {
}

foreach ([new AccountProfileNotFoundException(), new AccountProfileAmbiguousException()] as $mappingFailure) {
    $mappingDenied = new StandaloneAuthenticationService(
        static fn(): VerifiedMicrosoftIdentity => standaloneServiceIdentity(),
        static fn(): bool => true,
        static function () use ($mappingFailure) { throw $mappingFailure; },
        new MappedUserErpAccountEligibilityPolicy(),
        static function (): string { throw new RuntimeException('Invalid mapping created a session.'); }
    );
    try {
        $mappingDenied->authenticate('synthetic-id-token');
        throw new RuntimeException('Invalid ERP mapping was accepted.');
    } catch (StandaloneAuthenticationFailure $exception) {
    }
}

echo "Standalone authentication service tests passed.\n";
