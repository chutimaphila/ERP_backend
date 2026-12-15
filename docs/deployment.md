# NEWERP Backend deployment

Backend deployment uses an explicit release manifest and a separate Backend DPAPI credential. The fixed destination is the Explicit FTPS jail at `kpattgroup.com:21`, virtual root `/`, mapped to `/home/kpattgroup/domains/kpattgroup.com/newerp_backend/`. This tooling is independent of the Frontend deployment account and credential.

## Step 07 release contents

The release manifest is [`scripts/release-manifests/backend-step07-20261210.json`](../scripts/release-manifests/backend-step07-20261210.json). It contains exactly 60 runtime artifacts: Standalone Microsoft Authentication and session dependencies, account/auth/signature endpoints, Driver Information privacy and file authorization dependencies, and the Vehicle Information runtime files. Tests, documentation, dependency trees, caches, configuration secrets, database scripts, Driver Support, API Bridge and Frontend files are outside the allowlist. The manifest records each destination, byte count, SHA-256, classification and dependency order.

The deployment module independently enforces the exact path sequence and rollback order. It permits only these artifact parent directories: `account/`, `auth/`, `config/`, `driver/`, `middleware/`, `objects/`, `user/` and `vehicle/`. API routes are uploaded last. Files are restored in exact reverse order on rollback. Existing artifacts are backed up before any write. If `/vehicle` is absent, the deploy script plans and creates only that directory under the verified Backend root; creation is idempotent and the only artifacts placed there are `vehicle/read.php` and `vehicle/filters.php`.

## Security behavior

- No switches runs a read-only dry run. `-TestConnection` performs a read-only FTPS/TLS and Backend root-marker preflight.
- A write requires both `-Deploy` and `-ApproveProduction`, plus the SHA-256 of the exact manifest bytes. The current owner approval applies only after all stated Production safety gates pass.
- The credential is read from `%LOCALAPPDATA%\KPATT-Deploy\backend.credential` and DPAPI-decrypted for the current Windows user. Never use the Frontend credential.
- Explicit FTPS certificate trust validation remains on. The account must map virtual `/` to the expected Backend root and the verified Backend root markers must match.
- Local artifact paths reject traversal and reparse points. Exact allowlisting prevents uploads to `.env`, `.htaccess`, `vendor/`, `jwks-cache/`, `database/`, `tests/`, credentials, API Bridge, Legacy ERP, Driver Support and Frontend paths.
- Remote files are read-only downloaded for local SHA-256 verification. Each overwrite is backed up before upload. No remote deletion or write retry is used.
- Errors and deployment logs contain only safe stage/category details; raw exceptions, session URLs and credentials are not emitted.

## Verification and dry run

For the selected `backend-20261213.json` release (93 artifacts), run under the Windows owner of the Backend DPAPI credential:

```powershell
./scripts/test-deploy-read.ps1
./scripts/test-deploy.ps1 -ReleaseManifestPath ./scripts/release-manifests/backend-20261213.json
./scripts/deploy.ps1 -ReleaseManifestPath ./scripts/release-manifests/backend-20261213.json
```

The script validates every local artifact before loading credentials or contacting the host. Read retries are limited to four attempts for connection interruptions, timeouts and unavailable data connections. Each reconnect checks all required and forbidden Backend markers. Permission, authentication, certificate and unknown errors stop immediately; safe diagnostics record categories without raw server messages. FTP 550 is classified as file unavailable unless the error explicitly reports a permission failure.

On 2026-12-14 the sandbox account could not decrypt the owner-bound DPAPI credential. No remote preflight or upload was performed from that account. Do not copy plaintext credentials or change TLS validation to work around this. After a successful owner-run dry run and review of its plan, the selected release upload command is:

```powershell
./scripts/deploy.ps1 -ReleaseManifestPath ./scripts/release-manifests/backend-20261213.json -Deploy -ApproveProduction -ApprovedManifestSha256 219d3dd34045e87cc4c084e72c4f0b4d42d733e568cc79f060a55ec0b8bdddeb
```

Run from `E:\ERP_backend` under the Windows account that owns the Backend DPAPI credential:

```powershell
./scripts/test-deploy.ps1
$release = Get-Content ./scripts/release-manifests/backend-step07-20261210.json -Raw | ConvertFrom-Json
$release.files.path | Where-Object { $_.EndsWith('.php') } | ForEach-Object { php -l $_; if ($LASTEXITCODE -ne 0) { throw "PHP lint failed: $_" } }
./scripts/deploy.ps1 -TestConnection
./scripts/deploy.ps1
```

The full dry run reports the exact upload/overwrite plan, local manifest hashes and downloaded remote hashes. A missing/unexpected root marker, TLS failure, wrong virtual root, artifact mismatch or inaccessible file aborts before a write.

Calculate and record the manifest digest from its exact bytes without reserializing JSON:

```powershell
(Get-FileHash -LiteralPath .\scripts\release-manifests\backend-step07-20261210.json -Algorithm SHA256).Hash.ToLowerInvariant()
```

The read-only dry run is the final comparison step before a separate deployment approval. No API request, upload or Production write is part of release preparation.

## Backup and rollback

The deploy script stores a protected local backup for every existing artifact at `deployment-backups/backend/<run-id>/<artifact-path>` before upload. Keep that directory intact. Rollback uploads those backup bytes in reverse manifest order and verifies restored hashes by downloading each file. Do not delete a newly created remote file during routine rollback; coordinate that as a separately approved action.

## Runtime and remaining deployment gates

Local defaults remain `STANDALONE_ERP_AUTH_ENABLED=false` and `ERP_ACCOUNT_ELIGIBILITY_POLICY=deny_all`. Production runtime configuration must explicitly set `STANDALONE_ERP_AUTH_ENABLED=true` and `ERP_ACCOUNT_ELIGIBILITY_POLICY=mapped_user` after the owner-approved eligibility decision, without adding secrets or environment files to the release. Confirm PHP 7.4 PHP-FPM has `gd` and `fileinfo`, and verify the Production file/configuration baseline before deployment. Do not change PHP version or add a public `phpinfo()` endpoint.
