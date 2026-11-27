<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Driver.php';

function driverIdentifierAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class DriverIdentifierStatement extends PDOStatement
{
    private array $bindings = [];
    private array $rows;
    private int $count;

    public function __construct(
        private DriverIdentifierPdo $connection,
        private string $query
    ) {
        $this->rows = $connection->rows;
        $this->count = $connection->count;
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bindings[$param] = [$value, $type];
        return true;
    }

    public function execute(?array $params = null): bool
    {
        $this->connection->executed[] = [
            'query' => $this->query,
            'bindings' => $this->bindings,
        ];
        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->rows[0] ?? false;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->count;
    }
}

final class DriverIdentifierPdo extends PDO
{
    public array $executed = [];

    public function __construct(
        public array $rows = [],
        public int $count = 0
    ) {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new DriverIdentifierStatement($this, $query);
    }
}

$syntheticCode = '0123456789abcdef0123456789abcdef';
$syntheticEmployeeCode = 'T00001';
$fixture = ['CODE' => $syntheticCode, 'EMPLOYEE_CODE' => $syntheticEmployeeCode];

$pdo = new DriverIdentifierPdo([$fixture], 1);
$driver = new Driver($pdo);
$searchRows = $driver->search('', 10, 0);
driverIdentifierAssert($searchRows[0]['CODE'] === $syntheticCode, 'Search did not preserve synthetic CODE.');
driverIdentifierAssert($searchRows[0]['EMPLOYEE_CODE'] === $syntheticEmployeeCode, 'Search did not preserve EMPLOYEE_CODE independently.');
driverIdentifierAssert($searchRows[0]['CODE'] !== $searchRows[0]['EMPLOYEE_CODE'], 'Identifier fields were conflated.');
driverIdentifierAssert(preg_match('/SELECT\s+.*?\bCODE\s*,/s', $pdo->executed[0]['query']) === 1, 'Search SELECT does not include CODE as an independent column.');
driverIdentifierAssert(preg_match('/\bEMPLOYEE_CODE\s*,/', $pdo->executed[0]['query']) === 1, 'Search SELECT does not include EMPLOYEE_CODE independently.');
driverIdentifierAssert($pdo->executed[0]['bindings'][':limit'] === [10, PDO::PARAM_INT], 'Search limit binding changed.');
driverIdentifierAssert($pdo->executed[0]['bindings'][':offset'] === [0, PDO::PARAM_INT], 'Search offset binding changed.');

$detail = $driver->getByCode($syntheticCode);
$detailQuery = $pdo->executed[1];
driverIdentifierAssert($detail['CODE'] === $syntheticCode, 'Detail did not preserve synthetic CODE.');
driverIdentifierAssert(str_contains($detailQuery['query'], 'TRIM(CODE) = :code'), 'Detail lookup does not use CODE.');
driverIdentifierAssert(!str_contains($detailQuery['query'], 'TRIM(EMPLOYEE_CODE)'), 'Detail lookup unexpectedly uses EMPLOYEE_CODE.');
driverIdentifierAssert($detailQuery['bindings'][':code'] === [$syntheticCode, PDO::PARAM_STR], 'Detail CODE was not bound as a string.');

$driver->count();
$countQuery = $pdo->executed[2]['query'];
driverIdentifierAssert(str_contains($countQuery, 'SELECT COUNT(*) AS total'), 'Count query shape changed.');
driverIdentifierAssert(str_contains($countQuery, 'TRIM(POSIT) IN (\'Driver\', \'Driver Subcontract\', \'Driver Addon\', \'Driver Standy\')'), 'Driver position scope changed.');
driverIdentifierAssert(str_contains($countQuery, 'RESIGN IS NULL'), 'Active-driver scope changed.');

$source = file_get_contents(__DIR__ . '/../driver/get.php');
driverIdentifierAssert(is_string($source), 'Could not read detail endpoint source.');
driverIdentifierAssert(str_contains($source, "if (\$code === '')"), 'Empty identifier rejection is absent.');
driverIdentifierAssert(str_contains($source, "strlen(\$code) > 64"), 'Existing identifier length validation changed.');
driverIdentifierAssert(str_contains($source, "preg_match('/^[a-zA-Z0-9\\-_]+$/', \$code)"), 'Existing identifier character validation changed.');
driverIdentifierAssert(preg_match('/\$code\s*=\s*\$_GET\[[\'\"]code[\'\"]\]/', $source) === 1, 'Detail endpoint no longer reads code parameter.');
driverIdentifierAssert(strlen($syntheticCode) === 32 && preg_match('/^[a-f0-9]{32}$/', $syntheticCode) === 1, 'Synthetic identifier fixture is invalid.');

$export = file_get_contents(__DIR__ . '/../driver/export.php');
driverIdentifierAssert(is_string($export), 'Could not read export endpoint source.');
driverIdentifierAssert(!preg_match("/'field'\s*=>\s*'CODE'/", $export), 'CODE was added to CSV export allowlist.');
driverIdentifierAssert(str_contains($export, "'field' => 'EMPLOYEE_CODE'"), 'EMPLOYEE_CODE export allowlist entry was removed.');

echo "Driver identifier regression tests passed.\n";
