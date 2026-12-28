-- The "ผู้ใช้งาน" tab of จัดการสิทธิ์พนักงาน (objects/UserAccountStore.php, docs/account-access-api.md).
-- Run once, before the code, with an account allowed to CREATE and GRANT. Not run by the app.
-- Rollback: DROP TABLE kpattgroup_user.user_account_log; and REVOKE the grants below. Restore deleted accounts first: their copies are in it.

CREATE TABLE IF NOT EXISTS kpattgroup_user.user_account_log (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL COMMENT 'users.ID',
  action ENUM('update', 'delete', 'restore') NOT NULL,
  role_before VARCHAR(200) NULL,
  posit_before VARCHAR(20) NULL,
  role_after VARCHAR(200) NULL,
  posit_after VARCHAR(20) NULL,
  snapshot MEDIUMTEXT NULL COMMENT 'delete only: the full users row (JSON, with the password hash), cleared on restore',
  actor_user_id INT UNSIGNED NOT NULL,
  actor_name VARCHAR(300) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY ix_user_account_log_user (user_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The write account (OP_ACCESS_WRITE_DB_USERNAME, else ERP_WRITE_DB_USERNAME = kpattgroup_vehicle). These two lines are for the local
-- database. On Production the host differs: give the account SELECT, INSERT, UPDATE, DELETE on kpattgroup_user in the hosting panel instead.
GRANT SELECT, INSERT, DELETE, UPDATE (role, posit, UDATE) ON kpattgroup_user.users TO 'kpattgroup_vehicle'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON kpattgroup_user.user_account_log TO 'kpattgroup_vehicle'@'127.0.0.1';
