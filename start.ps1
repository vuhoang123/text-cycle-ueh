param([ValidateRange(1024, 65535)][int]$Port = 8765, [string]$ListenAddress = '127.0.0.1')
$ErrorActionPreference = 'Stop'
$taskBundledPhp = Join-Path $PSScriptRoot '.tools\php\php.exe'
$taskPhp = if (Test-Path -LiteralPath $taskBundledPhp) { $taskBundledPhp } else { (Get-Command php -ErrorAction Stop).Source }
Push-Location -LiteralPath $PSScriptRoot
try {
    if (-not (Test-Path -LiteralPath 'vendor\autoload.php')) { throw 'Chay composer install truoc. Xem README.md.' }
    $env:PATH = "$(Split-Path -Parent $taskPhp);$env:PATH"
    & $taskPhp artisan serve --host=$ListenAddress --port=$Port
} finally { Pop-Location }
