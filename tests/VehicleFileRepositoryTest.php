<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleFileRepository.php';

function vehicleFileRepositoryAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

final class VehicleFileFixtureStatement extends PDOStatement
{
    public array $bindings = [];
    public string $sql;
    private $value;
    public function __construct(string $sql, $value)
    {
        $this->sql = $sql;
        $this->value = $value;
    }
    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = PDO::PARAM_STR) { $this->bindings[$param] = [$value, $type]; return true; }
    #[\ReturnTypeWillChange]
    public function execute($params = null) { return true; }
    #[\ReturnTypeWillChange]
    public function fetchColumn($column = 0) { return $this->value; }
}

final class VehicleFileFixturePdo extends PDO
{
    public array $statements = [];
    private $value;
    public function __construct($value) { $this->value = $value; }
    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        $statement = new VehicleFileFixtureStatement($query, $this->value);
        $this->statements[] = $statement;
        return $statement;
    }
}

$columns = [
    'registration' => 'VH_REGIS_FILENAME',
    'insurance' => 'INRC_FILENAME',
    'act' => 'ACT_FILENAME',
    'tax' => 'TAX_FILENAME',
];
foreach ($columns as $type => $column) {
    $connection = new VehicleFileFixturePdo('synthetic-reference.pdf');
    $reference = (new VehicleFileRepository($connection))->reference(42, $type);
    $statement = $connection->statements[0];
    vehicleFileRepositoryAssert($reference === 'synthetic-reference.pdf', 'Stored vehicle document reference was not returned.');
    vehicleFileRepositoryAssert(strpos($statement->sql, 'SELECT ' . $column . ' FROM kpattgroup_admin.vehicles_data') !== false, 'Vehicle document type did not select its fixed column.');
    vehicleFileRepositoryAssert($statement->bindings[':vehicle_id'] === [42, PDO::PARAM_INT], 'Vehicle ID was not bound as an integer.');
    vehicleFileRepositoryAssert(strpos($statement->sql, 'SELECT *') === false, 'Vehicle document lookup selected unrestricted columns.');
}

$missing = new VehicleFileFixturePdo('');
vehicleFileRepositoryAssert((new VehicleFileRepository($missing))->reference(42, 'tax') === null, 'Empty stored document reference was not treated as missing.');
try {
    (new VehicleFileRepository(new VehicleFileFixturePdo(null)))->reference(0, 'registration');
    throw new RuntimeException('Nonpositive vehicle ID was accepted.');
} catch (InvalidArgumentException $exception) {
}
try {
    (new VehicleFileRepository(new VehicleFileFixturePdo(null)))->reference(42, 'VH_REGIS_FILENAME');
    throw new RuntimeException('Client-selected document column was accepted.');
} catch (InvalidArgumentException $exception) {
}

echo "Vehicle file repository tests passed.\n";
