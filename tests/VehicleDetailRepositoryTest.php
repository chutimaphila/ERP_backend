<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleInformationRepository.php';

function vehicleDetailAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

final class VehicleDetailFixtureStatement extends PDOStatement
{
    private array $rows;
    private bool $fetched = false;
    private ?int $id = null;
    private array $customers;
    private string $sql;
    public function __construct(string $sql, array $vehicleRows, array $customers)
    {
        $this->sql = $sql;
        $this->rows = strpos($sql, 'FROM kpattgroup_admin.vehicles_data WHERE ID') === false ? [] : $vehicleRows;
        $this->customers = $customers;
    }
    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = PDO::PARAM_STR)
    {
        if ($param === ':vehicle_id') {
            $this->id = (int) $value;
            $this->rows = array_values(array_filter($this->rows, function (array $row): bool { return (int) $row['ID'] === $this->id; }));
        }
        if ($param === ':code') {
            $this->rows = array_values(array_filter($this->customers, function (array $row) use ($value): bool { return $row['CODE'] === $value; }));
            $this->rows = array_slice($this->rows, 0, 2);
        }
        return true;
    }
    #[\ReturnTypeWillChange]
    public function execute($params = null) { return true; }
    #[\ReturnTypeWillChange]
    public function fetch($mode = PDO::FETCH_DEFAULT, $cursorOrientation = PDO::FETCH_ORI_NEXT, $cursorOffset = 0)
    {
        if ($this->fetched || $this->rows === []) return false;
        $this->fetched = true;
        return $this->rows[0];
    }
    #[\ReturnTypeWillChange]
    public function fetchAll($mode = null, $className = null, $constructorArguments = null, ...$args) { return $this->rows; }
}

final class VehicleDetailFixturePdo extends PDO
{
    private array $vehicleRows;
    private array $customers;
    public array $queries = [];
    public function __construct(array $vehicleRows = [], array $customers = []) { $this->vehicleRows = $vehicleRows; $this->customers = $customers; }
    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        $this->queries[] = $query;
        return new VehicleDetailFixtureStatement($query, $this->vehicleRows, $this->customers);
    }
}

$row = [
    'ID' => 17, 'VH_CODE' => 'SYN-17', 'VH_TYPE' => 'VAN', 'VH_REGIS_PLATE' => 'SYN-PLATE',
    'VH_REGIS_PROVINCE' => 'Synthetic Province', 'VH_REGIS_DATE' => '2025-01-02', 'VH_GPS' => null,
    'VH_CHECKUP_DATE' => null, 'VH_MIDYEAR_CHECKUP_DATE' => null, 'INRC_NAME' => null,
    'INRC_POLICY_NO' => null, 'INRC_EXP_DATE' => '2569-06-30', 'ACT_NAME' => null, 'ACT_POLICY_NO' => null,
    'ACT_EXP_DATE' => '2569-04-05', 'TAX_NUMBER' => null, 'TAX_PAY_DATE' => null, 'TAX_EXP_DATE' => '2569-12-31',
    'TAX_REF_NO' => null, 'DRIVER_CODE' => 'SYN-EMP', 'DRIVER_CODE_OLD' => 'OLD-SYN-EMP',
    'DRIVER_NAME' => 'Synthetic Driver', 'OWNER_NAME' => 'Synthetic Owner', 'OWNER_ADDRESS' => null,
    'OWNER_DISTRICTS' => null, 'OWNER_AMPHURES' => null, 'OWNER_PROVINCES' => null, 'OWNER_ZIPCODE' => null,
    'OWNER_TEL' => null, 'UDATE' => '2026-12-10 10:00:00', 'CDATE' => '2025-01-01 10:00:00',
    'INPUT_BY' => 'Synthetic Creator', 'M_CUSTOMER' => 'C001', 'HAS_REGISTRATION_DOCUMENT' => 1,
    'HAS_CHECKUP_DOCUMENT' => 0, 'HAS_INSURANCE_DOCUMENT' => 1, 'HAS_ACT_DOCUMENT' => 0, 'HAS_TAX_DOCUMENT' => 1,
    'VH_REGIS_FILENAME' => 'PRIVATE-REGISTRATION-MARKER.pdf',
];
$vehicles = new VehicleDetailFixturePdo([$row], [
    ['CODE' => 'C001', 'SHORT_NAME' => 'Synthetic Customer', 'FULL_NAME' => 'Synthetic Customer Ltd.'],
]);
$customers = new VehicleDetailFixturePdo([], [
    ['CODE' => 'C001', 'SHORT_NAME' => 'Synthetic Customer', 'FULL_NAME' => 'Synthetic Customer Ltd.'],
]);
$repository = new VehicleInformationRepository($vehicles, $customers);
$detail = $repository->getById(17);
vehicleDetailAssert(is_array($detail) && $detail['ID'] === 17, 'Vehicle detail was not returned.');
vehicleDetailAssert($detail['CUSTOMER_SHORT_NAME'] === 'Synthetic Customer', 'Detail short-name mapping failed.');
vehicleDetailAssert($detail['CUSTOMER_FULL_NAME'] === 'Synthetic Customer Ltd.', 'Detail full-name mapping failed.');
vehicleDetailAssert($detail['TAX_EXP_DATE'] === '2026-12-31', 'Tax expiry normalization changed.');
vehicleDetailAssert($detail['INRC_EXP_DATE'] === '2026-06-30', 'Insurance expiry date was omitted or not normalized.');
vehicleDetailAssert($detail['ACT_EXP_DATE'] === '2026-04-05', 'ACT expiry date was omitted or not normalized.');
vehicleDetailAssert($detail['M_CUSTOMER'] === 'C001', 'Customer CODE was not retained for edit forms.');
vehicleDetailAssert($detail['DOCUMENTS']['registration'] === true && $detail['DOCUMENTS']['checkup'] === false, 'Document presence flags were not returned.');
vehicleDetailAssert(!array_key_exists('VH_REGIS_FILENAME', $detail), 'Raw document reference was exposed.');
vehicleDetailAssert(strpos(json_encode($detail), 'PRIVATE-REGISTRATION-MARKER.pdf') === false, 'Raw document filename leaked.');
vehicleDetailAssert(strpos($vehicles->queries[0], 'SELECT *') === false, 'Detail query used SELECT *.');
vehicleDetailAssert(strpos($vehicles->queries[0], ', VH_REGIS_FILENAME,') === false, 'Detail query selected a raw document reference.');
vehicleDetailAssert($repository->getById(404) === null, 'Missing vehicle detail was not represented as missing.');

$duplicateCustomers = new VehicleDetailFixturePdo([], [
    ['CODE' => 'C001', 'SHORT_NAME' => 'Name A', 'FULL_NAME' => 'Name A Ltd.'],
    ['CODE' => 'C001', 'SHORT_NAME' => 'Name B', 'FULL_NAME' => 'Name B Ltd.'],
]);
$ambiguousRepository = new VehicleInformationRepository($vehicles, $duplicateCustomers);
$ambiguousDetail = $ambiguousRepository->getById(17);
vehicleDetailAssert($ambiguousDetail['CUSTOMER_SHORT_NAME'] === null && $ambiguousDetail['CUSTOMER_FULL_NAME'] === null, 'Ambiguous customer mapping was not hidden.');

echo "VehicleDetailRepository tests passed.\n";
