Set-StrictMode -Version Latest

$script:Expected = [ordered]@{
    host = 'kpattgroup.com'; protocol = 'ExplicitTls'; port = 21
    username = 'dev-kpatt-backend@kpattgroup.com'; remoteRoot = '/'
    physicalRoot = '/home/kpattgroup/domains/kpattgroup.com/newerp_backend/'
    credentialPath = '%LOCALAPPDATA%\KPATT-Deploy\backend.credential'
}
$script:Release = 'safeop-step07-20261210'
$script:Allowed = @(
    'objects/PhpCompatibility.php',
    'objects/Permission.php',
    'objects/VerifiedMicrosoftIdentity.php',
    'objects/ErpUserPrincipal.php',
    'objects/RoleAuthorizationPolicy.php',
    'objects/AccountProfileLookup.php',
    'objects/StandaloneAuthConfig.php',
    'objects/StandaloneAuthenticationService.php',
    'objects/StandalonePrincipalResolver.php',
    'config/bootstrap.php',
    'config/auth.php',
    'config/erp_api.php',
    'config/microsoft_auth.php',
    'config/standalone_auth.php',
    'config/core.php',
    'config/use_local_profile_session.php',
    'config/database_config.php',
    'config/erp_database.php',
    'config/authorization.php',
    'config/driver_files.php',
    'config/signature_storage.php',
    'objects/AuthSession.php',
    'objects/AuthRequestSecurity.php',
    'objects/LocalMicrosoftProfileSession.php',
    'objects/MicrosoftJwksProvider.php',
    'objects/MicrosoftIdTokenValidator.php',
    'objects/MicrosoftProfileExchange.php',
    'objects/DriverApiErrorLogger.php',
    'objects/DriverRelatedData.php',
    'objects/DriverFieldPolicy.php',
    'objects/Driver.php',
    'objects/DriverFileAccessPolicy.php',
    'objects/DriverFileLocalIdentityPolicy.php',
    'objects/DriverFileRequest.php',
    'objects/ErpFileClient.php',
    'objects/DriverFileResponseSender.php',
    'objects/DriverFileEndpoint.php',
    'objects/VehicleExpiryPolicy.php',
    'objects/VehicleCustomerLookup.php',
    'objects/VehicleInformationRepository.php',
    'objects/VehicleSearchCriteria.php',
    'objects/UserSignatureFileStorage.php',
    'objects/UserSignatureRepository.php',
    'objects/UserSignatureRequest.php',
    'objects/UserSignatureEndpoint.php',
    'middleware/require_driver_read_permission.php',
    'middleware/require_driver_file_access.php',
    'middleware/require_vehicle_read_permission.php',
    'auth/challenge.php',
    'auth/microsoft-login.php',
    'auth/microsoft-profile-exchange.php',
    'account/profile.php',
    'account/logout.php',
    'user/signature.php',
    'driver/read.php',
    'driver/get.php',
    'driver/export.php',
    'vehicle/read.php',
    'vehicle/filters.php',
    'config/api_routes.php'
)
$script:AllowedParentDirectories = @('account', 'auth', 'config', 'driver', 'middleware', 'objects', 'user', 'vehicle', 'trip', 'booking', 'op-access', 'vehicle-inspection', 'employee', 'checkin', 'payment-request', 'payment-dashboard')
$script:ExpectedRootMarkers = @('production_api.php', 'composer.json', 'config/api_routes.php', 'objects/ApiRouteDispatcher.php', 'objects/AccountProfileLookup.php', 'objects/UserSignatureEndpoint.php')
$script:ExpectedForbiddenRootMarkers = @('index.html', 'static')

function Assert-BackendDeployConfig {
    param([Parameter(Mandatory = $true)]$Config)
    foreach ($name in $script:Expected.Keys) {
        if ([string]$Config.$name -cne [string]$script:Expected[$name]) { throw 'Backend deployment target configuration is not the fixed approved target.' }
    }
    if (@($Config.rootMarkers) -join '|' -cne ($script:ExpectedRootMarkers -join '|') -or
        @($Config.forbiddenRootMarkers) -join '|' -cne ($script:ExpectedForbiddenRootMarkers -join '|') -or
        $Config.backupDirectory -cne 'deployment-backups/backend' -or $Config.logDirectory -cne 'deployment-logs/backend') {
        throw 'Backend deployment safety configuration was changed.'
    }
}

function Test-BackendRootMarkerPolicy {
    param([Parameter(Mandatory = $true)][string[]]$PresentEntries)
    foreach ($marker in $script:ExpectedRootMarkers) {
        if ($marker -notin $PresentEntries) { return $false }
    }
    foreach ($marker in $script:ExpectedForbiddenRootMarkers) {
        if ($marker -in $PresentEntries) { return $false }
    }
    return $true
}

function Test-BackendArtifactPath {
    param([AllowEmptyString()][string]$Path)
    if ($Path -cnotin $script:Allowed -or $Path.Contains('\') -or $Path -match '[\x00-\x1f]' -or $Path -match '(^|/)\.{1,2}(/|$)' -or $Path.Contains('//')) { return $false }
    if ($Path -match '(?i)(^|/)(?:\.env(?:\..*)?|\.htaccess|vendor|jwks-cache|database|tests|credentials?|api-bridge|legacy-erp|driver-support|frontend)(/|$|\.)') { return $false }
    return $true
}

function Get-BackendReadFailureCategory {
    param([AllowEmptyString()][string]$ErrorText)
    if ($ErrorText -match '(?i)certificate|TLS.*(?:fail|error)|SSL.*(?:fail|error)|trust') { return 'certificate_or_tls_failed' }
    if ($ErrorText -match '(?i)permission|access denied|forbidden') { return 'remote_access_denied' }
    if ($ErrorText -match '(?i)(?<!\d)530(?!\d)|authentication failed|login incorrect') { return 'authentication_rejected' }
    if ($ErrorText -match '(?i)(?<!\d)550(?!\d)') { return 'remote_file_unavailable' }
    if ($ErrorText -match '(?i)(?<!\d)425(?!\d)') { return 'data_connection_unavailable' }
    if ($ErrorText -match '(?i)(?<!\d)(421|426)(?!\d)|connection.*(?:closed|reset|lost|aborted)|disconnected|not connected|server.*closed') { return 'connection_interrupted' }
    if ($ErrorText -match '(?i)timeout|timed out') { return 'connection_timeout' }
    return 'remote_file_query_failed'
}

function Assert-BackendManifest {
    param([Parameter(Mandatory = $true)]$Manifest)
    if ($Manifest.release -ceq 'newerp-vehicle-driver-code-20261221') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-vehicle-driver-code-20261221.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '59D32B1424C95BC8F25734649303CA142C9D0C8F21076B0E4198166ADF8703F0') { throw 'Pinned vehicle driver code manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Vehicle driver code manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-blank-fields-20261222') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-blank-fields-20261222.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'C7A838C292E76C5323E9AF061B9E96C2FE1D80922596CDED408F0AFCDC369594') { throw 'Pinned blank fields manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Blank fields manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-maintenance-license-others-20261224') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-maintenance-license-others-20261224.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '31EBE1862ED3FB160D8D1A4884070EF6F490E14C72CA08EE546DBA0F2B1CEA49') { throw 'Pinned maintenance licence/others manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Maintenance licence/others manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-trip-edit-code-20270102') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-trip-edit-code-20270102.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'F38E2563FEDB9CF3B8A10DC4887656CFA37C0ABD394F3E66666BBA62426EF05C') { throw 'Pinned trip edit code manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Trip edit code manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-trip-submit-20270101') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-trip-submit-20270101.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'A655A2451DC953931EFD1A2DB6A7FC71A176F90F9BF542B46D676B56F0E2EF98') { throw 'Pinned trip submit manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Trip submit manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-trip-compare-vehicles-20270101') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-trip-compare-vehicles-20270101.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '3567D03094B69A518F1A60FDB68C47F82EEAAE5B88663B6DECA390F48218A87D') { throw 'Pinned trip compare vehicles manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Trip compare vehicles manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-readiness-adminit-20261230') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-readiness-adminit-20261230.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '06C73F42C1E8F7DC0563018BC294F082B370E66C2C881C09E5578A33E0B2FC04') { throw 'Pinned readiness adminit manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Readiness adminit manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-signatures-20261230') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-signatures-20261230.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '4D069F6CFC04499F7E755A258C3FA79A21A850FD97D9B8E29AD4CCCC345C4969') { throw 'Pinned signatures manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Signatures manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-payee-one-row-20261229') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-payee-one-row-20261229.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'F4BF2F4ADAE28EDC8DECDB5A8EF7A0D4E3B7B2F14006719D20E527B5E9FAC888') { throw 'Pinned payee one row manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Payee one row manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-payment-tax-20261229') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-payment-tax-20261229.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'F82772DFF296C3FE47E3DDFEC77E78B0C46D009091D0A827B2D755D0347B676C') { throw 'Pinned payment tax manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Payment tax manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-extra-code-3-20261229') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-extra-code-3-20261229.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '489869C52421442D8283CD21135BD3A89DC36598B26C9F71C84BCDE3468D6E06') { throw 'Pinned extra code manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Extra code manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-skip-head-20261229') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-skip-head-20261229.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '27B61633DB3C4A5ECF7B5E5A7866032AF151212DD90CB3FA2F1BDB456E4E56AB') { throw 'Pinned skip head manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Skip head manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-arrange-compare-20261229') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-arrange-compare-20261229.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'E454D1820FAC86D2B7DD2490A4153ECFCD42E5BBBE99D07E9FB22AED5A6E3A33') { throw 'Pinned arrange compare manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Arrange compare manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-payment-report-20261229') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-payment-report-20261229.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '45048478E222C9246AF05EFEFF36D3A007513CE3EE8757BD24A586DA6B4D045B') { throw 'Pinned payment report manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Payment report manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-payment-request-head-step-20261228') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-payment-request-head-step-20261228.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'FCD6042473FC8192E1A5849B809B53CD5BEDC9135C7EA62B531B2825D8B72DCE') { throw 'Pinned payment request head step manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Payment request head step manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-adminit-payee-read-20261228') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-adminit-payee-read-20261228.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '60403E30205E6C72D7416E79A04AD606CFC4A74910D69DF4329B2D7D9548B053') { throw 'Pinned AdminIT payee read manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'AdminIT payee read manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-account-database-20261228') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-account-database-20261228.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '31E8EF66B382D67CADF7E24015CC27F4DCDE53DC72FD95BEBD2D26EBFED6B7A8') { throw 'Pinned account database manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Account database manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-extra-payment-slip-20261228') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-extra-payment-slip-20261228.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'CFF175A7F58726929E3DC7CD367D031E098D24727B276F412E2EB0A105B38F95') { throw 'Pinned extra payment slip manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Extra payment slip manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-fuel-confirm-20261228') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-fuel-confirm-20261228.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '1738CD16C43D1BCA42B71FD7509D0E48A46FE98D909B210A2DA70E768537D5B8') { throw 'Pinned fuel confirm manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Fuel confirm manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-extra-numbers-20261228') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-extra-numbers-20261228.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '374A72A993FFA5D01E923AE4D733A1783C40CA90222DC8DF6629F69D0E696CCA') { throw 'Pinned extra numbers manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Extra numbers manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-payment-dashboard-20261227') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-payment-dashboard-20261227.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '696AA116EA4FB3289027C93DE0B38A36932A2501E87B7BEB80AD763374F42C6E') { throw 'Pinned payment dashboard manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Payment dashboard manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-payment-request-20261227') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-payment-request-20261227.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '3370E4C3B7DF5D90267D408CDA0D6BB5B4DC19EDB9D5DB3CB1C535C1BC8CA3E8') { throw 'Pinned payment request manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Payment request manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-addition-evidence-20261227') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-addition-evidence-20261227.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'C59313DCF96344B08CE3153B4C8F91DA5F2B0808CFEECADE62F1383F7C14132B') { throw 'Pinned addition evidence manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Addition evidence manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-fuel-conduct-100-20261225') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-fuel-conduct-100-20261225.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'D056E6D2B9B791B5AE49951CA63F4588350F9972945261E7905FB066BFE40A22') { throw 'Pinned fuel + conduct-100 manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Fuel + conduct-100 manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-trip-billing-confirm-20261224') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-trip-billing-confirm-20261224.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'EFC68BAD31EBD6C58C0C47024B5508ACCBB05BD51EB9F2DA4088D98942DC79B6') { throw 'Pinned trip billing confirm manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Trip billing confirm manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-inspection-detail-vehicle-20261224') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-inspection-detail-vehicle-20261224.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'F6E1B973A24FB74B0AB608C4DDF4B869E474653E8CF72F7A7531F3E83DFE4C72') { throw 'Pinned inspection detail vehicle manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Inspection detail vehicle manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-checkin-check-remark-20261224') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-checkin-check-remark-20261224.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '96410EFCDE8542E16695AB57D3F2E4DF3DDB2AE7C6194FDC973E2A67388FC2AA') { throw 'Pinned check-in check remark manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Check-in check remark manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-license-checkin-edit-20261224') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-license-checkin-edit-20261224.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'CF4B7D0D74A778F939C8945A1F926D51035C7572DB606A0B078DB9540B2544D4') { throw 'Pinned licence + check-in edit manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Licence + check-in edit manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-op-access-blank-users-20261224') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-op-access-blank-users-20261224.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '9649C7AD4110CD259342B0CB8F8D39CE02C2D60AB972268583C88330A0DD7F08') { throw 'Pinned OP access blank users manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'OP access blank users manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-maintenance-registration-20261224') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-maintenance-registration-20261224.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'C266267836F6DAECEA8D1D492F6E36304AF098880AADEC901CA5D554B632AFD4') { throw 'Pinned maintenance registration manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Maintenance registration manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-checkin-sharing-20261223') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-checkin-sharing-20261223.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '6CFCF79380C757C22616A3458C6CE0FF82432DC501B545C62C53ABAFEC3D85BF') { throw 'Pinned check-in sharing manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Check-in sharing manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-gps-admin-vehicle-api-20261223') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-gps-admin-vehicle-api-20261223.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '333877F168E11BA351A49D8BCF9B8B2CF926BD440E25A452AEF2D6710B2AEFEC') { throw 'Pinned GPS admin vehicle API manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'GPS admin vehicle API manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-kpn-code-series-20261223') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-kpn-code-series-20261223.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '058952921303F04589EB0CB1F523017D4AD45063335A39CA05D8EE4221F4C7D1') { throw 'Pinned KPN code series manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'KPN code series manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-optional-reason-20261222') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-optional-reason-20261222.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '3CC7E3BF3934E80BCFBF76CACE704D2D3FA6217F8B28E58868E35D97189EB925') { throw 'Pinned optional reason manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Optional reason manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-driver-resign-20261222') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-driver-resign-20261222.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'F33E77673AB59D491F51329F0CF66F9168DD3BA25A358ACEDCEF8ED30BBF21C4') { throw 'Pinned driver resign manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Driver resign manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-combined-20261222') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-combined-20261222.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '0609F95446B99B8E59AD1CD9D5E3D5FD1CC0F1395FB21DCB4B23C1EAE3D234AF') { throw 'Pinned combined release manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Combined release manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-admin-delete-20261222') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-admin-delete-20261222.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '81D73A6A7CBF8ECA1B513CF61D4FE22FBE183EE395DE5B545C39891FB7F7E203') { throw 'Pinned admin delete manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Admin delete manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-blank-dates-20261222') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-blank-dates-20261222.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '56E4A2F8D1A5FFE8E93FE9D0E0F8C6D7814A926572F4C505DF0039605F3AB56C') { throw 'Pinned blank fields manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Blank fields manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-vehicle-customer-clear-20261222') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-vehicle-customer-clear-20261222.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'C0633D3B0B0D92237D9F8A6A43B129B13B6C065127843ABB4054C068B146DB74') { throw 'Pinned vehicle customer clear manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Vehicle customer clear manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-pdf-scan-check-20261221') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-pdf-scan-check-20261221.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'F01179F5DC16E239C51115C96F835B1949A5B1AC3788352E3B8D692C12501BE6') { throw 'Pinned PDF scan check manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'PDF scan check manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-session-lock-20261221') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-session-lock-20261221.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '90D4F4F6720F4FBD48502F53181A65A524BDA8A17C4AE1E4E10B12D8D878A4A5') { throw 'Pinned session lock manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Session lock manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-kpn-code-reuse-20261221') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-kpn-code-reuse-20261221.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '37A5D51E3ADE64CF905EAF92BE9123441EF3386535328806AF6F810684676BF4') { throw 'Pinned KPN code reuse manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'KPN code reuse manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-employee-photo-20261221') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-employee-photo-20261221.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '1A03A4EFA6A1538FC08E3F5EE99D30A1FA1D9C39FF8514FE7C074EED6DB80025') { throw 'Pinned employee photo manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Employee photo manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-vehicle-write-fixes-20261221') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-vehicle-write-fixes-20261221.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '8FEE655FC1D5F20DB1934B6C524B6C3B582E200FF826A28CB2B1B208893B8012') { throw 'Pinned vehicle write fixes manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Vehicle write fixes manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-vehicle-inspection-20261221') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-vehicle-inspection-20261221.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'D8A824841F87DD5C1FFBDA90F27C6C1F9259D1CFC491EB4DC463DB23FEC761A6') { throw 'Pinned vehicle inspection manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Vehicle inspection manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-checkin-driver-filters-20261220') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-checkin-driver-filters-20261220.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'E38AD9EDD54A11797F02C813CC6507911A3488E7BDC60F0DFA585C9B312943BB') { throw 'Pinned check-in driver filters manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Check-in driver filters manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-employee-checkin-20261220') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-employee-checkin-20261220.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine 'F4FB235A3E8EA4861EC9346E0C3AB46E24E5CB0E82E732BD4D5F062C008CF3AB') { throw 'Pinned employee check-in manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Employee check-in manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-master-data-crud-20261220') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-master-data-crud-20261220.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '7B843A228D3A2F20223014E1D2768FF7B5E737BB9E9308B7B2CEECA3EE00826C') { throw 'Pinned master data CRUD manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Master data CRUD manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-employee-registry-20261219') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-employee-registry-20261219.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '7B543325C7FBF4667481D28E800FB6153EF568E47B23A05809A6530209C8B774') { throw 'Pinned employee registry manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Employee registry manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-conduct-shift-day-20261218') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-conduct-shift-day-20261218.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '4BEAF5BC5AA3A3D5F5EB71E9E61C775EC56CD8DE0FACA302FE449B0C06C55099') { throw 'Pinned conduct score and shift day manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Conduct score and shift day manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-adminit-vehicle-update-20261217') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-adminit-vehicle-update-20261217.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '6475AED62D188765C971BF94BD9349BE66A2118C59B2471E14A6E3385C245DDE') { throw 'Pinned AdminIT vehicle update manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'AdminIT vehicle update manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-driver-info-20261216') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-driver-info-20261216.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '885D574FB5C00686CF4989A13B93DAD5CAEE03B1C8B8399E25EE428F6156F5E0') { throw 'Pinned driver info manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Driver info manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-trip-board-20261216') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-trip-board-20261216.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '796E5E0F4200809F9D41865461CCBAE2461ECBC1D154CF3B66FB592926196D86') { throw 'Pinned trip board manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Trip board manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-trip-ops-summary-20261215') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-trip-ops-summary-20261215.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '0482879EC4301EC35889704884EDFFF55F1508FFEECC4054B7B7974469FEDA73') { throw 'Pinned trip ops/summary manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Trip ops/summary manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-op-access-20261215') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-op-access-20261215.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '07ABDD769AEDEEECCA36D79F8E2341BEA5E107D2FB701326DE61651EB951DCCC') { throw 'Pinned OP access manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'OP access manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-trip-gps-20261214') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-trip-gps-20261214.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '6C382BF7E476E0173D49B7C8BB8E3EE9C43F331FDDD96855BAD46F6516EF213C') { throw 'Pinned trip manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Trip manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-trip-20261214') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-trip-20261214.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -ine '0ce7b0177ef92513af942d431e30774dc66ff6813775d1f8353d754cdb6ac19b') { throw 'Pinned trip manifest rejected.' }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) { throw 'Trip manifest rejected.' }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.release -ceq 'newerp-20261213') {
        $candidatePath = Join-Path $PSScriptRoot 'release-manifests/backend-20261213.json'
        if ((Get-FileHash -LiteralPath $candidatePath -Algorithm SHA256).Hash -cne '219D3DD34045E87CC4C084E72C4F0B4D42D733E568CC79F060A55EC0B8BDDDEB') {
            throw 'Pinned backend release manifest integrity check failed.'
        }
        $candidate = Get-Content -LiteralPath $candidatePath -Raw | ConvertFrom-Json
        if (($Manifest | ConvertTo-Json -Depth 8 -Compress) -cne ($candidate | ConvertTo-Json -Depth 8 -Compress)) {
            throw 'Backend release differs from the pinned candidate.'
        }
        $script:Allowed = @($candidate.files.path)
        $script:Release = $candidate.release
    }
    if ($Manifest.application -cne 'NEWERP Backend' -or $Manifest.release -cne $script:Release -or
        $Manifest.target.host -cne $script:Expected.host -or $Manifest.target.protocol -cne $script:Expected.protocol -or
        [int]$Manifest.target.port -ne 21 -or $Manifest.target.username -cne $script:Expected.username -or
        $Manifest.target.remoteRoot -cne '/' -or $Manifest.target.physicalRoot -cne $script:Expected.physicalRoot) {
        throw 'Release manifest target or release identity is not approved.'
    }
    $files = @($Manifest.files)
    if ($Manifest.version -cne $script:Release -or $files.Count -ne $script:Allowed.Count) { throw 'Release manifest identity or exact file count is not approved.' }
    for ($index = 0; $index -lt $script:Allowed.Count; $index++) {
        $entry = $files[$index]
        if ($entry.path -cne $script:Allowed[$index] -or [int]$entry.uploadOrder -ne ($index + 1) -or
            [int]$entry.rollbackOrder -ne ($script:Allowed.Count - $index) -or
            $entry.destination -cne ('/' + $entry.path) -or $entry.classification -cne 'runtime') {
            throw 'Release manifest file list, destination, classification, or dependency order differs from the approved exact allowlist.'
        }
        if (-not (Test-BackendArtifactPath $entry.path) -or [long]$entry.size -le 0 -or $entry.sha256 -cnotmatch '^[0-9a-f]{64}$') { throw 'Release manifest contains an invalid artifact record.' }
    }
}

function Assert-BackendLocalArtifact {
    param([Parameter(Mandatory = $true)][string]$RepositoryRoot, [Parameter(Mandatory = $true)]$Entry)
    if (-not (Test-BackendArtifactPath $Entry.path)) { throw 'Artifact is outside the exact Backend release allowlist.' }
    $root = [IO.Path]::GetFullPath($RepositoryRoot).TrimEnd('\')
    $full = [IO.Path]::GetFullPath((Join-Path $root ($Entry.path.Replace('/', '\'))))
    if (-not $full.StartsWith($root + '\', [StringComparison]::OrdinalIgnoreCase)) { throw 'Artifact resolves outside the repository.' }
    $current = $root
    foreach ($part in $Entry.path.Split('/')) {
        $current = Join-Path $current $part
        if (-not (Test-Path -LiteralPath $current)) { throw 'Release artifact is missing.' }
        $item = Get-Item -LiteralPath $current -Force
        if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Release artifact path contains a reparse point or symbolic link.' }
    }
    if ($item.PSIsContainer -or [long]$item.Length -ne [long]$Entry.size -or (Get-FileHash -LiteralPath $full -Algorithm SHA256).Hash.ToLowerInvariant() -cne $Entry.sha256) { throw 'Release artifact bytes differ from the approved manifest.' }
    return $full
}

function Join-BackendRemotePath {
    param([Parameter(Mandatory = $true)][string]$RemoteRoot, [Parameter(Mandatory = $true)][string]$RelativePath)
    if ($RemoteRoot -cne '/' -or -not (Test-BackendArtifactPath $RelativePath)) { throw 'Remote path is outside the fixed Backend artifact allowlist.' }
    return '/' + $RelativePath
}

function Join-BackendRemoteDirectory {
    param([Parameter(Mandatory = $true)][string]$RemoteRoot, [Parameter(Mandatory = $true)][string]$RelativePath)
    if ($RemoteRoot -cne '/' -or $RelativePath -cnotin $script:AllowedParentDirectories) { throw 'Remote directory is outside the fixed Backend inspection allowlist.' }
    return '/' + $RelativePath
}

function Test-BackendPlannedRemoteParent {
    param(
        [Parameter(Mandatory = $true)][string]$RelativeParent,
        [Parameter(Mandatory = $true)][int]$VehicleRootEntryCount,
        [int]$TripRootEntryCount = -1,
        [int]$BookingRootEntryCount = -1,
        [int]$OpAccessRootEntryCount = -1,
        [int]$VehicleInspectionRootEntryCount = -1,
        [int]$EmployeeRootEntryCount = -1,
        [int]$CheckinRootEntryCount = -1,
        [int]$PaymentRequestRootEntryCount = -1,
        [int]$PaymentDashboardRootEntryCount = -1,
        [Parameter(Mandatory = $true)][bool]$VirtualRootVerified,
        [Parameter(Mandatory = $true)][bool]$BackendMarkersVerified
    )
    return $VirtualRootVerified -and $BackendMarkersVerified -and
        (($RelativeParent -ceq 'vehicle' -and $VehicleRootEntryCount -eq 0) -or ($RelativeParent -ceq 'trip' -and $TripRootEntryCount -eq 0) -or
         ($RelativeParent -ceq 'booking' -and $BookingRootEntryCount -eq 0) -or ($RelativeParent -ceq 'op-access' -and $OpAccessRootEntryCount -eq 0) -or
         ($RelativeParent -ceq 'vehicle-inspection' -and $VehicleInspectionRootEntryCount -eq 0) -or
         ($RelativeParent -ceq 'employee' -and $EmployeeRootEntryCount -eq 0) -or
         ($RelativeParent -ceq 'checkin' -and $CheckinRootEntryCount -eq 0) -or
         ($RelativeParent -ceq 'payment-request' -and $PaymentRequestRootEntryCount -eq 0) -or
         ($RelativeParent -ceq 'payment-dashboard' -and $PaymentDashboardRootEntryCount -eq 0))
}

function Test-BackendTempPath {
    param([Parameter(Mandatory = $true)][string]$Path, [Parameter(Mandatory = $true)][string]$ExpectedTempRoot)
    $fullPath = [IO.Path]::GetFullPath($Path).TrimEnd('\')
    $tempRoot = [IO.Path]::GetFullPath($ExpectedTempRoot).TrimEnd('\') + '\'
    return $fullPath.StartsWith($tempRoot, [StringComparison]::OrdinalIgnoreCase) -and
        [IO.Path]::GetFileName($fullPath) -match '^backend-deploy-[0-9a-f]{32}$'
}

function New-BackendPrivateTempDirectory {
    $path = Join-Path ([IO.Path]::GetTempPath()) ('backend-deploy-' + [Guid]::NewGuid().ToString('N'))
    try {
        $acl = New-Object Security.AccessControl.DirectorySecurity
        $acl.SetAccessRuleProtection($true, $false)
        $inheritance = [Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [Security.AccessControl.InheritanceFlags]::ObjectInherit
        $identities = @(
            [Security.Principal.WindowsIdentity]::GetCurrent().User,
            (New-Object Security.Principal.SecurityIdentifier('S-1-5-18')),
            (New-Object Security.Principal.SecurityIdentifier('S-1-5-32-544'))
        )
        foreach ($identity in $identities) {
            $rule = New-Object Security.AccessControl.FileSystemAccessRule($identity, 'FullControl', $inheritance, 'None', 'Allow')
            $acl.AddAccessRule($rule)
        }
        [void][IO.Directory]::CreateDirectory($path, $acl)
        if (-not (Test-BackendTempPath -Path $path -ExpectedTempRoot ([IO.Path]::GetTempPath())) -or -not (Get-Acl -LiteralPath $path).AreAccessRulesProtected) { throw 'Temporary directory security check failed.' }
        return $path
    } catch {
        try { if (Test-BackendTempPath -Path $path -ExpectedTempRoot ([IO.Path]::GetTempPath())) { Remove-Item -LiteralPath $path -Force -ErrorAction SilentlyContinue } } catch {}
        throw 'Secure temporary directory initialization failed.'
    }
}

function Remove-BackendPrivateTempDirectory {
    param([Parameter(Mandatory = $true)][string]$Path)
    if (-not (Test-BackendTempPath -Path $Path -ExpectedTempRoot ([IO.Path]::GetTempPath()))) { throw 'Temporary cleanup target rejected.' }
    $root = Get-Item -LiteralPath $Path -Force
    if (($root.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Temporary cleanup target is a reparse point.' }
    $directories = [Collections.Generic.List[string]]::new()
    $files = [Collections.Generic.List[string]]::new()
    $pending = [Collections.Generic.Stack[string]]::new()
    $pending.Push($Path)
    while ($pending.Count -gt 0) {
        $current = $pending.Pop()
        foreach ($entry in Get-ChildItem -LiteralPath $current -Force) {
            if (($entry.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Temporary directory contains a reparse point.' }
            if ($entry.PSIsContainer) { $directories.Add($entry.FullName); $pending.Push($entry.FullName) }
            else { $files.Add($entry.FullName) }
        }
    }
    foreach ($file in $files) { Remove-Item -LiteralPath $file -Force }
    foreach ($directory in @($directories | Sort-Object Length -Descending)) { Remove-Item -LiteralPath $directory -Force }
    Remove-Item -LiteralPath $Path -Force
}

function Test-BackendDownloadedFileSize {
    param([Parameter(Mandatory = $true)][long]$DownloadedLength, [Parameter(Mandatory = $true)][long]$RemoteListingLength)
    return $RemoteListingLength -ge 0 -and $DownloadedLength -eq $RemoteListingLength
}

function Get-BackendRemoteEntryKind {
    param([Parameter(Mandatory = $true)][string]$FileType)
    switch -CaseSensitive ($FileType) {
        '-' { return 'file' }
        'D' { return 'directory' }
        'L' { return 'symbolic_link' }
        default { return 'other' }
    }
}

function ConvertTo-BackendSafeError { return 'Backend deployment operation failed. Details were suppressed to protect credentials and server information.' }

function Get-BackendStageDiagnostic {
    param(
        [Parameter(Mandatory = $true)][string]$Stage,
        [Parameter(Mandatory = $true)][string]$ErrorText,
        [string]$SubStage,
        [string]$Artifact
    )

    $safeStage = $Stage
    $category = 'operation_failed'
    switch -Regex ($Stage) {
        '^WinSCP initialization$' { $category = 'winscp_initialization_failed'; break }
        '^DPAPI credential loading$' {
            $category = if ($ErrorText -match '(?i)decrypt|dpapi|securestring') { 'dpapi_decryption_failed' } else { 'credential_unavailable' }
            break
        }
        '^Artifact validation$' { $category = 'manifest_or_artifact_rejected'; break }
        '^FTPS connection$' {
            if ($ErrorText -match '(?i)certificate|TLS|SSL|trust|thumbprint') { $safeStage = 'TLS certificate verification'; $category = 'certificate_validation_failed' }
            elseif ($ErrorText -match '(?i)login|auth|530|password|user name|username|credential|authentication') { $safeStage = 'FTP authentication'; $category = 'authentication_rejected' }
            else { $category = if ($ErrorText -match '(?i)timeout|timed out') { 'connection_timeout' } else { 'connection_unavailable' } }
            break
        }
        '^TLS certificate verification$' { $category = 'certificate_validation_failed'; break }
        '^FTP authentication$' { $category = 'authentication_rejected'; break }
        '^Remote root verification$' { $category = if ($ErrorText -match '(?i)jail|root|home path') { 'unexpected_virtual_root' } else { 'root_query_failed' }; break }
        '^Backend marker verification$' {
            if ($ErrorText -match '(?i)missing|not found') { $category = 'backend_marker_missing' }
            elseif ($ErrorText -match '(?i)unexpected|protected') { $category = 'unexpected_root_marker' }
            else { $category = 'marker_query_failed' }
            break
        }
        '^Remote file access$' {
            if ($SubStage -ceq 'TemporaryDirectoryInitialization') { $category = 'secure_temp_initialization_failed' }
            elseif ($SubStage -ceq 'DownloadedSizeVerification') { $category = 'download_size_mismatch' }
            elseif ($SubStage -ceq 'LocalSHA256') { $category = 'download_hash_failed' }
            elseif ($SubStage -ceq 'RemotePathConstruction') { $category = 'remote_path_rejected' }
            elseif ($SubStage -ceq 'RemoteParentVerification') { $category = 'remote_parent_directory_missing' }
            elseif ($SubStage -ceq 'RemoteEntryTypeValidation') { $category = 'remote_entry_type_rejected' }
            else { $category = Get-BackendReadFailureCategory $ErrorText }
            break
        }
        default { $safeStage = 'Backend deployment preflight'; $category = 'operation_failed' }
    }
    $message = 'Deployment preflight failed. Stage: {0}.' -f $safeStage
    $safeSubStages = @('ListDirectory(root)', 'ListDirectory(objects)', 'FileExists(root_marker)', 'FileExists(artifact)', 'GetFileInfo(artifact)', 'ListDirectory(artifact_parent)', 'RemoteParentVerification', 'RemoteEntryTypeValidation', 'GetFiles(download_for_hash)', 'DownloadedSizeVerification', 'LocalSHA256', 'RemotePathConstruction', 'TemporaryDirectoryInitialization')
    if ($SubStage -cin $safeSubStages) { $message += ' Sub-stage: {0}.' -f $SubStage }
    if ($Artifact -cin $script:Allowed) { $message += ' Artifact: {0}.' -f $Artifact }
    return ($message + ' Category: {0}.' -f $category)
}

Export-ModuleMember -Function Assert-BackendDeployConfig, Test-BackendRootMarkerPolicy, Test-BackendArtifactPath, Assert-BackendManifest, Assert-BackendLocalArtifact, Join-BackendRemotePath, Join-BackendRemoteDirectory, Test-BackendPlannedRemoteParent, Test-BackendTempPath, New-BackendPrivateTempDirectory, Remove-BackendPrivateTempDirectory, Test-BackendDownloadedFileSize, Get-BackendRemoteEntryKind, ConvertTo-BackendSafeError, Get-BackendStageDiagnostic
Export-ModuleMember -Function Get-BackendReadFailureCategory
