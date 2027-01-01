-- Trip totals Operation sent to Account (objects/TripSubmissionStore.php, docs/trip-compare-api.md).
-- Run once, before the code. Not run by the app. Until then the comparison works, without sending.
-- ACCOUNT_DB_USERNAME already holds SELECT, INSERT, UPDATE, DELETE on kpattgroup_account.*: no new grant.
-- Rollback: DROP TABLE kpattgroup_account.trip_submissions; this loses every total that was sent.

CREATE TABLE IF NOT EXISTS kpattgroup_account.trip_submissions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  company VARCHAR(100) NOT NULL COMMENT 'factory short name in KPN DRIVER, upper case',
  day DATE NOT NULL COMMENT 'the day the rounds count on (count_by)',
  count_by ENUM('shift', 'date') NOT NULL COMMENT 'one way per factory and billing cycle',
  cycle_start DATE NOT NULL,
  cycle_end DATE NOT NULL,
  planned INT UNSIGNED NOT NULL COMMENT 'rounds in the plan',
  ran INT UNSIGNED NOT NULL COMMENT 'rounds that ran',
  sent INT UNSIGNED NOT NULL COMMENT 'the total for the invoice; same as ran until Account can edit it',
  detail MEDIUMTEXT NOT NULL COMMENT 'JSON { rounds, vehicles } as they were when sent',
  submitted_by_user_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_user.users.ID',
  submitted_by_name VARCHAR(300) NOT NULL,
  submitted_at DATETIME NOT NULL COMMENT 'Bangkok time',
  PRIMARY KEY (id),
  UNIQUE KEY ux_trip_submissions_day (company, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
