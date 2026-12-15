<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/driver_files.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

function driverFileConfigAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$localEnabled = DriverFileConfig::fromEnvironment(
    ['APP_ENV' => 'local', 'DRIVER_FILE_INTEGRATION_ENABLED' => 'true'],
    []
);
driverFileConfigAssert($localEnabled->status() === 'enabled_local' && $localEnabled->isEnabledLocally(), 'Explicit local enablement was not recognized.');

$defaultDisabled = DriverFileConfig::fromEnvironment(['APP_ENV' => 'local'], []);
driverFileConfigAssert($defaultDisabled->status() === 'disabled' && !$defaultDisabled->isEnabledLocally(), 'Missing flag did not default to disabled.');

$productionDisabled = DriverFileConfig::fromEnvironment(
    ['APP_ENV' => 'production', 'DRIVER_FILE_INTEGRATION_ENABLED' => 'false'],
    []
);
driverFileConfigAssert($productionDisabled->status() === 'disabled', 'Production disabled configuration was not recognized.');

$productionEnabled = DriverFileConfig::fromEnvironment(
    ['APP_ENV' => 'production', 'DRIVER_FILE_INTEGRATION_ENABLED' => 'true'],
    []
);
driverFileConfigAssert($productionEnabled->status() === 'enabled_production' && $productionEnabled->isEnabledInProduction() && !$productionEnabled->isEnabledLocally(), 'Explicit Production enablement was not recognized independently of authorization.');

foreach ([
    ['APP_ENV' => 'staging', 'DRIVER_FILE_INTEGRATION_ENABLED' => 'true'],
    ['APP_ENV' => 'local', 'DRIVER_FILE_INTEGRATION_ENABLED' => 'yes'],
] as $invalid) {
    driverFileConfigAssert(DriverFileConfig::fromEnvironment($invalid, [])->status() === 'unavailable', 'Invalid configuration did not fail closed.');
}

$conflict = DriverFileConfig::fromEnvironment(
    ['APP_ENV' => 'local', 'DRIVER_FILE_INTEGRATION_ENABLED' => 'false'],
    ['APP_ENV' => 'local', 'DRIVER_FILE_INTEGRATION_ENABLED' => 'true']
);
driverFileConfigAssert($conflict->status() === 'unavailable', 'Conflicting environment sources were accepted.');

$currentPolicy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
foreach (['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'] as $role) {
    driverFileConfigAssert($currentPolicy->allows($role, Permission::DRIVER_READ), 'Confirmed Driver Information role was not configured.');
}
foreach (['Other'] as $role) {
    driverFileConfigAssert(!$currentPolicy->allows($role, Permission::DRIVER_READ), 'An unapproved role received driver file permission.');
}

foreach (['.env.example', '.env.production.example'] as $template) {
    $contents = file_get_contents(__DIR__ . '/../' . $template);
    driverFileConfigAssert(is_string($contents) && preg_match('/^DRIVER_FILE_INTEGRATION_ENABLED=false\s*$/m', $contents) === 1, 'File integration template is not disabled by default.');
}

echo "Driver file configuration tests passed.\n";
