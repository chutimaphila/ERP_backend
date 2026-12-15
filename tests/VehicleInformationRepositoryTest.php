<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../objects/VehicleInformationRepository.php';

function vehicleRepositoryAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

final class VehicleFixtureStatement extends PDOStatement
{
    private VehicleFixturePdo $connection;
    private string $sql;
    private array $bindings = [];
    private array $rows = [];

    public function __construct(VehicleFixturePdo $connection, string $sql)
    {
        $this->connection = $connection;
        $this->sql = $sql;
    }

    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = PDO::PARAM_STR)
    {
        $this->bindings[$param] = $value;
        return true;
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        $this->connection->queries[] = ['sql' => $this->sql, 'bindings' => $this->bindings];
        if (strpos($this->sql, 'COUNT(*)') !== false) {
            $this->rows = [['total' => 2]];
        } elseif (strpos($this->sql, 'customer_data') !== false) {
            $wanted = array_values($this->bindings);
            $this->rows = array_values(array_filter($this->connection->customers, static function (array $row) use ($wanted): bool {
                return in_array($row['CODE'], $wanted, true);
            }));
        } elseif (strpos($this->sql, 'SELECT DISTINCT M_CUSTOMER') !== false) {
            $this->rows = [['M_CUSTOMER' => 'C1'], ['M_CUSTOMER' => 'C2']];
        } elseif (strpos($this->sql, 'GPS_VALUE') !== false) {
            $this->rows = [['GPS_VALUE' => null], ['GPS_VALUE' => 'GPS-X'], ['GPS_VALUE' => 'GPS-Y']];
        } elseif (strpos($this->sql, 'FROM kpattgroup_admin.vehicles_data v') !== false) {
            $this->rows = $this->connection->vehicles;
        }
        return true;
    }

    #[\ReturnTypeWillChange]
    public function fetchAll($mode = null, $className = null, $constructorArguments = null, ...$args)
    {
        if ($mode === PDO::FETCH_COLUMN) return array_map(static function (array $row) { return reset($row); }, $this->rows);
        return $this->rows;
    }

    #[\ReturnTypeWillChange]
    public function fetchColumn($column = 0)
    {
        return $this->rows[0]['total'] ?? false;
    }
}

final class VehicleFixturePdo extends PDO
{
    public array $queries = [];
    public array $vehicles;
    public array $customers;

    public function __construct(array $vehicles = [], array $customers = [])
    {
        $this->vehicles = $vehicles;
        $this->customers = $customers;
    }

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        return new VehicleFixtureStatement($this, $query);
    }
}

$baseRow = [
    'VH_TYPE' => 'VAN', 'VH_REGIS_PROVINCE' => 'Province X', 'TAX_EXP_DATE' => '2027-01-08',
    'ACT_EXP_DATE' => '2569-04-05', 'INRC_EXP_DATE' => '2027-08-09',
    'VH_GPS' => 'GPS-X', 'OWNER_NAME' => 'บริษัท กุ้งพัฒนา ทรานสปอร์ต จำกัด', 'DRIVER_NAME' => 'Stored Driver',
    'M_CUSTOMER' => 'C1', 'UDATE' => '2026-12-08 10:00:00', 'HAS_REGISTRATION_DOCUMENT' => 1,
    'HAS_INSURANCE_DOCUMENT' => 0, 'HAS_ACT_DOCUMENT' => 1, 'HAS_TAX_DOCUMENT' => 0,
];
$vehicles = [
    ['ID' => 10, 'VH_CODE' => 'DUP', 'VH_REGIS_PLATE' => 'P1'] + $baseRow,
    ['ID' => 11, 'VH_CODE' => 'DUP', 'VH_REGIS_PLATE' => 'P2'] + $baseRow,
];
$vehicleDb = new VehicleFixturePdo($vehicles);
$customerDb = new VehicleFixturePdo([], [
    ['CODE' => 'C1', 'SHORT_NAME' => 'Customer One'],
    ['CODE' => 'C2', 'SHORT_NAME' => 'Customer Two A'],
    ['CODE' => 'C2', 'SHORT_NAME' => 'Customer Two B'],
]);
$today = new DateTimeImmutable('2026-12-09', new DateTimeZone('Asia/Bangkok'));
$repo = new VehicleInformationRepository($vehicleDb, $customerDb);
$result = $repo->search([
    'keyword' => '車%_!', 'customer' => 'C1', 'gps' => 'GPS-X', 'tax_status' => '30_DAYS', 'owner' => 'COMPANY',
], 2, 10, $today);
vehicleRepositoryAssert($result['total'] === 2 && count($result['data']) === 2, 'Vehicle count or duplicate vehicle-code rows changed.');
vehicleRepositoryAssert($result['data'][0]['ID'] === 10 && $result['data'][1]['ID'] === 11, 'ID ordering was not deterministic.');
vehicleRepositoryAssert($result['data'][0]['TAX_EXP_DATE'] === '2027-01-08', 'Gregorian normalized date changed.');
vehicleRepositoryAssert($result['data'][0]['ACT_EXP_DATE'] === '2026-04-05', 'ACT expiry date was omitted or not normalized.');
vehicleRepositoryAssert($result['data'][0]['INRC_EXP_DATE'] === '2027-08-09', 'Insurance expiry date was omitted or not normalized.');
vehicleRepositoryAssert($result['data'][0]['TAX_EXPIRY_STATUS']['alertLevel'] === '30_DAYS', 'Tax status was mapped incorrectly.');
vehicleRepositoryAssert($result['data'][0]['CUSTOMER_SHORT_NAME'] === 'Customer One', 'Customer short name was not mapped.');
vehicleRepositoryAssert($result['data'][0]['DRIVER_NAME'] === 'Stored Driver', 'Vehicle Master driver name was not returned directly.');
vehicleRepositoryAssert($result['data'][0]['OWNER_CATEGORY'] === 'COMPANY', 'Exact owner category was not applied.');
vehicleRepositoryAssert($result['data'][0]['DOCUMENTS'] === ['registration' => true, 'insurance' => false, 'act' => true, 'tax' => false], 'Document reference presence flags were incorrect.');
vehicleRepositoryAssert(!array_key_exists('M_CUSTOMER', $result['data'][0]) && !array_key_exists('DRIVER_CODE', $result['data'][0]), 'Internal customer/driver codes leaked into the row response.');
vehicleRepositoryAssert(strpos(json_encode($result['data']), 'FILENAME') === false && strpos(json_encode($result['data']), 'Base64') === false, 'Document reference data leaked into the response.');

$countQuery = $vehicleDb->queries[0]['sql'];
$dataQuery = $vehicleDb->queries[1]['sql'];
$countWhere = substr($countQuery, strpos($countQuery, ' WHERE '));
$dataWhere = substr($dataQuery, strpos($dataQuery, ' WHERE '), strpos($dataQuery, ' ORDER BY ') - strpos($dataQuery, ' WHERE '));
vehicleRepositoryAssert(strpos($countWhere, 'VH_CODE LIKE') !== false && strpos($countWhere, 'VH_REGIS_PLATE LIKE') !== false && strpos($countWhere, 'DRIVER_NAME LIKE') !== false && strpos($countWhere, 'OWNER_NAME LIKE') !== false, 'Search is missing an approved keyword field.');
vehicleRepositoryAssert(strpos($countWhere, 'M_CUSTOMER =') !== false && strpos($countWhere, 'VH_GPS') !== false && strpos($countWhere, 'OWNER_NAME') !== false && strpos($countWhere, 'DATEDIFF') !== false, 'Combined filters are incomplete.');
vehicleRepositoryAssert(strpos($dataQuery, 'ORDER BY v.ID ASC') !== false && strpos($dataQuery, 'LIMIT :vehicle_limit OFFSET :vehicle_offset') !== false, 'Stable server-side pagination is missing.');
vehicleRepositoryAssert(strpos($dataQuery, 'v.ACT_EXP_DATE') !== false && strpos($dataQuery, 'v.INRC_EXP_DATE') !== false, 'Read query omitted ACT or insurance expiry dates.');
vehicleRepositoryAssert(strpos($dataQuery, 'VH_REGIS_FILENAME,') === false && strpos($dataQuery, 'SELECT *') === false, 'Query exposed raw document references or selected all columns.');
vehicleRepositoryAssert(in_array('%車!%!_!!%', array_values($vehicleDb->queries[0]['bindings']), true), 'SQL wildcards or escape characters were not escaped as literals.');

$missingResult = $repo->search(['gps' => '__MISSING__', 'owner' => 'OTHER', 'tax_status' => 'MISSING'], 1, 50, $today);
$missingSql = $vehicleDb->queries[3]['sql'];
vehicleRepositoryAssert(strpos($missingSql, "NULLIF(TRIM(v.VH_GPS), '') IS NULL") !== false, 'Missing GPS filter does not include null, empty, and whitespace values.');
vehicleRepositoryAssert(strpos($missingSql, "TRIM(COALESCE(v.OWNER_NAME, '')) <> :other_owner_exclusion") !== false, 'OTHER owner filter excludes missing values or uses substring matching.');
vehicleRepositoryAssert(strpos($missingSql, "CAST(v.TAX_EXP_DATE AS CHAR) = '0000-00-00'") !== false, 'Missing/zero tax dates are not filtered consistently.');
vehicleRepositoryAssert($missingResult['total'] === 2, 'Filtered count fixture was not returned.');

$filterData = $repo->filters();
vehicleRepositoryAssert($filterData['gps']['missing'] === '__MISSING__' && count($filterData['gps']['options']) === 3, 'Dynamic GPS options omit missing or actual providers.');
vehicleRepositoryAssert($filterData['customer']['options'][0] === ['value' => 'C1', 'label' => 'Customer One'], 'Customer filter options do not use stable codes and short names.');
vehicleRepositoryAssert($filterData['customer']['options'][1]['label'] === null, 'Conflicting duplicate customer rows were selected nondeterministically.');
vehicleRepositoryAssert((new VehicleCustomerLookup($customerDb))->shortNames(['C3'])['C3'] === null, 'Unknown customer code was used as a display name.');
vehicleRepositoryAssert(array_column($filterData['owner']['options'], 'value') === ['COMPANY', 'OTHER'], 'Owner options differ from the approved two categories.');

$missingDatesDb = new VehicleFixturePdo([
    array_replace($vehicles[0], ['ACT_EXP_DATE' => '0000-00-00', 'INRC_EXP_DATE' => null]),
]);
$missingDates = (new VehicleInformationRepository($missingDatesDb, $customerDb))->search([], 1, 10, $today);
vehicleRepositoryAssert($missingDates['data'][0]['ACT_EXP_DATE'] === null, 'Zero ACT expiry date was not normalized to null.');
vehicleRepositoryAssert($missingDates['data'][0]['INRC_EXP_DATE'] === null, 'Missing insurance expiry date was not retained as null.');

echo "VehicleInformationRepository tests passed (29 assertions).\n";
