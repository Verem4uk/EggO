$ErrorActionPreference = 'Stop'
$paymentRepository = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..'))
$paymentSettings = Get-Content -Raw -LiteralPath (Join-Path $paymentRepository 'Deployment/Payments/deploy.example.json') | ConvertFrom-Json
$ast = [Management.Automation.Language.Parser]::ParseFile((Join-Path $paymentRepository 'Deployment/Payments/Deploy-Payments.ps1'), [ref]$null, [ref]$null)
foreach ($name in @('Test-EggORemotePath', 'Quote-EggOSftp')) {
    $definition = $ast.Find({param($node) $node -is [Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq $name}, $true)
    Invoke-Expression $definition.Extent.Text
}
$checks = 0
$AllowGameConfiguration = $false
foreach ($case in @(
    @{ Path = 'payment-services/eggo'; Allowed = $true },
    @{ Path = 'payment-services/eggo/vendor/V0/zero0.php'; Allowed = $true },
    @{ Path = 'payment-services/eggo/.eggo-deployment.json'; Allowed = $true },
    @{ Path = 'www/EggO/api'; Allowed = $true },
    @{ Path = 'www/EggO/api/checkout.php'; Allowed = $true },
    @{ Path = 'www'; Allowed = $false },
    @{ Path = 'www/EggO'; Allowed = $false },
    @{ Path = 'www/EggO/index.html'; Allowed = $false },
    @{ Path = 'www/HealthPlusPlus/index.html'; Allowed = $false },
    @{ Path = 'payment-services/health-plus-plus'; Allowed = $false },
    @{ Path = 'payment-services/eggo-other'; Allowed = $false },
    @{ Path = '/payment-services/eggo'; Allowed = $false },
    @{ Path = 'payment-services/eggo/../../www/index.html'; Allowed = $false },
    @{ Path = 'www/EggO/api/../index.html'; Allowed = $false },
    @{ Path = "www/EggO/api/file`nput secret"; Allowed = $false },
    @{ Path = "www/EggO/api/file`0.php"; Allowed = $false }
)) {
    $actual = Test-EggORemotePath $case.Path
    if ($actual -ne $case.Allowed) { throw ('Unexpected path policy for: ' + ($case.Path -replace '[\r\n\x00]', '[control]')) }
    $checks++
}
if (Test-EggORemotePath 'payment-services') { throw 'Shared parent must not be an upload target.' }
if (!(Test-EggORemotePath 'payment-services' -AllowParent)) { throw 'Shared parent mkdir is required.' }
$checks += 2
foreach ($value in @("file`nnext", "file`rnext", "file`0next")) {
    $rejected = $false
    try { [void](Quote-EggOSftp $value) } catch { $rejected = $true }
    if (!$rejected) { throw 'SFTP command injection was not rejected.' }
    $checks++
}
Write-Output "PASS: $checks deployment scope checks; existing games, hosting roots, sibling services and path escapes are excluded."
