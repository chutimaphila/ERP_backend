<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/DriverFieldPolicy.php';

function fieldPolicyAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function fieldPolicyRejects(callable $action, array $forbiddenMessages = []): void
{
    try {
        $action();
    } catch (InvalidArgumentException $exception) {
        foreach ($forbiddenMessages as $forbidden) {
            fieldPolicyAssert(
                !str_contains($exception->getMessage(), $forbidden),
                'Identifier validation exposed row data.'
            );
        }
        return;
    }

    throw new RuntimeException('Expected identifier validation to fail.');
}

$expectedApiFields = [
    'CODE', 'EMPLOYEE_CODE', 'TITLE_NAME', 'FNAME', 'LNAME',
    'EMPLOYEE_TYPE', 'POSIT', 'DRIVER_LC_NO', 'DRIVER_LC_TYPE',
    'DRIVER_LC_EXP', 'HEALTHCHECKUP_DATE', 'M_CUSTOMER', 'UDATE',
    'CUSTOMER_FULL_NAME', 'CUSTOMER_SHORT_NAME', 'vehicles',
];
$expectedCsvFields = [
    'EMPLOYEE_TYPE', 'EMPLOYEE_CODE', 'TITLE_NAME', 'FNAME', 'LNAME',
    'POSIT', 'DRIVER_LC_NO', 'DRIVER_LC_TYPE', 'DRIVER_LC_EXP',
    'HEALTHCHECKUP_DATE', 'UDATE', 'CUSTOMER_FULL_NAME',
    'CUSTOMER_SHORT_NAME', 'VH_CODE', 'VH_REGIS_PLATE',
    'VH_REGIS_PROVINCE', 'VH_TYPE',
];
$prohibitedFields = [
    'ID', 'RFID', 'EnglishTitlename', 'EnglishFirstname',
    'EnglishLastname', 'REGISTOR', 'IDCARD_EXP', 'TEL', 'ADDRESS',
    'DISTRICTS', 'AMPHURES', 'PROVINCES', 'ZIPCODE', 'DRIVER_LC_ISSUE',
    'DRIVER_LC_ISSUE_LOCA', 'CRIMINALRECORD_NAME', 'PROFILEIMAGE_NAME',
    'IDCARD_NAME', 'DRIVINGLICENSE_NAME', 'RESIGN', 'HEALTHCHECKUP_NAME',
];

fieldPolicyAssert(DriverFieldPolicy::apiFields() === $expectedApiFields, 'API field allowlist mismatch.');
fieldPolicyAssert(DriverFieldPolicy::csvFields() === $expectedCsvFields, 'CSV field allowlist mismatch.');
fieldPolicyAssert(
    count(array_diff(DriverFieldPolicy::csvFields(), array_merge(
        DriverFieldPolicy::apiFields(), ['VH_CODE', 'VH_REGIS_PLATE', 'VH_REGIS_PROVINCE', 'VH_TYPE']
    ))) === 0 && count(DriverFieldPolicy::csvFields()) > count(DriverFieldPolicy::apiFields()) - 1,
    'CSV fields must use only approved API or nested vehicle fields.'
);

$fixture = [
    'CODE' => 'opaque-ERP_identifier-01',
    'EMPLOYEE_CODE' => 'T00001',
    'TITLE_NAME' => 'Synthetic title',
    'FNAME' => 'Synthetic first',
    'LNAME' => 'Synthetic last',
    'EMPLOYEE_TYPE' => 'Synthetic type',
    'POSIT' => 'Driver',
    'DRIVER_LC_NO' => 'SYNTHETIC-LICENSE',
    'DRIVER_LC_TYPE' => null,
    'DRIVER_LC_EXP' => '2030-01-01',
    'HEALTHCHECKUP_DATE' => null,
    'M_CUSTOMER' => 'SYN01',
    'UDATE' => '2031-02-03 04:05:06',
    'ID' => 'synthetic-internal-id',
    'TEL' => 'synthetic-phone-secret',
    'RESIGN' => null,
    'HEALTHCHECKUP_NAME' => 'synthetic-document-reference',
    'EXTRA_FIELD' => 'synthetic-extra-secret',
];
$original = $fixture;
$apiRow = DriverFieldPolicy::toApiResponse($fixture);
fieldPolicyAssert(array_keys($apiRow) === $expectedApiFields, 'API mapper returned an unexpected field set.');
fieldPolicyAssert($apiRow['CODE'] === $fixture['CODE'], 'CODE was transformed.');
fieldPolicyAssert($apiRow['EMPLOYEE_CODE'] === $fixture['EMPLOYEE_CODE'], 'EMPLOYEE_CODE was transformed.');
fieldPolicyAssert($apiRow['CODE'] !== $apiRow['EMPLOYEE_CODE'], 'Identifiers were conflated.');
fieldPolicyAssert($apiRow['DRIVER_LC_TYPE'] === null, 'Explicit null was not preserved.');
fieldPolicyAssert($apiRow['HEALTHCHECKUP_DATE'] === null, 'Explicit health date null was not preserved.');
fieldPolicyAssert($apiRow['UDATE'] === '2031-02-03 04:05:06', 'UDATE source value was changed.');
fieldPolicyAssert($fixture === $original, 'API mapping mutated its input.');

foreach ($prohibitedFields as $field) {
    fieldPolicyAssert(!array_key_exists($field, $apiRow), 'Prohibited field exposed: ' . $field);
}
fieldPolicyAssert(!array_key_exists('EXTRA_FIELD', $apiRow), 'Unknown API field was exposed.');

$csvRow = DriverFieldPolicy::toCsvRow($fixture);
fieldPolicyAssert(array_keys($csvRow) === $expectedCsvFields, 'CSV mapper returned an unexpected source-field set.');
fieldPolicyAssert(!array_key_exists('CODE', $csvRow), 'CODE was included in CSV.');
fieldPolicyAssert(!array_key_exists('M_CUSTOMER', $csvRow), 'M_CUSTOMER was included in CSV.');
fieldPolicyAssert($csvRow['DRIVER_LC_TYPE'] === null, 'CSV mapping did not preserve null.');
fieldPolicyAssert($csvRow['UDATE'] === '2031-02-03 04:05:06', 'UDATE was omitted from CSV row mapping.');
fieldPolicyAssert($fixture === $original, 'CSV mapping mutated its input.');

$missingOptional = DriverFieldPolicy::toApiResponse([
    'CODE' => 'synthetic-code',
    'EMPLOYEE_CODE' => 'synthetic-employee-code',
]);
fieldPolicyAssert($missingOptional['TITLE_NAME'] === null, 'Missing optional API field did not map to null.');
fieldPolicyAssert($missingOptional['UDATE'] === null, 'Missing UDATE did not follow optional-field null semantics.');
$nullUdateRow = DriverFieldPolicy::toApiResponse([
    'CODE' => 'synthetic-code-null-date',
    'EMPLOYEE_CODE' => 'synthetic-employee-null-date',
    'UDATE' => null,
]);
fieldPolicyAssert($nullUdateRow['UDATE'] === null, 'Explicit null UDATE was not preserved.');
$hexCodeRow = DriverFieldPolicy::toApiResponse([
    'CODE' => '0123456789abcdef0123456789abcdef',
    'EMPLOYEE_CODE' => 'T00002',
]);
fieldPolicyAssert($hexCodeRow['CODE'] === '0123456789abcdef0123456789abcdef', 'Existing 32-character hexadecimal identifier was rejected or changed.');

$searchEndpoint = file_get_contents(__DIR__ . '/../driver/read.php');
$detailEndpoint = file_get_contents(__DIR__ . '/../driver/get.php');
fieldPolicyAssert(is_string($searchEndpoint) && is_string($detailEndpoint), 'Could not inspect API endpoint sources.');
fieldPolicyAssert(str_contains($searchEndpoint, "[DriverFieldPolicy::class, 'toApiResponse']"), 'Driver read endpoint does not apply the response allowlist.');
fieldPolicyAssert(str_contains($detailEndpoint, 'DriverFieldPolicy::toApiResponse($result)'), 'Detail endpoint does not apply the response allowlist.');
fieldPolicyAssert(str_contains($searchEndpoint, "'data' => \$drivers"), 'Driver read success envelope data key changed.');
fieldPolicyAssert(str_contains($searchEndpoint, "'Unable to retrieve driver information.'"), 'Driver read error response is not generic.');
fieldPolicyAssert(!str_contains($searchEndpoint, "sendResponse(500, 'error', \$e->getMessage())"), 'Driver read response exposes raw exception messages.');

$invalidCodes = [null, '', '   ', str_repeat('a', 65), 'bad/synthetic-sensitive-marker', []];
foreach ($invalidCodes as $invalidCode) {
    $row = ['CODE' => $invalidCode, 'EMPLOYEE_CODE' => 'T00001'];
    fieldPolicyRejects(
        static fn() => DriverFieldPolicy::toApiResponse($row),
        ['synthetic-sensitive-marker', 'bad/']
    );
}
fieldPolicyRejects(static fn() => DriverFieldPolicy::toApiResponse(['EMPLOYEE_CODE' => 'T00001']));

foreach ([null, '', '   ', []] as $invalidEmployeeCode) {
    fieldPolicyRejects(static fn() => DriverFieldPolicy::toApiResponse([
        'CODE' => 'synthetic-code',
        'EMPLOYEE_CODE' => $invalidEmployeeCode,
    ]));
    fieldPolicyRejects(static fn() => DriverFieldPolicy::toCsvRow([
        'EMPLOYEE_CODE' => $invalidEmployeeCode,
    ]));
}
fieldPolicyRejects(static fn() => DriverFieldPolicy::toCsvRow([]));

echo "Driver field policy tests passed.\n";
