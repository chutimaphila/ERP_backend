-- Employee resignation history: deletion time and reason for archived employees and drivers.
-- Used by DriverWriteRepository::archiveEmployee (POST /api/driver/resign, /api/employee/resign).
-- The archive must keep every employee_mt column plus exactly these two; resign returns 409 until this runs.
-- Run once on kpattgroup_admin with an account allowed to ALTER (not the write API account). Not run by the app.
-- Rollback: ALTER TABLE kpattgroup_admin.employee_mt_resign DROP COLUMN REASON, DROP COLUMN DDATE;

ALTER TABLE kpattgroup_admin.employee_mt_resign
    ADD COLUMN DDATE DATETIME NULL COMMENT 'Deletion time (Asia/Bangkok)',
    ADD COLUMN REASON VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL COMMENT 'Resignation reason, max 100 characters';
