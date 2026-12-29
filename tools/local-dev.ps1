[CmdletBinding()]
param(
    [ValidateSet('Start', 'Status', 'Watch', 'Install')]
    [string] $Mode = 'Start'
)

$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
$backend = Join-Path $repo 'my-bagisto-store'
$publicPath = Join-Path $backend 'public'
$router = Join-Path $backend 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'
$php = 'D:\php.exe'
$mysqlHome = 'D:\phpstudy_pro\Extensions\MySQL5.7.26'
$mysql = Join-Path $mysqlHome 'bin/mysqld.exe'
$mysqlIni = Join-Path $mysqlHome 'my.ini'
$mysqlData = Join-Path $mysqlHome 'data'
$logDir = Join-Path $backend 'storage/logs/local-dev'
$dbCheck = Join-Path $PSScriptRoot 'local-dev-db-check.php'
$localEnv = Join-Path $repo '.env.development.local'

if ($Mode -eq 'Install') {
    $startup = [Environment]::GetFolderPath('Startup')
    if (!$startup -or !(Test-Path -LiteralPath $startup -PathType Container)) {
        throw 'The current user does not have a Windows Startup folder.'
    }
    $target = Join-Path $env:SystemRoot 'System32/WindowsPowerShell/v1.0/powershell.exe'
    $arguments = '-NoLogo -NoProfile -NonInteractive -WindowStyle Hidden -File "{0}" -Mode Watch' -f $PSCommandPath
    $shortcutFile = Join-Path $startup 'SummonMecha-LocalDev.lnk'
    $shell = New-Object -ComObject WScript.Shell
    $shortcut = $shell.CreateShortcut($shortcutFile)
    if ((Test-Path -LiteralPath $shortcutFile) -and
        ($shortcut.TargetPath -ine $target -or $shortcut.Arguments -ne $arguments)) {
        throw 'A different startup shortcut already uses this name.'
    }
    $shortcut.TargetPath = $target
    $shortcut.Arguments = $arguments
    $shortcut.WorkingDirectory = $repo
    $shortcut.Description = 'Keep the Summon Mecha local preview available after sign-in.'
    $shortcut.WindowStyle = 7
    $shortcut.Save()

    $saved = $shell.CreateShortcut($shortcutFile)
    if ($saved.TargetPath -ine $target -or $saved.Arguments -ne $arguments) {
        throw 'Could not verify the Windows Startup shortcut.'
    }
    Start-Process -FilePath $target -ArgumentList $arguments -WorkingDirectory $repo -WindowStyle Hidden | Out-Null
    Write-Output "Windows sign-in startup configured at $shortcutFile"
    return
}

function Get-LocalListener {
    param([int] $Port)
    Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue |
        Where-Object { $_.LocalAddress -in @('127.0.0.1', '0.0.0.0', '::', '::1') }
}

function Invoke-LocalDatabaseCheck {
    param([string] $Argument)
    $previousPreference = $ErrorActionPreference
    try {
        $ErrorActionPreference = 'Continue'
        $result = & $php $dbCheck $Argument 2>&1
    } finally {
        $ErrorActionPreference = $previousPreference
    }
    if ($LASTEXITCODE -ne 0) { throw ($result -join ' ') }
    return $result
}

function Wait-LocalPort {
    param([int] $Port, [Diagnostics.Process] $Child)
    for ($attempt = 0; $attempt -lt 48; $attempt++) {
        if ($Child.HasExited) { throw "The service for port $Port exited. Check $logDir." }
        if (Get-LocalListener $Port) { return }
        Start-Sleep -Milliseconds 300
    }
    throw "The service for port $Port did not become ready. Check $logDir."
}

function Sync-LocalServices {
    param([switch] $ReadOnly)

    foreach ($file in @($php, $router, $mysql, $mysqlIni, $dbCheck, $localEnv, (Join-Path $backend '.env'))) {
        if (!(Test-Path -LiteralPath $file -PathType Leaf)) { throw "Missing local dependency: $file" }
    }

    $api = @(Get-Content -LiteralPath $localEnv | Where-Object { $_ -match '^\s*VITE_API_BASE_URL\s*=' })
    if ($api.Count -ne 1 -or $api[0] -notmatch '^VITE_API_BASE_URL=http://127\.0\.0\.1:(\d{1,5})/?\s*$') {
        throw 'Set a single loopback VITE_API_BASE_URL with a fixed port in .env.development.local.'
    }
    $apiPort = [int] $Matches[1]
    $apiBase = "http://127.0.0.1:$apiPort"
    $dbPort = [int] (Invoke-LocalDatabaseCheck '--port')
    if ($apiPort -lt 1024 -or $apiPort -gt 65535 -or $apiPort -eq $dbPort) { throw 'Invalid fixed Laravel port.' }

    if (!(Get-LocalListener $dbPort)) {
        if ($ReadOnly) { throw "MySQL is not listening on $dbPort." }

        # PHPStudy may already be starting MySQL. Never open the same data files twice.
        if (Get-Process -Name mysqld,mariadbd -ErrorAction SilentlyContinue) {
            throw "A database process already exists but is not listening on $dbPort. Waiting before any new start."
        }

        $configText = Get-Content -LiteralPath $mysqlIni -Raw
        $dataSetting = [regex]::Match($configText, '(?mi)^\s*datadir\s*=\s*([^#;\r\n]+)')
        if (!$dataSetting.Success -or ![IO.Directory]::Exists($mysqlData) -or
            [IO.Path]::GetFullPath($dataSetting.Groups[1].Value.Trim().Trim('"')).TrimEnd('\') -ine [IO.Path]::GetFullPath($mysqlData).TrimEnd('\')) {
            throw 'PHPStudy my.ini does not point to the expected existing data directory.'
        }

        $mysqlSettings = @{
            FilePath = $mysql
            ArgumentList = @(('--defaults-file="{0}"' -f $mysqlIni), "--port=$dbPort", '--bind-address=127.0.0.1', '--console')
            WorkingDirectory = $mysqlHome
            WindowStyle = 'Hidden'
            PassThru = $true
            RedirectStandardOutput = Join-Path $logDir 'mysql.out.log'
            RedirectStandardError = Join-Path $logDir 'mysql.err.log'
        }
        $mysqlProcess = Start-Process @mysqlSettings
        Wait-LocalPort -Port $dbPort -Child $mysqlProcess
    }

    $databaseStatus = Invoke-LocalDatabaseCheck $mysqlData
    $listener = @(Get-LocalListener $apiPort)
    if (!$listener.Count) {
        if ($ReadOnly) { throw "Laravel is not listening on $apiPort." }

        # Use the same local environment file as the probe. Restore shell variables after spawning PHP.
        $envKeys = @('APP_ENV','APP_URL','DB_CONNECTION','DB_HOST','DB_PORT','DB_DATABASE','DB_USERNAME','DB_PASSWORD','DB_URL','APP_CONFIG_CACHE')
        $previousEnv = @{}
        try {
            foreach ($name in $envKeys) {
                $previousEnv[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
                [Environment]::SetEnvironmentVariable($name, $null, 'Process')
            }
            if (Test-Path -LiteralPath (Join-Path $backend 'bootstrap/cache/config.php')) {
                throw 'Laravel has a cached configuration. Clear it explicitly before starting the local development server.'
            }
            $env:APP_URL = $apiBase
            $phpSettings = @{
                FilePath = $php
                ArgumentList = @('-S', "127.0.0.1:$apiPort", ('"{0}"' -f $router))
                WorkingDirectory = $publicPath
                WindowStyle = 'Hidden'
                PassThru = $true
                RedirectStandardOutput = Join-Path $logDir 'laravel.out.log'
                RedirectStandardError = Join-Path $logDir 'laravel.err.log'
            }
            $phpProcess = Start-Process @phpSettings
        } finally {
            foreach ($name in $previousEnv.Keys) { [Environment]::SetEnvironmentVariable($name, $previousEnv[$name], 'Process') }
        }
        Wait-LocalPort -Port $apiPort -Child $phpProcess
        $listener = @(Get-LocalListener $apiPort)
    }

    $ownerIds = @($listener.OwningProcess | Sort-Object -Unique)
    if ($ownerIds.Count -ne 1 -or $listener.LocalAddress -contains '0.0.0.0' -or $listener.LocalAddress -contains '::') {
        throw "Port $apiPort is not bound exclusively to a local preview. No processes were stopped."
    }
    $process = Get-CimInstance Win32_Process -Filter "ProcessId=$($ownerIds[0])"
    $commandLine = ([string] $process.CommandLine).Replace('\', '/')
    if ($process.Name -ne 'php.exe' -or $commandLine.IndexOf($backend.Replace('\', '/'), [StringComparison]::OrdinalIgnoreCase) -lt 0 -or $commandLine -notmatch '\s-S\s') {
        throw "Port $apiPort is occupied by another service. No processes were stopped."
    }

    $output = & curl.exe --noproxy '*' --fail --silent --show-error --connect-timeout 2 --max-time 6 -H 'Accept: application/json' "$apiBase/api/scenes"
    if ($LASTEXITCODE -ne 0) { throw "Laravel is listening, but /api/scenes failed. Check $logDir." }
    $catalog = ($output -join '') | ConvertFrom-Json
    if ($catalog.data -isnot [array]) { throw 'The scene API did not return a catalog array.' }

    return "$databaseStatus | Laravel $apiBase (PID $($ownerIds[0])) | /api/scenes OK ($($catalog.data.Count) scenes)"
}

if ($Mode -eq 'Status') {
    Sync-LocalServices -ReadOnly
    return
}

New-Item -ItemType Directory -Force -Path $logDir | Out-Null
$mutex = [Threading.Mutex]::new($false, 'Local\SummonMechaDevServices')
$watchLock = $null
if ($Mode -eq 'Watch') {
    $watchLock = [Threading.Mutex]::new($false, 'Local\SummonMechaDevWatch')
    try { $isSupervisor = $watchLock.WaitOne(0) } catch [Threading.AbandonedMutexException] { $isSupervisor = $true }
    if (!$isSupervisor) {
        $watchLock.Dispose()
        $mutex.Dispose()
        return
    }
}
$lastStatus = ''
try {
    do {
        $locked = $false
        try {
            try { $locked = $mutex.WaitOne(1000) } catch [Threading.AbandonedMutexException] { $locked = $true }
            if (!$locked) { throw 'A local service check is already running.' }
            $status = Sync-LocalServices
        } catch {
            if ($Mode -ne 'Watch') { throw }
            $status = 'ERROR: ' + $_.Exception.Message
        } finally {
            if ($locked) { $mutex.ReleaseMutex() }
        }
        if ($status -ne $lastStatus) {
            "[{0}] {1}" -f (Get-Date -Format s), $status | Add-Content -LiteralPath (Join-Path $logDir 'watch.log') -Encoding UTF8
            Write-Output $status
            $lastStatus = $status
        }
        if ($Mode -eq 'Watch') { Start-Sleep -Seconds 15 }
    } while ($Mode -eq 'Watch')
} finally {
    $mutex.Dispose()
    if ($watchLock) {
        $watchLock.ReleaseMutex()
        $watchLock.Dispose()
    }
}
