[CmdletBinding()]
param(
    [switch]$Deploy,
    [switch]$ApproveProduction,
    [switch]$TestConnection,
    [string]$ApprovedManifestSha256,
    [string]$ReleaseManifestPath
)

$ErrorActionPreference = 'Stop'
$root = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$config = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'deploy.config.json') -Raw | ConvertFrom-Json
$module = Import-Module (Join-Path $PSScriptRoot 'deploy.security.psm1') -Force -PassThru
Assert-BackendDeployConfig $config
if ($Deploy -xor $ApproveProduction) { throw 'A real deployment requires both -Deploy and -ApproveProduction.' }
if ($Deploy -and $ApprovedManifestSha256 -cnotmatch '^[0-9a-fA-F]{64}$') { throw 'A real deployment requires the exact approved manifest SHA-256.' }
if ($ApproveProduction -and -not $Deploy) { throw 'Production approval is valid only with -Deploy.' }

$run = (Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ')
$logRoot = Join-Path $root $config.logDirectory
$safeLog = Join-Path $logRoot "deploy-$run.log"
function Invoke-BackendRead {
    param([scriptblock]$Read)
    for ($attempt = 1; $attempt -le 4; $attempt++) {
        try {
            if ($attempt -gt 1) {
                $script:session.Dispose()
                $script:session = New-Object WinSCP.Session
                $script:session.ReconnectTime = [TimeSpan]::FromSeconds(60)
                $script:session.Open($sessionOptions)
                if ($script:session.HomePath -cne '/') { throw 'Backend root verification failed on read retry.' }
                $retryEntries = @($script:session.ListDirectory('/').Files | ForEach-Object { [string]$_.Name })
                foreach ($retryMarker in $config.rootMarkers) {
                    if (-not $script:session.FileExists('/' + [string]$retryMarker)) { throw 'Backend marker missing on read retry.' }
                    $retryEntries += [string]$retryMarker
                }
                foreach ($retryMarker in $config.forbiddenRootMarkers) {
                    if ($script:session.FileExists('/' + [string]$retryMarker)) { $retryEntries += [string]$retryMarker }
                }
                if (-not (Test-BackendRootMarkerPolicy -PresentEntries $retryEntries)) { throw 'Backend root verification failed on read retry.' }
            }
            return (& $Read)
        }
        catch {
            $category = Get-BackendReadFailureCategory $_.Exception.Message
            $null = Write-BackendSafeDiagnostic -Stage $script:CurrentStage -ErrorText $_.Exception.Message
            if ($attempt -eq 4 -or $category -cnotin @('connection_interrupted', 'connection_timeout', 'data_connection_unavailable')) { throw }
            Write-Output "Retrying FTPS read ($attempt/3)." | Out-Host
            Start-Sleep -Seconds $attempt
        }
    }
}
function Write-BackendSafeDiagnostic {
    param([string]$Stage, [string]$ErrorText)
    $message = Get-BackendStageDiagnostic -Stage $Stage -ErrorText $ErrorText -SubStage $script:CurrentSubStage -Artifact $script:CurrentArtifact
    try {
        if (-not (Test-Path -LiteralPath $logRoot -PathType Container)) { New-Item -ItemType Directory -Path $logRoot -Force | Out-Null }
        [IO.File]::AppendAllText($safeLog, ((Get-Date).ToUniversalTime().ToString('o') + ' ' + $message + [Environment]::NewLine))
    } catch {}
    return $message
}
$script:CurrentStage = 'Artifact validation'
try {
    $manifestDirectory = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot 'release-manifests')).TrimEnd('\') + '\'
    if ([string]::IsNullOrWhiteSpace($ReleaseManifestPath)) { $ReleaseManifestPath = Join-Path $manifestDirectory 'backend-step07-20261210.json' }
    $manifestPath = [IO.Path]::GetFullPath($ReleaseManifestPath)
    if (-not $manifestPath.StartsWith($manifestDirectory, [StringComparison]::OrdinalIgnoreCase) -or -not (Test-Path -LiteralPath $manifestPath -PathType Leaf)) { throw 'Manifest path rejected.' }
    if ((Get-Item -LiteralPath $manifestPath -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Manifest file type rejected.' }
    $manifestBytes = [IO.File]::ReadAllBytes($manifestPath)
    $manifestHash = [BitConverter]::ToString([Security.Cryptography.SHA256]::Create().ComputeHash($manifestBytes)).Replace('-', '').ToLowerInvariant()
    if ($ApprovedManifestSha256 -and $manifestHash -cne $ApprovedManifestSha256.ToLowerInvariant()) { throw 'Manifest digest rejected.' }
    $manifest = [Text.Encoding]::UTF8.GetString($manifestBytes) | ConvertFrom-Json
    Assert-BackendManifest $manifest
    foreach ($entry in $manifest.files) {
        $script:CurrentArtifact = [string]$entry.path
        $null = Assert-BackendLocalArtifact -RepositoryRoot $root -Entry $entry
    }
} catch {
    throw (Write-BackendSafeDiagnostic -Stage $script:CurrentStage -ErrorText $_.Exception.Message)
}
Write-Output "Manifest SHA-256: $manifestHash"

$session = $null
$tempRoot = $null
$assemblyPath = $null
$script:CurrentSubStage = $null
$script:CurrentArtifact = $null
$script:CurrentStage = 'WinSCP initialization'
try {
    foreach ($candidate in $config.winscpAssemblyCandidates) {
        $expanded = [Environment]::ExpandEnvironmentVariables([string]$candidate)
        if (Test-Path -LiteralPath $expanded -PathType Leaf) { $assemblyPath = (Resolve-Path -LiteralPath $expanded).Path; break }
    }
    if (-not $assemblyPath) { throw 'Configured assembly unavailable.' }
    Add-Type -Path $assemblyPath
} catch {
    throw (Write-BackendSafeDiagnostic -Stage $script:CurrentStage -ErrorText $_.Exception.Message)
}

$script:CurrentStage = 'DPAPI credential loading'
try {
    $credentialPath = [Environment]::ExpandEnvironmentVariables([string]$config.credentialPath)
    if (-not (Test-Path -LiteralPath $credentialPath -PathType Leaf)) { throw 'Credential file unavailable.' }
    $encrypted = [IO.File]::ReadAllText($credentialPath).Trim()
    if (-not $encrypted) { throw 'Credential file empty.' }
    try { $securePassword = ConvertTo-SecureString -String $encrypted }
    catch { throw 'DPAPI decryption failed.' }
} catch {
    throw (Write-BackendSafeDiagnostic -Stage $script:CurrentStage -ErrorText $_.Exception.Message)
}

try {
    $script:CurrentStage = 'WinSCP initialization'
    $sessionOptions = New-Object WinSCP.SessionOptions
    $sessionOptions.Protocol = [WinSCP.Protocol]::Ftp
    $sessionOptions.HostName = $config.host
    $sessionOptions.PortNumber = [int]$config.port
    $sessionOptions.UserName = $config.username
    $sessionOptions.FtpSecure = [WinSCP.FtpSecure]::Explicit
    $sessionOptions.FtpMode = [WinSCP.FtpMode]::Passive
    $sessionOptions.Timeout = [TimeSpan]::FromSeconds(45)
    $sessionOptions.SecurePassword = $securePassword

    New-Item -ItemType Directory -Path $logRoot -Force | Out-Null
    $session = New-Object WinSCP.Session
    $session.ReconnectTime = [TimeSpan]::FromSeconds(60)
    # WinSCP validates the FTPS server certificate using Windows trust. No certificate bypass is configured.
    $script:CurrentStage = 'FTPS connection'
    $session.Open($sessionOptions)
    Write-Output 'Stage passed: TLS certificate verification. Category: trusted_certificate.'
    Write-Output 'Stage passed: FTP authentication. Category: authenticated.'

    $script:CurrentStage = 'Remote root verification'
    if ($session.HomePath.TrimEnd('/') -cne '') { throw 'Virtual root verification failed.' }
    $virtualRootVerified = $true
    Write-Output 'Stage passed: Remote root verification. Category: expected_virtual_root.'

    $script:CurrentStage = 'Backend marker verification'
    $script:CurrentSubStage = 'ListDirectory(root)'
    $script:CurrentArtifact = $null
    $rootListing = Invoke-BackendRead { $session.ListDirectory('/') }
    $presentEntries = @($rootListing.Files | Where-Object { $_.Name -cnotin @('.', '..') } | ForEach-Object { [string]$_.Name })
    $vehicleRootEntries = @($rootListing.Files | Where-Object { $_.Name -ceq 'vehicle' })
    $createVehicleDirectory = $false
    if ($vehicleRootEntries.Count -gt 1) { throw 'Backend vehicle directory entry is ambiguous.' }
    if ($vehicleRootEntries.Count -eq 1) {
        $vehicleEntryKind = Get-BackendRemoteEntryKind -FileType ([string]$vehicleRootEntries[0].FileType)
        if ($vehicleEntryKind -ceq 'symbolic_link') { throw 'Backend vehicle directory is a symbolic link.' }
        if ($vehicleEntryKind -cne 'directory') { throw 'Backend vehicle directory entry has an unsupported type.' }
    } else {
        $createVehicleDirectory = $true
    }
    $tripRootEntries = @($rootListing.Files | Where-Object { $_.Name -ceq 'trip' })
    $createTripDirectory = $false
    if ($tripRootEntries.Count -gt 1) { throw 'Backend trip directory entry is ambiguous.' }
    if ($tripRootEntries.Count -eq 1) {
        $tripEntryKind = Get-BackendRemoteEntryKind -FileType ([string]$tripRootEntries[0].FileType)
        if ($tripEntryKind -ceq 'symbolic_link') { throw 'Backend trip directory is a symbolic link.' }
        if ($tripEntryKind -cne 'directory') { throw 'Backend trip directory entry has an unsupported type.' }
    } else {
        $createTripDirectory = $true
    }
    $bookingRootEntries = @($rootListing.Files | Where-Object { $_.Name -ceq 'booking' })
    $createBookingDirectory = $false
    if ($bookingRootEntries.Count -gt 1) { throw 'Backend booking directory entry is ambiguous.' }
    if ($bookingRootEntries.Count -eq 1) {
        $bookingEntryKind = Get-BackendRemoteEntryKind -FileType ([string]$bookingRootEntries[0].FileType)
        if ($bookingEntryKind -ceq 'symbolic_link') { throw 'Backend booking directory is a symbolic link.' }
        if ($bookingEntryKind -cne 'directory') { throw 'Backend booking directory entry has an unsupported type.' }
    } else {
        $createBookingDirectory = $true
    }
    $opAccessRootEntries = @($rootListing.Files | Where-Object { $_.Name -ceq 'op-access' })
    $createOpAccessDirectory = $false
    if ($opAccessRootEntries.Count -gt 1) { throw 'Backend op-access directory entry is ambiguous.' }
    if ($opAccessRootEntries.Count -eq 1) {
        $opAccessEntryKind = Get-BackendRemoteEntryKind -FileType ([string]$opAccessRootEntries[0].FileType)
        if ($opAccessEntryKind -ceq 'symbolic_link') { throw 'Backend op-access directory is a symbolic link.' }
        if ($opAccessEntryKind -cne 'directory') { throw 'Backend op-access directory entry has an unsupported type.' }
    } else {
        $createOpAccessDirectory = $true
    }
    $vehicleInspectionRootEntries = @($rootListing.Files | Where-Object { $_.Name -ceq 'vehicle-inspection' })
    $createVehicleInspectionDirectory = $false
    if ($vehicleInspectionRootEntries.Count -gt 1) { throw 'Backend vehicle-inspection directory entry is ambiguous.' }
    if ($vehicleInspectionRootEntries.Count -eq 1) {
        $vehicleInspectionEntryKind = Get-BackendRemoteEntryKind -FileType ([string]$vehicleInspectionRootEntries[0].FileType)
        if ($vehicleInspectionEntryKind -ceq 'symbolic_link') { throw 'Backend vehicle-inspection directory is a symbolic link.' }
        if ($vehicleInspectionEntryKind -cne 'directory') { throw 'Backend vehicle-inspection directory entry has an unsupported type.' }
    } else {
        $createVehicleInspectionDirectory = $true
    }
    $employeeRootEntries = @($rootListing.Files | Where-Object { $_.Name -ceq 'employee' })
    $createEmployeeDirectory = $false
    if ($employeeRootEntries.Count -gt 1) { throw 'Backend employee directory entry is ambiguous.' }
    if ($employeeRootEntries.Count -eq 1) {
        $employeeEntryKind = Get-BackendRemoteEntryKind -FileType ([string]$employeeRootEntries[0].FileType)
        if ($employeeEntryKind -ceq 'symbolic_link') { throw 'Backend employee directory is a symbolic link.' }
        if ($employeeEntryKind -cne 'directory') { throw 'Backend employee directory entry has an unsupported type.' }
    } else {
        $createEmployeeDirectory = $true
    }
    $checkinRootEntries = @($rootListing.Files | Where-Object { $_.Name -ceq 'checkin' })
    $createCheckinDirectory = $false
    if ($checkinRootEntries.Count -gt 1) { throw 'Backend checkin directory entry is ambiguous.' }
    if ($checkinRootEntries.Count -eq 1) {
        $checkinEntryKind = Get-BackendRemoteEntryKind -FileType ([string]$checkinRootEntries[0].FileType)
        if ($checkinEntryKind -ceq 'symbolic_link') { throw 'Backend checkin directory is a symbolic link.' }
        if ($checkinEntryKind -cne 'directory') { throw 'Backend checkin directory entry has an unsupported type.' }
    } else {
        $createCheckinDirectory = $true
    }
    $paymentRequestRootEntries = @($rootListing.Files | Where-Object { $_.Name -ceq 'payment-request' })
    $createPaymentRequestDirectory = $false
    if ($paymentRequestRootEntries.Count -gt 1) { throw 'Backend payment-request directory entry is ambiguous.' }
    if ($paymentRequestRootEntries.Count -eq 1) {
        $paymentRequestEntryKind = Get-BackendRemoteEntryKind -FileType ([string]$paymentRequestRootEntries[0].FileType)
        if ($paymentRequestEntryKind -ceq 'symbolic_link') { throw 'Backend payment-request directory is a symbolic link.' }
        if ($paymentRequestEntryKind -cne 'directory') { throw 'Backend payment-request directory entry has an unsupported type.' }
    } else {
        $createPaymentRequestDirectory = $true
    }
    $paymentDashboardRootEntries = @($rootListing.Files | Where-Object { $_.Name -ceq 'payment-dashboard' })
    $createPaymentDashboardDirectory = $false
    if ($paymentDashboardRootEntries.Count -gt 1) { throw 'Backend payment-dashboard directory entry is ambiguous.' }
    if ($paymentDashboardRootEntries.Count -eq 1) {
        $paymentDashboardEntryKind = Get-BackendRemoteEntryKind -FileType ([string]$paymentDashboardRootEntries[0].FileType)
        if ($paymentDashboardEntryKind -ceq 'symbolic_link') { throw 'Backend payment-dashboard directory is a symbolic link.' }
        if ($paymentDashboardEntryKind -cne 'directory') { throw 'Backend payment-dashboard directory entry has an unsupported type.' }
    } else {
        $createPaymentDashboardDirectory = $true
    }
    foreach ($marker in $config.rootMarkers) {
        $script:CurrentSubStage = 'FileExists(root_marker)'
        $script:CurrentArtifact = if ($marker -in @('objects/AccountProfileLookup.php', 'objects/UserSignatureEndpoint.php')) { [string]$marker } else { $null }
        if (-not (Invoke-BackendRead { $session.FileExists('/' + [string]$marker) })) { throw 'Backend marker missing.' }
        $presentEntries += [string]$marker
    }
    foreach ($marker in $config.forbiddenRootMarkers) {
        $script:CurrentSubStage = 'FileExists(root_marker)'
        $script:CurrentArtifact = $null
        if (Invoke-BackendRead { $session.FileExists('/' + [string]$marker) }) { $presentEntries += [string]$marker }
    }
    if (-not (Test-BackendRootMarkerPolicy -PresentEntries $presentEntries)) { throw 'Backend root marker policy rejected the remote structure.' }
    $backendMarkersVerified = $true
    Write-Output 'Stage passed: Backend marker verification. Category: backend_root_confirmed.'

    if ($TestConnection) {
        Write-Output 'Read-only FTPS preflight passed: explicit TLS, trusted certificate validation, virtual root, Backend markers.'
        return
    }

    $transfer = New-Object WinSCP.TransferOptions
    $transfer.TransferMode = [WinSCP.TransferMode]::Binary
    $script:CurrentStage = 'Remote file access'
    $script:CurrentSubStage = 'TemporaryDirectoryInitialization'
    $script:CurrentArtifact = $null
    $tempRoot = New-BackendPrivateTempDirectory
    $script:CurrentSubStage = 'ListDirectory(objects)'
    $plan = @()
    $existing = @{}
    $missingParents = @()
    $batchIndex = 0
    foreach ($entry in $manifest.files) {

        $batchIndex++
        $script:CurrentStage = 'Artifact validation'
        $script:CurrentSubStage = $null
        $script:CurrentArtifact = [string]$entry.path
        $local = Assert-BackendLocalArtifact -RepositoryRoot $root -Entry $entry
        $script:CurrentStage = 'Remote file access'
        $script:CurrentSubStage = 'RemotePathConstruction'
        $remote = Join-BackendRemotePath -RemoteRoot $config.remoteRoot -RelativePath $entry.path
        $remoteParent = Split-Path -Parent $entry.path
        $remoteDirectory = Join-BackendRemoteDirectory -RemoteRoot $config.remoteRoot -RelativePath $remoteParent
        $leaf = Split-Path -Leaf $entry.path
        $script:CurrentSubStage = 'RemoteParentVerification'
        if ($remoteParent -cnotin $presentEntries) {
            if (Test-BackendPlannedRemoteParent -RelativeParent $remoteParent -VehicleRootEntryCount $vehicleRootEntries.Count -TripRootEntryCount $tripRootEntries.Count -BookingRootEntryCount $bookingRootEntries.Count -OpAccessRootEntryCount $opAccessRootEntries.Count -EmployeeRootEntryCount $employeeRootEntries.Count -CheckinRootEntryCount $checkinRootEntries.Count -PaymentRequestRootEntryCount $paymentRequestRootEntries.Count -PaymentDashboardRootEntryCount $paymentDashboardRootEntries.Count -VehicleInspectionRootEntryCount $vehicleInspectionRootEntries.Count -VirtualRootVerified $virtualRootVerified -BackendMarkersVerified $backendMarkersVerified) {
                $existing[$entry.path] = $false
                $plan += [pscustomobject]@{ path = $entry.path; action = ('upload after create /' + $remoteParent); localSha256 = $entry.sha256; remoteSha256 = $null }
                continue
            }
            $existing[$entry.path] = $false
            $missingParents += [string]$entry.path
            $plan += [pscustomobject]@{ path = $entry.path; action = 'blocked: parent directory missing'; localSha256 = $entry.sha256; remoteSha256 = $null }
            continue
        }
        $script:CurrentSubStage = 'FileExists(artifact)'
        $exists = Invoke-BackendRead { $session.FileExists($remote) }
        if (-not $exists) {
            $exists = $false
            $existing[$entry.path] = $false
            $plan += [pscustomobject]@{ path = $entry.path; action = 'upload'; localSha256 = $entry.sha256; remoteSha256 = $null }
            continue
        }
        $script:CurrentSubStage = 'GetFileInfo(artifact)'
        $remoteInfo = Invoke-BackendRead { $session.GetFileInfo($remote) }
        $script:CurrentSubStage = 'RemoteEntryTypeValidation'
        $entryKind = Get-BackendRemoteEntryKind -FileType ([string]$remoteInfo.FileType)
        if ($entryKind -ceq 'symbolic_link') { throw 'Remote artifact is a symbolic link.' }
        if ($entryKind -ceq 'directory') { throw 'Remote artifact resolves to a directory.' }
        if ($entryKind -cne 'file') { throw 'Remote artifact type is unsupported.' }
        if ([long]$remoteInfo.Length -lt 0) { $script:CurrentSubStage = 'DownloadedSizeVerification'; throw 'Remote artifact size is unavailable.' }
        $existing[$entry.path] = $exists
        $remoteHash = $null
        if ($exists) {
            $script:CurrentSubStage = 'GetFiles(download_for_hash)'
            $download = Join-Path $tempRoot $leaf
            if (-not (Test-BackendTempPath -Path (Split-Path -Parent $download) -ExpectedTempRoot ([IO.Path]::GetTempPath()))) { throw 'Download target escaped the secured temporary directory.' }
            Invoke-BackendRead { $session.GetFiles($remote, $download, $false, $transfer).Check() }
            $downloadItem = Get-Item -LiteralPath $download -Force
            if ($downloadItem.PSIsContainer -or ($downloadItem.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Downloaded artifact type rejected.' }
            $script:CurrentSubStage = 'DownloadedSizeVerification'
            if (-not (Test-BackendDownloadedFileSize -DownloadedLength ([long]$downloadItem.Length) -RemoteListingLength ([long]$remoteInfo.Length))) { throw 'Downloaded artifact size differs from remote listing.' }
            $script:CurrentSubStage = 'LocalSHA256'
            $remoteHash = (Get-FileHash -LiteralPath $download -Algorithm SHA256).Hash.ToLowerInvariant()
            Remove-Item -LiteralPath $download -Force
        }
        $plan += [pscustomobject]@{ path = $entry.path; action = $(if ($exists) { 'backup then overwrite' } else { 'upload' }); localSha256 = $entry.sha256; remoteSha256 = $remoteHash }
    }
    if ($createVehicleDirectory) {
        Write-Output 'Planned remote directory operation: create /vehicle inside the verified Backend virtual root.'
    } else {
        Write-Output 'Remote directory operation: /vehicle already exists as a directory; no creation needed.'
    }
    Write-Output 'Backend deployment plan (upload order):'
    $plan | Select-Object path, action, localSha256, remoteSha256 | ConvertTo-Json -Depth 4 | Write-Output
    $preflightPath = Join-Path $logRoot "preflight-$run.json"
    if (Test-Path -LiteralPath $preflightPath) { throw 'Unique preflight report path collision.' }
    $preflightRecord = [ordered]@{
        application = $manifest.application
        release = $manifest.release
        manifestSha256 = $manifestHash
        capturedUtc = (Get-Date).ToUniversalTime().ToString('o')
        status = $(if ($missingParents.Count -gt 0) { 'blocked' } else { 'read_only_dry_run_passed' })
        directories = @([pscustomobject]@{ path = '/vehicle'; action = $(if ($createVehicleDirectory) { 'create after production approval' } else { 'already exists; no operation' }) }; [pscustomobject]@{ path = '/trip'; action = $(if ($createTripDirectory) { 'create after production approval' } else { 'already exists; no operation' }) }; [pscustomobject]@{ path = '/booking'; action = $(if ($createBookingDirectory) { 'create after production approval' } else { 'already exists; no operation' }) }; [pscustomobject]@{ path = '/op-access'; action = $(if ($createOpAccessDirectory) { 'create after production approval' } else { 'already exists; no operation' }) }; [pscustomobject]@{ path = '/vehicle-inspection'; action = $(if ($createVehicleInspectionDirectory) { 'create after production approval' } else { 'already exists; no operation' }) }; [pscustomobject]@{ path = '/employee'; action = $(if ($createEmployeeDirectory) { 'create after production approval' } else { 'already exists; no operation' }) }; [pscustomobject]@{ path = '/checkin'; action = $(if ($createCheckinDirectory) { 'create after production approval' } else { 'already exists; no operation' }) }; [pscustomobject]@{ path = '/payment-request'; action = $(if ($createPaymentRequestDirectory) { 'create after production approval' } else { 'already exists; no operation' }) }; [pscustomobject]@{ path = '/payment-dashboard'; action = $(if ($createPaymentDashboardDirectory) { 'create after production approval' } else { 'already exists; no operation' }) })
        files = @($plan)
    }
    [IO.File]::WriteAllText($preflightPath, ((ConvertTo-Json -InputObject $preflightRecord -Depth 8) + [Environment]::NewLine), (New-Object System.Text.UTF8Encoding($false)))
    Write-Output ("Read-only preflight report saved: {0}" -f $preflightPath.Substring($root.Length + 1).Replace('\','/'))
    if ($missingParents.Count -gt 0) {
        $script:CurrentStage = 'Remote file access'
        $script:CurrentSubStage = 'RemoteParentVerification'
        $script:CurrentArtifact = [string]$missingParents[0]
        throw 'One or more approved artifact parent directories are missing from the verified Backend root listing.'
    }
    if (-not $Deploy) { Write-Output 'Dry run complete. No remote files were modified.'; return }

    $backupRoot = Join-Path (Join-Path $root $config.backupDirectory) $run
    New-Item -ItemType Directory -Path $backupRoot -Force | Out-Null
    $batchIndex = 0
    foreach ($entry in $manifest.files) {

        $batchIndex++
        if ($existing[$entry.path]) {
            $backup = Join-Path $backupRoot $entry.path.Replace('/', '\')
            New-Item -ItemType Directory -Path (Split-Path -Parent $backup) -Force | Out-Null
            Invoke-BackendRead { $session.GetFiles((Join-BackendRemotePath '/' $entry.path), $backup, $false, $transfer).Check() }
            if ((Get-FileHash -LiteralPath $backup -Algorithm SHA256).Hash.ToLowerInvariant() -cne $plan.Where({ $_.path -ceq $entry.path }).remoteSha256) { throw 'Remote artifact backup did not match the preflight SHA-256.' }
        }
    }
    $written = @()
    try {
        if ($createVehicleDirectory) {
            $script:CurrentSubStage = 'CreateDirectory(/vehicle)'
            $script:CurrentArtifact = $null
            if (-not $virtualRootVerified -or -not $backendMarkersVerified -or $vehicleRootEntries.Count -ne 0) { throw 'Backend vehicle directory creation gate rejected the remote state.' }
            $session.CreateDirectory('/vehicle')
        }
        if ($createTripDirectory) {
            $script:CurrentSubStage = 'CreateDirectory(/trip)'
            $script:CurrentArtifact = $null
            if (-not $virtualRootVerified -or -not $backendMarkersVerified -or $tripRootEntries.Count -ne 0) { throw 'Backend trip directory creation gate rejected the remote state.' }
            $session.CreateDirectory('/trip')
        }
        if ($createBookingDirectory) {
            $script:CurrentSubStage = 'CreateDirectory(/booking)'
            $script:CurrentArtifact = $null
            if (-not $virtualRootVerified -or -not $backendMarkersVerified -or $bookingRootEntries.Count -ne 0) { throw 'Backend booking directory creation gate rejected the remote state.' }
            $session.CreateDirectory('/booking')
        }
        if ($createOpAccessDirectory) {
            $script:CurrentSubStage = 'CreateDirectory(/op-access)'
            $script:CurrentArtifact = $null
            if (-not $virtualRootVerified -or -not $backendMarkersVerified -or $opAccessRootEntries.Count -ne 0) { throw 'Backend op-access directory creation gate rejected the remote state.' }
            $session.CreateDirectory('/op-access')
        }
        if ($createVehicleInspectionDirectory) {
            $script:CurrentSubStage = 'CreateDirectory(/vehicle-inspection)'
            $script:CurrentArtifact = $null
            if (-not $virtualRootVerified -or -not $backendMarkersVerified -or $vehicleInspectionRootEntries.Count -ne 0) { throw 'Backend vehicle-inspection directory creation gate rejected the remote state.' }
            $session.CreateDirectory('/vehicle-inspection')
        }
        if ($createEmployeeDirectory) {
            $script:CurrentSubStage = 'CreateDirectory(/employee)'
            $script:CurrentArtifact = $null
            if (-not $virtualRootVerified -or -not $backendMarkersVerified -or $employeeRootEntries.Count -ne 0) { throw 'Backend employee directory creation gate rejected the remote state.' }
            $session.CreateDirectory('/employee')
        }
        if ($createCheckinDirectory) {
            $script:CurrentSubStage = 'CreateDirectory(/checkin)'
            $script:CurrentArtifact = $null
            if (-not $virtualRootVerified -or -not $backendMarkersVerified -or $checkinRootEntries.Count -ne 0) { throw 'Backend checkin directory creation gate rejected the remote state.' }
            $session.CreateDirectory('/checkin')
        }
        if ($createPaymentRequestDirectory) {
            $script:CurrentSubStage = 'CreateDirectory(/payment-request)'
            $script:CurrentArtifact = $null
            if (-not $virtualRootVerified -or -not $backendMarkersVerified -or $paymentRequestRootEntries.Count -ne 0) { throw 'Backend payment-request directory creation gate rejected the remote state.' }
            $session.CreateDirectory('/payment-request')
        }
        if ($createPaymentDashboardDirectory) {
            $script:CurrentSubStage = 'CreateDirectory(/payment-dashboard)'
            $script:CurrentArtifact = $null
            if (-not $virtualRootVerified -or -not $backendMarkersVerified -or $paymentDashboardRootEntries.Count -ne 0) { throw 'Backend payment-dashboard directory creation gate rejected the remote state.' }
            $session.CreateDirectory('/payment-dashboard')
        }
        foreach ($entry in @($manifest.files | Sort-Object uploadOrder)) {

        $batchIndex++
            $local = Assert-BackendLocalArtifact -RepositoryRoot $root -Entry $entry
            $written += $entry
            $session.PutFiles($local, (Join-BackendRemotePath '/' $entry.path), $false, $transfer).Check()
        }
    } catch {
        $rollbackFailures = @()
        $remainingNewFiles = @()
        foreach ($entry in @($written | Sort-Object rollbackOrder)) {
            if (-not $existing[$entry.path]) { $remainingNewFiles += $entry.path; continue }
            try {
                $backup = Join-Path $backupRoot $entry.path.Replace('/', '\')
                $remote = Join-BackendRemotePath '/' $entry.path
                $session.PutFiles($backup, $remote, $false, $transfer).Check()
                $verification = Join-Path $tempRoot ('restore-' + [Guid]::NewGuid().ToString('N'))
                Invoke-BackendRead { $session.GetFiles($remote, $verification, $false, $transfer).Check() }
                if ((Get-FileHash -LiteralPath $verification -Algorithm SHA256).Hash -cne (Get-FileHash -LiteralPath $backup -Algorithm SHA256).Hash) { throw 'Restore hash mismatch.' }
            } catch { $rollbackFailures += $entry.path }
        }
        [IO.File]::WriteAllText((Join-Path $logRoot "rollback-$run.json"), (ConvertTo-Json -Depth 5 -InputObject @{ failedRestores = @($rollbackFailures); remainingNewFiles = @($remainingNewFiles) }))
        Write-Warning ('Rollback failed restores: ' + ($rollbackFailures -join ', ') + '; new files remaining: ' + ($remainingNewFiles -join ', '))
        throw 'Upload failed; completed writes were rolled back in reverse dependency order where a prior file existed.'
    }
    Write-Output "Deployment completed. Protected local backups: $backupRoot"
} catch {
    $diagnostic = Write-BackendSafeDiagnostic -Stage $script:CurrentStage -ErrorText $_.Exception.Message
    throw $diagnostic
} finally {
    if ($session) { $session.Dispose() }
    if ($tempRoot -and (Test-Path -LiteralPath $tempRoot)) { try { Remove-BackendPrivateTempDirectory -Path $tempRoot } catch { Write-Warning 'Secured temporary directory cleanup failed; inspect only the generated backend-deploy-* directory under the Windows temp root.' } }
}
