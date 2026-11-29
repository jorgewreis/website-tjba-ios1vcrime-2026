[CmdletBinding()]
param(
    [string]$PlaywrightModule = $env:PDFI_PLAYWRIGHT_MODULE,
    [string]$BrowserExecutable = $env:PDFI_BROWSER_EXECUTABLE,
    [string]$BrowserProfileRoot = $env:PDFI_BROWSER_PROFILE_ROOT
)

$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$smokeRunner = Join-Path $PSScriptRoot 'pdf-intelligence-browser-smoke.cjs'

if ([string]::IsNullOrWhiteSpace($PlaywrightModule)) {
    $moduleCandidates = @(
        (Join-Path $repoRoot 'node_modules/playwright-core'),
        (Join-Path $repoRoot 'node_modules/playwright'),
        (Join-Path $repoRoot 'tests/ata/node_modules/playwright-core'),
        (Join-Path $repoRoot 'tests/ata/node_modules/playwright')
    )
    $PlaywrightModule = $moduleCandidates | Where-Object { Test-Path -LiteralPath $_ } | Select-Object -First 1
}

if (-not [string]::IsNullOrWhiteSpace($PlaywrightModule)) {
    $modulePath = if ([IO.Path]::IsPathRooted($PlaywrightModule)) {
        $PlaywrightModule
    } else {
        Join-Path $repoRoot $PlaywrightModule
    }
    if (Test-Path -LiteralPath $modulePath) {
        $PlaywrightModule = (Resolve-Path -LiteralPath $modulePath).Path
    }
}

if ([string]::IsNullOrWhiteSpace($PlaywrightModule)) {
    throw 'Playwright não localizado. Informe -PlaywrightModule ou PDFI_PLAYWRIGHT_MODULE.'
}

if ([string]::IsNullOrWhiteSpace($BrowserExecutable)) {
    $browserCandidates = @(
        (Join-Path ${env:ProgramFiles(x86)} 'Microsoft/Edge/Application/msedge.exe'),
        (Join-Path $env:ProgramFiles 'Microsoft/Edge/Application/msedge.exe'),
        (Join-Path $env:LOCALAPPDATA 'Microsoft/Edge/Application/msedge.exe')
    ) | Where-Object { $_ -and (Test-Path -LiteralPath $_) }
    $BrowserExecutable = $browserCandidates | Select-Object -First 1
}

if (-not [string]::IsNullOrWhiteSpace($BrowserExecutable) -and -not [IO.Path]::IsPathRooted($BrowserExecutable)) {
    $browserPath = Join-Path $repoRoot $BrowserExecutable
    if (Test-Path -LiteralPath $browserPath -PathType Leaf) {
        $BrowserExecutable = (Resolve-Path -LiteralPath $browserPath).Path
    }
}

if ([string]::IsNullOrWhiteSpace($BrowserExecutable) -or -not (Test-Path -LiteralPath $BrowserExecutable -PathType Leaf)) {
    throw 'Edge/Chromium não localizado. Informe -BrowserExecutable ou PDFI_BROWSER_EXECUTABLE.'
}

if ([string]::IsNullOrWhiteSpace($BrowserProfileRoot)) {
    $BrowserProfileRoot = Join-Path $repoRoot 'tmp/pdf-intelligence/browser-profiles'
}

if (-not [string]::IsNullOrWhiteSpace($BrowserProfileRoot)) {
    $profileRootPath = if ([IO.Path]::IsPathRooted($BrowserProfileRoot)) {
        $BrowserProfileRoot
    } else {
        Join-Path $repoRoot $BrowserProfileRoot
    }
    $BrowserProfileRoot = [IO.Path]::GetFullPath($profileRootPath)
}

$env:PDFI_PLAYWRIGHT_MODULE = $PlaywrightModule
$env:PDFI_BROWSER_EXECUTABLE = $BrowserExecutable
$env:PDFI_BROWSER_PROFILE_ROOT = $BrowserProfileRoot
Push-Location $repoRoot
try {
    & node $smokeRunner
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
} finally {
    Pop-Location
}
