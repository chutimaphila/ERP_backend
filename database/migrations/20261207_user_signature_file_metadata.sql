-- Additive Phase 4C migration. Verify columns/indexes before applying; this script is not auto-run.
ALTER TABLE kpattgroup_user.user_signatures
  ADD COLUMN signature_filename VARCHAR(100) NULL AFTER signature_image,
  ADD COLUMN file_size INT UNSIGNED NULL AFTER signature_filename,
  ADD UNIQUE KEY uq_signature_filename (signature_filename);
