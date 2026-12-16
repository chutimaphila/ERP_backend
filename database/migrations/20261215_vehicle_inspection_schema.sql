-- Vehicle Inspection module tables (docs/vehicle-inspection-scope.md). Additive only; not auto-run.
-- Run on kpattgroup_vehicles only. ERP master tables are referenced by ID without foreign keys
-- because they live in other databases (kpattgroup_admin.vehicles_data, kpattgroup_mk.customer_data,
-- kpattgroup_user.users) and stay read-only for this module.

USE kpattgroup_vehicles;

CREATE TABLE IF NOT EXISTS vi_rounds (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  year SMALLINT UNSIGNED NOT NULL COMMENT 'Gregorian year',
  round_no TINYINT UNSIGNED NOT NULL COMMENT '1-4',
  month TINYINT UNSIGNED NOT NULL COMMENT '1-12',
  remarks TEXT NULL,
  status ENUM('open', 'closed') NOT NULL DEFAULT 'open',
  created_by_user_id INT UNSIGNED NOT NULL,
  created_by_name VARCHAR(300) NOT NULL,
  created_at DATETIME NOT NULL,
  closed_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vi_rounds_year_round (year, round_no),
  CONSTRAINT ck_vi_rounds_round_no CHECK (round_no BETWEEN 1 AND 4),
  CONSTRAINT ck_vi_rounds_month CHECK (month BETWEEN 1 AND 12)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A plan is the notice the inspection team sends (title + vehicle group) for one round; the round is found or
-- created from the plan's year/round number. Inspections stay tied to the round, not the plan.
CREATE TABLE IF NOT EXISTS vi_plans (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  round_id INT UNSIGNED NOT NULL,
  vehicle_group ENUM('subcontract', 'company') NOT NULL COMMENT 'label only: vehicles_data has no ownership column',
  title VARCHAR(255) NOT NULL,
  created_by_user_id INT UNSIGNED NOT NULL,
  created_by_name VARCHAR(300) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vi_plans_round_group (round_id, vehicle_group),
  CONSTRAINT fk_vi_plans_round FOREIGN KEY (round_id) REFERENCES vi_rounds (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vi_appointments (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  plan_id INT UNSIGNED NOT NULL,
  appointment_date DATE NOT NULL,
  location VARCHAR(255) NOT NULL,
  plan_changed TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'set when edited, acknowledgements are cleared and must be redone',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  updated_by_name VARCHAR(300) NULL,
  PRIMARY KEY (id),
  KEY ix_vi_appointments_plan (plan_id, appointment_date),
  CONSTRAINT fk_vi_appointments_plan FOREIGN KEY (plan_id) REFERENCES vi_plans (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per factory in an appointment; acknowledgement by any one responsible OP.
CREATE TABLE IF NOT EXISTS vi_appointment_factories (
  appointment_id INT UNSIGNED NOT NULL,
  customer_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_mk.customer_data.ID',
  acknowledged_by_user_id INT UNSIGNED NULL,
  acknowledged_by_name VARCHAR(300) NULL,
  acknowledged_at DATETIME NULL,
  PRIMARY KEY (appointment_id, customer_id),
  KEY ix_vi_appointment_factories_customer (customer_id),
  CONSTRAINT fk_vi_appointment_factories_appointment FOREIGN KEY (appointment_id) REFERENCES vi_appointments (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- First inspections have parent_id NULL. Correction entries point at the first inspection (not at the
-- previous correction), so deleting one correction leaves the others.
CREATE TABLE IF NOT EXISTS vi_inspections (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  round_id INT UNSIGNED NOT NULL,
  parent_id INT UNSIGNED NULL,
  vehicle_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_admin.vehicles_data.ID',
  registration_plate VARCHAR(50) NOT NULL COMMENT 'snapshot at inspection time',
  customer_code VARCHAR(5) NULL COMMENT 'vehicles_data.M_CUSTOMER snapshot',
  form_type VARCHAR(20) NOT NULL,
  mileage INT UNSIGNED NULL,
  inspection_date DATE NOT NULL,
  status ENUM('PASSED', 'PENDING_CORRECTION') NOT NULL COMMENT 'derived by the server on save',
  reinspection_date DATE NULL,
  remarks TEXT NULL,
  recorded_by_user_id INT UNSIGNED NOT NULL,
  recorded_by_name VARCHAR(300) NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  updated_by_name VARCHAR(300) NULL,
  -- Enforces one first inspection per vehicle per round; NULL for corrections, so they never collide.
  first_vehicle_id INT UNSIGNED AS (IF(parent_id IS NULL, vehicle_id, NULL)) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vi_inspections_round_first_vehicle (round_id, first_vehicle_id),
  KEY ix_vi_inspections_round_customer (round_id, customer_code),
  KEY ix_vi_inspections_parent (parent_id),
  CONSTRAINT fk_vi_inspections_round FOREIGN KEY (round_id) REFERENCES vi_rounds (id),
  -- No CASCADE: parent_id is a base column of first_vehicle_id, where cascading FKs are not allowed.
  -- The app deletes a first inspection's corrections before the inspection, in one transaction.
  CONSTRAINT fk_vi_inspections_parent FOREIGN KEY (parent_id) REFERENCES vi_inspections (id)
)ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vi_inspection_items (
  inspection_id INT UNSIGNED NOT NULL,
  item_no TINYINT UNSIGNED NOT NULL COMMENT '1-32',
  result ENUM('PASS', 'FAIL') NOT NULL,
  problem_type VARCHAR(100) NULL,
  description TEXT NULL,
  PRIMARY KEY (inspection_id, item_no),
  CONSTRAINT ck_vi_inspection_items_item_no CHECK (item_no BETWEEN 1 AND 32),
  CONSTRAINT fk_vi_inspection_items_inspection FOREIGN KEY (inspection_id) REFERENCES vi_inspections (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vi_inspection_additions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  inspection_id INT UNSIGNED NOT NULL,
  name VARCHAR(255) NOT NULL,
  description TEXT NOT NULL,
  PRIMARY KEY (id),
  KEY ix_vi_inspection_additions_inspection (inspection_id),
  CONSTRAINT fk_vi_inspection_additions_inspection FOREIGN KEY (inspection_id) REFERENCES vi_inspections (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Image files live outside the webroot (VEHICLE_INSPECTION_IMAGE_PATH); the app deletes files after commit.
CREATE TABLE IF NOT EXISTS vi_inspection_images (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  inspection_id INT UNSIGNED NOT NULL,
  item_no TINYINT UNSIGNED NULL,
  addition_id INT UNSIGNED NULL,
  filename CHAR(36) NOT NULL COMMENT 'server-generated random name, .jpg',
  file_size INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vi_inspection_images_filename (filename),
  KEY ix_vi_inspection_images_inspection (inspection_id),
  CONSTRAINT ck_vi_inspection_images_target CHECK ((item_no IS NULL) <> (addition_id IS NULL)),
  CONSTRAINT fk_vi_inspection_images_inspection FOREIGN KEY (inspection_id) REFERENCES vi_inspections (id) ON DELETE CASCADE,
  CONSTRAINT fk_vi_inspection_images_addition FOREIGN KEY (addition_id) REFERENCES vi_inspection_additions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- New subcontract vehicle registration: inspected before the company takes the vehicle on. Accepted ones go to
-- AdminHR, who enters the vehicle into vehicles_data by hand (ERP master data stays read-only here).
CREATE TABLE IF NOT EXISTS vi_registrations (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  registration_plate VARCHAR(50) NOT NULL,
  province VARCHAR(100) NULL,
  driver_name VARCHAR(300) NOT NULL,
  form_type VARCHAR(20) NOT NULL,
  inspection_date DATE NOT NULL,
  result ENUM('PASSED', 'PENDING_CORRECTION') NOT NULL COMMENT 'derived by the server from the 32 items',
  remarks TEXT NULL,
  decision ENUM('pending', 'accepted', 'rejected') NOT NULL DEFAULT 'pending',
  decided_by_name VARCHAR(300) NULL,
  decided_at DATETIME NULL,
  hr_received_by_name VARCHAR(300) NULL,
  hr_received_at DATETIME NULL,
  recorded_by_user_id INT UNSIGNED NOT NULL,
  recorded_by_name VARCHAR(300) NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  updated_by_name VARCHAR(300) NULL,
  PRIMARY KEY (id),
  KEY ix_vi_registrations_decision (decision, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vi_registration_items (
  registration_id INT UNSIGNED NOT NULL,
  item_no TINYINT UNSIGNED NOT NULL COMMENT '1-32',
  result ENUM('PASS', 'FAIL') NOT NULL,
  problem_type VARCHAR(100) NULL,
  description TEXT NULL,
  PRIMARY KEY (registration_id, item_no),
  CONSTRAINT ck_vi_registration_items_item_no CHECK (item_no BETWEEN 1 AND 32),
  CONSTRAINT fk_vi_registration_items_registration FOREIGN KEY (registration_id) REFERENCES vi_registrations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
