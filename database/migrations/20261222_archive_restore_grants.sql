-- Restore from the resigned-employee and deleted-vehicle archives (POST /api/archive/employee-restore,
-- /api/archive/vehicle-restore; objects/ArchiveRepository.php). Restore copies the archived row back and
-- deletes it from the archive, so the write API account (ERP_WRITE_DB_USERNAME / VEHICLE_WRITE_DB_USERNAME,
-- the same account) needs DELETE on both archive tables. It already has SELECT, INSERT, UPDATE, DELETE on
-- employee_mt and vehicles_data and SELECT, INSERT on the archives (docs/adminhr-driver-crud.md).
-- Run once on kpattgroup_admin with an account allowed to GRANT. Not run by the app.
-- The write account is kpattgroup_vehicle on Production and local (user decision 2026-12-22).
-- Local 127.0.0.1:3307: already granted 2026-12-22.
-- Production: not needed. The hosting panel shows kpattgroup_vehicle with full access to kpattgroup_admin (2026-12-22).
-- Replace <write_account> and <host> with the real account (do not commit them). Until this runs,
-- restore answers 503 "Restore is not enabled on the database yet." (MySQL error 1142).
-- Rollback: REVOKE DELETE ON kpattgroup_admin.employee_mt_resign FROM '<write_account>'@'<host>';
--           REVOKE DELETE ON kpattgroup_admin.vehicles_data_bk FROM '<write_account>'@'<host>';

GRANT DELETE ON kpattgroup_admin.employee_mt_resign TO '<write_account>'@'<host>';
GRANT DELETE ON kpattgroup_admin.vehicles_data_bk TO '<write_account>'@'<host>';
