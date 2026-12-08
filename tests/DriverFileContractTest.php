<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../objects/DriverFieldPolicy.php';

function driverFileContractAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

foreach (['HEALTHCHECKUP_NAME', 'PROFILEIMAGE_NAME', 'CRIMINALRECORD_NAME', 'DRIVINGLICENSE_NAME'] as $referenceField) {
    driverFileContractAssert(in_array($referenceField, DriverFieldPolicy::apiFields(), true), 'Driver API allowlist omits an approved employee file reference.');
    driverFileContractAssert(in_array($referenceField, DriverFieldPolicy::employeeFields(), true), 'Driver repository API selection omits an approved employee file reference.');
    driverFileContractAssert(!in_array($referenceField, DriverFieldPolicy::csvFields(), true), 'CSV export exposes a file reference.');

    $supportEndpoint = file_get_contents(__DIR__ . '/../objects/DriverSupportEndpoint.php');
    driverFileContractAssert(is_string($supportEndpoint) && !str_contains($supportEndpoint, $referenceField), 'Driver Support endpoint source exposes a file reference.');
}

echo "Driver file API contract tests passed.\n";
