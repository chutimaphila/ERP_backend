-- Employee check-in: share a round with other users so several machines can scan it (docs/checkin-api.md).
-- Additive only; not auto-run. Run inside kpattgroup_checkin (in phpMyAdmin: select the database first)
-- BEFORE deploying the backend that reads ck_session_shares: that backend fails without this table.
-- The existing grant (SELECT, INSERT, UPDATE, DELETE ON kpattgroup_checkin.*) already covers it.

CREATE TABLE IF NOT EXISTS ck_session_shares (
  session_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_user.users.ID; may scan and tick this round',
  user_name VARCHAR(300) NOT NULL COMMENT 'users.fullname when shared',
  shared_by_user_id INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (session_id, user_id),
  KEY ix_ck_session_shares_user (user_id),
  CONSTRAINT fk_ck_session_shares_session FOREIGN KEY (session_id) REFERENCES ck_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
