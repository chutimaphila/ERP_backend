-- Whose signature it is: the Account reviewer and the Managing Director sign too (user decision 2026-12-29).
-- Only adds a column; rows from before it are the requester's. Run once, after 20261229_signature_name.sql and before uploading the new code.
USE kpattgroup_account;

ALTER TABLE pr_signatures
  ADD COLUMN part ENUM('owner', 'reviewer', 'approver') NOT NULL DEFAULT 'owner' COMMENT 'signed as' AFTER request_id;
