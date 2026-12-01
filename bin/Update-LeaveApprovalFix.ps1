[CmdletBinding()]
param(
    [string]$ProjectPath = 'C:\wamp64\www\AnalystToolkit',
    [string]$PhpPath,
    [switch]$CheckOnly
)

$ErrorActionPreference = 'Stop'
$utf8 = [System.Text.UTF8Encoding]::new($false)
$project = [System.IO.Path]::GetFullPath($ProjectPath)
$payload = Join-Path $PSScriptRoot 'leave-approval-fix'
$candidates = [ordered]@{}
$originals = @{}
$required = @(
    'lib/LeaveRequests.php',
    'lib/Permissions.php',
    'lib/DailyLogs.php',
    'app/Controllers/LeavesController.php',
    'app/Views/leaves/index.php',
    'docs/releases.json'
)

function ProjectFile([string]$Relative) {
    return Join-Path $project ($Relative.Replace('/', [System.IO.Path]::DirectorySeparatorChar))
}

foreach ($relative in $required) {
    $path = ProjectFile $relative
    if (-not (Test-Path -LiteralPath $path -PathType Leaf)) {
        throw "Required project file is missing: $relative. No files have been changed."
    }
    $originals[$relative] = [System.IO.File]::ReadAllText($path)
}

if (-not $PhpPath) {
    $phpCommand = Get-Command php -ErrorAction SilentlyContinue
    if ($phpCommand) { $PhpPath = $phpCommand.Source }
}
if (-not $PhpPath) {
    $wamp = Split-Path (Split-Path $project -Parent) -Parent
    $phpFolder = Join-Path $wamp 'bin/php'
    if (Test-Path -LiteralPath $phpFolder -PathType Container) {
        $versions = Get-ChildItem -LiteralPath $phpFolder -Directory |
            Where-Object { $_.Name -match '^php\d+\.\d+\.\d+$' } |
            Sort-Object { [version]($_.Name.Substring(3)) } -Descending
        foreach ($version in $versions) {
            $exe = Join-Path $version.FullName 'php.exe'
            if (Test-Path -LiteralPath $exe -PathType Leaf) { $PhpPath = $exe; break }
        }
    }
}
if (-not $PhpPath -or -not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) {
    throw 'PHP was not found. Supply -PhpPath with the PHP executable used by WAMP. No files have been changed.'
}

$text = $originals['lib/LeaveRequests.php']
if ($text -notmatch '(?m)^\s*public\s+static\s+function\s+ApproveBatch\s*\(') {
    $methodPath = Join-Path $payload 'ApproveBatch.method.txt'
    $method = [System.IO.File]::ReadAllText($methodPath)
    $delete = [regex]::Match($text, '(?m)^[\t ]*public\s+static\s+function\s+Delete\s*\(')
    if (-not $delete.Success) {
        throw 'The LeaveRequests insertion point could not be identified. No files have been changed.'
    }
    $text = $text.Insert($delete.Index, $method)
}
$text = $text.Replace('SELECT MIN(l.log_id) log_id,u.user_id', 'SELECT MIN(l.log_id) log_id,MIN(a.version) version,u.user_id')
$candidates['lib/LeaveRequests.php'] = $text

# Existing employee-tree and calendar controller actions are kept intact.
$text = $originals['app/Controllers/LeavesController.php']
if ($text -notmatch 'LeaveRequests\s*::\s*ApproveBatch\s*\(') {
    if ($text -notmatch "'approve_leaves'") {
        $whitelist = [regex]::new("'review_leave'(\s*\],\s*true\))")
        if (-not $whitelist.IsMatch($text)) {
            throw 'The Leaves action whitelist could not be identified. No files have been changed.'
        }
        $text = $whitelist.Replace($text, "'review_leave','approve_leaves'`$1", 1)
    }
    $anchor = @'
            JsonResponse(['ok' => true]);
'@
    $branch = @'
            if ($action === 'approve_leaves')
            {
                JsonResponse(['ok' => true,'approved' => LeaveRequests::ApproveBatch($db, $actor, $data)]);
            }
'@
    if (([regex]::Matches($text, [regex]::Escape($anchor))).Count -ne 1) {
        throw 'The Leaves API response insertion point could not be identified. No files have been changed.'
    }
    $text = $text.Replace($anchor, $branch + "`n" + $anchor)
}
$candidates['app/Controllers/LeavesController.php'] = $text

$text = $originals['lib/Permissions.php']
if ($text -notmatch "'approve_leaves'") {
    $anchor = @'
        if ($module === 'leaves' && $action === 'review_leave')
'@
    $mapping = @'
        if ($module === 'leaves' && $action === 'approve_leaves')
        {
            return 'review';
        }
'@
    if (-not $text.Contains($anchor)) {
        throw 'The Leaves permission mapping could not be identified. No files have been changed.'
    }
    $text = $text.Replace($anchor, $mapping + "`n" + $anchor)
}
$candidates['lib/Permissions.php'] = $text

# Rename the display text without replacing customized leave-type lists or codes.
foreach ($relative in @('lib/DailyLogs.php', 'app/Views/leaves/index.php')) {
    $candidates[$relative] = [regex]::Replace($originals[$relative], '\bMaternity\s+Leave\b', 'Mandatory Leave', 'IgnoreCase')
}

$release = ConvertFrom-Json -InputObject ([System.IO.File]::ReadAllText((Join-Path $payload 'release.json')))
if ($release.id -ne '2026-12-01.31') { throw 'The release payload is invalid. No files have been changed.' }
# Windows PowerShell emits a JSON array as one pipeline object. Assign directly
# so it does not become an array nested inside another array.
$history = ConvertFrom-Json -InputObject $originals['docs/releases.json']
if (-not @($history | Where-Object { $_.id -eq $release.id }).Count) {
    $history = @($release) + $history
    $history = @($history | Sort-Object -Property @{ Expression = { [int]$_.order }; Descending = $true })
    $candidates['docs/releases.json'] = ConvertTo-Json -InputObject $history -Depth 30
}

$stage = Join-Path ([System.IO.Path]::GetTempPath()) ('devatlas-leaves-' + [guid]::NewGuid().ToString('N'))
$changed = @()
$written = @()
$backup = $null
try {
    New-Item -ItemType Directory -Path $stage -Force | Out-Null
    foreach ($relative in $candidates.Keys) {
        if ($candidates[$relative] -ceq $originals[$relative]) { continue }
        $stagedPath = Join-Path $stage ($relative.Replace('/', [System.IO.Path]::DirectorySeparatorChar))
        New-Item -ItemType Directory -Path (Split-Path $stagedPath -Parent) -Force | Out-Null
        [System.IO.File]::WriteAllText($stagedPath, $candidates[$relative], $utf8)
        if ($relative.EndsWith('.php')) {
            $lint = & $PhpPath -l $stagedPath 2>&1
            if ($LASTEXITCODE -ne 0) { throw "PHP syntax check failed for ${relative}: $lint. No files have been changed." }
        }
        $changed += $relative
    }
    if (-not $changed.Count) {
        Write-Host 'This hotfix is already present. No files were changed.' -ForegroundColor Green
        return
    }
    Write-Host 'Validated files:'
    $changed | ForEach-Object { Write-Host ('  ' + $_) }
    if ($CheckOnly) {
        Write-Host 'Check complete. No project files were changed.' -ForegroundColor Green
        return
    }
    $backup = Join-Path $PSScriptRoot ('backups/leaves-' + (Get-Date -Format 'yyyyMMdd-HHmmss') + '-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
    foreach ($relative in $changed) {
        $saved = Join-Path $backup ($relative.Replace('/', [System.IO.Path]::DirectorySeparatorChar))
        New-Item -ItemType Directory -Path (Split-Path $saved -Parent) -Force | Out-Null
        Copy-Item -LiteralPath (ProjectFile $relative) -Destination $saved -Force
    }
    foreach ($relative in $changed) {
        # Detect an intervening edit before writing that file.
        if ([System.IO.File]::ReadAllText((ProjectFile $relative)) -cne $originals[$relative]) {
            throw "The project file changed during installation: $relative. Run the hotfix again after saving your edits."
        }
        $stagedPath = Join-Path $stage ($relative.Replace('/', [System.IO.Path]::DirectorySeparatorChar))
        Copy-Item -LiteralPath $stagedPath -Destination (ProjectFile $relative) -Force
        $written += $relative
    }
    Write-Host 'Leave approval hotfix installed. ML is now Mandatory Leave.' -ForegroundColor Green
    Write-Host "Backups: $backup"
    Write-Host 'Restart Apache through WAMP, then reopen DevAtlas and press Ctrl+F5.'
}
catch {
    if ($backup) {
        foreach ($relative in $written) {
            $saved = Join-Path $backup ($relative.Replace('/', [System.IO.Path]::DirectorySeparatorChar))
            Copy-Item -LiteralPath $saved -Destination (ProjectFile $relative) -Force
        }
    }
    throw
}
finally {
    if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
}
