-- Payment requests: the department head's approval (step 2) and the PV number (step 5).
-- Only adds columns, ENUM values and a table, so the code before this release keeps working. Run it before uploading the new code.
-- Back up kpattgroup_account first. Run once, with an account that may ALTER.
USE kpattgroup_account;

ALTER TABLE pr_requests
  MODIFY status ENUM('draft', 'submitted', 'returned', 'reviewed', 'approved', 'processing', 'done', 'waiting_head') NOT NULL DEFAULT 'draft',
  ADD COLUMN head_user_id INT UNSIGNED NULL COMMENT 'decided as department head this round, may still see it' AFTER total,
  ADD COLUMN head_name VARCHAR(300) NULL COMMENT 'set when the head approved; NULL = not yet, or the step was skipped' AFTER head_user_id,
  ADD COLUMN pv_no VARCHAR(50) NULL COMMENT 'payment voucher; the accountant enters it to complete the request' AFTER paid_amount;

ALTER TABLE pr_logs
  MODIFY action ENUM('submit', 'resubmit', 'review', 'return', 'approve', 'assign', 'start', 'complete', 'edit', 'head_approve', 'head_return') NOT NULL;

-- Who stands in for a department's head, and which Managing Director is in charge. The newest row of a department counts;
-- the older ones are the history. The head itself follows from users.posit (objects/PaymentApprovers.php).
CREATE TABLE IF NOT EXISTS pr_approvers (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  department VARCHAR(50) NOT NULL COMMENT 'role, or HR&GA for Admin and AdminHR, IT for AdminIT',
  stand_in_user_id INT UNSIGNED NULL COMMENT 'kpattgroup_user.users.ID; may approve besides the head',
  stand_in_name VARCHAR(300) NULL,
  director_user_id INT UNSIGNED NULL COMMENT 'NULL = any Managing Director',
  director_name VARCHAR(300) NULL,
  set_by_user_id INT UNSIGNED NOT NULL,
  set_by_name VARCHAR(300) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_pr_approvers_department (department, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
