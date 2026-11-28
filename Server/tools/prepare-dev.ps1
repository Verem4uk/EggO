$ErrorActionPreference = 'Stop'
$paymentToolsRoot = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../.tools'))
New-Item -ItemType Directory -Path $paymentToolsRoot -Force | Out-Null
$paymentRelease = (Invoke-RestMethod 'https://downloads.php.net/~windows/releases/releases.json').'8.5'
if (-not $paymentRelease) { throw 'No PHP 8.5 release was listed by php.net.' }
$paymentPackage = $paymentRelease.PSObject.Properties |
    Where-Object Name -Match '^nts-vs[0-9]+-x64$' | Select-Object -First 1 -ExpandProperty Value
if (-not $paymentPackage.zip.path -or $paymentPackage.zip.path -notmatch '^php-8\.5\.[0-9]+-nts-Win32-vs[0-9]+-x64\.zip$') {
    throw 'Unexpected PHP archive name.'
}
$paymentArchive = Join-Path $paymentToolsRoot $paymentPackage.zip.path
if (-not (Test-Path -LiteralPath $paymentArchive)) {
    Invoke-WebRequest ('https://downloads.php.net/~windows/releases/' + $paymentPackage.zip.path) -OutFile $paymentArchive
}
if ((Get-FileHash -LiteralPath $paymentArchive -Algorithm SHA256).Hash -ne $paymentPackage.zip.sha256) {
    throw 'PHP archive SHA256 mismatch.'
}
$paymentPhpRoot = Join-Path $paymentToolsRoot 'php'
Expand-Archive -LiteralPath $paymentArchive -DestinationPath $paymentPhpRoot -Force
$paymentComposer = Join-Path $paymentToolsRoot 'composer.phar'
Invoke-WebRequest 'https://getcomposer.org/download/latest-stable/composer.phar' -OutFile $paymentComposer
$paymentComposerHash = ((Invoke-WebRequest 'https://getcomposer.org/download/latest-stable/composer.phar.sha256sum').Content.Trim() -split '\s+')[0]
if ((Get-FileHash -LiteralPath $paymentComposer -Algorithm SHA256).Hash -ne $paymentComposerHash) {
    throw 'Composer SHA256 mismatch.'
}
Invoke-WebRequest 'https://curl.se/ca/cacert.pem' -OutFile (Join-Path $paymentToolsRoot 'cacert.pem')
$paymentIni = @(
    'extension_dir="' + (Join-Path $paymentPhpRoot 'ext').Replace('\', '/') + '"'
    'extension=curl'
    'extension=mbstring'
    'extension=openssl'
    'extension=zip'
    'curl.cainfo="' + (Join-Path $paymentToolsRoot 'cacert.pem').Replace('\', '/') + '"'
    'openssl.cafile="' + (Join-Path $paymentToolsRoot 'cacert.pem').Replace('\', '/') + '"'
)
Set-Content -LiteralPath (Join-Path $paymentPhpRoot 'php.ini') -Value $paymentIni -Encoding utf8
& (Join-Path $paymentPhpRoot 'php.exe') -v
if ($LASTEXITCODE -ne 0) { throw 'PHP did not start.' }
