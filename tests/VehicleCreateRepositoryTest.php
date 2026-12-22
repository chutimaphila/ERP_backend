<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';
require_once __DIR__ . '/../objects/VehicleCreateRepository.php';

function vehicleCreateAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function vehicleCreateReject(array $fields): void
{
    try { VehicleCreateValidator::validateFields($fields); }
    catch (VehicleCreateValidationException $exception) { return; }
    throw new RuntimeException('Invalid Vehicle Create fields were accepted.');
}

final class VehicleCreateFixtureStatement extends PDOStatement
{
    private VehicleCreateFixturePdo $connection;
    private string $sql;
    private array $bindings = [];
    private array $rows = [];

    public function __construct(VehicleCreateFixturePdo $connection, string $sql) { $this->connection = $connection; $this->sql = $sql; }
    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = PDO::PARAM_STR) { $this->bindings[$param] = $value; return true; }
    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        $this->connection->queries[] = ['sql' => $this->sql, 'bindings' => $this->bindings];
        if (strpos($this->sql, 'FROM customer_data WHERE CODE = :code') !== false) {
            foreach ($this->connection->customers as $customer) {
                if (is_string($customer['CODE'] ?? null) && strcasecmp($customer['CODE'], (string) ($this->bindings[':code'] ?? '')) === 0) {
                    $this->rows[] = $customer;
                    if (count($this->rows) === 2) break;
                }
            }
            return true;
        }
        if (strpos($this->sql, 'INSERT INTO kpattgroup_admin.vehicles_data (') === 0) {
            if ($this->connection->failInsert) throw new PDOException('Synthetic insert failure.', 23000);
            preg_match_all('/:(vehicle_field_[0-9]+)/', $this->sql, $matches);
            $row = [];
            foreach ($matches[1] as $index => $placeholder) {
                preg_match('/\b([A-Z_]+)\b/', $this->sql, $columnMatches);
                $columns = $this->connection->lastColumns;
                $field = $columns[$index] ?? null;
                if ($field === null) throw new RuntimeException('Synthetic INSERT column mapping failed.');
                $row[$field] = $this->bindings[':' . $placeholder] ?? null;
            }
            $this->connection->lastInsertedRow = $row;
            $this->connection->generatedId = '321';
            return true;
        }
        throw new RuntimeException('Unexpected synthetic Vehicle Create query.');
    }
    #[\ReturnTypeWillChange]
    public function fetchAll($mode = null, $className = null, $constructorArguments = null, ...$args) { return $this->rows; }
}

final class VehicleCreateFixturePdo extends PDO
{
    public array $customers = [];
    public array $queries = [];
    public array $lastInsertedRow = [];
    public array $lastColumns = [];
    public string $generatedId = '0';
    public bool $failInsert = false;
    private bool $transaction = false;
    public bool $committed = false;
    public bool $rolledBack = false;

    public function __construct(array $customers = []) { $this->customers = $customers; }
    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        if (strpos($query, 'INSERT INTO kpattgroup_admin.vehicles_data (') === 0) {
            preg_match('/\((.*?)\) VALUES/s', $query, $matches);
            $this->lastColumns = array_map('trim', explode(',', $matches[1] ?? ''));
        }
        return new VehicleCreateFixtureStatement($this, $query);
    }
    public function beginTransaction(): bool { $this->transaction = true; return true; }
    public function inTransaction(): bool { return $this->transaction; }
    public function commit(): bool { $this->transaction = false; $this->committed = true; return true; }
    public function rollBack(): bool { $this->transaction = false; $this->rolledBack = true; return true; }
    #[\ReturnTypeWillChange]
    public function lastInsertId($name = null) { return $this->generatedId; }
}

$required = [
    'VH_CODE' => 'SYN-CREATE', 'VH_TYPE' => 'TRUCK',
    'VH_REGIS_PLATE' => 'SYN-PLATE', 'VH_REGIS_PROVINCE' => 'Province X',
];
vehicleCreateAssert(VehicleCreateValidator::validateFields($required) === $required, 'Required fields were changed.');
vehicleCreateAssert(VehicleCreateValidator::fromJson(json_encode(['fields' => $required], JSON_THROW_ON_ERROR)) === $required, 'Valid create JSON was not parsed.');
foreach (['{', '[]', '{"id":1,"fields":{}}', '{"fields":[]}'] as $invalidJson) {
    try { VehicleCreateValidator::fromJson($invalidJson); }
    catch (InvalidArgumentException $exception) { continue; }
    throw new RuntimeException('Invalid create JSON shape was accepted.');
}
$blankCode = array_replace($required, ['VH_CODE' => '']);
vehicleCreateAssert(VehicleCreateValidator::validateFields($blankCode) === $blankCode, 'Blank vehicle code was rejected.');
$nullable = $required + ['VH_REGIS_FILENAME' => null];
vehicleCreateReject($nullable);
foreach ([
    ['VH_CODE' => 'SYN'],
    $required + ['ID' => 77],
    $required + ['DRIVER_CODE' => 'TOOLONG'],
    $required + ['INPUT_BY' => 'client'],
    $required + ['CDATE' => '2026-12-11 10:00:00'],
    $required + ['VH_REGIS_FILENAME' => 'fake.pdf'],
    $required + ['UNLISTED' => 'value'],
    array_replace($required, ['VH_REGIS_PROVINCE' => str_repeat('x', 51)]),
    array_replace($required, ['VH_REGIS_PLATE' => '']),
    array_replace($required, ['VH_REGIS_DATE' => '2026-02-30']),
    array_replace($required, ['M_CUSTOMER' => '']),
] as $invalid) vehicleCreateReject($invalid);

$validDate = $required + ['VH_REGIS_DATE' => '2026-12-11', 'M_CUSTOMER' => 'c0001'];
$customer = new VehicleCreateFixturePdo([['CODE' => 'C0001', 'SHORT_NAME' => 'Synthetic', 'FULL_NAME' => 'Synthetic Customer']]);
$write = new VehicleCreateFixturePdo();
$repository = new VehicleCreateRepository($write, $customer, static function (): string { return '2026-12-11 12:00:00'; });
$id = $repository->create($validDate);
vehicleCreateAssert($id === 321, 'Generated ID was not returned.');
vehicleCreateAssert($write->committed && !$write->rolledBack, 'Successful create did not commit exactly once.');
vehicleCreateAssert($write->lastInsertedRow['CDATE'] === '2026-12-11 12:00:00' && $write->lastInsertedRow['UDATE'] === '2026-12-11 12:00:00', 'Backend timestamps were not set.');
vehicleCreateAssert($write->lastInsertedRow['M_CUSTOMER'] === 'C0001', 'Customer CODE was not canonicalized.');
vehicleCreateAssert(!isset($write->lastInsertedRow['ID'], $write->lastInsertedRow['DRIVER_CODE'], $write->lastInsertedRow['INPUT_BY']), 'Protected fields were inserted.');
vehicleCreateAssert(strpos($write->queries[0]['sql'], 'INSERT INTO kpattgroup_admin.vehicles_data') === 0, 'Write query targets the wrong table.');
vehicleCreateAssert($write->lastInsertedRow['VH_REGIS_FILENAME'] === '', 'A vehicle without a registration file must store an empty reference (NOT NULL column).');
$withFileWrite = new VehicleCreateFixturePdo();
$fileReference = base64_encode('1700000000_registor.pdf');
(new VehicleCreateRepository($withFileWrite, null))->create($required, ['VH_REGIS_FILENAME' => $fileReference]);
vehicleCreateAssert($withFileWrite->lastInsertedRow['VH_REGIS_FILENAME'] === $fileReference, 'Stored registration file reference was lost.');

// Only the plate is mandatory: type and province may be omitted and are stored as '' (NOT NULL columns).
$plateOnlyWrite = new VehicleCreateFixturePdo();
(new VehicleCreateRepository($plateOnlyWrite, null))->create(['VH_CODE' => '', 'VH_REGIS_PLATE' => 'SYN-1']);
vehicleCreateAssert($plateOnlyWrite->lastInsertedRow['VH_TYPE'] === '' && $plateOnlyWrite->lastInsertedRow['VH_REGIS_PROVINCE'] === '', 'Blank type/province were not stored as empty strings.');
vehicleCreateReject(['VH_CODE' => '', 'VH_TYPE' => '', 'VH_REGIS_PLATE' => '']);

$withoutCustomerWrite = new VehicleCreateFixturePdo();
$withoutCustomerId = (new VehicleCreateRepository($withoutCustomerWrite, new VehicleCreateFixturePdo()))->create($required);
vehicleCreateAssert($withoutCustomerId === 321 && !array_key_exists('M_CUSTOMER', $withoutCustomerWrite->lastInsertedRow), 'Optional customer CODE was forced into a new vehicle.');

foreach ([[], [['CODE' => 'C0001'], ['CODE' => 'c0001']]] as $customers) {
    $badWrite = new VehicleCreateFixturePdo();
    try {
        (new VehicleCreateRepository($badWrite, new VehicleCreateFixturePdo($customers)))->create($required + ['M_CUSTOMER' => 'C0001']);
        throw new RuntimeException('Unknown or ambiguous customer CODE was accepted.');
    } catch (VehicleCreateValidationException $exception) {
        vehicleCreateAssert(!$badWrite->committed && !$badWrite->rolledBack, 'Customer validation unexpectedly began a write transaction.');
    }
}

$failure = new VehicleCreateFixturePdo();
$failure->failInsert = true;
try {
    (new VehicleCreateRepository($failure, new VehicleCreateFixturePdo()))->create($required);
    throw new RuntimeException('Synthetic insert failure was ignored.');
} catch (PDOException $exception) {
    vehicleCreateAssert($failure->rolledBack && !$failure->committed, 'Failed insert did not roll back.');
}

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
foreach (['Account', 'Operation', 'Marketing', 'Maintenance', 'Managing Director', 'Safety'] as $role) {
    vehicleCreateAssert(!$policy->allows($role, Permission::VEHICLE_CREATE), $role . ' unexpectedly has vehicle.create.');
}
foreach (['Admin', 'AdminHR', 'AdminIT'] as $role) {
    vehicleCreateAssert($policy->allows($role, Permission::VEHICLE_CREATE), $role . ' is missing vehicle.create.');
}

vehicleCreateAssert(!$policy->allows('Admin Preview', Permission::VEHICLE_CREATE), 'Preview role obtained vehicle.create.');

echo "VehicleCreateRepository tests passed.\n";
