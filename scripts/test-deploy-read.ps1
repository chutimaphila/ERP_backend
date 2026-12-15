$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'deploy.security.psm1') -Force
$checks = 0
function Assert([bool]$Condition, [string]$Name) {
    if (-not $Condition) { throw $Name }
    $script:checks++
}
$cases = @{
    '550 File unavailable' = 'remote_file_unavailable'
    '550 Permission denied' = 'remote_access_denied'
    '530 Login incorrect' = 'authentication_rejected'
    '425 Cannot open data connection' = 'data_connection_unavailable'
    '426 Transfer aborted' = 'connection_interrupted'
    '421 Service not available' = 'connection_interrupted'
    'Connection reset by peer' = 'connection_interrupted'
    'Connection timed out' = 'connection_timeout'
    'TLS certificate validation failed' = 'certificate_or_tls_failed'
    'Unexpected error' = 'remote_file_query_failed'
}
foreach ($message in $cases.Keys) {
    Assert ((Get-BackendReadFailureCategory $message) -ceq $cases[$message]) ('Classification: ' + $message)
    $safe = Get-BackendStageDiagnostic 'Remote file access' ($message + ' password=SECRET') 'FileExists(artifact)' 'objects/PhpCompatibility.php'
    Assert ($safe.Contains($cases[$message]) -and -not $safe.Contains('SECRET')) 'Safe diagnostic preserves category only'
}
$tokens = $null; $errors = $null
$ast = [Management.Automation.Language.Parser]::ParseFile((Join-Path $PSScriptRoot 'deploy.ps1'), [ref]$tokens, [ref]$errors)
Assert ($errors.Count -eq 0) 'Deploy script syntax'
$readFunction = $ast.Find({ param($node) $node -is [Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -ceq 'Invoke-BackendRead' }, $true)
. ([scriptblock]::Create($readFunction.Extent.Text))
function Write-BackendSafeDiagnostic { param($Stage, $ErrorText) }
function Start-Sleep { param($Seconds) }
function New-Object {
    param([string]$TypeName)
    if ($TypeName -cne 'WinSCP.Session') { throw 'Unexpected object creation' }
    $fake = [pscustomobject]@{ HomePath = '/'; ReconnectTime = $null }
    $fake | Add-Member ScriptMethod Dispose {}
    $fake | Add-Member ScriptMethod Open { param($options) $script:opens++ }
    $fake | Add-Member ScriptMethod ListDirectory { param($path) return [pscustomobject]@{ Files = @() } }
    $fake | Add-Member ScriptMethod FileExists { param($path) return ($path -notin @('/index.html', '/static') -and $path -cne $script:missingMarker) }
    return $fake
}
$config = Get-Content (Join-Path $PSScriptRoot 'deploy.config.json') -Raw | ConvertFrom-Json
$sessionOptions = $null
$script:CurrentStage = 'Remote file access'
$script:missingMarker = ''
$script:opens = 0
$script:session = New-Object WinSCP.Session
$script:calls = 0
$value = Invoke-BackendRead { $script:calls++; if ($script:calls -eq 1) { throw 'Connection reset by peer' }; return 'success' }
Assert ($value -ceq 'success' -and $script:calls -eq 2 -and $script:opens -eq 1) 'Transient read reconnects and returns result'
$marker = 'production_api.php'
$script:calls = 0
$value = Invoke-BackendRead { $script:calls++; if ($script:calls -eq 1) { throw 'Connection reset by peer' }; return $marker }
Assert ($value -ceq 'production_api.php') 'Reconnect preserves the requested marker'
$script:calls = 0
try { Invoke-BackendRead { $script:calls++; throw '550 Permission denied' }; throw 'Expected failure' } catch { Assert ($script:calls -eq 1 -and $_.Exception.Message -eq '550 Permission denied') 'Permission failure is not retried' }
$script:calls = 0
try { Invoke-BackendRead { $script:calls++; throw 'Connection reset by peer' }; throw 'Expected failure' } catch { Assert ($script:calls -eq 4 -and $_.Exception.Message -eq 'Connection reset by peer') 'Retries are bounded' }
$script:missingMarker = '/objects/AccountProfileLookup.php'
$script:calls = 0
try { Invoke-BackendRead { $script:calls++; throw 'Connection reset by peer' }; throw 'Expected failure' } catch { Assert ($script:calls -eq 1 -and $_.Exception.Message -match 'Backend marker missing') 'Reconnect rejects missing Backend marker before retrying read' }
Write-Output "FTPS read tests passed: $checks/$checks"
