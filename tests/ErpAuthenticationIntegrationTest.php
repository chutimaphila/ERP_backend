<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../objects/MicrosoftIdTokenValidator.php';
require_once __DIR__ . '/../objects/ErpUserApi.php';

function integrationAssert(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

function integrationExpect(string $class, callable $call, string $reason, array $markers = []): void
{
    try { $call(); } catch (Throwable $e) {
        integrationAssert($e instanceof $class, 'Unexpected integration exception class: ' . get_class($e));
        integrationAssert($reason === '' || strpos(strtolower($e->getMessage()), strtolower($reason)) !== false, 'Unexpected integration rejection: ' . get_class($e));
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            foreach ($markers as $marker) { integrationAssert(strpos($current->getMessage(), $marker) === false, 'Sensitive integration marker leaked.'); }
        }
        return;
    }
    throw new RuntimeException('Expected integration failure was not thrown.');
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-integration-' . bin2hex(random_bytes(12));
if (!mkdir($root, 0700) || !is_dir($root)) { throw new RuntimeException('Unable to create integration fixture directory.'); }
$beforeSession = $_SESSION ?? null;
$beforeStatus = session_status();
$beforeId = session_id();
try {
    $key = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA, 'private_key_bits'=>2048]);
    if ($key === false) { throw new RuntimeException('Synthetic RSA key generation failed.'); }
    $details = openssl_pkey_get_details($key);
    if (!is_array($details) || !isset($details['rsa']['n'], $details['rsa']['e'])) { throw new RuntimeException('Synthetic RSA public key unavailable.'); }
    $b64u = static fn(string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
    $kid = 'integration-key';
    $jwks = ['keys'=>[['kty'=>'RSA','kid'=>$kid,'use'=>'sig','alg'=>'RS256','n'=>$b64u($details['rsa']['n']),'e'=>$b64u($details['rsa']['e'])]]];
    $now = 1700000000;
    $claims = ['iss'=>'https://issuer.invalid/synthetic-tenant/v2.0','aud'=>'synthetic-client','tid'=>'synthetic-tenant','ver'=>'2.0','iat'=>$now,'nbf'=>$now,'exp'=>$now+600,'nonce'=>'synthetic-nonce','oid'=>'synthetic-oid','preferred_username'=>'synthetic@example.test','name'=>'Synthetic Person','sub'=>'synthetic-sub','unknown'=>'must-not-forward'];
    $privatePem = '';
    if (!openssl_pkey_export($key, $privatePem)) { throw new RuntimeException('Synthetic RSA private key export failed.'); }
    $sign = static function (array $payload, $signingKey) use ($kid, $b64u): string {
        $header = $b64u(json_encode(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => $kid], JSON_THROW_ON_ERROR));
        $body = $b64u(json_encode($payload, JSON_THROW_ON_ERROR));
        $input = $header . '.' . $body;
        if (!openssl_sign($input, $signature, $signingKey, OPENSSL_ALGO_SHA256) || !is_string($signature)) {
            throw new RuntimeException('Synthetic JWT signing failed.');
        }
        return $input . '.' . $b64u($signature);
    };
    $token = $sign($claims, $privatePem);
    $provider = new MicrosoftJwksProvider('https://jwks.invalid/keys', $root . DIRECTORY_SEPARATOR . 'jwks', 3600, 60, 2, 65536, static fn() => json_encode($jwks, JSON_THROW_ON_ERROR));
    $validator = new MicrosoftIdTokenValidator($claims['iss'], $claims['aud'], $claims['tid'], $provider, 60, 16384, static fn(): int => $now);

    $erpCalls = 0;
    $captured = null;
    $erp = new ErpUserApi(new ErpApiClient(static function ($url,$method,$headers,$body) use (&$erpCalls,&$captured): array {
        $erpCalls++; $captured=[$url,$method,$headers,$body];
        return ['body'=>json_encode(['user'=>['id'=>'synthetic-erp-user','role'=>'SyntheticRole'],'accessToken'=>'synthetic-erp-token'],JSON_THROW_ON_ERROR),'status'=>200];
    }, 'https://mock.invalid', 15));
    $identity = $validator->validate($token);
    $result = $erp->authenticate($identity);
    integrationAssert($result->userId()==='synthetic-erp-user' && $result->accessToken()==='synthetic-erp-token','End-to-end success result mismatch.');
    integrationAssert($erpCalls===1 && $captured[0]==='https://mock.invalid/api/user/365login' && $captured[1]==='POST','ERP request count/URL/method mismatch.');
    integrationAssert(in_array('Content-Type: application/x-www-form-urlencoded',$captured[2],true),'ERP Content-Type mismatch.');
    integrationAssert(count(array_filter($captured[2],static fn($h)=>strpos(strtolower($h),'authorization:')===0) )===0,'Unexpected ERP Authorization header.');
    $mapped=json_decode($captured[3],true,512,JSON_THROW_ON_ERROR);
    $expectedMapped=['aud'=>'synthetic-client','iss'=>$claims['iss'],'iat'=>$now,'nbf'=>$now,'exp'=>$now+600,'name'=>'Synthetic Person','nonce'=>'synthetic-nonce','oid'=>'synthetic-oid','preferred_username'=>'synthetic@example.test','tid'=>'synthetic-tenant','ver'=>'2.0','sub'=>'synthetic-sub'];
    integrationAssert($mapped===$expectedMapped,'Complete mapped claims or types differ.');
    integrationAssert(strpos($captured[3],$token)===false && !in_array($token,$captured[2],true),'Raw JWT forwarded to ERP.');
    integrationAssert($result->userId()==='synthetic-erp-user' && $result->role()==='SyntheticRole' && $result->accessToken()==='synthetic-erp-token','Result getters mismatch.');
    integrationAssert(($_SESSION??null)===$beforeSession && session_status()===$beforeStatus && session_id()===$beforeId,'Integration modified PHP session.');

    $withoutSub=$claims; unset($withoutSub['sub']);
    $tokenWithoutSub=$sign($withoutSub,$privatePem);
    $identityWithoutSub=$validator->validate($tokenWithoutSub);
    $subCapture=null; $subCalls=0;
    $subAdapter=new ErpUserApi(new ErpApiClient(static function($url,$method,$headers,$body) use (&$subCapture,&$subCalls):array{$subCalls++;$subCapture=$body;return ['body'=>'{"user":{"id":"u","role":"r"},"accessToken":"t"}','status'=>200];},'https://mock.invalid',15));
    $subResult=$subAdapter->authenticate($identityWithoutSub);
    integrationAssert(!array_key_exists('sub',json_decode($subCapture,true)) && $subCalls===1 && $subResult->userId()==='u','Optional sub absence integration failed.');

    $invalidTokens = [];
    $secondaryKey = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
    if ($secondaryKey === false) { throw new RuntimeException('Secondary synthetic RSA key generation failed.'); }
    $invalidTokens['signature'] = $sign($claims, $secondaryKey);
    foreach (['iss'=>'wrong-issuer','aud'=>'wrong-audience','tid'=>'wrong-tenant'] as $field=>$bad) { $copy=$claims; $copy[$field]=$bad; $invalidTokens[$field]=$sign($copy,$privatePem); }
    $copy=$claims; $copy['iat']=$now-600; $copy['nbf']=$now-600; $copy['exp']=$now-61; $invalidTokens['expired']=$sign($copy,$privatePem);
    $copy=$claims; $copy['nbf']=$now+600; $copy['exp']=$now+1200; $invalidTokens['future-nbf']=$sign($copy,$privatePem);
    $copy=$claims; unset($copy['nonce']); $invalidTokens['nonce']=$sign($copy,$privatePem);
    $copy=$claims; $copy['nonce']=17; $invalidTokens['nonce-type']=$sign($copy,$privatePem);
    $copy=$claims; unset($copy['name']); $invalidTokens['required-claim']=$sign($copy,$privatePem);
    foreach ($invalidTokens as $case=>$badToken) {
        $count=$erpCalls;
        $pipeline = static function () use ($validator,$erp,$badToken) { return $erp->authenticate($validator->validate($badToken)); };
        $expectedClass = $case === 'signature' ? MiladRahimi\Jwt\Exceptions\InvalidSignatureException::class : UnexpectedValueException::class;
        $reason = $case === 'signature' ? '' : ($case==='expired' || $case==='future-nbf' ? 'timestamps' : ($case==='nonce-type' || $case==='required-claim' || $case==='nonce' ? 'claim' : 'claims'));
        integrationExpect($expectedClass,$pipeline,$reason);
        integrationAssert($erpCalls===$count,'Invalid Microsoft token reached ERP: '.$case);
    }
    $unknownProvider = new MicrosoftJwksProvider('https://jwks.invalid/other', $root . DIRECTORY_SEPARATOR . 'unknown', 3600, 60, 2, 65536, static fn()=>json_encode(['keys'=>[]],JSON_THROW_ON_ERROR));
    $unknownValidator = new MicrosoftIdTokenValidator($claims['iss'],$claims['aud'],$claims['tid'],$unknownProvider,60,16384,static fn():int=>$now);
    $count=$erpCalls;
    integrationExpect(UnexpectedValueException::class,static fn()=>$erp->authenticate($unknownValidator->validate($token)),'signing key');
    integrationAssert($erpCalls===$count,'Unavailable signing key reached ERP.');

    foreach ([
        ['transport', static function (): array { throw new RuntimeException('synthetic-erp-token synthetic-claims synthetic-body-marker'); }],
        ['http4xx', static fn()=>['body'=>'synthetic-body-marker','status'=>401]],
        ['http5xx', static fn()=>['body'=>'synthetic-body-marker','status'=>502]],
        ['malformed', static fn()=>['body'=>'not-json synthetic-body-marker','status'=>200]],
        ['schema', static fn()=>['body'=>'{}','status'=>200]],
    ] as [$failureName,$failure]) {
        $failureCalls=0;
        $failureAdapter=new ErpUserApi(new ErpApiClient(static function() use (&$failureCalls,$failure):array{$failureCalls++;return $failure();},'https://mock.invalid',15));
        $sessionSnapshot=$_SESSION??null; $statusSnapshot=session_status(); $idSnapshot=session_id();
        $failureClass = $failureName === 'schema' ? UnexpectedValueException::class : RuntimeException::class;
        if ($failureName === 'transport') { $failureReason = 'transport failed'; }
        elseif ($failureName === 'http4xx') { $failureReason = '401'; }
        elseif ($failureName === 'http5xx') { $failureReason = '502'; }
        elseif ($failureName === 'malformed') { $failureReason = 'JSON'; }
        else { $failureReason = 'response'; }
        integrationExpect($failureClass,static fn()=>$failureAdapter->authenticate($identity),$failureReason,['synthetic-erp-token','synthetic-claims','synthetic-body-marker']);
        integrationAssert($failureCalls===1,'ERP failure caused retry or wrong call count.');
        integrationAssert(($_SESSION??null)===$sessionSnapshot && session_status()===$statusSnapshot && session_id()===$idSnapshot,'ERP failure modified PHP session.');
    }
    echo "ErpAuthenticationIntegration tests passed. ERP success calls: 1; invalid Microsoft tokens blocked before ERP.\n";
} finally {
    $cleanupFailure = null;
    $rootReal = realpath($root);
    if (!is_string($rootReal) || is_link($root)) {
        $cleanupFailure = new RuntimeException('Integration fixture root safety check failed.');
    } else {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($rootReal, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $entry) {
            $path = $entry->getPathname();
            if ($entry->isLink()) { $ok = unlink($path); }
            elseif ($entry->isDir()) { $ok = rmdir($path); }
            else { $ok = unlink($path); }
            if (!$ok) { $cleanupFailure = new RuntimeException('Integration fixture cleanup failed.'); break; }
        }
        if ($cleanupFailure === null && !rmdir($rootReal)) { $cleanupFailure = new RuntimeException('Integration fixture root cleanup failed.'); }
    }
    if ($cleanupFailure !== null && !isset($mainFailure)) { throw $cleanupFailure; }
}
