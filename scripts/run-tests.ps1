# Runs every tests/*Test.php as a standalone script (exit 0 = pass) on each PHP runtime.
# Usage: pwsh scripts/run-tests.ps1 [-Php 'E:\tools\php74\php.exe','php'] [-Filter 'Driver*'] [-IncludeDatabase]
# Acceptance/Integration scripts that do not end in Test.php are opt-in and never run here.
param(
    [string[]]$Php = @('E:\tools\php74\php.exe', 'php'),
    [string]$Filter = '*Test.php',
    [switch]$IncludeDatabase
)

# Needs the disposable local MariaDB (127.0.0.1:3307, schema safeop_signature_test_*) that is set up by hand; see docs/user-signature-local-acceptance-runbook.md.
$needsDisposableDatabase = @('UserSignatureProductionEndpointTest.php')

$tests = Get-ChildItem (Join-Path $PSScriptRoot '..\tests') -Filter $Filter -File |
    Where-Object { $_.Name -like '*Test.php' -and ($IncludeDatabase -or $needsDisposableDatabase -notcontains $_.Name) } | Sort-Object Name
if (-not $IncludeDatabase) { Write-Host ('Skipped (need disposable MariaDB, use -IncludeDatabase): ' + ($needsDisposableDatabase -join ', ')) }
$failed = 0

foreach ($exe in $Php) {
    $version = (& $exe -r 'echo PHP_VERSION;')
    # Process-scoped only: never edit php.ini or machine env. Load gd/fileinfo/pdo_sqlite (in-memory store tests) if the runtime ships but does not enable them,
    # and point OpenSSL at the runtime's own config (RSA key generation fails without it on Windows).
    $loaded = & $exe -m
    $flags = @()
    foreach ($ext in @(@('gd', 'gd2'), @('fileinfo', 'fileinfo'), @('pdo_sqlite', 'pdo_sqlite'))) { if ($loaded -notcontains $ext[0]) { $flags += '-d', "extension=$($ext[1])" } }
    $cnf = Join-Path (Split-Path (Get-Command $exe).Source) 'extras\ssl\openssl.cnf'
    $previousConf = $env:OPENSSL_CONF
    if (Test-Path $cnf) { $env:OPENSSL_CONF = $cnf }
    $pass = 0
    $fail = @()
    foreach ($test in $tests) {
        $output = & $exe @flags $test.FullName 2>&1
        if ($LASTEXITCODE -eq 0) { $pass++ } else { $fail += $test.Name; $output | Select-Object -Last 5 | ForEach-Object { Write-Host "  $_" } }
    }
    $env:OPENSSL_CONF = $previousConf
    Write-Host ("PHP {0}: {1}/{2} passed" -f $version, $pass, $tests.Count)
    $fail | ForEach-Object { Write-Host "  FAIL $_" }
    $failed += $fail.Count
}

exit [int]($failed -gt 0)
