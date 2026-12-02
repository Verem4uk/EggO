param([switch]$NoArchive)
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
foreach ($paymentName in @('src', 'vendor', '.htaccess', 'bootstrap.php', 'config.example.php', 'analytics.example.php', 'retry-analytics.php', 'composer.json', 'composer.lock')) {
    Copy-Item -LiteralPath (Join-Path $paymentServerRoot ('private/' + $paymentName)) -Destination $paymentPrivate -Recurse
}
Copy-Item -LiteralPath (Join-Path $paymentRepositoryRoot 'Firebase/stripe-products.sandbox.json') -Destination $paymentPrivate
if (Test-Path -LiteralPath (Join-Path $paymentRepositoryRoot 'Firebase/stripe-products.live.json')) {
    Copy-Item -LiteralPath (Join-Path $paymentRepositoryRoot 'Firebase/stripe-products.live.json') -Destination $paymentPrivate
}
Get-ChildItem -LiteralPath (Join-Path $paymentServerRoot 'public') -Force | ForEach-Object {
    Copy-Item -LiteralPath $_.FullName -Destination $paymentPublic -Recurse
}
foreach ($paymentAsset in @('build-config.js', 'firebase-config.js', 'analytics-config.js', 'analytics.js', 'account-store.js', 'firebase-backend.js', 'account-ui.js', 'cycle-ui.js', 'account.css', 'payments.js', 'checkout-return.js', 'coffee-assets')) {
    Copy-Item -LiteralPath (Join-Path $paymentRepositoryRoot ('Assets/WebGLTemplates/EggOAccount/' + $paymentAsset)) -Destination $paymentPublic -Recurse
}
Copy-Item -LiteralPath (Join-Path $paymentRepositoryRoot 'Assets/Graphics/EggOCharacter/EggO0.png') -Destination (Join-Path $paymentPublic 'coffee-assets/account-character.png')
New-Item -ItemType Directory -Path (Join-Path $paymentPublic 'cycle-assets') -Force | Out-Null
Copy-Item -LiteralPath (Join-Path $paymentRepositoryRoot 'Assets/Graphics/Elements/RESTART CYCLE BUTTON.png') -Destination (Join-Path $paymentPublic 'cycle-assets/restart.png')
Copy-Item -LiteralPath (Join-Path $paymentRepositoryRoot 'Assets/Graphics/EggOCharacter/level7.png') -Destination (Join-Path $paymentPublic 'cycle-assets/level7.png')
if (Test-Path -LiteralPath (Join-Path $paymentPrivate 'config.php')) { throw 'Unexpected private configuration in package.' }
if (Test-Path -LiteralPath (Join-Path $paymentPrivate 'analytics-config.php')) { throw 'Unexpected analytics secret in package.' }
Copy-Item -LiteralPath (Join-Path $paymentServerRoot 'README.md') -Destination $paymentOutput
if (!$NoArchive) { Compress-Archive -LiteralPath $paymentOutput -DestinationPath ($paymentOutput + '.zip') }
Write-Output $paymentOutput
