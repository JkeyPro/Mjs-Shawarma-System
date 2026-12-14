# First-time setup for MJ's Shawarma System (Windows PowerShell 5.1+).
# Run from the project folder:
#   powershell -ExecutionPolicy Bypass -File .\setup.ps1
# Safe to run again: it keeps an existing .env and skips accounts that exist.

$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot

function Write-Step($message) { Write-Host "`n==> $message" -ForegroundColor Cyan }

function Invoke-Checked {
    param([string]$Description, [scriptblock]$Command)
    & $Command
    if ($LASTEXITCODE -ne 0) {
        throw "$Description failed (exit code $LASTEXITCODE)."
    }
}

function New-Secret {
    $bytes = New-Object byte[] 24
    [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    # URL-safe characters only, so the value needs no quoting in .env.
    return ([Convert]::ToBase64String($bytes)).Replace('+', '-').Replace('/', '_').TrimEnd('=')
}

function New-AppKey {
    $bytes = New-Object byte[] 32
    [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    return 'base64:' + [Convert]::ToBase64String($bytes)
}

function Write-Utf8NoBom($path, $text) {
    # Docker Compose misreads .env files that start with a UTF-8 BOM.
    [System.IO.File]::WriteAllText((Join-Path $PSScriptRoot $path), $text, (New-Object System.Text.UTF8Encoding($false)))
}

Write-Step 'Checking requirements'
if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    throw 'Docker is not installed. Install Docker Desktop first.'
}
if (-not (Get-Command node -ErrorAction SilentlyContinue)) {
    throw 'Node.js is not installed. Install Node.js 20.19+ or 22.12+ first.'
}
docker info --format '{{.ServerVersion}}' *> $null
if ($LASTEXITCODE -ne 0) {
    throw 'Docker Desktop is not running. Start it, wait until it says "running", then run this script again.'
}
Write-Host "Docker OK, Node $(node -v)"

Write-Step 'Creating .env (local passwords and app key)'
if (Test-Path .env) {
    # Keep values that are set; fill in any that are blank or missing (for
    # example after "Copy-Item .env.example .env").
    $lines = [System.Collections.Generic.List[string]](Get-Content .env)
    $generated = [ordered]@{
        POSTGRES_DB                = { 'shawarma' }
        POSTGRES_USER              = { 'shawarma' }
        POSTGRES_PASSWORD          = { New-Secret }
        SHAWARMA_APP_PASSWORD      = { New-Secret }
        SHAWARMA_MIGRATOR_PASSWORD = { New-Secret }
        SHAWARMA_TEST_PASSWORD     = { New-Secret }
        APP_KEY                    = { New-AppKey }
    }
    $filled = @()
    foreach ($key in $generated.Keys) {
        $index = -1
        for ($i = 0; $i -lt $lines.Count; $i++) {
            if ($lines[$i] -match "^\s*$key\s*=") { $index = $i; break }
        }
        if ($index -ge 0 -and $lines[$index] -match "^\s*$key\s*=\s*\S") { continue }
        $value = "$key=$(& $generated[$key])"
        if ($index -ge 0) { $lines[$index] = $value } else { $lines.Add($value) }
        $filled += $key
    }
    if ($filled.Count -gt 0) {
        Write-Utf8NoBom '.env' (($lines -join "`n") + "`n")
        Write-Host "Filled in: $($filled -join ', ')"
        if (docker volume ls -q --filter name=^mjsshawarmasystem_postgres_data$) {
            Write-Warning ('The database volume already exists and still uses its old passwords. ' +
                'If the next steps fail with "password authentication failed", run ' +
                '"docker compose down -v" (this deletes local data) and run this script again.')
        }
    } else {
        Write-Host '.env already complete, keeping it.'
    }
} else {
    $envText = @"
POSTGRES_DB=shawarma
POSTGRES_USER=shawarma
POSTGRES_PASSWORD=$(New-Secret)

SHAWARMA_APP_PASSWORD=$(New-Secret)
SHAWARMA_MIGRATOR_PASSWORD=$(New-Secret)
SHAWARMA_TEST_PASSWORD=$(New-Secret)

APP_KEY=$(New-AppKey)
"@
    Write-Utf8NoBom '.env' ($envText -replace "`r`n", "`n")
    Write-Host 'Created .env with random passwords.'
}

Write-Step 'Building and starting the database and API (first run takes a few minutes)'
Invoke-Checked 'Starting containers' { docker compose up -d --build db backend }

Write-Step 'Creating the database tables'
Invoke-Checked 'Migrations' { docker compose --profile migration run --rm backend-migrate }

Write-Step 'Creating the default manager and cashier accounts'
Invoke-Checked 'Seeding' { docker compose --profile migration run --rm backend-migrate php artisan db:seed --force }

Write-Step 'Installing frontend packages'
if (-not (Test-Path frontend\.env.local)) {
    Copy-Item frontend\.env.example frontend\.env.local
}
Push-Location frontend
try {
    Invoke-Checked 'npm install' { npm install --no-audit --no-fund }
} finally {
    Pop-Location
}

Write-Host "`nSetup complete." -ForegroundColor Green
Write-Host @'

Start the website:
    cd frontend
    npm run dev
Then open http://localhost:5173  (API: http://localhost:8000)

Staff logins (local only):
    Manager  manager@mjshawarma.local  /  Manager@12345
    Cashier  cashier@mjshawarma.local  /  Cashier@12345
'@
