-- Renames the Account department's database (kpattgroup_payment -> kpattgroup_account, user decision 2026-12-28) and adds
-- the review step, the pay-by date, the duties of each Account user and the payees of vehicles.
-- Run once, after 20261227_payment_request_schema.sql and 20261227_payment_budget_schema.sql. Not run by the app.
-- MariaDB cannot rename a database, so the tables are moved; foreign keys follow them. Back up kpattgroup_payment first.
-- The old code stops working the moment the tables move: deploy the matching backend right after.
--
-- The application writes here through its own account (ACCOUNT_DB_USERNAME in .env), which needs only:
--   GRANT SELECT, INSERT, UPDATE, DELETE ON kpattgroup_account.* TO '<ACCOUNT_DB_USERNAME>'@'<host>';
-- Then drop the empty kpattgroup_payment and the grants of DB_USERNAME on it.
-- Rollback: RENAME the six pr_ tables back; the added columns do not disturb the old code, but no row may still be
-- in status 'reviewed' and pr_logs may not hold 'review' or 'assign' before the ENUMs are reverted.

CREATE DATABASE IF NOT EXISTS kpattgroup_account CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

RENAME TABLE
  kpattgroup_payment.pr_counters TO kpattgroup_account.pr_counters,
  kpattgroup_payment.pr_requests TO kpattgroup_account.pr_requests,
  kpattgroup_payment.pr_items TO kpattgroup_account.pr_items,
  kpattgroup_payment.pr_files TO kpattgroup_account.pr_files,
  kpattgroup_payment.pr_logs TO kpattgroup_account.pr_logs,
  kpattgroup_payment.pr_budgets TO kpattgroup_account.pr_budgets;

USE kpattgroup_account;

ALTER TABLE pr_requests
  MODIFY status ENUM('draft', 'submitted', 'returned', 'reviewed', 'approved', 'processing', 'done') NOT NULL DEFAULT 'draft',
  ADD COLUMN due_date DATE NULL COMMENT 'pay by; set by the owner only. NULL = sent before this column existed' AFTER account_number,
  ADD COLUMN reviewer_user_id INT UNSIGNED NULL AFTER total,
  ADD COLUMN reviewer_name VARCHAR(300) NULL AFTER reviewer_user_id;

ALTER TABLE pr_logs
  MODIFY action ENUM('submit', 'resubmit', 'review', 'return', 'approve', 'assign', 'start', 'complete', 'edit') NOT NULL;

-- What each Account user does, set by the Managing Director (จัดการสิทธิ์พนักงาน > Account).
CREATE TABLE IF NOT EXISTS account_duties (
  user_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_user.users.ID',
  duty ENUM('review', 'pay', 'spending') NOT NULL COMMENT 'review requests, prepare payments, see total spending',
  granted_by_user_id INT UNSIGNED NOT NULL,
  granted_by_name VARCHAR(300) NOT NULL,
  granted_at DATETIME NOT NULL,
  PRIMARY KEY (user_id, duty)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ข้อมูลผู้รับเงิน (เจ้าของรถ): the bank account that receives the money of one vehicle. A vehicle without one has no row.
CREATE TABLE IF NOT EXISTS vehicle_bank_accounts (
  vehicle_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_admin.vehicles_data.ID',
  bank_name VARCHAR(100) NOT NULL,
  account_name VARCHAR(255) NOT NULL,
  account_number VARCHAR(20) NOT NULL COMMENT 'digits only',
  owner_name VARCHAR(100) NULL COMMENT 'vehicles_data.OWNER_NAME when this was saved; a difference = check the account again',
  updated_by_user_id INT UNSIGNED NOT NULL,
  updated_by_name VARCHAR(300) NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (vehicle_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kept after the account is deleted.
CREATE TABLE IF NOT EXISTS vehicle_bank_account_logs (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  vehicle_id INT UNSIGNED NOT NULL,
  action ENUM('create', 'update', 'delete') NOT NULL,
  changes MEDIUMTEXT NOT NULL COMMENT 'JSON [{ field, before, after }]',
  actor_user_id INT UNSIGNED NOT NULL,
  actor_name VARCHAR(300) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_vehicle_bank_account_logs_vehicle (vehicle_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
