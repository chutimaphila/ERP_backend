<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';
require_once __DIR__ . '/../objects/VehicleUpdateRepository.php';

function vehicleUpdateAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function vehicleUpdateReject(array $fields): void
{
    try {
        VehicleUpdateValidator::validateFields($fields);
    } catch (VehicleFieldValidationException $exception) {
        return;
    }
    throw new RuntimeException('Invalid Vehicle Update fields were accepted.');
}

/** employee_mt stand-in: only EMP-1 is a working driver. */
final class VehicleUpdateEmployeeStatement extends PDOStatement
{
    private string $code = '';
    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = PDO::PARAM_STR) { $this->code = $value; return true; }
    #[\ReturnTypeWillChange]
    public function execute($params = null) { return true; }
    #[\ReturnTypeWillChange]
    public function fetchAll($mode = null, $className = null, $constructorArguments = null, ...$args)
    {
        return $this->code === 'EMP-1' ? [['FNAME' => ' Synthetic ', 'LNAME' => 'Driver']] : [];
    }
}

final class VehicleUpdateEmployeePdo extends PDO
{
    public function __construct() {}
    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        if (strpos($query, 'RESIGN IS NULL') === false) throw new RuntimeException('Resigned drivers are not excluded.');
        return new VehicleUpdateEmployeeStatement();
    }
}

final class VehicleUpdateFixtureStatement extends PDOStatement
{
    private VehicleUpdateFixturePdo $connection;
    private string $sql;
    private array $bindings = [];
    private array $rows = [];
    private bool $fetched = false;

    public function __construct(VehicleUpdateFixturePdo $connection, string $sql)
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
        if (strpos($this->sql, 'SELECT ID FROM kpattgroup_admin.vehicles_data') === 0) {
            $id = (int) ($this->bindings[':vehicle_id'] ?? 0);
            $this->rows = isset($this->connection->vehicles[$id]) ? [['ID' => $id]] : [];
            return true;
        }
        if (strpos($this->sql, 'FROM customer_data WHERE CODE = :code') !== false) {
            $code = $this->bindings[':code'] ?? null;
            foreach ($this->connection->customers as $customer) {
                if (is_string($customer['CODE'] ?? null) && is_string($code) && strcasecmp($customer['CODE'], $code) === 0) {
                    $this->rows[] = $customer;
                    if (count($this->rows) === 2) break;
                }
            }
            return true;
        }
        if (strpos($this->sql, 'UPDATE kpattgroup_admin.vehicles_data SET ') === 0) {
            if ($this->connection->failUpdate) {
                throw new PDOException('Synthetic database constraint.', 23000);
            }
            $id = (int) ($this->bindings[':vehicle_id'] ?? 0);
            if (!isset($this->connection->vehicles[$id])) return true;
            preg_match_all('/\b([A-Z_]+) = :vehicle_field_([0-9]+)/', $this->sql, $assignments, PREG_SET_ORDER);
            foreach ($assignments as $assignment) {
                $this->connection->vehicles[$id][$assignment[1]] = $this->bindings[':vehicle_field_' . $assignment[2]];
            }
            $this->connection->vehicles[$id]['UDATE'] = $this->bindings[':vehicle_updated_at'];
            return true;
        }
        throw new RuntimeException('Unexpected synthetic Vehicle Update query.');
    }

    #[\ReturnTypeWillChange]
    public function fetch($mode = PDO::FETCH_DEFAULT, $cursorOrientation = PDO::FETCH_ORI_NEXT, $cursorOffset = 0)
    {
        if ($this->fetched || $this->rows === []) return false;
        $this->fetched = true;
        return $this->rows[0];
    }

    #[\ReturnTypeWillChange]
    public function fetchAll($mode = null, $className = null, $constructorArguments = null, ...$args)
    {
        return $this->rows;
    }
}

final class VehicleUpdateFixturePdo extends PDO
{
    public array $vehicles;
    public array $customers;
    public array $queries = [];
    public bool $failUpdate = false;
    private bool $transaction = false;
    private array $snapshot = [];

    public function __construct(array $vehicles = [], array $customers = [])
    {
        $this->vehicles = $vehicles;
        $this->customers = $customers;
    }

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        return new VehicleUpdateFixtureStatement($this, $query);
    }

    #[\ReturnTypeWillChange]
    public function beginTransaction()
    {
        $this->snapshot = $this->vehicles;
        $this->transaction = true;
        return true;
    }

    #[\ReturnTypeWillChange]
    public function commit()
    {
        $this->transaction = false;
        return true;
    }

    #[\ReturnTypeWillChange]
    public function rollBack()
    {
        $this->vehicles = $this->snapshot;
        $this->transaction = false;
        return true;
    }

    #[\ReturnTypeWillChange]
    public function inTransaction()
    {
        return $this->transaction;
    }
}

$roles = ['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'];
$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
foreach ($roles as $role) {
    vehicleUpdateAssert($policy->allows($role, Permission::VEHICLE_READ), 'Vehicle read permission changed for ' . $role . '.');
    vehicleUpdateAssert($policy->allows($role, Permission::VEHICLE_UPDATE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'Vehicle update is not Admin-only.');
}
vehicleUpdateAssert(!$policy->allows('Admin Preview', Permission::VEHICLE_UPDATE), 'Preview role obtained vehicle.update.');

$expectedEditableFields = [
    'VH_CODE', 'VH_TYPE', 'VH_REGIS_DATE', 'VH_GPS', 'VH_CHECKUP_DATE', 'VH_MIDYEAR_CHECKUP_DATE',
    'INRC_NAME', 'INRC_POLICY_NO', 'INRC_EXP_DATE', 'ACT_NAME', 'ACT_POLICY_NO', 'ACT_EXP_DATE',
    'TAX_NUMBER', 'TAX_PAY_DATE', 'TAX_EXP_DATE', 'TAX_REF_NO', 'DRIVER_CODE_OLD', 'DRIVER_NAME',
    'OWNER_NAME', 'OWNER_ADDRESS', 'OWNER_DISTRICTS', 'OWNER_AMPHURES', 'OWNER_PROVINCES',
    'OWNER_ZIPCODE', 'OWNER_TEL', 'M_CUSTOMER', 'DRIVER_CODE',
];
$actualEditableFields = array_merge(
    array_keys(VehicleUpdateValidator::editableFieldLengths()),
    VehicleUpdateValidator::editableDateFields()
);
sort($actualEditableFields);
$expectedSortedFields = $expectedEditableFields;
sort($expectedSortedFields);
vehicleUpdateAssert($actualEditableFields === $expectedSortedFields, 'Editable field allowlist differs from the approved business fields.');

$validFields = [
    'DRIVER_CODE_OLD' => 'OLD-42',
    'OWNER_ADDRESS' => "Synthetic street'; DROP TABLE vehicles_data; --",
    'VH_GPS' => null,
    'TAX_EXP_DATE' => '2026-02-28',
];
VehicleUpdateValidator::validateFields($validFields);
// Form dates must already be C.E. (owner request 2026-12-22): a B.E. year is refused, not converted.
vehicleUpdateReject(['TAX_EXP_DATE' => '2569-02-28']);
vehicleUpdateReject(['ID' => 42]);
vehicleUpdateReject(['VH_REGIS_PLATE' => 'NEW-PLATE']);
vehicleUpdateReject(['VH_REGIS_PROVINCE' => 'New Province']);
vehicleUpdateReject(['DRIVER_CODE' => 'TOOLONG']);
vehicleUpdateReject(['VH_REGIS_FILENAME' => 'synthetic.pdf']);
vehicleUpdateReject(['VH_CHECKUP_FILENAME' => null]);
vehicleUpdateReject(['UDATE' => '2026-12-11 10:00:00']);
vehicleUpdateReject(['CDATE' => '2026-12-11 10:00:00']);
vehicleUpdateReject(['INPUT_BY' => 'client']);
vehicleUpdateReject(['ROLE' => 'Admin']);
vehicleUpdateReject(['VH_CODE' => null]);
vehicleUpdateReject(['VH_TYPE' => str_repeat('T', 51)]);
vehicleUpdateReject(['OWNER_NAME' => "🚀" . str_repeat('A', 100)]);
vehicleUpdateReject(['M_CUSTOMER' => '']);
vehicleUpdateReject(['TAX_EXP_DATE' => '2026-02-30']);
vehicleUpdateReject(['VH_GPS' => ['not', 'a', 'string']]);

$parsed = VehicleUpdateValidator::fromJson('{"id":"42","fields":{"DRIVER_CODE_OLD":"OLD-42"}}');
vehicleUpdateAssert($parsed['id'] === 42 && $parsed['fields']['DRIVER_CODE_OLD'] === 'OLD-42', 'Update request JSON was not parsed.');
foreach ([
    '[]', '{"id":42,"fields":[]}', '{"id":0,"fields":{"VH_GPS":"GPS"}}',
    '{"id":42,"role":"Admin","fields":{"VH_GPS":"GPS"}}',
    '{"id":42,"fields":{"ID":7}}', '{bad json',
] as $invalidJson) {
    try {
        VehicleUpdateValidator::fromJson($invalidJson);
    } catch (InvalidArgumentException $exception) {
        continue;
    }
    throw new RuntimeException('Invalid update request JSON was accepted.');
}

$fixtureRow = [
    'ID' => 42,
    'VH_CODE' => 'VAN-42',
    'DRIVER_CODE_OLD' => 'OLD-OLD',
    'VH_REGIS_FILENAME' => 'existing-registration.pdf',
    'VH_CHECKUP_FILENAME' => null,
    'INRC_FILENAME' => 'existing-insurance.pdf',
    'ACT_FILENAME' => null,
    'TAX_FILENAME' => 'existing-tax.pdf',
    'M_CUSTOMER' => 'C001',
    'UDATE' => '2026-01-01 00:00:00',
];
$writeDb = new VehicleUpdateFixturePdo([42 => $fixtureRow]);
$customerDb = new VehicleUpdateFixturePdo([], [
    ['CODE' => 'C001', 'SHORT_NAME' => 'Synthetic Customer', 'FULL_NAME' => 'Synthetic Customer Ltd.'],
]);
$repository = new VehicleUpdateRepository($writeDb, $customerDb, static function (): string { return '2026-12-11 12:13:14'; });
vehicleUpdateAssert($repository->update(42, $validFields), 'Valid partial update failed.');
vehicleUpdateAssert($writeDb->vehicles[42]['DRIVER_CODE_OLD'] === 'OLD-42', 'Editable DRIVER_CODE_OLD was not updated.');
vehicleUpdateAssert($writeDb->vehicles[42]['VH_GPS'] === null, 'Nullable business field did not accept NULL.');
vehicleUpdateAssert($writeDb->vehicles[42]['TAX_EXP_DATE'] === '2026-02-28', 'Valid C.E. date was not preserved.');
vehicleUpdateAssert($writeDb->vehicles[42]['UDATE'] === '2026-12-11 12:13:14', 'Backend timestamp was not applied.');
vehicleUpdateAssert($writeDb->vehicles[42]['VH_REGIS_FILENAME'] === $fixtureRow['VH_REGIS_FILENAME'], 'Registration document reference changed.');
vehicleUpdateAssert($writeDb->vehicles[42]['INRC_FILENAME'] === $fixtureRow['INRC_FILENAME'], 'Insurance document reference changed.');
vehicleUpdateAssert($writeDb->vehicles[42]['VH_CODE'] === 'VAN-42', 'Unspecified field changed during partial update.');
$updateQuery = end($writeDb->queries);
vehicleUpdateAssert(strpos($updateQuery['sql'], 'VH_CODE =') === false, 'Partial update included an unspecified field.');
vehicleUpdateAssert(strpos($updateQuery['sql'], 'UDATE = :vehicle_updated_at') !== false, 'Backend UDATE was not included.');
vehicleUpdateAssert(in_array($validFields['OWNER_ADDRESS'], $updateQuery['bindings'], true), 'Client value was not passed as a prepared binding.');
vehicleUpdateAssert(strpos($updateQuery['sql'], 'DROP TABLE') === false, 'Client data was interpolated into SQL.');

$customerWriteDb = new VehicleUpdateFixturePdo([42 => $fixtureRow]);
$customerRepository = new VehicleUpdateRepository($customerWriteDb, $customerDb, static function (): string { return '2026-12-11 12:13:14'; });
vehicleUpdateAssert($customerRepository->update(42, ['M_CUSTOMER' => 'C001']), 'Valid customer CODE was rejected.');
vehicleUpdateAssert($customerWriteDb->vehicles[42]['M_CUSTOMER'] === 'C001', 'Customer CODE was not stored.');
$clearCustomerDb = new VehicleUpdateFixturePdo([42 => $fixtureRow]);
$clearRepository = new VehicleUpdateRepository($clearCustomerDb, $customerDb, static function (): string { return '2026-12-11 12:13:14'; });
vehicleUpdateAssert($clearRepository->update(42, ['M_CUSTOMER' => null]), 'Clearing the regular customer was rejected.');
vehicleUpdateAssert($clearCustomerDb->vehicles[42]['M_CUSTOMER'] === null, 'Regular customer was not cleared to NULL.');
$canonicalCustomerDb = new VehicleUpdateFixturePdo([42 => $fixtureRow]);
$canonicalRepository = new VehicleUpdateRepository($canonicalCustomerDb, $customerDb, static function (): string { return '2026-12-11 12:13:14'; });
vehicleUpdateAssert($canonicalRepository->update(42, ['M_CUSTOMER' => 'c001']), 'Case-insensitive customer CODE lookup failed.');
vehicleUpdateAssert($canonicalCustomerDb->vehicles[42]['M_CUSTOMER'] === 'C001', 'Client casing was stored instead of canonical customer CODE.');

$unknownCustomerDb = new VehicleUpdateFixturePdo([42 => $fixtureRow]);
$unknownCustomerRepository = new VehicleUpdateRepository($unknownCustomerDb, $customerDb);
try {
    $unknownCustomerRepository->update(42, ['M_CUSTOMER' => 'C999']);
    throw new RuntimeException('Unknown customer CODE was accepted.');
} catch (VehicleFieldValidationException $exception) {
    vehicleUpdateAssert($unknownCustomerDb->vehicles[42] === $fixtureRow, 'Unknown customer failure changed vehicle data.');
    vehicleUpdateAssert(!$unknownCustomerDb->inTransaction(), 'Unknown customer failure did not roll back.');
}

$ambiguousCustomerDb = new VehicleUpdateFixturePdo([42 => $fixtureRow]);
$duplicateCustomers = new VehicleUpdateFixturePdo([], [
    ['CODE' => 'C001', 'SHORT_NAME' => 'Name A', 'FULL_NAME' => 'Name A Ltd.'],
    ['CODE' => 'C001', 'SHORT_NAME' => 'Name B', 'FULL_NAME' => 'Name B Ltd.'],
]);
try {
    (new VehicleUpdateRepository($ambiguousCustomerDb, $duplicateCustomers))->update(42, ['M_CUSTOMER' => 'C001']);
    throw new RuntimeException('Ambiguous customer CODE was accepted.');
} catch (VehicleFieldValidationException $exception) {
    vehicleUpdateAssert(!$ambiguousCustomerDb->inTransaction(), 'Ambiguous customer failure did not roll back.');
}

$driverDb = new VehicleUpdateFixturePdo([42 => $fixtureRow]);
$driverRepository = new VehicleUpdateRepository($driverDb, $customerDb, null, new VehicleUpdateEmployeePdo());
$driverRepository->update(42, ['DRIVER_CODE' => 'EMP-1', 'DRIVER_NAME' => 'Client Name']);
vehicleUpdateAssert($driverDb->vehicles[42]['DRIVER_CODE'] === 'EMP-1' && $driverDb->vehicles[42]['DRIVER_NAME'] === 'Synthetic Driver', 'Driver name did not follow the driver code.');
try {
    $driverRepository->update(42, ['DRIVER_CODE' => 'EMP-9']);
    throw new RuntimeException('Resigned or unknown driver was accepted.');
} catch (VehicleFieldValidationException $exception) {
    vehicleUpdateAssert($driverDb->vehicles[42]['DRIVER_CODE'] === 'EMP-1', 'Rejected driver changed vehicle data.');
}
$driverRepository->update(42, ['DRIVER_CODE' => null]);
vehicleUpdateAssert($driverDb->vehicles[42]['DRIVER_CODE'] === null && $driverDb->vehicles[42]['DRIVER_NAME'] === null, 'Removing the driver kept a name.');

$missingDb = new VehicleUpdateFixturePdo([]);
vehicleUpdateAssert(!(new VehicleUpdateRepository($missingDb, $customerDb))->update(404, ['VH_GPS' => 'GPS']), 'Missing vehicle was reported as updated.');
vehicleUpdateAssert(!$missingDb->inTransaction(), 'Missing vehicle transaction was not closed.');

$failureDb = new VehicleUpdateFixturePdo([42 => $fixtureRow]);
$failureDb->failUpdate = true;
try {
    (new VehicleUpdateRepository($failureDb, $customerDb))->update(42, ['VH_CODE' => 'DUPLICATE']);
    throw new RuntimeException('Synthetic constraint failure was not propagated.');
} catch (PDOException $exception) {
    vehicleUpdateAssert($exception->getCode() === 23000, 'Synthetic database constraint category changed.');
    vehicleUpdateAssert($failureDb->vehicles[42] === $fixtureRow, 'Failed database update did not roll back fixture data.');
    vehicleUpdateAssert(!$failureDb->inTransaction(), 'Failed database update left a transaction open.');
}

echo "VehicleUpdateRepository tests passed.\n";
