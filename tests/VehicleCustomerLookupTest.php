<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleCustomerLookup.php';

function vehicleCustomerLookupAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

final class VehicleCustomerLookupFixtureStatement extends PDOStatement
{
    private array $rows;
    private ?string $code = null;
    public function __construct(array $rows) { $this->rows = $rows; }
    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = PDO::PARAM_STR) { $this->code = (string) $value; return true; }
    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        if (isset($this->code)) {
            $this->rows = array_values(array_filter($this->rows, function (array $row): bool { return ($row['CODE'] ?? null) === $this->code; }));
            $this->rows = array_slice($this->rows, 0, 2);
        }
        return true;
    }
    #[\ReturnTypeWillChange]
    public function fetchAll($mode = null, $className = null, $constructorArguments = null, ...$args) { return $this->rows; }
}

final class VehicleCustomerLookupFixturePdo extends PDO
{
    public array $customers;
    public function __construct(array $customers) { $this->customers = $customers; }
    #[\ReturnTypeWillChange]
    public function prepare($query, $options = []) { return new VehicleCustomerLookupFixtureStatement($this->customers); }
    #[\ReturnTypeWillChange]
    public function query($query, $fetchMode = null, ...$fetchModeArgs)
    {
        $counts = [];
        foreach ($this->customers as $row) {
            $code = (string) ($row['CODE'] ?? '');
            if ($code !== '') $counts[$code] = ($counts[$code] ?? 0) + 1;
        }
        $rows = [];
        foreach ($this->customers as $row) {
            $code = (string) ($row['CODE'] ?? '');
            if ($code !== '' && ($counts[$code] ?? 0) === 1) {
                $rows[] = ['CODE' => $row['CODE'], 'SHORT_NAME' => $row['SHORT_NAME'], 'FULL_NAME' => $row['FULL_NAME']];
            }
        }
        return new VehicleCustomerLookupFixtureStatement($rows);
    }
}

$fixture = new VehicleCustomerLookupFixturePdo([
    ['CODE' => 'C001', 'SHORT_NAME' => 'Synthetic One', 'FULL_NAME' => 'Synthetic One Ltd.'],
    ['CODE' => 'C002', 'SHORT_NAME' => 'Synthetic Duplicate A', 'FULL_NAME' => 'Duplicate A Ltd.'],
    ['CODE' => 'C002', 'SHORT_NAME' => 'Synthetic Duplicate B', 'FULL_NAME' => 'Duplicate B Ltd.'],
    ['CODE' => '', 'SHORT_NAME' => 'Blank', 'FULL_NAME' => 'Blank Ltd.'],
]);
$lookup = new VehicleCustomerLookup($fixture);
vehicleCustomerLookupAssert($lookup->detail('C001') === [
    'CODE' => 'C001', 'SHORT_NAME' => 'Synthetic One', 'FULL_NAME' => 'Synthetic One Ltd.',
], 'Unique customer details were not returned.');
vehicleCustomerLookupAssert($lookup->detail('C002') === null, 'Duplicate customer code was not rejected as ambiguous.');
vehicleCustomerLookupAssert($lookup->detail('C999') === null, 'Unknown customer code returned a mapping.');
$customers = $lookup->uniqueCustomers();
vehicleCustomerLookupAssert($customers === [[
    'CODE' => 'C001', 'SHORT_NAME' => 'Synthetic One', 'FULL_NAME' => 'Synthetic One Ltd.',
]], 'Lookup list did not restrict output to unique customer codes and approved fields.');

echo "VehicleCustomerLookup tests passed.\n";
