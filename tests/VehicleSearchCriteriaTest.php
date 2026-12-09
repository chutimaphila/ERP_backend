<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleSearchCriteria.php';

function vehicleCriteriaAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function vehicleCriteriaReject(array $query): void
{
    try {
        VehicleSearchCriteria::fromQuery($query);
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException('Invalid vehicle query criteria were accepted.');
}

$defaults = VehicleSearchCriteria::fromQuery([]);
vehicleCriteriaAssert($defaults['page'] === 1 && $defaults['limit'] === 50, 'Default pagination changed.');
vehicleCriteriaAssert($defaults['filters'] === ['keyword' => '', 'customer' => 'ALL', 'gps' => 'ALL', 'tax_status' => 'ALL', 'owner' => 'ALL'], 'Default all-filter values changed.');
$thai = VehicleSearchCriteria::fromQuery(['keyword' => 'รถขนส่ง', 'customer' => 'C001', 'gps' => '__MISSING__', 'tax_status' => '1_WEEK', 'owner' => 'OTHER', 'page' => '2', 'limit' => '5000']);
vehicleCriteriaAssert($thai['filters']['keyword'] === 'รถขนส่ง' && $thai['filters']['customer'] === 'C001', 'Thai keyword or customer filter was not preserved.');
vehicleCriteriaAssert($thai['page'] === 2 && $thai['limit'] === 1000, 'Maximum page size cap changed.');

foreach ([
    ['keyword' => ['array']], ['customer' => 'TOOLONG'], ['customer' => ''], ['gps' => str_repeat('G', 51)],
    ['tax_status' => 'ANY'], ['owner' => 'COMPANY_SUFFIX'], ['page' => '0'], ['page' => '-1'],
    ['page' => '1.5'], ['page' => (string) PHP_INT_MAX], ['limit' => '0'], ['limit' => 'abc'],
    ['keyword' => str_repeat('x', 101)], ['owner' => ['OTHER']],
] as $invalid) {
    vehicleCriteriaReject($invalid);
}

echo "VehicleSearchCriteria tests passed (18 assertions).\n";
