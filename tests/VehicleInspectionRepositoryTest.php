<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../objects/VehicleInspectionRepository.php';

function vehicleInspectionAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class VehicleInspectionFixtureStatement extends PDOStatement
{
    private $bindings = [];
    private $rows = [];
    private $column = false;
    private $pdo;
    private $sql;

    public function __construct(VehicleInspectionFixturePdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = $sql;
    }

    public function bindValue($param, $value, $type = PDO::PARAM_STR): bool
    {
        $this->bindings[$param] = [$value, $type];
        return true;
    }

    public function execute($params = null): bool
    {
        $this->pdo->executed[] = ['sql' => $this->sql, 'bindings' => $this->bindings];
        if ($this->pdo->failOn === $this->table()) {
            throw new PDOException('Synthetic database failure.');
        }

        if ($this->table() === 'vehicle' && str_contains($this->sql, 'COUNT(*)')) {
            $pattern = $this->bindings[':plate_pattern'][0];
            $this->column = count(array_filter($this->pdo->vehicles, fn ($row) => $this->matchesLike((string) ($row['VH_REGIS_PLATE'] ?? ''), $pattern)));
            return true;
        }
        if ($this->table() === 'vehicle' && str_contains($this->sql, 'LIKE')) {
            $pattern = $this->bindings[':plate_pattern'][0];
            $matches = array_values(array_filter($this->pdo->vehicles, fn ($row) => $this->matchesLike((string) ($row['VH_REGIS_PLATE'] ?? ''), $pattern)));
            usort($matches, fn ($a, $b) => [$a['VH_REGIS_PLATE'], $a['ID']] <=> [$b['VH_REGIS_PLATE'], $b['ID']]);
            $this->rows = array_slice($matches, $this->bindings[':offset'][0], $this->bindings[':limit'][0]);
            return true;
        }
        if ($this->table() === 'customer' && str_contains($this->sql, 'CODE IN')) {
            $codes = array_column($this->bindings, 0);
            foreach ($this->pdo->customers as $row) {
                if (in_array($row['CODE'] ?? null, $codes, true)) {
                    $this->rows[] = array_intersect_key($row, array_flip(['CODE', 'SHORT_NAME']));
                }
            }
            return true;
        }

        $needle = $this->bindings[
            $this->table() === 'vehicle' ? ':registration_plate_exact' :
            ($this->table() === 'employee' ? ':employee_code' : ':customer_code')
        ][0];
        $tables = ['vehicle' => $this->pdo->vehicles, 'employee' => $this->pdo->employees, 'customer' => $this->pdo->customers];
        $keys = ['vehicle' => 'VH_REGIS_PLATE', 'employee' => 'EMPLOYEE_CODE', 'customer' => 'CODE'];
        $columns = [
            'vehicle' => ['ID', 'VH_REGIS_PLATE', 'VH_TYPE', 'DRIVER_CODE', 'DRIVER_NAME', 'M_CUSTOMER'],
            'employee' => ['EMPLOYEE_CODE', 'FNAME', 'LNAME', 'DRIVER_LC_TYPE'],
            'customer' => ['CODE', 'FULL_NAME', 'SHORT_NAME'],
        ];
        $source = $tables[$this->table()];
        $key = $keys[$this->table()];
        foreach ($source as $row) {
            if (($row[$key] ?? null) === $needle) {
                $this->rows[] = array_intersect_key($row, array_flip($columns[$this->table()]));
            }
        }
        if ($this->table() === 'vehicle' || $this->table() === 'employee') {
            $this->rows = array_slice($this->rows, 0, 2);
        }
        return true;
    }

    public function fetchAll($how = null, $class_name = null, $ctor_args = null, ...$extra): array
    {
        return $this->rows;
    }

    #[\ReturnTypeWillChange]
    public function fetchColumn($column = 0)
    {
        return $this->column;
    }

    private function matchesLike(string $value, string $pattern): bool
    {
        $regex = '';
        for ($i = 0, $length = strlen($pattern); $i < $length; $i++) {
            if ($pattern[$i] === '!' && $i + 1 < $length) {
                $regex .= preg_quote($pattern[++$i], '/');
            } elseif ($pattern[$i] === '%') {
                $regex .= '.*';
            } elseif ($pattern[$i] === '_') {
                $regex .= '.';
            } else {
                $regex .= preg_quote($pattern[$i], '/');
            }
        }
        return preg_match('/^' . $regex . '$/us', $value) === 1;
    }

    private function table(): string
    {
        return str_contains($this->sql, 'FROM vehicles_data') ? 'vehicle' :
            (str_contains($this->sql, 'FROM employee_mt') ? 'employee' : 'customer');
    }
}

final class VehicleInspectionFixturePdo extends PDO
{
    public array $executed = [];

    public $vehicles;
    public $employees;
    public $customers;
    public $failOn;

    public function __construct(array $vehicles = [], array $employees = [], array $customers = [], ?string $failOn = null)
    {
        $this->vehicles = $vehicles;
        $this->employees = $employees;
        $this->customers = $customers;
        $this->failOn = $failOn;
    }

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        $table = str_contains($query, 'FROM vehicles_data') ? 'vehicle' :
            (str_contains($query, 'FROM employee_mt') ? 'employee' : 'customer');
        if ($this->failOn === $table) {
            throw new PDOException('Synthetic prepare failure.');
        }
        return new VehicleInspectionFixtureStatement($this, $query);
    }
}

function vehicleInspectionRepository(array $overrides = []): array
{
    $vehicle = array_replace([
        'ID' => 42,
        'VH_REGIS_PLATE' => 'SYNTHETIC-001',
        'DRIVER_CODE' => 'EMP-001',
        'DRIVER_NAME' => 'Synthetic Driver',
        'M_CUSTOMER' => 'FACTORY-001',
        'VH_TYPE' => 'SYNTHETIC-TRUCK',
        'POSIT' => 'Driver',
        'RESIGN' => '2024-01-01',
    ], $overrides);
    $admin = new VehicleInspectionFixturePdo(
        [$vehicle],
        [['EMPLOYEE_CODE' => 'EMP-001', 'FNAME' => 'Synthetic', 'LNAME' => 'Driver', 'DRIVER_LC_TYPE' => 'TYPE-1', 'POSIT' => 'Clerk', 'RESIGN' => '2024-01-01']],
        []
    );
    $customer = new VehicleInspectionFixturePdo(
        [],
        [],
        [['CODE' => 'FACTORY-001', 'FULL_NAME' => 'Synthetic Factory', 'SHORT_NAME' => 'Synthetic Co.']]
    );
    return [new VehicleInspectionRepository($admin, $customer), $admin, $customer];
}

[$repository, $admin, $customer] = vehicleInspectionRepository();
$complete = $repository->findByRegistrationPlate('SYNTHETIC-001');
vehicleInspectionAssert($complete === [
    'vehicleId' => '42',
    'registrationPlate' => 'SYNTHETIC-001',
    'vehicleType' => 'SYNTHETIC-TRUCK',
    'driverName' => 'Synthetic Driver',
    'customerFactory' => 'Synthetic Factory',
    'customerShortName' => 'Synthetic Co.',
    'drivingLicenseType' => 'TYPE-1',
], 'Complete lookup did not return the expected public data shape.');
vehicleInspectionAssert(is_string($complete['vehicleId']), 'Vehicle ID was not converted to a string.');
vehicleInspectionAssert(array_keys($complete) === [
    'vehicleId', 'registrationPlate', 'vehicleType', 'driverName', 'customerFactory', 'customerShortName', 'drivingLicenseType',
], 'Unexpected result fields were exposed.');
vehicleInspectionAssert(str_contains($admin->executed[0]['sql'], 'WHERE VH_REGIS_PLATE = :registration_plate_indexed'), 'Plate lookup was not exact equality.');
vehicleInspectionAssert(str_contains($admin->executed[0]['sql'], 'BINARY VH_REGIS_PLATE = BINARY :registration_plate_exact'), 'Plate lookup did not enforce exact stored bytes.');
vehicleInspectionAssert(!str_contains($admin->executed[0]['sql'], 'LIKE'), 'Plate lookup used wildcard matching.');
vehicleInspectionAssert(
    str_contains($customer->executed[0]['sql'], 'SELECT FULL_NAME, SHORT_NAME FROM customer_data WHERE CODE = :customer_code'),
    'Customer full and short names were not resolved in the existing single query.'
);
vehicleInspectionAssert($admin->executed[0]['bindings'][':registration_plate_indexed'] === ['SYNTHETIC-001', PDO::PARAM_STR], 'Indexed plate parameter was not bound as a string.');
vehicleInspectionAssert($admin->executed[0]['bindings'][':registration_plate_exact'] === ['SYNTHETIC-001', PDO::PARAM_STR], 'Exact plate parameter was not bound as a string.');
vehicleInspectionAssert(
    $admin->executed[1]['bindings'][':employee_code'] === ['EMP-001', PDO::PARAM_STR] &&
    $customer->executed[0]['bindings'][':customer_code'] === ['FACTORY-001', PDO::PARAM_STR],
    'Employee or customer input was not bound as a string parameter.'
);
vehicleInspectionAssert(str_contains($admin->executed[0]['sql'], 'VH_TYPE'), 'Vehicle type was not selected from ERP data.');

[$repository, $admin] = vehicleInspectionRepository(['VH_REGIS_PLATE' => 'SYNTHETIC-002']);
vehicleInspectionAssert($repository->findByRegistrationPlate('UNKNOWN') === null, 'Unknown plate was not distinguished from a found vehicle.');

[$repository, $admin] = vehicleInspectionRepository();
$admin->vehicles[] = [
    'ID' => 43,
    'VH_REGIS_PLATE' => 'SYNTHETIC-001',
    'DRIVER_CODE' => null,
    'DRIVER_NAME' => null,
    'M_CUSTOMER' => null,
];
try {
    $repository->findByRegistrationPlate('SYNTHETIC-001');
    throw new RuntimeException('Ambiguous registration plate was returned as a single vehicle.');
} catch (UnexpectedValueException $exception) {
}

$missingRelationshipCases = [
    ['DRIVER_CODE' => null],
    ['DRIVER_CODE' => 'NO-EMPLOYEE'],
    ['DRIVER_NAME' => null],
];
foreach ($missingRelationshipCases as $overrides) {
    [$repository] = vehicleInspectionRepository($overrides);
    $result = $repository->findByRegistrationPlate('SYNTHETIC-001');
    vehicleInspectionAssert(is_array($result), 'Incomplete relationship incorrectly removed a vehicle.');
    vehicleInspectionAssert($result['drivingLicenseType'] === null, 'Incomplete driver relationship returned a license type.');
}

[$repository, $admin] = vehicleInspectionRepository();
$admin->employees[] = ['EMPLOYEE_CODE' => 'EMP-001', 'FNAME' => 'Other', 'LNAME' => 'Person', 'DRIVER_LC_TYPE' => 'TYPE-WRONG'];
$duplicateEmployee = $repository->findByRegistrationPlate('SYNTHETIC-001');
vehicleInspectionAssert($duplicateEmployee['drivingLicenseType'] === null, 'Duplicate employee matches were not rejected.');
vehicleInspectionAssert(!str_contains(implode(' ', array_column($admin->executed, 'sql')), 'POSIT'), 'Employee lookup applied a position filter.');
vehicleInspectionAssert(!str_contains(implode(' ', array_column($admin->executed, 'sql')), 'RESIGN'), 'Employee lookup applied a resignation filter.');

[$repository] = vehicleInspectionRepository();
$missingLicense = $repository->findByRegistrationPlate('SYNTHETIC-001');
vehicleInspectionAssert($missingLicense['drivingLicenseType'] === 'TYPE-1', 'Valid matching employee did not resolve license type.');

[$repository, $admin] = vehicleInspectionRepository();
$admin->employees[0]['DRIVER_LC_TYPE'] = null;
vehicleInspectionAssert($repository->findByRegistrationPlate('SYNTHETIC-001')['drivingLicenseType'] === null, 'Missing license type was not normalized to null.');

[$repository, $admin] = vehicleInspectionRepository();
$admin->employees[0]['FNAME'] = 'Conflicting';
$conflict = $repository->findByRegistrationPlate('SYNTHETIC-001');
vehicleInspectionAssert($conflict['driverName'] === 'Synthetic Driver', 'Vehicle master driver name was overwritten.');
vehicleInspectionAssert($conflict['drivingLicenseType'] === null, 'Conflicting driver identity returned a license type.');

[$repository] = vehicleInspectionRepository(['M_CUSTOMER' => null]);
vehicleInspectionAssert($repository->findByRegistrationPlate('SYNTHETIC-001')['customerFactory'] === null, 'Missing customer code was not null.');
[$repository, , $customer] = vehicleInspectionRepository();
$customer->customers = [];
$unmatchedCustomer = $repository->findByRegistrationPlate('SYNTHETIC-001');
vehicleInspectionAssert($unmatchedCustomer['customerFactory'] === null, 'Unmatched customer full name was not null.');
vehicleInspectionAssert($unmatchedCustomer['customerShortName'] === null, 'Unmatched customer short name was not null.');
[$repository, , $customer] = vehicleInspectionRepository();
$customer->customers[] = ['CODE' => 'FACTORY-001', 'FULL_NAME' => 'Synthetic Factory', 'SHORT_NAME' => 'Synthetic Co.'];
$duplicateCustomer = $repository->findByRegistrationPlate('SYNTHETIC-001');
vehicleInspectionAssert($duplicateCustomer['customerFactory'] === 'Synthetic Factory', 'Consistent duplicate customer names were not resolved.');
vehicleInspectionAssert($duplicateCustomer['customerShortName'] === 'Synthetic Co.', 'Consistent duplicate short names were not resolved.');
[$repository, , $customer] = vehicleInspectionRepository();
$customer->customers[] = ['CODE' => 'FACTORY-001', 'FULL_NAME' => 'Conflicting Synthetic Factory', 'SHORT_NAME' => 'Synthetic Co.'];
$conflictingNames = $repository->findByRegistrationPlate('SYNTHETIC-001');
vehicleInspectionAssert($conflictingNames['customerFactory'] === null, 'Conflicting duplicate customer names were not rejected.');
vehicleInspectionAssert($conflictingNames['customerShortName'] === 'Synthetic Co.', 'Unambiguous duplicate short name was discarded.');

[$repository, , $customer] = vehicleInspectionRepository();
$customer->customers[0]['SHORT_NAME'] = null;
vehicleInspectionAssert(
    $repository->findByRegistrationPlate('SYNTHETIC-001')['customerShortName'] === null,
    'Missing customer short name was not normalized to null.'
);

[$repository, , $customer] = vehicleInspectionRepository();
$customer->customers[0]['FULL_NAME'] = null;
$missingFullName = $repository->findByRegistrationPlate('SYNTHETIC-001');
vehicleInspectionAssert($missingFullName['customerFactory'] === null, 'Missing customer full name was not normalized to null.');
vehicleInspectionAssert($missingFullName['customerShortName'] === 'Synthetic Co.', 'A valid short name was lost when the full name was missing.');

[$repository, , $customer] = vehicleInspectionRepository();
$customer->customers[] = ['CODE' => 'FACTORY-001', 'FULL_NAME' => 'Synthetic Factory', 'SHORT_NAME' => 'Other Co.'];
$conflictingShortNames = $repository->findByRegistrationPlate('SYNTHETIC-001');
vehicleInspectionAssert($conflictingShortNames['customerFactory'] === 'Synthetic Factory', 'Conflicting short names changed the existing full-name resolution.');
vehicleInspectionAssert($conflictingShortNames['customerShortName'] === null, 'Conflicting duplicate short names were not rejected.');

[$repository, $admin] = vehicleInspectionRepository();
$admin->failOn = 'vehicle';
try {
    $repository->findByRegistrationPlate('SYNTHETIC-001');
    throw new RuntimeException('Database exception was converted to a not-found result.');
} catch (PDOException $exception) {
}

[$repository] = vehicleInspectionRepository(['ID' => '00042']);
vehicleInspectionAssert($repository->findByRegistrationPlate('SYNTHETIC-001')['vehicleId'] === '00042', 'String primary key was not preserved.');

try {
    [$repository] = vehicleInspectionRepository();
    $repository->findByRegistrationPlate('   ');
    throw new RuntimeException('Blank registration plate was accepted.');
} catch (InvalidArgumentException $exception) {
}

foreach (['BUS', 'MINIBUS', 'VAN', 'PICKUP', 'VEHICLE_ADDON', null, 'UNEXPECTED'] as $type) {
    [$repository] = vehicleInspectionRepository(['VH_TYPE' => $type]);
    vehicleInspectionAssert(
        $repository->findByRegistrationPlate('SYNTHETIC-001')['vehicleType'] === $type,
        'Vehicle type was mapped or lost for ' . (string) $type . '.'
    );
}

[$repository, $admin, $customer] = vehicleInspectionRepository();
$admin->vehicles = [
    ['ID' => 12, 'VH_REGIS_PLATE' => 'BUS-TEST-001', 'VH_TYPE' => 'BUS', 'M_CUSTOMER' => 'FACTORY-001'],
    ['ID' => 10, 'VH_REGIS_PLATE' => 'TEST-002', 'VH_TYPE' => 'VAN', 'M_CUSTOMER' => 'FACTORY-001'],
    ['ID' => 11, 'VH_REGIS_PLATE' => 'TEST-001', 'VH_TYPE' => 'MINIBUS', 'M_CUSTOMER' => 'MISSING'],
    ['ID' => 13, 'VH_REGIS_PLATE' => "\xE0\xB8\x97\xE0\xB8\xB0\xE0\xB9\x80\xE0\xB8\x9A\xE0\xB8\xB5\xE0\xB8\xA2\xE0\xB8\x99-TEST", 'VH_TYPE' => 'VEHICLE_ADDON', 'M_CUSTOMER' => 'FACTORY-001'],
    ['ID' => 14, 'VH_REGIS_PLATE' => 'TEST%_LITERAL', 'VH_TYPE' => null, 'M_CUSTOMER' => 'FACTORY-001'],
];
$customerLookupsBeforeSearch = count($customer->executed);
$search = $repository->searchByRegistrationPlate('TEST', 2, 0);
vehicleInspectionAssert($search['total'] === 5 && count($search['records']) === 2, 'Partial vehicle search total or limit was incorrect.');
vehicleInspectionAssert(count(array_filter($admin->executed, fn ($query) => str_contains($query['sql'], 'ORDER BY VH_REGIS_PLATE ASC, ID ASC'))) === 1, 'Vehicle results were not deterministically ordered.');
vehicleInspectionAssert(str_contains($admin->executed[0]['sql'], "ESCAPE '!'") && str_contains($admin->executed[0]['bindings'][':plate_pattern'][0], '%'), 'Search did not use escaped prepared LIKE matching.');
vehicleInspectionAssert(count($customer->executed) - $customerLookupsBeforeSearch === 1, 'Customer lookup used N+1 queries.');
$firstPageIds = array_column($search['records'], 'vehicleId');
$laterPage = $repository->searchByRegistrationPlate('TEST', 2, 2);
vehicleInspectionAssert(count(array_intersect($firstPageIds, array_column($laterPage['records'], 'vehicleId'))) === 0, 'Pagination repeated results across pages.');
$empty = $repository->searchByRegistrationPlate('NO-MATCH');
vehicleInspectionAssert($empty === ['records' => [], 'total' => 0], 'No-match search did not return an empty result.');
$literalWildcard = $repository->searchByRegistrationPlate('%_');
vehicleInspectionAssert($literalWildcard['total'] === 1 && $literalWildcard['records'][0]['registrationPlate'] === 'TEST%_LITERAL', 'LIKE wildcard characters were not treated literally.');
$thaiSearch = $repository->searchByRegistrationPlate("\xE0\xB8\x97\xE0\xB8\xB0\xE0\xB9\x80\xE0\xB8\x9A");
vehicleInspectionAssert($thaiSearch['total'] === 1, 'Thai registration keyword did not match.');
$customer->customers[] = ['CODE' => 'FACTORY-001', 'SHORT_NAME' => 'Different Synthetic Co.'];
$ambiguous = $repository->searchByRegistrationPlate('BUS-TEST');
vehicleInspectionAssert($ambiguous['records'][0]['customerShortName'] === null, 'Ambiguous customer short name was not null.');
$injection = $repository->searchByRegistrationPlate("' OR 1=1 --");
vehicleInspectionAssert($injection['total'] === 0, 'SQL-like input was interpreted as SQL.');

echo "VehicleInspectionRepository tests passed.\n";
