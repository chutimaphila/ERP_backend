-- Let BDATE (birth date) and REGISTOR (start date) be blank (NULL) for employees and drivers.
-- Both columns are DATE NOT NULL today, so saving a blank fails until this runs.
-- Run once on kpattgroup_admin with an account allowed to ALTER (not the write API account). Not run by the app.
-- Run BEFORE deploying the backend release that accepts blank dates. The legacy ERP shares these tables:
-- check that it copes with NULL dates first. Both tables are changed so that resigning a person with a
-- blank date can still be archived (INSERT ... SELECT into employee_mt_resign).
-- Rollback (only while no row has a NULL date):
--   ALTER TABLE kpattgroup_admin.employee_mt MODIFY BDATE DATE NOT NULL, MODIFY REGISTOR DATE NOT NULL;
--   ALTER TABLE kpattgroup_admin.employee_mt_resign MODIFY BDATE DATE NOT NULL, MODIFY REGISTOR DATE NOT NULL;

ALTER TABLE kpattgroup_admin.employee_mt
    MODIFY BDATE DATE NULL DEFAULT NULL,
    MODIFY REGISTOR DATE NULL DEFAULT NULL;

ALTER TABLE kpattgroup_admin.employee_mt_resign
    MODIFY BDATE DATE NULL DEFAULT NULL,
    MODIFY REGISTOR DATE NULL DEFAULT NULL;
