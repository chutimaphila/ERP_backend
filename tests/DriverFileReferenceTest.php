<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Driver.php';

function driverFileRefAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class DriverFileRefStatement extends PDOStatement
{
    private array $bindings = [];

    public function __construct(private DriverFileRefPdo $connection, private string $query)
    {
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bindings[$param] = [$value, $type];
        return true;
    }

    public function execute(?array $params = null): bool
    {
        $this->connection->executed[] = ['query' => $this->query, 'bindings' => $this->bindings];
        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->connection->rows;
    }
}

final class DriverFileRefPdo extends PDO
{
    public array $executed = [];

    public function __construct(public array $rows = [])
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new DriverFileRefStatement($this, $query);
    }
}

$code = '0000-abcd';
$health = 'health reference/+ β';
$healthPdo = new DriverFileRefPdo([['HEALTHCHECKUP_NAME' => $health]]);
$healthDriver = new Driver($healthPdo);
driverFileRefAssert($healthDriver->getHealthCheckFileReferenceByCode($code) === $health, 'Health reference was transformed.');
$healthQuery = $healthPdo->executed[0];
$select = [];
driverFileRefAssert(preg_match('/SELECT\s+(.*?)\s+FROM/s', $healthQuery['query'], $select) === 1, 'Health lookup SELECT list missing.');
driverFileRefAssert(trim($select[1]) === 'HEALTHCHECKUP_NAME', 'Health lookup selected unrelated columns.');
driverFileRefAssert(str_contains($healthQuery['query'], "TRIM(POSIT) IN ('Driver', 'Driver Subcontract', 'Driver Addon', 'Driver Standy')"), 'Driver position scope changed.');
driverFileRefAssert(str_contains($healthQuery['query'], 'RESIGN IS NULL'), 'Active driver scope changed.');
driverFileRefAssert(str_contains($healthQuery['query'], 'TRIM(CODE) = :code') && str_contains($healthQuery['query'], 'LIMIT 2'), 'Lookup did not use CODE and detect duplicates.');
driverFileRefAssert($healthQuery['bindings'][':code'] === [$code, PDO::PARAM_STR], 'CODE was not bound as a string.');

$profilePdo = new DriverFileRefPdo([['PROFILEIMAGE_NAME' => 'synthetic-image-reference']]);
driverFileRefAssert((new Driver($profilePdo))->getProfileImageFileReferenceByCode($code) === 'synthetic-image-reference', 'Profile reference lookup failed.');
$profileSelect = [];
preg_match('/SELECT\s+(.*?)\s+FROM/s', $profilePdo->executed[0]['query'], $profileSelect);
driverFileRefAssert(trim($profileSelect[1]) === 'PROFILEIMAGE_NAME', 'Profile lookup selected unrelated columns.');

foreach ([[], [['HEALTHCHECKUP_NAME' => null]], [['HEALTHCHECKUP_NAME' => '']], [['HEALTHCHECKUP_NAME' => '   ']]] as $rows) {
    driverFileRefAssert((new Driver(new DriverFileRefPdo($rows)))->getHealthCheckFileReferenceByCode($code) === null, 'Missing/empty health reference was not handled as absent.');
}
foreach ([[], [['PROFILEIMAGE_NAME' => null]], [['PROFILEIMAGE_NAME' => '']], [['PROFILEIMAGE_NAME' => '   ']]] as $rows) {
    driverFileRefAssert((new Driver(new DriverFileRefPdo($rows)))->getProfileImageFileReferenceByCode($code) === null, 'Missing/empty profile reference was not handled as absent.');
}

$ambiguousReference = 'synthetic-sensitive-reference';
try {
    (new Driver(new DriverFileRefPdo([
        ['HEALTHCHECKUP_NAME' => $ambiguousReference],
        ['HEALTHCHECKUP_NAME' => $ambiguousReference],
    ])))->getHealthCheckFileReferenceByCode($code);
    throw new RuntimeException('Ambiguous driver records were accepted.');
} catch (DriverFileReferenceAmbiguousException $exception) {
    driverFileRefAssert(!str_contains($exception->getMessage(), $ambiguousReference), 'Ambiguous reference leaked in exception.');
}

$invalidPdo = new DriverFileRefPdo([]);
try {
    (new Driver($invalidPdo))->getProfileImageFileReferenceByCode('../invalid');
    throw new RuntimeException('Invalid CODE was accepted.');
} catch (InvalidArgumentException) {
    driverFileRefAssert($invalidPdo->executed === [], 'Invalid CODE reached the database.');
}

echo "Driver file reference tests passed.\n";
