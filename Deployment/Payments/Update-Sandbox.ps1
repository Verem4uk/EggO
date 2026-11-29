#requires -Version 7.0
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$PackageDirectory,
    [string]$PreviousPackage = "$PSScriptRoot/../../Server/dist/ovh-sandbox-20261129-184217",
    [switch]$Configure,
    [switch]$ConfigureAnalytics,
    [switch]$CheckoutEnabled
)
$ErrorActionPreference = 'Stop'
# Reuse the pinned transport and exact EggO path guards. Plan performs no network I/O.
. "$PSScriptRoot/Deploy-Payments.ps1" -Mode Plan -PackageDirectory $PackageDirectory
$Mode = 'Upload'
$work = Join-Path $paymentRepository ('Logs/Deployment/Payments/update-' + [Guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($work)
& "$PSScriptRoot/Check-HostedPayments.ps1" -Enabled:$CheckoutEnabled
$old = Get-Content -LiteralPath (Join-Path $PreviousPackage 'deployment-plan.json') -Raw | ConvertFrom-Json
$fingerprint = { param($entries) (@($entries | Sort-Object Remote | ForEach-Object { $_.Remote + ':' + $_.Size + ':' + $_.SHA256 }) -join "`n") }
$hash = { param($entries) [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData([Text.Encoding]::UTF8.GetBytes((& $fingerprint $entries)))).ToLowerInvariant() }
$oldHash = & $hash $old.Files
$newHash = & $hash $files
$prior = @{}; foreach ($file in $old.Files) { $prior[$file.Remote] = $file }
foreach ($root in @($paymentSettings.PrivateRoot, $paymentSettings.PublicRoot)) {
    $markerPath = Join-Path $work (($root -replace '/', '-') + '-old-marker.json')
    [void](Invoke-EggOSftp @(('get ' + (Quote-EggOSftp ($root + '/.eggo-deployment.json')) + ' ' + (Quote-EggOSftp $markerPath))) $work)
    $marker = Get-Content $markerPath -Raw | ConvertFrom-Json
    if ($marker.PackageSHA256 -cne $oldHash -or $marker.RemoteRoot -cne $root) { throw 'Remote marker is not the expected prior deployment.' }
}
$changed = @($files | Where-Object { !$prior.ContainsKey($_.Remote) -or $prior[$_.Remote].SHA256 -cne $_.SHA256 })
# Before overwriting, verify every changed existing file still matches the prior package.
foreach ($file in $changed) {
    if (!$prior.ContainsKey($file.Remote)) {
        if (Invoke-EggOSftp @(('ls ' + (Quote-EggOSftp $file.Remote))) $work -AllowMissing) { throw 'New target unexpectedly exists; refusing overwrite.' }
    } else {
        $copy = Join-Path $work ('before/' + $file.Remote)
        [void][IO.Directory]::CreateDirectory((Split-Path $copy -Parent))
        [void](Invoke-EggOSftp @(('get ' + (Quote-EggOSftp $file.Remote) + ' ' + (Quote-EggOSftp $copy))) $work)
        if ((Get-FileHash $copy -Algorithm SHA256).Hash.ToLowerInvariant() -cne $prior[$file.Remote].SHA256) {
            throw 'Remote source changed since the last verified deployment.'
        }
        Remove-Item -LiteralPath $copy
    }
}
$ordered = @($changed | Sort-Object @{Expression = { $_.Remote.EndsWith('/bootstrap.php') }}, Remote)
$newDirectories = @($changed | ForEach-Object {
    $directory = $_.Remote.Substring(0, $_.Remote.LastIndexOf('/'))
    while ($directory -cne $paymentSettings.PrivateRoot -and $directory -cne $paymentSettings.PublicRoot) {
        if (!(Test-EggORemotePath $directory)) { throw 'Unexpected upload directory.' }
        $directory
        $directory = $directory.Substring(0, $directory.LastIndexOf('/'))
    }
} | Sort-Object Length, { $_ } -Unique)
foreach ($directory in $newDirectories) {
    if (!(Invoke-EggOSftp @(('ls ' + (Quote-EggOSftp $directory))) $work -AllowMissing)) {
        [void](Invoke-EggOSftp @(('mkdir ' + (Quote-EggOSftp $directory))) $work)
    }
}
Write-Output ('Updating sandbox files: ' + $ordered.Count)
[void](Invoke-EggOSftp @($ordered | ForEach-Object { 'put ' + (Quote-EggOSftp $_.Local) + ' ' + (Quote-EggOSftp $_.Remote) }) $work -TimeoutSeconds 300)
$commands = @()
foreach ($file in $changed) {
    $copy = Join-Path $work ('verified/' + $file.Remote)
    [void][IO.Directory]::CreateDirectory((Split-Path $copy -Parent))
    $commands += 'get ' + (Quote-EggOSftp $file.Remote) + ' ' + (Quote-EggOSftp $copy)
}
[void](Invoke-EggOSftp $commands $work -TimeoutSeconds 300)
foreach ($file in $changed) {
    if ((Get-FileHash (Join-Path $work ('verified/' + $file.Remote)) -Algorithm SHA256).Hash.ToLowerInvariant() -cne $file.SHA256) { throw 'Updated file hash mismatch.' }
}
if ($Configure) {
    $privateConfig = Join-Path $paymentRepository 'Server/private/var/deploy/config.php'
    $account = Join-Path $paymentRepository 'Server/private/firebase-service-account.json'
    if (!(Test-Path $privateConfig) -or !(Test-Path $account)) { throw 'Prepared private configuration/account is missing.' }
    # Secrets stay in ignored files and outside www; never download or log their bytes.
    [void](Invoke-EggOSftp @(
        ('put ' + (Quote-EggOSftp $account) + ' ' + (Quote-EggOSftp ($paymentSettings.PrivateRoot + '/firebase-service-account.json'))),
        ('chmod 600 ' + (Quote-EggOSftp ($paymentSettings.PrivateRoot + '/firebase-service-account.json'))),
        ('put ' + (Quote-EggOSftp $privateConfig) + ' ' + (Quote-EggOSftp ($paymentSettings.PrivateRoot + '/config.php'))),
        ('chmod 600 ' + (Quote-EggOSftp ($paymentSettings.PrivateRoot + '/config.php')))
    ) $work)
}
if ($ConfigureAnalytics) {
    $privateAnalytics = Join-Path $paymentRepository 'Server/private/var/deploy/analytics-config.php'
    if (!(Test-Path -LiteralPath $privateAnalytics)) { throw 'Prepared private analytics configuration is missing.' }
    [void](Invoke-EggOSftp @(
        ('put ' + (Quote-EggOSftp $privateAnalytics) + ' ' + (Quote-EggOSftp ($paymentSettings.PrivateRoot + '/analytics-config.php'))),
        ('chmod 600 ' + (Quote-EggOSftp ($paymentSettings.PrivateRoot + '/analytics-config.php')))
    ) $work)
}
foreach ($root in @($paymentSettings.PrivateRoot, $paymentSettings.PublicRoot)) {
    $path = Join-Path $work (($root -replace '/', '-') + '-marker.json')
    [IO.File]::WriteAllText($path, (@{Format=1; PackageSHA256=$newHash; RemoteRoot=$root; State='verified'; Environment='sandbox'} | ConvertTo-Json))
    [void](Invoke-EggOSftp @(('put ' + (Quote-EggOSftp $path) + ' ' + (Quote-EggOSftp ($root + '/.eggo-deployment.json')))) $work)
}
[IO.File]::WriteAllText((Join-Path $work 'receipt.json'), (@{Mode='Update'; PackageSHA256=$newHash; VerifiedChangedFiles=$changed.Count; CheckoutEnabled=[bool]$CheckoutEnabled; Configured=[bool]$Configure} | ConvertTo-Json))
Write-Output ('PASS: updated and SHA256-verified ' + $changed.Count + ' changed sandbox files; Checkout enabled: ' + [bool]$CheckoutEnabled)
