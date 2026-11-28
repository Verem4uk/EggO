$ErrorActionPreference = 'Stop'
$paymentServerRoot = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$paymentRepositoryRoot = Split-Path -Parent $paymentServerRoot
$paymentOutput = Join-Path $paymentServerRoot ('dist/ovh-sandbox-' + (Get-Date -Format 'yyyyMMdd-HHmmss'))
$paymentPrivate = Join-Path $paymentOutput 'payment-services/eggo'
$paymentPublic = Join-Path $paymentOutput 'public-api'
if (-not (Test-Path -LiteralPath (Join-Path $paymentServerRoot 'private/vendor/autoload.php'))) {
    throw 'Install Composer dependencies first.'
}
New-Item -ItemType Directory -Path $paymentPrivate, $paymentPublic -Force | Out-Null
foreach ($paymentName in @('src', 'vendor', '.htaccess', 'bootstrap.php', 'config.example.php', 'composer.json', 'composer.lock')) {
    Copy-Item -LiteralPath (Join-Path $paymentServerRoot ('private/' + $paymentName)) -Destination $paymentPrivate -Recurse
}
Copy-Item -LiteralPath (Join-Path $paymentRepositoryRoot 'Firebase/stripe-products.sandbox.json') -Destination $paymentPrivate
Get-ChildItem -LiteralPath (Join-Path $paymentServerRoot 'public') -Force | ForEach-Object {
    Copy-Item -LiteralPath $_.FullName -Destination $paymentPublic -Recurse
}
if (Test-Path -LiteralPath (Join-Path $paymentPrivate 'config.php')) { throw 'Unexpected private configuration in package.' }
Copy-Item -LiteralPath (Join-Path $paymentServerRoot 'README.md') -Destination $paymentOutput
Compress-Archive -LiteralPath $paymentOutput -DestinationPath ($paymentOutput + '.zip')
Write-Output ($paymentOutput + '.zip')
