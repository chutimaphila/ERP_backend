<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleExportRepository.php';

function vehicleExportRepositoryAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function lastVehicleExportQuery(VehicleExportFixturePdo $connection): array
{
    for ($index = count($connection->queries) - 1; $index >= 0; $index--) {
        if (strpos($connection->queries[$index]['sql'], 'FROM kpattgroup_admin.vehicles_data v') !== false) {
            return $connection->queries[$index];
        }
    }
    throw new RuntimeException('Vehicle export query was not executed.');
}

final class VehicleExportFixtureStatement extends PDOStatement
{
    private VehicleExportFixturePdo $connection;
    private string $sql;
    private array $bindings = [];
    private array $rows = [];

    public function __construct(VehicleExportFixturePdo $connection, string $sql)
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
        if (strpos($this->sql, 'FROM customer_data') !== false) {
            $codes = array_values(array_filter($this->bindings, 'is_string'));
            $this->rows = array_values(array_filter($this->connection->customers, static function (array $row) use ($codes): bool {
                return in_array($row['CODE'], $codes, true);
            }));
            return true;
        }
        $after = (int) ($this->bindings[':export_after_id'] ?? 0);
        $selected = [];
        foreach ($this->bindings as $name => $value) {
            if (strpos((string) $name, ':selected_id_') === 0) $selected[] = (int) $value;
        }
        $rows = array_values(array_filter($this->connection->vehicles, static function (array $row) use ($after, $selected): bool {
            return (int) $row['ID'] > $after && ($selected === [] || in_array((int) $row['ID'], $selected, true));
        }));
        usort($rows, static function (array $a, array $b): int { return $a['ID'] <=> $b['ID']; });
        $this->rows = array_slice($rows, 0, (int) ($this->bindings[':export_batch_size'] ?? 500));
        return true;
    }

    #[\ReturnTypeWillChange]
    public function fetchAll($mode = null, $className = null, $constructorArguments = null, ...$args)
    {
        return $this->rows;
    }
}

final class VehicleExportFixturePdo extends PDO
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
        return new VehicleExportFixtureStatement($this, $query);
    }
}

$vehicles = [];
for ($id = 1; $id <= 501; $id++) {
    $vehicles[] = [
        'ID' => $id, 'VH_CODE' => $id === 1 ? '=1+1' : 'VH-' . $id,
        'VH_TYPE' => 'Truck', 'VH_REGIS_PLATE' => $id === 3 ? "PLATE\nLINE3" : 'PLATE,"' . $id,
        'TAX_EXP_DATE' => '2026-12-31', 'ACT_EXP_DATE' => '2027-01-31',
        'INRC_EXP_DATE' => '2027-02-28', 'VH_REGIS_PROVINCE' => 'Chonburi',
        'UDATE' => '2026-12-10 12:00:00', 'VH_GPS' => 'GPS-X', 'OWNER_NAME' => 'Owner',
        'DRIVER_NAME' => 'Driver', 'M_CUSTOMER' => $id === 2 ? 'C002' : 'C001',
    ];
}
$vehicleDb = new VehicleExportFixturePdo($vehicles);
$customerDb = new VehicleExportFixturePdo([], [
    ['CODE' => 'C001', 'SHORT_NAME' => 'บริษัท, "ตัวอย่าง"'],
    ['CODE' => 'C002', 'SHORT_NAME' => 'Conflicting A'],
    ['CODE' => 'C002', 'SHORT_NAME' => 'Conflicting B'],
]);
$repository = new VehicleExportRepository($vehicleDb, $customerDb);
$today = new DateTimeImmutable('2026-12-10', new DateTimeZone('Asia/Bangkok'));

$allStream = fopen('php://temp', 'w+b');
$allCount = $repository->writeCsv($allStream, [
    'scope' => 'ALL', 'columns' => ['VH_CODE', 'VH_REGIS_PLATE', 'TAX_EXP_DATE', 'CUSTOMER_SHORT_NAME'],
    'filters' => ['keyword' => 'not-applied'],
], $today);
rewind($allStream);
$allCsv = stream_get_contents($allStream);
fclose($allStream);
vehicleExportRepositoryAssert($allCount === 501, 'ALL export was truncated to the Search page limit.');
vehicleExportRepositoryAssert(substr($allCsv, 0, 3) === "\xEF\xBB\xBF", 'CSV did not begin with a UTF-8 BOM.');
$csvStream = fopen('php://temp', 'w+b');
fwrite($csvStream, substr($allCsv, 3));
rewind($csvStream);
$csvHeaders = fgetcsv($csvStream, 0, ',', '"', '');
$firstCsvRow = fgetcsv($csvStream, 0, ',', '"', '');
$secondCsvRow = fgetcsv($csvStream, 0, ',', '"', '');
$thirdCsvRow = fgetcsv($csvStream, 0, ',', '"', '');
$parsedRows = 3;
while (fgetcsv($csvStream, 0, ',', '"', '') !== false) {
    $parsedRows++;
}
fclose($csvStream);
$expectedRowCount = 501;
vehicleExportRepositoryAssert($parsedRows === $expectedRowCount, 'CSV did not include every vehicle row and one header.');
$expectedHeaderFields = ['VH_CODE', 'VH_REGIS_PLATE', 'TAX_EXP_DATE', 'CUSTOMER_SHORT_NAME'];
$expectedHeaders = array_map(static function (string $field): string {
    return VehicleExportPolicy::columns()[$field];
}, $expectedHeaderFields);
vehicleExportRepositoryAssert($csvHeaders === $expectedHeaders, 'CSV headers or approved ordering changed.');
vehicleExportRepositoryAssert($firstCsvRow[1] === 'PLATE,"1' && $firstCsvRow[0] === "'=1+1", 'CSV escaping or formula protection failed.');
vehicleExportRepositoryAssert($secondCsvRow[3] === '', 'Ambiguous customer mapping did not produce an empty cell.');
vehicleExportRepositoryAssert($thirdCsvRow[1] === "PLATE\nLINE3", 'CSV newline escaping did not round-trip correctly.');
vehicleExportRepositoryAssert(strpos($allCsv, "'=1+1") !== false, 'Formula injection prefix was not protected in CSV.');
vehicleExportRepositoryAssert(strpos($allCsv, 'C002') === false, 'Ambiguous customer CODE was exported.');
vehicleExportRepositoryAssert(strpos($allCsv, 'C001') === false && strpos($allCsv, 'บริษัท,') !== false, 'Customer name mapping or raw CODE privacy is incorrect.');
vehicleExportRepositoryAssert(strpos($allCsv, 'VH_REGIS_FILENAME') === false && strpos($allCsv, 'VH-501') !== false, 'Document references were exposed or the last vehicle row was lost.');
$firstQuery = $vehicleDb->queries[0]['sql'];
vehicleExportRepositoryAssert(strpos($firstQuery, 'ORDER BY v.ID ASC LIMIT :export_batch_size') !== false && strpos($firstQuery, 'OFFSET') === false, 'Export is not deterministic keyset/batch iteration.');
vehicleExportRepositoryAssert(strpos($firstQuery, 'SELECT *') === false && strpos($firstQuery, 'FILENAME') === false, 'Export query selects arbitrary/document fields.');

$expandedStream = fopen('php://temp', 'w+b');
$repository->writeCsv($expandedStream, [
    'scope' => 'SELECTED', 'ids' => [1],
    'columns' => ['VH_REGIS_PROVINCE', 'ACT_EXP_DATE', 'INRC_EXP_DATE', 'UDATE'],
], $today);
rewind($expandedStream);
fread($expandedStream, 3);
$expandedHeaders = fgetcsv($expandedStream, 0, ',', '"', '');
$expandedRow = fgetcsv($expandedStream, 0, ',', '"', '');
fclose($expandedStream);
vehicleExportRepositoryAssert($expandedHeaders === [
    'จังหวัดทะเบียน', 'วันหมดอายุ พ.ร.บ.', 'วันหมดอายุประกัน', 'อัปเดตล่าสุด',
], 'Expanded export headers are incorrect.');
vehicleExportRepositoryAssert($expandedRow === [
    'Chonburi', '2027-01-31', '2027-02-28', '2026-12-10 12:00:00',
], 'Expanded export values are not sourced from the selected vehicle.');

$filteredStream = fopen('php://temp', 'w+b');
$repository->writeCsv($filteredStream, [
    'scope' => 'FILTERED', 'columns' => ['VH_CODE'],
    'filters' => ['keyword' => 'VAN', 'customer' => 'C001', 'gps' => '__MISSING__', 'tax_status' => '30_DAYS', 'owner' => 'OTHER'],
], $today);
fclose($filteredStream);
$filteredQuery = lastVehicleExportQuery($vehicleDb)['sql'];
vehicleExportRepositoryAssert(strpos($filteredQuery, 'VH_CODE LIKE') !== false && strpos($filteredQuery, 'M_CUSTOMER = :vehicle_customer') !== false, 'Filtered export does not reuse keyword/customer search logic.');
vehicleExportRepositoryAssert(strpos($filteredQuery, 'VH_GPS') !== false && strpos($filteredQuery, 'DATEDIFF') !== false && strpos($filteredQuery, 'OWNER_NAME') !== false, 'Filtered export does not apply GPS, tax status, and owner rules.');
vehicleExportRepositoryAssert(strpos($filteredQuery, 'OFFSET') === false && strpos($filteredQuery, ':vehicle_limit') === false, 'Filtered export applies Search pagination.');

$selectedStream = fopen('php://temp', 'w+b');
$selectedCount = $repository->writeCsv($selectedStream, [
    'scope' => 'SELECTED', 'columns' => ['VH_CODE'], 'ids' => [2, 4, 2],
], $today);
rewind($selectedStream);
$selectedCsv = stream_get_contents($selectedStream);
fclose($selectedStream);
vehicleExportRepositoryAssert($selectedCount === 2 && substr_count($selectedCsv, 'VH-2') === 1 && substr_count($selectedCsv, 'VH-4') === 1, 'SELECTED export escaped its ID set or duplicated a vehicle.');
$selectedQuery = lastVehicleExportQuery($vehicleDb);
vehicleExportRepositoryAssert(strpos($selectedQuery['sql'], 'v.ID IN (:selected_id_0, :selected_id_1)') !== false, 'Selected export did not bind only deduplicated IDs.');

$emptyVehicleDb = new VehicleExportFixturePdo([]);
$emptyRepo = new VehicleExportRepository($emptyVehicleDb, new VehicleExportFixturePdo());
$emptyStream = fopen('php://temp', 'w+b');
$emptyCount = $emptyRepo->writeCsv($emptyStream, ['scope' => 'ALL', 'columns' => ['VH_CODE']]);
rewind($emptyStream);
$emptyCsv = stream_get_contents($emptyStream);
fclose($emptyStream);
vehicleExportRepositoryAssert($emptyCount === 0 && strpos($emptyCsv, "\xEF\xBB\xBF") === 0 && substr_count($emptyCsv, "\n") === 1, 'Empty results do not produce a valid header-only CSV.');

echo "VehicleExportRepository tests passed.\n";
