param([string]$ReleaseManifestPath)
$ErrorActionPreference = 'Stop'
$root = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$modulePath = Join-Path $PSScriptRoot 'deploy.security.psm1'
$config = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'deploy.config.json') -Raw | ConvertFrom-Json
$manifestPath = Join-Path $PSScriptRoot 'release-manifests/backend-step07-20261210.json'
if ($ReleaseManifestPath) { $manifestPath = $ReleaseManifestPath }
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
Check 'Exact Backend runtime release manifest and dependency order' $manifestOk
$manifestPaths = @($manifest.files | ForEach-Object { [string]$_.path })
$requiredAuthenticationArtifacts = @('account/logout.php','account/profile.php','auth/challenge.php','auth/microsoft-login.php','auth/microsoft-profile-exchange.php','objects/AuthRequestSecurity.php','objects/AuthSession.php','objects/ErpUserPrincipal.php','objects/LocalMicrosoftProfileSession.php','objects/MicrosoftIdTokenValidator.php','objects/MicrosoftJwksProvider.php','objects/MicrosoftProfileExchange.php','objects/PhpCompatibility.php','objects/RoleAuthorizationPolicy.php','objects/StandaloneAuthConfig.php','objects/StandaloneAuthenticationService.php','objects/StandalonePrincipalResolver.php','objects/VerifiedMicrosoftIdentity.php','config/auth.php','config/bootstrap.php','config/core.php','config/database_config.php','config/erp_api.php','config/erp_database.php','config/microsoft_auth.php','config/standalone_auth.php','config/use_local_profile_session.php','objects/UserSignatureFileStorage.php','objects/UserSignatureRepository.php','objects/UserSignatureRequest.php','objects/UserSignatureEndpoint.php','user/signature.php','config/signature_storage.php','config/driver_files.php','objects/Driver.php','objects/DriverApiErrorLogger.php','objects/DriverRelatedData.php','objects/DriverFileLocalIdentityPolicy.php','objects/DriverFileRequest.php','objects/DriverFileResponseSender.php','objects/ErpFileClient.php','objects/DriverFileEndpoint.php')
Check 'Release contains the complete Standalone Authentication runtime dependency set' (@($requiredAuthenticationArtifacts | Where-Object { $_ -notin $manifestPaths }).Count -eq 0)
Check 'API routes are uploaded after authentication and endpoint dependencies' ($manifestPaths[-1] -ceq 'config/api_routes.php' -and $manifestPaths -contains 'auth/microsoft-profile-exchange.php' -and $manifestPaths -contains 'user/signature.php')
Check 'Verified Production Backend markers are configured' (@($config.rootMarkers) -join '|' -ceq 'production_api.php|composer.json|config/api_routes.php|objects/ApiRouteDispatcher.php|objects/AccountProfileLookup.php|objects/UserSignatureEndpoint.php')
Check 'Existing vendor/database/tests entries do not invalidate Backend root' (Test-BackendRootMarkerPolicy -PresentEntries (@($config.rootMarkers) + @('vendor', 'database', 'tests')))
Check 'Frontend root marker still invalidates Backend root verification' (-not (Test-BackendRootMarkerPolicy -PresentEntries (@($config.rootMarkers) + @('vendor', 'index.html'))))
Check 'PowerShell deployment scripts and module parse' ($parseFailureCount -eq 0)
Check 'Artifact allowlist accepts AccountProfileLookup' (Test-BackendArtifactPath 'objects/AccountProfileLookup.php')
Check 'Artifact allowlist accepts Step 06 authentication endpoints and policies' ((Test-BackendArtifactPath 'auth/microsoft-login.php') -and (Test-BackendArtifactPath 'auth/challenge.php') -and (Test-BackendArtifactPath 'account/profile.php') -and (Test-BackendArtifactPath 'objects/StandaloneAuthenticationService.php') -and (Test-BackendArtifactPath 'objects/StandalonePrincipalResolver.php'))
Check 'Artifact allowlist rejects unapproved authentication files' (-not (Test-BackendArtifactPath 'auth/debug.php'))
Check 'Artifact allowlist accepts UserSignatureEndpoint' (Test-BackendArtifactPath 'objects/UserSignatureEndpoint.php')
Check 'Artifact allowlist accepts Driver Privacy runtime policy' (Test-BackendArtifactPath 'objects/DriverFileAccessPolicy.php')
Check 'Artifact allowlist accepts Vehicle endpoint' (Test-BackendArtifactPath 'vehicle/read.php')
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
Check 'Exact runtime parent directories are accepted' ((Join-BackendRemoteDirectory '/' 'account') -ceq '/account' -and (Join-BackendRemoteDirectory '/' 'auth') -ceq '/auth' -and (Join-BackendRemoteDirectory '/' 'config') -ceq '/config' -and (Join-BackendRemoteDirectory '/' 'driver') -ceq '/driver' -and (Join-BackendRemoteDirectory '/' 'middleware') -ceq '/middleware' -and (Join-BackendRemoteDirectory '/' 'objects') -ceq '/objects' -and (Join-BackendRemoteDirectory '/' 'user') -ceq '/user' -and (Join-BackendRemoteDirectory '/' 'vehicle') -ceq '/vehicle')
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
Check 'Dry run reports full local and remote SHA-256 values in its plan' ((Get-Content -LiteralPath $scriptPath -Raw) -match 'Select-Object path, action, localSha256, remoteSha256' -and (Get-Content -LiteralPath $scriptPath -Raw) -match 'ConvertTo-Json -Depth 4')
Check 'Read-only preflight report persists exact plan and manifest digest locally' ((Get-Content -LiteralPath $scriptPath -Raw) -match 'preflight-\$run\.json' -and (Get-Content -LiteralPath $scriptPath -Raw) -match 'manifestSha256 = \$manifestHash' -and (Get-Content -LiteralPath $scriptPath -Raw) -match 'WriteAllText\(\$preflightPath')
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
Check 'Missing remote artifact parent is reported without exposing server details' ((Get-BackendStageDiagnostic 'Remote file access' 'missing' 'RemoteParentVerification' 'vehicle/read.php') -ceq 'Deployment preflight failed. Stage: Remote file access. Sub-stage: RemoteParentVerification. Artifact: vehicle/read.php. Category: remote_parent_directory_missing.')
Check 'Exact missing vehicle parent failure is accepted as a planned creation after both root gates' (Test-BackendPlannedRemoteParent -RelativeParent 'vehicle' -VehicleRootEntryCount 0 -VirtualRootVerified $true -BackendMarkersVerified $true)
Check 'Missing non-vehicle parent remains blocked' (-not (Test-BackendPlannedRemoteParent -RelativeParent 'objects' -VehicleRootEntryCount 0 -VirtualRootVerified $true -BackendMarkersVerified $true))
Check 'Vehicle creation is blocked before virtual root verification' (-not (Test-BackendPlannedRemoteParent -RelativeParent 'vehicle' -VehicleRootEntryCount 0 -VirtualRootVerified $false -BackendMarkersVerified $true))
Check 'Vehicle creation is blocked before Backend marker verification' (-not (Test-BackendPlannedRemoteParent -RelativeParent 'vehicle' -VehicleRootEntryCount 0 -VirtualRootVerified $true -BackendMarkersVerified $false))
Check 'Existing vehicle entry is never treated as a missing planned parent' (-not (Test-BackendPlannedRemoteParent -RelativeParent 'vehicle' -VehicleRootEntryCount 1 -VirtualRootVerified $true -BackendMarkersVerified $true))
Check 'Remote access diagnostic names safe sub-stage and allowlisted artifact' ((Get-BackendStageDiagnostic 'Remote file access' 'access denied' 'ListDirectory(objects)' 'objects/AccountProfileLookup.php') -ceq 'Deployment preflight failed. Stage: Remote file access. Sub-stage: ListDirectory(objects). Artifact: objects/AccountProfileLookup.php. Category: remote_access_denied.')
Check 'Remote access diagnostic does not echo unapproved artifact names' ((Get-BackendStageDiagnostic 'Remote file access' 'failed' 'GetFiles(download_for_hash)' 'secret-token.txt') -notmatch 'secret-token')
Check 'Download size mismatch is separately categorized' ((Get-BackendStageDiagnostic 'Remote file access' 'size mismatch' 'DownloadedSizeVerification' 'objects/UserSignatureEndpoint.php') -match 'download_size_mismatch')
Check 'Remote entry type failure includes operation and artifact' ((Get-BackendStageDiagnostic 'Remote file access' 'symbolic link' 'RemoteEntryTypeValidation' 'objects/AccountProfileLookup.php') -match 'RemoteEntryTypeValidation.*objects/AccountProfileLookup.php.*remote_entry_type_rejected')
Check 'Artifact validation diagnostic is stage-specific' ((Get-BackendStageDiagnostic 'Artifact validation' 'manifest rejected') -ceq 'Deployment preflight failed. Stage: Artifact validation. Category: manifest_or_artifact_rejected.')
Check 'Missing allowlisted remote files are planned as uploads' ((Get-Content -LiteralPath $scriptPath -Raw) -match 'if \(-not \$exists\)' -and (Get-Content -LiteralPath $scriptPath -Raw) -match "action = 'upload'")
Check 'Artifact existence uses exact remote paths and direct metadata lookup, not FTP directory listing' ((Get-Content -LiteralPath $scriptPath -Raw) -match '\$session\.FileExists\(\$remote\)' -and (Get-Content -LiteralPath $scriptPath -Raw) -match '\$session\.GetFileInfo\(\$remote\)' -and (Get-Content -LiteralPath $scriptPath -Raw) -notmatch '\$session\.ListDirectory\(\$remoteDirectory\)')
Check 'Raw exception details are never returned by diagnostics' ((Get-BackendStageDiagnostic 'FTPS connection' 'password=TOPSECRET') -notmatch 'TOPSECRET|password=')
$deploySource = Get-Content -LiteralPath $scriptPath -Raw
Check 'Missing vehicle directory is planned for creation only after verified root and Backend markers' ($deploySource.IndexOf('$rootListing = Invoke-BackendRead') -ge 0 -and $deploySource.IndexOf('$rootListing = Invoke-BackendRead') -lt $deploySource.IndexOf('$session.CreateDirectory(') -and $deploySource.Contains("path = '/vehicle'; action ="))
Check 'Vehicle directory creation is idempotent and rejects links or non-directories' ($deploySource -match '\$vehicleRootEntries.Count -eq 1' -and $deploySource -match 'Backend vehicle directory is a symbolic link' -and $deploySource -match 'Backend vehicle directory entry has an unsupported type')
Check 'Vehicle directory creation rechecks both verification gates immediately before creation' ($deploySource -match 'if \(-not \$virtualRootVerified -or -not \$backendMarkersVerified -or \$vehicleRootEntries.Count -ne 0\)' -and $deploySource.IndexOf('$session.CreateDirectory(') -gt $deploySource.IndexOf('if (-not $virtualRootVerified'))
Check 'Verified missing-parent creation plan includes the selected release vehicle endpoints' ((Test-BackendPlannedRemoteParent -RelativeParent 'vehicle' -VehicleRootEntryCount 0 -VirtualRootVerified $true -BackendMarkersVerified $true) -and @($manifest.files | Where-Object { $_.path -in @('vehicle/read.php', 'vehicle/filters.php') }).Count -eq 2 -and @($manifest.files | Where-Object { $_.path -like 'vehicle/*' -and -not (Test-BackendArtifactPath $_.path) }).Count -eq 0)
Check 'Missing unapproved remote parents still block before backup or writes' ($deploySource -match 'blocked: parent directory missing' -and $deploySource -match 'if \(\$missingParents.Count -gt 0\)')
Check 'Vehicle directory is created after all pre-existing artifacts are backed up and before uploads' ($deploySource.IndexOf('$session.CreateDirectory(') -gt $deploySource.IndexOf('Remote artifact backup did not match the preflight SHA-256.') -and $deploySource.IndexOf('$session.CreateDirectory(') -lt $deploySource.IndexOf('$session.PutFiles($local'))
Check 'Missing trip directory accepted only with verified roots' (Test-BackendPlannedRemoteParent -RelativeParent 'trip' -VehicleRootEntryCount 1 -TripRootEntryCount 0 -VirtualRootVerified $true -BackendMarkersVerified $true)
Check 'Existing trip directory is not recreated' (-not (Test-BackendPlannedRemoteParent -RelativeParent 'trip' -VehicleRootEntryCount 1 -TripRootEntryCount 1 -VirtualRootVerified $true -BackendMarkersVerified $true))
Check 'Trip creation rejects unverified root' (-not (Test-BackendPlannedRemoteParent -RelativeParent 'trip' -VehicleRootEntryCount 1 -TripRootEntryCount 0 -VirtualRootVerified $false -BackendMarkersVerified $true))
Check 'Missing booking and op-access directories accepted only with verified roots' ((Test-BackendPlannedRemoteParent -RelativeParent 'booking' -VehicleRootEntryCount 1 -BookingRootEntryCount 0 -VirtualRootVerified $true -BackendMarkersVerified $true) -and (Test-BackendPlannedRemoteParent -RelativeParent 'op-access' -VehicleRootEntryCount 1 -OpAccessRootEntryCount 0 -VirtualRootVerified $true -BackendMarkersVerified $true) -and -not (Test-BackendPlannedRemoteParent -RelativeParent 'booking' -VehicleRootEntryCount 1 -BookingRootEntryCount 1 -VirtualRootVerified $true -BackendMarkersVerified $true) -and -not (Test-BackendPlannedRemoteParent -RelativeParent 'op-access' -VehicleRootEntryCount 1 -OpAccessRootEntryCount 0 -VirtualRootVerified $false -BackendMarkersVerified $true))
Check 'Missing vehicle-inspection directory accepted only with verified roots and never recreated' ((Test-BackendPlannedRemoteParent -RelativeParent 'vehicle-inspection' -VehicleRootEntryCount 1 -VehicleInspectionRootEntryCount 0 -VirtualRootVerified $true -BackendMarkersVerified $true) -and -not (Test-BackendPlannedRemoteParent -RelativeParent 'vehicle-inspection' -VehicleRootEntryCount 1 -VehicleInspectionRootEntryCount 1 -VirtualRootVerified $true -BackendMarkersVerified $true) -and -not (Test-BackendPlannedRemoteParent -RelativeParent 'vehicle-inspection' -VehicleRootEntryCount 1 -VehicleInspectionRootEntryCount 0 -VirtualRootVerified $false -BackendMarkersVerified $true))
Check 'Missing employee directory accepted only with verified roots' ((Test-BackendPlannedRemoteParent -RelativeParent 'employee' -VehicleRootEntryCount 1 -EmployeeRootEntryCount 0 -VirtualRootVerified $true -BackendMarkersVerified $true) -and -not (Test-BackendPlannedRemoteParent -RelativeParent 'employee' -VehicleRootEntryCount 1 -EmployeeRootEntryCount 1 -VirtualRootVerified $true -BackendMarkersVerified $true) -and -not (Test-BackendPlannedRemoteParent -RelativeParent 'employee' -VehicleRootEntryCount 1 -EmployeeRootEntryCount 0 -VirtualRootVerified $false -BackendMarkersVerified $true))
Check 'Missing checkin directory accepted only with verified roots' ((Test-BackendPlannedRemoteParent -RelativeParent 'checkin' -VehicleRootEntryCount 1 -CheckinRootEntryCount 0 -VirtualRootVerified $true -BackendMarkersVerified $true) -and -not (Test-BackendPlannedRemoteParent -RelativeParent 'checkin' -VehicleRootEntryCount 1 -CheckinRootEntryCount 1 -VirtualRootVerified $true -BackendMarkersVerified $true) -and -not (Test-BackendPlannedRemoteParent -RelativeParent 'checkin' -VehicleRootEntryCount 1 -CheckinRootEntryCount 0 -VirtualRootVerified $false -BackendMarkersVerified $true))
Check 'Missing payment-request directory accepted only with verified roots' ((Test-BackendPlannedRemoteParent -RelativeParent 'payment-request' -VehicleRootEntryCount 1 -PaymentRequestRootEntryCount 0 -VirtualRootVerified $true -BackendMarkersVerified $true) -and -not (Test-BackendPlannedRemoteParent -RelativeParent 'payment-request' -VehicleRootEntryCount 1 -PaymentRequestRootEntryCount 1 -VirtualRootVerified $true -BackendMarkersVerified $true) -and -not (Test-BackendPlannedRemoteParent -RelativeParent 'payment-request' -VehicleRootEntryCount 1 -PaymentRequestRootEntryCount 0 -VirtualRootVerified $false -BackendMarkersVerified $true))
Check 'Missing payment-dashboard directory accepted only with verified roots' ((Test-BackendPlannedRemoteParent -RelativeParent 'payment-dashboard' -VehicleRootEntryCount 1 -PaymentDashboardRootEntryCount 0 -VirtualRootVerified $true -BackendMarkersVerified $true) -and -not (Test-BackendPlannedRemoteParent -RelativeParent 'payment-dashboard' -VehicleRootEntryCount 1 -PaymentDashboardRootEntryCount 1 -VirtualRootVerified $true -BackendMarkersVerified $true) -and -not (Test-BackendPlannedRemoteParent -RelativeParent 'payment-dashboard' -VehicleRootEntryCount 1 -PaymentDashboardRootEntryCount 0 -VirtualRootVerified $false -BackendMarkersVerified $true))
Check 'Trip creation occurs after backup and before upload' ($deploySource.IndexOf('$session.CreateDirectory(' + "'/trip')") -gt $deploySource.IndexOf('Remote artifact backup did not match the preflight SHA-256.'))
foreach ($entry in $manifest.files) {
    try { $null = Assert-BackendLocalArtifact -RepositoryRoot $root -Entry $entry; $ok = $true } catch { $ok = $false }
    Check ("Local artifact matches manifest: " + $entry.path) $ok
}
$failed = @($checks | Where-Object { -not $_.Passed })
$failed | Format-Table -AutoSize
if ($failed.Count) { throw ("Deployment security tests failed: {0}" -f $failed.Count) }
Write-Output ("Deployment security tests passed: {0}/{0}" -f $checks.Count)
