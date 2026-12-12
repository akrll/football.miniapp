param([switch] $UpdateDeployBranch)

$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path $PSScriptRoot -Parent
$release = Join-Path $projectRoot ('dist/release-' + (Get-Date -Format 'yyyyMMdd-HHmmss-fff'))
$buildTemp = Join-Path $projectRoot '.build-tmp'
New-Item -ItemType Directory -Force -Path $buildTemp | Out-Null
$env:TEMP = $buildTemp
$env:TMP = $buildTemp
$env:COMPOSER_CACHE_DIR = Join-Path $buildTemp 'composer-cache'
$env:npm_config_cache = Join-Path $buildTemp 'npm-cache'

function Invoke-Checked([scriptblock] $Command) {
    & $Command
    if ($LASTEXITCODE -ne 0) { throw "Command failed with exit code $LASTEXITCODE" }
}

Push-Location (Join-Path $projectRoot 'frontend')
try {
    Invoke-Checked { npm.cmd ci }
    Invoke-Checked { npm.cmd run build }
} finally { Pop-Location }

New-Item -ItemType Directory -Path $release | Out-Null
$application = Join-Path $release 'backend'
New-Item -ItemType Directory -Path $application | Out-Null
# Копируем только необходимые исходники, без локальной БД, секретов и кешей.
foreach ($directory in @('app', 'config', 'routes')) {
    Copy-Item -LiteralPath (Join-Path $projectRoot "backend/$directory") -Destination $application -Recurse
}
foreach ($file in @('artisan', 'composer.json', 'composer.lock', '.env.production.example')) {
    Copy-Item -LiteralPath (Join-Path $projectRoot "backend/$file") -Destination $application
}
foreach ($directory in @('bootstrap/cache', 'database/migrations', 'database/seeders', 'public', 'resources/views', 'storage/app/public', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs')) {
    New-Item -ItemType Directory -Force -Path (Join-Path $application $directory) | Out-Null
}
Copy-Item -LiteralPath (Join-Path $projectRoot 'backend/bootstrap/app.php') -Destination (Join-Path $application 'bootstrap')
Copy-Item -LiteralPath (Join-Path $projectRoot 'backend/bootstrap/providers.php') -Destination (Join-Path $application 'bootstrap')
Copy-Item -Path (Join-Path $projectRoot 'backend/database/migrations/*.php') -Destination (Join-Path $application 'database/migrations')
Copy-Item -Path (Join-Path $projectRoot 'backend/database/seeders/*.php') -Destination (Join-Path $application 'database/seeders')
foreach ($file in @('index.php', '.htaccess')) {
    Copy-Item -LiteralPath (Join-Path $projectRoot $file) -Destination $release
}
foreach ($file in @('favicon.ico', 'robots.txt')) {
    Copy-Item -LiteralPath (Join-Path $projectRoot "backend/public/$file") -Destination $release
}
Copy-Item -LiteralPath (Join-Path $projectRoot 'scripts/private.htaccess') -Destination (Join-Path $application '.htaccess')
Copy-Item -Path (Join-Path $projectRoot 'frontend/dist/*') -Destination $release -Recurse -Force
# Keep runtime directories present in Git without tracking server data.
foreach ($directory in @('bootstrap/cache', 'storage/app/public', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs')) {
    [IO.File]::WriteAllText((Join-Path $application "$directory/.gitignore"), "*`n!.gitignore`n")
}
$runtimeIgnores = "/backend/.env`n/backend/.env.*`n!/backend/.env.production.example`n/backend/database/*.sqlite*`n"
[IO.File]::WriteAllText((Join-Path $release '.gitignore'), $runtimeIgnores)
# Зависимости устанавливаются в отдельный релиз, рабочий vendor не меняется.
Push-Location $application
try {
    $composerCommand = Get-Command composer
    $composerPhar = Join-Path (Split-Path $composerCommand.Source -Parent) 'composer.phar'
    if (Test-Path -LiteralPath $composerPhar) {
        Invoke-Checked { php -d "sys_temp_dir=$buildTemp" $composerPhar install --no-dev --prefer-dist --optimize-autoloader --no-interaction }
    } else {
        Invoke-Checked { composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction }
    }
    # Манифесты с абсолютными путями будут пересозданы на целевом сервере.
    Get-ChildItem -LiteralPath (Join-Path $application 'bootstrap/cache') -Filter '*.php' | Remove-Item -Force
} finally { Pop-Location }
if ($UpdateDeployBranch) {
    & (Join-Path $PSScriptRoot 'prepare-deploy.ps1') -ReleasePath $release
}
Write-Host "Release ready: $release"
