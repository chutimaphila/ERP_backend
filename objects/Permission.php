<?php

declare(strict_types=1);

/** ERP permission identifiers recognized by backend authorization. */
final class Permission
{
    public const SAFEOP_LOGIN = 'safeop.login';
    public const DRIVER_SEARCH = 'driver.search';
    public const TRIP_READ = 'trip.read';
    public const TRIP_UNLOCK = 'trip.unlock';
    public const TRIP_CONFIRM = 'trip.confirm';
    public const TRIP_CUT = 'trip.cut';
    public const CONDUCT_READ = 'conduct.read';
    public const CONDUCT_WRITE = 'conduct.write';
    // "เช็คความพร้อมคนขับ" (KPN DRIVER's readiness board): Operation its own factories, AdminIT all of them (user decision 2026-12-30)
    public const DRIVER_READINESS_READ = 'driver_readiness.read';
    // "สถานะจัดรถ": Operation only its own factories, except its head (trip/arrange_status.php)
    public const ARRANGE_STATUS_READ = 'arrange_status.read';
    // "ตารางเทียบจำนวนเที่ยว": Operation only its own factories, except its head (trip/compare_common.php)
    public const TRIP_COMPARE_READ = 'trip_compare.read';
    // sends the totals of a day to Account, which locks them
    public const TRIP_COMPARE_SUBMIT = 'trip_compare.submit';
    // corrects sent totals with the director's 3-digit code; makes that code (user decision 2027-01-02)
    public const TRIP_COMPARE_EDIT = 'trip_compare.edit';
    public const TRIP_EDIT_CODE = 'trip_compare.edit_code';
    // "จัดการน้ำมัน"
    public const FUEL_READ = 'fuel.read';
    public const FUEL_WRITE = 'fuel.write';
    public const DRIVER_READ = 'driver.read';
    public const DRIVER_CREATE = 'driver.create';
    public const DRIVER_UPDATE = 'driver.update';
    public const DRIVER_DELETE = 'driver.delete';
    public const DRIVER_EXPORT = 'driver.export';
    public const DRIVER_SENSITIVE_READ = 'driver.sensitive.read';
    public const DRIVER_BANK_READ = 'driver.bank.read';
    // Company employee registry (non-driver positions); file and field rules reuse the driver.* permissions.
    public const EMPLOYEE_READ = 'employee.read';
    public const EMPLOYEE_CREATE = 'employee.create';
    public const EMPLOYEE_UPDATE = 'employee.update';
    public const EMPLOYEE_DELETE = 'employee.delete';
    public const VEHICLE_READ = 'vehicle.read';
    public const VEHICLE_DOCUMENT_READ = 'vehicle.document.read';
    public const VEHICLE_CREATE = 'vehicle.create';
    public const VEHICLE_UPDATE = 'vehicle.update';
    public const VEHICLE_DELETE = 'vehicle.delete';
    public const VEHICLE_EXPORT = 'vehicle.export';
    // จัดการสิทธิ์พนักงาน: factories of Operation users and duties of Account users
    public const OP_ACCESS_MANAGE = 'op_access.manage';
    public const VEHICLE_INSPECTION_READ = 'vehicle_inspection.read';
    public const VEHICLE_INSPECTION_WRITE = 'vehicle_inspection.write';
    public const VEHICLE_INSPECTION_ACKNOWLEDGE = 'vehicle_inspection.acknowledge';
    public const VEHICLE_INSPECTION_REGISTRATION_RECEIVE = 'vehicle_inspection.registration_receive';
    // Supervisor-level Maintenance (RoleAuthorizationPolicy::permissionsFor) and AdminIT confirm a new subcontract vehicle
    public const VEHICLE_INSPECTION_REGISTRATION_APPROVE = 'vehicle_inspection.registration_approve';
    public const CHECKIN_USE = 'checkin.use';
    // Resigned employees and deleted vehicles: list and restore; reasons are narrower (owner rule 2026-12-19).
    public const ARCHIVE_READ = 'archive.read';
    public const ARCHIVE_RESTORE = 'archive.restore';
    public const ARCHIVE_REASON_READ = 'archive.reason.read';
    // ใบเบิกเงิน: every office role; PaymentRequestStore decides per request (owner, department, approver, accountant).
    public const PAYMENT_REQUEST_USE = 'payment_request.use';
    // Spending dashboard (an Account user gets it through the spending duty, AccountDutyStore) and its budgets.
    public const PAYMENT_DASHBOARD_USE = 'payment_dashboard.use';
    public const PAYMENT_BUDGET_WRITE = 'payment_budget.write';
    // ข้อมูลผู้รับเงิน (เจ้าของรถ): bank accounts of vehicle owners; never allows changing the vehicle itself.
    public const PAYEE_READ = 'payee.read';
    public const PAYEE_WRITE = 'payee.write';
    // ID card copies and bank book pages: Account and AdminIT, not Managing Director (user decision 2026-12-29)
    public const PAYEE_DOCUMENT_READ = 'payee.document.read';
    public const PAYEE_DOCUMENT_WRITE = 'payee.document.write';

    /** @param mixed $permission */
    public static function isKnown($permission): bool
    {
        return is_string($permission) && in_array($permission, [
            self::TRIP_READ,
            self::TRIP_UNLOCK,
            self::TRIP_CONFIRM,
            self::TRIP_CUT,
            self::CONDUCT_READ,
            self::CONDUCT_WRITE,
            self::DRIVER_READINESS_READ,
            self::ARRANGE_STATUS_READ,
            self::TRIP_COMPARE_READ,
            self::TRIP_COMPARE_SUBMIT,
            self::TRIP_COMPARE_EDIT,
            self::TRIP_EDIT_CODE,
            self::FUEL_READ,
            self::FUEL_WRITE,
            self::SAFEOP_LOGIN,
            self::DRIVER_SEARCH,
            self::DRIVER_READ,
            self::DRIVER_CREATE,
            self::DRIVER_UPDATE,
            self::DRIVER_DELETE,
            self::DRIVER_EXPORT,
            self::DRIVER_SENSITIVE_READ,
            self::DRIVER_BANK_READ,
            self::EMPLOYEE_READ,
            self::EMPLOYEE_CREATE,
            self::EMPLOYEE_UPDATE,
            self::EMPLOYEE_DELETE,
            self::VEHICLE_READ,
            self::VEHICLE_DOCUMENT_READ,
            self::VEHICLE_CREATE,
            self::VEHICLE_UPDATE,
            self::VEHICLE_DELETE,
            self::VEHICLE_EXPORT,
            self::OP_ACCESS_MANAGE,
            self::VEHICLE_INSPECTION_READ,
            self::VEHICLE_INSPECTION_WRITE,
            self::VEHICLE_INSPECTION_ACKNOWLEDGE,
            self::VEHICLE_INSPECTION_REGISTRATION_RECEIVE,
            self::VEHICLE_INSPECTION_REGISTRATION_APPROVE,
            self::CHECKIN_USE,
            self::ARCHIVE_READ,
            self::ARCHIVE_RESTORE,
            self::ARCHIVE_REASON_READ,
            self::PAYMENT_REQUEST_USE,
            self::PAYMENT_DASHBOARD_USE,
            self::PAYMENT_BUDGET_WRITE,
            self::PAYEE_READ,
            self::PAYEE_WRITE,
            self::PAYEE_DOCUMENT_READ,
            self::PAYEE_DOCUMENT_WRITE,
        ], true);
    }
}
