<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database_config.php';
$configuration = DatabaseConfig::fromEnvironment();
if ($configuration->host() !== '127.0.0.1' || $configuration->port() !== 3307) {
    throw new RuntimeException('Local integration stopped: configured database endpoint is not the approved loopback target.');
}

require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/VehicleInformationRepository.php';
$admin = Database::connect('kpattgroup_admin');
$adminIdentity = $admin->query('SELECT DATABASE() AS db_name, @@port AS db_port')->fetch(PDO::FETCH_ASSOC);
if (($adminIdentity['db_name'] ?? null) !== 'kpattgroup_admin' || (int) ($adminIdentity['db_port'] ?? 0) !== 3307) {
    throw new RuntimeException('Local integration stopped: connected vehicle database identity did not match the approved target.');
}
$customer = Database::connect('kpattgroup_mk');
$customerIdentity = $customer->query('SELECT DATABASE() AS db_name, @@port AS db_port')->fetch(PDO::FETCH_ASSOC);
if (($customerIdentity['db_name'] ?? null) !== 'kpattgroup_mk' || (int) ($customerIdentity['db_port'] ?? 0) !== 3307) {
    throw new RuntimeException('Local integration stopped: connected customer database identity did not match the approved target.');
}
$vehicleSchemaStatement = $admin->prepare(
    'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table'
);
$vehicleSchemaStatement->bindValue(':schema', 'kpattgroup_admin', PDO::PARAM_STR);
$vehicleSchemaStatement->bindValue(':table', 'vehicles_data', PDO::PARAM_STR);
$vehicleSchemaStatement->execute();
$vehicleColumns = array_map('strval', $vehicleSchemaStatement->fetchAll(PDO::FETCH_COLUMN));
$requiredVehicleColumns = [
    'ID', 'VH_CODE', 'VH_TYPE', 'VH_REGIS_PLATE', 'VH_REGIS_PROVINCE', 'TAX_EXP_DATE', 'ACT_EXP_DATE', 'INRC_EXP_DATE', 'VH_GPS',
    'OWNER_NAME', 'DRIVER_NAME', 'M_CUSTOMER', 'UDATE', 'VH_REGIS_FILENAME', 'INRC_FILENAME', 'ACT_FILENAME', 'TAX_FILENAME',
];
$missingVehicleColumns = array_values(array_diff($requiredVehicleColumns, $vehicleColumns));
if ($missingVehicleColumns !== []) {
    throw new RuntimeException('Local integration stopped: the connected vehicle schema is missing required columns.');
}
$customerSchemaStatement = $customer->prepare(
    'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table'
);
$customerSchemaStatement->bindValue(':schema', 'kpattgroup_mk', PDO::PARAM_STR);
$customerSchemaStatement->bindValue(':table', 'customer_data', PDO::PARAM_STR);
$customerSchemaStatement->execute();
$customerColumns = array_map('strval', $customerSchemaStatement->fetchAll(PDO::FETCH_COLUMN));
if (array_diff(['CODE', 'SHORT_NAME'], $customerColumns) !== []) {
    throw new RuntimeException('Local integration stopped: the connected customer schema is missing required lookup columns.');
}

$repository = new VehicleInformationRepository($admin, $customer);
$all = $repository->search([], 1, 1000);
localVehicleAssert($all['total'] === count($all['data']), 'Unfiltered total differs from the fetched Local vehicle scope.');
$ids = array_column($all['data'], 'ID');
localVehicleAssert(count($ids) === count(array_unique($ids)), 'Vehicle IDs are not unique in the Local result.');
localVehicleAssert($ids === array_values(array_unique($ids)), 'Vehicle rows are not deterministically ordered by ID.');
$vehicleCodeCounts = [];
$blankVehicleCodeCount = 0;
foreach ($all['data'] as $row) {
    $code = trim((string) ($row['VH_CODE'] ?? ''));
    if ($code === '') $blankVehicleCodeCount++;
    else $vehicleCodeCounts[$code] = ($vehicleCodeCounts[$code] ?? 0) + 1;
}
$duplicateVehicleCodeExtraRows = array_sum(array_map(static function (int $count): int { return max(0, $count - 1); }, $vehicleCodeCounts));

$pageOne = $repository->search([], 1, 50);
$pageTwo = $repository->search([], 2, 50);
localVehicleAssert($pageOne['total'] === $all['total'] && $pageTwo['total'] === $all['total'], 'Pagination totals changed between pages.');
localVehicleAssert(array_intersect(array_column($pageOne['data'], 'ID'), array_column($pageTwo['data'], 'ID')) === [], 'Vehicle pages overlap.');

$gpsOptions = $repository->filters()['gps']['options'];
$gpsTotal = 0;
foreach ($gpsOptions as $option) {
    $gpsResult = $repository->search(['gps' => $option['value']], 1, 1000);
    $gpsTotal += $gpsResult['total'];
    foreach ($gpsResult['data'] as $row) {
        localVehicleAssert(($option['missing'] ?? false) ? $row['VH_GPS'] === null : $row['VH_GPS'] === $option['value'], 'GPS filter returned a row outside the selected provider.');
    }
}
localVehicleAssert($gpsTotal === $all['total'], 'Dynamic GPS options do not partition the complete vehicle scope.');

$company = $repository->search(['owner' => 'COMPANY'], 1, 1000);
$other = $repository->search(['owner' => 'OTHER'], 1, 1000);
localVehicleAssert($company['total'] + $other['total'] === $all['total'], 'Approved owner categories do not partition the vehicle scope.');
foreach ($company['data'] as $row) localVehicleAssert($row['OWNER_CATEGORY'] === 'COMPANY', 'Company owner filter returned a non-company category.');
foreach ($other['data'] as $row) localVehicleAssert($row['OWNER_CATEGORY'] === 'OTHER', 'Other owner filter returned a company category.');
$thaiKeyword = $repository->search(['keyword' => VehicleInformationRepository::COMPANY_OWNER], 1, 1000);
$injectionKeyword = $repository->search(['keyword' => "' OR 1=1 --"], 1, 1000);
$wildcardKeyword = $repository->search(['keyword' => '__synthetic%!'], 1, 1000);
localVehicleAssert($thaiKeyword['total'] >= $company['total'], 'Thai keyword search did not include the approved company owner matches.');
localVehicleAssert($injectionKeyword['total'] <= $all['total'] && $wildcardKeyword['total'] <= $all['total'], 'Keyword inputs expanded the Local ERP query scope.');

$taxStatuses = ['MISSING', 'EXPIRED', '1_WEEK', '30_DAYS', 'VALID'];
$taxTotal = 0;
foreach ($taxStatuses as $taxStatus) {
    $tax = $repository->search(['tax_status' => $taxStatus], 1, 1000);
    $taxTotal += $tax['total'];
    foreach ($tax['data'] as $row) {
        $level = $row['TAX_EXPIRY_STATUS']['alertLevel'];
        $matches = $taxStatus === 'MISSING' ? $level === 'MISSING'
            : ($taxStatus === 'EXPIRED' ? $level === 'EXPIRED'
                : ($taxStatus === '1_WEEK' ? $level === '1_WEEK'
                    : ($taxStatus === '30_DAYS' ? $level === '30_DAYS' : $level === 'NONE')));
        localVehicleAssert($matches, 'Tax filter status does not match the mapped row status.');
    }
}
localVehicleAssert($taxTotal === $all['total'], 'Tax status filters do not partition all records before pagination.');
$oneTaxPage = $repository->search(['tax_status' => 'MISSING'], 1, 1);
localVehicleAssert($oneTaxPage['total'] === $repository->search(['tax_status' => 'MISSING'], 1, 1000)['total'], 'Tax pagination total was calculated from one page only.');

$customerOptions = $repository->filters()['customer']['options'];
$customerMappedOptionCount = 0;
$customerMissingLabelCount = 0;
foreach ($customerOptions as $option) {
    if ($option['label'] === null) $customerMissingLabelCount++;
    else $customerMappedOptionCount++;
    $customerResult = $repository->search(['customer' => $option['value']], 1, 1000);
    foreach ($customerResult['data'] as $row) {
        localVehicleAssert($row['CUSTOMER_SHORT_NAME'] === $option['label'], 'Customer short-name mapping differs between options and rows.');
    }
}

$missingGps = $repository->search(['gps' => '__MISSING__'], 1, 1000);
$combined = [];
if ($customerOptions !== [] && $gpsOptions !== []) {
    $gpsOption = null;
    foreach ($gpsOptions as $option) {
        if (!($option['missing'] ?? false)) { $gpsOption = $option; break; }
    }
    if ($gpsOption !== null) {
        $combined = $repository->search([
            'customer' => $customerOptions[0]['value'], 'gps' => $gpsOption['value'],
            'tax_status' => 'VALID', 'owner' => 'OTHER',
        ], 1, 1000);
        localVehicleAssert($combined['total'] <= $all['total'], 'Combined filters expanded the scope.');
    }
}
foreach ($all['data'] as $row) {
    localVehicleAssert(!array_key_exists('M_CUSTOMER', $row) && !array_key_exists('DRIVER_CODE', $row), 'Internal mapping identifiers leaked in the Local API contract.');
    localVehicleAssert(isset($row['DOCUMENTS']) && !array_key_exists('VH_REGIS_FILENAME', $row), 'Document reference was exposed in the Local API contract.');
}

function localVehicleAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

echo json_encode([
    'status' => 'passed',
    'database_port' => 3307,
    'vehicle_total' => $all['total'],
    'unique_ids' => count(array_unique($ids)),
    'required_vehicle_columns_present' => count($requiredVehicleColumns),
    'required_customer_columns_present' => 2,
    'blank_vehicle_code_rows' => $blankVehicleCodeCount,
    'duplicate_vehicle_code_extra_rows' => $duplicateVehicleCodeExtraRows,
    'gps_option_count' => count($gpsOptions),
    'gps_partition_total' => $gpsTotal,
    'company_owner_total' => $company['total'],
    'other_owner_total' => $other['total'],
    'tax_status_partition_total' => $taxTotal,
    'missing_gps_total' => $missingGps['total'],
    'customer_option_count' => count($customerOptions),
    'customer_options_with_short_name' => $customerMappedOptionCount,
    'customer_options_without_short_name' => $customerMissingLabelCount,
    'combined_filter_total' => $combined['total'] ?? null,
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
