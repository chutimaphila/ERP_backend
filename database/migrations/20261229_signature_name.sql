-- The name typed under the requester's signature (user decision 2026-12-29).
-- Only adds a column. Run once, after 20261229_payment_tax_signature_documents.sql and before uploading the new code.
USE kpattgroup_account;

ALTER TABLE pr_signatures
  ADD COLUMN signer_name VARCHAR(300) NULL COMMENT 'name typed under the signature; NULL = signed before this column' AFTER signed_by_user_id;
