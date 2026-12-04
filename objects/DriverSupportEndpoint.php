<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/driver_support.php';
require_once __DIR__ . '/DriverSupportAuthenticator.php';
require_once __DIR__ . '/DriverSupportServiceAuthorization.php';

/** Shared request pipeline for local-only Driver Support HTTP endpoints. */
final class DriverSupportEndpoint
{
    private const COMMON_HEADERS = [
        'Content-Type' => 'application/json; charset=utf-8',
        'Cache-Control' => 'no-store',
    ];

    private const DRIVER_FIELDS = [
        'EMPLOYEE_CODE',
        'TITLE_NAME',
        'FNAME',
        'LNAME',
        'M_CUSTOMER',
        'RESIGN',
        'DRIVER_LC_EXP',
        'HEALTHCHECKUP_DATE',
        'CUSTOMER_FULL_NAME',
        'CUSTOMER_SHORT_NAME',
    ];

    private const VEHICLE_FIELDS = [
        'VH_CODE',
        'DRIVER_CODE',
        'INRC_NAME',
        'INRC_POLICY_NO',
        'INRC_EXP_DATE',
        'ACT_POLICY_NO',
        'ACT_EXP_DATE',
        'TAX_EXP_DATE',
        'VH_CHECKUP_DATE',
    ];

    private const ASSIGNED_VEHICLE_FIELDS = [
        'VH_CODE',
        'DRIVER_CODE',
        'INRC_NAME',
        'INRC_POLICY_NO',
        'INRC_EXP_DATE',
        'ACT_POLICY_NO',
        'ACT_EXP_DATE',
        'TAX_EXP_DATE',
        'VH_CHECKUP_DATE',
        'LICENSE_PLATE',
    ];

    /**
     * Run the endpoint with the real request globals and emit its JSON response.
     * The repository factory is invoked only after auth and input validation.
     */
    public static function dispatch(string $operation, callable $repositoryFactory): void
    {
        $result = self::handle(
            $operation,
            $_SERVER,
            $_GET,
            is_string($_SERVER['QUERY_STRING'] ?? null) ? $_SERVER['QUERY_STRING'] : '',
            $repositoryFactory
        );

        http_response_code($result['statusCode']);
        foreach ($result['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }

        $json = json_encode(
            $result['body'],
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($json === false) {
            http_response_code(500);
            echo '{"status":"error","message":"Unable to retrieve Driver Support data."}';
            exit;
        }

        echo $json;
        exit;
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $query
     * @return array{statusCode: int, headers: array<string, string>, body: array<string, mixed>}
     */
    public static function handle(
        string $operation,
        array $server,
        array $query,
        string $queryString,
        callable $repositoryFactory,
        ?DriverSupportConfig $configuration = null
    ): array {
        if (($server['REQUEST_METHOD'] ?? '') !== 'GET') {
            return self::error(405, 'Method not allowed.', ['Allow' => 'GET']);
        }

        $route = self::route($operation);
        if ($route === null) {
            return self::error(500, 'Unable to retrieve Driver Support data.');
        }

        try {
            $configuration ??= DriverSupportConfig::fromEnvironment();
            $authentication = (new DriverSupportAuthenticator($configuration))->authenticateFromGlobals($server);
            if (!$authentication->isAuthenticated()) {
                return self::error($authentication->statusCode(), $authentication->message());
            }

            $authorization = (new DriverSupportServiceAuthorization())->authorize(
                $authentication->identity(),
                $route['permission']
            );
            if (!$authorization->isAuthorized()) {
                return self::error($authorization->statusCode(), $authorization->message());
            }

            if (self::hasDuplicateQueryParameter($route['parameter'], $queryString)) {
                return self::error(400, 'Invalid or duplicate request parameter.');
            }

            $value = self::validatedParameter(
                $route['parameter'],
                $query[$route['parameter']] ?? null,
                $route['maximumLength'],
                $route['parameter'] === 'EMPLOYEE_CODE'
            );
            if ($value === null) {
                return self::error(400, 'Invalid or missing ' . $route['parameter'] . '.');
            }

            $repository = $repositoryFactory();
            if (!is_object($repository) || !method_exists($repository, $route['method'])) {
                throw new LogicException('Driver Support repository is unavailable.');
            }

            return self::successForOperation(
                $operation,
                $route['method'],
                $repository,
                $value
            );
        } catch (Throwable $exception) {
            error_log('[Driver Support] Request processing failed (' . $operation . '; ' . get_class($exception) . ').');
            return self::error(500, 'Unable to retrieve Driver Support data.');
        }
    }

    private static function route(string $operation): ?array
    {
        if ($operation === 'driver') {
            return [
                'permission' => DriverSupportServiceAuthorization::DRIVER_READ,
                'parameter' => 'EMPLOYEE_CODE',
                'maximumLength' => 6,
                'method' => 'findEligibleDriverByEmployeeCode',
            ];
        }
        if ($operation === 'vehicle') {
            return [
                'permission' => DriverSupportServiceAuthorization::VEHICLE_READ,
                'parameter' => 'LICENSE_PLATE',
                'maximumLength' => 50,
                'method' => 'findVehicleByLicensePlate',
            ];
        }
        if ($operation === 'vehicles') {
            return [
                'permission' => DriverSupportServiceAuthorization::VEHICLES_READ,
                'parameter' => 'EMPLOYEE_CODE',
                'maximumLength' => 6,
                'method' => 'findEligibleDriverByEmployeeCode',
            ];
        }

        return null;
    }

    private static function validatedParameter(
        string $name,
        $value,
        int $maximumLength,
        bool $rejectOuterWhitespace
    ): ?string {
        if (
            !is_string($value) ||
            $value === '' ||
            trim($value) === '' ||
            preg_match('//u', $value) !== 1 ||
            preg_match('/\p{Cc}/u', $value) === 1 ||
            ($rejectOuterWhitespace && $value !== trim($value)) ||
            mb_strlen($value, 'UTF-8') > $maximumLength
        ) {
            return null;
        }

        return $value;
    }

    private static function hasDuplicateQueryParameter(string $parameter, string $queryString): bool
    {
        if ($queryString === '') {
            return false;
        }

        $separators = ini_get('arg_separator.input');
        $separators = is_string($separators) && $separators !== '' ? $separators : '&';
        $parts = preg_split('/[' . preg_quote($separators, '/') . ']/', $queryString) ?: [];
        $matches = 0;

        foreach ($parts as $part) {
            $equalsAt = strpos($part, '=');
            $rawName = $equalsAt === false ? $part : substr($part, 0, $equalsAt);
            $decodedName = urldecode($rawName);
            $name = str_replace(['.', ' '], '_', $decodedName);

            if ($name === $parameter) {
                if ($decodedName !== $parameter) {
                    return true;
                }
                $matches++;
            } elseif (strncmp($name, $parameter . '[', strlen($parameter) + 1) === 0) {
                return true;
            } elseif (trim($name, '_') === $parameter) {
                // PHP normalizes dots and spaces in names; reject whitespace aliases too.
                return true;
            }

            if ($matches > 1) {
                return true;
            }
        }

        return false;
    }

    private static function successForOperation(
        string $operation,
        string $method,
        object $repository,
        string $value
    ): array {
        if ($operation === 'vehicles') {
            $driver = $repository->{$method}($value);
            if ($driver === null) {
                return self::error(404, 'Driver not found.');
            }
            if (!is_array($driver)) {
                throw new UnexpectedValueException('Driver Support repository result is invalid.');
            }

            $vehicles = $repository->findVehiclesByDriverCode($value);
            if (!is_array($vehicles) || !self::isList($vehicles)) {
                throw new UnexpectedValueException('Driver Support repository result is invalid.');
            }

            $data = [];
            foreach ($vehicles as $vehicle) {
                if (!is_array($vehicle)) {
                    throw new UnexpectedValueException('Driver Support repository result is invalid.');
                }
                $data[] = self::projectFields($vehicle, self::ASSIGNED_VEHICLE_FIELDS);
            }

            return self::success($data);
        }

        $record = $repository->{$method}($value);
        if ($record === null) {
            return self::error(
                404,
                $operation === 'driver' ? 'Driver not found.' : 'Vehicle not found.'
            );
        }
        if (!is_array($record)) {
            throw new UnexpectedValueException('Driver Support repository result is invalid.');
        }

        if ($operation === 'driver') {
            if (!method_exists($repository, 'enrichCustomerInformation')) {
                throw new LogicException('Driver Support customer lookup is unavailable.');
            }
            $record = $repository->enrichCustomerInformation($record);
            if (!is_array($record)) {
                throw new UnexpectedValueException('Driver Support repository result is invalid.');
            }
        }

        $fields = $operation === 'driver' ? self::DRIVER_FIELDS : self::VEHICLE_FIELDS;
        return self::success(self::projectFields($record, $fields));
    }

    private static function projectFields(array $record, array $fields): array
    {
        $projected = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $record)) {
                throw new UnexpectedValueException('Driver Support repository result is incomplete.');
            }
            $projected[$field] = $record[$field];
        }

        return $projected;
    }

    private static function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    private static function success(array $data): array
    {
        return [
            'statusCode' => 200,
            'headers' => self::COMMON_HEADERS,
            'body' => [
                'status' => 'success',
                'message' => 'Data retrieved successfully.',
                'data' => $data,
            ],
        ];
    }

    private static function error(int $statusCode, string $message, array $headers = []): array
    {
        return [
            'statusCode' => $statusCode,
            'headers' => array_merge(self::COMMON_HEADERS, $headers),
            'body' => [
                'status' => 'error',
                'message' => $message,
            ],
        ];
    }
}
