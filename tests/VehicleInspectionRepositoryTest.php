<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleInspectionRepository.php';

function vehicleInspectionAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class VehicleInspectionFixtureStatement extends PDOStatement
{
    private array $bindings = [];
    private array $rows = [];

    public function __construct(private VehicleInspectionFixturePdo $pdo, private string $sql)
    {
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bindings[$param] = [$value, $type];
        return true;
    }

    public function execute(?array $params = null): bool
    {
        $this->pdo->executed[] = ['sql' => $this->sql, 'bindings' => $this->bindings];
        if ($this->pdo->failOn === $this->table()) {
            throw new PDOException('Synthetic database failure.');
        }

        $needle = $this->bindings[
            $this->table() === 'vehicle' ? ':registration_plate_exact' :
            ($this->table() === 'employee' ? ':employee_code' : ':customer_code')
        ][0];
        $source = match ($this->table()) {
            'vehicle' => $this->pdo->vehicles,
            'employee' => $this->pdo->employees,
            default => $this->pdo->customers,
        };
        $key = match ($this->table()) {
            'vehicle' => 'VH_REGIS_PLATE',
            'employee' => 'EMPLOYEE_CODE',
            default => 'CODE',
        };
        foreach ($source as $row) {
            if (($row[$key] ?? null) === $needle) {
                $this->rows[] = match ($this->table()) {
                    'vehicle' => array_intersect_key($row, array_flip([
                        'ID', 'VH_REGIS_PLATE', 'DRIVER_CODE', 'DRIVER_NAME', 'M_CUSTOMER',
                    ])),
                    'employee' => array_intersect_key($row, array_flip([
                        'EMPLOYEE_CODE', 'FNAME', 'LNAME', 'DRIVER_LC_TYPE',
                    ])),
                    default => array_intersect_key($row, array_flip(['FULL_NAME', 'SHORT_NAME'])),
                };
            }
        }
        if ($this->table() === 'vehicle' || $this->table() === 'employee') {
            $this->rows = array_slice($this->rows, 0, 2);
        }
        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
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

    public function __construct(
        public array $vehicles = [],
        public array $employees = [],
        public array $customers = [],
        public ?string $failOn = null
    ) {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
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
    'driverName' => 'Synthetic Driver',
    'customerFactory' => 'Synthetic Factory',
    'customerShortName' => 'Synthetic Co.',
    'drivingLicenseType' => 'TYPE-1',
], 'Complete lookup did not return the expected public data shape.');
vehicleInspectionAssert(is_string($complete['vehicleId']), 'Vehicle ID was not converted to a string.');
vehicleInspectionAssert(array_keys($complete) === [
    'vehicleId', 'registrationPlate', 'driverName', 'customerFactory', 'customerShortName', 'drivingLicenseType',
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
vehicleInspectionAssert(!str_contains($admin->executed[0]['sql'], 'VH_TYPE'), 'Vehicle type was unnecessarily filtered.');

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
} catch (UnexpectedValueException) {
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
} catch (PDOException) {
}

[$repository] = vehicleInspectionRepository(['ID' => '00042']);
vehicleInspectionAssert($repository->findByRegistrationPlate('SYNTHETIC-001')['vehicleId'] === '00042', 'String primary key was not preserved.');

try {
    [$repository] = vehicleInspectionRepository();
    $repository->findByRegistrationPlate('   ');
    throw new RuntimeException('Blank registration plate was accepted.');
} catch (InvalidArgumentException) {
}

echo "VehicleInspectionRepository tests passed.\n";
