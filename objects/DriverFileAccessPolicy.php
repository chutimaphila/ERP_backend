<?php

declare(strict_types=1);

require_once __DIR__ . '/Permission.php';

/** Maps fixed Backend file operations to their minimum permission. */
final class DriverFileAccessPolicy
{
    public static function requiredPermission(string $fileKind): string
    {
        if ($fileKind === 'profile') {
            return Permission::DRIVER_READ;
        }
        if (in_array($fileKind, ['healthcheck', 'criminalrecord', 'drivinglicense', 'idcard'], true)) {
            return Permission::DRIVER_SENSITIVE_READ;
        }

        throw new InvalidArgumentException('Unsupported driver file operation.');
    }
}
