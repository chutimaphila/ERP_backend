<?php

declare(strict_types=1);

use Firebase\JWT\JWT;
use Firebase\JWT\JWK;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../objects/MicrosoftIdTokenValidator.php';

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function ensureFixtureDirectory(string $path, int $mode = 0700): void
{
    if (!@mkdir($path, $mode, true) || !is_dir($path)) {
        throw new RuntimeException('Unable to create test fixture directory.');
    }
}

function writeFixtureFile(string $path, string $contents): void
{
    $written = file_put_contents($path, $contents);
    if (!is_int($written) || $written !== strlen($contents)) {
        throw new RuntimeException('Unable to write complete test fixture file.');
    }
}

function readFixtureFile(string $path): string
{
    if (!is_file($path)) {
        throw new RuntimeException('Expected test fixture file is missing.');
    }
    $contents = file_get_contents($path);
    if (!is_string($contents)) {
        throw new RuntimeException('Unable to read test fixture file.');
    }
    return $contents;
}

function createTemporaryRoot(): string
{
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-jwks-' . bin2hex(random_bytes(12));
    if (!@mkdir($path, 0700) || !is_dir($path)) {
        throw new RuntimeException('Unable to create isolated test root.');
    }
    $realPath = realpath($path);
    if (!is_string($realPath)) {
        @rmdir($path);
        throw new RuntimeException('Unable to resolve isolated test root.');
    }
    return $realPath;
}

/** @return list<string> */
function removeTestTree(string $path, string $root): array
{
    $root = rtrim($root, DIRECTORY_SEPARATOR);
    if ($path !== $root && !str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
        return ['Refused cleanup outside the test root.'];
    }
    if (is_link($path)) {
        return @unlink($path) ? [] : ['Unable to unlink test symlink.'];
    }
    if (is_dir($path)) {
        $entries = @scandir($path);
        if (!is_array($entries)) {
            return ['Unable to read test directory during cleanup.'];
        }
        $failures = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $failures = array_merge($failures, removeTestTree($path . DIRECTORY_SEPARATOR . $entry, $root));
        }
        if (!@rmdir($path)) {
            $failures[] = 'Unable to remove test directory.';
        }
        return $failures;
    }
    if (file_exists($path)) {
        return @unlink($path) ? [] : ['Unable to remove test fixture file.'];
    }
    return [];
}

function withTemporaryRoot(callable $test): mixed
{
    $root = createTemporaryRoot();
    $result = null;
    $testFailure = null;
    $cleanupFailures = [];
    try {
        $result = $test($root);
    } catch (Throwable $exception) {
        $testFailure = $exception;
    } finally {
        try {
            $cleanupFailures = removeTestTree($root, $root);
        } catch (Throwable $exception) {
            $cleanupFailures[] = 'Cleanup raised ' . get_class($exception) . '.';
        }
    }

    if ($cleanupFailures !== []) {
        $details = implode(' ', $cleanupFailures);
        if ($testFailure !== null) {
            throw new RuntimeException('Test cleanup failed after ' . get_class($testFailure) . ': ' . $testFailure->getMessage() . ' ' . $details, 0, $testFailure);
        }
        throw new RuntimeException('Test cleanup failed: ' . $details);
    }
    if ($testFailure !== null) {
        throw $testFailure;
    }
    return $result;
}

function verifyCleanupOnSimulatedFailure(): void
{
    $createdRoot = null;
    $exceptionObserved = false;
    try {
        withTemporaryRoot(static function (string $root) use (&$createdRoot): void {
            $createdRoot = $root;
            writeFixtureFile($root . DIRECTORY_SEPARATOR . 'probe.txt', 'synthetic');
            throw new RuntimeException('synthetic cleanup probe');
        });
    } catch (RuntimeException $exception) {
        $exceptionObserved = true;
        assertSameValue('synthetic cleanup probe', $exception->getMessage(), 'Cleanup preserves the original test exception.');
    }
    assertTrue($exceptionObserved, 'Temporary-root wrapper rethrows the simulated test exception.');
    assertTrue(is_string($createdRoot) && !file_exists($createdRoot), 'Temporary root is removed after an exception.');
}

function verifySymlinkCleanup(): bool
{
    $verified = false;
    withTemporaryRoot(static function (string $parent) use (&$verified): void {
        $owned = $parent . DIRECTORY_SEPARATOR . 'owned';
        $outside = $parent . DIRECTORY_SEPARATOR . 'outside';
        ensureFixtureDirectory($owned);
        ensureFixtureDirectory($outside);
        $marker = $outside . DIRECTORY_SEPARATOR . 'keep.txt';
        writeFixtureFile($marker, 'must remain until parent cleanup');
        $link = $owned . DIRECTORY_SEPARATOR . 'external-link';
        if (function_exists('symlink') && @symlink($outside, $link)) {
            $failures = removeTestTree($owned, $owned);
            assertSameValue([], $failures, 'Symlink cleanup succeeds.');
            assertTrue(is_file($marker), 'Cleanup unlinks a symlink without following it.');
            $verified = true;
        }
    });
    return $verified;
}

function base64Url(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function base64UrlDecode(string $value): string
{
    $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
    if (!is_string($decoded)) {
        throw new RuntimeException('Unable to decode synthetic Base64URL fixture.');
    }
    return $decoded;
}

function makeNoncanonicalBase64Url(string $value): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
    $remainder = strlen($value) % 4;
    $unusedBits = $remainder === 2 ? 4 : ($remainder === 3 ? 2 : 0);
    if ($value === '' || $unusedBits === 0) {
        throw new RuntimeException('Fixture has no unused Base64URL bits to alter.');
    }
    $last = substr($value, -1);
    $index = strpos($alphabet, $last);
    if (!is_int($index)) {
        throw new RuntimeException('Fixture contains an invalid Base64URL character.');
    }
    $noncanonicalIndex = $index | 1;
    if ($noncanonicalIndex === $index) {
        $noncanonicalIndex = $index | (1 << ($unusedBits - 1));
    }
    $candidate = substr($value, 0, -1) . $alphabet[$noncanonicalIndex];
    if (base64UrlDecode($candidate) !== base64UrlDecode($value)) {
        throw new RuntimeException('Unable to produce equivalent noncanonical Base64URL fixture.');
    }
    return $candidate;
}

function createKeyPair(int $bits = 2048): array
{
    $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]);
    if ($private === false) {
        throw new RuntimeException('Unable to generate test key.');
    }
    $details = openssl_pkey_get_details($private);
    if (!is_array($details)
        || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
        || !is_int($details['bits'] ?? null)
        || $details['bits'] !== $bits
        || !is_array($details['rsa'] ?? null)
        || !is_string($details['rsa']['n'] ?? null)
        || $details['rsa']['n'] === ''
        || !is_string($details['rsa']['e'] ?? null)
        || $details['rsa']['e'] === ''
    ) {
        throw new RuntimeException('Generated RSA test key details are invalid.');
    }
    return [$private, $details];
}

function createToken($private, array $claims, ?string $kid = 'test-key', string $alg = 'RS256', array $extraHeaders = []): string
{
    if (!$private instanceof OpenSSLAsymmetricKey) {
        throw new RuntimeException('Cannot create signed test token without a valid RSA private key.');
    }
    $headerValues = ['typ' => 'JWT', 'alg' => $alg];
    if ($kid !== null) {
        $headerValues['kid'] = $kid;
    }
    $headerValues = array_merge($headerValues, $extraHeaders);
    $header = base64Url(json_encode($headerValues, JSON_THROW_ON_ERROR));
    $payload = base64Url(json_encode($claims, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    $input = $header . '.' . $payload;
    if ($alg === 'none') {
        return $input . '.';
    }
    $signed = openssl_sign($input, $signature, $private, OPENSSL_ALGO_SHA256);
    if ($signed !== true || !is_string($signature) || $signature === '') {
        throw new RuntimeException('Unable to create signed test token fixture.');
    }
    return $input . '.' . base64Url($signature);
}

function jwkFromDetails(array $details, string $kid): array
{
    if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
        || !is_array($details['rsa'] ?? null)
        || !is_string($details['rsa']['n'] ?? null)
        || $details['rsa']['n'] === ''
        || !is_string($details['rsa']['e'] ?? null)
        || $details['rsa']['e'] === ''
    ) {
        throw new RuntimeException('Cannot create JWK fixture from invalid RSA details.');
    }
    $modulus = ltrim($details['rsa']['n'], "\0");
    $exponent = ltrim($details['rsa']['e'], "\0");
    return [
        'kty' => 'RSA',
        'use' => 'sig',
        'alg' => 'RS256',
        'kid' => $kid,
        'n' => base64Url($modulus),
        'e' => base64Url($exponent)
    ];
}

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message);
    }
}

function expectExceptionClass(callable $call, string $expectedClass, string $reason, string $case): Throwable
{
    try {
        $call();
    } catch (Throwable $exception) {
        if (!$exception instanceof $expectedClass) {
            throw new RuntimeException($case . ' threw ' . get_class($exception) . ', expected ' . $expectedClass . '.');
        }
        if (!str_contains($exception->getMessage(), $reason)) {
            throw new RuntimeException($case . ' did not report the expected rejection reason.');
        }
        return $exception;
    }
    throw new RuntimeException($case . ' was unexpectedly accepted.');
}

function assertExceptionAssertionFails(callable $assertion, string $expectedFailure, string $case): void
{
    try {
        $assertion();
    } catch (RuntimeException $exception) {
        assertSameValue($expectedFailure, $exception->getMessage(), $case . ' did not fail for the expected reason.');
        return;
    }
    throw new RuntimeException($case . ' unexpectedly passed.');
}

function verifyExceptionAssertionHelper(): void
{
    assertExceptionAssertionFails(
        static fn() => expectExceptionClass(static function (): void { throw new LogicException('unexpected'); }, UnexpectedValueException::class, 'expected rejection', 'unexpected type probe'),
        'unexpected type probe threw LogicException, expected UnexpectedValueException.',
        'Wrong exception type probe'
    );
    assertExceptionAssertionFails(
        static fn() => expectExceptionClass(static function (): void { throw new UnexpectedValueException('different reason'); }, UnexpectedValueException::class, 'expected rejection', 'wrong reason probe'),
        'wrong reason probe did not report the expected rejection reason.',
        'Wrong rejection reason probe'
    );
    assertExceptionAssertionFails(
        static fn() => expectExceptionClass(static function (): void {}, UnexpectedValueException::class, 'expected rejection', 'unexpected success probe'),
        'unexpected success probe was unexpectedly accepted.',
        'Unexpected success probe'
    );
}

function withJwtStaticState(int $leeway, ?int $timestamp, callable $call): void
{
    $previousLeeway = JWT::$leeway;
    $previousTimestamp = JWT::$timestamp;
    JWT::$leeway = $leeway;
    JWT::$timestamp = $timestamp;
    try {
        $call();
        assertSameValue($leeway, JWT::$leeway, 'Validator restored JWT leeway after execution.');
        assertSameValue($timestamp, JWT::$timestamp, 'Validator restored JWT timestamp after execution.');
    } finally {
        JWT::$leeway = $previousLeeway;
        JWT::$timestamp = $previousTimestamp;
    }
}

function cachePathFor(string $directory, string $uri): string
{
    return $directory . DIRECTORY_SEPARATOR . hash('sha256', $uri . '|' . $directory) . '.json';
}

function attemptPathFor(string $directory, string $uri): string
{
    return cachePathFor($directory, $uri) . '.attempt';
}

$testRoot = null;
$mockFetches = withTemporaryRoot(static function (string $temp) use (&$testRoot): int {
    $testRoot = $temp;
    verifyExceptionAssertionHelper();
$cache = $temp . DIRECTORY_SEPARATOR . 'keys.cache';
[$keyA, $detailsA] = createKeyPair();
[$keyB, $detailsB] = createKeyPair();
$jwks = ['keys' => [jwkFromDetails($detailsA, 'key-a')]];
$fetchCount = 0;
$fetcher = static function () use (&$jwks, &$fetchCount): string {
    $fetchCount++;
    return json_encode($jwks, JSON_THROW_ON_ERROR);
};
$provider = new MicrosoftJwksProvider('https://issuer.test/keys', $cache, 3600, 2, 2, 65536, $fetcher);
$validator = new MicrosoftIdTokenValidator('https://issuer.test/tenant/v2.0', 'safeop-test-client', 'tenant-test', $provider, 30);
$now = time();
$claims = [
    'iss' => 'https://issuer.test/tenant/v2.0',
    'aud' => 'safeop-test-client',
    'tid' => 'tenant-test',
    'ver' => '2.0',
    'oid' => 'synthetic-user',
    'preferred_username' => 'user@example.test',
    'email' => 'verified@example.test',
    'name' => 'Test User',
    'nonce' => 'synthetic-nonce',
    'iat' => $now,
    'nbf' => $now - 1,
    'exp' => $now + 300,
    'sub' => 'synthetic-subject'
];
$sessionBefore = $_SESSION ?? null;
$identity = $validator->validate(createToken($keyA, $claims, 'key-a'));
assertTrue($identity instanceof VerifiedMicrosoftIdentity, 'Valid token returns identity.');
assertTrue($identity->nonce() === 'synthetic-nonce', 'Signed nonce is returned.');
assertTrue($identity->objectId() === 'synthetic-user', 'Object ID is returned.');
assertTrue($identity->tenantId() === 'tenant-test', 'Tenant ID getter returns the verified tenant.');
assertTrue($identity->issuer() === 'https://issuer.test/tenant/v2.0', 'Issuer getter returns the verified issuer.');
assertTrue($identity->audience() === 'safeop-test-client', 'Audience getter returns the verified audience.');
assertTrue($identity->preferredUsername() === 'user@example.test', 'Username getter returns the verified username.');
assertTrue($identity->email() === 'verified@example.test', 'Optional verified email claim is returned independently from username.');
assertTrue($identity->displayName() === 'Test User', 'Display-name getter returns the verified name.');
assertTrue(($sessionBefore === null && !isset($_SESSION)) || $sessionBefore === ($_SESSION ?? null), 'Validator does not mutate session.');

$claimsWithUnknowns = $claims + ['rh' => 'synthetic-rh', 'sid' => 'synthetic-sid', 'uti' => 'synthetic-uti', 'untrusted_extra' => 'synthetic-extra'];
$claimsWithUnknownsToken = createToken($keyA, $claimsWithUnknowns, 'key-a');
$allowlistIdentity = $validator->validate($claimsWithUnknownsToken);
$verifiedClaims = $allowlistIdentity->verifiedClaims();
$verifiedClaimAllowlist = ['aud', 'iss', 'iat', 'nbf', 'exp', 'email', 'name', 'nonce', 'oid', 'preferred_username', 'sub', 'tid', 'ver'];
assertSameValue([], array_values(array_diff(array_keys($verifiedClaims), $verifiedClaimAllowlist)), 'Only allowlisted claims are exposed as verified.');
foreach (['rh', 'sid', 'uti', 'untrusted_extra'] as $excludedClaim) {
    assertTrue(!array_key_exists($excludedClaim, $verifiedClaims), 'Unrecognized claim is excluded: ' . $excludedClaim);
}

foreach ([null, '', 'not-an-email', [], 42] as $invalidEmailClaim) {
    $invalidEmailClaims = $claims;
    $invalidEmailClaims['email'] = $invalidEmailClaim;
    $token = createToken($keyA, $invalidEmailClaims, 'key-a');
    expectExceptionClass(fn() => $validator->validate($token), UnexpectedValueException::class, 'email claim is invalid', 'invalid optional email');
}

$claimsWithoutEmail = $claims;
unset($claimsWithoutEmail['email']);
assertTrue($validator->validate(createToken($keyA, $claimsWithoutEmail, 'key-a'))->email() === null, 'Email remains optional and is never substituted from preferred_username.');

$badClaims = $claims;
$badClaims['iss'] = 'https://wrong.test';
$wrongIssuerToken = createToken($keyA, $badClaims, 'key-a');
expectExceptionClass(fn() => $validator->validate($wrongIssuerToken), UnexpectedValueException::class, 'claims do not match configured policy', 'issuer');
$badClaims = $claims;
$badClaims['aud'] = 'wrong-audience';
$wrongAudienceToken = createToken($keyA, $badClaims, 'key-a');
expectExceptionClass(fn() => $validator->validate($wrongAudienceToken), UnexpectedValueException::class, 'claims do not match configured policy', 'audience');
$badClaims = $claims;
$badClaims['tid'] = 'wrong-tenant';
$wrongTenantToken = createToken($keyA, $badClaims, 'key-a');
expectExceptionClass(fn() => $validator->validate($wrongTenantToken), UnexpectedValueException::class, 'claims do not match configured policy', 'tenant');
$badClaims = $claims;
$badClaims['ver'] = '1.0';
$wrongVersionToken = createToken($keyA, $badClaims, 'key-a');
expectExceptionClass(fn() => $validator->validate($wrongVersionToken), UnexpectedValueException::class, 'claims do not match configured policy', 'version');
$badClaims = $claims;
$badClaims['exp'] = $now - 100;
$expiredToken = createToken($keyA, $badClaims, 'key-a');
expectExceptionClass(fn() => $validator->validate($expiredToken), Firebase\JWT\ExpiredException::class, 'Expired token', 'expired');
$badClaims = $claims;
$badClaims['nbf'] = $now + 1000;
$futureNbfTokenLegacy = createToken($keyA, $badClaims, 'key-a');
expectExceptionClass(fn() => $validator->validate($futureNbfTokenLegacy), Firebase\JWT\BeforeValidException::class, 'nbf prior to', 'future nbf');
$badClaims = $claims;
unset($badClaims['nonce']);
$missingNonceToken = createToken($keyA, $badClaims, 'key-a');
expectExceptionClass(fn() => $validator->validate($missingNonceToken), UnexpectedValueException::class, 'missing a required claim', 'missing nonce');

foreach (['iss', 'tid', 'ver', 'nonce', 'oid', 'preferred_username', 'name'] as $missingRequiredClaim) {
    $missingRequiredClaims = $claims;
    unset($missingRequiredClaims[$missingRequiredClaim]);
    $token = createToken($keyA, $missingRequiredClaims, 'key-a');
    expectExceptionClass(fn() => $validator->validate($token), UnexpectedValueException::class, 'missing a required claim', 'missing required ' . $missingRequiredClaim);
}

foreach (['iss', 'tid', 'ver', 'nonce', 'oid', 'preferred_username', 'name'] as $requiredStringClaim) {
    foreach ([null, '', '   ', 42, [], true] as $invalidRequiredValue) {
        $invalidRequiredClaims = $claims;
        $invalidRequiredClaims[$requiredStringClaim] = $invalidRequiredValue;
        $token = createToken($keyA, $invalidRequiredClaims, 'key-a');
        expectExceptionClass(fn() => $validator->validate($token), UnexpectedValueException::class, 'missing a required claim', 'invalid required ' . $requiredStringClaim);
    }
}

foreach ([
    'missing' => [false, null],
    'null' => [true, null],
    'array' => [true, []],
    'integer' => [true, 42],
    'empty' => [true, ''],
] as $audienceCase => [$includeAudience, $audienceValue]) {
    $audienceClaims = $claims;
    if (!$includeAudience) {
        unset($audienceClaims['aud']);
    } else {
        $audienceClaims['aud'] = $audienceValue;
    }
    $token = createToken($keyA, $audienceClaims, 'key-a');
    $expectedReason = in_array($audienceCase, ['missing', 'null', 'array', 'integer'], true)
        ? 'audience is invalid'
        : 'claims do not match configured policy';
    expectExceptionClass(fn() => $validator->validate($token), UnexpectedValueException::class, $expectedReason, 'audience ' . $audienceCase);
}
$unsupportedAlgorithmToken = createToken($keyA, $claims, 'key-a', 'HS256');
expectExceptionClass(fn() => $validator->validate($unsupportedAlgorithmToken), UnexpectedValueException::class, 'header is not allowed', 'unsupported algorithm');
$noneAlgorithmToken = createToken($keyA, $claims, 'key-a', 'none');
expectExceptionClass(fn() => $validator->validate($noneAlgorithmToken), UnexpectedValueException::class, 'header is not allowed', 'none algorithm');
$tampered = createToken($keyB, $claims, 'key-a');
expectExceptionClass(fn() => $validator->validate($tampered), Firebase\JWT\SignatureInvalidException::class, 'Signature verification failed', 'invalid signature');
expectExceptionClass(fn() => $validator->validate('not.a.jwt'), JsonException::class, 'Malformed UTF-8 characters', 'malformed token');
expectExceptionClass(fn() => $validator->validate(str_repeat('a', 17000)), InvalidArgumentException::class, 'Microsoft ID token is invalid', 'oversized token');
foreach ([
    'empty' => ['', InvalidArgumentException::class, 'Microsoft ID token is invalid'],
    'one-segment' => ['segment', InvalidArgumentException::class, 'Microsoft ID token is malformed'],
    'two-segment' => ['header.payload', InvalidArgumentException::class, 'Microsoft ID token is malformed'],
    'four-segment' => ['header.payload.signature.extra', InvalidArgumentException::class, 'Microsoft ID token is malformed'],
    'empty-header' => ['.' . base64Url(json_encode($claims, JSON_THROW_ON_ERROR)) . '.signature', InvalidArgumentException::class, 'Microsoft ID token is malformed'],
    'invalid-header-base64' => ['*.' . base64Url(json_encode($claims, JSON_THROW_ON_ERROR)) . '.signature', InvalidArgumentException::class, 'Microsoft ID token is malformed'],
] as $structureCase => [$malformedToken, $expectedClass, $reason]) {
    expectExceptionClass(fn() => $validator->validate($malformedToken), $expectedClass, $reason, 'JWT structure ' . $structureCase);
}

// Deterministic validator clock and JWT global-state restoration.
$deterministicValidator = new MicrosoftIdTokenValidator(
    'https://issuer.test/tenant/v2.0',
    'safeop-test-client',
    'tenant-test',
    $provider,
    60,
    16384,
    static fn() => $now
);
$validToken = createToken($keyA, $claims, 'key-a');
withJwtStaticState(19, 987654, static function () use ($deterministicValidator, $validToken): void {
    assertTrue($deterministicValidator->validate($validToken) instanceof VerifiedMicrosoftIdentity, 'Valid token passes deterministic validation.');
});

$badSignatureToken = createToken($keyB, $claims, 'key-a');
withJwtStaticState(19, 987654, static function () use ($deterministicValidator, $badSignatureToken): void {
    expectExceptionClass(fn() => $deterministicValidator->validate($badSignatureToken), Firebase\JWT\SignatureInvalidException::class, 'Signature verification failed', 'invalid signature');
});

$expiredForState = $claims;
$expiredForState['iat'] = $now - 300;
$expiredForState['nbf'] = $now - 300;
$expiredForState['exp'] = $now - 61;
$expiredForStateToken = createToken($keyA, $expiredForState, 'key-a');
withJwtStaticState(19, 987654, static function () use ($deterministicValidator, $expiredForStateToken): void {
    expectExceptionClass(fn() => $deterministicValidator->validate($expiredForStateToken), Firebase\JWT\ExpiredException::class, 'Expired token', 'expired token');
});

$throwingClockValidator = new MicrosoftIdTokenValidator(
    'https://issuer.test/tenant/v2.0',
    'safeop-test-client',
    'tenant-test',
    $provider,
    60,
    16384,
    static function (): int { throw new RuntimeException('synthetic clock exception'); }
);
withJwtStaticState(19, 987654, static function () use ($throwingClockValidator, $validToken): void {
    expectExceptionClass(fn() => $throwingClockValidator->validate($validToken), RuntimeException::class, 'synthetic clock exception', 'throwing clock');
});

foreach ([
    'numeric-string' => (string) $now,
    'float' => (float) $now,
    'boolean' => true,
    'null' => null,
    'array' => [],
    'zero' => 0,
    'negative' => -1,
] as $clockCase => $clockValue) {
    $invalidClockValidator = new MicrosoftIdTokenValidator(
        'https://issuer.test/tenant/v2.0',
        'safeop-test-client',
        'tenant-test',
        $provider,
        60,
        16384,
        static function () use ($clockValue) { return $clockValue; }
    );
    withJwtStaticState(19, 987654, static function () use ($invalidClockValidator, $validToken, $clockCase): void {
        expectExceptionClass(fn() => $invalidClockValidator->validate($validToken), UnexpectedValueException::class, 'clock must return', 'invalid clock ' . $clockCase);
    });
}
withJwtStaticState(19, 987654, static function () use ($provider, $now, $validToken): void {
    $largePositiveClock = new MicrosoftIdTokenValidator(
        'https://issuer.test/tenant/v2.0',
        'safeop-test-client',
        'tenant-test',
        $provider,
        60,
        16384,
        static fn() => PHP_INT_MAX
    );
    expectExceptionClass(fn() => $largePositiveClock->validate($validToken), Firebase\JWT\ExpiredException::class, 'Expired token', 'positive integer clock reaches JWT expiration policy');
});

// Timestamp claims must be present, positive integers and internally consistent.
foreach (['exp', 'iat', 'nbf'] as $missingTimestamp) {
    $missingClaims = $claims;
    unset($missingClaims[$missingTimestamp]);
    $token = createToken($keyA, $missingClaims, 'key-a');
    expectExceptionClass(fn() => $deterministicValidator->validate($token), UnexpectedValueException::class, 'timestamp claim is invalid', 'missing ' . $missingTimestamp);
}

foreach (['exp', 'iat', 'nbf'] as $timestampClaim) {
    foreach ([
        'numeric-string' => (string) $now,
        'float' => (float) $now,
        'null' => null,
        'boolean' => true,
        'array' => [],
    ] as $timestampCase => $timestampValue) {
        $invalidTimestampClaims = $claims;
        $invalidTimestampClaims[$timestampClaim] = $timestampValue;
        $token = createToken($keyA, $invalidTimestampClaims, 'key-a');
        $expectedReason = in_array($timestampCase, ['boolean', 'array'], true)
            ? $timestampClaim . ' must be a number'
            : 'timestamp claim is invalid';
        expectExceptionClass(fn() => $deterministicValidator->validate($token), UnexpectedValueException::class, $expectedReason, $timestampClaim . ' type ' . $timestampCase);
    }
}

foreach (['exp', 'iat', 'nbf'] as $timestampName) {
    foreach ([0, -1] as $invalidTimestamp) {
        $invalidTimestampClaims = $claims;
        $invalidTimestampClaims[$timestampName] = $invalidTimestamp;
        $token = createToken($keyA, $invalidTimestampClaims, 'key-a');
        if ($timestampName === 'exp') {
            expectExceptionClass(fn() => $deterministicValidator->validate($token), Firebase\JWT\ExpiredException::class, 'Expired token', $timestampName . ' non-positive');
        } else {
            expectExceptionClass(fn() => $deterministicValidator->validate($token), UnexpectedValueException::class, 'timestamp claim is invalid', $timestampName . ' non-positive');
        }
    }
}

$futureIatClaims = $claims;
$futureIatClaims['iat'] = $now + 61;
$futureIatClaims['nbf'] = $now - 1;
$futureIatClaims['exp'] = $now + 600;
$futureIatToken = createToken($keyA, $futureIatClaims, 'key-a');
expectExceptionClass(fn() => $deterministicValidator->validate($futureIatToken), UnexpectedValueException::class, 'timestamps are invalid', 'future iat beyond skew');

$futureNbfClaims = $claims;
$futureNbfClaims['iat'] = $now - 1;
$futureNbfClaims['nbf'] = $now + 61;
$futureNbfClaims['exp'] = $now + 600;
$futureNbfToken = createToken($keyA, $futureNbfClaims, 'key-a');
expectExceptionClass(fn() => $deterministicValidator->validate($futureNbfToken), Firebase\JWT\BeforeValidException::class, 'nbf prior', 'future nbf beyond skew');

$expEqualsIatClaims = $claims;
$expEqualsIatClaims['iat'] = $now - 10;
$expEqualsIatClaims['nbf'] = $now - 20;
$expEqualsIatClaims['exp'] = $now - 10;
$expEqualsIatToken = createToken($keyA, $expEqualsIatClaims, 'key-a');
expectExceptionClass(fn() => $deterministicValidator->validate($expEqualsIatToken), UnexpectedValueException::class, 'timestamps are invalid', 'exp equal to iat');

$expEqualsNbfClaims = $claims;
$expEqualsNbfClaims['iat'] = $now - 20;
$expEqualsNbfClaims['nbf'] = $now - 10;
$expEqualsNbfClaims['exp'] = $now - 10;
$expEqualsNbfToken = createToken($keyA, $expEqualsNbfClaims, 'key-a');
expectExceptionClass(fn() => $deterministicValidator->validate($expEqualsNbfToken), UnexpectedValueException::class, 'timestamps are invalid', 'exp equal to nbf');

$boundaryClaims = $claims;
$boundaryClaims['iat'] = $now + 60;
$boundaryClaims['nbf'] = $now + 60;
$boundaryClaims['exp'] = $now + 120;
$boundaryToken = createToken($keyA, $boundaryClaims, 'key-a');
assertTrue($deterministicValidator->validate($boundaryToken) instanceof VerifiedMicrosoftIdentity, 'iat and nbf exactly at the configured skew boundary are accepted.');

$expirationBoundaryClaims = $claims;
$expirationBoundaryClaims['iat'] = $now - 100;
$expirationBoundaryClaims['nbf'] = $now - 100;
$expirationBoundaryClaims['exp'] = $now - 59;
$expirationBoundaryToken = createToken($keyA, $expirationBoundaryClaims, 'key-a');
assertTrue($deterministicValidator->validate($expirationBoundaryToken) instanceof VerifiedMicrosoftIdentity, 'exp inside the configured expiration leeway is accepted.');
$outsideExpirationBoundaryClaims = $expirationBoundaryClaims;
$outsideExpirationBoundaryClaims['exp'] = $now - 60;
$outsideExpirationBoundaryToken = createToken($keyA, $outsideExpirationBoundaryClaims, 'key-a');
expectExceptionClass(fn() => $deterministicValidator->validate($outsideExpirationBoundaryToken), Firebase\JWT\ExpiredException::class, 'Expired token', 'exp at expiration skew boundary');

// sub remains optional, but an explicitly supplied value must be a non-empty string.
$withoutSubClaims = $claims;
unset($withoutSubClaims['sub']);
assertTrue($deterministicValidator->validate(createToken($keyA, $withoutSubClaims, 'key-a')) instanceof VerifiedMicrosoftIdentity, 'Missing optional sub remains accepted.');
foreach ([null, 123, '', '   ', []] as $invalidSub) {
    $invalidSubClaims = $claims;
    $invalidSubClaims['sub'] = $invalidSub;
    $token = createToken($keyA, $invalidSubClaims, 'key-a');
    expectExceptionClass(fn() => $deterministicValidator->validate($token), UnexpectedValueException::class, 'optional subject claim is invalid', 'invalid optional sub');
}

// Forbidden headers and unsupported algorithms must be rejected before a cold JWKS fetch.
foreach ([
    'jku-url' => ['RS256', ['jku' => 'https://attacker.invalid/jwks']],
    'jku-null' => ['RS256', ['jku' => null]],
    'x5u-url' => ['RS256', ['x5u' => 'https://attacker.invalid/cert']],
    'x5u-null' => ['RS256', ['x5u' => null]],
    'crit-extension' => ['RS256', ['crit' => ['example'], 'example' => true]],
    'crit-null' => ['RS256', ['crit' => null]],
    'b64-false' => ['RS256', ['b64' => false]],
    'b64-null' => ['RS256', ['b64' => null]],
    'b64-wrong-type' => ['RS256', ['b64' => 'true']],
    'unsupported-algorithm' => ['HS256', []],
    'none-algorithm' => ['none', []],
] as $headerCase => [$algorithm, $extraHeaders]) {
    $headerFetches = 0;
    $headerDirectory = $temp . DIRECTORY_SEPARATOR . 'header-' . $headerCase;
    $headerUri = 'https://' . $headerCase . '.test/keys';
    $headerProvider = new MicrosoftJwksProvider($headerUri, $headerDirectory, 3600, 60, 2, 65536, static function () use (&$headerFetches, $detailsA): string {
        $headerFetches++;
        return json_encode(['keys' => [jwkFromDetails($detailsA, 'key-a')]], JSON_THROW_ON_ERROR);
    });
    $headerValidator = new MicrosoftIdTokenValidator('https://issuer.test/tenant/v2.0', 'safeop-test-client', 'tenant-test', $headerProvider, 60, 16384, static fn() => $now);
    $token = createToken($keyA, $claims, 'key-a', $algorithm, $extraHeaders);
    expectExceptionClass(fn() => $headerValidator->validate($token), UnexpectedValueException::class, 'header is not allowed', 'header ' . $headerCase);
    assertSameValue(0, $headerFetches, 'Rejected header does not initiate a JWKS fetch: ' . $headerCase);
}
$explicitB64Token = createToken($keyA, $claims, 'key-a', 'RS256', ['b64' => true]);
assertTrue($deterministicValidator->validate($explicitB64Token) instanceof VerifiedMicrosoftIdentity, 'Explicit standard base64 payload mode remains accepted.');

// kid values are rejected without a cold JWKS fetch unless they pass header and provider syntax checks.
$invalidKidCases = [
    'missing' => [null, [] , 'header is not allowed'],
    'empty' => ['', [], 'header is not allowed'],
    'null' => ['key-a', ['kid' => null], 'header is not allowed'],
    'integer' => ['key-a', ['kid' => 123], 'header is not allowed'],
    'array' => ['key-a', ['kid' => []], 'header is not allowed'],
    'invalid-format' => ['contains space', [], 'signing key is unavailable'],
];
foreach ($invalidKidCases as $kidCase => [$kidArgument, $extraHeaders, $reason]) {
    $kidFetches = 0;
    $kidDirectory = $temp . DIRECTORY_SEPARATOR . 'kid-' . $kidCase;
    $kidUri = 'https://' . $kidCase . '.kid.test/keys';
    $kidProvider = new MicrosoftJwksProvider($kidUri, $kidDirectory, 3600, 60, 2, 65536, static function () use (&$kidFetches, $detailsA): string {
        $kidFetches++;
        return json_encode(['keys' => [jwkFromDetails($detailsA, 'key-a')]], JSON_THROW_ON_ERROR);
    });
    $kidValidator = new MicrosoftIdTokenValidator('https://issuer.test/tenant/v2.0', 'safeop-test-client', 'tenant-test', $kidProvider, 60, 16384, static fn() => $now);
    $token = createToken($keyA, $claims, $kidArgument, 'RS256', $extraHeaders);
    expectExceptionClass(fn() => $kidValidator->validate($token), UnexpectedValueException::class, $reason, 'invalid kid ' . $kidCase);
    assertSameValue(0, $kidFetches, 'Invalid kid does not initiate a JWKS fetch: ' . $kidCase);
}

$explicitB64Fetches = 0;
$explicitB64Provider = new MicrosoftJwksProvider('https://b64-positive.test/keys', $temp . DIRECTORY_SEPARATOR . 'b64-positive', 3600, 60, 2, 65536, static function () use (&$explicitB64Fetches, $detailsA): string {
    $explicitB64Fetches++;
    return json_encode(['keys' => [jwkFromDetails($detailsA, 'key-a')]], JSON_THROW_ON_ERROR);
});
$explicitB64Validator = new MicrosoftIdTokenValidator('https://issuer.test/tenant/v2.0', 'safeop-test-client', 'tenant-test', $explicitB64Provider, 60, 16384, static fn() => $now);
assertTrue($explicitB64Validator->validate($explicitB64Token) instanceof VerifiedMicrosoftIdentity, 'Explicit standard base64 payload mode remains accepted with a cold cache.');
assertSameValue(1, $explicitB64Fetches, 'Accepted standard token performs exactly one mock JWKS fetch.');

$rotationDirectory = $temp . DIRECTORY_SEPARATOR . 'rotation.cache';
$rotationUri = 'https://issuer.test/keys';
$rotationProvider = new MicrosoftJwksProvider($rotationUri, $rotationDirectory, 3600, 1, 2, 65536, $fetcher);
$rotationValidator = new MicrosoftIdTokenValidator('https://issuer.test/tenant/v2.0', 'safeop-test-client', 'tenant-test', $rotationProvider, 30);
$jwks = ['keys' => [jwkFromDetails($detailsA, 'key-a')]];
$beforeRotationFetches = $fetchCount;
assertTrue($rotationValidator->validate(createToken($keyA, $claims, 'key-a')) instanceof VerifiedMicrosoftIdentity, 'Initial rotation key is accepted.');
assertSameValue($beforeRotationFetches + 1, $fetchCount, 'Initial rotation key requires exactly one mock fetch.');
$rotationCachePath = cachePathFor($rotationDirectory, $rotationUri);
$rotationCache = json_decode(readFixtureFile($rotationCachePath), true, 32, JSON_THROW_ON_ERROR);
$rotationCache['fetched_at'] = time() - 2;
writeFixtureFile($rotationCachePath, json_encode($rotationCache, JSON_THROW_ON_ERROR));
writeFixtureFile(attemptPathFor($rotationDirectory, $rotationUri), json_encode(['attempted_at' => time() - 2], JSON_THROW_ON_ERROR));
$jwks = ['keys' => [jwkFromDetails($detailsB, 'key-b')]];
assertTrue($rotationValidator->validate(createToken($keyB, $claims, 'key-b')) instanceof VerifiedMicrosoftIdentity, 'Rotated signing key is accepted after refresh becomes eligible.');
assertSameValue($beforeRotationFetches + 2, $fetchCount, 'Key rotation performs exactly one additional mock fetch.');

$limitedProvider = new MicrosoftJwksProvider('https://issuer.test/keys', $temp . DIRECTORY_SEPARATOR . 'limited.cache', 3600, 60, 2, 65536, $fetcher);
$beforeUnknownKidFetches = $fetchCount;
assertTrue($limitedProvider->getKey('missing-one') === null, 'Unknown key fails closed.');
assertSameValue($beforeUnknownKidFetches + 1, $fetchCount, 'Initial unknown-kid lookup causes exactly one mock fetch.');
assertTrue($limitedProvider->getKey('missing-two') === null, 'Second unknown key fails closed.');
assertSameValue($beforeUnknownKidFetches + 1, $fetchCount, 'Repeated unknown kid causes no additional mock fetch.');

// Cold and warm retrieval, including a second provider instance sharing the cache.
$sharedDirectory = $temp . DIRECTORY_SEPARATOR . 'shared-cache';
$sharedFetches = 0;
$sharedFetcher = static function () use (&$sharedFetches, $detailsA): string {
    $sharedFetches++;
    return json_encode(['keys' => [jwkFromDetails($detailsA, 'shared-key')]], JSON_THROW_ON_ERROR);
};
$sharedOne = new MicrosoftJwksProvider('https://shared.test/keys', $sharedDirectory, 3600, 60, 2, 65536, $sharedFetcher);
assertTrue($sharedOne->getKey('shared-key') instanceof Firebase\JWT\Key, 'Cold cache returns parsed signing key.');
assertSameValue(1, $sharedFetches, 'Cold cache fetches exactly once.');
assertTrue($sharedOne->getKey('shared-key') instanceof Firebase\JWT\Key, 'Warm cache returns parsed signing key.');
$sharedTwo = new MicrosoftJwksProvider('https://shared.test/keys', $sharedDirectory, 3600, 60, 2, 65536, $sharedFetcher);
assertTrue($sharedTwo->getKey('shared-key') instanceof Firebase\JWT\Key, 'A separate provider instance reads the shared warm cache.');
assertSameValue(1, $sharedFetches, 'Warm cache reads do not fetch again.');

// Failed attempts are persisted before the fetch and throttled across instances.
$failedDirectory = $temp . DIRECTORY_SEPARATOR . 'failed-refresh';
$failedFetches = 0;
$failedFetcher = static function () use (&$failedFetches): ?string {
    $failedFetches++;
    return null;
};
$failedOne = new MicrosoftJwksProvider('https://failed.test/keys', $failedDirectory, 3600, 60, 2, 65536, $failedFetcher);
$failedTwo = new MicrosoftJwksProvider('https://failed.test/keys', $failedDirectory, 3600, 60, 2, 65536, $failedFetcher);
assertSameValue(null, $failedOne->getKey('missing'), 'Failed initial fetch fails closed.');
assertSameValue(null, $failedTwo->getKey('missing'), 'A second instance remains fail closed while throttled.');
assertSameValue(1, $failedFetches, 'Failed fetch is throttled across instances.');

// Each invalid attempt-state form is repaired once, then recovers after the persisted interval expires.
$invalidAttemptStates = [
    'malformed-json' => '{',
    'invalid-type' => json_encode(['attempted_at' => 'not-an-integer'], JSON_THROW_ON_ERROR),
    'negative' => json_encode(['attempted_at' => -1], JSON_THROW_ON_ERROR),
    'future' => json_encode(['attempted_at' => time() + 3600], JSON_THROW_ON_ERROR),
];
foreach ($invalidAttemptStates as $case => $attemptContents) {
    $attemptDirectory = $temp . DIRECTORY_SEPARATOR . 'attempt-' . $case;
    ensureFixtureDirectory($attemptDirectory);
    $uri = 'https://' . $case . '.attempt.test/keys';
    writeFixtureFile(attemptPathFor($attemptDirectory, $uri), $attemptContents);
    $recoveryFetches = 0;
    $recoveryFetcher = static function () use (&$recoveryFetches, $detailsA): string {
        $recoveryFetches++;
        return json_encode(['keys' => [jwkFromDetails($detailsA, 'recovered-key')]], JSON_THROW_ON_ERROR);
    };
    $recoveryProvider = new MicrosoftJwksProvider($uri, $attemptDirectory, 3600, 5, 2, 65536, $recoveryFetcher);
    assertSameValue(null, $recoveryProvider->getKey('recovered-key'), $case . ' attempt state recovery fails closed during its throttle window.');
    assertSameValue(0, $recoveryFetches, $case . ' recovery does not fetch immediately.');
    $recoveredState = json_decode(readFixtureFile(attemptPathFor($attemptDirectory, $uri)), true, 4, JSON_THROW_ON_ERROR);
    assertTrue(is_int($recoveredState['attempted_at'] ?? null), $case . ' recovery persists a timestamp.');
    $recoveredAt = $recoveredState['attempted_at'];
    assertSameValue(null, $recoveryProvider->getKey('recovered-key'), $case . ' repaired attempt remains throttled.');
    assertSameValue(0, $recoveryFetches, $case . ' repaired state does not cause repeated fetches.');
    $stillRecoveredState = json_decode(readFixtureFile(attemptPathFor($attemptDirectory, $uri)), true, 4, JSON_THROW_ON_ERROR);
    assertSameValue($recoveredAt, $stillRecoveredState['attempted_at'], $case . ' throttle timestamp is not extended on each request.');
    writeFixtureFile(attemptPathFor($attemptDirectory, $uri), json_encode(['attempted_at' => time() - 10], JSON_THROW_ON_ERROR));
    assertTrue($recoveryProvider->getKey('recovered-key') instanceof Firebase\JWT\Key, $case . ' state permits a legitimate retry after interval expiry.');
    assertSameValue(1, $recoveryFetches, $case . ' expired recovery throttle fetches exactly once.');
}

// If corrupted attempt state cannot be replaced, the provider does not perform network I/O.
$blockedAttemptDirectory = $temp . DIRECTORY_SEPARATOR . 'attempt-write-failure';
ensureFixtureDirectory($blockedAttemptDirectory);
$blockedAttemptUri = 'https://attempt-write-failure.test/keys';
ensureFixtureDirectory(attemptPathFor($blockedAttemptDirectory, $blockedAttemptUri));
$blockedAttemptFetches = 0;
$blockedAttemptProvider = new MicrosoftJwksProvider($blockedAttemptUri, $blockedAttemptDirectory, 3600, 5, 2, 65536, static function () use (&$blockedAttemptFetches): string {
    $blockedAttemptFetches++;
    return '{"keys":[]}';
});
assertSameValue(null, $blockedAttemptProvider->getKey('no-key'), 'Unwritable attempt recovery fails closed.');
assertSameValue(0, $blockedAttemptFetches, 'Attempt persistence failure prevents fetch.');

// A failed fetch can be retried after its persisted refresh interval without sleeping.
$retryDirectory = $temp . DIRECTORY_SEPARATOR . 'retry-after-failure';
$retryUri = 'https://retry-after-failure.test/keys';
$retryFetches = 0;
$retryFailingProvider = new MicrosoftJwksProvider($retryUri, $retryDirectory, 3600, 5, 2, 65536, static function () use (&$retryFetches): ?string {
    $retryFetches++;
    return null;
});
assertSameValue(null, $retryFailingProvider->getKey('retry-key'), 'Initial failed fetch fails closed.');
writeFixtureFile(attemptPathFor($retryDirectory, $retryUri), json_encode(['attempted_at' => time() - 10], JSON_THROW_ON_ERROR));
$retrySuccessProvider = new MicrosoftJwksProvider($retryUri, $retryDirectory, 3600, 5, 2, 65536, static function () use (&$retryFetches, $detailsB): string {
    $retryFetches++;
    return json_encode(['keys' => [jwkFromDetails($detailsB, 'retry-key')]], JSON_THROW_ON_ERROR);
});
assertTrue($retrySuccessProvider->getKey('retry-key') instanceof Firebase\JWT\Key, 'Refresh succeeds after the failed-fetch interval expires.');
assertSameValue(2, $retryFetches, 'Retry performs exactly one additional fetch.');

// Malformed, empty, unsupported and ambiguous JWKS responses fail closed.
foreach (
    [
        'malformed' => '{',
        'empty' => '{"keys":[]}',
        'unsupported' => json_encode(['keys' => [['kty' => 'oct', 'kid' => 'bad', 'k' => 'abcd']]], JSON_THROW_ON_ERROR),
        'invalid-rsa' => json_encode(['keys' => [['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => 'bad-rsa', 'n' => 'not*base64url', 'e' => 'AQAB']]], JSON_THROW_ON_ERROR),
        'private-rsa' => json_encode(['keys' => [array_merge(jwkFromDetails($detailsA, 'private-key'), ['d' => 'synthetic-private-material'])]], JSON_THROW_ON_ERROR),
        'duplicate' => json_encode(['keys' => [jwkFromDetails($detailsA, 'duplicate'), jwkFromDetails($detailsB, 'duplicate')]], JSON_THROW_ON_ERROR),
    ] as $case => $response
) {
    $caseDirectory = $temp . DIRECTORY_SEPARATOR . 'invalid-' . $case;
    $invalidFetches = 0;
    $invalidProvider = new MicrosoftJwksProvider('https://' . $case . '.test/keys', $caseDirectory, 3600, 60, 2, 65536, static function () use (&$invalidFetches, $response): string {
        $invalidFetches++;
        return $response;
    });
    $targetKid = match ($case) {
        'duplicate' => 'duplicate',
        'invalid-rsa' => 'bad-rsa',
        'private-rsa' => 'private-key',
        default => 'bad',
    };
    assertSameValue(null, $invalidProvider->getKey($targetKid), $case . ' JWKS fails closed.');
    assertSameValue(1, $invalidFetches, $case . ' negative control executes exactly one mocked fetch.');
}

// Public RSA integer encodings and policy fields must satisfy the provider's actual JWK rules.
$standardJwk = jwkFromDetails($detailsA, 'jwk-case');
$noncanonicalJwk = $standardJwk;
$noncanonicalJwk['n'] = makeNoncanonicalBase64Url($standardJwk['n']);
$leadingZeroModulusJwk = $standardJwk;
$leadingZeroModulusJwk['n'] = base64Url("\0" . base64UrlDecode($standardJwk['n']));
$leadingZeroExponentJwk = $standardJwk;
$leadingZeroExponentJwk['e'] = base64Url("\0" . base64UrlDecode($standardJwk['e']));
$invalidRsaCases = [
    'noncanonical-modulus' => array_merge($standardJwk, ['n' => $noncanonicalJwk['n']]),
    'leading-zero-modulus' => $leadingZeroModulusJwk,
    'leading-zero-exponent' => $leadingZeroExponentJwk,
    'empty-modulus' => array_merge($standardJwk, ['n' => '']),
    'empty-exponent' => array_merge($standardJwk, ['e' => '']),
    'invalid-modulus' => array_merge($standardJwk, ['n' => '%%%']),
    'invalid-exponent' => array_merge($standardJwk, ['e' => '%%%']),
];

$boundaryModulus = base64UrlDecode($standardJwk['n']);
assertSameValue(256, strlen($boundaryModulus), '2048-bit control modulus is 256 bytes.');
assertTrue((ord($boundaryModulus[0]) & 0x80) === 0x80, 'Control modulus has its 2048th bit set.');
$boundaryModulus[0] = chr(ord($boundaryModulus[0]) & 0x7f);
if ($boundaryModulus[0] === "\0") {
    do {
        [, $boundaryDetails] = createKeyPair();
        $boundarySourceJwk = jwkFromDetails($boundaryDetails, 'jwk-case');
        $boundaryModulus = base64UrlDecode($boundarySourceJwk['n']);
    } while (ord($boundaryModulus[0]) === 0x80);
    assertTrue((ord($boundaryModulus[0]) & 0x80) === 0x80 && ord($boundaryModulus[0]) > 0x80, 'Boundary fixture has a nonzero lower 7-bit modulus prefix.');
    $boundaryModulus[0] = chr(ord($boundaryModulus[0]) & 0x7f);
    $standardJwk = $boundarySourceJwk;
}
$subMinimumModulusJwk = array_merge($standardJwk, ['n' => base64Url($boundaryModulus)]);
assertSameValue(256, strlen(base64UrlDecode($subMinimumModulusJwk['n'])), 'Sub-minimum modulus retains a 256-byte representation.');
$subMinimumKey = JWK::parseKey(['kty' => 'RSA', 'kid' => 'sub-minimum', 'n' => $subMinimumModulusJwk['n'], 'e' => $subMinimumModulusJwk['e'], 'alg' => 'RS256'], 'RS256');
assertTrue($subMinimumKey instanceof Firebase\JWT\Key, 'Sub-minimum bit-length fixture is parseable by the installed JWT library.');
$subMinimumDetails = openssl_pkey_get_details($subMinimumKey->getKeyMaterial());
assertTrue(is_array($subMinimumDetails) && $subMinimumDetails['bits'] < 2048, 'Boundary fixture parses to an RSA modulus below 2048 bits.');
$invalidRsaCases['256-byte-sub-2048-bit-modulus'] = $subMinimumModulusJwk;

foreach ([
    'use-null' => ['use' => null],
    'use-wrong-type' => ['use' => 7],
    'use-encryption' => ['use' => 'enc'],
    'alg-null' => ['alg' => null],
    'alg-wrong-type' => ['alg' => []],
    'alg-rs512' => ['alg' => 'RS512'],
    'key-ops-null' => ['key_ops' => null],
    'key-ops-wrong-type' => ['key_ops' => 'verify'],
    'key-ops-empty' => ['key_ops' => []],
    'key-ops-sign-only' => ['key_ops' => ['sign']],
    'key-ops-nonstring' => ['key_ops' => ['verify', 1]],
] as $policyCase => $invalidFields) {
    $invalidRsaCases[$policyCase] = array_merge($standardJwk, $invalidFields);
}

$validJwkFetches = 0;
$validJwkProvider = new MicrosoftJwksProvider('https://jwk-positive.test/keys', $temp . DIRECTORY_SEPARATOR . 'jwk-positive', 3600, 60, 2, 65536, static function () use (&$validJwkFetches, $standardJwk): string {
    $validJwkFetches++;
    return json_encode(['keys' => [$standardJwk]], JSON_THROW_ON_ERROR);
});
assertTrue($validJwkProvider->getKey('jwk-case') instanceof Firebase\JWT\Key, 'Canonical 2048-bit RSA signing JWK is accepted as a positive control.');
assertSameValue(1, $validJwkFetches, 'Valid JWK positive control performs exactly one mock fetch.');

foreach ($invalidRsaCases as $jwkCase => $invalidJwk) {
    $caseFetches = 0;
    $caseUri = 'https://' . $jwkCase . '.jwk.test/keys';
    $caseProvider = new MicrosoftJwksProvider($caseUri, $temp . DIRECTORY_SEPARATOR . 'jwk-' . $jwkCase, 3600, 60, 2, 65536, static function () use (&$caseFetches, $invalidJwk): string {
        $caseFetches++;
        return json_encode(['keys' => [$invalidJwk]], JSON_THROW_ON_ERROR);
    });
    assertSameValue(null, $caseProvider->getKey('jwk-case'), 'Invalid RSA JWK fails closed: ' . $jwkCase);
    assertSameValue(1, $caseFetches, 'Invalid RSA JWK fixture is fetched exactly once: ' . $jwkCase);
}

// Exactly-at-limit responses are accepted; values above the configured boundary are rejected.
$responseLimit = 1024;
$exactResponseDocument = ['keys' => [jwkFromDetails($detailsA, 'size-boundary-key')], 'padding' => ''];
$emptyPaddingResponse = json_encode($exactResponseDocument, JSON_THROW_ON_ERROR);
$paddingLength = $responseLimit - strlen($emptyPaddingResponse);
assertTrue($paddingLength >= 0, 'Synthetic JWKS response can fit the exact configured limit.');
$exactResponseDocument['padding'] = str_repeat('x', $paddingLength);
$exactLimitResponse = json_encode($exactResponseDocument, JSON_THROW_ON_ERROR);
assertSameValue($responseLimit, strlen($exactLimitResponse), 'Synthetic JWKS response has the exact byte limit.');
$exactLimitFetches = 0;
$exactLimitProvider = new MicrosoftJwksProvider('https://exact-limit.test/keys', $temp . DIRECTORY_SEPARATOR . 'exact-limit', 3600, 60, 2, $responseLimit, static function () use (&$exactLimitFetches, $exactLimitResponse): string {
    $exactLimitFetches++;
    return $exactLimitResponse;
});
assertTrue($exactLimitProvider->getKey('size-boundary-key') instanceof Firebase\JWT\Key, 'JWKS response exactly at the size limit is accepted.');
assertSameValue(1, $exactLimitFetches, 'At-limit response performs exactly one fetch.');

foreach ([
    'boolean' => false,
    'array' => [],
] as $fetchResultCase => $fetchResult) {
    $invalidResultFetches = 0;
    $invalidResultProvider = new MicrosoftJwksProvider('https://' . $fetchResultCase . '.fetch-result.test/keys', $temp . DIRECTORY_SEPARATOR . 'fetch-result-' . $fetchResultCase, 3600, 60, 2, 65536, static function () use (&$invalidResultFetches, $fetchResult) {
        $invalidResultFetches++;
        return $fetchResult;
    });
    assertSameValue(null, $invalidResultProvider->getKey('no-key'), 'Invalid fetcher return type fails closed: ' . $fetchResultCase);
    assertSameValue(1, $invalidResultFetches, 'Invalid fetcher result is evaluated exactly once: ' . $fetchResultCase);
}
$throwingFetcherCalls = 0;
$throwingFetcherProvider = new MicrosoftJwksProvider('https://throwing-fetch.test/keys', $temp . DIRECTORY_SEPARATOR . 'throwing-fetch', 3600, 60, 2, 65536, static function () use (&$throwingFetcherCalls): string {
    $throwingFetcherCalls++;
    throw new RuntimeException('synthetic fetch failure');
});
assertSameValue(null, $throwingFetcherProvider->getKey('no-key'), 'Fetcher exception fails closed.');
assertSameValue(1, $throwingFetcherCalls, 'Throwing fetcher is called exactly once.');

[$weakPrivate, $weakDetails] = createKeyPair(1024);
$weakProvider = new MicrosoftJwksProvider(
    'https://weak-rsa.test/keys',
    $temp . DIRECTORY_SEPARATOR . 'weak-rsa',
    3600,
    60,
    2,
    65536,
    static fn() => json_encode(['keys' => [jwkFromDetails($weakDetails, 'weak-key')]], JSON_THROW_ON_ERROR)
);
assertSameValue(null, $weakProvider->getKey('weak-key'), 'RSA keys below 2048 bits are rejected.');

// An invalid JWK cannot be retained through kid membership with a valid sibling.
$sameKidDirectory = $temp . DIRECTORY_SEPARATOR . 'same-kid';
$invalidSameKid = jwkFromDetails($detailsB, 'same-kid');
$invalidSameKid['alg'] = 'HS256';
$normalizedKey = jwkFromDetails($detailsA, 'same-kid');
$normalizedKey['key_ops'] = ['verify'];
$normalizedKey['x5c'] = ['synthetic-certificate'];
$normalizedKey['unrecognized'] = 'not-persisted';
$sameKidProvider = new MicrosoftJwksProvider(
    'https://same-kid.test/keys',
    $sameKidDirectory,
    3600,
    60,
    2,
    65536,
    static fn() => json_encode(['keys' => [$invalidSameKid, $normalizedKey]], JSON_THROW_ON_ERROR)
);
assertTrue($sameKidProvider->getKey('same-kid') instanceof Firebase\JWT\Key, 'Invalid same-kid JWK is excluded while the individually valid key remains usable.');
$sameKidCache = json_decode(readFixtureFile(cachePathFor($sameKidDirectory, 'https://same-kid.test/keys')), true, 32, JSON_THROW_ON_ERROR);
assertSameValue(1, count($sameKidCache['jwks']['keys']), 'Only individually validated JWK is persisted.');
assertSameValue(['kty', 'kid', 'n', 'e', 'use', 'alg', 'key_ops'], array_keys($sameKidCache['jwks']['keys'][0]), 'Persisted JWK contains only allowed public and policy fields.');
assertSameValue(['verify'], $sameKidCache['jwks']['keys'][0]['key_ops'], 'Allowed key operation is retained.');

// Corrupt, expired and future-dated caches are not accepted as signing-key sources.
foreach (
    [
        'corrupt' => '{',
        'expired' => json_encode(['fetched_at' => time() - 7200, 'jwks' => ['keys' => [jwkFromDetails($detailsA, 'repair-key')]]], JSON_THROW_ON_ERROR),
        'future' => json_encode(['fetched_at' => time() + 3600, 'jwks' => ['keys' => [jwkFromDetails($detailsA, 'repair-key')]]], JSON_THROW_ON_ERROR),
        'missing-fetched-at' => json_encode(['jwks' => ['keys' => [jwkFromDetails($detailsA, 'repair-key')]]], JSON_THROW_ON_ERROR),
        'string-fetched-at' => json_encode(['fetched_at' => (string) time(), 'jwks' => ['keys' => [jwkFromDetails($detailsA, 'repair-key')]]], JSON_THROW_ON_ERROR),
        'negative-fetched-at' => json_encode(['fetched_at' => -1, 'jwks' => ['keys' => [jwkFromDetails($detailsA, 'repair-key')]]], JSON_THROW_ON_ERROR),
        'missing-jwks' => json_encode(['fetched_at' => time()], JSON_THROW_ON_ERROR),
        'invalid-key-list' => json_encode(['fetched_at' => time(), 'jwks' => ['keys' => 'invalid']], JSON_THROW_ON_ERROR),
        'at-ttl-boundary' => json_encode(['fetched_at' => time() - 3600, 'jwks' => ['keys' => [jwkFromDetails($detailsA, 'repair-key')]]], JSON_THROW_ON_ERROR),
        'oversized' => str_repeat('x', 66000),
    ] as $case => $serializedCache
) {
    $caseDirectory = $temp . DIRECTORY_SEPARATOR . 'cache-' . $case;
    ensureFixtureDirectory($caseDirectory);
    writeFixtureFile(cachePathFor($caseDirectory, 'https://' . $case . '.test/keys'), $serializedCache);
    $repairFetches = 0;
    $repairProvider = new MicrosoftJwksProvider(
        'https://' . $case . '.test/keys',
        $caseDirectory,
        3600,
        1,
        2,
        65536,
        static function () use (&$repairFetches, $detailsB): string {
            $repairFetches++;
            return json_encode(['keys' => [jwkFromDetails($detailsB, 'repair-key')]], JSON_THROW_ON_ERROR);
        }
    );
    assertTrue($repairProvider->getKey('repair-key') instanceof Firebase\JWT\Key, $case . ' cache is replaced by a newly fetched valid key.');
    assertSameValue(1, $repairFetches, $case . ' cache is not trusted.');
}

// An expired signing-key cache is never returned when refresh fails.
$expiredFailureDirectory = $temp . DIRECTORY_SEPARATOR . 'expired-cache-fetch-failure';
ensureFixtureDirectory($expiredFailureDirectory);
$expiredFailureUri = 'https://expired-failure.test/keys';
writeFixtureFile(cachePathFor($expiredFailureDirectory, $expiredFailureUri), json_encode([
    'fetched_at' => time() - 7200,
    'jwks' => ['keys' => [jwkFromDetails($detailsA, 'expired-key')]],
], JSON_THROW_ON_ERROR));
$expiredFailureFetches = 0;
$expiredFailureProvider = new MicrosoftJwksProvider($expiredFailureUri, $expiredFailureDirectory, 3600, 5, 2, 65536, static function () use (&$expiredFailureFetches): ?string {
    $expiredFailureFetches++;
    return null;
});
assertSameValue(null, $expiredFailureProvider->getKey('expired-key'), 'Expired cache key is not returned after a failed refresh.');
assertSameValue(1, $expiredFailureFetches, 'Expired cache attempts one refresh.');

// Oversized responses are rejected before JSON parsing or cache persistence.
$oversizedDirectory = $temp . DIRECTORY_SEPARATOR . 'oversized-response';
$oversizedProvider = new MicrosoftJwksProvider('https://oversized.test/keys', $oversizedDirectory, 3600, 60, 2, 1024, static fn() => str_repeat('x', 1025));
assertSameValue(null, $oversizedProvider->getKey('oversized'), 'Oversized JWKS response fails closed.');

// A regular file cannot be used as a cache directory; this is a deterministic filesystem failure.
$notDirectory = $temp . DIRECTORY_SEPARATOR . 'not-a-directory';
writeFixtureFile($notDirectory, 'x');
$filesystemProvider = new MicrosoftJwksProvider('https://filesystem.test/keys', $notDirectory, 3600, 60, 2, 65536, $sharedFetcher);
assertSameValue(null, $filesystemProvider->getKey('shared-key'), 'Cache directory filesystem failure fails closed.');

expectExceptionClass(
    static function () use ($temp): void { new MicrosoftJwksProvider('http://issuer.test/keys', $temp . DIRECTORY_SEPARATOR . 'bad.cache'); },
    InvalidArgumentException::class,
    'trusted HTTPS JWKS URI',
    'non-HTTPS JWKS URI'
);
expectExceptionClass(
    static function () use ($provider): void { new MicrosoftIdTokenValidator('', 'aud', 'tid', $provider); },
    InvalidArgumentException::class,
    'Invalid Microsoft token validator configuration',
    'invalid validator configuration'
);
expectExceptionClass(
    static function () use ($claims): void { createToken(false, $claims); },
    RuntimeException::class,
    'valid RSA private key',
    'fixture signing-key validation'
);
return $fetchCount;
});

assertTrue(is_string($testRoot) && !file_exists($testRoot), 'Main test root is removed after successful execution.');
verifyCleanupOnSimulatedFailure();
$symlinkCleanupVerified = verifySymlinkCleanup();
echo 'MicrosoftIdTokenValidator regression tests passed. Mock JWKS fetches (shared primary/rotation/unknown-kid scenarios): ' . $mockFetches;
echo ' Temporary-root cleanup: verified.';
echo ' Symlink cleanup: ' . ($symlinkCleanupVerified ? 'verified.' : 'not available on this runtime.') . PHP_EOL;
