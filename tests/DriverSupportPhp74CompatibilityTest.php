<?php

declare(strict_types=1);

define('DRIVER_SUPPORT_ISOLATED_RUNTIME', true);
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../objects/ApiRouteDispatcher.php';
require_once __DIR__ . '/../objects/DriverSupportEndpoint.php';

function ds74Assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class DriverSupport74FakeRepository
{
    public function findEligibleDriverByEmployeeCode(string $employeeCode): array
    {
        return [
            'EMPLOYEE_CODE' => $employeeCode,
            'TITLE_NAME' => null,
            'FNAME' => 'Synthetic',
            'LNAME' => 'Driver',
            'M_CUSTOMER' => null,
            'RESIGN' => null,
            'DRIVER_LC_EXP' => null,
            'HEALTHCHECKUP_DATE' => null,
            'CUSTOMER_FULL_NAME' => null,
            'CUSTOMER_SHORT_NAME' => null,
        ];
    }

    public function enrichCustomerInformation(array $driver): array
    {
        return $driver;
    }

    public function findVehicleByLicensePlate(string $plate): array
    {
        return [
            'VH_CODE' => 'TEST-1', 'DRIVER_CODE' => null, 'INRC_NAME' => null,
            'INRC_POLICY_NO' => null, 'INRC_EXP_DATE' => null, 'ACT_POLICY_NO' => null,
            'ACT_EXP_DATE' => null, 'TAX_EXP_DATE' => null, 'VH_CHECKUP_DATE' => null,
        ];
    }

    public function findVehiclesByDriverCode(string $employeeCode): array
    {
        return [[
            'VH_CODE' => 'TEST-1', 'DRIVER_CODE' => $employeeCode, 'INRC_NAME' => null,
            'INRC_POLICY_NO' => null, 'INRC_EXP_DATE' => null, 'ACT_POLICY_NO' => null,
            'ACT_EXP_DATE' => null, 'TAX_EXP_DATE' => null, 'VH_CHECKUP_DATE' => null,
            'LICENSE_PLATE' => 'TEST-PLATE',
        ]];
    }
}

$key = str_repeat('a', 64);
$ready = DriverSupportConfig::fromEnvironment([
    'APP_ENV' => 'production',
    'DRIVER_SUPPORT_ENABLED' => 'true',
    'DRIVER_SUPPORT_API_KEY' => $key,
], []);
$factoryCalls = 0;
$factory = static function () use (&$factoryCalls) {
    $factoryCalls++;
    return new DriverSupport74FakeRepository();
};

$unauthenticated = DriverSupportEndpoint::handle('driver', ['REQUEST_METHOD' => 'GET'], ['EMPLOYEE_CODE' => 'KPN001'], 'EMPLOYEE_CODE=KPN001', $factory, $ready);
ds74Assert($unauthenticated['statusCode'] === 401 && $factoryCalls === 0, 'Unauthenticated request reached repository factory.');
$invalidKey = DriverSupportEndpoint::handle('driver', ['REQUEST_METHOD' => 'GET', 'HTTP_X_API_KEY' => str_repeat('b', 64)], ['EMPLOYEE_CODE' => 'KPN001'], 'EMPLOYEE_CODE=KPN001', $factory, $ready);
ds74Assert($invalidKey['statusCode'] === 401 && $factoryCalls === 0, 'Invalid API key reached repository factory.');
$invalidParameter = DriverSupportEndpoint::handle('driver', ['REQUEST_METHOD' => 'GET', 'HTTP_X_API_KEY' => $key], ['EMPLOYEE_CODE' => ['KPN001']], 'EMPLOYEE_CODE[]=KPN001', $factory, $ready);
ds74Assert($invalidParameter['statusCode'] === 400 && $factoryCalls === 0, 'Invalid parameter reached repository factory.');
$wrongMethod = DriverSupportEndpoint::handle('driver', ['REQUEST_METHOD' => 'POST', 'HTTP_X_API_KEY' => $key], ['EMPLOYEE_CODE' => 'KPN001'], 'EMPLOYEE_CODE=KPN001', $factory, $ready);
ds74Assert($wrongMethod['statusCode'] === 405 && $factoryCalls === 0, 'Unsupported method reached repository factory.');
$duplicateParameter = DriverSupportEndpoint::handle('driver', ['REQUEST_METHOD' => 'GET', 'HTTP_X_API_KEY' => $key], ['EMPLOYEE_CODE' => 'KPN001'], 'EMPLOYEE_CODE=KPN001&EMPLOYEE_CODE=KPN002', $factory, $ready);
ds74Assert($duplicateParameter['statusCode'] === 400 && $factoryCalls === 0, 'Duplicate parameter reached repository factory.');
$forbidden = (new DriverSupportServiceAuthorization())->authorize(null, DriverSupportServiceAuthorization::DRIVER_READ);
ds74Assert(!$forbidden->isAuthorized(), 'Missing service identity was authorized.');
$databaseFailure = DriverSupportEndpoint::handle(
    'driver',
    ['REQUEST_METHOD' => 'GET', 'HTTP_X_API_KEY' => $key],
    ['EMPLOYEE_CODE' => 'KPN001'],
    'EMPLOYEE_CODE=KPN001',
    static function () { throw new PDOException('synthetic database failure'); },
    $ready
);
ds74Assert($databaseFailure['statusCode'] === 500 && $databaseFailure['body']['message'] === 'Unable to retrieve Driver Support data.', 'Database error contract changed.');

$disabled = DriverSupportConfig::fromEnvironment([
    'APP_ENV' => 'production', 'DRIVER_SUPPORT_ENABLED' => 'false', 'DRIVER_SUPPORT_API_KEY' => $key,
], []);
$disabledResult = DriverSupportEndpoint::handle('driver', ['REQUEST_METHOD' => 'GET', 'HTTP_X_API_KEY' => $key], ['EMPLOYEE_CODE' => 'KPN001'], 'EMPLOYEE_CODE=KPN001', $factory, $disabled);
ds74Assert($disabledResult['statusCode'] === 503 && $factoryCalls === 0, 'Disabled feature flag reached repository factory.');

$cases = [
    ['driver', ['EMPLOYEE_CODE' => 'KPN001'], 'EMPLOYEE_CODE=KPN001'],
    ['vehicle', ['LICENSE_PLATE' => 'TEST-PLATE'], 'LICENSE_PLATE=TEST-PLATE'],
    ['vehicles', ['EMPLOYEE_CODE' => 'KPN001'], 'EMPLOYEE_CODE=KPN001'],
];
foreach ($cases as $case) {
    $result = DriverSupportEndpoint::handle(
        $case[0], ['REQUEST_METHOD' => 'GET', 'HTTP_X_API_KEY' => $key], $case[1], $case[2], $factory, $ready
    );
    ds74Assert($result['statusCode'] === 200 && $result['body']['status'] === 'success', 'Endpoint contract failed: ' . $case[0]);
    $data = $result['body']['data'];
    $expectedFields = $case[0] === 'driver'
        ? ['EMPLOYEE_CODE', 'TITLE_NAME', 'FNAME', 'LNAME', 'M_CUSTOMER', 'RESIGN', 'DRIVER_LC_EXP', 'HEALTHCHECKUP_DATE', 'CUSTOMER_FULL_NAME', 'CUSTOMER_SHORT_NAME']
        : ($case[0] === 'vehicle'
            ? ['VH_CODE', 'DRIVER_CODE', 'INRC_NAME', 'INRC_POLICY_NO', 'INRC_EXP_DATE', 'ACT_POLICY_NO', 'ACT_EXP_DATE', 'TAX_EXP_DATE', 'VH_CHECKUP_DATE']
            : []);
    if ($case[0] === 'vehicles') {
        ds74Assert(is_array($data) && count($data) === 1, 'Vehicle mapping result shape changed.');
        $data = $data[0];
        $expectedFields = ['VH_CODE', 'DRIVER_CODE', 'INRC_NAME', 'INRC_POLICY_NO', 'INRC_EXP_DATE', 'ACT_POLICY_NO', 'ACT_EXP_DATE', 'TAX_EXP_DATE', 'VH_CHECKUP_DATE', 'LICENSE_PLATE'];
    }
    ds74Assert(is_array($data) && array_keys($data) === $expectedFields, 'Response field contract changed: ' . $case[0]);
}
ds74Assert($factoryCalls === 3, 'Unexpected repository factory call count.');

$routes = require __DIR__ . '/../config/api_routes.php';
$allowed = [
    '/api/driver-support/driver' => $routes['/api/driver-support/driver'],
    '/api/driver-support/vehicle' => $routes['/api/driver-support/vehicle'],
    '/api/driver-support/vehicles' => $routes['/api/driver-support/vehicles'],
];
ds74Assert(ApiRouteDispatcher::resolve('/new-erp/api/driver-support/vehicle?x=1', $allowed, '/new-erp', true) !== null, 'Approved subdirectory route rejected.');
ds74Assert(ApiRouteDispatcher::resolve('/new-erp/api/driver/read', $allowed, '/new-erp', true) === null, 'Unrelated route was exposed.');
ds74Assert(ApiRouteDispatcher::resolve('/new-erp/api/driver-support/vehicle/../driver', $allowed, '/new-erp', true) === null, 'Traversal-like route was accepted.');

echo "Driver Support PHP 7.4 compatibility tests passed.\n";
