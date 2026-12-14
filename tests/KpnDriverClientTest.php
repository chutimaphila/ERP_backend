<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../objects/KpnDriverClient.php';
require_once __DIR__ . '/../config/kpn_driver.php';

function kpnAssert(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

function kpnExpect(string $class, callable $call): void
{
    try { $call(); } catch (Throwable $e) {
        kpnAssert($e instanceof $class, 'Unexpected exception class: ' . get_class($e));
        return;
    }
    throw new RuntimeException('Expected exception was not thrown.');
}

$token = str_repeat('a1B2', 12);
$assertions = 0;

// GET: URL, method, headers (Bearer), no body
$captured = [];
$client = new KpnDriverClient('https://kpn.invalid/api/partner/v1/', $token, 9, static function (...$args) use (&$captured): array {
    $captured[] = $args;
    return ['status' => 200, 'body' => '{"trips":[]}'];
});
$answer = $client->request('GET', '/trips', ['company' => 'SOLSTICE', 'from' => '2026-12-10', 'to' => '2026-12-10']);
kpnAssert($captured[0][0] === 'https://kpn.invalid/api/partner/v1/trips?company=SOLSTICE&from=2026-12-10&to=2026-12-10', 'GET URL is wrong.');
kpnAssert($captured[0][1] === 'GET' && $captured[0][3] === null && $captured[0][4] === 9, 'GET method/body/timeout is wrong.');
kpnAssert(in_array('Authorization: Bearer ' . $token, $captured[0][2], true), 'Bearer token header missing.');
kpnAssert(!in_array('Content-Type: application/json', $captured[0][2], true), 'GET must not send a JSON content type.');
kpnAssert($answer === ['status' => 200, 'data' => ['trips' => []]], 'GET answer is wrong.');
$assertions += 5;

// a query value with spaces/ampersands is encoded, never injected
$client->request('GET', '/trips', ['company' => 'A & B', 'from' => 'x']);
kpnAssert($captured[1][0] === 'https://kpn.invalid/api/partner/v1/trips?company=A%20%26%20B&from=x', 'Query is not encoded.');
$assertions++;

// POST: JSON body (Thai kept), content type
$client->request('POST', '/trips/unlock', [], ['by' => 'สมชาย', 'reason' => null]);
kpnAssert($captured[2][1] === 'POST' && $captured[2][3] === '{"by":"สมชาย","reason":null}', 'POST body is wrong.');
kpnAssert(in_array('Content-Type: application/json', $captured[2][2], true), 'POST content type missing.');
$assertions += 2;

// 4xx business answers come back to the caller
foreach ([404, 409, 422] as $status) {
    $c = new KpnDriverClient('https://kpn.invalid', $token, 5, static function () use ($status): array {
        return ['status' => $status, 'body' => '{"message":"too_old"}'];
    });
    $r = $c->request('POST', '/trips/unlock', [], []);
    kpnAssert($r['status'] === $status && $r['data']['message'] === 'too_old', 'Business error was not passed on.');
    $assertions++;
}

// wrong token, rate limit, server errors, redirects, non-JSON, transport failure → unavailable
foreach ([[401, '{}'], [403, '{}'], [429, '{}'], [500, '{}'], [503, '{}'], [302, '{}'], [200, 'not json'], [200, '"text"']] as [$status, $body]) {
    $c = new KpnDriverClient('https://kpn.invalid', $token, 5, static function () use ($status, $body): array {
        return ['status' => $status, 'body' => $body];
    });
    kpnExpect(KpnDriverUnavailableException::class, static function () use ($c): void { $c->request('GET', '/companies'); });
    $assertions++;
}
$failing = new KpnDriverClient('https://kpn.invalid', $token, 5, static function (): array { throw new RuntimeException('down ' . str_repeat('x', 3)); });
kpnExpect(KpnDriverUnavailableException::class, static function () use ($failing): void { $failing->request('GET', '/companies'); });
$broken = new KpnDriverClient('https://kpn.invalid', $token, 5, static function (): array { return ['status' => '200']; });
kpnExpect(KpnDriverUnavailableException::class, static function () use ($broken): void { $broken->request('GET', '/companies'); });
$assertions += 2;

// the exception never carries the token
try {
    (new KpnDriverClient('https://kpn.invalid', $token, 5, static function (): array { return ['status' => 401, 'body' => '{}']; }))->request('GET', '/companies');
} catch (KpnDriverUnavailableException $e) {
    kpnAssert(strpos($e->getMessage(), $token) === false, 'Exception leaks the token.');
    $assertions++;
}

// only GET/POST and plain paths
kpnExpect(InvalidArgumentException::class, static function () use ($client): void { $client->request('DELETE', '/trips'); });
kpnExpect(InvalidArgumentException::class, static function () use ($client): void { $client->request('GET', 'https://evil.invalid/x'); });
kpnExpect(InvalidArgumentException::class, static function () use ($client): void { $client->request('GET', '/trips?x=1'); });
kpnExpect(InvalidArgumentException::class, static function () use ($client): void { $client->request('GET', '/../admin'); });
$assertions += 4;

// configuration
$saved = $_ENV;
$_ENV['KPN_DRIVER_API_ENABLED'] = 'false';
kpnAssert(!KpnDriverConfig::isEnabled(), 'Disabled flag is ignored.');
unset($_ENV['KPN_DRIVER_API_ENABLED']);
kpnAssert(!KpnDriverConfig::isEnabled(), 'Missing flag must mean disabled.');
$_ENV['KPN_DRIVER_API_ENABLED'] = 'true';
kpnAssert(KpnDriverConfig::isEnabled(), 'Enabled flag is ignored.');
$assertions += 3;

$_ENV['KPN_DRIVER_API_BASE_URL'] = 'https://staging.khungpattana.com/kpndriver/api/partner/v1/';
kpnAssert(KpnDriverConfig::getBaseUrl() === 'https://staging.khungpattana.com/kpndriver/api/partner/v1', 'Valid base URL rejected.');
$assertions++;
foreach (['http://staging.khungpattana.com/x', 'https://user:pw@host.invalid/x', 'https://host.invalid/x?a=1', 'https://host.invalid/x#f', ' https://host.invalid', 'https:///x', ''] as $bad) {
    $_ENV['KPN_DRIVER_API_BASE_URL'] = $bad;
    kpnExpect(InvalidArgumentException::class, static function (): void { KpnDriverConfig::getBaseUrl(); });
    $assertions++;
}
unset($_ENV['KPN_DRIVER_API_BASE_URL']);
kpnExpect(InvalidArgumentException::class, static function (): void { KpnDriverConfig::getBaseUrl(); });

$_ENV['KPN_DRIVER_API_TOKEN'] = $token;
kpnAssert(KpnDriverConfig::getToken() === $token, 'Valid token rejected.');
foreach (['', 'short', str_repeat('a', 31), str_repeat('a', 40) . ' x', str_repeat('a', 513)] as $bad) {
    $_ENV['KPN_DRIVER_API_TOKEN'] = $bad;
    kpnExpect(InvalidArgumentException::class, static function (): void { KpnDriverConfig::getToken(); });
    $assertions++;
}

unset($_ENV['KPN_DRIVER_API_TIMEOUT']);
kpnAssert(KpnDriverConfig::getTimeout() === 15, 'Default timeout is wrong.');
$_ENV['KPN_DRIVER_API_TIMEOUT'] = '30';
kpnAssert(KpnDriverConfig::getTimeout() === 30, 'Timeout is wrong.');
foreach (['0', '100', '-1', '1.5', 'x'] as $bad) {
    $_ENV['KPN_DRIVER_API_TIMEOUT'] = $bad;
    kpnExpect(InvalidArgumentException::class, static function (): void { KpnDriverConfig::getTimeout(); });
    $assertions++;
}
$_ENV = $saved;
$assertions += 4;

echo "KpnDriverClient tests passed ({$assertions} assertions).\n";
