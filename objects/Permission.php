<?php

declare(strict_types=1);

/** ERP permission identifiers recognized by backend authorization. */
final class Permission
{
    public const SAFEOP_LOGIN = 'safeop.login';
    public const DRIVER_SEARCH = 'driver.search';
    public const DRIVER_READ = 'driver.read';
    public const DRIVER_EXPORT = 'driver.export';
    public const DRIVER_SENSITIVE_READ = 'driver.sensitive.read';
    public const VEHICLE_READ = 'vehicle.read';
    public const VEHICLE_CREATE = 'vehicle.create';
    public const VEHICLE_UPDATE = 'vehicle.update';
    public const VEHICLE_DELETE = 'vehicle.delete';
    public const VEHICLE_EXPORT = 'vehicle.export';

    /** @param mixed $permission */
    public static function isKnown($permission): bool
    {
        return is_string($permission) && in_array($permission, [
            self::SAFEOP_LOGIN,
            self::DRIVER_SEARCH,
            self::DRIVER_READ,
            self::DRIVER_EXPORT,
            self::DRIVER_SENSITIVE_READ,
            self::VEHICLE_READ,
            self::VEHICLE_CREATE,
            self::VEHICLE_UPDATE,
            self::VEHICLE_DELETE,
            self::VEHICLE_EXPORT,
        ], true);
    }
}
