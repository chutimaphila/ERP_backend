<?php

declare(strict_types=1);

// Exact system role names confirmed in kpattgroup_user.user_role.
return [
    'Account' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT],
    'Operation' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT],
    'Marketing' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT],
    'Maintenance' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT],
    'Admin' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_SENSITIVE_READ, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_CREATE, Permission::VEHICLE_UPDATE, Permission::VEHICLE_DELETE],
    'AdminHR' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_SENSITIVE_READ, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT],
    'Managing Director' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT],
    'Safety' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT],
    'AdminIT' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT],
];
