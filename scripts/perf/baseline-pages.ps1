# Read-only page timing. One request at a time. Not a load test.
# Does not send a cookie jar, does not run requests in parallel, and drops cookie response lines before printing.
#
# Outside the server (includes network):
#   powershell -NoProfile -ExecutionPolicy Bypass -File scripts\perf\baseline-pages.ps1
#
# On the IIS server, skip the public network hop:
#   powershell -NoProfile -ExecutionPolicy Bypass -File scripts\perf\baseline-pages.ps1 -ResolveToLocalhost
#
# php_wait_s = TTFB minus TLS-handshake time. Compare favicon (static) with /health/live (PHP, no SQL).
# The gap is IIS queue plus PHP. It is not "PHP boot" by itself.
#
# Rollback: delete this file. It does not change the site.

[CmdletBinding()]
param(
    [string]$BaseUrl = 'https://serik.ca',
    [int]$Samples = 1,
    [int]$TimeoutSec = 70,
    [switch]$ResolveToLocalhost,
    [string]$OutDir = ''
)

$ErrorActionPreference = 'Stop'

if ($Samples -lt 1 -or $Samples -gt 3) {
    throw 'Samples must be 1, 2, or 3. This script is sequential on purpose and is not a load test.'
}
if ($TimeoutSec -lt 5 -or $TimeoutSec -gt 90) {
    throw 'TimeoutSec must be between 5 and 90.'
}

$curl = Get-Command curl.exe -ErrorAction SilentlyContinue
if (-not $curl) {
    throw 'curl.exe was not found. Windows 10 includes it at C:\Windows\System32\curl.exe.'
}

$BaseUrl = $BaseUrl.TrimEnd('/')
$uri = [Uri]$BaseUrl
if ($uri.Scheme -ne 'https' -and $uri.Scheme -ne 'http') {
    throw 'BaseUrl must be http or https.'
}

$pages = @(
    @{ Name = 'static-favicon'; Path = '/favicon.ico' },
    @{ Name = 'php-health-live'; Path = '/health/live' },
    @{ Name = 'homepage'; Path = '/' },
    @{ Name = 'etobicoke'; Path = '/ontario/etobicoke-houses-for-sale' },
    @{ Name = 'contact'; Path = '/contact-us' },
    @{ Name = 'agent-contact'; Path = '/agents/126/contact' },
    @{ Name = 'blogs'; Path = '/blogs' },
    @{ Name = 'free-home-evaluation'; Path = '/free-home-evaluation' },
    @{ Name = 'tips'; Path = '/tips-for-home-selling' },
    @{ Name = 'appointment'; Path = '/appointment-scheduler' },
    @{ Name = 'mortgage'; Path = '/mortgage-calculator' },
    @{ Name = 'cash-back'; Path = '/cash-back-calculator' },
    @{ Name = 'map'; Path = '/map' },
    @{ Name = 'about'; Path = '/about-us' },
    @{ Name = 'our-services'; Path = '/our-services' },
    @{ Name = 'property'; Path = '/properties/296-the-kingsway-na-toronto-on-m9a-3v1-w13585264' },
    @{ Name = 'map-api'; Path = '/api/v1/map-properties?south=43.6&north=43.8&west=-79.6&east=-79.2&zoom=12' }
)

if (-not $OutDir) {
    $OutDir = Join-Path $env:TEMP ('serik-perf-pages-' + (Get-Date -Format 'yyyyMMdd-HHmmss'))
}
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null
$csvPath = Join-Path $OutDir 'pages.csv'

$resolveArgs = @()
if ($ResolveToLocalhost) {
    $port = if ($uri.Port -gt 0) { $uri.Port } elseif ($uri.Scheme -eq 'https') { 443 } else { 80 }
    $resolveArgs = @('--resolve', ('{0}:{1}:127.0.0.1' -f $uri.Host, $port))
    Write-Output ('mode=on-server resolve={0}:{1}:127.0.0.1' -f $uri.Host, $port)
} else {
    Write-Output 'mode=external (DNS, connect, and TLS are included in TTFB)'
}
Write-Output ('base={0} samples={1} timeout={2}s out={3}' -f $BaseUrl, $Samples, $TimeoutSec, $OutDir)

$rows = New-Object System.Collections.Generic.List[object]

function Get-HeaderValue {
    param([string]$Text, [string]$Name)
    foreach ($line in ($Text -split "`r?`n")) {
        if ($line -match '^(?i)set-cookie:') { continue }
        if ($line -match ('^(?i)' + [regex]::Escape($Name) + ':\s*(.*)$')) {
            return $Matches[1].Trim()
        }
    }
    return ''
}

foreach ($sample in 1..$Samples) {
    foreach ($page in $pages) {
        $url = $BaseUrl + $page.Path
        $headerFile = Join-Path $OutDir ('hdr-' + $sample + '-' + $page.Name + '.txt')
        $fmt = 'code:%{http_code} dns:%{time_namelookup} connect:%{time_connect} tls:%{time_appconnect} ttfb:%{time_starttransfer} total:%{time_total} size:%{size_download}'
        $curlArgs = @(
            '-sS', '-o', 'NUL', '-D', $headerFile,
            '-A', 'SerikBaseline/1',
            '-m', "$TimeoutSec",
            '--max-redirs', '2', '-L',
            '-w', $fmt
        ) + $resolveArgs + @($url)

        $raw = ''
        $curlError = ''
        try {
            $raw = (& curl.exe @curlArgs 2>&1 | Out-String).Trim()
        } catch {
            $curlError = $_.Exception.Message
        }

        $headers = ''
        if (Test-Path -LiteralPath $headerFile) {
            $headers = Get-Content -LiteralPath $headerFile -Raw -ErrorAction SilentlyContinue
            Remove-Item -LiteralPath $headerFile -Force -ErrorAction SilentlyContinue
        }
        if ($headers -match '(?i)set-cookie:') {
            $headers = (($headers -split "`r?`n") | Where-Object { $_ -notmatch '^(?i)set-cookie:' }) -join "`n"
        }

        $code = ''; $dns = ''; $connect = ''; $tls = ''; $ttfb = ''; $total = ''; $size = ''
        if ($raw -match 'code:(\S+) dns:(\S+) connect:(\S+) tls:(\S+) ttfb:(\S+) total:(\S+) size:(\S+)') {
            $code = $Matches[1]; $dns = $Matches[2]; $connect = $Matches[3]; $tls = $Matches[4]
            $ttfb = $Matches[5]; $total = $Matches[6]; $size = $Matches[7]
        } else {
            $curlError = if ($curlError) { $curlError } else { $raw }
        }

        $phpWait = ''
        $tlsN = 0.0; $ttfbN = 0.0
        if ([double]::TryParse($tls, [ref]$tlsN) -and [double]::TryParse($ttfb, [ref]$ttfbN) -and $ttfbN -gt 0) {
            $phpWait = [string]([math]::Round($ttfbN - $tlsN, 3))
        }

        $cache = @(
            (Get-HeaderValue -Text $headers -Name 'X-Serik-Homepage-Cache'),
            (Get-HeaderValue -Text $headers -Name 'X-Serik-Guest-Cache'),
            (Get-HeaderValue -Text $headers -Name 'X-Serik-Ontario-Cache')
        ) | Where-Object { $_ } | Select-Object -First 1
        if (-not $cache) { $cache = 'none' }

        $row = [pscustomobject]@{
            sample      = $sample
            name        = $page.Name
            code        = $code
            dns_s       = $dns
            connect_s   = $connect
            tls_s       = $tls
            ttfb_s      = $ttfb
            total_s     = $total
            php_wait_s  = $phpWait
            size_bytes  = $size
            cache       = $cache
            powered_by  = (Get-HeaderValue -Text $headers -Name 'X-Powered-By')
            server      = (Get-HeaderValue -Text $headers -Name 'Server')
            error       = $curlError
        }
        $rows.Add($row) | Out-Null
        Write-Output ('{0} sample={1} code={2} dns={3} connect={4} tls={5} ttfb={6} total={7} php_wait={8} size={9} cache={10}' -f `
            $row.name, $row.sample, $row.code, $row.dns_s, $row.connect_s, $row.tls_s, $row.ttfb_s, $row.total_s, $row.php_wait_s, $row.size_bytes, $row.cache)
    }
}

$rows | Export-Csv -NoTypeInformation -Encoding UTF8 -Path $csvPath
Write-Output ('csv=' + $csvPath)
Write-Output 'php_wait_s = ttfb_s - tls_s. Subtract static-favicon php_wait_s from php-health-live php_wait_s for a closer PHP-vs-static gap. Run once with -ResolveToLocalhost on the server and once without it from outside.'
