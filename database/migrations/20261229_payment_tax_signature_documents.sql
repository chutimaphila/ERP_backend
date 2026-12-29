-- Payment requests: bank branch code, withholding tax, the requester's signature. Payees: branch code and documents.
-- Only adds columns and tables, so the code before this release keeps working. Run it before uploading the new code.
-- Back up kpattgroup_account first. Run once, with an account that may ALTER and CREATE.
USE kpattgroup_account;

ALTER TABLE pr_requests
  ADD COLUMN branch_code VARCHAR(10) NULL COMMENT 'bank branch, digits only; optional' AFTER account_number,
  ADD COLUMN wht_rate TINYINT UNSIGNED NULL COMMENT 'withholding tax percent chosen when paying; NULL = nothing withheld' AFTER paid_amount,
  ADD COLUMN wht_amount DECIMAL(14,2) NULL COMMENT 'total - paid_amount; NULL = nothing withheld' AFTER wht_rate;

ALTER TABLE vehicle_bank_accounts
  ADD COLUMN branch_code VARCHAR(10) NULL COMMENT 'bank branch, digits only; optional' AFTER account_number;

-- One row per submission; the newest one counts, the older ones are evidence of the rounds before.
CREATE TABLE IF NOT EXISTS pr_signatures (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  request_id INT UNSIGNED NOT NULL,
  signed_by_user_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_user.users.ID',
  mime_type VARCHAR(50) NOT NULL,
  image MEDIUMBLOB NOT NULL,
  signed_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_pr_signatures_request (request_id),
  CONSTRAINT fk_pr_signatures_request FOREIGN KEY (request_id) REFERENCES pr_requests (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ID card copies and bank book pages. The bytes live in PAYMENT_REQUEST_FILE_PATH, like pr_files.
-- Rows are never changed or deleted: the newest of a kind counts, the older ones are evidence.
CREATE TABLE IF NOT EXISTS payee_documents (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  vehicle_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_admin.vehicles_data.ID',
  kind ENUM('id_card', 'bank_book') NOT NULL,
  owner_name VARCHAR(100) NULL COMMENT 'vehicles_data.OWNER_NAME when this was uploaded',
  original_name VARCHAR(255) NOT NULL,
  stored_name VARCHAR(40) NOT NULL COMMENT 'Base64 of the name on disk',
  mime_type VARCHAR(50) NOT NULL,
  size INT UNSIGNED NOT NULL,
  uploaded_by_user_id INT UNSIGNED NOT NULL,
  uploaded_by_name VARCHAR(300) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_payee_documents_vehicle (vehicle_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
