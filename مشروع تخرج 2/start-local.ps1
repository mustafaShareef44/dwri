$ErrorActionPreference = 'Stop'
$phpCommand = Get-Command php.exe -ErrorAction SilentlyContinue
if ($phpCommand) {
    $phpPath = $phpCommand.Source
} else {
    $phpPath = 'C:\wamp64\bin\php\php8.3.28\php.exe'
}
if (-not (Test-Path -LiteralPath $phpPath)) {
    throw "PHP executable not found: $phpPath. Install/start WAMP or update start-local.ps1."
}
if (-not (Test-Path -LiteralPath (Join-Path $PSScriptRoot '.env'))) {
    throw 'The local .env file is missing. Do not run the installer over an existing database; review docs/05-database-design.md first.'
}
Write-Host 'Dawri local development server: http://127.0.0.1:8088'
Write-Host 'Press Ctrl+C to stop the server.'
Push-Location $PSScriptRoot
try {
    & $phpPath -S 127.0.0.1:8088 -t $PSScriptRoot router.php
} finally {
    Pop-Location
}
