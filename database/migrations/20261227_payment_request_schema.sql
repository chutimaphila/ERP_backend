-- Payment request module / ใบเบิกเงิน (docs/payment-request-api.md). Additive only; not auto-run.
-- Creates its own database kpattgroup_payment. Users stay read-only in kpattgroup_user.users and are
-- referenced by ID without foreign keys.
--
-- Production: the application's DB_USERNAME account needs, on this database only:
--   GRANT SELECT, INSERT, UPDATE, DELETE ON kpattgroup_payment.* TO '<DB_USERNAME>'@'<host>';
-- (replace the placeholders). Also set PAYMENT_REQUEST_FILE_PATH to a folder outside public_html.

CREATE DATABASE IF NOT EXISTS kpattgroup_payment CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE kpattgroup_payment;

-- Running number per Buddhist year: EXP-2569-0001
CREATE TABLE IF NOT EXISTS pr_counters (
  year_be SMALLINT UNSIGNED NOT NULL,
  last_no INT UNSIGNED NOT NULL,
  PRIMARY KEY (year_be)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pr_requests (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  request_no VARCHAR(20) NOT NULL,
  status ENUM('draft', 'submitted', 'returned', 'approved', 'processing', 'done') NOT NULL DEFAULT 'draft',
  title VARCHAR(255) NULL COMMENT 'blank only while draft',
  owner_user_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_user.users.ID',
  owner_name VARCHAR(300) NOT NULL,
  owner_position VARCHAR(100) NULL COMMENT 'users.posit at creation',
  department VARCHAR(50) NOT NULL COMMENT 'users.role at creation; the role is the department',
  expense_type ENUM('vehicle', 'allowance', 'salary', 'bonus', 'internal', 'other') NULL,
  expense_type_other VARCHAR(255) NULL,
  pay_method ENUM('cash', 'transfer') NOT NULL DEFAULT 'transfer',
  bank_name VARCHAR(100) NULL,
  account_name VARCHAR(255) NULL,
  account_number VARCHAR(20) NULL COMMENT 'digits only',
  total DECIMAL(14,2) NOT NULL DEFAULT 0,
  approver_user_id INT UNSIGNED NULL,
  approver_name VARCHAR(300) NULL,
  accountant_user_id INT UNSIGNED NULL COMMENT 'chosen by the approver; the only Account user who may edit',
  accountant_name VARCHAR(300) NULL,
  paid_amount DECIMAL(14,2) NULL COMMENT 'transferred or paid; the accountant enters it to complete the request',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  submitted_at DATETIME NULL COMMENT 'first submission; NULL = only its owner sees it',
  PRIMARY KEY (id),
  UNIQUE KEY uq_pr_requests_no (request_no),
  KEY ix_pr_requests_owner (owner_user_id),
  KEY ix_pr_requests_department (department),
  KEY ix_pr_requests_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pr_items (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  request_id INT UNSIGNED NOT NULL,
  line_no SMALLINT UNSIGNED NOT NULL,
  description VARCHAR(255) NULL,
  quantity DECIMAL(10,2) NOT NULL,
  unit_price DECIMAL(12,2) NOT NULL,
  amount DECIMAL(14,2) NOT NULL,
  remark VARCHAR(255) NULL,
  PRIMARY KEY (id),
  KEY ix_pr_items_request (request_id),
  CONSTRAINT fk_pr_items_request FOREIGN KEY (request_id) REFERENCES pr_requests (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The bytes live in PAYMENT_REQUEST_FILE_PATH, named <unix time of upload>_payment.<ext>.
CREATE TABLE IF NOT EXISTS pr_files (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  request_id INT UNSIGNED NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  stored_name VARCHAR(40) NOT NULL COMMENT 'Base64 of the name on disk, like the driver documents',
  mime_type VARCHAR(50) NOT NULL,
  size INT UNSIGNED NOT NULL,
  uploaded_by_user_id INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  removed_at DATETIME NULL COMMENT 'removed after the first submission: hidden, kept as evidence',
  PRIMARY KEY (id),
  KEY ix_pr_files_request (request_id),
  CONSTRAINT fk_pr_files_request FOREIGN KEY (request_id) REFERENCES pr_requests (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every status button, plus every change made by the accountant (action edit, changes = JSON).
CREATE TABLE IF NOT EXISTS pr_logs (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  request_id INT UNSIGNED NOT NULL,
  action ENUM('submit', 'resubmit', 'return', 'approve', 'start', 'complete', 'edit') NOT NULL,
  note VARCHAR(1000) NULL,
  changes MEDIUMTEXT NULL COMMENT 'JSON [{ field, before, after }]',
  actor_user_id INT UNSIGNED NOT NULL,
  actor_name VARCHAR(300) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_pr_logs_request (request_id),
  CONSTRAINT fk_pr_logs_request FOREIGN KEY (request_id) REFERENCES pr_requests (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
