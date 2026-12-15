-- Additive Phase 4C.4 migration. Apply manually only after backup and schema preflight.
-- Keeps every existing BLOB value and adds explicit per-record storage provenance.
ALTER TABLE kpattgroup_user.user_signatures
  MODIFY COLUMN signature_image MEDIUMBLOB NULL,
  ADD COLUMN signature_storage_mode VARCHAR(16) NOT NULL DEFAULT 'blob' AFTER mime_type;

-- Existing file-backed rows were written in dual mode; rows without file metadata remain BLOB mode.
UPDATE kpattgroup_user.user_signatures
SET signature_storage_mode = 'dual'
WHERE signature_image IS NOT NULL
  AND signature_filename IS NOT NULL
  AND file_size IS NOT NULL;
