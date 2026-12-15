<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/DriverSupportRepository.php';

function driverSupportContains(string $haystack, string $needle): bool { return strpos($haystack, $needle) !== false; }

function driverSupportAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function driverSupportExpect(callable $action, string $message): void
{
    try {
        $action();
    } catch (UnexpectedValueException $exception) {
        driverSupportAssert(
            driverSupportContains($exception->getMessage(), 'SYNTHETIC-POLICY') === false,
            'Exception exposed fixture data.'
        );
        return;
    }
    throw new RuntimeException($message);
}

final class DriverSupportFixtureStatement extends PDOStatement
{
    private array $bindings = [];
    private array $rows = [];
    private $pdo;
    private $sql;

    public function __construct(DriverSupportFixturePdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = $sql;
    }

    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = null)
    {
        $this->bindings[$param] = [$value, $type];
        return true;
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        $this->pdo->executed[] = ['sql' => $this->sql, 'bindings' => $this->bindings];
        if (driverSupportContains($this->sql, 'FROM customer_data') !== false) {
            $codes = array_map(static fn(array $binding): string => (string) $binding[0], $this->bindings);
            foreach ($this->pdo->customers as $row) {
                if (in_array((string) $row['CODE'], $codes, true)) {
                    $this->rows[] = $row;
                }
            }
        } elseif (driverSupportContains($this->sql, 'FROM employee_mt') !== false) {
            $code = $this->bindings[':employee_code'][0];
            foreach ($this->pdo->drivers as $row) {
                if (
                    $row['EMPLOYEE_CODE'] === $code &&
                    in_array(trim($row['POSIT']), ['Driver', 'Driver Subcontract', 'Driver Addon', 'Driver Standy'], true) &&
                    $row['RESIGN'] === null
                ) {
                    $this->rows[] = array_intersect_key($row, array_flip([
                        'EMPLOYEE_CODE', 'TITLE_NAME', 'FNAME', 'LNAME', 'M_CUSTOMER',
                        'RESIGN', 'DRIVER_LC_EXP', 'HEALTHCHECKUP_DATE',
                    ]));
                }
            }
        } elseif (driverSupportContains($this->sql, 'WHERE VH_REGIS_PLATE =') !== false) {
            $plate = $this->bindings[':license_plate'][0];
            foreach ($this->pdo->vehicles as $row) {
                if ($row['VH_REGIS_PLATE'] === $plate) {
                    $this->rows[] = $row;
                }
            }
        } else {
            $code = $this->bindings[':employee_code'][0];
            foreach ($this->pdo->vehicles as $row) {
                if ($row['DRIVER_CODE'] === $code) {
                    $this->rows[] = $row;
                }
            }
            usort($this->rows, static fn(array $a, array $b): int =>
                [$a['VH_CODE'], $a['VH_REGIS_PLATE']] <=> [$b['VH_CODE'], $b['VH_REGIS_PLATE']]
            );
        }

        return true;
    }

    #[\ReturnTypeWillChange]
    public function fetch($mode = null, $cursorOrientation = null, $cursorOffset = null)
    {
        return $this->rows[0] ?? false;
    }

    #[\ReturnTypeWillChange]
    public function fetchAll($mode = null, $className = null, $constructorArguments = null, ...$args)
    {
        return $this->rows;
    }
}

final class DriverSupportFixturePdo extends PDO
{
    public array $executed = [];
    public array $drivers;
    public array $vehicles;
    public array $customers;
    public bool $customerQueryFailure;

    public function __construct(array $drivers = [], array $vehicles = [], array $customers = [], bool $customerQueryFailure = false)
    {
        $this->drivers = $drivers;
        $this->vehicles = $vehicles;
        $this->customers = $customers;
        $this->customerQueryFailure = $customerQueryFailure;
    }

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = null)
    {
        if (driverSupportContains($query, 'FROM customer_data') !== false && $this->customerQueryFailure) {
            throw new PDOException('Synthetic customer query failure.');
        }
        return new DriverSupportFixtureStatement($this, $query);
    }
}

function syntheticVehicle(string $code, string $plate, string $driverCode, array $overrides = []): array
{
    return array_replace([
        'VH_CODE' => $code,
        'DRIVER_CODE' => $driverCode,
        'VH_REGIS_PLATE' => $plate,
        'INRC_NAME' => 'Synthetic insurer',
        'INRC_POLICY_NO' => 'SYNTHETIC-POLICY-001',
        'INRC_EXP_DATE' => '2030-02-03',
        'ACT_POLICY_NO' => 'SYNTHETIC-POLICY-002',
        'ACT_EXP_DATE' => '2031-04-05',
        'TAX_EXP_DATE' => null,
        'VH_CHECKUP_DATE' => '2032-06-07',
        'VH_STATUS' => 'SYNTHETIC-INACTIVE',
        'M_CUSTOMER' => 'SYNTHETIC-FACTORY',
    ], $overrides);
}

$drivers = [
    ['EMPLOYEE_CODE' => '0007', 'CODE' => 'INTERNAL-CODE-1', 'TITLE_NAME' => 'Synthetic title', 'FNAME' => 'Synthetic first', 'LNAME' => 'Synthetic last', 'M_CUSTOMER' => null, 'RESIGN' => null, 'DRIVER_LC_EXP' => '2030-01-02', 'HEALTHCHECKUP_DATE' => null, 'POSIT' => 'Driver'],
    ['EMPLOYEE_CODE' => '0008', 'CODE' => 'INTERNAL-CODE-2', 'TITLE_NAME' => null, 'FNAME' => 'Synthetic', 'LNAME' => 'Non-driver', 'M_CUSTOMER' => null, 'RESIGN' => null, 'DRIVER_LC_EXP' => null, 'HEALTHCHECKUP_DATE' => null, 'POSIT' => 'Clerk'],
    ['EMPLOYEE_CODE' => '0009', 'CODE' => 'INTERNAL-CODE-3', 'TITLE_NAME' => null, 'FNAME' => 'Synthetic', 'LNAME' => 'Resigned', 'M_CUSTOMER' => null, 'RESIGN' => '2024-01-01', 'DRIVER_LC_EXP' => null, 'HEALTHCHECKUP_DATE' => null, 'POSIT' => 'Driver'],
];
$vehicles = [
    syntheticVehicle('V-002', 'PLATE-002', '0007', ['INRC_POLICY_NO' => null]),
    syntheticVehicle('V-001', 'PLATE-001', '0007', ['ACT_EXP_DATE' => null]),
    syntheticVehicle('V-003', 'PLATE-003', 'OTHER'),
];
$pdo = new DriverSupportFixturePdo($drivers, $vehicles);
$repository = new DriverSupportRepository($pdo);

$driver = $repository->findEligibleDriverByEmployeeCode('0007');
driverSupportAssert($driver !== null && $driver['EMPLOYEE_CODE'] === '0007', 'Eligible driver was not found or lost leading zeros.');
driverSupportAssert(array_keys($driver) === ['EMPLOYEE_CODE', 'TITLE_NAME', 'FNAME', 'LNAME', 'M_CUSTOMER', 'RESIGN', 'DRIVER_LC_EXP', 'HEALTHCHECKUP_DATE'], 'Driver field mapping exposed unexpected fields.');
driverSupportAssert($driver['DRIVER_LC_EXP'] === '2030-01-02' && $driver['HEALTHCHECKUP_DATE'] === null, 'Driver dates were not normalized or null-preserved.');
driverSupportAssert($repository->findEligibleDriverByEmployeeCode('missing') === null, 'Missing employee should return null.');
driverSupportAssert($repository->findEligibleDriverByEmployeeCode('0008') === null, 'Non-driver should return null.');
driverSupportAssert($repository->findEligibleDriverByEmployeeCode('0009') === null, 'Resigned driver should return null.');
driverSupportAssert(driverSupportContains($pdo->executed[0]['sql'], 'EMPLOYEE_CODE = :employee_code') && preg_match('/(?:^|[\s,])CODE\s*=/', $pdo->executed[0]['sql']) !== 1, 'Driver lookup did not query EMPLOYEE_CODE.');
driverSupportAssert(driverSupportContains($pdo->executed[0]['sql'], 'TRIM(POSIT)') && driverSupportContains($pdo->executed[0]['sql'], 'RESIGN IS NULL'), 'Driver eligibility rules changed.');

$customerDrivers = [
    ['EMPLOYEE_CODE' => '0020', 'CODE' => 'INTERNAL-20', 'TITLE_NAME' => null, 'FNAME' => 'Synthetic', 'LNAME' => 'Match', 'M_CUSTOMER' => 'C0001', 'RESIGN' => null, 'DRIVER_LC_EXP' => null, 'HEALTHCHECKUP_DATE' => null, 'POSIT' => 'Driver'],
    ['EMPLOYEE_CODE' => '0021', 'CODE' => 'INTERNAL-21', 'TITLE_NAME' => null, 'FNAME' => 'Synthetic', 'LNAME' => 'Identical duplicate', 'M_CUSTOMER' => 'C0002', 'RESIGN' => null, 'DRIVER_LC_EXP' => null, 'HEALTHCHECKUP_DATE' => null, 'POSIT' => 'Driver'],
    ['EMPLOYEE_CODE' => '0022', 'CODE' => 'INTERNAL-22', 'TITLE_NAME' => null, 'FNAME' => 'Synthetic', 'LNAME' => 'Conflicting duplicate', 'M_CUSTOMER' => 'C0003', 'RESIGN' => null, 'DRIVER_LC_EXP' => null, 'HEALTHCHECKUP_DATE' => null, 'POSIT' => 'Driver'],
    ['EMPLOYEE_CODE' => '0023', 'CODE' => 'INTERNAL-23', 'TITLE_NAME' => null, 'FNAME' => 'Synthetic', 'LNAME' => 'No customer', 'M_CUSTOMER' => 'MISSING', 'RESIGN' => null, 'DRIVER_LC_EXP' => null, 'HEALTHCHECKUP_DATE' => null, 'POSIT' => 'Driver'],
    ['EMPLOYEE_CODE' => '0024', 'CODE' => 'INTERNAL-24', 'TITLE_NAME' => null, 'FNAME' => 'Synthetic', 'LNAME' => 'Null customer', 'M_CUSTOMER' => null, 'RESIGN' => null, 'DRIVER_LC_EXP' => null, 'HEALTHCHECKUP_DATE' => null, 'POSIT' => 'Driver'],
];
$customerRows = [
    ['CODE' => 'C0001', 'FULL_NAME' => 'ชื่อลูกค้าทดสอบ', 'SHORT_NAME' => 'ชื่อย่อ'],
    ['CODE' => 'C0002', 'FULL_NAME' => 'Same customer', 'SHORT_NAME' => 'Same'],
    ['CODE' => 'C0002', 'FULL_NAME' => 'Same customer', 'SHORT_NAME' => 'Same'],
    ['CODE' => 'C0003', 'FULL_NAME' => 'Conflict A', 'SHORT_NAME' => 'A'],
    ['CODE' => 'C0003', 'FULL_NAME' => 'Conflict B', 'SHORT_NAME' => 'B'],
];
$driverPdo = new DriverSupportFixturePdo($customerDrivers);
$customerPdo = new DriverSupportFixturePdo([], [], $customerRows);
$customerRepository = new DriverSupportRepository($driverPdo, $customerPdo);
foreach ([
    ['0020', 'ชื่อลูกค้าทดสอบ', 'ชื่อย่อ'],
    ['0021', 'Same customer', 'Same'],
    ['0022', null, null],
    ['0023', null, null],
    ['0024', null, null],
] as [$employeeCode, $expectedFullName, $expectedShortName]) {
    $record = $customerRepository->findEligibleDriverByEmployeeCode($employeeCode);
    driverSupportAssert($record !== null, 'Customer test driver was not eligible.');
    $enriched = $customerRepository->enrichCustomerInformation($record);
    driverSupportAssert($enriched['M_CUSTOMER'] === $record['M_CUSTOMER'], 'Original customer code changed during enrichment.');
    driverSupportAssert($enriched['CUSTOMER_FULL_NAME'] === $expectedFullName, 'Customer full-name mapping or duplicate policy failed.');
    driverSupportAssert($enriched['CUSTOMER_SHORT_NAME'] === $expectedShortName, 'Customer short-name mapping or duplicate policy failed.');
}
driverSupportAssert(count($customerPdo->executed) === 4, 'Null customer code should not query the customer database.');
driverSupportAssert(driverSupportContains($customerPdo->executed[0]['sql'], 'SELECT CODE, FULL_NAME, SHORT_NAME FROM customer_data WHERE CODE IN ('), 'Customer lookup query or selected columns changed.');
driverSupportAssert($customerPdo->executed[0]['bindings'][':customer0'] === ['C0001', PDO::PARAM_STR], 'Customer code was not bound as a string.');
$missingCustomerRecord = $customerRepository->findEligibleDriverByEmployeeCode('0023');
driverSupportAssert($missingCustomerRecord !== null, 'Missing customer changed driver eligibility.');

$failingCustomerPdo = new DriverSupportFixturePdo([], [], [], true);
$failureRepository = new DriverSupportRepository($driverPdo, $failingCustomerPdo);
$failureDriver = $failureRepository->findEligibleDriverByEmployeeCode('0020');
try {
    $failureRepository->enrichCustomerInformation($failureDriver);
    throw new RuntimeException('Customer database failure was silently treated as missing customer data.');
} catch (PDOException $exception) {
    driverSupportAssert($exception->getMessage() === 'Synthetic customer query failure.', 'Customer database failure changed unexpectedly.');
}

$vehicle = $repository->findVehicleByLicensePlate('PLATE-001');
driverSupportAssert($vehicle !== null && $vehicle['VH_CODE'] === 'V-001', 'Vehicle lookup did not find exact license plate.');
driverSupportAssert($vehicle['INRC_POLICY_NO'] === 'SYNTHETIC-POLICY-001' && $vehicle['ACT_EXP_DATE'] === null, 'Nullable or string vehicle fields were not preserved.');
driverSupportAssert(array_keys($vehicle) === ['VH_CODE', 'DRIVER_CODE', 'INRC_NAME', 'INRC_POLICY_NO', 'INRC_EXP_DATE', 'ACT_POLICY_NO', 'ACT_EXP_DATE', 'TAX_EXP_DATE', 'VH_CHECKUP_DATE'], 'Vehicle response mapping exposed unexpected fields.');
driverSupportAssert($repository->findVehicleByLicensePlate('PLATE') === null, 'Vehicle lookup used partial matching.');
driverSupportAssert(driverSupportContains($pdo->executed[4]['sql'], 'VH_REGIS_PLATE = :license_plate') && !driverSupportContains($pdo->executed[4]['sql'], 'LIKE'), 'Vehicle lookup was not exact.');
driverSupportAssert(!driverSupportContains($pdo->executed[4]['sql'], 'STATUS') && !driverSupportContains($pdo->executed[4]['sql'], 'M_CUSTOMER'), 'Vehicle lookup applied unrequested status or factory filtering.');

$assigned = $repository->findVehiclesByDriverCode('0007');
driverSupportAssert(count($assigned) === 2, 'Assigned vehicles did not return all matching vehicles.');
driverSupportAssert($assigned[0]['VH_CODE'] === 'V-001' && $assigned[1]['VH_CODE'] === 'V-002', 'Assigned vehicles were not ordered deterministically.');
driverSupportAssert($assigned[0]['LICENSE_PLATE'] === 'PLATE-001', 'Assigned vehicle plate was not mapped to LICENSE_PLATE.');
driverSupportAssert(!array_key_exists('VH_REGIS_PLATE', $assigned[0]), 'Database plate field leaked into the integration shape.');
driverSupportAssert($repository->findVehiclesByDriverCode('no-vehicles') === [], 'No assigned vehicles should return an empty array.');
driverSupportAssert(driverSupportContains($pdo->executed[6]['sql'], 'DRIVER_CODE = :employee_code'), 'Assigned vehicle query did not use DRIVER_CODE.');
driverSupportAssert(driverSupportContains($pdo->executed[6]['sql'], 'ORDER BY VH_CODE ASC, VH_REGIS_PLATE ASC'), 'Assigned vehicle query has no deterministic order.');
driverSupportAssert(!driverSupportContains($pdo->executed[6]['sql'], 'DRIVER_NAME') && !driverSupportContains($pdo->executed[6]['sql'], 'M_CUSTOMER'), 'Assigned vehicle query applied name or factory matching.');

$injection = "x' OR '1'='1";
driverSupportAssert($repository->findVehicleByLicensePlate($injection) === null, 'Injection-like plate input returned a fixture match.');
$injectionQuery = $pdo->executed[8];
driverSupportAssert(driverSupportContains($injectionQuery['sql'], 'VH_REGIS_PLATE = :license_plate') && $injectionQuery['bindings'][':license_plate'] === [$injection, PDO::PARAM_STR], 'Input was not isolated in a bound parameter.');

$duplicatePlatePdo = new DriverSupportFixturePdo([], [
    syntheticVehicle('V-A', 'DUPLICATE', 'D'),
    syntheticVehicle('V-B', 'DUPLICATE', 'D'),
]);
try {
    (new DriverSupportRepository($duplicatePlatePdo))->findVehicleByLicensePlate('DUPLICATE');
    throw new RuntimeException('Multiple license plate matches were silently accepted.');
} catch (UnexpectedValueException $exception) {
    driverSupportAssert(!driverSupportContains($exception->getMessage(), 'DUPLICATE'), 'Duplicate lookup error exposed request data.');
}

$invalidDatePdo = new DriverSupportFixturePdo([], [
    syntheticVehicle('V-DATE', 'PLATE-DATE', 'D', ['INRC_EXP_DATE' => '0000-00-00']),
]);
driverSupportExpect(
    static fn() => (new DriverSupportRepository($invalidDatePdo))->findVehicleByLicensePlate('PLATE-DATE'),
    'Zero date should be reported as invalid.'
);

echo "Driver Support repository tests passed.\n";
