<#
.SYNOPSIS  One-command local setup with Docker Compose (Windows PowerShell / PowerShell 7).
.USAGE     .\scripts\setup-local.ps1            # first run / start
           .\scripts\setup-local.ps1 -Fresh     # wipe DB + Redis volumes and rebuild
           .\scripts\setup-local.ps1 -Down      # stop everything
#>
param(
    [switch]$Fresh,
    [switch]$Down
)
$ErrorActionPreference = 'Stop'
Set-Location (Join-Path $PSScriptRoot '..')

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    throw 'Docker is not installed or not in PATH. Install Docker Desktop first.'
}

if ($Down)  { docker compose down; return }
if ($Fresh) { docker compose down -v }

if (-not (Test-Path .env)) {
    Copy-Item .env.docker.example .env
    Write-Host 'Created .env from .env.docker.example' -ForegroundColor Green
}

# APP_KEY must be in .env BEFORE the containers are created. They read .env once, at
# creation; and while APP_KEY exists in their environment, even empty, Laravel ignores
# the value in the file. (Generating it afterwards and restarting leaves every page 500.)
$envPath = Join-Path (Get-Location) '.env'
$envContent = [IO.File]::ReadAllText($envPath)
if ($envContent -match '(?m)^APP_KEY=[ \t]*\r?$') {
    $bytes = New-Object byte[] 32
    [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    $key = 'base64:' + [Convert]::ToBase64String($bytes)
    $envContent = [regex]::Replace($envContent, '(?m)^APP_KEY=[ \t]*(\r?)$', "APP_KEY=$key`$1")
    [IO.File]::WriteAllText($envPath, $envContent)   # UTF-8 without BOM
    Write-Host 'Generated APP_KEY in .env' -ForegroundColor Green
}

# Recreates any container whose settings changed, including after an .env edit.
docker compose up -d --build
if ($LASTEXITCODE -ne 0) { throw 'docker compose up failed. See: docker compose logs app' }

Write-Host "`nApp:    http://localhost:8000  (first start installs dependencies: allow a few minutes)" -ForegroundColor Cyan
Write-Host   'Reverb: ws://localhost:8080'            -ForegroundColor Cyan
Write-Host   'Logs:   docker compose logs -f app'
Write-Host   'Tests:  docker compose exec app php artisan test'
