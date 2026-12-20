<?php

declare(strict_types=1);

// Exact system role names confirmed in kpattgroup_user.user_role.
return [
    'Account' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_BANK_READ, Permission::VEHICLE_READ, Permission::VEHICLE_DOCUMENT_READ, Permission::VEHICLE_EXPORT, Permission::CHECKIN_USE],
    'Operation' => [Permission::TRIP_READ, Permission::TRIP_UNLOCK, Permission::TRIP_CONFIRM, Permission::TRIP_CUT, Permission::CONDUCT_READ, Permission::CONDUCT_WRITE, Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::CHECKIN_USE],
    'Marketing' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::CHECKIN_USE],
    'Maintenance' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::CHECKIN_USE],
    'Admin' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_SENSITIVE_READ, Permission::DRIVER_BANK_READ, Permission::VEHICLE_READ, Permission::VEHICLE_DOCUMENT_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_CREATE, Permission::VEHICLE_UPDATE, Permission::VEHICLE_DELETE, Permission::DRIVER_CREATE, Permission::DRIVER_UPDATE, Permission::EMPLOYEE_READ, Permission::EMPLOYEE_CREATE, Permission::EMPLOYEE_UPDATE, Permission::CHECKIN_USE],
    'AdminHR' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_SENSITIVE_READ, Permission::DRIVER_BANK_READ, Permission::VEHICLE_READ, Permission::VEHICLE_DOCUMENT_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_CREATE, Permission::VEHICLE_UPDATE, Permission::VEHICLE_DELETE, Permission::DRIVER_CREATE, Permission::DRIVER_UPDATE, Permission::DRIVER_DELETE, Permission::EMPLOYEE_READ, Permission::EMPLOYEE_CREATE, Permission::EMPLOYEE_UPDATE, Permission::EMPLOYEE_DELETE, Permission::CHECKIN_USE],
    'Managing Director' => [Permission::TRIP_READ, Permission::TRIP_UNLOCK, Permission::TRIP_CONFIRM, Permission::TRIP_CUT, Permission::CONDUCT_READ, Permission::CONDUCT_WRITE, Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::OP_ACCESS_MANAGE, Permission::EMPLOYEE_READ, Permission::CHECKIN_USE],
    'Safety' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::CHECKIN_USE],
    'AdminIT' => [Permission::TRIP_READ, Permission::TRIP_UNLOCK, Permission::TRIP_CONFIRM, Permission::TRIP_CUT, Permission::CONDUCT_READ, Permission::CONDUCT_WRITE, Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_SENSITIVE_READ, Permission::DRIVER_BANK_READ, Permission::VEHICLE_READ, Permission::VEHICLE_DOCUMENT_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_CREATE, Permission::VEHICLE_UPDATE, Permission::VEHICLE_DELETE, Permission::DRIVER_CREATE, Permission::DRIVER_UPDATE, Permission::DRIVER_DELETE, Permission::OP_ACCESS_MANAGE, Permission::EMPLOYEE_READ, Permission::EMPLOYEE_CREATE, Permission::EMPLOYEE_UPDATE, Permission::EMPLOYEE_DELETE, Permission::CHECKIN_USE],
];
