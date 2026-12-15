<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../objects/DriverFieldPolicy.php';

function driverCsvAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$expectedColumns = [
    'employee_type' => ['header' => 'Employee Type', 'field' => 'EMPLOYEE_TYPE'],
    'employee_code' => ['header' => 'Employee Code', 'field' => 'EMPLOYEE_CODE'],
    'title_name' => ['header' => 'Title', 'field' => 'TITLE_NAME'],
    'firstname' => ['header' => 'First Name', 'field' => 'FNAME'],
    'lastname' => ['header' => 'Last Name', 'field' => 'LNAME'],
    'position' => ['header' => 'Position', 'field' => 'POSIT'],
    'license_number' => ['header' => 'Driver License Number', 'field' => 'DRIVER_LC_NO'],
    'license_type' => ['header' => 'Driver License Type', 'field' => 'DRIVER_LC_TYPE'],
    'license_expiry_date' => ['header' => 'Driver License Expiry Date', 'field' => 'DRIVER_LC_EXP'],
    'healthcheckup_date' => ['header' => 'Health Checkup Date', 'field' => 'HEALTHCHECKUP_DATE'],
    'updated_at' => ['header' => 'Updated At', 'field' => 'UDATE'],
    'customer_full_name' => ['header' => 'Customer Name', 'field' => 'CUSTOMER_FULL_NAME'],
    'customer_short_name' => ['header' => 'Customer Short Name', 'field' => 'CUSTOMER_SHORT_NAME'],
    'vehicle_codes' => ['header' => 'Vehicle Codes', 'field' => 'VH_CODE'],
    'vehicle_registration_plates' => ['header' => 'Vehicle Registration Plates', 'field' => 'VH_REGIS_PLATE'],
    'vehicle_registration_provinces' => ['header' => 'Vehicle Registration Provinces', 'field' => 'VH_REGIS_PROVINCE'],
    'vehicle_types' => ['header' => 'Vehicle Types', 'field' => 'VH_TYPE'],
];
$columns = DriverFieldPolicy::csvColumns();
driverCsvAssert($columns === $expectedColumns, 'CSV request keys, source mapping, headers, or order changed.');
driverCsvAssert(array_keys($columns) === array_keys($expectedColumns), 'CSV key order changed.');
driverCsvAssert(DriverFieldPolicy::csvFields() === array_column($columns, 'field'), 'CSV fields and request map diverged.');
driverCsvAssert(count(array_diff(array_column($columns, 'field'), array_merge(DriverFieldPolicy::apiFields(), ['VH_CODE', 'VH_REGIS_PLATE', 'VH_REGIS_PROVINCE', 'VH_TYPE']))) === 0, 'CSV allows a source field outside API/nested vehicle policy.');

$forbidden = [
    'CODE', 'M_CUSTOMER', 'ID', 'RFID', 'RESIGN',
    'HEALTHCHECKUP_NAME', 'TEL', 'ADDRESS', 'CRIMINALRECORD_NAME',
];
foreach ($forbidden as $field) {
    driverCsvAssert(!in_array($field, DriverFieldPolicy::csvFields(), true), 'Forbidden CSV source field: ' . $field);
}
foreach (['udate', 'update_date', 'employee_update_date'] as $unauthorizedKey) {
    driverCsvAssert(!array_key_exists($unauthorizedKey, $columns), 'Unauthorized UDATE alias became exportable: ' . $unauthorizedKey);
}

$row = DriverFieldPolicy::toCsvRow([
    'EMPLOYEE_CODE' => 'T00001',
    'EMPLOYEE_TYPE' => 'Synthetic type',
    'HEALTHCHECKUP_DATE' => null,
    'CODE' => 'synthetic-public-code',
    'M_CUSTOMER' => 'synthetic-customer-code',
    'UDATE' => '2031-02-03 04:05:06',
    'TEL' => 'synthetic-phone-secret',
]);
driverCsvAssert($row['UDATE'] === '2031-02-03 04:05:06', 'UDATE was omitted from CSV row mapping.');
driverCsvAssert(DriverFieldPolicy::csvValue($row['HEALTHCHECKUP_DATE'] ?? null) === '', 'Null CSV value did not become an empty cell.');
driverCsvAssert(DriverFieldPolicy::csvValue('=1+1') === "'=1+1", 'Formula prefix was not escaped.');
driverCsvAssert(DriverFieldPolicy::csvValue("\t@SUM(1)") === "'\t@SUM(1)", 'Whitespace-prefixed formula was not escaped.');
driverCsvAssert(DriverFieldPolicy::csvValue("\x01-1") === "'\x01-1", 'Control-prefixed formula was not escaped.');
driverCsvAssert(DriverFieldPolicy::csvValue('ordinary value') === 'ordinary value', 'Ordinary CSV value was changed.');

$endpoint = file_get_contents(__DIR__ . '/../driver/export.php');
driverCsvAssert(is_string($endpoint), 'Could not read export endpoint source.');
driverCsvAssert(str_contains($endpoint, 'DriverFieldPolicy::csvColumns()'), 'Export endpoint does not use canonical CSV mapping.');
driverCsvAssert(str_contains($endpoint, "[DriverFieldPolicy::class, 'toCsvRow']"), 'Export endpoint does not map rows through the CSV policy.');
driverCsvAssert(strpos($endpoint, "[DriverFieldPolicy::class, 'toCsvRow']") < strpos($endpoint, "header('Content-Type: text/csv; charset=UTF-8')"), 'CSV rows are not validated before successful response headers.');
driverCsvAssert(str_contains($endpoint, 'array_unique($requestedColumns)'), 'Requested-column deduplication is absent.');
driverCsvAssert(str_contains($endpoint, '$requestedColumns = array_keys($exportColumns);'), 'Default CSV columns do not use the approved policy.');
driverCsvAssert(str_contains($endpoint, 'if (!array_key_exists($column, $exportColumns))'), 'Unknown/prohibited CSV keys are not rejected.');
driverCsvAssert(str_contains($endpoint, 'jsonError('), 'CSV validation errors no longer use the existing error response utility.');
driverCsvAssert(str_contains($endpoint, "'Invalid export column.'"), 'Invalid request keys do not follow the HTTP 400 validation path.');
driverCsvAssert(str_contains($endpoint, 'fwrite($output,'), 'UTF-8 BOM output was removed.');
driverCsvAssert(str_contains($endpoint, 'fputcsv($output, $row,'), 'fputcsv output behavior changed.');
driverCsvAssert(str_contains($endpoint, 'driver_information_'), 'CSV filename convention changed.');
driverCsvAssert(str_contains($endpoint, 'Content-Disposition'), 'CSV response headers were removed.');

echo "Driver CSV policy tests passed.\n";
