<?php

declare(strict_types=1);

// Exact system role names confirmed in kpattgroup_user.user_role.
return [
    'Account' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_BANK_READ, Permission::VEHICLE_READ, Permission::VEHICLE_DOCUMENT_READ, Permission::VEHICLE_EXPORT],
    'Operation' => [Permission::TRIP_READ, Permission::TRIP_UNLOCK, Permission::TRIP_CONFIRM, Permission::TRIP_CUT, Permission::CONDUCT_READ, Permission::CONDUCT_WRITE, Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_INSPECTION_READ, Permission::VEHICLE_INSPECTION_ACKNOWLEDGE],
    'Marketing' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT],
    'Maintenance' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_INSPECTION_READ, Permission::VEHICLE_INSPECTION_WRITE],
    'Admin' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_SENSITIVE_READ, Permission::DRIVER_BANK_READ, Permission::VEHICLE_READ, Permission::VEHICLE_DOCUMENT_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_CREATE, Permission::VEHICLE_UPDATE, Permission::VEHICLE_DELETE, Permission::DRIVER_CREATE, Permission::DRIVER_UPDATE, Permission::EMPLOYEE_READ],
    'AdminHR' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_SENSITIVE_READ, Permission::DRIVER_BANK_READ, Permission::VEHICLE_READ, Permission::VEHICLE_DOCUMENT_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_CREATE, Permission::VEHICLE_UPDATE, Permission::VEHICLE_DELETE, Permission::DRIVER_CREATE, Permission::DRIVER_UPDATE, Permission::VEHICLE_INSPECTION_READ, Permission::VEHICLE_INSPECTION_REGISTRATION_RECEIVE, Permission::EMPLOYEE_READ],
    'Managing Director' => [Permission::TRIP_READ, Permission::TRIP_UNLOCK, Permission::TRIP_CONFIRM, Permission::TRIP_CUT, Permission::CONDUCT_READ, Permission::CONDUCT_WRITE, Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::OP_ACCESS_MANAGE, Permission::VEHICLE_INSPECTION_READ, Permission::EMPLOYEE_READ],
    'Safety' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT],
    'AdminIT' => [Permission::TRIP_READ, Permission::TRIP_UNLOCK, Permission::TRIP_CONFIRM, Permission::TRIP_CUT, Permission::CONDUCT_READ, Permission::CONDUCT_WRITE, Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_SENSITIVE_READ, Permission::DRIVER_BANK_READ, Permission::VEHICLE_READ, Permission::VEHICLE_DOCUMENT_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_CREATE, Permission::VEHICLE_UPDATE, Permission::VEHICLE_DELETE, Permission::DRIVER_CREATE, Permission::DRIVER_UPDATE, Permission::OP_ACCESS_MANAGE, Permission::VEHICLE_INSPECTION_READ, Permission::VEHICLE_INSPECTION_WRITE, Permission::VEHICLE_INSPECTION_REGISTRATION_RECEIVE, Permission::EMPLOYEE_READ],
];
