<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../objects/ErpUserApi.php';

function userApiAssert(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}

function userApiExpect(string $class, callable $action, string $reason, array $forbidden = []): void
{
    try { $action(); } catch (Throwable $e) {
        userApiAssert($e instanceof $class, 'Unexpected exception class.');
        userApiAssert(str_contains($e->getMessage(), $reason), 'Unexpected rejection reason.');
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            foreach ($forbidden as $marker) {
                userApiAssert(!str_contains($current->getMessage(), $marker), 'Sensitive marker leaked through exception chain.');
            }
        }
        return;
    }
    throw new RuntimeException('Expected exception was not thrown.');
}

function identityFixture(bool $withSub = true): VerifiedMicrosoftIdentity
{
    $claims = [
        'aud' => 'synthetic-audience', 'iss' => 'https://issuer.invalid/tenant/v2.0',
        'iat' => 1700000000, 'nbf' => 1700000000, 'exp' => 1700003600,
        'name' => 'Synthetic User', 'nonce' => 'synthetic-nonce', 'oid' => 'synthetic-object-id',
        'preferred_username' => 'synthetic@example.test', 'tid' => 'synthetic-tenant', 'ver' => '2.0',
        'rh' => 'excluded-rh', 'sid' => 'excluded-sid', 'uti' => 'excluded-uti', 'unknown' => 'excluded-unknown',
    ];
    if ($withSub) { $claims['sub'] = 'synthetic-subject'; }
    return new VerifiedMicrosoftIdentity($claims);
}

function adapter(callable $transport): ErpUserApi
{
    $client = new ErpApiClient($transport, 'https://mock.invalid', 15);
    return new ErpUserApi($client);
}

$captured = [];
$validResponse = ['user' => ['id' => 'synthetic-user-id', 'role' => 'SyntheticRole', 'bio' => 'Synthetic Staff', 'firstName' => 'Test', 'lastName' => 'User'], 'accessToken' => 'synthetic-erp-token', 'ignored' => 'unknown'];
$api = adapter(static function ($url, $method, $headers, $body) use (&$captured, $validResponse): array {
    $captured[] = [$url, $method, $headers, $body];
    return ['body' => json_encode($validResponse, JSON_THROW_ON_ERROR), 'status' => 200];
});
$sessionBefore = $_SESSION ?? null;
$sessionStatusBefore = session_status();
$sessionIdBefore = session_id();
$result = $api->authenticate(identityFixture());
userApiAssert($captured[0][0] === 'https://mock.invalid/api/user/365login' && $captured[0][1] === 'POST', 'ERP request URL/method mismatch.');
userApiAssert(in_array('Content-Type: application/x-www-form-urlencoded', $captured[0][2], true), 'ERP Content-Type mismatch.');
userApiAssert(count(array_filter($captured[0][2], static fn(string $h): bool => str_starts_with(strtolower($h), 'authorization:'))) === 0, 'Login request unexpectedly has Authorization.');
$mapped = json_decode($captured[0][3], true, 512, JSON_THROW_ON_ERROR);
$expectedMapped = ['aud'=>'synthetic-audience','iss'=>'https://issuer.invalid/tenant/v2.0','iat'=>1700000000,'nbf'=>1700000000,'exp'=>1700003600,'name'=>'Synthetic User','nonce'=>'synthetic-nonce','oid'=>'synthetic-object-id','preferred_username'=>'synthetic@example.test','tid'=>'synthetic-tenant','ver'=>'2.0','sub'=>'synthetic-subject'];
userApiAssert($mapped === $expectedMapped, 'Mapped payload values, types or allowlist mismatch.');
foreach (['rh', 'sid', 'uti', 'unknown'] as $excluded) {
    userApiAssert(!array_key_exists($excluded, $mapped), 'Excluded claim was forwarded: ' . $excluded);
}
userApiAssert($result->userId() === 'synthetic-user-id' && $result->role() === 'SyntheticRole' && $result->accessToken() === 'synthetic-erp-token', 'Required result getters mismatch.');
userApiAssert($result->bio() === 'Synthetic Staff' && $result->firstName() === 'Test' && $result->lastName() === 'User', 'Optional result getters mismatch.');
userApiAssert(str_contains(print_r($result, true), '[REDACTED]') && !str_contains(print_r($result, true), 'synthetic-erp-token'), 'Debug representation exposed ERP token.');
userApiAssert(($_SESSION ?? null) === $sessionBefore, 'Adapter mutated PHP session state.');
userApiAssert(session_status() === $sessionStatusBefore && session_id() === $sessionIdBefore, 'Adapter changed PHP session status or id.');
userApiAssert(json_encode($result, JSON_THROW_ON_ERROR) === '{}', 'JSON serialization exposed result fields.');
try { serialize($result); throw new RuntimeException('Result serialization unexpectedly succeeded.'); }
catch (LogicException $e) { userApiAssert(!str_contains($e->getMessage(), 'synthetic-erp-token'), 'Serialization exception exposed token.'); }
try { $result->__unserialize([]); throw new RuntimeException('Result unserialization unexpectedly succeeded.'); }
catch (LogicException $e) { userApiAssert(!str_contains($e->getMessage(), 'synthetic-erp-token'), 'Unserialization exception exposed token.'); }
try { unserialize('O:23:"ErpAuthenticationResult":0:{}', ['allowed_classes' => [ErpAuthenticationResult::class]]); throw new RuntimeException('Native unserialize unexpectedly succeeded.'); }
catch (LogicException $e) { userApiAssert(str_contains($e->getMessage(), 'cannot be unserialized'), 'Native unserialize rejection reason mismatch.'); }
foreach ([['', 'r', 't'], ['u', ' ', 't'], ['u', 'r', ' '], ['u', 'r', "bad\ttoken"]] as [$uid, $role, $token]) {
    try { new ErpAuthenticationResult($uid, $role, $token); throw new RuntimeException('Invalid result accepted.'); }
    catch (InvalidArgumentException $e) { userApiAssert(!str_contains($e->getMessage(), 'synthetic-erp-token'), 'Constructor exception exposed token.'); }
}

$noSubBody = null;
$noSubApi = adapter(static function ($url, $method, $headers, $body) use (&$noSubBody): array { $noSubBody = $body; return ['body' => json_encode(['user'=>['id'=>'u','role'=>'r'],'accessToken'=>'t']), 'status'=>200]; });
$noSubApi->authenticate(identityFixture(false));
userApiAssert(!array_key_exists('sub', json_decode($noSubBody, true)), 'Absent sub was synthesized.');

$calls = 0;
$missingIdentityApi = adapter(static function () use (&$calls): array { $calls++; return ['body'=>'{}','status'=>200]; });
$incomplete = new VerifiedMicrosoftIdentity(['aud'=>'x']);
userApiExpect(InvalidArgumentException::class, static fn() => $missingIdentityApi->authenticate($incomplete), 'missing required');
userApiAssert($calls === 0, 'Incomplete identity invoked transport.');
foreach (['aud','iss','iat','nbf','exp','name','nonce','oid','preferred_username','tid','ver'] as $claim) {
    $claims = identityFixture()->verifiedClaims();
    unset($claims[$claim]);
    $claimCalls = 0;
    $claimApi = adapter(static function () use (&$claimCalls): array { $claimCalls++; return ['body'=>'{}','status'=>200]; });
    userApiExpect(InvalidArgumentException::class, static fn() => $claimApi->authenticate(new VerifiedMicrosoftIdentity($claims)), 'missing required');
    userApiAssert($claimCalls === 0, 'Missing required claim invoked ERP transport.');
}
$invalidUtf8 = identityFixture()->verifiedClaims();
$invalidUtf8['name'] = "bad\xB1";
$utf8Calls = 0;
$utf8Api = adapter(static function () use (&$utf8Calls): array { $utf8Calls++; return ['body'=>'{}','status'=>200]; });
userApiExpect(InvalidArgumentException::class, static fn() => $utf8Api->authenticate(new VerifiedMicrosoftIdentity($invalidUtf8)), 'serialize');
userApiAssert($utf8Calls === 0, 'Invalid UTF-8 invoked ERP transport.');

$validVariants = [
    ['user'=>['id'=>'u','role'=>'r'],'accessToken'=>'t'],
    ['user'=>['id'=>'u','role'=>'r','bio'=>null,'firstName'=>null,'lastName'=>null],'accessToken'=>'t','extra'=>'ignored'],
];
foreach ($validVariants as $variant) {
    $variantApi = adapter(static fn() => ['body'=>json_encode($variant, JSON_THROW_ON_ERROR),'status'=>200]);
    $variantResult = $variantApi->authenticate(identityFixture());
    userApiAssert($variantResult->bio() === null && $variantResult->firstName() === null && $variantResult->lastName() === null, 'Optional profile handling mismatch.');
}

$badPayloads = [
    ['user'=>null,'accessToken'=>'t'], ['user'=>'scalar','accessToken'=>'t'], ['user'=>['0'=>'list'],'accessToken'=>'t'],
    ['accessToken'=>'t'], ['user'=>[],'accessToken'=>'t'], ['user'=>['id'=>' ','role'=>'r'],'accessToken'=>'t'],
    ['user'=>['id'=>4,'role'=>'r'],'accessToken'=>'t'], ['user'=>['id'=>'u'],'accessToken'=>'t'], ['user'=>['role'=>'r'],'accessToken'=>'t'],
    ['user'=>['id'=>'u','role'=>' '],'accessToken'=>'t'], ['user'=>['id'=>'u','role'=>false],'accessToken'=>'t'],
    ['user'=>['id'=>'u','role'=>'r']], ['user'=>['id'=>'u','role'=>'r'],'accessToken'=>' '],
    ['user'=>['id'=>'u','role'=>'r'],'accessToken'=>55], ['user'=>['id'=>'u','role'=>'r'],'accessToken'=>"bad\ttoken"],
    ['user'=>['id'=>'u','role'=>'r','bio'=>[]],'accessToken'=>'t'],
    ['user'=>['id'=>'u','role'=>'r','firstName'=>false],'accessToken'=>'t'],
    ['user'=>['id'=>'u','role'=>'r','lastName'=>[]],'accessToken'=>'t'],
    ['user'=>['id'=>'u','role'=>'r'],'accessToken'=>"bad space"], ['user'=>['id'=>'u','role'=>'r'],'accessToken'=>"bad\rtoken"],
    ['user'=>['id'=>'u','role'=>'r'],'accessToken'=>"bad\ntoken"], ['user'=>['id'=>'u','role'=>'r'],'accessToken'=>"bad\0token"],
    ['user'=>['id'=>'u','role'=>'r'],'accessToken'=>"bad\x7ftoken"],
];
foreach ($badPayloads as $payload) {
    $badApi = adapter(static fn() => ['body'=>json_encode($payload, JSON_THROW_ON_ERROR),'status'=>200]);
    userApiExpect(UnexpectedValueException::class, static fn() => $badApi->authenticate(identityFixture()), 'response');
}
$errorShape = adapter(static fn() => ['body'=>json_encode(['error'=>'denied','message'=>'synthetic-response-secret']),'status'=>200]);
userApiExpect(UnexpectedValueException::class, static fn() => $errorShape->authenticate(identityFixture()), 'response');

foreach ([400, 503] as $status) {
    $httpApi = adapter(static fn() => ['body'=>'not-json synthetic-response-secret','status'=>$status]);
userApiExpect(RuntimeException::class, static fn() => $httpApi->authenticate(identityFixture()), (string)$status, ['synthetic-response-secret']);
}
$malformedApi = adapter(static fn() => ['body'=>'{bad synthetic-response-secret','status'=>200]);
userApiExpect(RuntimeException::class, static fn() => $malformedApi->authenticate(identityFixture()), 'JSON', ['synthetic-response-secret']);
$networkCalls = 0;
$networkApi = adapter(static function () use (&$networkCalls): array { $networkCalls++; throw new RuntimeException('synthetic-erp-token synthetic-claims'); });
userApiExpect(RuntimeException::class, static fn() => $networkApi->authenticate(identityFixture()), 'transport failed', ['synthetic-erp-token', 'synthetic-claims']);
userApiAssert($networkCalls === 1, 'ERP login was retried.');

echo "ErpUserApi adapter tests passed.\n";
