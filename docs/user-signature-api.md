# ERP Shared User Signature API

Signature data is private to the verified Microsoft account. Ownership uses the verified `m365_oid`; email is stored as account reference only and is refreshed on every successful PUT. The API does not use `users.ID` or `driver.read` for ownership or authorization.

The payment report (`GET /api/payment-request/report`, docs/payment-request-api.md) also returns the caller's own stored signature, never someone else's (user decision 2026-12-29). It reads the BLOB only; in file-only storage mode it would leave the signature blank.

## Endpoints

All responses use JSON and `Cache-Control: no-store`. GET returns the image as a data URI inside JSON.

### `GET /api/user/signature`

Requires an authenticated session. Production requires the existing standalone ERP session, identity refresh and configured eligibility policy. Local requires the verified Microsoft profile session, Local profile feature enabled, and loopback request. Development bypass is not accepted.

Saved signature:

```json
{
  "status": "success",
  "message": "Signature request completed.",
  "data": {
    "has_signature": true,
    "signature_name": "Example Name",
    "signature_image": "data:image/png;base64,iVBORw0KGgo...",
    "mime_type": "image/png",
    "updated_at": "2026-12-06 10:30:00"
  }
}
```

Without a saved signature, the API returns HTTP 200, `has_signature: false`, `signature_image: null`, `mime_type: null`, and defaults `signature_name` to the authenticated account's `users.fullname` (empty string only if that field is null).

### `PUT /api/user/signature`

Requires JSON, same-origin `Origin`, authenticated session, and `X-CSRF-Token` matching the token returned by the existing account profile/authentication response. Identity fields are never accepted from the body.

```http
PUT /api/user/signature
Content-Type: application/json
Origin: https://<configured-frontend-origin>
X-CSRF-Token: <csrfToken from authenticated profile>
Cookie: <authenticated session cookie>
```

```json
{
  "signature_name": "Example Name",
  "signature_image": "data:image/png;base64,<base64 image bytes>"
}
```

Success returns HTTP 200 with `data.saved: true`. Atomic `INSERT ... ON DUPLICATE KEY UPDATE` uses unique `m365_oid`; it updates email/name/image/MIME and `UDATE`, preserving `CDATE`.

### `DELETE /api/user/signature`

Requires same-origin `Origin`, authenticated session, and valid `X-CSRF-Token`. It deletes only `WHERE m365_oid = :oid`; repeated deletion is idempotent and returns HTTP 200 with `data.deleted: true`.

## Validation and errors

- Name: trimmed, non-empty UTF-8, at most 300 characters, no control characters.
- Image: PNG/JPEG data URI only; strict Base64; maximum decoded size 1 MiB; actual MIME checked by Fileinfo and image inspection; GD decode must succeed; maximum 8,000,000 pixels.
- Request body limit: 1,450,000 bytes. SVG, executable content, corrupted images and MIME mismatches are rejected.
- Email, tenant and OID come only from verified server-side sessions. The configured Microsoft tenant is checked per request. `m365_oid` is the sole owner key; a changed verified email updates the row for that OID.
- No role or `driver.read` permission is required. Authentication, Production eligibility, and CSRF remain enforced.

| HTTP | Error codes |
|---|---|
| 400 | `INVALID_REQUEST` |
| 401 | `AUTHENTICATION_REQUIRED` |
| 403 | `CSRF_REJECTED` |
| 405 | `METHOD_NOT_ALLOWED` |
| 413 | `REQUEST_TOO_LARGE`, `IMAGE_TOO_LARGE` |
| 415 | `UNSUPPORTED_MEDIA_TYPE`, `UNSUPPORTED_IMAGE_TYPE` |
| 422 | `INVALID_SIGNATURE_NAME`, `INVALID_SIGNATURE_IMAGE` |
| 500 | `SIGNATURE_OPERATION_FAILED`, `SIGNATURE_SERVICE_UNAVAILABLE` |
| 503 | `SIGNATURE_SERVICE_UNAVAILABLE`, `VERIFIED_EMAIL_UNAVAILABLE` |

Errors do not reveal whether another account has a signature or expose database details.

## Database and manual migration

Storage remains in BLOB mode unless explicitly configured otherwise. Phase 4C.2 dual mode requires `SIGNATURE_STORAGE_MODE=dual`, `SIGNATURE_STORAGE_DUAL_WRITE_ENABLED=true`, a provisioned private `SIGNATURE_STORAGE_PATH` and the additive metadata schema. Keep the enable flag false until reconciliation/cleanup tools and deployment checks are approved. Dual mode still writes the BLOB for rollback; GET verifies file bytes against the BLOB; DELETE defers physical file deletion.

### CLI migration / verification / reconciliation (Phase 4C.3)

The CLI retains its disposable `safeop_signature_test_*` target by default. An application Local target is available only with `--application-database=ACK`; it is hard-coded to `kpattgroup_user` and requires `APP_ENV=local`, exact endpoint `127.0.0.1:3307`, and a connected `SELECT DATABASE()`/port identity check. Application writes require `--execute --maintenance-window=ACK`, a private SQL backup file plus its SHA-256, and a restored schema named `safeop_signature_test_restore_<10-32 lowercase hex>`. Before writing, the CLI compares row IDs, email/Object ID ownership, BLOB hashes, signature names/MIME and timestamps between the application table and restored backup schema. Dry-run is default. No application schema/data migration has yet been executed; both additive DDL migrations and verified private storage are prerequisites. See the [Local acceptance runbook](user-signature-local-acceptance-runbook.md) for the guarded command sequence and current storage ACL blocker.

The CLI is `php database/user-signature-storage.php <migrate|verify|reconcile>`. It is CLI-only, requires local `APP_ENV=local`, a loopback DB on port 3307, the metadata columns, and an already provisioned private storage directory. It does not run DDL or create directories. Dry-run is the default; `verify` is always read-only. Use `--batch-size=1..500` to bound each page. Mutating runs additionally require `--execute --maintenance-window=ACK` after manually stopping Signature writes; acknowledgement is not a lock and does not replace the maintenance window.

Examples (prepared, not executed):

```powershell
php database/user-signature-storage.php migrate --dry-run --batch-size=50
php database/user-signature-storage.php verify --batch-size=50
php database/user-signature-storage.php reconcile --dry-run --batch-size=50
php database/user-signature-storage.php migrate --execute --maintenance-window=ACK --batch-size=25
```

Exit codes: `0` clean/completed, `1` configuration/schema/operation failure, `2` integrity issues or records requiring reconciliation, `64` invalid arguments. Output is aggregate counts only. Migration preserves BLOB and business timestamps, updates only metadata when the source BLOB still matches, and leaves orphan candidates for a later cleanup phase. Reconciliation uses a validated BLOB as its source and writes a newly generated verified file. If the stored `mime_type` disagrees with the validated BLOB MIME, the CLI reports `mime_mismatch` and `blocked`, exits `2`, and does not attempt reconciliation; that source metadata requires manual review. Never execute against application data until disposable-database testing, backup and maintenance controls are approved.

The opt-in MariaDB acceptance/regression script is `tests/UserSignatureStorageMigrationAcceptance.php` (it intentionally does not end in `Test.php`, so the default unit-test collection does not run it). Run it only with a process-scoped local test configuration, for example `php -d auto_prepend_file=<isolated-local-config.php> tests/UserSignatureStorageMigrationAcceptance.php`. It hard-checks the disposable database, loopback endpoint, storage path and BLOB mode before writing. It inserts synthetic PNG/JPEG legacy rows and preserves them, generated files and quarantine artifacts for later testing. It covers batch-size-one migration accounting, idempotency, MIME mismatch blocking and mixed reconcile exit accounting.

Phase 4C.3-T2.5 was executed twice against the disposable schema on 2026-12-08. The first run processed `total=5`, migrated four legacy PNG/JPEG rows (`eligible=4`, `repaired=4`, exit `0`), and its idempotent rerun reported `eligible=0`, `repaired=0`, `valid=5`, exit `0`. The second run repeated successfully with `total=9`, `eligible=4`, `repaired=4`; its rerun reported `eligible=0`, `repaired=0`, `valid=9`. Both mixed reconciliation runs reported `missing=1`, `mime_mismatch=1`, `blocked=1`, `repaired=1`, exit `2`, and final verify passed after restoring the blocked fixture. The full default Backend suite passed 46/46; PHP lint passed for 133 PHP files; Composer platform requirements and `git diff --check` passed. The opt-in integration script remains excluded from the default suite.

Final table: `kpattgroup_user.user_signatures` with `ID`, `email`, unique `m365_oid`, `signature_name`, `signature_image MEDIUMBLOB`, `mime_type`, `CDATE`, `UDATE`. No `user_id`, `m365_tid`, or foreign key is used.

Required production table grants are `SELECT`, `INSERT`, `UPDATE`, `DELETE` on `kpattgroup_user.user_signatures` only. Existing authentication/eligibility code retains its current `users` read access. Do not grant global privileges. The Local inspection on 2026-12-08 confirmed the ownership schema (`m365_oid` unique) with one existing BLOB record; the file metadata columns are not present and no application schema/data migration has run. Older notes about a zero-row table describe an earlier state and are not current. Production grant verification and acceptance testing remain pending.

Read-only migration preflight:

```sql
SELECT COUNT(*) AS signature_count FROM kpattgroup_user.user_signatures;
SELECT COUNT(*) AS invalid_oid_count
FROM kpattgroup_user.user_signatures
WHERE m365_oid IS NULL OR TRIM(m365_oid) = ''
   OR m365_oid NOT REGEXP '^[A-Fa-f0-9]{8}-([A-Fa-f0-9]{4}-){3}[A-Fa-f0-9]{12}$';
SELECT COUNT(*) AS duplicate_oid_groups FROM (
  SELECT m365_oid FROM kpattgroup_user.user_signatures
  GROUP BY m365_oid HAVING COUNT(*) > 1
) AS duplicates;
```

An earlier Local schema state used the intermediate composite `(m365_tid, m365_oid)` key. The current Local table has unique `m365_oid` and one existing record. For other environments still using that intermediate schema, after backup and confirming zero invalid/duplicate OIDs, manually migrate in phpMyAdmin:

```sql
ALTER TABLE kpattgroup_user.user_signatures
  DROP INDEX uq_m365_identity,
  DROP COLUMN m365_tid,
  ADD UNIQUE KEY uq_m365_oid (m365_oid);
```

### Final isolated storage acceptance (2026-12-08)

Opt-in tests were run only against disposable local schemas and synthetic records; application databases, `.env`, Production and the actual dual-write setting were not changed. `tests/UserSignatureFinalAcceptance.php tx-06` interrupted the real migration CLI after the first row committed and after the second immutable file was written while its conditional metadata update was blocked on an InnoDB row lock. The first row remained valid, the second remained legacy, and its new file was retained as an orphan candidate. A safe rerun migrated the remaining row and final verify passed.

`tests/UserSignatureDualWriteAcceptance.php concurrency` used two independent PHP HTTP server processes and gated PHP client processes. Concurrent first PUT, replacement PUT, PUT/DELETE, and GET during replacement each returned HTTP 200; the final owner state had at most one row, matching BLOB/file hashes and size metadata, and existing immutable files remained unchanged. Final verify passed. This is local synthetic HTTP acceptance, not a production concurrency or load test.

`tests/UserSignatureFinalAcceptance.php backup-restore` copied the disposable schema's table definitions and synthetic records to a private temporary backup, copied its associated storage, then restored to a newly named disposable schema. All 23 records at backup time, metadata, timestamps, BLOB/file hashes and CLI verify matched. The backup, restored schema and restored storage are intentionally retained as test artifacts.

TX-01B remains **BLOCKED** on Windows: the test router can cause a pre-writer storage-configuration failure, but `UserSignatureFileStorage::write()` directly calls native `fopen`, `fwrite`, readback and `link` without an injectable filesystem adapter. The prior OS-level attempts did not safely produce a deterministic failure inside those writer operations. No production-accessible fault hook was added; TX-01A does not count as TX-01B coverage.

This SQL is documentation only; the Backend never executes DDL. If the table differs, do not apply this statement without adapting it.

### Phase 4C.4 storage finalization status (2026-12-08)

The current Local application schema and migration approval gate are documented in [`user-signature-local-acceptance-runbook.md`](user-signature-local-acceptance-runbook.md). A protected table-only backup was restored to a separate disposable schema and verified; application schema/data migration remains unexecuted. The runbook distinguishes the application DB from disposable acceptance schemas.

The application still defaults to `SIGNATURE_STORAGE_MODE=blob`. Both `SIGNATURE_STORAGE_DUAL_WRITE_ENABLED` and `SIGNATURE_STORAGE_FILE_ONLY_ENABLED` must remain `false` outside isolated acceptance. File-only mode is available only after the additive migration in `database/migrations/20261208_user_signature_file_only_storage.sql`; the migration preserves all BLOB bytes and adds the explicit per-row `signature_storage_mode` marker. Existing complete BLOB-plus-file rows are marked `dual`; BLOB-only rows default to `blob`. Do not remove the BLOB column or clear existing BLOB values.

The file-only marker is authoritative: a `file_only` row is accepted only when its BLOB is SQL `NULL` and its allowlisted filename, MIME, size and image bytes validate. `blob` and `dual` rows require a valid BLOB; dual rows additionally require a matching verified file. A missing or invalid BLOB is never inferred to be file-only. File-only GET retains the existing response envelope and serves validated private file bytes. File writes remain immutable; DELETE removes only the database owner row and leaves physical files for later cleanup.

#### Local cutover sequence (not a production approval)

1. Back up `kpattgroup_user.user_signatures` and the private storage directory together; verify the backup can be restored to an isolated target.
2. Stop and drain all Signature API writers and migration processes. Record the pre-cutover row count and run read-only schema/record preflight.
3. Apply the additive SQL migration manually during the approved maintenance window. It is not executed by the application or CLI.
4. Provision a private, non-public storage directory with restrictive owner/group permissions; verify PHP-FPM read/write access, hard-link support and backup coverage in the target runtime.
5. Run CLI `verify`, then resolve every blocked/integrity issue. Reconcile only from valid BLOBs and run `verify` again.
6. In an isolated Local acceptance process only, set `SIGNATURE_STORAGE_MODE=file_only` and `SIGNATURE_STORAGE_FILE_ONLY_ENABLED=true`; run synthetic CRUD, ownership, CSRF, error and rollback acceptance. Keep actual application configuration unchanged until explicit cutover approval.
7. For any real cutover, stop and drain writers again, enable file-only mode through the approved private runtime configuration, smoke-test one synthetic/approved account, monitor generic failures and retain the backup and old immutable files. Do not enable the mode solely because Local tests passed.

#### Rollback from file-only mode

Legacy code cannot read a `file_only` row because its BLOB is intentionally `NULL`. Before switching application code/configuration back to BLOB mode, stop and drain writers and run `restore-blobs` in execute mode against the intended database and storage. This operation validates each file, conditionally reconstructs the BLOB from that verified file, sets the row marker to `dual`, and preserves `CDATE`/`UDATE`; invalid or missing files are blocked and left unchanged. Then run `verify` and confirm `file_only=0`, no blocked records and matching file/BLOB integrity before switching to `SIGNATURE_STORAGE_MODE=blob`. Retain the additive schema and all files during rollback; do not drop metadata columns or delete files. The migration/restore CLI is currently guarded to local loopback MariaDB on port 3307, so Production migration and rollback require a separately reviewed, approved, production-safe procedure and have not been tested.

Example recovery commands for a reviewed local maintenance run:

```powershell
php database/user-signature-storage.php restore-blobs --dry-run --batch-size=50
php database/user-signature-storage.php restore-blobs --execute --maintenance-window=ACK --batch-size=25
php database/user-signature-storage.php verify --batch-size=50
```

#### Orphan cleanup

`database/user-signature-cleanup.php` is a CLI-only cleanup utility guarded to `APP_ENV=local`, loopback MariaDB port 3307 and a schema named `safeop_signature_test_*`. It recognizes only direct regular files matching the generated 32-hex `.png`/`.jpg` names, requires a single filesystem link, preserves referenced files and ignores recent files (minimum age 24 hours), unknown entries, directories, symlinks and hard links. It rechecks the unique database reference under a transaction immediately before unlinking and fails closed on database errors. Dry-run is the default. Execution requires both `--maintenance-window=ACK` and `--writers-stopped-and-drained=ACK`; those acknowledgements are operator assertions, not automatic locks. All Signature requests, migrations and other writers must actually be stopped and drained. The utility is intentionally not authorized for Production; Production orphan cleanup is not ready or tested.

Local acceptance on 2026-12-08 passed against disposable schemas and synthetic images only. `tests/UserSignatureFinalAcceptance.php diagnostics` verified distinct missing, corrupted-image, size-mismatch, MIME-mismatch and hash-mismatch counts; each recoverable case was repaired from the valid BLOB, and final `verify` exited 0. `tests/UserSignatureFinalAcceptance.php cleanup` passed dry-run immutability, acknowledgement enforcement (exit 64), database-failure fail-closed behavior, referenced/recent/unknown/unsafe/hardlink preservation, deletion of one old orphan, and idempotent rerun. Hard-link protection passed; symlink creation was unavailable on this Windows workstation and remains NOT TESTED. `tests/UserSignatureDualWriteAcceptance.php file-only` passed actual local HTTP/MariaDB CRUD, explicit marker fail-closed behavior, immutable-file retention, verified BLOB restoration and final verify. The existing dual-write HTTP CRUD and two-process concurrency acceptance were rerun and passed. The migration batch/idempotency/mixed-reconciliation acceptance passed with four synthetic legacy records and one blocked mixed-result record. The final default Backend suite passed 46/46, PHP lint passed for 137 project PHP files, Composer platform requirements passed on PHP 8.4.27, and `git diff --check` passed; none of these results authorize Production migration or mode activation.

The reconciliation CLI reports diagnostic counters for defects encountered during the run. A successful `reconcile --execute` exits 0 when all recoverable defects were repaired and no rows remain blocked; a mixed result with blocked rows exits 2. Always run a separate `verify` after reconciliation before considering the storage state valid.

#### Deployment security prerequisites and remaining limits

- Keep private file storage outside `public_html`, deny directory listing and direct HTTP access, and set restrictive filesystem ownership/permissions for the PHP-FPM service account. Local Windows acceptance does not verify Linux permissions, Apache/Nginx behavior, PHP-FPM path access or hard-link support.
- Keep the API and cleanup tools unavailable through public routing. The test HTTP router is under `tests/fixtures/`, accepts only CLI-server loopback with its explicit test-only gate, and is not added to the production route allowlist.
- Database grants, storage backup/restore, disk capacity, monitoring, production migration, production cleanup, PHP-FPM runtime and production rollback have not been verified. TX-01B (deterministic failure inside native Windows filesystem writing) remains BLOCKED; do not represent the earlier storage-configuration failure as writer-failure coverage.

## Local Postman guide

1. Sign in through the existing verified Microsoft Local profile flow. Do not use a development bypass.
2. Call `GET {{baseUrl}}/api/account/profile` with the Local session cookie; save `csrfToken` as a Postman variable.
3. Set `baseUrl` to the Local Frontend/API origin and preserve the authenticated session cookie.
4. Call `GET {{baseUrl}}/api/user/signature`; expect 200 and either the saved data URI or `has_signature: false`.
5. Call PUT with the JSON example, configured `Origin`, `Content-Type: application/json`, `X-CSRF-Token: {{csrfToken}}`, and session cookie.
6. Repeat GET to verify; call DELETE with Origin, CSRF header and cookie; GET should then return `has_signature: false`.
7. Verify missing/invalid CSRF returns 403, unauthenticated requests return 401, invalid images return documented errors, and no identity values are sent in JSON.

Use synthetic test signatures only. Never paste cookies, CSRF values, base64 images, or real signatures into logs or tickets. Production activation is outside this implementation.
