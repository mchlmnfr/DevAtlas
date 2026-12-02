[CmdletBinding()]
param(
    [string]$ProjectPath = 'C:\wamp64\www\AnalystToolkit',
    [string]$PatchPath,
    [string]$PhpPath
)
$ErrorActionPreference = 'Stop'
if (!$PatchPath) { $PatchPath = Split-Path -Parent $PSScriptRoot }
$source = (Resolve-Path -LiteralPath $PatchPath).Path
$project = (Resolve-Path -LiteralPath $ProjectPath).Path
if ($source -eq $project) { throw 'Extract the patch into its own folder and run this updater from there.' }
$encoding = New-Object System.Text.UTF8Encoding($false)
$files = @(
    'app/Controllers/DataconversionController.php',
    'app/Views/dataconversion/index.php',
    'assets/js/data-conversion.js',
    'lib/DataConversion.php',
    'lib/DataConversion/consol.php',
    'lib/DataConversion/lib.php',
    'docs/data-conversion.md'
)
$pending = [ordered]@{}
foreach ($name in $files) {
    $file = Join-Path $source $name
    if (!(Test-Path -LiteralPath $file -PathType Leaf)) { throw "Patch file missing: $name" }
    if ($name -ne 'docs/data-conversion.md' -and !(Test-Path -LiteralPath (Join-Path $project $name) -PathType Leaf)) {
        throw "Data Conversion must already be installed. Missing: $name"
    }
    $pending[$name] = [System.IO.File]::ReadAllText($file)
}
foreach ($name in @('lib/DataConversion/xlsx.php', 'modules/dataconversion/index.php')) {
    if (!(Test-Path -LiteralPath (Join-Path $project $name) -PathType Leaf)) { throw "Existing module file missing: $name" }
}
$historyPath = Join-Path $project 'docs/releases.json'
if (!(Test-Path -LiteralPath $historyPath -PathType Leaf)) { throw 'Existing release history is missing.' }
# Preserve array nesting on Windows PowerShell 5.1; do not enumerate the JSON root through a pipeline.
$historyDocument = ('{"entries":' + [System.IO.File]::ReadAllText($historyPath) + '}') | ConvertFrom-Json
$history = $historyDocument.entries
if ($history -isnot [array]) { throw 'Release history must be a JSON array. No files changed.' }
$release = [System.IO.File]::ReadAllText((Join-Path $source 'bin/data-conversion-patch/release.json')) | ConvertFrom-Json
foreach ($entry in $history) {
    $order = 0
    if ($entry -is [array] -or $entry.order -is [array] -or ![int]::TryParse([string]$entry.order, [ref]$order)) {
        throw 'Release history must contain a flat array with numeric order values. No files changed.'
    }
}
$history = @($history | Where-Object { $_.id -ne $release.id }) + @($release)
$pending['docs/releases.json'] = ConvertTo-Json -InputObject @($history | Sort-Object @{ Expression = { [int]$_.order }; Descending = $true }) -Depth 30
if (!$PhpPath) {
    $command = Get-Command php -ErrorAction SilentlyContinue
    if ($command) { $PhpPath = $command.Source }
}
if (!$PhpPath) {
    $folder = Join-Path (Split-Path -Parent (Split-Path -Parent $project)) 'bin/php'
    if (Test-Path -LiteralPath $folder) {
        $PhpPath = Get-ChildItem -LiteralPath $folder -Directory |
            Where-Object { $_.Name -match '^php\d+\.\d+\.\d+$' } |
            Sort-Object @{ Expression = { [version]($_.Name.Substring(3)) }; Descending = $true } |
            ForEach-Object { Join-Path $_.FullName 'php.exe' } |
            Where-Object { Test-Path -LiteralPath $_ } | Select-Object -First 1
    }
}
if (!$PhpPath -or !(Test-Path -LiteralPath $PhpPath -PathType Leaf)) { throw 'Supply -PhpPath with your WAMP PHP executable.' }
$stage = Join-Path ([System.IO.Path]::GetTempPath()) ('devatlas-conversion-' + [guid]::NewGuid().ToString('N'))
$backup = Join-Path $project ('writable/backups/data-conversion-' + (Get-Date -Format 'yyyyMMdd-HHmmss') + '-' + [guid]::NewGuid().ToString('N').Substring(0,6))
$changed = New-Object System.Collections.Generic.List[string]
$original = @{}
try {
    foreach ($name in $pending.Keys) {
        $file = Join-Path $stage $name
        [void][System.IO.Directory]::CreateDirectory((Split-Path -Parent $file))
        [System.IO.File]::WriteAllText($file, $pending[$name], $encoding)
        if ($name.EndsWith('.php')) {
            $lint = & $PhpPath -l $file 2>&1
            if ($LASTEXITCODE -ne 0) { throw "PHP syntax failed for ${name}: $lint" }
        }
    }
    foreach ($name in $pending.Keys) {
        $target = Join-Path $project $name
        if ((Test-Path -LiteralPath $target) -and [System.IO.File]::ReadAllText($target) -ceq $pending[$name]) { continue }
        $original[$name] = Test-Path -LiteralPath $target
        if ($original[$name]) {
            $copy = Join-Path $backup $name
            [void][System.IO.Directory]::CreateDirectory((Split-Path -Parent $copy))
            Copy-Item -LiteralPath $target -Destination $copy
        }
        $changed.Add($name)
        [void][System.IO.Directory]::CreateDirectory((Split-Path -Parent $target))
        Copy-Item -LiteralPath (Join-Path $stage $name) -Destination $target -Force
    }
} catch {
    foreach ($name in $changed) {
        $target = Join-Path $project $name
        if ($original[$name]) { Copy-Item -LiteralPath (Join-Path $backup $name) -Destination $target -Force }
        elseif (Test-Path -LiteralPath $target) { Remove-Item -LiteralPath $target -Force }
    }
    throw
} finally {
    if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
}
Write-Host 'Data Conversion updated. ReportCode is optional in Report consolidation.' -ForegroundColor Green
if ($changed.Count -gt 0) { Write-Host "Backup: $backup" }
else { Write-Host 'Already current; no files changed.' }
Write-Host 'No database migration or SQL Server execution was performed. Restart Apache through WAMP, then press Ctrl+F5.'
