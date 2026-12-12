param([Parameter(Mandatory = $true)][string] $ReleasePath)

$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path $PSScriptRoot -Parent
$release = (Resolve-Path -LiteralPath $ReleasePath).Path
$distRoot = [IO.Path]::GetFullPath((Join-Path $projectRoot 'dist')) + [IO.Path]::DirectorySeparatorChar
if (-not $release.StartsWith($distRoot, [StringComparison]::OrdinalIgnoreCase)) {
    throw 'Release must be inside the project dist directory.'
}
foreach ($required in @('index.php', '.htaccess', 'index.html', 'backend/vendor/autoload.php', 'backend/.htaccess')) {
    if (-not (Test-Path -LiteralPath (Join-Path $release $required))) { throw "Missing release file: $required" }
}
# Only freshly built artifacts are accepted; never include runtime secrets or data.
$unexpected = Get-ChildItem -LiteralPath $release -Recurse -Force -File | Where-Object {
    $relative = $_.FullName.Substring($release.Length).Replace('\', '/')
    ($_.Name -like '.env*' -and $_.Name -ne '.env.production.example') -or
    $_.Name -like '*.sqlite*' -or $_.Extension -eq '.log' -or
    ($relative -match '^/backend/(storage/|bootstrap/cache/)' -and $_.Name -ne '.gitignore')
}
if ($unexpected) { throw 'Release contains environment files, databases or logs.' }

function Invoke-Git([string[]] $Arguments) {
    $result = & git -c "safe.directory=$($projectRoot.Replace('\', '/'))" -c core.autocrlf=false @Arguments
    if ($LASTEXITCODE -ne 0) { throw "Git command failed: $($Arguments -join ' ')" }
    return $result
}

$gitDir = Invoke-Git @('-C', $projectRoot, 'rev-parse', '--absolute-git-dir')
$branch = Invoke-Git @('-C', $projectRoot, 'symbolic-ref', '--short', 'HEAD')
if ($branch -eq 'deploy') { throw 'Build from the source branch, not from deploy.' }
$previous = & git -c "safe.directory=$($projectRoot.Replace('\', '/'))" -C $projectRoot rev-parse --verify --quiet refs/heads/deploy
if ($LASTEXITCODE -notin @(0, 1)) { throw 'Cannot inspect deploy branch.' }
$indexFile = Join-Path $projectRoot ('.build-tmp/deploy-index-' + [Guid]::NewGuid().ToString('N'))
$savedIndex = $env:GIT_INDEX_FILE
$savedGitDir = $env:GIT_DIR
$savedWorkTree = $env:GIT_WORK_TREE
try {
    $env:GIT_INDEX_FILE = $indexFile
    $env:GIT_DIR = $gitDir
    $env:GIT_WORK_TREE = $release
    Invoke-Git @('read-tree', '--empty') | Out-Null
    Push-Location $release
    try { Invoke-Git @('add', '--all', '--force', '--', '.') | Out-Null }
    finally { Pop-Location }
    $tree = Invoke-Git @('write-tree')
    $commitArguments = @('commit-tree', $tree, '-m', 'Build ready-to-upload Football application')
    if ($previous) { $commitArguments += @('-p', $previous) }
    $commit = Invoke-Git $commitArguments
    $expected = if ($previous) { $previous } else { '0000000000000000000000000000000000000000' }
    Invoke-Git @('update-ref', 'refs/heads/deploy', $commit, $expected) | Out-Null
    Write-Host "Local deploy branch ready: $commit"
} finally {
    $env:GIT_INDEX_FILE = $savedIndex
    $env:GIT_DIR = $savedGitDir
    $env:GIT_WORK_TREE = $savedWorkTree
    if (Test-Path -LiteralPath $indexFile) { Remove-Item -LiteralPath $indexFile -Force }
}
