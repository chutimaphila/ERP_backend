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

$documentRequest = DriverFileRequest::employeeDocument(
    ['employeeCode' => '  001234  ', 'type' => 'criminalrecord'],
    'employeeCode=++001234++&type=criminalrecord'
);
driverFileRequestAssert($documentRequest === ['employeeCode' => '001234', 'type' => 'criminalrecord'], 'Document request fields were not normalized.');
$licenseRequest = DriverFileRequest::employeeDocument(['drivinglicense' => '000123'], 'drivinglicense=000123', 'drivinglicense', 'drivinglicense');
driverFileRequestAssert($licenseRequest === ['employeeCode' => '000123', 'type' => 'drivinglicense'], 'Driving-license route did not preserve EMPLOYEE_CODE as a string.');
$criminalRequest = DriverFileRequest::employeeDocument(['criminalrecord_file' => 'KPN006'], 'criminalrecord_file=KPN006', 'criminalrecord_file', 'criminalrecord');
driverFileRequestAssert($criminalRequest === ['employeeCode' => 'KPN006', 'type' => 'criminalrecord'], 'Criminal-record route did not resolve its fixed document type.');
try {
    DriverFileRequest::employeeDocument(['criminalrecord_file' => 'KPN006'], 'criminalrecord_file=KPN006', 'criminalrecord_file', 'drivinglicense');
    throw new RuntimeException('Fixed document parameter was allowed to select another document type.');
} catch (InvalidArgumentException) {
}
foreach ([
    [['drivinglicense' => '000123', 'extra' => 'x'], 'drivinglicense=000123&extra=x', 'drivinglicense', 'drivinglicense'],
    [['drivinglicense' => '000123'], 'drivinglicense=000123&drivinglicense=000124', 'drivinglicense', 'drivinglicense'],
    [['drivinglicense' => '1234567'], 'drivinglicense=1234567', 'drivinglicense', 'drivinglicense'],
    [['criminalrecord_file' => ['KPN006']], 'criminalrecord_file%5B%5D=KPN006', 'criminalrecord_file', 'criminalrecord'],
] as [$query, $raw, $parameter, $type]) {
    try {
        DriverFileRequest::employeeDocument($query, $raw, $parameter, $type);
        throw new RuntimeException('Invalid fixed document route request was accepted.');
    } catch (InvalidArgumentException) {
    }
}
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
    } catch (InvalidArgumentException) {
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
    } catch (InvalidArgumentException) {
        // Expected rejection.
    }
}

echo "Driver file request tests passed.\n";
