<?php

declare(strict_types=1);

/** SAFE-OP permission identifiers recognized by backend authorization. */
final class Permission
{
    public const SAFEOP_LOGIN = 'safeop.login';
    public const DRIVER_SEARCH = 'driver.search';
    public const DRIVER_READ = 'driver.read';
    public const DRIVER_EXPORT = 'driver.export';

    public static function isKnown(mixed $permission): bool
    {
        return is_string($permission) && in_array($permission, [
            self::SAFEOP_LOGIN,
            self::DRIVER_SEARCH,
            self::DRIVER_READ,
            self::DRIVER_EXPORT,
        ], true);
    }
}
