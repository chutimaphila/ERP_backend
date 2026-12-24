-- New vehicle registration: the driver's licence type (2026-12-24). Additive only; not auto-run.
-- Run on kpattgroup_vehicles BEFORE deploying the backend that writes this column.
-- Stored short forms: รถยนต์ส่วนบุคคล, รถยนต์ส่วนบุคคลตลอดชีพ, ท.1 - ท.5. Existing rows keep NULL;
-- the API requires it on every new save.

USE kpattgroup_vehicles;

ALTER TABLE vi_registrations
  ADD COLUMN driving_license_type VARCHAR(30) NULL COMMENT 'licence type short form' AFTER driver_name;
