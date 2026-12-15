# User Signature Local Acceptance Runbook

Status: owner-authorized execution was attempted on 2026-12-08. Read-only preflight passed for database identity but execution stopped before backup, DDL or data writes because the Codex CLI identity cannot access the provisioned private storage and its process-visible storage path is not the approved path. No application-table migration or application data write has been performed.

## Verified local state (2026-12-08)

- MariaDB `10.6.22-MariaDB-log`, loopback `127.0.0.1:3307`.
- PHP CLI `8.4.27`; `pdo_mysql`, `fileinfo`, GD and `link()` are available.
- `kpattgroup_user.user_signatures` currently has the ownership schema (`ID`, `email`, unique `m365_oid`, `signature_name`, `signature_image MEDIUMBLOB NOT NULL`, `mime_type`, `CDATE`, `UDATE`). The file metadata columns and `signature_storage_mode` are not present.
- Read-only record counts and aggregate BLOB size were reported only in the task results; no signature contents or owner identifiers were read or added to versioned documentation.
- User-confirmed storage provisioning and the PHP 8.4.27 filesystem probe passed under `AMPARE\pompu`; the directory was empty after probe cleanup. In the execution attempt, PHP CLI ran as `ampare\codexsandboxoffline`: effective mode was `blob`, dual-write and file-only flags were `false`, the process-visible configured path did not match the approved path, and the approved directory was not accessible to this identity. The actual `.env` value was not printed or modified. CLI migration must run from a PowerShell session under `AMPARE\pompu` with process-scoped storage variables set.
- User-confirmed PHP process identity: `AMPARE\pompu`, PHP 8.4.27 at `C:\laragon\bin\php\php-8.4.27-Win32-vs17-x64\php.exe`.
- Approved storage path: `C:/Users/pompu/AppData/Local/SAFE-OP/storage/user/signatures`. The owner confirmed provisioning and a successful filesystem probe under the PHP runtime identity. The Codex sandbox cannot independently inspect this profile path or use it; its effective configured path did not match, so it stopped before any write.
- The owner reports parent ACL inspection and storage provisioning passed. Earlier readable ancestors showed `CodexSandboxUsers` Read/Execute; provisioning disabled inheritance on the private SAFE-OP path. The Codex sandbox cannot independently recheck the profile ACL/canonical path, and cannot access that directory under its separate identity.
- A table-only backup was restored to `safeop_signature_test_restore_980e0d2441`. Both additive migrations were then applied to that restored disposable schema only. The backup snapshot still matches the live Local source for unchanged ownership/BLOB/MIME/timestamp columns; the disposable copy retains the BLOB, has all 11 expected columns, and remains `blob` mode. The Local application schema remains unmigrated.
- Execution-attempt preflight used PHP 8.4.27 CLI and the existing configuration loader without displaying credentials. It confirmed `APP_ENV=local`, `127.0.0.1:3307`, database `kpattgroup_user`, MariaDB `10.6.22`, `@@read_only=0`, and the pre-migration schema (no file metadata columns). Aggregate state was one record, one non-NULL BLOB, zero NULL BLOBs, 32,667 aggregate BLOB bytes. Mode was `blob`; both feature flags were false. No PHP built-in server or listener on ports 3000/8000 was found at that check. No DDL, application backup, or application data migration was run because this CLI identity could not access the approved storage path.

## Approval and safety gate

The owner approved Local application schema/data migration and conditional dual-write activation. Preserve all BLOB values and take a fresh verified database backup/restore first. Do not change actual `.env` or run any command below against Production.

The existing `database/user-signature-storage.php` CLI defaults to the `safeop_signature_test_*` database allowlist and local port 3307. The explicit `--application-database=ACK` path can target only `kpattgroup_user` after its backup and restored-schema checks. The owner approved the Local migration and conditional dual-write activation, but the current Codex process cannot execute it because it is not `AMPARE\pompu`, cannot access the approved storage path, and its process-visible storage path is not approved.

## Step 0 — Read-only preflight after approval

Run in phpMyAdmin against `kpattgroup_user` and save aggregate results in the change record. Do not select BLOB contents, email, or OID values.

```sql
SELECT VERSION() AS mariadb_version, @@port AS port, @@read_only AS read_only;

SHOW FULL COLUMNS FROM kpattgroup_user.user_signatures;

SELECT COUNT(*) AS records,
       SUM(signature_image IS NULL) AS blob_null,
       SUM(signature_image IS NOT NULL) AS blob_present,
       SUM(COALESCE(OCTET_LENGTH(signature_image), 0)) AS aggregate_blob_bytes
FROM kpattgroup_user.user_signatures;

SELECT INDEX_NAME, NON_UNIQUE,
       GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS indexed_columns
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = 'kpattgroup_user'
  AND TABLE_NAME = 'user_signatures'
GROUP BY INDEX_NAME, NON_UNIQUE
ORDER BY INDEX_NAME;
```

## Step 1 — Backup

The protected table backup and restore rehearsal were completed read-only against `kpattgroup_user`, restoring to disposable schema `safeop_signature_test_restore_980e0d2441`. The dump is outside Git and web roots under a temporary directory with inheritance disabled and ACL limited to the current process account, SYSTEM and Administrators. It contains private signature data; preserve its ACL and do not copy it into the repository. The table had one record; schema columns, row count, BLOB SHA-256, signature metadata and CDATE/UDATE matched after restore. The verified backup location and its hash remain in the local tool output, not this versioned document.

For a future fresh backup, create a private directory with a restrictive ACL before exporting. The password must be entered interactively; do not put it on the command line or in shell history.

```powershell
$backupFile = '<PRIVATE_BACKUP_DIR>\user_signatures-local-<UTC_TIMESTAMP>.sql'
mysqldump --host=127.0.0.1 --port=3307 --user=<LOCAL_DB_USER> -p `
  --single-transaction --skip-lock-tables --skip-add-locks --no-tablespaces `
  --default-character-set=utf8mb4 --result-file="$backupFile" `
  kpattgroup_user user_signatures
$backupHash = (Get-FileHash -Algorithm SHA256 -LiteralPath $backupFile).Hash.ToLowerInvariant()
```

Restore with `mysql --host=127.0.0.1 --port=3307 --user=<LOCAL_DB_USER> -p --database=<NEW_SAFEOP_SIGNATURE_TEST_RESTORE_SCHEMA> < $backupFile`. Create only a new `safeop_signature_test_restore_<10-32 lowercase hex>` schema. Never restore over `kpattgroup_user`. Verify schema, row count, per-row BLOB hashes and timestamps without displaying identifying data. Keep the dump and its restored schema until migration acceptance is complete.

## Step 2 — Provision private storage (completed; owner-confirmed)

The owner reports that an Administrator inspected parent ACLs and provisioned the approved path; a non-elevated PHP 8.4.27 filesystem probe under `AMPARE\pompu` passed, including exclusive create, write/flush/read, hard-link promotion, SHA-256 and cleanup (exit 0, directory empty afterwards). The provisioning block below is retained as an auditable procedure only. Do not rerun it against the existing path; its target-exists guard is expected to stop. The Codex sandbox uses another identity and cannot perform the later application migration.

```powershell
$phpIdentity = 'AMPARE\pompu'
$root = 'C:\Users\pompu\AppData\Local\SAFE-OP'
$directories = @(
  $root,
  "$root\storage",
  "$root\storage\user",
  "$root\storage\user\signatures"
)
$ancestors = @(
  'C:\', 'C:\Users', 'C:\Users\pompu',
  'C:\Users\pompu\AppData', 'C:\Users\pompu\AppData\Local'
)

foreach ($path in $ancestors) {
  $item = Get-Item -LiteralPath $path -Force -ErrorAction Stop
  if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) {
    throw "STOP: reparse point in storage ancestor: $path"
  }
  Write-Output "--- ACL: $path ---"
  icacls $path
}
if ($directories | Where-Object { Test-Path -LiteralPath $_ }) {
  throw 'STOP: a target directory already exists; inspect it before changing ACLs.'
}

foreach ($path in $directories) {
  New-Item -ItemType Directory -Path $path -ErrorAction Stop | Out-Null
  icacls $path /inheritance:r | Out-Null
  if ($LASTEXITCODE -ne 0) { throw "Could not protect ACL inheritance at $path" }
  if ($path -eq $directories[-1]) {
    $phpAce = "${phpIdentity}:(OI)(CI)M"
  } else {
    $phpAce = "${phpIdentity}:(RX)"
  }
  icacls $path /grant:r `
    'NT AUTHORITY\SYSTEM:(OI)(CI)F' `
    'BUILTIN\Administrators:(OI)(CI)F' `
    $phpAce | Out-Null
  if ($LASTEXITCODE -ne 0) { throw "Could not set restricted ACL at $path" }
  icacls $path /setowner 'BUILTIN\Administrators' | Out-Null
  if ($LASTEXITCODE -ne 0) { throw "Could not set administrator ownership at $path" }
}

$storage = $directories[-1]
$resolved = (Resolve-Path -LiteralPath $storage -ErrorAction Stop).Path.TrimEnd('\\')
$expected = [IO.Path]::GetFullPath($storage).TrimEnd('\\')
if ($resolved -ine $expected) { throw 'Canonical storage path mismatch.' }
foreach ($path in $directories) {
  if ((Get-Item -LiteralPath $path -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) {
    throw "STOP: provisioned path contains a reparse point: $path"
  }
  icacls $path
}
```

Run the filesystem probe in a normal PowerShell session as `AMPARE\pompu` (the same identity as the PHP server), only after stopping/draining any storage writers. This creates a synthetic PNG through `UserSignatureFileStorage::write()`, validates read/hash/inspect, confirms the class removed its temporary file, then deletes only its own generated file:

```powershell
$probe = Join-Path $env:TEMP ('safeop_storage_probe_' + [guid]::NewGuid().ToString('N') + '.php')
@'
<?php
require 'E:/ERP_backend/objects/UserSignatureFileStorage.php';
$root = 'C:/Users/pompu/AppData/Local/SAFE-OP/storage/user/signatures';
$expected = 'C:\\Users\\pompu\\AppData\\Local\\SAFE-OP\\storage\\user\\signatures';
if (realpath($root) !== $expected || is_link($root)) throw new RuntimeException('Canonical path/reparse check failed.');
$storage = new UserSignatureFileStorage($root);
$bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p8sAAAAASUVORK5CYII=', true);
if (!is_string($bytes)) throw new RuntimeException('Synthetic PNG fixture unavailable.');
$tempsBefore = glob($root . DIRECTORY_SEPARATOR . '.*.tmp') ?: [];
$name = $storage->write($bytes, 'image/png');
try {
    $inspection = $storage->inspect($name, strlen($bytes), 'image/png');
    if (($inspection['status'] ?? null) !== 'valid' || $storage->read($name, strlen($bytes), 'image/png') !== $bytes) throw new RuntimeException('Storage round-trip failed.');
    $tempsAfter = glob($root . DIRECTORY_SEPARATOR . '.*.tmp') ?: [];
    if ($tempsAfter !== $tempsBefore) throw new RuntimeException('Temporary-file cleanup failed; stop and inspect only probe-owned leftovers.');
    echo "canonical/read/write/exclusive-create/hard-link-promotion/temp-cleanup PASS\n";
} finally {
    $storage->delete($name);
}
`@' | Set-Content -LiteralPath $probe -Encoding ASCII
try { & 'C:\laragon\bin\php\php-8.4.27-Win32-vs17-x64\php.exe' $probe; if ($LASTEXITCODE -ne 0) { throw 'PHP storage probe failed.' } }
finally { Remove-Item -LiteralPath $probe -Force -ErrorAction SilentlyContinue }
```

The actual user is not expected to run this probe until the Administrator provisioning and ACL review pass. The probe does not touch the database, `.env`, or any non-probe signature file.

## Step 3 — Apply additive schema migrations in order (not yet executed)

The current application table lacks the metadata columns, so **both** migrations are required in this exact order. The compatibility test was performed only on the restored disposable schema. Apply to the application table manually in phpMyAdmin only after approval, backup verification, writer shutdown and a fresh preflight. Do not run the second migration before the first.

1. Apply [`20261207_user_signature_file_metadata.sql`](../database/migrations/20261207_user_signature_file_metadata.sql). It adds nullable `signature_filename`, nullable `file_size` and a unique filename index; it does not modify BLOB values. This migration was also exercised against the restored disposable copy and was compatible with its existing table and indexes.
2. Verify the new columns and index exist. Then apply [`20261208_user_signature_file_only_storage.sql`](../database/migrations/20261208_user_signature_file_only_storage.sql). It permits `signature_image` to be NULL and adds `signature_storage_mode`; its backfill labels rows with complete file metadata as `dual`. It does not clear BLOB data. This migration was exercised on the same disposable copy; it retained the BLOB and left the legacy row marked `blob`.
3. Re-run the read-only schema and aggregate queries. Confirm the original BLOB count and aggregate bytes are unchanged and existing records are marked `blob` until a file is created and verified.

The exact SQL in those version-controlled files is:

```sql
-- 20261207_user_signature_file_metadata.sql (apply first)
ALTER TABLE kpattgroup_user.user_signatures
  ADD COLUMN signature_filename VARCHAR(100) NULL AFTER signature_image,
  ADD COLUMN file_size INT UNSIGNED NULL AFTER signature_filename,
  ADD UNIQUE KEY uq_signature_filename (signature_filename);

-- 20261208_user_signature_file_only_storage.sql (apply only after 20261207 is verified)
ALTER TABLE kpattgroup_user.user_signatures
  MODIFY COLUMN signature_image MEDIUMBLOB NULL,
  ADD COLUMN signature_storage_mode VARCHAR(16) NOT NULL DEFAULT 'blob' AFTER mime_type;

UPDATE kpattgroup_user.user_signatures
SET signature_storage_mode = 'dual'
WHERE signature_image IS NOT NULL
  AND signature_filename IS NOT NULL
  AND file_size IS NOT NULL;
```

Neither migration may be automatically executed by the API. Do not drop the BLOB column, clear BLOB data, or reverse these additive migrations as part of rollback.

## Step 4 — Rehearse the existing CLI (disposable schema only)

The acceptance database and storage are synthetic and separate from the application database. These commands do not migrate `kpattgroup_user`:

```powershell
$env:APP_ENV = 'local'
$env:SIGNATURE_STORAGE_CLI_DATABASE = 'safeop_signature_test_18b7ab209d'
$env:SIGNATURE_STORAGE_PATH = 'C:\Users\pompu\AppData\Local\Temp\safeop-signature-storage-1e71bb5331bb438f856db9cf63c9e872'
$env:SIGNATURE_STORAGE_MODE = 'blob'
php -d variables_order=EGPCS database/user-signature-storage.php verify --batch-size=50
php -d variables_order=EGPCS database/user-signature-storage.php migrate --dry-run --batch-size=50
php -d variables_order=EGPCS database/user-signature-storage.php migrate --execute --maintenance-window=ACK --batch-size=25
php -d variables_order=EGPCS database/user-signature-storage.php verify --batch-size=50
```

Run the execute example only when intending to mutate that specifically named disposable schema. The CLI exits nonzero for integrity issues. It must not be pointed at an application schema by overriding environment values; its guard intentionally rejects that target.

## Application migration utility and guarded commands

`database/user-signature-storage.php` has an explicit `--application-database=ACK` target. It requires `APP_ENV=local`, exact configured endpoint `127.0.0.1:3307`, connects only to hard-coded `kpattgroup_user`, and verifies `SELECT DATABASE()` and port. Without this flag, the existing `safeop_signature_test_*` allowlist remains in force. Dry-run remains the default. Application writes additionally require maintenance acknowledgement, an absolute private SQL backup path, its SHA-256, and a separate restored schema matching the current application table by row ID, BLOB hash, signature metadata and timestamps. The app-target authorization tests pass. At the 2026-12-08 preflight, the current schema still lacked metadata columns. The owner confirmed that storage provisioning and the PHP runtime identity probe passed, but the Codex CLI identity cannot access that path; no application schema/data write was executed.

After the current process-identity/configuration blocker is resolved, continue only under the already approved Local scope and only after Step 2 and both schema migrations are complete:

1. Stop and drain signature writes and migration jobs; make a fresh table backup and restore it to a new disposable restore schema.
2. Set only process-scoped CLI configuration. Never edit `.env` for these commands.
3. Run application dry-run and verify commands. Inspect only aggregate counts and require the exact database identity.
4. Execute bounded migration with all acknowledgements and backup evidence below. Every source BLOB and business timestamp is preserved.
5. Run a separate verify and require zero blocked records, matching BLOB/file hashes, correct MIME/size and unchanged business timestamps.
6. Keep dual-write and file-only disabled until this verify succeeds and a separate activation approval is given.

```powershell
$env:APP_ENV = 'local'
$env:SIGNATURE_STORAGE_PATH = 'C:/Users/pompu/AppData/Local/SAFE-OP/storage/user/signatures'
$backupFile = '<PRIVATE_BACKUP_DIR>\user_signatures-local-<UTC_TIMESTAMP>.sql'
$backupHash = (Get-FileHash -Algorithm SHA256 -LiteralPath $backupFile).Hash.ToLowerInvariant()
$restoredBackupSchema = 'safeop_signature_test_restore_<10-32-lowercase-hex>'

php database/user-signature-storage.php migrate --application-database=ACK --dry-run --batch-size=1
php database/user-signature-storage.php verify --application-database=ACK --batch-size=50

# Only after a separate write approval, verified backup restore, maintenance window and successful dry-run:
php database/user-signature-storage.php migrate --application-database=ACK --execute `
  --maintenance-window=ACK --backup-file="$backupFile" --backup-sha256="$backupHash" `
  --verified-backup-schema="$restoredBackupSchema" --batch-size=1
php database/user-signature-storage.php verify --application-database=ACK --batch-size=50
```

The utility rejects a missing/mismatched backup, un-restored or non-allowlisted backup schema, non-local endpoint, wrong database identity, missing authorization and incomplete metadata schema. Application orphan cleanup is not enabled by migration and is not part of this runbook.

## Dual-mode acceptance and activation (approved conditionally; not activated)

Dual mode requires the two metadata migrations above, a private storage directory, proven process ACLs and the approved application migration utility. Local acceptance flags may be set for the isolated test process only:

```powershell
$env:SIGNATURE_STORAGE_MODE = 'dual'
$env:SIGNATURE_STORAGE_DUAL_WRITE_ENABLED = 'true'
php tests/UserSignatureDualWriteAcceptance.php t3.1
php tests/UserSignatureDualWriteAcceptance.php concurrency
```

Do not write these values into the actual `.env` during preparation. The real local configuration is currently `blob` with both feature flags false.

The required acceptance commands should use the provisioned path and synthetic acceptance resources only. They must not be run against `kpattgroup_user` unless a separate dual-write activation is approved.

## File-only cutover (not yet approved)

Do not select file-only until dual-mode acceptance and a verified backup have passed. The file-only marker is authoritative: new rows have SQL NULL in `signature_image` and valid metadata; other markers cannot be inferred as file-only. Only after an approved local cutover may the actual private runtime configuration set:

```dotenv
SIGNATURE_STORAGE_MODE=file_only
SIGNATURE_STORAGE_FILE_ONLY_ENABLED=true
SIGNATURE_STORAGE_PATH=C:/Users/pompu/AppData/Local/SAFE-OP/storage/user/signatures
SIGNATURE_STORAGE_DUAL_WRITE_ENABLED=false
```

The API response contract remains unchanged. Verify ownership isolation, CSRF, GET/PUT/DELETE, file integrity, account switching, session restoration and PDF output before accepting the cutover.

## Rollback and recovery

### Before file-only rows exist

Stop and drain writes, set `SIGNATURE_STORAGE_MODE=blob`, set both enable flags to `false`, and retain all additive columns and files. Existing BLOB data remains available. Do not drop columns or delete storage files.

### After file-only rows exist

Legacy BLOB mode cannot read a file-only row whose BLOB is NULL. First stop and drain writers, then run `restore-blobs --application-database=ACK --dry-run`, followed by separately approved execution with `--execute --maintenance-window=ACK`, `--backup-file`, `--backup-sha256` and `--verified-backup-schema`. Each file must pass filename, size, MIME and image validation before its BLOB is restored. Then run a separate verify and require `file_only=0`, no blocked rows, valid file/BLOB hashes and preserved timestamps before switching to BLOB mode. Do not switch to legacy code or delete files while file-only rows remain. Removal/clearing of existing BLOB values remains a separate explicit approval gate and is not performed by this migration CLI.

```powershell
# Reuse only a fresh verified backup and the separately restored disposable schema.
php database/user-signature-storage.php restore-blobs --application-database=ACK --dry-run --batch-size=50
php database/user-signature-storage.php restore-blobs --application-database=ACK --execute `
  --maintenance-window=ACK --backup-file="$backupFile" --backup-sha256="$backupHash" `
  --verified-backup-schema="$restoredBackupSchema" --batch-size=25
php database/user-signature-storage.php verify --application-database=ACK --batch-size=50
```

Only after verify confirms zero file-only/blocked rows may a separately approved configuration rollback set `SIGNATURE_STORAGE_MODE=blob` and both storage enable flags to `false`. Keep metadata columns and all signature files.

### Failure during any cutover step

- Keep all flags disabled and keep API writes stopped while assessing state.
- If the schema migration has not run, restore from the verified backup only if needed; do not perform a speculative restore.
- If additive DDL completed but data migration did not, keep the schema and BLOBs, set mode to `blob`, and preserve all files. Do not run `DROP` or `DELETE` to “undo” the migration.
- If any row has a new file or uncertain commit outcome, retain the file as a possible reference until a separate verified cleanup window.
- If file-only data was written, do not return to legacy BLOB code until every BLOB is restored and verified. If restore is blocked, keep writes disabled and recover from the paired database/storage backup under a separately approved procedure.
- Never execute cleanup while Signature requests, migrations or other writers are active. The cleanup CLI is currently guarded to disposable schemas and cannot clean the application storage.

## 2026-12-08 execution attempt and authorized-account continuation

The owner approved Local schema migration, data migration and conditional dual-write activation. Read-only preflight confirmed the Local application database identity and unchanged BLOB record. Execution stopped before creating a fresh backup or performing any DDL because the Codex runner is `ampare\codexsandboxoffline`; it is not the PHP runtime account `AMPARE\pompu`, cannot access the provisioned private storage, and the process-visible configured path did not match the approved path. The actual `.env` was not modified or printed. No application writes have occurred. The local PHP development server/listeners at ports 3000 and 8000 were not running when checked, so no server was stopped.

The following is the continuation for the owner in a normal, non-elevated PowerShell session as `AMPARE\pompu`. It keeps configuration process-scoped, prompts for the database password, and must stop on any failed check. Do not run from the Codex sandbox identity.

```powershell
$expectedIdentity = 'ampare\pompu'
if ((whoami).Trim().ToLowerInvariant() -ne $expectedIdentity) { throw 'Run this from the AMPARE\pompu account.' }
$php = 'C:\laragon\bin\php\php-8.4.27-Win32-vs17-x64\php.exe'
$mysqlDir = 'C:\laragon\bin\mysql\mariadb-10.6.22-winx64\bin'
$dump = Join-Path $mysqlDir 'mysqldump.exe'
$mysql = Join-Path $mysqlDir 'mysql.exe'
$env:APP_ENV = 'local'
$env:SIGNATURE_STORAGE_PATH = 'C:/Users/pompu/AppData/Local/SAFE-OP/storage/user/signatures'
$env:SIGNATURE_STORAGE_MODE = 'blob'
$env:SIGNATURE_STORAGE_DUAL_WRITE_ENABLED = 'false'
$env:SIGNATURE_STORAGE_FILE_ONLY_ENABLED = 'false'
```

First rerun the storage probe in Step 2 and require PHP exit 0 and an empty directory afterwards. Then make a fresh protected backup and restore it to a new disposable schema before either additive migration:

```powershell
$dbUser = '<LOCAL_DB_USERNAME>'
$backupDir = Join-Path $env:TEMP ('safeop-signature-migration-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $backupDir -ErrorAction Stop | Out-Null
icacls $backupDir /inheritance:r | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Could not protect backup directory.' }
$identityAce = "${expectedIdentity}:(OI)(CI)F"
icacls $backupDir /grant:r $identityAce 'NT AUTHORITY\SYSTEM:(OI)(CI)F' 'BUILTIN\Administrators:(OI)(CI)F' | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Could not set protected backup ACL.' }
$backupFile = Join-Path $backupDir 'user_signatures-local-before-migration.sql'
& $dump --host=127.0.0.1 --port=3307 --user=$dbUser -p `
  --single-transaction --skip-lock-tables --skip-add-locks --no-tablespaces `
  --default-character-set=utf8mb4 --result-file=$backupFile `
  kpattgroup_user user_signatures
if ($LASTEXITCODE -ne 0) { throw 'Fresh signature-table backup failed.' }
$backupHash = (Get-FileHash -Algorithm SHA256 -LiteralPath $backupFile).Hash.ToLowerInvariant()
$restoreSchema = 'safeop_signature_test_restore_' + [guid]::NewGuid().ToString('N').ToLowerInvariant()
& $mysql --host=127.0.0.1 --port=3307 --user=$dbUser -p `
  --execute="CREATE DATABASE $restoreSchema CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
if ($LASTEXITCODE -ne 0) { throw 'Disposable restore schema creation failed.' }
```

Import the SQL file into only `$restoreSchema` through phpMyAdmin. Before proceeding, compare aggregate counts and matching snapshot rows between `kpattgroup_user.user_signatures` and `$restoreSchema.user_signatures`; the comparison must include ID, email, m365_oid, BLOB SHA-256, signature_name, mime_type, CDATE and UDATE, and must not display those values. Confirm the backup file hash still equals `$backupHash`. Never restore over `kpattgroup_user`.

Apply the two additive SQL files manually in phpMyAdmin against `kpattgroup_user`, in order, stopping if either reports an error. Confirm all expected columns/indexes and the original BLOB count/bytes remain unchanged. Then, in the same `AMPARE\pompu` PowerShell session with the process-scoped variables above, run:

```powershell
& $php database/user-signature-storage.php migrate --application-database=ACK --dry-run --batch-size=1
if ($LASTEXITCODE -ne 0) { throw 'Guarded application dry-run failed; do not execute.' }
& $php database/user-signature-storage.php verify --application-database=ACK --batch-size=50
if ($LASTEXITCODE -ne 0) { throw 'Pre-migration application verify failed.' }
& $php database/user-signature-storage.php migrate --application-database=ACK --execute `
  --maintenance-window=ACK --backup-file="$backupFile" --backup-sha256="$backupHash" `
  --verified-backup-schema=$restoreSchema --batch-size=1
if ($LASTEXITCODE -ne 0) { throw 'Application data migration failed; retain storage and inspect before retry.' }
& $php database/user-signature-storage.php verify --application-database=ACK --batch-size=50
if ($LASTEXITCODE -ne 0) { throw 'Post-migration verify failed; keep BLOB mode and dual-write disabled.' }
```

Only after post-migration verify exits 0, activate dual mode in the environment of the restarted Local Backend server (not `.env`): set `SIGNATURE_STORAGE_MODE=dual`, `SIGNATURE_STORAGE_DUAL_WRITE_ENABLED=true`, `SIGNATURE_STORAGE_FILE_ONLY_ENABLED=false`, and the approved path. Keep the existing local authentication flow; use a real authorized browser session for HTTP smoke testing. The user-provided earlier PHP server command is `& $php -S 127.0.0.1:8000 -t . router.php`; start it from a PowerShell session carrying those process variables. Verify authenticated GET, PUT and DELETE through the existing UI/API and then check storage integrity. Do not fabricate sessions or tokens.

## Current Local Acceptance gate

Application migration is **APPROVED but NOT EXECUTED**. The preflight verified `APP_ENV=local`, database `kpattgroup_user` at `127.0.0.1:3307`, one existing BLOB record (32,667 aggregate bytes), `blob` mode and disabled feature flags. The owner reports that approved storage provisioning and the PHP probe passed. Codex execution stopped because its identity differs from `AMPARE\pompu`, cannot access storage, and has a non-approved process-visible path. Continue under the authorized identity, rerun the probe, create and verify a fresh protected backup/restore, apply both additive migrations in order, then guarded dry-run/data migration/verify and conditional dual-write smoke test. Production and Linux/PHP-FPM remain outside this runbook.
