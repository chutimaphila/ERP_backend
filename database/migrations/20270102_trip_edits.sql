-- Account corrects sent trip totals with the Managing Director's code (objects/TripEditStore.php, docs/trip-compare-api.md).
-- Run once, before the code: without these tables Account's comparison answers 503. Not run by the app.
-- ACCOUNT_DB_USERNAME already holds SELECT, INSERT, UPDATE, DELETE on kpattgroup_account.*: no new grant.
-- Rollback: DROP TABLE kpattgroup_account.trip_submission_edits, kpattgroup_account.trip_edit_codes; the totals are then as Operation sent them.

CREATE TABLE IF NOT EXISTS kpattgroup_account.trip_edit_codes (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'the newest row is the only code that works',
  code CHAR(3) NOT NULL COMMENT 'readable: the Managing Director can always look it up (user decision 2027-01-02)',
  created_by_user_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_user.users.ID',
  created_by_name VARCHAR(300) NOT NULL,
  created_at DATETIME NOT NULL COMMENT 'Bangkok time',
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kpattgroup_account.trip_submission_edits (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'the newest row of a cell is its number now; rows are never changed',
  company VARCHAR(100) NOT NULL COMMENT 'as in trip_submissions',
  day DATE NOT NULL,
  route VARCHAR(255) COLLATE utf8mb4_bin NULL COMMENT 'NULL = rounds without a route',
  bus VARCHAR(100) COLLATE utf8mb4_bin NULL COMMENT 'bus number on the page; NULL = rounds without a readable vehicle',
  planned_before INT UNSIGNED NOT NULL,
  ran_before INT UNSIGNED NOT NULL,
  planned INT UNSIGNED NOT NULL,
  ran INT UNSIGNED NOT NULL,
  reason VARCHAR(300) NOT NULL,
  code_id INT UNSIGNED NOT NULL COMMENT 'trip_edit_codes.id',
  edited_by_user_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_user.users.ID',
  edited_by_name VARCHAR(300) NOT NULL,
  edited_at DATETIME NOT NULL COMMENT 'Bangkok time',
  PRIMARY KEY (id),
  KEY ix_trip_submission_edits_day (company, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
