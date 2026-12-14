<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/vehicle_write_database_config.php';

function vehicleWriteConfigAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function vehicleWriteConfigReject(array $environment, string $key, ?string $secret = null): void
{
    try {
        VehicleWriteDatabaseConfig::fromEnvironment($environment);
    } catch (InvalidArgumentException $exception) {
        vehicleWriteConfigAssert(strpos($exception->getMessage(), $key) !== false, 'Wrong Vehicle Write configuration error.');
        if ($secret !== null) {
            vehicleWriteConfigAssert(strpos($exception->getMessage(), $secret) === false, 'Configuration error exposed a value.');
        }
        return;
    }
    throw new RuntimeException('Invalid Vehicle Write configuration was accepted.');
}

$valid = [
    'ERP_WRITE_DB_HOST' => '127.0.0.1',
    'ERP_WRITE_DB_PORT' => '3307',
    'ERP_WRITE_DB_NAME' => 'kpattgroup_admin',
    'ERP_WRITE_DB_USERNAME' => 'kpattgroup_vehicle',
    'ERP_WRITE_DB_PASSWORD' => 'synthetic-secret',
];
$config = VehicleWriteDatabaseConfig::fromEnvironment($valid);
vehicleWriteConfigAssert($config->host() === '127.0.0.1', 'Vehicle Write host mismatch.');
vehicleWriteConfigAssert($config->port() === 3307, 'Vehicle Write port mismatch.');
vehicleWriteConfigAssert($config->database() === 'kpattgroup_admin', 'Vehicle Write database mismatch.');
vehicleWriteConfigAssert($config->username() === 'kpattgroup_vehicle', 'Vehicle Write username mismatch.');
vehicleWriteConfigAssert($config->password() === 'synthetic-secret', 'Vehicle Write password was not retained internally.');

foreach (['ERP_WRITE_DB_HOST', 'ERP_WRITE_DB_PORT', 'ERP_WRITE_DB_NAME', 'ERP_WRITE_DB_USERNAME', 'ERP_WRITE_DB_PASSWORD'] as $key) {
    $invalid = $valid;
    unset($invalid[$key]);
    vehicleWriteConfigReject($invalid, $key, 'synthetic-secret');
}

$invalid = $valid;
$invalid['ERP_WRITE_DB_PORT'] = '3307;database=other';
vehicleWriteConfigReject($invalid, 'ERP_WRITE_DB_PORT', 'synthetic-secret');
$invalid = $valid;
$invalid['ERP_WRITE_DB_NAME'] = 'kpattgroup_user';
vehicleWriteConfigReject($invalid, 'ERP_WRITE_DB_NAME', 'synthetic-secret');
$invalid = $valid;
$invalid['ERP_WRITE_DB_USERNAME'] = 'other-user';
vehicleWriteConfigReject($invalid, 'ERP_WRITE_DB_USERNAME', 'synthetic-secret');
$invalid = $valid;
$invalid['ERP_WRITE_DB_PASSWORD'] = '';
vehicleWriteConfigReject($invalid, 'ERP_WRITE_DB_PASSWORD', 'synthetic-secret');

$alias = $valid;
unset($alias['ERP_WRITE_DB_PASSWORD']);
$alias['ERPE_WRITE_DB_PASSWORD'] = 'synthetic-alias';
vehicleWriteConfigAssert(VehicleWriteDatabaseConfig::fromEnvironment($alias)->password() === 'synthetic-alias', 'Transition alias failed.');
echo "VehicleWriteDatabaseConfig tests passed.\n";
