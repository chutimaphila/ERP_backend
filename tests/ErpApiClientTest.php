<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../objects/ErpApiClient.php';

function erpAssert(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

function erpExpect(string $class, callable $call, string $messagePart): void
{
    try { $call(); } catch (Throwable $e) {
        erpAssert($e instanceof $class, 'Unexpected exception class.');
        erpAssert(str_contains($e->getMessage(), $messagePart), 'Unexpected rejection reason.');
        return;
    }
    throw new RuntimeException('Expected exception was not thrown.');
}

function testClient(callable $transport, string $baseUrl = 'https://mock.invalid', int $timeout = 15): ErpApiClient
{
    return new ErpApiClient($transport, $baseUrl, $timeout);
}

function erpHeaders(array $headers, string $name): array
{
    return array_values(array_filter($headers, static fn(string $header): bool => strcasecmp(trim(strtok($header, ':')), $name) === 0));
}

$captured = [];
$transport = static function (...$args) use (&$captured): array {
    $captured[] = $args;
    return ['body' => '{"ok":true}', 'status' => 200];
};
$client = testClient($transport);
$client->get('/api/items');
erpAssert($captured[0][0] === 'https://mock.invalid/api/items' && $captured[0][1] === 'GET' && $captured[0][3] === null, 'GET URL/method/body behavior failed.');
erpAssert(erpHeaders($captured[0][2], 'Authorization') === [], 'GET unexpectedly has Authorization.');
$client->post('/api/items', ['name' => 'fixture'], 'synthetic-token');
erpAssert($captured[1][0] === 'https://mock.invalid/api/items' && $captured[1][1] === 'POST' && $captured[1][3] === '{"name":"fixture"}', 'JSON POST URL/method/serialization changed.');
erpAssert(erpHeaders($captured[1][2], 'Authorization') === ['Authorization: Bearer synthetic-token'], 'Bearer header mismatch or duplicated.');
$raw = "{\"aud\":\"synthetic\",\"note\":\"raw bytes\"}";
$client->postRaw('/api/user/365login', $raw, 'application/x-www-form-urlencoded');
erpAssert($captured[2][0] === 'https://mock.invalid/api/user/365login' && $captured[2][1] === 'POST' && $captured[2][3] === $raw, 'Raw URL/method/body was modified.');
erpAssert(in_array('Content-Type: application/x-www-form-urlencoded', $captured[2][2], true), 'Custom Content-Type missing.');
$client->postRaw('/api/login', '{"ok":true}', 'application/json');
erpAssert($captured[3][3] === '{"ok":true}', 'Raw JSON was double encoded.');
erpAssert($captured[0][4]['verify_peer'] && $captured[0][4]['verify_host'] === 2, 'TLS verification options changed.');
erpAssert($captured[0][4]['follow_redirects'] === false && $captured[0][4]['timeout'] === 15, 'Redirect/request timeout options invalid.');
erpAssert($captured[0][4]['connect_timeout'] === 5, 'Connect timeout is not five seconds.');

erpAssert(ErpApiClient::isValidBaseUrl('https://example.test'), 'Valid HTTPS host rejected.');
erpAssert(ErpApiClient::isValidBaseUrl('https://example.test:8443'), 'Valid HTTPS port rejected.');
foreach (['', 'http://example.test', 'https://user:pass@example.test', 'https://example.test?x=1', 'https://example.test#frag', 'https://example.test:99999', 'https://bad host', "https://example.test\n"] as $base) {
    erpAssert(!ErpApiClient::isValidBaseUrl($base), 'Invalid base URL accepted.');
    try { new ErpApiClient($transport, $base, 15); throw new RuntimeException('Constructor accepted invalid base URL.'); }
    catch (RuntimeException $e) { erpAssert(str_contains($e->getMessage(), 'base URL'), 'Wrong constructor validation failure.'); }
}

$beforeInvalid = count($captured);
erpExpect(InvalidArgumentException::class, static fn() => $client->request('DELETE', '/x'), 'method');
erpExpect(InvalidArgumentException::class, static fn() => $client->request('POST', '/x', null), 'payload');
erpExpect(InvalidArgumentException::class, static fn() => $client->get('/x', ''), 'token');
erpAssert(count($captured) === $beforeInvalid, 'Invalid request invoked transport.');
erpExpect(InvalidArgumentException::class, static fn() => $client->post('/x', ["bad\xB1" => 1]), 'JSON');

foreach (['text/plain', "application/json\r\nX-Evil: 1", "application/json\x01"] as $type) {
    erpExpect(InvalidArgumentException::class, static fn() => $client->postRaw('/x', '{}', $type), 'content type');
}
foreach (['https://evil.test/x', '//evil.test/x', "/bad\\path", "/bad\npath"] as $path) {
    erpExpect(InvalidArgumentException::class, static fn() => $client->get($path), 'endpoint');
}
erpExpect(InvalidArgumentException::class, static fn() => $client->get('/x', "token\r\nX: 1"), 'token');

function exactJson(int $size): string
{
    $prefix = '{"v":"';
    $suffix = '"}';
    $json = $prefix . str_repeat('a', $size - strlen($prefix) - strlen($suffix)) . $suffix;
    erpAssert(strlen($json) === $size && json_decode($json, true) !== null, 'Exact JSON fixture invalid.');
    return $json;
}
foreach ([1048575, 1048576, 1048577] as $size) {
    $fixture = exactJson($size);
    $bounded = testClient(static function ($url, $method, $headers, $body, $options, $write) use ($fixture): array {
        $buffer = '';
        foreach (str_split($fixture, 8192) as $chunk) {
            if (!$write($chunk, $buffer)) { throw new ResponseTooLargeException('mock overflow'); }
        }
        return ['body' => $buffer, 'status' => 200];
    });
    if ($size <= 1048576) {
        erpAssert(is_array($bounded->get('/bounded')), 'At/under-limit valid JSON rejected.');
    } else {
        erpExpect(RuntimeException::class, static fn() => $bounded->get('/bounded'), 'size');
    }
}

$priorBytes = str_repeat('p', 1048570);
$overflowClient = testClient(static function ($url, $method, $headers, $body, $options, $write) use ($priorBytes): array {
    $buffer = '';
    erpAssert($write($priorBytes, $buffer), 'Initial response chunk rejected.');
    $before = $buffer;
    erpAssert(!$write('12345678', $buffer), 'Cumulative overflow was accepted.');
    erpAssert($buffer === $before, 'Rejected chunk changed accumulated response bytes.');
    throw new ResponseTooLargeException('synthetic oversize marker');
});
erpExpect(RuntimeException::class, static fn() => $overflowClient->get('/overflow'), 'size');

$oversizedMock = testClient(static fn() => ['body' => exactJson(1048577), 'status' => 200]);
erpExpect(RuntimeException::class, static fn() => $oversizedMock->get('/oversized'), 'size');

$statusClient = testClient(static fn() => ['body' => '<not-json>synthetic-body', 'status' => 503]);
erpExpect(RuntimeException::class, static fn() => $statusClient->get('/error'), '503');
$jsonClient = testClient(static fn() => ['body' => 'null', 'status' => 200]);
erpExpect(RuntimeException::class, static fn() => $jsonClient->get('/null'), 'format');
$scalarClient = testClient(static fn() => ['body' => '42', 'status' => 200]);
erpExpect(RuntimeException::class, static fn() => $scalarClient->get('/scalar'), 'format');
$malformedClient = testClient(static fn() => ['body' => '{bad synthetic-response-secret', 'status' => 200]);
try { $malformedClient->get('/malformed'); throw new RuntimeException('Expected malformed response rejection.'); }
catch (RuntimeException $e) {
    erpAssert(str_contains($e->getMessage(), 'JSON'), 'Malformed response reason missing.');
    erpAssert(!str_contains($e->getMessage(), 'synthetic-response-secret'), 'Malformed response marker leaked.');
    erpAssert($e->getPrevious() === null, 'Malformed response exception chain was not sanitized.');
}
$http4xx = testClient(static fn() => ['body' => '{invalid synthetic-response-secret', 'status' => 401]);
erpExpect(RuntimeException::class, static fn() => $http4xx->get('/4xx'), '401');
$calls = 0;
$networkClient = testClient(static function () use (&$calls): array { $calls++; throw new RuntimeException('synthetic-access-secret synthetic-body-secret'); });
try { $networkClient->post('/network', ['secret' => 'synthetic-body-secret'], 'synthetic-access-secret'); throw new RuntimeException('Network mock did not throw.'); }
catch (RuntimeException $e) {
    erpAssert(str_contains($e->getMessage(), 'transport failed'), 'Expected network failure reason missing.');
    erpAssert(!str_contains($e->getMessage(), 'synthetic-access-secret') && !str_contains($e->getMessage(), 'synthetic-body-secret'), 'Sensitive data leaked in exception.');
    erpAssert($e->getPrevious() === null, 'Sensitive transport exception chain preserved.');
}
erpAssert($calls === 1, 'POST transport retried automatically.');

$invalidShapes = [static fn() => ['body' => [], 'status' => 200], static fn() => ['body' => '{}', 'status' => '200'], static fn() => null];
foreach ($invalidShapes as $shape) {
    $badTransport = testClient(static fn() => $shape());
    erpExpect(RuntimeException::class, static fn() => $badTransport->get('/invalid-transport'), 'transport');
}
echo "ErpApiClient transport tests passed.\n";
