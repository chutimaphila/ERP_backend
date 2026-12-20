-- Employee check-in module (docs/checkin-api.md). Additive only; not auto-run.
-- Creates its own database kpattgroup_checkin. Employee and factory master data stay read-only in
-- kpattgroup_admin.employee_mt and kpattgroup_mk.customer_data and are referenced by ID without foreign keys.
--
-- Production: the application's DB_USERNAME account needs, on this database only:
--   GRANT SELECT, INSERT, UPDATE, DELETE ON kpattgroup_checkin.* TO '<DB_USERNAME>'@'<host>';
-- (replace the placeholders; the account already has SELECT on kpattgroup_admin and kpattgroup_mk).

CREATE DATABASE IF NOT EXISTS kpattgroup_checkin CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE kpattgroup_checkin;

-- One check-in round, created by any signed-in user.
CREATE TABLE IF NOT EXISTS ck_sessions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  title VARCHAR(255) NOT NULL,
  session_date DATE NOT NULL,
  location VARCHAR(255) NULL,
  remarks TEXT NULL,
  audience ENUM('staff', 'driver', 'all') NOT NULL COMMENT 'who was copied into the list at creation',
  customer_codes VARCHAR(1000) NULL COMMENT 'driver factory filter, comma separated customer_data.CODE; NULL = every factory',
  status ENUM('open', 'closed') NOT NULL DEFAULT 'open',
  created_by_user_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_user.users.ID',
  created_by_name VARCHAR(300) NOT NULL,
  created_at DATETIME NOT NULL,
  closed_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY ix_ck_sessions_date (session_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The name list, copied from employee_mt when the round is created so later resignations or factory
-- moves do not change a past round. The RFID is never copied: scans are matched against employee_mt.
CREATE TABLE IF NOT EXISTS ck_participants (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id INT UNSIGNED NOT NULL,
  employee_id INT NOT NULL COMMENT 'kpattgroup_admin.employee_mt.ID',
  employee_code VARCHAR(20) NULL,
  full_name VARCHAR(300) NOT NULL,
  position VARCHAR(50) NULL,
  customer_code VARCHAR(5) NULL COMMENT 'employee_mt.M_CUSTOMER at creation',
  checked_in_at DATETIME NULL,
  check_method ENUM('rfid', 'manual') NULL,
  checked_by_user_id INT UNSIGNED NULL,
  checked_by_name VARCHAR(300) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ck_participants_session_employee (session_id, employee_id),
  KEY ix_ck_participants_employee (employee_id),
  CONSTRAINT fk_ck_participants_session FOREIGN KEY (session_id) REFERENCES ck_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
