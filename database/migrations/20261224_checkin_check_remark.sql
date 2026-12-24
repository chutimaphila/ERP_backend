-- Employee check-in: optional remark on a manual tick, e.g. "ลืมบัตร" (docs/checkin-api.md, POST /api/checkin/mark).
-- Additive only; not auto-run. Run inside kpattgroup_checkin (in phpMyAdmin: select the database first)
-- BEFORE deploying the backend that writes check_remark: ticking fails without this column.
-- The existing grant (SELECT, INSERT, UPDATE, DELETE ON kpattgroup_checkin.*) already covers it.

ALTER TABLE ck_participants
  ADD COLUMN check_remark VARCHAR(255) NULL COMMENT 'manual tick only; cleared on undo' AFTER checked_by_name;
