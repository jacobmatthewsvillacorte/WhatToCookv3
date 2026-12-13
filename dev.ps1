<#
.SYNOPSIS
  Start WhatToCook for local development (Laravel API + Ionic app) in one command.

.DESCRIPTION
  Browser (default):  API on 127.0.0.1:8001, app on http://localhost:4200.
                      The app calls '/api', which `ng serve` proxies to Laravel
                      (frontend/proxy.conf.json). Same origin, so no CORS preflight per call,
                      and no slow localhost -> IPv6 fallback on Windows.
  -Phone:             API listens on your Wi-Fi network (0.0.0.0:8001) so a real Android
                      device can reach it. Prints the URL to set as the Android API
                      override in Chrome remote debugging, without editing source.
  -Fast:              Also caches Laravel config/routes/events (php artisan optimize).
                      Remember: after editing .env or routes, run `php artisan optimize:clear`.

  Requires PHP OPcache enabled in php.ini (see docs/14-performance-budget.md); without it
  every request recompiles Laravel and costs ~250 ms extra.

.EXAMPLE
  ./dev.ps1            # browser development
  ./dev.ps1 -Phone     # test on an Android phone over Wi-Fi
  ./dev.ps1 -Fast      # browser development with Laravel caches
#>
param(
    [switch]$Phone,
    [switch]$Fast
)

$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$backend = Join-Path $root 'whattocook-backend'
$frontend = Join-Path $root 'frontend'

# Warn early if OPcache is off: it is the single biggest latency cost on Windows.
$opcache = (& php -r 'echo extension_loaded("Zend OPcache") && ini_get("opcache.enable_cli") ? "on" : "off";')
if ($opcache -ne 'on') {
    Write-Warning 'PHP OPcache is OFF. Every API call will be ~250 ms slower. Enable zend_extension=opcache and opcache.enable_cli=1 in php.ini.'
}

Push-Location $backend
try {
    # Code from a pull/merge may need new columns; saving meals fails with a 500 until they exist.
    $pending = (& php artisan migrate:status 2>$null | Select-String 'Pending')
    if ($pending) {
        Write-Warning "$(@($pending).Count) database migration(s) pending. Run: cd whattocook-backend; php artisan migrate"
    }
    if ($Fast) {
        & php artisan optimize | Out-Null
        Write-Host 'Laravel config/routes cached. Run "php artisan optimize:clear" after editing .env or routes.' -ForegroundColor Yellow
    } else {
        & php artisan optimize:clear | Out-Null
    }
} finally {
    Pop-Location
}

$apiHost = if ($Phone) { '0.0.0.0' } else { '127.0.0.1' }
$api = Start-Process -FilePath 'php' -ArgumentList 'artisan', 'serve', "--host=$apiHost", '--port=8001' `
    -WorkingDirectory $backend -PassThru -NoNewWindow
Write-Host "API:  http://${apiHost}:8001  (pid $($api.Id))" -ForegroundColor Green

if ($Phone) {
    $ip = (Get-NetIPAddress -AddressFamily IPv4 |
        Where-Object { $_.PrefixOrigin -in 'Dhcp', 'Manual' -and $_.IPAddress -notlike '169.254.*' } |
        Select-Object -First 1).IPAddress
    Write-Host "Phone: in Chrome DevTools Console run localStorage.setItem('whattocook_android_api_base_url', 'http://${ip}:8001/api'); location.reload(); then run: cd frontend; npm run build:android:local" -ForegroundColor Cyan
    Write-Host 'Press Ctrl+C to stop the API.'
    try { Wait-Process -Id $api.Id } finally { Stop-Process -Id $api.Id -ErrorAction SilentlyContinue }
    return
}

Write-Host 'App:  http://localhost:4200  (API calls go through the /api proxy)' -ForegroundColor Green
Write-Host 'Press Ctrl+C to stop both.'
Push-Location $frontend
try {
    & npm start
} finally {
    Pop-Location
    Stop-Process -Id $api.Id -ErrorAction SilentlyContinue
}
