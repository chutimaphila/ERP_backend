<?php

declare(strict_types=1);

require_once __DIR__ . '/DriverSupportAuthenticator.php';

final class DriverSupportServiceAuthorization
{
    public const DRIVER_READ = 'driver-support.driver.read';
    public const VEHICLE_READ = 'driver-support.vehicle.read';
    public const VEHICLES_READ = 'driver-support.vehicles.read';

    private const DRIVER_SUPPORT_PERMISSIONS = [
        self::DRIVER_READ,
        self::VEHICLE_READ,
        self::VEHICLES_READ,
    ];

    public function permits(
        ?DriverSupportServiceIdentity $identity,
        string $permission
    ): bool {
        return $identity !== null &&
            $identity->serviceId() === DriverSupportServiceIdentity::SERVICE_ID &&
            in_array($permission, self::DRIVER_SUPPORT_PERMISSIONS, true);
    }

    public function authorize(
        ?DriverSupportServiceIdentity $identity,
        string $permission
    ): DriverSupportAuthorizationResult {
        if ($this->permits($identity, $permission)) {
            return DriverSupportAuthorizationResult::authorized();
        }

        return DriverSupportAuthorizationResult::forbidden();
    }
}

final class DriverSupportAuthorizationResult
{
    private int $statusCode;
    private string $message;

    private function __construct(int $statusCode, string $message)
    {
        $this->statusCode = $statusCode;
        $this->message = $message;
    }

    public static function authorized(): self
    {
        return new self(200, 'Service permission granted.');
    }

    public static function forbidden(): self
    {
        return new self(403, 'Service permission denied.');
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function message(): string
    {
        return $this->message;
    }

    public function isAuthorized(): bool
    {
        return $this->statusCode === 200;
    }
}
