<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/UserSignatureEndpoint.php';

function signatureIdentityRequirementsAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$resolveOperationIdentity = new ReflectionMethod(UserSignatureEndpoint::class, 'resolveOperationIdentity');
$resolveOperationIdentity->setAccessible(true);
$emptyIdentity = ['oid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'displayName' => 'Synthetic User'];
$lookupCalls = 0;
$mustNotLookup = static function (string $oid) use (&$lookupCalls): string {
    $lookupCalls++;
    throw new RuntimeException('Email lookup was not expected.');
};
foreach (['GET', 'DELETE'] as $method) {
    $resolved = $resolveOperationIdentity->invoke(null, $method, $emptyIdentity, $mustNotLookup);
    signatureIdentityRequirementsAssert($resolved === $emptyIdentity, $method . ' changed identity without requiring email.');
}
signatureIdentityRequirementsAssert($lookupCalls === 0, 'GET or DELETE performed an ERP email lookup.');

$microsoftEmailIdentity = ['oid' => $emptyIdentity['oid'], 'email' => 'microsoft@example.test'];
$resolved = $resolveOperationIdentity->invoke(null, 'PUT', $microsoftEmailIdentity, $mustNotLookup);
signatureIdentityRequirementsAssert($resolved['email'] === 'microsoft@example.test' && $lookupCalls === 0, 'PUT did not prefer the Microsoft verified email.');

$fallbackOids = [];
$erpEmailLookup = static function (string $oid) use (&$fallbackOids): string {
    $fallbackOids[] = $oid;
    return 'erp-mapped@example.test';
};
$resolved = $resolveOperationIdentity->invoke(null, 'PUT', $emptyIdentity, $erpEmailLookup);
signatureIdentityRequirementsAssert($resolved['email'] === 'erp-mapped@example.test', 'PUT did not use the approved ERP email fallback.');
signatureIdentityRequirementsAssert($fallbackOids === [$emptyIdentity['oid']], 'ERP email lookup did not use the trusted Object ID.');
signatureIdentityRequirementsAssert(!array_key_exists('email', $emptyIdentity), 'ERP email fallback mutated the authenticated identity input.');

foreach ([
    static function (string $oid): string { throw new RuntimeException('No unique ERP email mapping.'); },
    static function (string $oid): string { return 'invalid-email'; },
    static function (string $oid): string { return str_repeat('a', 64) . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 10) . '.test'; },
] as $lookup) {
    try {
        $resolveOperationIdentity->invoke(null, 'PUT', $emptyIdentity, $lookup);
        throw new RuntimeException('PUT accepted an unavailable or invalid ERP email.');
    } catch (UserSignatureAuthException $exception) {
        signatureIdentityRequirementsAssert(
            $exception->httpStatus === 503 && $exception->errorCode === 'VERIFIED_EMAIL_UNAVAILABLE',
            'Missing PUT email changed the existing API response.'
        );
    }
}

echo "Signature identity requirement tests passed.\n";