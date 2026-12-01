<?php

declare(strict_types=1);

$_ENV = array_merge($_ENV, [
    'APP_ENV' => getenv('SAFEOP_DS_TEST_ENV') ?: 'production',
    'DRIVER_SUPPORT_ENABLED' => getenv('SAFEOP_DS_TEST_ENABLED') ?: 'true',
    'DRIVER_SUPPORT_API_KEY' => str_repeat('a', 64),
]);
require_once __DIR__ . '/../../objects/DriverSupportEndpoint.php';
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$routes = require __DIR__ . '/../../config/api_routes.php';
if (!is_string($requestPath) || !isset($routes[$requestPath]) || !in_array($requestPath, [
    '/api/driver-support/driver',
    '/driver-support/driver.php',
], true)) {
    http_response_code(404);
    exit;
}

final class DriverSupportHttpFixtureRepository
{
    public function findEligibleDriverByEmployeeCode(string $code): ?array
    {
        return [
            'EMPLOYEE_CODE' => $code, 'TITLE_NAME' => null, 'FNAME' => 'Synthetic', 'LNAME' => 'Driver',
            'M_CUSTOMER' => null, 'RESIGN' => null, 'DRIVER_LC_EXP' => null, 'HEALTHCHECKUP_DATE' => null,
            'CUSTOMER_FULL_NAME' => null, 'CUSTOMER_SHORT_NAME' => null,
        ];
    }

    public function enrichCustomerInformation(array $driver): array { return $driver; }
    public function findVehicleByLicensePlate(string $plate): ?array { return null; }
    public function findVehiclesByDriverCode(string $code): array { return []; }
}

header('X-Test-Session-Status: ' . session_status());
$queryString = is_string($_SERVER['QUERY_STRING'] ?? null) ? $_SERVER['QUERY_STRING'] : '';
DriverSupportEndpoint::dispatch('driver', static function (): DriverSupportHttpFixtureRepository {
    $marker = getenv('SAFEOP_DS_FACTORY_MARKER');
    if (is_string($marker) && $marker !== '') {
        file_put_contents($marker, 'called');
    }
    return new DriverSupportHttpFixtureRepository();
});
