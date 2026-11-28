<?php

declare(strict_types=1);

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

    public function __construct(private RelatedFixturePdo $pdo, private string $sql) {}
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bindings[$param] = $value;
        relatedAssert($type === PDO::PARAM_STR, 'Relationship keys must bind as strings.');
        return true;
    }
    public function execute(?array $params = null): bool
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
            usort($this->rows, static fn(array $a, array $b): int => strcmp((string) $a['VH_CODE'], (string) $b['VH_CODE']));
        }
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
}

final class RelatedFixturePdo extends PDO
{
    public array $queries = [];
    public function __construct(public array $customers = [], public array $vehicles = []) {}
    public function prepare(string $query, array $options = []): PDOStatement|false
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
    ['DRIVER_CODE' => '0007', 'VH_CODE' => 'V-B', 'VH_REGIS_PLATE' => 'P-B', 'VH_REGIS_PROVINCE' => 'Province B', 'VH_TYPE' => 'BUS'],
    ['DRIVER_CODE' => '0007', 'VH_CODE' => 'V-A', 'VH_REGIS_PLATE' => 'P-A', 'VH_REGIS_PROVINCE' => 'Province A', 'VH_TYPE' => 'VAN'],
]);
$input = [
    ['EMPLOYEE_CODE' => '0007', 'M_CUSTOMER' => 'C-SAME'],
    ['EMPLOYEE_CODE' => '0008', 'M_CUSTOMER' => 'C-CONFLICT'],
    ['EMPLOYEE_CODE' => '0009', 'M_CUSTOMER' => 'C-MISSING'],
];
$enriched = (new DriverRelatedData($customerDb, $vehicleDb))->enrich($input);
relatedAssert(count($enriched) === 3, 'Enrichment duplicated or removed driver rows.');
relatedAssert($enriched[0]['EMPLOYEE_CODE'] === '0007', 'Leading zero in employee code was lost.');
relatedAssert($enriched[0]['CUSTOMER_FULL_NAME'] === 'Synthetic customer', 'Identical customer duplicates were not collapsed.');
relatedAssert($enriched[1]['CUSTOMER_FULL_NAME'] === null && $enriched[1]['CUSTOMER_SHORT_NAME'] === null, 'Conflicting duplicate names must both be null.');
relatedAssert($enriched[2]['CUSTOMER_FULL_NAME'] === null && $enriched[2]['CUSTOMER_SHORT_NAME'] === null, 'Missing customer must map to null names.');
relatedAssert(count($enriched[0]['vehicles']) === 2, 'Multiple vehicles were not returned as one driver collection.');
relatedAssert($enriched[0]['vehicles'][0]['VH_CODE'] === 'V-A', 'Vehicle order is not deterministic.');
relatedAssert($enriched[1]['vehicles'] === [], 'Drivers without vehicles must return an empty list.');
relatedAssert(count($customerDb->queries) === 1 && count($vehicleDb->queries) === 1, 'Related rows were not fetched in batch queries.');
relatedAssert(str_contains($customerDb->queries[0], 'CODE IN (') && str_contains($vehicleDb->queries[0], 'DRIVER_CODE IN ('), 'Relationship reads must use batched IN queries.');
$csv = DriverFieldPolicy::toCsvRow($enriched[0] + ['EMPLOYEE_TYPE' => 'Driver']);
relatedAssert($csv['VH_CODE'] === 'V-A; V-B' && $csv['VH_REGIS_PLATE'] === 'P-A; P-B', 'CSV vehicle columns lost aligned ordering.');

echo "Driver related data tests passed.\n";
