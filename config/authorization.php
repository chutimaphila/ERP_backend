<?php

declare(strict_types=1);

// Exact system role names confirmed in kpattgroup_user.user_role.
$rolePermissions = [
    'Account' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_BANK_READ, Permission::VEHICLE_READ, Permission::VEHICLE_DOCUMENT_READ, Permission::VEHICLE_EXPORT, Permission::FUEL_READ, Permission::FUEL_WRITE, Permission::PAYMENT_REQUEST_USE],
    'Operation' => [Permission::TRIP_READ, Permission::TRIP_UNLOCK, Permission::TRIP_CONFIRM, Permission::TRIP_CUT, Permission::CONDUCT_READ, Permission::CONDUCT_WRITE, Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_INSPECTION_READ, Permission::VEHICLE_INSPECTION_ACKNOWLEDGE, Permission::PAYMENT_REQUEST_USE],
    'Marketing' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::PAYMENT_REQUEST_USE],
    'Maintenance' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_INSPECTION_READ, Permission::VEHICLE_INSPECTION_WRITE, Permission::PAYMENT_REQUEST_USE],
    'Admin' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_SENSITIVE_READ, Permission::DRIVER_BANK_READ, Permission::VEHICLE_READ, Permission::VEHICLE_DOCUMENT_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_CREATE, Permission::VEHICLE_UPDATE, Permission::VEHICLE_DELETE, Permission::DRIVER_CREATE, Permission::DRIVER_UPDATE, Permission::DRIVER_DELETE, Permission::VEHICLE_INSPECTION_READ, Permission::VEHICLE_INSPECTION_REGISTRATION_RECEIVE, Permission::EMPLOYEE_READ, Permission::EMPLOYEE_CREATE, Permission::EMPLOYEE_UPDATE, Permission::EMPLOYEE_DELETE, Permission::CHECKIN_USE, Permission::ARCHIVE_READ, Permission::ARCHIVE_RESTORE, Permission::FUEL_READ, Permission::FUEL_WRITE, Permission::PAYMENT_REQUEST_USE],
    'AdminHR' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_SENSITIVE_READ, Permission::DRIVER_BANK_READ, Permission::VEHICLE_READ, Permission::VEHICLE_DOCUMENT_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_CREATE, Permission::VEHICLE_UPDATE, Permission::VEHICLE_DELETE, Permission::DRIVER_CREATE, Permission::DRIVER_UPDATE, Permission::DRIVER_DELETE, Permission::VEHICLE_INSPECTION_READ, Permission::VEHICLE_INSPECTION_REGISTRATION_RECEIVE, Permission::EMPLOYEE_READ, Permission::EMPLOYEE_CREATE, Permission::EMPLOYEE_UPDATE, Permission::EMPLOYEE_DELETE, Permission::CHECKIN_USE, Permission::ARCHIVE_READ, Permission::ARCHIVE_RESTORE, Permission::ARCHIVE_REASON_READ, Permission::FUEL_READ, Permission::FUEL_WRITE, Permission::PAYMENT_REQUEST_USE],
    'Managing Director' => [Permission::TRIP_READ, Permission::TRIP_UNLOCK, Permission::TRIP_CONFIRM, Permission::TRIP_CUT, Permission::CONDUCT_READ, Permission::CONDUCT_WRITE, Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::OP_ACCESS_MANAGE, Permission::VEHICLE_INSPECTION_READ, Permission::EMPLOYEE_READ, Permission::FUEL_READ, Permission::FUEL_WRITE, Permission::PAYMENT_REQUEST_USE, Permission::PAYMENT_DASHBOARD_USE],
    'Safety' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::VEHICLE_READ, Permission::VEHICLE_EXPORT, Permission::PAYMENT_REQUEST_USE],
    'AdminIT' => [Permission::TRIP_READ, Permission::TRIP_UNLOCK, Permission::TRIP_CONFIRM, Permission::TRIP_CUT, Permission::CONDUCT_READ, Permission::CONDUCT_WRITE, Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_SENSITIVE_READ, Permission::DRIVER_BANK_READ, Permission::VEHICLE_READ, Permission::VEHICLE_DOCUMENT_READ, Permission::VEHICLE_EXPORT, Permission::VEHICLE_CREATE, Permission::VEHICLE_UPDATE, Permission::VEHICLE_DELETE, Permission::DRIVER_CREATE, Permission::DRIVER_UPDATE, Permission::DRIVER_DELETE, Permission::OP_ACCESS_MANAGE, Permission::VEHICLE_INSPECTION_READ, Permission::VEHICLE_INSPECTION_WRITE, Permission::VEHICLE_INSPECTION_REGISTRATION_RECEIVE, Permission::VEHICLE_INSPECTION_REGISTRATION_APPROVE, Permission::EMPLOYEE_READ, Permission::EMPLOYEE_CREATE, Permission::EMPLOYEE_UPDATE, Permission::EMPLOYEE_DELETE, Permission::CHECKIN_USE, Permission::ARCHIVE_READ, Permission::ARCHIVE_RESTORE, Permission::ARCHIVE_REASON_READ, Permission::FUEL_READ, Permission::FUEL_WRITE, Permission::PAYMENT_REQUEST_USE],
];

// AdminIT tests the executive dashboard on the local site only (user decision 2026-12-27).
// A missing APP_ENV means production, as in config/auth.php.
if (($_ENV['APP_ENV'] ?? 'production') === 'local') {
    $rolePermissions['AdminIT'][] = Permission::PAYMENT_DASHBOARD_USE;
}

return $rolePermissions;
