-- Employee check-in: driver type filter (KPN / SUB) per round (docs/checkin-api.md). Additive only; not auto-run.
-- Run inside kpattgroup_checkin (in phpMyAdmin: select the database first) BEFORE deploying the backend
-- that writes driver_types. Code deployed before this migration keeps working; code after it needs it.
-- customer_codes also accepts "-" from now on (drivers without a regular factory); no schema change for that.

ALTER TABLE ck_sessions
  ADD COLUMN driver_types VARCHAR(20) NULL
    COMMENT 'driver EMPLOYEE_TYPE filter, comma separated (KPN,SUB); NULL = every type'
    AFTER customer_codes;
