<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../objects/DriverRelatedData.php';
require_once __DIR__ . '/../objects/DriverFieldPolicy.php';

function relatedAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class RelatedFixtureStatement extends PDOStatement
{
    private array $bindings = [];
    private array $rows = [];
    private $pdo;
    private $sql;

    public function __construct(RelatedFixturePdo $pdo, string $sql) { $this->pdo = $pdo; $this->sql = $sql; }
    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = PDO::PARAM_STR)
    {
        $this->bindings[$param] = $value;
        relatedAssert($type === PDO::PARAM_STR, 'Relationship keys must bind as strings.');
        return true;
    }
    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        $this->pdo->queries[] = $this->sql;
        $keys = array_values($this->bindings);
        if (str_contains($this->sql, 'customer_data')) {
            foreach ($this->pdo->customers as $row) {
                if (in_array($row['CODE'], $keys, true)) $this->rows[] = $row;
            }
        } else {
            foreach ($this->pdo->vehicles as $row) {
                if (in_array($row['DRIVER_CODE'], $keys, true)) $this->rows[] = $row;
            }
            usort($this->rows, static function (array $a, array $b): int {
                foreach (['DRIVER_CODE', 'VH_CODE', 'VH_REGIS_PLATE', 'VH_REGIS_PROVINCE', 'VH_TYPE'] as $field) {
                    $comparison = strcmp((string) $a[$field], (string) $b[$field]);
                    if ($comparison !== 0) return $comparison;
                }
                return 0;
            });
        }
        return true;
    }
    #[\ReturnTypeWillChange]
    public function fetchAll($mode = null, $className = null, $constructorArguments = null, ...$args) { return $this->rows; }
}

final class RelatedFixturePdo extends PDO
{
    public array $queries = [];
    public array $customers;
    public array $vehicles;
    public function __construct(array $customers = [], array $vehicles = []) { $this->customers = $customers; $this->vehicles = $vehicles; }
    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        return new RelatedFixtureStatement($this, $query);
    }
}

$customerDb = new RelatedFixturePdo([
    ['CODE' => 'C-SAME', 'FULL_NAME' => 'Synthetic customer', 'SHORT_NAME' => 'SC'],
    ['CODE' => 'C-SAME', 'FULL_NAME' => 'Synthetic customer', 'SHORT_NAME' => 'SC'],
    ['CODE' => 'C-CONFLICT', 'FULL_NAME' => 'Synthetic A', 'SHORT_NAME' => 'SA'],
    ['CODE' => 'C-CONFLICT', 'FULL_NAME' => 'Synthetic B', 'SHORT_NAME' => 'SB'],
]);
$vehicleDb = new RelatedFixturePdo([], [
    ['DRIVER_CODE' => '0007', 'DRIVER_NAME' => 'Old Alice Smith', 'VH_CODE' => 'V-OLD', 'VH_REGIS_PLATE' => 'P-OLD', 'VH_REGIS_PROVINCE' => 'Province X', 'VH_TYPE' => 'BUS'],
    ['DRIVER_CODE' => '0007', 'DRIVER_NAME' => ' Alice Smith ', 'VH_CODE' => 'V-B', 'VH_REGIS_PLATE' => 'P-B', 'VH_REGIS_PROVINCE' => 'Province B', 'VH_TYPE' => 'BUS'],
    ['DRIVER_CODE' => '0007', 'DRIVER_NAME' => 'Alice Smith', 'VH_CODE' => 'V-A', 'VH_REGIS_PLATE' => 'P-A', 'VH_REGIS_PROVINCE' => 'Province A', 'VH_TYPE' => 'VAN'],
    ['DRIVER_CODE' => '0007', 'DRIVER_NAME' => null, 'VH_CODE' => 'V-NULL', 'VH_REGIS_PLATE' => 'P-NULL', 'VH_REGIS_PROVINCE' => 'Province N', 'VH_TYPE' => 'BUS'],
    ['DRIVER_CODE' => '0007', 'DRIVER_NAME' => '', 'VH_CODE' => 'V-EMPTY', 'VH_REGIS_PLATE' => 'P-EMPTY', 'VH_REGIS_PROVINCE' => 'Province E', 'VH_TYPE' => 'BUS'],
    ['DRIVER_CODE' => '0007', 'DRIVER_NAME' => 'Alice Smith', 'VH_CODE' => 'V-DUP', 'VH_REGIS_PLATE' => 'P-DUP-1', 'VH_REGIS_PROVINCE' => 'Province D', 'VH_TYPE' => 'BUS'],
    ['DRIVER_CODE' => '0007', 'DRIVER_NAME' => 'Alice Smith', 'VH_CODE' => 'V-DUP', 'VH_REGIS_PLATE' => 'P-DUP-2', 'VH_REGIS_PROVINCE' => 'Province D', 'VH_TYPE' => 'BUS'],
    ['DRIVER_CODE' => '0008', 'DRIVER_NAME' => 'Alice Smith', 'VH_CODE' => 'V-CODE', 'VH_REGIS_PLATE' => 'P-CODE', 'VH_REGIS_PROVINCE' => 'Province C', 'VH_TYPE' => 'BUS'],
    ['DRIVER_CODE' => '0010', 'DRIVER_NAME' => 'A B C', 'VH_CODE' => 'V-SPACE', 'VH_REGIS_PLATE' => 'P-SPACE', 'VH_REGIS_PROVINCE' => 'Province S', 'VH_TYPE' => 'BUS'],
    ['DRIVER_CODE' => '0011', 'DRIVER_NAME' => 'Name Family', 'VH_CODE' => 'V-NAME', 'VH_REGIS_PLATE' => 'P-NAME', 'VH_REGIS_PROVINCE' => 'Province N', 'VH_TYPE' => 'BUS'],
]);
$input = [
    ['CODE' => 'synthetic-01', 'EMPLOYEE_CODE' => '0007', 'FNAME' => 'Alice', 'LNAME' => 'Smith', 'EMPLOYEE_TYPE' => 'Driver', 'M_CUSTOMER' => 'C-SAME'],
    ['CODE' => 'synthetic-02', 'EMPLOYEE_CODE' => '0008', 'FNAME' => 'Conflict', 'LNAME' => 'Name', 'M_CUSTOMER' => 'C-CONFLICT'],
    ['CODE' => 'synthetic-03', 'EMPLOYEE_CODE' => '0009', 'FNAME' => 'Missing', 'LNAME' => 'Customer', 'M_CUSTOMER' => 'C-MISSING'],
    ['CODE' => 'synthetic-04', 'EMPLOYEE_CODE' => '0010', 'FNAME' => 'A  B', 'LNAME' => 'C'],
    ['CODE' => 'synthetic-05', 'EMPLOYEE_CODE' => '0011', 'FNAME' => ' Name ', 'LNAME' => ' Family '],
    ['CODE' => 'synthetic-06', 'EMPLOYEE_CODE' => '0012', 'FNAME' => '', 'LNAME' => 'NoFirst'],
    ['CODE' => 'synthetic-07', 'EMPLOYEE_CODE' => '0013', 'FNAME' => 'NoLast', 'LNAME' => ''],
];
$enriched = (new DriverRelatedData($customerDb, $vehicleDb))->enrich($input);
relatedAssert(count($enriched) === count($input), 'Enrichment duplicated or removed driver rows.');
relatedAssert($enriched[0]['EMPLOYEE_CODE'] === '0007', 'Leading zero in employee code was lost.');
relatedAssert($enriched[0]['CUSTOMER_FULL_NAME'] === 'Synthetic customer', 'Identical customer duplicates were not collapsed.');
relatedAssert($enriched[1]['CUSTOMER_FULL_NAME'] === null && $enriched[1]['CUSTOMER_SHORT_NAME'] === null, 'Conflicting duplicate names must both be null.');
relatedAssert($enriched[2]['CUSTOMER_FULL_NAME'] === null && $enriched[2]['CUSTOMER_SHORT_NAME'] === null, 'Missing customer must map to null names.');
relatedAssert(count($enriched[0]['vehicles']) === 4, 'Matching vehicles were lost or nonmatching vehicles were retained.');
relatedAssert($enriched[0]['vehicles'][0]['VH_CODE'] === 'V-A', 'Vehicle order was not preserved after filtering.');
relatedAssert($enriched[0]['vehicles'][2]['VH_REGIS_PLATE'] === 'P-DUP-1' && $enriched[0]['vehicles'][3]['VH_REGIS_PLATE'] === 'P-DUP-2', 'Duplicate vehicle codes with distinct records were deduplicated or reordered.');
relatedAssert($enriched[1]['vehicles'] === [], 'Drivers without vehicles must return an empty list.');
relatedAssert($enriched[3]['vehicles'] === [], 'Internal whitespace differences must not fuzzy-match names.');
relatedAssert($enriched[4]['vehicles'][0]['VH_CODE'] === 'V-NAME', 'Leading/trailing name whitespace was not trimmed.');
relatedAssert($enriched[5]['vehicles'] === [] && $enriched[6]['vehicles'] === [], 'Drivers missing either name component must have no vehicles.');
relatedAssert(count($customerDb->queries) === 1 && count($vehicleDb->queries) === 1, 'Related rows were not fetched in batch queries.');
relatedAssert(str_contains($customerDb->queries[0], 'CODE IN (') && str_contains($vehicleDb->queries[0], 'DRIVER_CODE IN ('), 'Relationship reads must use batched IN queries.');
relatedAssert(str_contains($vehicleDb->queries[0], 'SELECT DRIVER_CODE, DRIVER_NAME, VH_CODE'), 'Vehicle query omitted the internal DRIVER_NAME candidate field.');
relatedAssert(str_contains($vehicleDb->queries[0], 'ORDER BY DRIVER_CODE, VH_CODE, VH_REGIS_PLATE, VH_REGIS_PROVINCE, VH_TYPE'), 'Vehicle query ordering changed.');
$titled = [];
foreach (['นาย  สมมติ  ทดสอบ', 'นายสมมติ ทดสอบ', 'นาย อื่น ทดสอบ', 'ดร. สมมติ ทดสอบ'] as $index => $storedName) {
    $titled[] = ['DRIVER_CODE' => '0020', 'DRIVER_NAME' => $storedName, 'VH_CODE' => 'T' . $index, 'VH_REGIS_PLATE' => 'P', 'VH_REGIS_PROVINCE' => 'X', 'VH_TYPE' => 'BUS'];
}
$titledRows = (new DriverRelatedData($customerDb, new RelatedFixturePdo([], $titled)))
    ->enrich([['EMPLOYEE_CODE' => '0020', 'FNAME' => 'สมมติ', 'LNAME' => 'ทดสอบ']]);
relatedAssert(array_column($titledRows[0]['vehicles'], 'VH_CODE') === ['T0', 'T1'], 'A title or doubled space changed which vehicles match.');

$apiRow = DriverFieldPolicy::toApiResponse($enriched[0]);
relatedAssert(array_keys($apiRow['vehicles'][0]) === ['VH_CODE', 'VH_REGIS_PLATE', 'VH_REGIS_PROVINCE', 'VH_TYPE'], 'Internal vehicle driver name leaked into API response.');
$csv = DriverFieldPolicy::toCsvRow($enriched[0] + ['EMPLOYEE_TYPE' => 'Driver']);
relatedAssert($csv['VH_CODE'] === 'V-A; V-B; V-DUP; V-DUP' && $csv['VH_REGIS_PLATE'] === 'P-A; P-B; P-DUP-1; P-DUP-2', 'CSV vehicle columns lost aligned ordering or duplicate-code vehicles.');
relatedAssert(!array_key_exists('DRIVER_NAME', $csv), 'Internal driver name leaked into CSV.');

$customerOnlyDb = new RelatedFixturePdo([
    ['CODE' => 'C-THAI', 'FULL_NAME' => 'ชื่อลูกค้าภาษาไทย', 'SHORT_NAME' => 'ชื่อย่อ'],
    ['CODE' => 'C-NULL', 'FULL_NAME' => null, 'SHORT_NAME' => null],
]);
$customerOnlyVehicles = new RelatedFixturePdo();
$customerOnly = (new DriverRelatedData($customerOnlyDb, $customerOnlyVehicles))->enrichCustomerInfo([
    ['M_CUSTOMER' => 'C-THAI'],
    ['M_CUSTOMER' => 'C-NULL'],
    ['M_CUSTOMER' => 'C-MISSING'],
    ['M_CUSTOMER' => null],
]);
relatedAssert($customerOnly[0]['CUSTOMER_FULL_NAME'] === 'ชื่อลูกค้าภาษาไทย', 'Thai customer name was not preserved.');
relatedAssert($customerOnly[0]['CUSTOMER_SHORT_NAME'] === 'ชื่อย่อ', 'Thai customer short name was not preserved.');
relatedAssert($customerOnly[1]['CUSTOMER_FULL_NAME'] === null && $customerOnly[1]['CUSTOMER_SHORT_NAME'] === null, 'Nullable customer names were not preserved.');
relatedAssert($customerOnly[2]['CUSTOMER_FULL_NAME'] === null && $customerOnly[2]['CUSTOMER_SHORT_NAME'] === null, 'Missing customer code was not mapped to null names.');
relatedAssert($customerOnly[3]['CUSTOMER_FULL_NAME'] === null && $customerOnly[3]['CUSTOMER_SHORT_NAME'] === null, 'Null customer code was not mapped to null names.');
relatedAssert(count($customerOnlyDb->queries) === 1 && $customerOnlyVehicles->queries === [], 'Customer-only enrichment unexpectedly queried vehicles.');

relatedAssert((new DriverRelatedData(new RelatedFixturePdo(), new RelatedFixturePdo()))->enrich([]) === [], 'Empty driver input changed.');
$manyDrivers = [];
for ($i = 0; $i < 1001; $i++) $manyDrivers[] = ['EMPLOYEE_CODE' => 'B' . $i, 'FNAME' => 'No', 'LNAME' => 'Vehicle'];
$batchVehicles = new RelatedFixturePdo();
$batchResult = (new DriverRelatedData(new RelatedFixturePdo(), $batchVehicles))->enrich($manyDrivers);
relatedAssert(count($batchResult) === 1001 && count($batchVehicles->queries) === 3, 'Vehicle batch size changed or query-per-driver behavior was introduced.');
relatedAssert($batchResult[1000]['vehicles'] === [], 'Driver without a matching vehicle was removed or changed.');

echo "Driver related data tests passed.\n";
