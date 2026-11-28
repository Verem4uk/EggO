#requires -Version 7.0
[CmdletBinding()]
param([Parameter(Mandatory)][string]$PackageDirectory)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot/Deploy-Payments.ps1" -Mode Plan -PackageDirectory $PackageDirectory
$Mode = 'Upload'
$work = Join-Path $paymentRepository ('Logs/Deployment/Payments/enable-' + [Guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($work)
$prepared = Join-Path $paymentRepository 'Server/private/var/deploy/config.php'
& (Join-Path $paymentRepository 'Server/.tools/php/php.exe') -l $prepared | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Prepared private config does not parse.' }
[void](Invoke-EggOSftp @(
    ('put ' + (Quote-EggOSftp $prepared) + ' ' + (Quote-EggOSftp ($paymentSettings.PrivateRoot + '/config.php'))),
    ('chmod 600 ' + (Quote-EggOSftp ($paymentSettings.PrivateRoot + '/config.php')))
) $work)
& "$PSScriptRoot/Check-HostedPayments.ps1" -Enabled
Write-Output 'PASS: Stripe sandbox Checkout enabled. Backend rejects live keys and live events.'
