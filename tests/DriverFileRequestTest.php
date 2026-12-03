<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/DriverFileRequest.php';

function driverFileRequestAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

driverFileRequestAssert(DriverFileRequest::code(['code' => '000123'], 'code=000123') === '000123', 'Canonical CODE or leading zeros changed.');
driverFileRequestAssert(DriverFileRequest::code(['code' => 'A-B_1'], 'code=A-B_1') === 'A-B_1', 'Canonical CODE was rejected.');
driverFileRequestAssert(DriverFileRequest::code(['code' => 'A-B_1'], 'code=A%2DB_1') === 'A-B_1', 'Encoded CODE value was rejected.');
driverFileRequestAssert(DriverFileRequest::code(['profile' => '000123'], 'profile=000123', ['profile']) === '000123', 'Profile parameter or leading zeros changed.');
driverFileRequestAssert(DriverFileRequest::code(['healthcheck_file' => 'A-B_1'], 'healthcheck_file=A-B_1', ['healthcheck_file']) === 'A-B_1', 'Health-check parameter was rejected.');

$invalid = [
    [['code' => 'second'], 'code=first&code=second'],
    [['code' => 'A'], '%63ode=A'],
    [['co_de' => 'A'], 'co.de=A'],
    [['co_de' => 'A'], 'co+de=A'],
    [['code ' => 'A'], 'code+=A'],
    [['code' => ['A']], 'code%5B%5D=A'],
    [['code' => 'A', 'other' => 'B'], 'code=A&other=B'],
    [['code' => 'A'], 'code=A&'],
    [['code' => '../A'], 'code=..%2FA'],
    [['code' => ''], 'code='],
];
foreach ($invalid as [$query, $raw]) {
    try {
        DriverFileRequest::code($query, $raw);
        throw new RuntimeException('Invalid or ambiguous file request was accepted.');
    } catch (InvalidArgumentException) {
        // Expected rejection.
    }
}

echo "Driver file request tests passed.\n";
