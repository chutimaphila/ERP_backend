-- New vehicle registration: mileage and the factory the vehicle will run for (2026-12-24).
-- Additive only; not auto-run. Run on kpattgroup_vehicles BEFORE deploying the backend that writes these columns.
-- Existing rows keep NULL; the API requires both on every new save.

USE kpattgroup_vehicles;

ALTER TABLE vi_registrations
  ADD COLUMN mileage INT UNSIGNED NULL COMMENT 'odometer at inspection (km)' AFTER form_type,
  ADD COLUMN customer_code VARCHAR(50) NULL COMMENT 'kpattgroup_mk.customer_data.CODE, no FK (other database)' AFTER mileage,
  ADD COLUMN customer_name VARCHAR(300) NULL COMMENT 'short · full name snapshot at save time' AFTER customer_code;
