<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/DriverSupportEndpoint.php';

function driverSupportEndpointAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function driverSupportEndpointIsList(array $value): bool
{
    return $value === [] || array_keys($value) === range(0, count($value) - 1);
}

final class DriverSupportEndpointFixtureRepository
{
    public array $calls = [];
    public ?Throwable $driverException = null;
    public ?Throwable $customerException = null;
    public ?Throwable $vehicleException = null;
    public ?Throwable $vehiclesException = null;
    public ?array $customerData = null;
    public ?array $driver;
    public ?array $vehicle;
    public array $vehicles;

    public function __construct(?array $driver = null, ?array $vehicle = null, array $vehicles = [])
    {
        $this->driver = $driver;
        $this->vehicle = $vehicle;
        $this->vehicles = $vehicles;
    }

    public function findEligibleDriverByEmployeeCode(string $code): ?array
    {
        $this->calls[] = ['driver', $code];
        if ($this->driverException !== null) {
            throw $this->driverException;
        }
        return $this->driver;
    }

    public function enrichCustomerInformation(array $driver): array
    {
        if ($this->customerException !== null) {
            throw $this->customerException;
        }
        $driver['CUSTOMER_FULL_NAME'] = $this->customerData['FULL_NAME'] ?? null;
        $driver['CUSTOMER_SHORT_NAME'] = $this->customerData['SHORT_NAME'] ?? null;
        return $driver;
    }

    public function findVehicleByLicensePlate(string $plate): ?array
    {
        $this->calls[] = ['vehicle', $plate];
        if ($this->vehicleException !== null) {
            throw $this->vehicleException;
        }
        return $this->vehicle;
    }

    public function findVehiclesByDriverCode(string $code): array
    {
        $this->calls[] = ['vehicles', $code];
        if ($this->vehiclesException !== null) {
            throw $this->vehiclesException;
        }
        return $this->vehicles;
    }
}

function endpointDriverFixture(): array
{
    return [
        'EMPLOYEE_CODE' => '000123',
        'TITLE_NAME' => 'Synthetic title',
        'FNAME' => 'Synthetic first',
        'LNAME' => 'Synthetic last',
        'M_CUSTOMER' => null,
        'RESIGN' => null,
        'DRIVER_LC_EXP' => '2030-01-02',
        'HEALTHCHECKUP_DATE' => null,
        'CUSTOMER_FULL_NAME' => null,
        'CUSTOMER_SHORT_NAME' => null,
        'INTERNAL_SECRET' => 'synthetic-internal-data',
    ];
}

function endpointVehicleFixture(string $plate = 'SYNTHETIC-PLATE'): array
{
    return [
        'VH_CODE' => '000042',
        'DRIVER_CODE' => '000123',
        'INRC_NAME' => null,
        'INRC_POLICY_NO' => null,
        'INRC_EXP_DATE' => null,
        'ACT_POLICY_NO' => 'SYNTHETIC-ACT-POLICY',
        'ACT_EXP_DATE' => '2031-04-05',
        'TAX_EXP_DATE' => null,
        'VH_CHECKUP_DATE' => '2032-06-07',
        'LICENSE_PLATE' => $plate,
        'INTERNAL_SECRET' => 'synthetic-internal-data',
    ];
}

function runDriverSupportEndpoint(
    string $operation,
    array $query,
    string $queryString,
    ?DriverSupportEndpointFixtureRepository $repository,
    ?string $requestKey,
    string $method = 'GET',
    ?DriverSupportConfig $configuration = null
): array {
    $oldServer = $_SERVER;
    $oldGet = $_GET;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['QUERY_STRING'] = $queryString;
    if ($requestKey === null) {
        unset($_SERVER['HTTP_X_API_KEY']);
    } else {
        $_SERVER['HTTP_X_API_KEY'] = $requestKey;
    }
    $_GET = $query;

    $factoryCalls = 0;
    try {
        return DriverSupportEndpoint::handle(
            $operation,
            $_SERVER,
            $_GET,
            $queryString,
            static function () use ($repository, &$factoryCalls): object {
                $factoryCalls++;
                if ($repository === null) {
                    throw new RuntimeException('Synthetic repository is unavailable.');
                }
                return $repository;
            },
            $configuration
        ) + ['factoryCalls' => $factoryCalls];
    } finally {
        $_SERVER = $oldServer;
        $_GET = $oldGet;
    }
}

function assertEndpointStatus(array $result, int $status, string $name): void
{
    driverSupportEndpointAssert($result['statusCode'] === $status, $name . ' returned wrong HTTP status.');
    driverSupportEndpointAssert(
        ($result['headers']['Content-Type'] ?? null) === 'application/json; charset=utf-8',
        $name . ' omitted the JSON content type.'
    );
    driverSupportEndpointAssert(
        ($result['headers']['Cache-Control'] ?? null) === 'no-store',
        $name . ' omitted no-store caching.'
    );
    driverSupportEndpointAssert(
        !array_key_exists('Access-Control-Allow-Origin', $result['headers']),
        $name . ' unexpectedly enabled CORS.'
    );
}

$apiKey = str_repeat('c', 64);
$readyConfig = DriverSupportConfig::fromEnvironment([
    'APP_ENV' => 'local',
    'DRIVER_SUPPORT_ENABLED' => 'true',
    'DRIVER_SUPPORT_API_KEY' => $apiKey,
]);
$driverFields = [
    'EMPLOYEE_CODE', 'TITLE_NAME', 'FNAME', 'LNAME', 'M_CUSTOMER',
    'RESIGN', 'DRIVER_LC_EXP', 'HEALTHCHECKUP_DATE',
    'CUSTOMER_FULL_NAME', 'CUSTOMER_SHORT_NAME',
];
$vehicleFields = [
    'VH_CODE', 'DRIVER_CODE', 'INRC_NAME', 'INRC_POLICY_NO', 'INRC_EXP_DATE',
    'ACT_POLICY_NO', 'ACT_EXP_DATE', 'TAX_EXP_DATE', 'VH_CHECKUP_DATE',
];
$assignedFields = array_merge($vehicleFields, ['LICENSE_PLATE']);

// Method, configuration, authentication and query credentials fail before repository creation.
$fixture = new DriverSupportEndpointFixtureRepository(endpointDriverFixture());
$result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, null, 'GET', $readyConfig);
assertEndpointStatus($result, 401, 'Missing API key');
driverSupportEndpointAssert($result['factoryCalls'] === 0, 'Unauthenticated request reached repository factory.');

$result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, str_repeat('d', 64), 'GET', $readyConfig);
assertEndpointStatus($result, 401, 'Incorrect API key');
driverSupportEndpointAssert($result['factoryCalls'] === 0, 'Invalid credential reached repository factory.');

$disabledConfig = DriverSupportConfig::fromEnvironment([]);
$result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, $apiKey, 'GET', $disabledConfig);
assertEndpointStatus($result, 503, 'Disabled integration');
driverSupportEndpointAssert($result['factoryCalls'] === 0, 'Disabled integration reached repository factory.');

$missingConfig = DriverSupportConfig::fromEnvironment([
    'APP_ENV' => 'local', 'DRIVER_SUPPORT_ENABLED' => 'true',
]);
$result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, $apiKey, 'GET', $missingConfig);
assertEndpointStatus($result, 503, 'Missing configuration');

$productionConfig = DriverSupportConfig::fromEnvironment([
    'APP_ENV' => 'production', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => $apiKey,
]);
$result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, $apiKey, 'GET', $productionConfig);
assertEndpointStatus($result, 200, 'Production-enabled integration');
driverSupportEndpointAssert($result['factoryCalls'] === 1, 'Valid production integration did not reach repository factory.');

foreach ([[], ['APP_ENV' => 'staging']] as $invalidEnvironment) {
    $environmentWithEnabled = $invalidEnvironment + [
        'DRIVER_SUPPORT_ENABLED' => 'true',
        'DRIVER_SUPPORT_API_KEY' => $apiKey,
    ];
    $invalidEnvironmentConfig = DriverSupportConfig::fromEnvironment($environmentWithEnabled);
    driverSupportEndpointAssert($invalidEnvironmentConfig->status() === 'unavailable', 'Enabled integration accepted a missing or unsupported APP_ENV.');
}

foreach ([
    [
        ['APP_ENV' => 'local', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => $apiKey],
        ['APP_ENV' => 'production'],
        'Process production with local application configuration',
    ],
    [
        ['APP_ENV' => 'production', 'DRIVER_SUPPORT_ENABLED' => 'true', 'DRIVER_SUPPORT_API_KEY' => $apiKey],
        ['APP_ENV' => 'local'],
        'Process local with production application configuration',
    ],
] as [$applicationEnvironment, $processEnvironment, $caseName]) {
    $conflictingConfig = DriverSupportConfig::fromEnvironment($applicationEnvironment, $processEnvironment);
    $result = runDriverSupportEndpoint(
        'driver',
        ['EMPLOYEE_CODE' => '000123'],
        'EMPLOYEE_CODE=000123',
        $fixture,
        $apiKey,
        'GET',
        $conflictingConfig
    );
    assertEndpointStatus($result, 503, $caseName);
    driverSupportEndpointAssert($result['factoryCalls'] === 0, $caseName . ' reached repository factory.');
}

$result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123', 'api_key' => $apiKey], 'EMPLOYEE_CODE=000123&api_key=' . $apiKey, $fixture, null, 'GET', $readyConfig);
assertEndpointStatus($result, 401, 'Credential in query string');
driverSupportEndpointAssert($result['factoryCalls'] === 0, 'Query-string credential reached repository factory.');

$result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, null, 'POST', $readyConfig);
assertEndpointStatus($result, 405, 'Unsupported method');
driverSupportEndpointAssert(($result['headers']['Allow'] ?? null) === 'GET', '405 response omitted Allow: GET.');
driverSupportEndpointAssert($result['factoryCalls'] === 0, 'Unsupported method reached repository factory.');

// Required, shape, length, character and duplicate-query validation.
$invalidInputs = [
    [[], '', 'Missing parameter'],
    [['EMPLOYEE_CODE' => ''], 'EMPLOYEE_CODE=', 'Empty parameter'],
    [['EMPLOYEE_CODE' => ['000123']], 'EMPLOYEE_CODE%5B%5D=000123', 'Array parameter'],
    [['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE.CODE=000123', 'PHP-normalized parameter name'],
    [['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123&EMPLOYEE.CODE=000124', 'Normalized duplicate parameter names'],
    [['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE%20=000123', 'Whitespace-normalized parameter name'],
    [['EMPLOYEE_CODE' => '000123'], '%20EMPLOYEE_CODE=000123', 'Leading-whitespace parameter alias'],
    [['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123&EMPLOYEE%5FCODE=000124', 'Mixed canonical and encoded duplicate'],
    [['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123&EMPLOYEE_CODE[]=000124', 'Mixed canonical and array alias'],
    [['EMPLOYEE_CODE' => '0001234'], 'EMPLOYEE_CODE=0001234', 'Oversized employee code'],
    [['EMPLOYEE_CODE' => "\xFF"], 'EMPLOYEE_CODE=%FF', 'Malformed UTF-8 parameter'],
    [['EMPLOYEE_CODE' => "000\n12"], 'EMPLOYEE_CODE=bad', 'Control character'],
    [['EMPLOYEE_CODE' => "000123", 'unused' => 'x'], 'EMPLOYEE_CODE=000123&EMPLOYEE_CODE=000124', 'Duplicate query parameter'],
    [['EMPLOYEE_CODE' => '000124'], '%45MPLOYEE_CODE=000123&EMPLOYEE_CODE=000124', 'Encoded duplicate query parameter'],
    [['EMPLOYEE_CODE' => ['000124']], 'EMPLOYEE_CODE%5B%5D=000124', 'Bracketed query parameter'],
];
foreach ([
    'EMPLOYEE_CODE=000123' => ['EMPLOYEE_CODE' => '000123'],
    'EMPLOYEE%5FCODE=000123' => ['EMPLOYEE_CODE' => '000123'],
    'LICENSE%5FPLATE=TH%E0%B8%81-1234' => ['LICENSE_PLATE' => 'THก-1234'],
] as $raw => $expectedParsed) {
    parse_str($raw, $parsedByPhp);
    driverSupportEndpointAssert($parsedByPhp === $expectedParsed, 'PHP query parsing fixture differs from expected canonical parsing.');
}
foreach ($invalidInputs as [$query, $rawQuery, $name]) {
    $fixture = new DriverSupportEndpointFixtureRepository(endpointDriverFixture());
    $result = runDriverSupportEndpoint('driver', $query, $rawQuery, $fixture, $apiKey, 'GET', $readyConfig);
    assertEndpointStatus($result, 400, $name);
    driverSupportEndpointAssert($result['factoryCalls'] === 0, $name . ' reached repository factory.');
}

foreach ([
    ['vehicle', ['LICENSE_PLATE' => 'THก-1234'], 'LICENSE%5FPLATE=TH%E0%B8%81-1234', 'Encoded canonical plate'],
    ['vehicles', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE%5FCODE=000123', 'Encoded canonical employee code'],
] as [$operation, $query, $raw, $name]) {
    $fixture = $operation === 'vehicle'
        ? new DriverSupportEndpointFixtureRepository(null, endpointVehicleFixture('THก-1234'))
        : new DriverSupportEndpointFixtureRepository(endpointDriverFixture());
    $result = runDriverSupportEndpoint($operation, $query, $raw, $fixture, $apiKey, 'GET', $readyConfig);
    assertEndpointStatus($result, 200, $name);
    driverSupportEndpointAssert($result['factoryCalls'] === 1, $name . ' did not invoke its repository.');
}

$tooLongPlate = str_repeat('ก', 51);
$fixture = new DriverSupportEndpointFixtureRepository(null, endpointVehicleFixture());
$result = runDriverSupportEndpoint('vehicle', ['LICENSE_PLATE' => $tooLongPlate], 'LICENSE_PLATE=oversized', $fixture, $apiKey, 'GET', $readyConfig);
assertEndpointStatus($result, 400, 'Oversized license plate');
driverSupportEndpointAssert($result['factoryCalls'] === 0, 'Oversized plate reached repository factory.');
$fixture = new DriverSupportEndpointFixtureRepository(null, endpointVehicleFixture());
$result = runDriverSupportEndpoint('vehicle', ['LICENSE_PLATE' => ['PLATE']], 'LICENSE_PLATE%5B%5D=PLATE', $fixture, $apiKey, 'GET', $readyConfig);
assertEndpointStatus($result, 400, 'Array license plate');

// API 1 preserves the leading-zero identifier and exposes exactly its agreed fields.
$fixture = new DriverSupportEndpointFixtureRepository(endpointDriverFixture());
$result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, $apiKey, 'GET', $readyConfig);
assertEndpointStatus($result, 200, 'Driver lookup');
driverSupportEndpointAssert(array_keys($result['body']['data']) === $driverFields, 'Driver response field contract changed.');
driverSupportEndpointAssert($result['body']['data']['EMPLOYEE_CODE'] === '000123', 'Leading-zero employee code changed.');
driverSupportEndpointAssert(!array_key_exists('INTERNAL_SECRET', $result['body']['data']), 'Internal driver field leaked.');
driverSupportEndpointAssert($fixture->calls === [['driver', '000123']], 'Driver query was not called with original identifier.');

$customerDriver = endpointDriverFixture();
$customerDriver['M_CUSTOMER'] = '00123';
$fixture = new DriverSupportEndpointFixtureRepository($customerDriver);
$fixture->customerData = ['FULL_NAME' => 'ชื่อลูกค้าทดสอบ', 'SHORT_NAME' => 'ชื่อย่อ'];
$result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, $apiKey, 'GET', $readyConfig);
assertEndpointStatus($result, 200, 'Driver with customer');
driverSupportEndpointAssert(array_keys($result['body']['data']) === $driverFields, 'Enriched driver did not contain exactly ten fields.');
driverSupportEndpointAssert($result['body']['data']['M_CUSTOMER'] === '00123', 'Customer code was replaced or changed.');
driverSupportEndpointAssert($result['body']['data']['CUSTOMER_FULL_NAME'] === 'ชื่อลูกค้าทดสอบ', 'Customer full name was not returned.');
driverSupportEndpointAssert($result['body']['data']['CUSTOMER_SHORT_NAME'] === 'ชื่อย่อ', 'Customer short name was not returned.');

$fixture = new DriverSupportEndpointFixtureRepository(endpointDriverFixture());
$result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, $apiKey, 'GET', $readyConfig);
driverSupportEndpointAssert($result['body']['data']['CUSTOMER_FULL_NAME'] === null, 'Null customer code must preserve a null customer name.');
driverSupportEndpointAssert($result['body']['data']['CUSTOMER_SHORT_NAME'] === null, 'Null customer code must preserve a null short name.');
$customerDriver['M_CUSTOMER'] = 'MISSING';
$fixture = new DriverSupportEndpointFixtureRepository($customerDriver);
$fixture->customerData = null;
$result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, $apiKey, 'GET', $readyConfig);
driverSupportEndpointAssert($result['statusCode'] === 200, 'Missing customer must not make the driver lookup fail.');
driverSupportEndpointAssert($result['body']['data']['CUSTOMER_FULL_NAME'] === null && $result['body']['data']['CUSTOMER_SHORT_NAME'] === null, 'Missing customer must map to null names.');
$fixture = new DriverSupportEndpointFixtureRepository($customerDriver);
$fixture->customerException = new PDOException('Synthetic customer database detail.');
$result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, $apiKey, 'GET', $readyConfig);
assertEndpointStatus($result, 500, 'Customer database error');
driverSupportEndpointAssert(
    $result['body'] === ['status' => 'error', 'message' => 'Unable to retrieve Driver Support data.'],
    'Customer database error response was not generic.'
);

$missingDriverResults = [];
foreach ([null, null] as $ineligibleFixture) {
    $fixture = new DriverSupportEndpointFixtureRepository($ineligibleFixture);
    $result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, $apiKey, 'GET', $readyConfig);
    assertEndpointStatus($result, 404, 'Missing or ineligible driver');
    $missingDriverResults[] = $result['body'];
}
driverSupportEndpointAssert($missingDriverResults[0] === $missingDriverResults[1], 'Driver absence responses differ.');

// API 2 supports Thai characters and returns the exact nine-field object.
$thaiPlate = '70-กข ๑๒๓๔';
$fixture = new DriverSupportEndpointFixtureRepository(null, endpointVehicleFixture($thaiPlate));
$result = runDriverSupportEndpoint('vehicle', ['LICENSE_PLATE' => $thaiPlate], 'LICENSE_PLATE=' . rawurlencode($thaiPlate), $fixture, $apiKey, 'GET', $readyConfig);
assertEndpointStatus($result, 200, 'Thai license plate lookup');
driverSupportEndpointAssert(array_keys($result['body']['data']) === $vehicleFields, 'Vehicle response field contract changed.');
driverSupportEndpointAssert($result['body']['data']['INRC_NAME'] === null && $result['body']['data']['INRC_POLICY_NO'] === null, 'Nullable insurance fields changed.');
driverSupportEndpointAssert(!array_key_exists('LICENSE_PLATE', $result['body']['data']), 'Vehicle API response included a non-contract plate field.');
driverSupportEndpointAssert($fixture->calls === [['vehicle', $thaiPlate]], 'Vehicle query changed the submitted Thai plate.');

$fixture = new DriverSupportEndpointFixtureRepository(null, null);
$result = runDriverSupportEndpoint('vehicle', ['LICENSE_PLATE' => 'NOT-FOUND'], 'LICENSE_PLATE=NOT-FOUND', $fixture, $apiKey, 'GET', $readyConfig);
assertEndpointStatus($result, 404, 'Missing vehicle');

// API 3 verifies eligibility before loading the vehicle list and always returns a list.
foreach ([[], [endpointVehicleFixture()], [endpointVehicleFixture('PLATE-ONE'), endpointVehicleFixture('PLATE-TWO')]] as $assignedVehicles) {
    $fixture = new DriverSupportEndpointFixtureRepository(endpointDriverFixture(), null, $assignedVehicles);
    $result = runDriverSupportEndpoint('vehicles', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, $apiKey, 'GET', $readyConfig);
    assertEndpointStatus($result, 200, 'Assigned vehicles');
    driverSupportEndpointAssert(driverSupportEndpointIsList($result['body']['data']), 'Assigned vehicles response was not an array.');
    driverSupportEndpointAssert(count($result['body']['data']) === count($assignedVehicles), 'Assigned vehicle count changed.');
    foreach ($result['body']['data'] as $item) {
        driverSupportEndpointAssert(array_keys($item) === $assignedFields, 'Assigned vehicle field contract changed.');
        driverSupportEndpointAssert(!array_key_exists('INTERNAL_SECRET', $item), 'Internal vehicle field leaked.');
    }
    driverSupportEndpointAssert(
        array_column($fixture->calls, 0) === ['driver', 'vehicles'],
        'Assigned vehicle query did not follow successful driver eligibility.'
    );
}

$fixture = new DriverSupportEndpointFixtureRepository(null, null, [endpointVehicleFixture()]);
$result = runDriverSupportEndpoint('vehicles', ['EMPLOYEE_CODE' => '000999'], 'EMPLOYEE_CODE=000999', $fixture, $apiKey, 'GET', $readyConfig);
assertEndpointStatus($result, 404, 'Ineligible assigned-vehicle driver');
driverSupportEndpointAssert(array_column($fixture->calls, 0) === ['driver'], 'Vehicle query ran for an ineligible driver.');

// Repository and PDO failures remain generic and never expose exception detail.
foreach ([
    new PDOException('synthetic SQL, policy number, and connection detail'),
    new UnexpectedValueException('synthetic invalid date'),
    new UnexpectedValueException('synthetic duplicate record detail'),
] as $exception) {
    $fixture = new DriverSupportEndpointFixtureRepository();
    $fixture->driverException = $exception;
    $result = runDriverSupportEndpoint('driver', ['EMPLOYEE_CODE' => '000123'], 'EMPLOYEE_CODE=000123', $fixture, $apiKey, 'GET', $readyConfig);
    assertEndpointStatus($result, 500, 'Repository exception');
    driverSupportEndpointAssert(
        $result['body'] === ['status' => 'error', 'message' => 'Unable to retrieve Driver Support data.'],
        'Internal error response was not generic.'
    );
}

driverSupportEndpointAssert(session_status() === PHP_SESSION_NONE, 'Endpoint helper started a PHP session.');
driverSupportEndpointAssert(!isset($_SESSION['auth']['erp_access_token']), 'Endpoint helper created an ERP token.');

echo "Driver Support endpoint tests passed.\n";
