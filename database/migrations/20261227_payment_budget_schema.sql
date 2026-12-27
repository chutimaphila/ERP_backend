-- Payment budgets for the Managing Director's dashboard (docs/payment-dashboard-api.md). Additive only; not auto-run.
-- Run after 20261227_payment_request_schema.sql; the grant on kpattgroup_payment already covers this table.

USE kpattgroup_payment;

-- One row per budget that is set; a budget that is not set has no row.
CREATE TABLE IF NOT EXISTS pr_budgets (
  budget_year SMALLINT UNSIGNED NOT NULL COMMENT 'Gregorian year',
  department VARCHAR(50) NOT NULL COMMENT 'dashboard department: users.role, or HR&GA / IT (PaymentDashboardStore)',
  budget_month TINYINT UNSIGNED NOT NULL COMMENT '0 = the whole year, 1-12 = that month',
  amount DECIMAL(14,2) NOT NULL,
  updated_by_user_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_user.users.ID',
  updated_by_name VARCHAR(300) NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (budget_year, department, budget_month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
