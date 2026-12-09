$ErrorActionPreference = 'Stop'
$root = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$modulePath = Join-Path $PSScriptRoot 'deploy.security.psm1'
$config = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'deploy.config.json') -Raw | ConvertFrom-Json
$manifestPath = Join-Path $PSScriptRoot 'release-manifests/backend-initial-20261209.json'
$manifest = Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json
$null = Import-Module $modulePath -Force
$scriptPath = Join-Path $PSScriptRoot 'deploy.ps1'
$tokens = $null; $parseErrors = $null
[void][Management.Automation.Language.Parser]::ParseFile($scriptPath, [ref]$tokens, [ref]$parseErrors)
$parseFailureCount = $parseErrors.Count
foreach ($sourceFile in @($modulePath, $MyInvocation.MyCommand.Path)) {
    $extraTokens = $null; $extraErrors = $null
    [void][Management.Automation.Language.Parser]::ParseFile($sourceFile, [ref]$extraTokens, [ref]$extraErrors)
    $parseFailureCount += $extraErrors.Count
}
$checks = [Collections.Generic.List[object]]::new()
function Check([string]$Name, [bool]$Passed) { $checks.Add([pscustomobject]@{ Name = $Name; Passed = $Passed }) }

try { Assert-BackendDeployConfig $config; $configOk = $true } catch { $configOk = $false }
try { Assert-BackendManifest $manifest; $manifestOk = $true } catch { $manifestOk = $false }
Check 'Fixed Backend deployment target' $configOk
Check 'Exact two-file release manifest and order' $manifestOk
Check 'Verified Production Backend markers are configured' (@($config.rootMarkers) -join '|' -ceq 'production_api.php|composer.json|config/api_routes.php|objects/ApiRouteDispatcher.php|objects/AccountProfileLookup.php|objects/UserSignatureEndpoint.php')
Check 'Existing vendor/database/tests entries do not invalidate Backend root' (Test-BackendRootMarkerPolicy -PresentEntries (@($config.rootMarkers) + @('vendor', 'database', 'tests')))
Check 'Frontend root marker still invalidates Backend root verification' (-not (Test-BackendRootMarkerPolicy -PresentEntries (@($config.rootMarkers) + @('vendor', 'index.html'))))
Check 'PowerShell deployment scripts and module parse' ($parseFailureCount -eq 0)
Check 'Artifact allowlist accepts first release artifact' (Test-BackendArtifactPath 'objects/AccountProfileLookup.php')
Check 'Artifact allowlist accepts second release artifact' (Test-BackendArtifactPath 'objects/UserSignatureEndpoint.php')
Check 'Artifact allowlist rejects protected .env' (-not (Test-BackendArtifactPath '.env'))
Check 'Artifact allowlist rejects protected .htaccess' (-not (Test-BackendArtifactPath '.htaccess'))
Check 'Artifact allowlist rejects traversal' (-not (Test-BackendArtifactPath '../objects/AccountProfileLookup.php'))
Check 'Artifact allowlist rejects vendor' (-not (Test-BackendArtifactPath 'vendor/autoload.php'))
Check 'Artifact allowlist rejects JWKS cache' (-not (Test-BackendArtifactPath 'jwks-cache/jwks.json'))
Check 'Artifact allowlist rejects database scripts' (-not (Test-BackendArtifactPath 'database/migration.sql'))
Check 'Artifact allowlist rejects tests' (-not (Test-BackendArtifactPath 'tests/ExampleTest.php'))
Check 'Artifact allowlist rejects credentials' (-not (Test-BackendArtifactPath 'credentials/prod.json'))
Check 'Remote path is fixed and allowlisted' ((Join-BackendRemotePath '/' 'objects/UserSignatureEndpoint.php') -ceq '/objects/UserSignatureEndpoint.php')
$remoteDirectoryOk = (Join-BackendRemoteDirectory '/' 'objects') -ceq '/objects'
try { $null = Join-BackendRemoteDirectory '/' 'vendor'; $remoteDirectoryRejects = $false } catch { $remoteDirectoryRejects = $true }
Check 'Objects remote directory is normalized without trailing slash' $remoteDirectoryOk
Check 'Remote directory helper rejects unapproved paths' $remoteDirectoryRejects
$tempSample = Join-Path ([IO.Path]::GetTempPath()) 'backend-deploy-0123456789abcdef0123456789abcdef'
Check 'Secured temp root accepts generated Backend temp directory' (Test-BackendTempPath -Path $tempSample -ExpectedTempRoot ([IO.Path]::GetTempPath()))
Check 'Secured temp root rejects paths outside temp' (-not (Test-BackendTempPath -Path (Join-Path $root 'backend-deploy-0123456789abcdef0123456789abcdef') -ExpectedTempRoot ([IO.Path]::GetTempPath())))
$privateTemp = $null
try {
    $privateTemp = New-BackendPrivateTempDirectory
    $privateAclProtected = (Get-Acl -LiteralPath $privateTemp).AreAccessRulesProtected
    New-Item -ItemType Directory -Path (Join-Path $privateTemp 'nested') | Out-Null
    Set-Content -LiteralPath (Join-Path $privateTemp 'nested\synthetic.bin') -Value 'synthetic' -NoNewline
    Remove-BackendPrivateTempDirectory -Path $privateTemp
    $privateTempCleaned = -not (Test-Path -LiteralPath $privateTemp)
} catch { $privateAclProtected = $false; $privateTempCleaned = $false; if ($privateTemp -and (Test-Path -LiteralPath $privateTemp)) { try { Remove-BackendPrivateTempDirectory -Path $privateTemp } catch {} } }
Check 'Temporary download directory ACL is protected and cleanup removes nested files' ($privateAclProtected -and $privateTempCleaned)
Check 'Downloaded byte count must match remote listing size' (Test-BackendDownloadedFileSize -DownloadedLength 8440 -RemoteListingLength 8440)
Check 'Truncated or changed download is detected' (-not (Test-BackendDownloadedFileSize -DownloadedLength 8439 -RemoteListingLength 8440))
Check 'Unavailable remote size fails closed' (-not (Test-BackendDownloadedFileSize -DownloadedLength 8440 -RemoteListingLength -1))
Check 'Dry run uses read-only download and local SHA-256 fallback' ((Get-Content -LiteralPath $scriptPath -Raw) -match '\$session\.GetFiles\(\$remote, \$download' -and (Get-Content -LiteralPath $scriptPath -Raw) -match 'Get-FileHash -LiteralPath \$download')
Check 'Dry run does not invoke FTP checksum commands' ((Get-Content -LiteralPath $scriptPath -Raw) -notmatch '(?i)CalculateFileChecksum')
Check 'WinSCP regular file type character is accepted' ((Get-BackendRemoteEntryKind '-') -ceq 'file')
Check 'WinSCP directory type character is recognized' ((Get-BackendRemoteEntryKind 'D') -ceq 'directory')
Check 'WinSCP symbolic link type character is rejected' ((Get-BackendRemoteEntryKind 'L') -ceq 'symbolic_link')
Check 'Unsupported WinSCP entry type fails closed' ((Get-BackendRemoteEntryKind '?') -ceq 'other')
Check 'WinSCP remote type enum is not referenced' ((Get-Content -LiteralPath $scriptPath -Raw) -notmatch 'WinSCP\.RemoteFileType')
Check 'Script requires explicit production approval' ((Get-Content -LiteralPath $scriptPath -Raw) -match '\$Deploy -xor \$ApproveProduction')
Check 'No remote deletion operations exist' ((Get-Content -LiteralPath $scriptPath -Raw) -notmatch '(?i)\.RemoveFiles\s*\(|\.DeleteFile\s*\(|\.RemoveDirectory\s*\(')
Check 'No automatic write retry is configured' ((Get-Content -LiteralPath $scriptPath -Raw) -notmatch '(?i)retry.*PutFiles|PutFiles.*retry')
Check 'WinSCP initialization diagnostic is sanitized' ((Get-BackendStageDiagnostic 'WinSCP initialization' 'raw detail') -ceq 'Deployment preflight failed. Stage: WinSCP initialization. Category: winscp_initialization_failed.')
Check 'DPAPI diagnostic reports a safe category only' ((Get-BackendStageDiagnostic 'DPAPI credential loading' 'DPAPI decryption failed: SECRET') -ceq 'Deployment preflight failed. Stage: DPAPI credential loading. Category: dpapi_decryption_failed.')
Check 'TLS failure is distinguished without exposing details' ((Get-BackendStageDiagnostic 'FTPS connection' 'TLS certificate rejected: secret endpoint') -ceq 'Deployment preflight failed. Stage: TLS certificate verification. Category: certificate_validation_failed.')
Check 'FTP authentication failure is distinguished without exposing details' ((Get-BackendStageDiagnostic 'FTPS connection' '530 Login failed: hidden detail') -ceq 'Deployment preflight failed. Stage: FTP authentication. Category: authentication_rejected.')
Check 'Connection failure has a safe category' ((Get-BackendStageDiagnostic 'FTPS connection' 'socket timeout') -ceq 'Deployment preflight failed. Stage: FTPS connection. Category: connection_timeout.')
Check 'Remote root diagnostic is stage-specific' ((Get-BackendStageDiagnostic 'Remote root verification' 'virtual root verification failed') -ceq 'Deployment preflight failed. Stage: Remote root verification. Category: unexpected_virtual_root.')
Check 'Backend marker diagnostic is stage-specific' ((Get-BackendStageDiagnostic 'Backend marker verification' 'Backend marker missing') -ceq 'Deployment preflight failed. Stage: Backend marker verification. Category: backend_marker_missing.')
Check 'Unexpected root marker has a safe rejection category' ((Get-BackendStageDiagnostic 'Backend marker verification' 'Unexpected protected root marker') -ceq 'Deployment preflight failed. Stage: Backend marker verification. Category: unexpected_root_marker.')
Check 'Remote access diagnostic is stage-specific' ((Get-BackendStageDiagnostic 'Remote file access' 'permission denied') -ceq 'Deployment preflight failed. Stage: Remote file access. Category: remote_access_denied.')
Check 'Remote access diagnostic names safe sub-stage and allowlisted artifact' ((Get-BackendStageDiagnostic 'Remote file access' 'access denied' 'ListDirectory(objects)' 'objects/AccountProfileLookup.php') -ceq 'Deployment preflight failed. Stage: Remote file access. Sub-stage: ListDirectory(objects). Artifact: objects/AccountProfileLookup.php. Category: remote_access_denied.')
Check 'Remote access diagnostic does not echo unapproved artifact names' ((Get-BackendStageDiagnostic 'Remote file access' 'failed' 'GetFiles(download_for_hash)' 'secret-token.txt') -notmatch 'secret-token')
Check 'Download size mismatch is separately categorized' ((Get-BackendStageDiagnostic 'Remote file access' 'size mismatch' 'DownloadedSizeVerification' 'objects/UserSignatureEndpoint.php') -match 'download_size_mismatch')
Check 'Remote entry type failure includes operation and artifact' ((Get-BackendStageDiagnostic 'Remote file access' 'symbolic link' 'RemoteEntryTypeValidation' 'objects/AccountProfileLookup.php') -match 'RemoteEntryTypeValidation.*objects/AccountProfileLookup.php.*remote_entry_type_rejected')
Check 'Artifact validation diagnostic is stage-specific' ((Get-BackendStageDiagnostic 'Artifact validation' 'manifest rejected') -ceq 'Deployment preflight failed. Stage: Artifact validation. Category: manifest_or_artifact_rejected.')
Check 'Raw exception details are never returned by diagnostics' ((Get-BackendStageDiagnostic 'FTPS connection' 'password=TOPSECRET') -notmatch 'TOPSECRET|password=')
foreach ($entry in $manifest.files) {
    try { $null = Assert-BackendLocalArtifact -RepositoryRoot $root -Entry $entry; $ok = $true } catch { $ok = $false }
    Check ("Local artifact matches manifest: " + $entry.path) $ok
}
$checks | Format-Table -AutoSize
$failed = @($checks | Where-Object { -not $_.Passed })
if ($failed.Count) { throw ("Deployment security tests failed: {0}" -f $failed.Count) }
Write-Output ("Deployment security tests passed: {0}/{0}" -f $checks.Count)
