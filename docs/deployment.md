# NEWERP Backend deployment

This procedure deploys only an explicit release manifest to the Backend FTPS jail. It is separate from the Frontend deployment implementation and credential. The fixed target is `kpattgroup.com:21` using Explicit FTPS, account `dev-kpatt-backend@kpattgroup.com`, virtual root `/`, mapped by configuration to `/home/kpattgroup/domains/kpattgroup.com/newerp_backend/`.

## Security model

- Running `scripts/deploy.ps1` with no switches is a read-only dry run. `-TestConnection` performs only FTPS/TLS and root-marker checks.
- A write requires both `-Deploy` and `-ApproveProduction`, plus the SHA-256 of the exact manifest bytes. The script checks this digest before connecting.
- The only permitted first-release paths and hashes are in [`scripts/release-manifests/backend-initial-20261209.json`](../scripts/release-manifests/backend-initial-20261209.json). Upload order is `objects/AccountProfileLookup.php`, then `objects/UserSignatureEndpoint.php`; rollback restores in reverse order. Any local size/hash or manifest mismatch aborts before writes. `-ReleaseManifestPath` selects a file under `scripts/release-manifests`; each release remains constrained by the code-level artifact allowlist and manifest validation.
- Credentials are read only from `%LOCALAPPDATA%\KPATT-Deploy\backend.credential` and decrypted by DPAPI for the current Windows user. Never copy or reuse the Frontend credential. WinSCP's Windows certificate trust validation remains enabled; no TLS certificate bypass is configured.
- The account must be jailed at virtual `/`. Preflight requires `production_api.php`, `composer.json`, `config/api_routes.php`, `objects/ApiRouteDispatcher.php`, `objects/AccountProfileLookup.php` and `objects/UserSignatureEndpoint.php`, matching the Production root inspection. It rejects the Frontend root markers `index.html` and `static`. `vendor/`, `database/` and `tests/` may exist in the Backend root and do not cause root rejection; the exact artifact allowlist still prevents writes to them. Artifact paths are checked for local reparse points and remote symbolic links. Remote existing release files are downloaded and SHA-256 hashed during dry run. Before any approved upload, every existing release artifact is backed up locally.
- The script does not delete remote files, recurse through the repository, or automatically retry writes. A failed multi-file write attempts restoration of completed overwrites in reverse dependency order from the protected local backup.

## Initial release manifest

The manifest is an exact, two-artifact allowlist. Its recorded hashes were calculated from the Backend working tree on 2026-12-09. The repository had pre-existing uncommitted edits to both files, so these hashes identify those exact current bytes; they are not independently verified against an older release baseline. Review source and manifest together before any production approval.

The required root marker paths are based on the user's direct Production directory inspection. No trusted Production content or hash baseline was supplied for these marker files, so preflight verifies their presence and the expected virtual root only; it does not claim content/hash identity. TLS certificate validation remains enabled.

Calculate the manifest digest without reserializing JSON:

```powershell
$manifest = Join-Path $PWD 'scripts/release-manifests/backend-initial-20261209.json'
(Get-FileHash -LiteralPath $manifest -Algorithm SHA256).Hash.ToLowerInvariant()
```

## Validation and dry run

Run from `E:\ERP_backend` in the authorized Windows user context that owns the Backend DPAPI credential:

```powershell
.\scripts\test-deploy.ps1
php -l objects\AccountProfileLookup.php
php -l objects\UserSignatureEndpoint.php
.\scripts\deploy.ps1 -TestConnection
.\scripts\deploy.ps1
```

The dry run prints the manifest digest, exact upload/overwrite plan, local hashes and current remote hashes. It performs FTPS reads/downloads for hashing but no remote writes. A missing root marker, unexpected root marker, untrusted TLS certificate, wrong virtual root, or DPAPI failure aborts.

Preflight errors report only an allowlisted stage and category, for example `Stage: TLS certificate verification. Category: certificate_validation_failed.` The stages cover WinSCP initialization, DPAPI loading, FTPS connection, TLS certificate verification, FTP authentication, virtual root, Backend markers, remote file access and artifact validation. Logs contain the same sanitized diagnostic only; raw WinSCP exceptions, credentials and session details are not logged.

The dry run lists the normalized `/objects` directory (without a trailing slash), validates the artifact entry type using WinSCP's documented `RemoteFileInfo.FileType` characters (`-` regular file, `D` directory, `L` symbolic link), then downloads existing artifacts to a uniquely named temporary directory with ACLs restricted to the current user, SYSTEM and Administrators. It compares downloaded byte count with the FTP directory listing and calculates SHA-256 locally. No server-side checksum command is issued or assumed available. Diagnostics identify an allowlisted sub-stage and release artifact. The temporary directory is removed after the run with its path and reparse-point checks.

## Production approval and rollback

Production upload is not authorized by implementation, a passing test, or a dry run. After separate explicit production approval, repeat the dry run and compare its plan and remote hashes. Then supply the exact digest printed from the reviewed manifest:

```powershell
.\scripts\deploy.ps1 -Deploy -ApproveProduction -ApprovedManifestSha256 '<reviewed-64-character-manifest-sha256>'
```

For a later release, select its reviewed manifest explicitly with `-ReleaseManifestPath` and provide that manifest's exact byte hash. The code-level allowlist and order checks must first be updated and reviewed for the intended release.

Keep `deployment-backups/backend/<run-id>` protected and intact. To roll back, restore the backups with WinSCP in reverse order: `objects/UserSignatureEndpoint.php`, then `objects/AccountProfileLookup.php`. If a file did not exist before release, do not delete it as part of routine rollback; coordinate any removal as a separately approved operation. Verify restored remote hashes by downloading and hashing each file. There is no automated remote deletion.

## Runtime diagnostics

No Production PHP-FPM diagnostic mechanism is available through this deployment tooling. Do not add a public `phpinfo()` or temporary public diagnostic endpoint. Confirm `gd` and `fileinfo` through an existing authorized hosting/IT diagnostic channel before deployment; local CLI lint does not establish Production PHP-FPM compatibility.
