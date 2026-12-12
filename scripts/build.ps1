$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path $PSScriptRoot -Parent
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

$branch = & git -c "safe.directory=$($projectRoot.Replace('\', '/'))" -C $projectRoot symbolic-ref --short HEAD
if ($LASTEXITCODE -ne 0 -or $branch -ne 'main') { throw 'Run this build from the main branch.' }

Push-Location (Join-Path $projectRoot 'frontend')
try {
    Invoke-Checked { npm.cmd ci }
    Invoke-Checked { npm.cmd run build }
} finally { Pop-Location }

Push-Location (Join-Path $projectRoot 'backend')
try {
    $composerCommand = Get-Command composer
    $composerPhar = Join-Path (Split-Path $composerCommand.Source -Parent) 'composer.phar'
    # Recreate vendor so removed packages and local dev files cannot survive a build.
    $vendorDirectory = [IO.Path]::GetFullPath((Join-Path $projectRoot 'backend/vendor'))
    $expectedParent = [IO.Path]::GetFullPath((Join-Path $projectRoot 'backend'))
    if ((Split-Path $vendorDirectory -Parent) -ne $expectedParent) { throw 'Unexpected vendor path.' }
    if (Test-Path -LiteralPath $vendorDirectory) {
        if ((Get-Item -LiteralPath $vendorDirectory).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Vendor must not be a symlink.' }
        Remove-Item -LiteralPath $vendorDirectory -Recurse -Force
    }
    if (Test-Path -LiteralPath $composerPhar) {
        Invoke-Checked { php -d "sys_temp_dir=$buildTemp" $composerPhar install --no-dev --prefer-dist --optimize-autoloader --no-interaction }
    } else {
        Invoke-Checked { composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction }
    }
} finally { Pop-Location }

# Replace only generated assets. Never remove application data.
$assetDirectory = [IO.Path]::GetFullPath((Join-Path $projectRoot 'assets'))
if ((Split-Path $assetDirectory -Parent) -ne $projectRoot) { throw 'Unexpected assets path.' }
if (Test-Path -LiteralPath $assetDirectory) { Remove-Item -LiteralPath $assetDirectory -Recurse -Force }
Copy-Item -LiteralPath (Join-Path $projectRoot 'frontend/dist/assets') -Destination $projectRoot -Recurse
Copy-Item -LiteralPath (Join-Path $projectRoot 'frontend/dist/index.html') -Destination $projectRoot -Force
Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'private.htaccess') -Destination (Join-Path $projectRoot 'backend/.htaccess') -Force
# Package ignore rules must not hide files from the production vendor tree.
Get-ChildItem -LiteralPath (Join-Path $projectRoot 'backend/vendor') -Filter '.gitignore' -Recurse -Force -File | Remove-Item -Force
Write-Host 'Build ready in main: index.php, index.html, assets/ and backend/vendor/.'
Write-Host 'Review and commit the changes, then push main. No commits or pushes were made.'
