<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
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
driverFileRequestAssert(
    DriverFileRequest::databaseReference(
        ['idcard' => 'ID-card ref/+ ไทย'],
        'idcard=ID-card%20ref%2F%2B%20%E0%B9%84%E0%B8%97%E0%B8%A2',
        'idcard'
    ) === 'ID-card ref/+ ไทย',
    'Database document reference was changed during request parsing.'
);

$documentRequest = DriverFileRequest::employeeDocument(
    ['employeeCode' => '  001234  ', 'type' => 'criminalrecord'],
    'employeeCode=++001234++&type=criminalrecord'
);
driverFileRequestAssert($documentRequest === ['employeeCode' => '001234', 'type' => 'criminalrecord'], 'Document request fields were not normalized.');
driverFileRequestAssert(DriverFileRequest::employeeDocument(['employeeCode' => '000123', 'type' => 'drivinglicense'], 'employeeCode=000123&type=drivinglicense') === ['employeeCode' => '000123', 'type' => 'drivinglicense'], 'Driving-license document lookup did not preserve the employee code string.');
driverFileRequestAssert(DriverFileRequest::employeeDocument(['employeeCode' => 'KPN006', 'type' => 'criminalrecord'], 'employeeCode=KPN006&type=criminalrecord') === ['employeeCode' => 'KPN006', 'type' => 'criminalrecord'], 'Criminal-record document lookup did not accept its generic route contract.');
driverFileRequestAssert(DriverFileRequest::employeeDocument(['employeeCode' => '000123', 'type' => 'idcard'], 'employeeCode=000123&type=idcard') === ['employeeCode' => '000123', 'type' => 'idcard'], 'ID-card document lookup did not preserve the employee code string.');
foreach ([
    [[], ''],
    [['employeeCode' => '001234', 'type' => 'criminalrecord'], 'employeeCode=001234&employeeCode=002345&type=criminalrecord'],
    [['employeeCode' => '001234', 'type' => 'criminalrecord'], 'employeeCode=001234&type=criminalrecord&extra=x'],
    [['employeeCode' => '1234567', 'type' => 'criminalrecord'], 'employeeCode=1234567&type=criminalrecord'],
    [['employeeCode' => "bad\ncode", 'type' => 'criminalrecord'], 'employeeCode=bad%0Acode&type=criminalrecord'],
    [['employeeCode' => "\xFF", 'type' => 'criminalrecord'], 'employeeCode=%FF&type=criminalrecord'],
    [['employeeCode' => '001234', 'type' => 'unknown'], 'employeeCode=001234&type=unknown'],
    [['employeeCode' => ['001234'], 'type' => 'criminalrecord'], 'employeeCode%5B%5D=001234&type=criminalrecord'],
] as [$query, $raw]) {
    try {
        DriverFileRequest::employeeDocument($query, $raw);
        throw new RuntimeException('Invalid employee document request was accepted.');
    } catch (InvalidArgumentException $exception) {
    }
}

foreach ([
    [['profile' => 'ref', 'extra' => 'x'], 'profile=ref&extra=x', 'profile'],
    [['profile' => 'ref'], 'profile=ref&profile=ref2', 'profile'],
    [['idcard' => ['ref']], 'idcard%5B%5D=ref', 'idcard'],
    [['idcard' => str_repeat('x', 101)], 'idcard=' . str_repeat('x', 101), 'idcard'],
    [['idcard' => "bad\nref"], 'idcard=bad%0Aref', 'idcard'],
    [['idcard' => "\xFF"], 'idcard=%FF', 'idcard'],
] as [$query, $raw, $parameter]) {
    try {
        DriverFileRequest::databaseReference($query, $raw, $parameter);
        throw new RuntimeException('Invalid document reference request was accepted.');
    } catch (InvalidArgumentException $exception) {
    }
}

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
    } catch (InvalidArgumentException $exception) {
        // Expected rejection.
    }
}

echo "Driver file request tests passed.\n";
