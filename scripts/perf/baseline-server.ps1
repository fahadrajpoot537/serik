# Read-only inventory for the IIS host. Prints UNKNOWN instead of guessing.
# Does not change IIS, PHP, MySQL, files, or the database.
# Does not print passwords, keys, tokens, or Set-Cookie values.
#
# On the live server:
#   powershell -NoProfile -ExecutionPolicy Bypass -File C:\project\serik\scripts\perf\baseline-server.ps1
#
# Rollback: delete this file. It does not change the site.

[CmdletBinding()]
param(
    [string]$AppRoot = '',
    [int]$SlowMs = 5000,
    [int]$LogTailLines = 20000
)

$ErrorActionPreference = 'Continue'

function Write-Section {
    param([string]$Title)
    Write-Output ''
    Write-Output ('===== ' + $Title + ' =====')
}

function Write-Unknown {
    param([string]$Item, [string]$Command)
    Write-Output ($Item + '=UNKNOWN')
    Write-Output ('check: ' + $Command)
}

function Read-AllowlistedEnv {
    param([string]$Path)
    $allow = @(
        'APP_ENV', 'CACHE_STORE', 'SESSION_DRIVER', 'SESSION_CONNECTION', 'SESSION_STORE',
        'QUEUE_CONNECTION', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE',
        'REDIS_HOST', 'REDIS_PORT', 'GEO_BLOCK_ENABLED', 'OCTANE_SERVER', 'SERIK_HOMEPAGE_TTL'
    )
    if (-not (Test-Path -LiteralPath $Path)) {
        Write-Unknown -Item '.env' -Command ('Test-Path ' + $Path)
        return
    }
    $seen = @{}
    foreach ($line in Get-Content -LiteralPath $Path) {
        if ($line -match '^\s*#' -or $line -notmatch '^\s*([A-Za-z0-9_]+)\s*=\s*(.*)$') { continue }
        $key = $Matches[1]
        if ($key -match 'PASSWORD|SECRET|KEY|TOKEN|PRIVATE|AWS_') { continue }
        if ($allow -notcontains $key) { continue }
        $value = $Matches[2].Trim().Trim('"').Trim("'")
        if ($value -match 'PASSWORD|SECRET|BEGIN ') { $value = 'REDACTED' }
        $seen[$key] = $value
    }
    foreach ($key in $allow) {
        if ($seen.ContainsKey($key)) {
            Write-Output ('{0}={1}' -f $key, $seen[$key])
        } else {
            Write-Output ('{0}=ABSENT' -f $key)
        }
    }
}

if (-not $AppRoot) {
    if ($env:SERIK_APP_ROOT) { $AppRoot = $env:SERIK_APP_ROOT }
    elseif (Test-Path 'C:\project\serik\artisan') { $AppRoot = 'C:\project\serik' }
    else { $AppRoot = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path }
}

Write-Section 'host'
try {
    $os = Get-CimInstance Win32_OperatingSystem
    $cpu = Get-CimInstance Win32_Processor | Select-Object -First 1
    $totalMb = [math]::Round($os.TotalVisibleMemorySize / 1024, 0)
    $freeMb = [math]::Round($os.FreePhysicalMemory / 1024, 0)
    Write-Output ('computer=' + $env:COMPUTERNAME)
    Write-Output ('os=' + $os.Caption + ' ' + $os.Version)
    Write-Output ('cpu=' + $cpu.Name)
    Write-Output ('logical_processors=' + $cpu.NumberOfLogicalProcessors)
    Write-Output ('ram_total_mb=' + $totalMb)
    Write-Output ('ram_free_mb=' + $freeMb)
} catch {
    Write-Unknown -Item 'host' -Command 'Get-CimInstance Win32_OperatingSystem; Get-CimInstance Win32_Processor'
}

Write-Section 'php-processes'
$phpProcs = Get-CimInstance Win32_Process -ErrorAction SilentlyContinue |
    Where-Object { $_.Name -match '^(php|php-cgi|php-win)\.exe$' }
if (-not $phpProcs) {
    Write-Output 'php_processes=NONE'
} else {
    foreach ($proc in $phpProcs) {
        $cmd = [string]$proc.CommandLine
        if ($cmd -match 'PASSWORD|SECRET|APP_KEY') { $cmd = 'REDACTED' }
        $mb = [math]::Round($proc.WorkingSetSize / 1MB, 1)
        Write-Output ('pid={0} name={1} ram_mb={2} cmd={3}' -f $proc.ProcessId, $proc.Name, $mb, $cmd)
    }
}

Write-Section 'php-binaries'
$candidates = New-Object System.Collections.Generic.List[string]
$cmdPhp = Get-Command php.exe -ErrorAction SilentlyContinue
if ($cmdPhp) { $candidates.Add($cmdPhp.Source) }
foreach ($path in @(
    'C:\php85\php.exe', 'C:\php84\php.exe', 'C:\php\php.exe',
    'C:\xampp\php\php.exe', 'C:\Program Files\PHP\php.exe'
)) {
    if (Test-Path -LiteralPath $path) { $candidates.Add($path) }
}
$fastCgiPhp = @()
$appHost = Join-Path $env:windir 'system32\inetsrv\config\applicationHost.config'
if (Test-Path -LiteralPath $appHost) {
    [xml]$xml = Get-Content -LiteralPath $appHost
    $apps = $xml.SelectNodes('//fastCgi/application')
    foreach ($app in $apps) {
        $full = [string]$app.fullPath
        if ($full) {
            $fastCgiPhp += $full
            if (Test-Path -LiteralPath $full) { $candidates.Add($full) }
        }
        Write-Output ('fastcgi fullPath={0} maxInstances={1} instanceMaxRequests={2} activityTimeout={3} requestTimeout={4} queueLength={5}' -f `
            $app.fullPath, $app.maxInstances, $app.instanceMaxRequests, $app.activityTimeout, $app.requestTimeout, $app.queueLength)
    }
    if (-not $apps -or $apps.Count -eq 0) {
        Write-Unknown -Item 'fastcgi' -Command ("Select-String -Path '" + $appHost + "' -Pattern 'fastCgi|maxInstances|activityTimeout|requestTimeout'")
    }
} else {
    Write-Unknown -Item 'applicationHost.config' -Command ('Test-Path ''' + $appHost + '''')
}

$seenPhp = @{}
foreach ($exe in $candidates) {
    if ($seenPhp.ContainsKey($exe)) { continue }
    $seenPhp[$exe] = $true
    Write-Output ('binary=' + $exe)
    & $exe -v 2>&1 | Select-Object -First 2 | ForEach-Object { Write-Output ('version=' + $_) }
    $keys = 'opcache.enable|opcache.memory_consumption|opcache.max_accelerated_files|opcache.validate_timestamps|opcache.revalidate_freq|opcache.jit|memory_limit|max_execution_time|Loaded Configuration File'
    & $exe -i 2>&1 | Select-String -Pattern $keys | ForEach-Object { Write-Output $_.Line.Trim() }
}

if ($fastCgiPhp.Count -eq 0) {
    Write-Output 'iis_php_fullPath=UNKNOWN (no fastCgi application node read)'
}

Write-Section 'app-pool'
$appcmd = Join-Path $env:windir 'system32\inetsrv\appcmd.exe'
if (Test-Path -LiteralPath $appcmd) {
    & $appcmd list apppool /text:name 2>&1 | ForEach-Object { Write-Output ('pool=' + $_) }
    Write-Output '--- pool settings (queueLength, idleTimeout, periodicRestart, maxProcesses) ---'
    & $appcmd list apppool /config 2>&1 |
        Select-String -Pattern 'APPPOOL|queueLength|idleTimeout|periodicRestart|maxProcesses|rapidFailProtection|identityType' |
        ForEach-Object { Write-Output $_.Line.Trim() }
} else {
    Write-Unknown -Item 'appcmd' -Command ('Test-Path ''' + $appcmd + '''')
}

Write-Section 'drivers'
$envFile = Join-Path $AppRoot '.env'
Write-Output ('app_root=' + $AppRoot)
Read-AllowlistedEnv -Path $envFile
$artisan = Join-Path $AppRoot 'artisan'
$phpForArtisan = $candidates | Where-Object { $_ -match 'php\.exe$' -and (Test-Path -LiteralPath $_) } | Select-Object -First 1
if ((Test-Path -LiteralPath $artisan) -and $phpForArtisan) {
    foreach ($key in @('cache.default', 'session.driver', 'session.block', 'queue.default')) {
        $shown = & $phpForArtisan $artisan config:show $key --no-ansi 2>&1 | Out-String
        $shown = ($shown -split "`r?`n" | Where-Object { $_ -and $_ -notmatch 'PASSWORD|SECRET|APP_KEY' } | Select-Object -First 3) -join ' | '
        Write-Output ('config ' + $key + '=' + $shown.Trim())
    }
} else {
    Write-Unknown -Item 'artisan config:show' -Command ('Set SERIK_PHP_EXE and run: php ' + $artisan + ' config:show cache.default')
}

Write-Section 'scheduler-and-workers'
try {
    $tasks = & schtasks.exe /Query /FO CSV /NH 2>&1
    $hit = @($tasks | Where-Object { $_ -match 'serik|artisan|php' })
    if ($hit.Count -eq 0) {
        Write-Output 'scheduled_tasks_matching_serik_or_php=NONE'
        Write-Output 'check: schtasks /Query /FO LIST /V'
    } else {
        $hit | Select-Object -First 30 | ForEach-Object { Write-Output $_ }
    }
} catch {
    Write-Unknown -Item 'schtasks' -Command 'schtasks /Query /FO LIST /V'
}
$workers = @($phpProcs | Where-Object { $_.CommandLine -match 'queue:work|schedule:run|octane' })
if ($workers.Count -eq 0) {
    Write-Output 'queue_or_schedule_processes=NONE'
} else {
    foreach ($proc in $workers) {
        Write-Output ('worker pid={0} cmd={1}' -f $proc.ProcessId, $proc.CommandLine)
    }
}

Write-Section 'iis-slow-requests'
$logRoot = Join-Path $env:SystemDrive 'inetpub\logs\LogFiles'
if (-not (Test-Path -LiteralPath $logRoot)) {
    Write-Unknown -Item 'iis_logs' -Command ('Get-ChildItem ''' + $logRoot + '''')
} else {
    $latest = Get-ChildItem -Path $logRoot -Recurse -Filter '*.log' -ErrorAction SilentlyContinue |
        Sort-Object LastWriteTime -Descending |
        Select-Object -First 1
    if (-not $latest) {
        Write-Unknown -Item 'iis_log_file' -Command ('Get-ChildItem ''' + $logRoot + ''' -Recurse -Filter *.log')
    } else {
        Write-Output ('log=' + $latest.FullName)
        $fields = $null
        foreach ($head in (Get-Content -LiteralPath $latest.FullName -TotalCount 40)) {
            if ($head -like '#Fields:*') {
                $fields = $head.Substring(8).Trim() -split '\s+'
            }
        }
        $slow = New-Object System.Collections.Generic.List[object]
        $lineNo = 0
        Get-Content -LiteralPath $latest.FullName -Tail $LogTailLines | ForEach-Object {
            $lineNo++
            if ($_ -like '#Fields:*') {
                $fields = $_.Substring(8).Trim() -split '\s+'
                return
            }
            if ($_ -like '#*' -or -not $fields) { return }
            $parts = $_ -split ' '
            if ($parts.Count -lt $fields.Count) { return }
            $map = @{}
            for ($i = 0; $i -lt $fields.Count; $i++) { $map[$fields[$i]] = $parts[$i] }
            $taken = 0
            if (-not [int]::TryParse([string]$map['time-taken'], [ref]$taken)) { return }
            if ($taken -lt $SlowMs) { return }
            $stem = [string]$map['cs-uri-stem']
            if (-not $stem) { $stem = 'UNKNOWN' }
            $slow.Add([pscustomobject]@{ Ms = $taken; Status = $map['sc-status']; Stem = $stem }) | Out-Null
        }
        if (-not $fields) {
            Write-Unknown -Item 'iis_fields' -Command ('Select-String -Path ''' + $latest.FullName + ''' -Pattern ''#Fields:'' | Select-Object -Last 1')
        } elseif ($slow.Count -eq 0) {
            Write-Output ('slow_over_' + $SlowMs + 'ms_in_tail=NONE')
        } else {
            $slow | Sort-Object Ms -Descending | Select-Object -First 20 | ForEach-Object {
                Write-Output ('ms={0} status={1} path={2}' -f $_.Ms, $_.Status, $_.Stem)
            }
        }
    }
}

Write-Section 'slow-query-log'
$iniHits = @()
foreach ($dir in @(
    'C:\xampp\mysql\bin', 'C:\ProgramData\MySQL', 'C:\Program Files\MySQL', 'C:\Program Files\MariaDB'
)) {
    if (Test-Path -LiteralPath $dir) {
        $iniHits += Get-ChildItem -Path $dir -Recurse -Include 'my.ini', 'my.cnf' -ErrorAction SilentlyContinue
    }
}
if (-not $iniHits) {
    Write-Output 'my_ini=NONE_FOUND'
} else {
    foreach ($ini in $iniHits | Select-Object -First 3) {
        Write-Output ('my_ini=' + $ini.FullName)
        Select-String -LiteralPath $ini.FullName -Pattern '^\s*(slow_query_log|slow_query_log_file|long_query_time|datadir)\s*=' |
            ForEach-Object { Write-Output $_.Line.Trim() }
    }
}
Write-Output 'live_values=UNKNOWN until MySQL accepts a local read-only login. Do not put the password on the command line.'
Write-Output "check: mysql -e `"SHOW VARIABLES WHERE Variable_name IN ('version','slow_query_log','slow_query_log_file','long_query_time','innodb_buffer_pool_size');`""

Write-Section 'done'
Write-Output 'No IIS, PHP, or database setting was changed.'
