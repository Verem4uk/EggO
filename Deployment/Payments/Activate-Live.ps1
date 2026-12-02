#requires -Version 7.0
[CmdletBinding()]
param([Parameter(Mandatory)][string]$PackageDirectory)
$ErrorActionPreference = 'Stop'
# Reuse the pinned host, protected credential pipe and explicit path guards.
. "$PSScriptRoot/Deploy-Payments.ps1" -Mode Plan -PackageDirectory $PackageDirectory -AllowGameConfiguration
$Mode = 'Upload'
$work = Join-Path $paymentRepository ('Logs/Deployment/Payments/live-' + [Guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($work)
& (Join-Path $paymentRepository 'Server/.tools/php/php.exe') (Join-Path $paymentRepository 'Server/tools/prepare-live-payments.php') --enable-checkout
if ($LASTEXITCODE -ne 0) { throw 'Live preparation failed. Nothing uploaded.' }
$payload = @()
$privateSource = Join-Path $paymentRepository 'Server/private'
foreach ($file in Get-ChildItem -LiteralPath (Join-Path $privateSource 'src') -File -Filter '*.php') {
    $payload += @{ Local=$file.FullName; Remote=$paymentSettings.PrivateRoot+'/src/'+$file.Name }
}
foreach ($name in @('config.example.php','retry-analytics.php','bootstrap.php')) {
    $payload += @{Local=(Join-Path $privateSource $name); Remote=$paymentSettings.PrivateRoot+'/'+$name}
}
$payload += @{Local=(Join-Path $paymentRepository 'Firebase/stripe-products.live.json'); Remote=$paymentSettings.PrivateRoot+'/stripe-products.live.json'}
foreach ($name in @('account.php','webhook.php')) {
    $payload += @{Local=(Join-Path $paymentRepository ('Server/public/'+$name)); Remote=$paymentSettings.PublicRoot+'/'+$name}
}
foreach ($file in $payload) {
    & (Join-Path $paymentRepository 'Server/.tools/php/php.exe') -l $file.Local | Out-Null
    if ($file.Local.EndsWith('.php') -and $LASTEXITCODE -ne 0) { throw 'PHP payload does not parse.' }
}
[void](Invoke-EggOSftp @($payload | ForEach-Object {'put '+(Quote-EggOSftp $_.Local)+' '+(Quote-EggOSftp $_.Remote)}) $work -TimeoutSeconds 180)
# Verify non-secret server source before sending any live runtime configuration.
$checks = @()
foreach ($file in $payload) {
    $copy = Join-Path $work ('verified/'+$file.Remote)
    [void][IO.Directory]::CreateDirectory((Split-Path $copy -Parent))
    $checks += 'get '+(Quote-EggOSftp $file.Remote)+' '+(Quote-EggOSftp $copy)
}
[void](Invoke-EggOSftp $checks $work -TimeoutSeconds 180)
foreach ($file in $payload) {
    if ((Get-FileHash $file.Local).Hash -cne (Get-FileHash (Join-Path $work ('verified/'+$file.Remote))).Hash) {throw 'Remote source verification failed.'}
}
$livePrivate = Join-Path $privateSource 'var/deploy/live'
$commands = @('put '+(Quote-EggOSftp (Join-Path $livePrivate 'config.php'))+' '+(Quote-EggOSftp ($paymentSettings.PrivateRoot+'/config.php')))
if (Test-Path -LiteralPath (Join-Path $livePrivate 'analytics-config.php')) {
    $commands += 'put '+(Quote-EggOSftp (Join-Path $livePrivate 'analytics-config.php'))+' '+(Quote-EggOSftp ($paymentSettings.PrivateRoot+'/analytics-config.php'))
    $commands += 'chmod 600 '+(Quote-EggOSftp ($paymentSettings.PrivateRoot+'/analytics-config.php'))
}
$commands += 'chmod 600 '+(Quote-EggOSftp ($paymentSettings.PrivateRoot+'/config.php'))
[void](Invoke-EggOSftp $commands $work)
# The old client fails closed on environment mismatch during this short handoff.
$clientPayload = foreach ($name in @('payments.js','build-config.js')) {
    @{Local=(Join-Path $paymentRepository ('Assets/WebGLTemplates/EggOAccount/'+$name)); Remote=$paymentSettings.GameRoot+'/'+$name}
}
[void](Invoke-EggOSftp @($clientPayload | ForEach-Object {'put '+(Quote-EggOSftp $_.Local)+' '+(Quote-EggOSftp $_.Remote)}) $work)
Write-Output 'PASS: live backend and web preset uploaded; non-secret backend sources verified by SHA256. No payments created.'
