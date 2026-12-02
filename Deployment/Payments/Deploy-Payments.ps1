#requires -Version 7.0
[CmdletBinding()]
param(
    [ValidateSet('Plan', 'Check', 'Upload')][string]$Mode = 'Plan',
    [string]$ConfigPath = "$PSScriptRoot/deploy.local.json",
    [string]$PackageDirectory,
    [string]$FileZillaSettings = "$env:APPDATA/FileZilla/recentservers.xml",
    [switch]$AllowGameConfiguration
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$paymentRepository = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..'))
if (!(Test-Path -LiteralPath $ConfigPath)) { throw 'Create password-free deploy.local.json from the example first.' }
$paymentSettings = Get-Content -LiteralPath $ConfigPath -Raw | ConvertFrom-Json
if ($paymentSettings.Host -notmatch '^ssh\.cluster\d+\.hosting\.ovh\.net$' -or $paymentSettings.Port -ne 22 -or
    $paymentSettings.CredentialHost -cne ($paymentSettings.Host -replace '^ssh\.', 'ftp.') -or
    $paymentSettings.CredentialPort -notin @(21, 22) -or
    $paymentSettings.SshHostKey -notmatch '^SHA256:[A-Za-z0-9+/]{43}=?$') { throw 'Invalid pinned OVH connection.' }
if ($paymentSettings.HostingRoot -cne 'www' -or $paymentSettings.GameRoot -cne 'www/EggO' -or
    $paymentSettings.PublicRoot -cne 'www/EggO/api' -or $paymentSettings.PrivateRoot -cne 'payment-services/eggo' -or
    $paymentSettings.HostingUrl -cne 'https://verlema.life/') { throw 'Configuration must target only the agreed EggO directories.' }

function Get-EggOCredentials {
    if ($env:EGGO_DEPLOY_USER -and $env:EGGO_DEPLOY_PASSWORD) {
        return @{ User = $env:EGGO_DEPLOY_USER; Password = $env:EGGO_DEPLOY_PASSWORD }
    }
    if (!(Test-Path -LiteralPath $FileZillaSettings)) { throw 'Saved FileZilla profile not found.' }
    $document = [xml][IO.File]::ReadAllText($FileZillaSettings)
    $servers = @($document.SelectNodes('//Server') | Where-Object {
        [string]$_.Host -ceq $paymentSettings.CredentialHost -and [int]$_.Port -eq $paymentSettings.CredentialPort
    })
    if ($servers.Count -ne 1) { throw 'Expected one matching saved FileZilla profile; no account was selected automatically.' }
    $passwordNode = $servers[0].SelectSingleNode('Pass')
    if ($null -eq $passwordNode) { throw 'Saved profile has no password. Use process environment credentials.' }
    $encoding = $passwordNode.GetAttribute('encoding')
    if ($encoding -eq 'base64') { $password = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($passwordNode.InnerText)) }
    elseif (!$encoding) { $password = $passwordNode.InnerText }
    else { throw 'FileZilla master-password protection requires process environment credentials.' }
    return @{ User = [string]$servers[0].User; Password = $password }
}

function Quote-EggOSftp([string]$Value) {
    if ($Value -match "[\r\n`0]") { throw 'Invalid SFTP argument.' }
    return '"' + $Value.Replace('\', '/').Replace('"', '""') + '"'
}

function Test-EggORemotePath([string]$Path, [switch]$AllowParent) {
    if ($Path -match '[\r\n"\x00]' -or $Path -match '(^|/)\.\.(/|$)' -or $Path.StartsWith('/')) { return $false }
    if ($AllowParent -and $Path -ceq 'payment-services') { return $true }
    if ($AllowGameConfiguration -and $Path -cin @('www/EggO/build-config.js', 'www/EggO/payments.js')) { return $true }
    return $Path -ceq $paymentSettings.PrivateRoot -or $Path.StartsWith($paymentSettings.PrivateRoot + '/', [StringComparison]::Ordinal) -or
        $Path -ceq $paymentSettings.PublicRoot -or $Path.StartsWith($paymentSettings.PublicRoot + '/', [StringComparison]::Ordinal)
}

function Invoke-EggOSftp([string[]]$Commands, [string]$WorkDirectory, [switch]$AllowMissing, [switch]$MkdirBatch, [int]$TimeoutSeconds = 60) {
    foreach ($command in $Commands) {
        if ($command -match '^(pwd|ls "(\.|www/EggO)"|get "www/index\.html" ".+")$') { continue }
        if ($Mode -ne 'Upload') { throw 'Connection check permits only the agreed read-only commands.' }
        if ($command -match '^ls "([^"]+)"$' -and (Test-EggORemotePath $Matches[1] -AllowParent)) { continue }
        if ($command -match '^mkdir "([^"]+)"$' -and (Test-EggORemotePath $Matches[1] -AllowParent)) { continue }
        if ($command -match '^chmod (700|600|644|755) "([^"]+)"$' -and (Test-EggORemotePath $Matches[2])) { continue }
        if ($command -match '^get "([^"]+)" "([^"]+)"$' -and (Test-EggORemotePath $Matches[1])) {
            if ($Matches[1] -match '(^|/)config\.php$|(^|/)var/|service-account.*\.json$') { throw 'Private runtime files must not be downloaded.' }
            $destination = [IO.Path]::GetFullPath($Matches[2])
            if (!$destination.StartsWith($WorkDirectory + [IO.Path]::DirectorySeparatorChar, [StringComparison]::OrdinalIgnoreCase)) { throw 'Download must stay inside deployment logs.' }
            continue
        }
        if ($command -match '^put "([^"]+)" "([^"]+)"$' -and (Test-EggORemotePath $Matches[2])) {
            $source = [IO.Path]::GetFullPath($Matches[1])
            if (!$source.StartsWith($paymentRepository + [IO.Path]::DirectorySeparatorChar, [StringComparison]::OrdinalIgnoreCase)) { throw 'Upload must originate in the project.' }
            continue
        }
        throw 'SFTP command is outside the agreed EggO deployment scope.'
    }
    $client = (Get-Command psftp.exe -ErrorAction Stop).Source
    $credentials = Get-EggOCredentials
    if ($credentials.Password -match "[\r\n`0]") { throw 'Invalid credential format.' }
    $operationId = [Guid]::NewGuid().ToString('N')
    $batch = Join-Path $WorkDirectory ($operationId + '-commands.txt')
    [IO.File]::WriteAllText($batch, (($Commands + 'quit') -join "`n"), [Text.UTF8Encoding]::new($false))
    $pipeName = "EggODeploy-$operationId"
    $pipe = [IO.Pipes.NamedPipeServerStream]::new($pipeName, [IO.Pipes.PipeDirection]::Out, 1,
        [IO.Pipes.PipeTransmissionMode]::Byte, ([IO.Pipes.PipeOptions]::Asynchronous -bor [IO.Pipes.PipeOptions]::CurrentUserOnly))
    $connection = $pipe.WaitForConnectionAsync()
    $start = [Diagnostics.ProcessStartInfo]::new($client)
    $start.UseShellExecute = $false
    $start.CreateNoWindow = $true
    $start.RedirectStandardOutput = $start.RedirectStandardError = $true
    foreach ($argument in @('-batch', '-noagent', '-P', [string]$paymentSettings.Port, '-l', $credentials.User,
        '-hostkey', $paymentSettings.SshHostKey, '-pwfile', "\\.\pipe\$pipeName", '-b', $batch, $paymentSettings.Host)) {
        [void]$start.ArgumentList.Add($argument)
    }
    if ($MkdirBatch) {
        if (@($Commands | Where-Object { $_ -notmatch '^mkdir ' }).Count) { throw 'Only mkdir may tolerate existing directories.' }
        $start.ArgumentList.Insert(0, '-be')
    }
    $process = [Diagnostics.Process]::Start($start)
    try {
        $stdout = $process.StandardOutput.ReadToEndAsync()
        $stderr = $process.StandardError.ReadToEndAsync()
        $exited = $process.WaitForExitAsync()
        $timeout = [Threading.Tasks.Task]::Delay(20000)
        $first = [Threading.Tasks.Task]::WhenAny([Threading.Tasks.Task[]]@($connection, $exited, $timeout)).GetAwaiter().GetResult()
        if ($first -eq $connection) {
            $connection.GetAwaiter().GetResult()
            $writer = [IO.StreamWriter]::new($pipe, [Text.UTF8Encoding]::new($false), 1024, $true)
            try { $writer.WriteLine($credentials.Password); $writer.Flush() } finally { $writer.Dispose(); $pipe.Dispose() }
        } elseif ($first -eq $timeout) { $process.Kill($true); throw 'SFTP connection timed out.' }
        if (!$process.WaitForExit($TimeoutSeconds * 1000)) { $process.Kill($true); throw 'SFTP operation timed out.' }
        $transportText = $stdout.GetAwaiter().GetResult() + $stderr.GetAwaiter().GetResult()
        # Never output raw transport text; even successful messages contain a username.
        if ($process.ExitCode -ne 0 -and !$MkdirBatch) {
            if ($AllowMissing -and $transportText -match '(?i)no such file|does not exist|not found') { return $false }
            throw ('SFTP operation failed with exit code ' + $process.ExitCode + '. Check the deployment receipt before retrying.')
        }
        return $true
    } finally { $pipe.Dispose(); $process.Dispose(); $credentials.Password = $null }
}

if ($Mode -eq 'Check') {
    $work = Join-Path $paymentRepository ('Logs/Deployment/Payments/check-' + [Guid]::NewGuid().ToString('N'))
    [void][IO.Directory]::CreateDirectory($work)
    $download = Join-Path $work 'hosting-index.html'
    [void](Invoke-EggOSftp @('pwd', 'ls "."', 'ls "www/EggO"', ('get "www/index.html" ' + (Quote-EggOSftp $download))) $work)
    $http = [Net.Http.HttpClient]::new()
    $http.Timeout = [TimeSpan]::FromSeconds(30)
    try { $publicBytes = $http.GetByteArrayAsync($paymentSettings.HostingUrl).GetAwaiter().GetResult() }
    finally { $http.Dispose() }
    $publicHash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData($publicBytes)).ToLowerInvariant()
    $remoteHash = (Get-FileHash -LiteralPath $download -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($publicHash -cne $remoteHash) { throw 'Saved connection does not match the publicly served homepage; nothing uploaded.' }
    $receipt = @{ Mode = 'ReadOnlyCheck'; Host = $paymentSettings.Host; PublicRoot = $paymentSettings.PublicRoot;
        PrivateRoot = $paymentSettings.PrivateRoot; HomepageSHA256 = $publicHash; RemoteWrites = 0; CheckedAtUtc = [DateTime]::UtcNow.ToString('o') }
    [IO.File]::WriteAllText((Join-Path $work 'receipt.json'), ($receipt | ConvertTo-Json), [Text.UTF8Encoding]::new($false))
    Write-Output 'PASS: SFTP login, pinned SSH key, EggO directory and public homepage match. Remote files changed: 0.'
    return
}

if (!$PackageDirectory) {
    $latest = Get-ChildItem -LiteralPath (Join-Path $paymentRepository 'Server/dist') -Directory |
        Where-Object { Test-Path -LiteralPath (Join-Path $_.FullName 'payment-services/eggo/bootstrap.php') } |
        Sort-Object LastWriteTimeUtc -Descending | Select-Object -First 1
    if (!$latest) { throw 'Build the updated server package first.' }
    $PackageDirectory = $latest.FullName
}
$package = (Resolve-Path -LiteralPath $PackageDirectory).Path
$dist = [IO.Path]::GetFullPath((Join-Path $paymentRepository 'Server/dist')) + [IO.Path]::DirectorySeparatorChar
if (!$package.StartsWith($dist, [StringComparison]::OrdinalIgnoreCase)) { throw 'Package must be inside Server/dist.' }
$files = foreach ($mapping in @(
    @{ Local = 'payment-services/eggo'; Remote = $paymentSettings.PrivateRoot },
    @{ Local = 'public-api'; Remote = $paymentSettings.PublicRoot }
)) {
    $source = Join-Path $package $mapping.Local
    if (!(Test-Path -LiteralPath $source -PathType Container)) { throw 'Incomplete package.' }
    Get-ChildItem -LiteralPath $source -Recurse -Force | ForEach-Object {
        if ($_.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Package must not contain symbolic links.' }
        if (!$_.PSIsContainer) {
            $relative = [IO.Path]::GetRelativePath($source, $_.FullName).Replace('\', '/')
            if ($relative -match '(^|/)\.\.(/|$)|(^|/)config\.php$|(^|/)var/|service-account.*\.json$|[\r\n"\x00]') {
                throw 'Package contains runtime secrets, unsafe paths or runtime data.'
            }
            [PSCustomObject]@{ Local = $_.FullName; Remote = $mapping.Remote + '/' + $relative;
                Size = $_.Length; SHA256 = (Get-FileHash -LiteralPath $_.FullName -Algorithm SHA256).Hash.ToLowerInvariant() }
        }
    }
}
$manifest = @{ PublicRoot = $paymentSettings.PublicRoot; PrivateRoot = $paymentSettings.PrivateRoot;
    FileCount = @($files).Count; TotalBytes = ($files | Measure-Object Size -Sum).Sum; Files = @($files) }
$manifestPath = Join-Path $package 'deployment-plan.json'
[IO.File]::WriteAllText($manifestPath, ($manifest | ConvertTo-Json -Depth 5), [Text.UTF8Encoding]::new($false))
Write-Output ('Plan ready: ' + $manifest.FileCount + ' files; private /' + $paymentSettings.PrivateRoot + '; public /' + $paymentSettings.PublicRoot)
Write-Output ('Manifest: ' + $manifestPath)
if ($Mode -eq 'Plan') { Write-Output 'PLAN ONLY: no connection, upload or remote changes.'; return }

# First installation / retry of the exact same immutable payload only. Updating
# an existing different version requires a separate reviewed deployment path.
$work = Join-Path $paymentRepository ('Logs/Deployment/Payments/upload-' + [Guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($work)
& $PSCommandPath -Mode Check -ConfigPath $ConfigPath -FileZillaSettings $FileZillaSettings
$fingerprintText = (@($files | Sort-Object Remote | ForEach-Object { $_.Remote + ':' + $_.Size + ':' + $_.SHA256 }) -join "`n")
$packageHash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData([Text.Encoding]::UTF8.GetBytes($fingerprintText))).ToLowerInvariant()
$markerName = '.eggo-deployment.json'
foreach ($remoteRoot in @($paymentSettings.PrivateRoot, $paymentSettings.PublicRoot)) {
    $exists = Invoke-EggOSftp @(('ls ' + (Quote-EggOSftp $remoteRoot))) $work -AllowMissing
    if ($exists) {
        $markerDownload = Join-Path $work ((($remoteRoot -replace '/', '-') + '-previous-marker.json'))
        $hasMarker = Invoke-EggOSftp @(('get ' + (Quote-EggOSftp ($remoteRoot + '/' + $markerName)) + ' ' + (Quote-EggOSftp $markerDownload))) $work -AllowMissing
        if (!$hasMarker) { throw 'An existing target directory has no EggO deployment marker; refusing to overwrite it.' }
        $previous = Get-Content -Raw -LiteralPath $markerDownload | ConvertFrom-Json
        if ($previous.PackageSHA256 -cne $packageHash -or $previous.RemoteRoot -cne $remoteRoot) {
            throw 'Existing deployment differs from this package; no application files were overwritten.'
        }
    }
}
$directories = @('payment-services', $paymentSettings.PrivateRoot, $paymentSettings.PublicRoot)
foreach ($file in $files) {
    $directory = $file.Remote.Substring(0, $file.Remote.LastIndexOf('/'))
    while (Test-EggORemotePath $directory) {
        $directories += $directory
        if ($directory -ceq $paymentSettings.PrivateRoot -or $directory -ceq $paymentSettings.PublicRoot) { break }
        $directory = $directory.Substring(0, $directory.LastIndexOf('/'))
    }
}
$directories = @($directories | Sort-Object -Unique | Sort-Object { ($_ -split '/').Count }, { $_ })
[void](Invoke-EggOSftp @($directories | ForEach-Object { 'mkdir ' + (Quote-EggOSftp $_) }) $work -MkdirBatch -TimeoutSeconds 120)
[void](Invoke-EggOSftp @($directories | ForEach-Object { 'ls ' + (Quote-EggOSftp $_) }) $work -TimeoutSeconds 120)
# Mark only the two project directories, not their shared parent.
foreach ($remoteRoot in @($paymentSettings.PrivateRoot, $paymentSettings.PublicRoot)) {
    $marker = @{ Format = 1; PackageSHA256 = $packageHash; RemoteRoot = $remoteRoot; State = 'uploading'; Environment = 'sandbox' }
    $markerPath = Join-Path $work (($remoteRoot -replace '/', '-') + '-marker.json')
    [IO.File]::WriteAllText($markerPath, ($marker | ConvertTo-Json), [Text.UTF8Encoding]::new($false))
    [void](Invoke-EggOSftp @(('put ' + (Quote-EggOSftp $markerPath) + ' ' + (Quote-EggOSftp ($remoteRoot + '/' + $markerName)))) $work)
}
foreach ($phase in @('private', 'public')) {
    $prefix = if ($phase -eq 'private') { $paymentSettings.PrivateRoot + '/' } else { $paymentSettings.PublicRoot + '/' }
    $phaseFiles = @($files | Where-Object { $_.Remote.StartsWith($prefix, [StringComparison]::Ordinal) } |
        Sort-Object @{ Expression = { $_.Remote.EndsWith('/checkout.php') } }, Remote)
    Write-Output ('Uploading ' + $phase + ' files: ' + $phaseFiles.Count)
    $commands = @($phaseFiles | ForEach-Object { 'put ' + (Quote-EggOSftp $_.Local) + ' ' + (Quote-EggOSftp $_.Remote) })
    [void](Invoke-EggOSftp $commands $work -TimeoutSeconds 900)
}
$configRemote = $paymentSettings.PrivateRoot + '/config.php'
if (!(Invoke-EggOSftp @(('ls ' + (Quote-EggOSftp $configRemote))) $work -AllowMissing)) {
    $disabledConfig = Join-Path $work 'disabled-config.php'
    Copy-Item -LiteralPath (Join-Path $package 'payment-services/eggo/config.example.php') -Destination $disabledConfig
    [void](Invoke-EggOSftp @(('put ' + (Quote-EggOSftp $disabledConfig) + ' ' + (Quote-EggOSftp $configRemote))) $work)
}
$permissions = @(('chmod 700 ' + (Quote-EggOSftp $paymentSettings.PrivateRoot)), ('chmod 600 ' + (Quote-EggOSftp $configRemote)))
[void](Invoke-EggOSftp $permissions $work)

# Verify exact remote bytes for every deployed file over the pinned channel.
$downloadCommands = @()
$verificationFiles = @()
foreach ($file in $files) {
    $local = Join-Path $work ('verified/' + $file.Remote)
    [void][IO.Directory]::CreateDirectory((Split-Path -Parent $local))
    $downloadCommands += 'get ' + (Quote-EggOSftp $file.Remote) + ' ' + (Quote-EggOSftp $local)
    $verificationFiles += @{ Local = $local; SHA256 = $file.SHA256 }
}
Write-Output ('Verifying uploaded files: ' + $verificationFiles.Count)
[void](Invoke-EggOSftp $downloadCommands $work -TimeoutSeconds 900)
foreach ($file in $verificationFiles) {
    if ((Get-FileHash -LiteralPath $file.Local -Algorithm SHA256).Hash.ToLowerInvariant() -cne $file.SHA256) {
        throw 'Uploaded bytes differ from the planned package; checkout remains disabled.'
    }
}
$receipt = @{ Mode = 'Upload'; PackageSHA256 = $packageHash; FileCount = @($files).Count; VerifiedFiles = $verificationFiles.Count;
    PublicRoot = $paymentSettings.PublicRoot; PrivateRoot = $paymentSettings.PrivateRoot; CheckoutEnabled = $false;
    UploadedAtUtc = [DateTime]::UtcNow.ToString('o') }
[IO.File]::WriteAllText((Join-Path $work 'receipt.json'), ($receipt | ConvertTo-Json), [Text.UTF8Encoding]::new($false))
Write-Output ('PASS: uploaded and SHA256-verified ' + $verificationFiles.Count + ' sandbox backend files. Checkout configuration remains disabled.')
Write-Output ('Receipt: ' + (Join-Path $work 'receipt.json'))
