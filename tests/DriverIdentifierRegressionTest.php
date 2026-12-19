<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../objects/Driver.php';
require_once __DIR__ . '/../objects/DriverFieldPolicy.php';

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
    private $connection;
    private $query;

    public function __construct(DriverIdentifierPdo $connection, string $query)
    {
        $this->connection = $connection;
        $this->query = $query;
        $this->rows = $connection->rows;
        $this->count = $connection->count;
    }

    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = PDO::PARAM_STR)
    {
        $this->bindings[$param] = [$value, $type];
        return true;
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        $this->connection->executed[] = [
            'query' => $this->query,
            'bindings' => $this->bindings,
        ];
        return true;
    }

    #[\ReturnTypeWillChange]
    public function fetchAll($mode = null, $className = null, $constructorArguments = null, ...$args)
    {
        return $this->rows;
    }

    #[\ReturnTypeWillChange]
    public function fetch($mode = null, $cursorOrientation = PDO::FETCH_ORI_NEXT, $cursorOffset = 0)
    {
        return $this->rows[0] ?? false;
    }

    #[\ReturnTypeWillChange]
    public function fetchColumn($column = 0)
    {
        return $this->count;
    }
}

final class DriverIdentifierPdo extends PDO
{
    public array $executed = [];
    public array $rows;
    public int $count;

    public function __construct(array $rows = [], int $count = 0)
    {
        $this->rows = $rows;
        $this->count = $count;
    }

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        return new DriverIdentifierStatement($this, $query);
    }
}

$syntheticCode = '0123456789abcdef0123456789abcdef';
$syntheticEmployeeCode = 'T00001';
$fixture = [
    'CODE' => $syntheticCode,
    'EMPLOYEE_CODE' => $syntheticEmployeeCode,
    'REGISTOR' => '2567-01-15',
    'UDATE' => '2031-02-03 04:05:06',
];

$pdo = new DriverIdentifierPdo([$fixture], 1);
$driver = new Driver($pdo);
$searchRows = $driver->search('', 10, 0);
driverIdentifierAssert($searchRows[0]['CODE'] === $syntheticCode, 'Search did not preserve synthetic CODE.');
driverIdentifierAssert($searchRows[0]['EMPLOYEE_CODE'] === $syntheticEmployeeCode, 'Search did not preserve EMPLOYEE_CODE independently.');
driverIdentifierAssert($searchRows[0]['REGISTOR'] === '2567-01-15', 'Search did not preserve REGISTOR in the stored calendar/value.');
driverIdentifierAssert($searchRows[0]['UDATE'] === '2031-02-03 04:05:06', 'Search did not preserve UDATE.');
driverIdentifierAssert($searchRows[0]['CODE'] !== $searchRows[0]['EMPLOYEE_CODE'], 'Identifier fields were conflated.');
$selectMatch = [];
driverIdentifierAssert(preg_match('/SELECT\s+(.*?)\s+FROM/s', $pdo->executed[0]['query'], $selectMatch) === 1, 'Search SELECT list could not be inspected.');
driverIdentifierAssert(array_map('trim', explode(',', $selectMatch[1])) === DriverFieldPolicy::employeeFields(), 'Search SELECT field set is not the exact API policy.');
driverIdentifierAssert(in_array('REGISTOR', array_map('trim', explode(',', $selectMatch[1])), true), 'Search SELECT omitted REGISTOR.');
driverIdentifierAssert($pdo->executed[0]['bindings'][':limit'] === [10, PDO::PARAM_INT], 'Search limit binding changed.');
driverIdentifierAssert($pdo->executed[0]['bindings'][':offset'] === [0, PDO::PARAM_INT], 'Search offset binding changed.');
driverIdentifierAssert(str_contains($pdo->executed[0]['query'], 'ORDER BY EMPLOYEE_CODE ASC'), 'Search ordering changed.');

$detail = $driver->getByCode($syntheticCode);
$detailQuery = $pdo->executed[1];
$detailSelectMatch = [];
driverIdentifierAssert(preg_match('/SELECT\s+(.*?)\s+FROM/s', $detailQuery['query'], $detailSelectMatch) === 1, 'Detail SELECT list could not be inspected.');
driverIdentifierAssert(array_map('trim', explode(',', $detailSelectMatch[1])) === DriverFieldPolicy::employeeFields(), 'Detail SELECT field set differs from the API policy.');
driverIdentifierAssert($detail['CODE'] === $syntheticCode, 'Detail did not preserve synthetic CODE.');
driverIdentifierAssert($detail['REGISTOR'] === '2567-01-15', 'Detail did not preserve REGISTOR in the stored calendar/value.');
driverIdentifierAssert($detail['UDATE'] === '2031-02-03 04:05:06', 'Detail SELECT does not preserve UDATE.');
driverIdentifierAssert(str_contains($detailQuery['query'], 'TRIM(CODE) = :code'), 'Detail lookup does not use CODE.');
driverIdentifierAssert(!str_contains($detailQuery['query'], 'TRIM(EMPLOYEE_CODE)'), 'Detail lookup unexpectedly uses EMPLOYEE_CODE.');
driverIdentifierAssert($detailQuery['bindings'][':code'] === [$syntheticCode, PDO::PARAM_STR], 'Detail CODE was not bound as a string.');

$countResult = $driver->count('synthetic-keyword');
driverIdentifierAssert($countResult === 1, 'Count result semantics changed.');
$countQuery = $pdo->executed[2]['query'];
driverIdentifierAssert(str_contains($countQuery, 'SELECT COUNT(*) AS total'), 'Count query shape changed.');
driverIdentifierAssert(str_contains($countQuery, 'TRIM(POSIT) IN (\'Driver\', \'Driver Subcontract\', \'Driver Addon\', \'Driver Standy\')'), 'Driver position scope changed.');
driverIdentifierAssert(str_contains($countQuery, 'RESIGN IS NULL'), 'Active-driver scope changed.');
driverIdentifierAssert($pdo->executed[2]['bindings'][':kw_license'] === ['%synthetic-keyword%', PDO::PARAM_STR], 'Count keyword binding changed.');
driverIdentifierAssert(str_contains($countQuery, 'DRIVER_LC_NO LIKE :kw_license'), 'License keyword search changed.');

$allRows = $driver->getAll('synthetic-keyword');
driverIdentifierAssert($allRows[0]['CODE'] === $syntheticCode, 'getAll no longer returns the public CODE source value.');
driverIdentifierAssert($allRows[0]['UDATE'] === '2031-02-03 04:05:06', 'getAll does not select UDATE for API policy use.');
$allQuery = $pdo->executed[3]['query'];
$allSelectMatch = [];
driverIdentifierAssert(preg_match('/SELECT\s+(.*?)\s+FROM/s', $allQuery, $allSelectMatch) === 1, 'getAll SELECT list could not be inspected.');
driverIdentifierAssert(array_map('trim', explode(',', $allSelectMatch[1])) === DriverFieldPolicy::employeeFields(), 'getAll SELECT field set differs from the API policy.');
driverIdentifierAssert(in_array('REGISTOR', array_map('trim', explode(',', $allSelectMatch[1])), true), 'getAll SELECT omitted REGISTOR.');
driverIdentifierAssert(str_contains($allQuery, 'ORDER BY EMPLOYEE_CODE ASC'), 'getAll ordering changed.');
driverIdentifierAssert(str_contains($allQuery, 'TRIM(POSIT) IN (\'Driver\', \'Driver Subcontract\', \'Driver Addon\', \'Driver Standy\')'), 'getAll driver position scope changed.');
driverIdentifierAssert(str_contains($allQuery, 'RESIGN IS NULL'), 'getAll active-driver scope changed.');
driverIdentifierAssert($pdo->executed[3]['bindings'][':kw_license'] === ['%synthetic-keyword%', PDO::PARAM_STR], 'getAll keyword binding changed.');
driverIdentifierAssert(str_contains($allQuery, 'EMPLOYEE_CODE LIKE :kw_code'), 'Employee code keyword search changed.');
driverIdentifierAssert(str_contains($allQuery, 'TITLE_NAME LIKE :kw_title'), 'Title keyword search changed.');
driverIdentifierAssert(str_contains($allQuery, 'FNAME LIKE :kw_fname'), 'First name keyword search changed.');
driverIdentifierAssert(str_contains($allQuery, 'LNAME LIKE :kw_lname'), 'Last name keyword search changed.');
driverIdentifierAssert(str_contains($allQuery, "CONCAT(COALESCE(TITLE_NAME, ''), ' ', COALESCE(FNAME, ''), ' ', COALESCE(LNAME, '')) LIKE :kw_fullname"), 'Full name keyword search changed.');
driverIdentifierAssert(str_contains($allQuery, 'M_CUSTOMER LIKE :kw_customer'), 'Customer key keyword search changed.');
driverIdentifierAssert(!str_contains($allQuery, 'UDATE LIKE'), 'UDATE was added to keyword search.');
driverIdentifierAssert(!str_contains($allQuery, 'ORDER BY UDATE'), 'UDATE was added to sorting.');
foreach ([':kw_code', ':kw_title', ':kw_fname', ':kw_lname', ':kw_fullname', ':kw_license', ':kw_customer'] as $keywordBinding) {
    driverIdentifierAssert(
        ($pdo->executed[3]['bindings'][$keywordBinding] ?? null) === ['%synthetic-keyword%', PDO::PARAM_STR],
        'Keyword parameter binding changed: ' . $keywordBinding
    );
}

$source = file_get_contents(__DIR__ . '/../driver/get.php');
driverIdentifierAssert(is_string($source), 'Could not read detail endpoint source.');
driverIdentifierAssert(str_contains($source, "if (\$code === '')"), 'Empty identifier rejection is absent.');
driverIdentifierAssert(str_contains($source, "strlen(\$code) > 64"), 'Existing identifier length validation changed.');
driverIdentifierAssert(str_contains($source, "preg_match('/^[a-zA-Z0-9\\-_]+$/', \$code)"), 'Existing identifier character validation changed.');
driverIdentifierAssert(preg_match('/\$code\s*=\s*\$_GET\[[\'\"]code[\'\"]\]/', $source) === 1, 'Detail endpoint no longer reads code parameter.');
driverIdentifierAssert(strlen($syntheticCode) === 32 && preg_match('/^[a-f0-9]{32}$/', $syntheticCode) === 1, 'Synthetic identifier fixture is invalid.');

$export = file_get_contents(__DIR__ . '/../driver/export.php');
driverIdentifierAssert(is_string($export), 'Could not read export endpoint source.');
driverIdentifierAssert(!in_array('CODE', DriverFieldPolicy::csvFields(), true), 'CODE was added to CSV source allowlist.');
driverIdentifierAssert(!in_array('REGISTOR', DriverFieldPolicy::csvFields(), true), 'REGISTOR was added to CSV source allowlist.');
driverIdentifierAssert(in_array('EMPLOYEE_CODE', DriverFieldPolicy::csvFields(), true), 'EMPLOYEE_CODE was removed from CSV source allowlist.');

// Company employee registry: the same queries, limited to every non-driver position.
$employeePdo = new DriverIdentifierPdo([$fixture], 1);
$employees = new Driver($employeePdo, true);
$employees->search('', 10, 0);
$employees->getByCode($syntheticCode);
$employees->count('');
$employees->getDocumentReferenceByStoredValue('idcard', 'synthetic-id.pdf');
foreach ($employeePdo->executed as $index => $executed) {
    driverIdentifierAssert(str_contains($executed['query'], "(POSIT IS NULL OR TRIM(POSIT) NOT IN ('Driver', 'Driver Subcontract', 'Driver Addon', 'Driver Standy'))"), "Employee query {$index} is not limited to non-driver positions.");
    driverIdentifierAssert(str_contains($executed['query'], 'RESIGN IS NULL'), "Employee query {$index} includes resigned staff.");
    driverIdentifierAssert(!str_contains($executed['query'], 'TRIM(POSIT) IN ('), "Employee query {$index} kept the driver position scope.");
}

echo "Driver identifier regression tests passed.\n";
