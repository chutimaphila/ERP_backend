-- The accountant may type another withholding percent, such as 1.5 (user decision 2026-12-29).
-- Keeps every stored rate. Run once, after 20261229_payment_tax_signature_documents.sql and before uploading the new code:
-- without it 1.5 would be stored as 2.
USE kpattgroup_account;

ALTER TABLE pr_requests
  MODIFY COLUMN wht_rate DECIMAL(4,2) UNSIGNED NULL COMMENT 'withholding tax percent chosen when paying; NULL = nothing withheld';
