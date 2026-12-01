# Windows PowerShell 5.1 / PowerShell 7. Apply an extracted affected-files patch in place.
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$ProjectPath,
    [string]$PatchPath,
    [string]$PhpPath,
    [switch]$SkipMigration,
    [switch]$UiOnly
)
$ErrorActionPreference = 'Stop'
# Resolve automatic script paths after parameter binding. Windows PowerShell can
# evaluate parameter defaults before $PSScriptRoot is populated.
if ([string]::IsNullOrWhiteSpace($PatchPath)) {
    $scriptDirectory = $PSScriptRoot
    if ([string]::IsNullOrWhiteSpace($scriptDirectory)) {
        $scriptFile = $PSCommandPath
        if ([string]::IsNullOrWhiteSpace($scriptFile)) { $scriptFile = $MyInvocation.MyCommand.Path }
        if ([string]::IsNullOrWhiteSpace($scriptFile)) { throw 'Cannot locate the patch folder. Pass -PatchPath with the full extracted patch folder path.' }
        $scriptDirectory = Split-Path -Parent $scriptFile
    }
    $PatchPath = Split-Path -Parent $scriptDirectory
}
$project = (Resolve-Path -LiteralPath $ProjectPath).Path
$patch = (Resolve-Path -LiteralPath $PatchPath).Path
if ($project -eq $patch) { throw 'Extract the patch to a separate folder first, then point -ProjectPath at your existing installation.' }
$encoding = New-Object System.Text.UTF8Encoding($false)
function Read-Text([string]$Path) { return [System.IO.File]::ReadAllText($Path) }
function Replace-Once([string]$Text, [string]$Old, [string]$New, [string]$Label) {
    $at = $Text.IndexOf($Old, [StringComparison]::Ordinal)
    if ($at -lt 0) { throw "Cannot find $Label integration anchor. No files have been changed." }
    return $Text.Substring(0,$at) + $New + $Text.Substring($at + $Old.Length)
}
function Block([string]$Name) { return Read-Text (Join-Path $patch ('bin/centraldb-patch/' + $Name + '.txt')) }
if (!$PhpPath) {
    $command = Get-Command php.exe -ErrorAction SilentlyContinue
    if ($command) { $PhpPath = $command.Source }
    else {
        $wamp = Join-Path (Split-Path -Parent (Split-Path -Parent $project)) 'bin/php'
        if (Test-Path -LiteralPath $wamp) {
            $candidate = Get-ChildItem -LiteralPath $wamp -Directory | Where-Object { $_.Name -match '^php\d+\.\d+' } | Sort-Object @{Expression={ [version]($_.Name -replace '^php','') };Descending=$true} | ForEach-Object { Join-Path $_.FullName 'php.exe' } | Where-Object { Test-Path -LiteralPath $_ } | Select-Object -First 1
            $PhpPath = $candidate
        }
    }
}
if (!$PhpPath -or !(Test-Path -LiteralPath $PhpPath -PathType Leaf)) { throw 'Pass -PhpPath with the full path to your PHP 8.1+ php.exe.' }
$phpVersion = & $PhpPath -r 'echo PHP_VERSION_ID;'
if ($LASTEXITCODE -ne 0 -or [int]$phpVersion -lt 80100) { throw 'PHP 8.1 or later is required.' }
$pending = [ordered]@{}
if ($UiOnly) {
    if (!(Test-Path -LiteralPath (Join-Path $project 'lib/CentralDbExcel.php')) -or !(Read-Text (Join-Path $project 'app/Controllers/CentraldbController.php')).Contains('preview_excel')) { throw 'Install Central DB patch 2026-12-01.33 before applying this interface update.' }
    $moduleFiles = @('app/Views/centraldb/index.php','assets/js/centraldb.js','assets/css/centraldb.css')
} else {
if (!(Test-Path -LiteralPath (Join-Path $patch 'lib/CentralDbExcel.php'))) { throw 'This archive contains only interface files. Run the installer with -UiOnly.' }
$moduleFiles = @(
    'app/Controllers/CentraldbController.php','app/Views/centraldb/index.php',
    'modules/centraldb/index.php','modules/centraldb/api.php',
    'lib/CentralDbIntegration.php','lib/CentralDbOfflineIntegration.php','lib/CentralDbRepository.php','lib/CentralDbValidator.php','lib/CentralDbImportValidator.php','lib/CentralDbExcel.php',
    'assets/js/centraldb.js','assets/css/centraldb.css','database/migration_20261201_centraldb_offline.sql',
    'database/central_db/.htaccess','database/central_db/registration.sql.tpl','database/central_db/snapshot.sql.tpl','bin/install-centraldb.php','docs/CENTRAL_DB.md'
)
}
foreach ($name in $moduleFiles) { $pending[$name] = Read-Text (Join-Path $patch $name) }
if (!$UiOnly) {
$name = 'app/Config/Routes.php'; $text = Read-Text (Join-Path $project $name)
if (!$text.Contains('CentraldbController::Index')) { $text += "`r`n" + (Block 'routes') }
$pending[$name] = $text
$name = 'lib/Permissions.php'; $text = Read-Text (Join-Path $project $name)
if (!$text.Contains("'centraldb' => ['view'")) { $text = Replace-Once $text "'dataconversion' => ['view'" "'centraldb' => ['view','create','edit','export','review'],'dataconversion' => ['view'" 'permission catalog' }
if (!$text.Contains("`$module === 'centraldb'")) { $needle = "        if (`$module === 'dataconversion')"; $text = Replace-Once $text $needle ((Block 'permissions') + $needle) 'permission action mapping' }
if ($text.Contains("'validate_report' => 'view',")) { $text = Replace-Once $text "'validate_report' => 'view'," "'validate_report', 'lookup_report', 'excel_template', 'preview_excel' => 'view'," 'Central DB preview and lookup actions' }
$pending[$name] = $text
$name = 'lib/Audit.php'; $text = Read-Text (Join-Path $project $name)
if (!$text.Contains("'centraldb' => 'Central DB'")) { $text = Replace-Once $text "'dataconversion' => 'Data Conversion'" "'centraldb' => 'Central DB','dataconversion' => 'Data Conversion'" 'audit module catalog' }
if (!$text.Contains("'draft_id','draft_version'")) { $text = Replace-Once $text "'reviewer_user_id','log_id'" "'draft_id','draft_version','reviewer_user_id','log_id'" 'audit numeric fields' }
if (!$text.Contains("self::`$context['module'] === 'centraldb'")) { $needle = "        if (in_array(self::`$context['module'], ['permissions','usermgmt']"; $text = Replace-Once $text $needle ((Block 'audit') + $needle) 'audit identifiers' }
$pending[$name] = $text
$name = 'app/Views/layouts/header.php'; $text = Read-Text (Join-Path $project $name)
if (!$text.Contains('<span class="nav-label">Central DB</span>')) {
    $text = Replace-Once $text "Permissions::Can('diagrams') || Permissions::Can('dataconversion'))" "Permissions::Can('diagrams') || Permissions::Can('dataconversion') || Permissions::Can('centraldb'))" 'Data Management visibility'
    $needle = "                        <?php if (Permissions::Can('dataconversion')): ?>"
    $text = Replace-Once $text $needle ((Block 'navigation') + $needle) 'Data Management navigation'
}
$pending[$name] = $text
}
# Direct ConvertFrom-Json assignment preserves a JSON array in Windows PowerShell 5.1.
$history = Read-Text (Join-Path $project 'docs/releases.json') | ConvertFrom-Json
$release = Read-Text (Join-Path $patch 'bin/centraldb-patch/release.json') | ConvertFrom-Json
foreach ($entry in $history) {
    $number = 0
    if ($entry -is [array] -or $entry.order -is [array] -or ![int]::TryParse([string]$entry.order, [ref]$number)) { throw 'Invalid release history shape. Restore a flat JSON array before applying this patch.' }
}
$history = @($history | Where-Object { $_.id -ne $release.id }) + @($release)
$pending['docs/releases.json'] = ConvertTo-Json -InputObject @($history | Sort-Object -Property @{Expression={[int]$_.order};Descending=$true}) -Depth 30
$stage = Join-Path ([System.IO.Path]::GetTempPath()) ('devatlas-centraldb-' + [guid]::NewGuid().ToString('N'))
[void][System.IO.Directory]::CreateDirectory($stage)
$backup = Join-Path $project ('writable/backups/centraldb-' + (Get-Date -Format 'yyyyMMdd-HHmmss') + '-' + [guid]::NewGuid().ToString('N').Substring(0,6))
$written = New-Object System.Collections.Generic.List[string]
$existed = @{}
try {
    # Stage and lint every changed PHP file before touching the installation.
    foreach ($name in $pending.Keys) {
        $file = Join-Path $stage $name
        [void][System.IO.Directory]::CreateDirectory((Split-Path -Parent $file))
        [System.IO.File]::WriteAllText($file,$pending[$name],$encoding)
        if ($name.EndsWith('.php')) { $lint = & $PhpPath -l $file 2>&1; if ($LASTEXITCODE -ne 0) { throw "PHP syntax check failed for ${name}: $lint" } }
    }
    foreach ($name in $pending.Keys) {
        $file = Join-Path $project $name
        if ((Test-Path -LiteralPath $file) -and (Read-Text $file) -ceq $pending[$name]) { continue }
        $existed[$name] = Test-Path -LiteralPath $file
        if ($existed[$name]) {
            $copy = Join-Path $backup $name
            [void][System.IO.Directory]::CreateDirectory((Split-Path -Parent $copy))
            Copy-Item -LiteralPath $file -Destination $copy
        }
        [void][System.IO.Directory]::CreateDirectory((Split-Path -Parent $file))
        $written.Add($name)
        Copy-Item -LiteralPath (Join-Path $stage $name) -Destination $file -Force
    }
    if (!$SkipMigration -and !$UiOnly) {
        & $PhpPath (Join-Path $project 'bin/install-centraldb.php')
        if ($LASTEXITCODE -ne 0) { throw 'PostgreSQL migration failed. Application files will be restored.' }
    }
} catch {
    foreach ($name in $written) {
        $file = Join-Path $project $name
        if ($existed[$name]) { Copy-Item -LiteralPath (Join-Path $backup $name) -Destination $file -Force }
        elseif (Test-Path -LiteralPath $file) { Remove-Item -LiteralPath $file -Force }
    }
    throw
} finally { if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force } }
if ($UiOnly) { Write-Host 'Central DB interface and workflow updated. Databases were not changed.' -ForegroundColor Green }
else { Write-Host 'Central DB patch applied. SQL Server was not contacted.' -ForegroundColor Green }
if ($SkipMigration -and !$UiOnly) { Write-Warning 'PostgreSQL migration was skipped. Run bin/install-centraldb.php before opening Central DB.' }
Write-Host "Changed files: $($written.Count). Backup: $backup"
Write-Host 'Open Data Management > Central DB. Restart Apache through WAMP and press Ctrl+F5 if assets are cached.'
