<#
.SYNOPSIS  Deploy to Vercel and run migrations against the REMOTE database.
.USAGE     .\scripts\deploy-vercel.ps1                # preview deployment
           .\scripts\deploy-vercel.ps1 -Prod          # production deployment
           .\scripts\deploy-vercel.ps1 -Prod -Migrate # production + migrate
.NOTES     Vercel has no release/command hook for PHP, so migrations run from your machine
           using the production DB_URL (never commit it).
#>
param(
    [switch]$Prod,
    [switch]$Migrate
)
$ErrorActionPreference = 'Stop'
Set-Location (Join-Path $PSScriptRoot '..')

if (-not (Get-Command vercel -ErrorAction SilentlyContinue)) {
    Write-Host 'Vercel CLI missing. Install with: npm i -g vercel' -ForegroundColor Yellow
    throw 'vercel CLI not found'
}

# Frontend assets are built here and uploaded; Vercel doesn't build them. Vite reads .env
# and then .env.production on top, so production's public Pusher values must be there:
# without them the live chat would try to reach Reverb on localhost.
if (-not ((Test-Path .env.production) -and (Select-String -Path .env.production -Pattern '^VITE_PUSHER_APP_KEY=\S' -Quiet))) {
    throw 'Create .env.production with VITE_PUSHER_APP_KEY and VITE_PUSHER_APP_CLUSTER (see .env.vercel.example).'
}
npm install --no-audit --no-fund
if ($LASTEXITCODE -ne 0) { throw 'npm install failed' }
npm run build -- --mode production
if ($LASTEXITCODE -ne 0) { throw 'frontend build failed' }

# Production-only composer install to keep the bundle small
composer install --no-dev --optimize-autoloader --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'composer install failed' }

if ($Migrate) {
    $dbUrl = Read-Host 'Remote DB_URL (input hidden)' -AsSecureString
    $bstr  = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($dbUrl)
    try {
        $env:DB_CONNECTION = 'pgsql'      # change to mysql if you use MySQL
        $env:DB_URL        = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr)
        php artisan migrate --force
        if ($LASTEXITCODE -ne 0) { throw 'migration failed' }
    } finally {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
        Remove-Item Env:\DB_URL, Env:\DB_CONNECTION -ErrorAction SilentlyContinue
    }
}

if ($Prod) { vercel deploy --prod } else { vercel deploy }
