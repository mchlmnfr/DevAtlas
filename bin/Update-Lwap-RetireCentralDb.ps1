[CmdletBinding()]
param([string]$ProjectPath='C:\wamp64\www\AnalystToolkit',[string]$PhpPath,[switch]$SkipMigration)
$ErrorActionPreference='Stop'
$project=(Resolve-Path -LiteralPath $ProjectPath).Path
$payload=Join-Path $PSScriptRoot 'retire-centraldb-lwap'
$source=Split-Path -Parent $PSScriptRoot
$encoding=New-Object System.Text.UTF8Encoding($false)
function Read([string]$Path) { return [System.IO.File]::ReadAllText($Path) }
function Target([string]$Name) { return Join-Path $project $Name }
function Add-Leave([string]$Text,[string]$Kind) {
    if($Kind -eq 'catalog') { $pattern='(?s)(public\s+const\s+LEAVES\s*=\s*\[)(.*?)(\]\s*;)' }
    else { $pattern='(?s)(foreach\s*\(\s*\[)(.*?)(\]\s+as\s+\$code\s*=>\s*\$label)' }
    $match=[regex]::Match($Text,$pattern)
    if(!$match.Success) {
        if($Kind -eq 'view' -and $Text.Contains('DailyLogs::LEAVES')) { return $Text }
        throw "Cannot identify the $Kind leave catalog. No files have been changed."
    }
    if($match.Groups[2].Value -match "['`"]LWAP['`"]\s*=>") { return $Text }
    $body=$match.Groups[2].Value.TrimEnd()
    if(!$body.EndsWith(',')) { $body+=',' }
    $updated=$match.Groups[1].Value+$body+"'LWAP' => 'Leave without Pay'"+$match.Groups[3].Value
    return $Text.Substring(0,$match.Index)+$updated+$Text.Substring($match.Index+$match.Length)
}
$pending=[ordered]@{}
foreach($name in @('lib/DailyLogs.php','app/Views/leaves/index.php','app/Config/Routes.php','lib/Permissions.php','lib/Audit.php','app/Views/layouts/header.php','docs/releases.json')) {
    if(!(Test-Path -LiteralPath (Target $name))) { throw "Required file missing: $name" }
    $pending[$name]=Read (Target $name)
}
$pending['lib/DailyLogs.php']=Add-Leave $pending['lib/DailyLogs.php'] 'catalog'
$pending['app/Views/leaves/index.php']=Add-Leave $pending['app/Views/leaves/index.php'] 'view'
$blocks=Read (Join-Path $payload 'blocks.json') | ConvertFrom-Json
foreach($property in $blocks.PSObject.Properties) {
    $name=$property.Name
    $text=$pending[$name].Replace("`r`n","`n")
    foreach($block in $property.Value) { $text=$text.Replace($block.Replace("`r`n","`n"),'') }
    $pending[$name]=$text
}
$pending['app/Config/Routes.php']=[regex]::Replace($pending['app/Config/Routes.php'],'(?m)^.*(?:modules/centraldb|CentraldbController|// Central DB offline report design).*(?:\r?\n|$)','')
$pending['lib/Permissions.php']=[regex]::Replace($pending['lib/Permissions.php'],"'centraldb'\s*=>\s*\[[^\]]*\]\s*,?",'')
$pending['lib/Audit.php']=$pending['lib/Audit.php'].Replace("'centraldb' => 'Central DB',",'').Replace("'draft_id','draft_version',",'')
$pending['app/Views/layouts/header.php']=$pending['app/Views/layouts/header.php'].Replace(" || Permissions::Can('centraldb')",'')
foreach($name in @('app/Config/Routes.php','lib/Permissions.php','lib/Audit.php','app/Views/layouts/header.php')) {
    if($pending[$name] -match '(?i)centraldb|CentralDbController') { throw "Unrecognized Central DB integration in $name. No files have been changed." }
}
$history=$pending['docs/releases.json'] | ConvertFrom-Json
$release=Read (Join-Path $payload 'release.json') | ConvertFrom-Json
foreach($entry in $history) { $order=0;if($entry -is [array] -or $entry.order -is [array] -or ![int]::TryParse([string]$entry.order,[ref]$order)){throw 'Release history must be a flat JSON array.'} }
$history=@($history | Where-Object {$_.id -ne $release.id})+@($release)
$pending['docs/releases.json']=ConvertTo-Json -InputObject @($history | Sort-Object @{Expression={[int]$_.order};Descending=$true}) -Depth 30
foreach($name in @('database/migration_20261202_lwap_retire_centraldb.sql','bin/install-lwap-retire-centraldb.php')) { $pending[$name]=Read (Join-Path $source $name) }
$removed=Read (Join-Path $payload 'removed-files.json') | ConvertFrom-Json
foreach($name in $removed) { if($name -match '(^|/)\.\.|^[\\/]|:') {throw 'Invalid removal manifest.'} }
if(!$PhpPath) { $cmd=Get-Command php -ErrorAction SilentlyContinue;if($cmd){$PhpPath=$cmd.Source} }
if(!$PhpPath) {
    $folder=Join-Path (Split-Path -Parent (Split-Path -Parent $project)) 'bin/php'
    if(Test-Path -LiteralPath $folder) {
        $PhpPath=Get-ChildItem -LiteralPath $folder -Directory | Where-Object {$_.Name -match '^php\d+\.\d+\.\d+$'} | Sort-Object @{Expression={[version]($_.Name.Substring(3))};Descending=$true} | ForEach-Object {Join-Path $_.FullName 'php.exe'} | Where-Object {Test-Path -LiteralPath $_} | Select-Object -First 1
    }
}
if(!$PhpPath -or !(Test-Path -LiteralPath $PhpPath)) {throw 'Supply -PhpPath with your WAMP PHP executable.'}
$stage=Join-Path ([System.IO.Path]::GetTempPath()) ('devatlas-lwap-'+[guid]::NewGuid().ToString('N'))
$backup=Target ('writable/backups/lwap-retire-centraldb-'+(Get-Date -Format 'yyyyMMdd-HHmmss')+'-'+[guid]::NewGuid().ToString('N').Substring(0,6))
$changed=New-Object System.Collections.Generic.List[string]
$original=@{}
try {
    foreach($name in $pending.Keys) {
        $file=Join-Path $stage $name;[void][System.IO.Directory]::CreateDirectory((Split-Path -Parent $file));[System.IO.File]::WriteAllText($file,$pending[$name],$encoding)
        if($name.EndsWith('.php')) { $lint=& $PhpPath -l $file 2>&1;if($LASTEXITCODE -ne 0){throw "PHP syntax failed for ${name}: $lint"} }
    }
    foreach($name in @($pending.Keys)+@($removed)) {
        $file=Target $name
        if($pending.Contains($name) -and (Test-Path -LiteralPath $file) -and (Read $file) -ceq $pending[$name]) {continue}
        if(!$pending.Contains($name) -and !(Test-Path -LiteralPath $file)) {continue}
        $original[$name]=Test-Path -LiteralPath $file
        if($original[$name]) { $copy=Join-Path $backup $name;[void][System.IO.Directory]::CreateDirectory((Split-Path -Parent $copy));Copy-Item -LiteralPath $file -Destination $copy }
        $changed.Add($name)
        if($pending.Contains($name)) { [void][System.IO.Directory]::CreateDirectory((Split-Path -Parent $file));Copy-Item -LiteralPath (Join-Path $stage $name) -Destination $file -Force }
        else {Remove-Item -LiteralPath $file -Force}
    }
    # Empty physical module folders must not intercept Apache's route fallback.
    foreach($name in @('modules/centraldb','app/Views/centraldb','database/central_db','bin/centraldb-patch')) {
        $folder=Target $name
        if((Test-Path -LiteralPath $folder -PathType Container) -and @(Get-ChildItem -LiteralPath $folder -Force).Count -eq 0) {Remove-Item -LiteralPath $folder -Force}
    }
    if(!$SkipMigration) { & $PhpPath (Target 'bin/install-lwap-retire-centraldb.php');if($LASTEXITCODE -ne 0){throw 'Migration failed; application files will be restored.'} }
} catch {
    foreach($name in $changed) {
        $file=Target $name
        if($original[$name]) { [void][System.IO.Directory]::CreateDirectory((Split-Path -Parent $file));Copy-Item -LiteralPath (Join-Path $backup $name) -Destination $file -Force }
        elseif(Test-Path -LiteralPath $file) {Remove-Item -LiteralPath $file -Force}
    }
    throw
} finally {if(Test-Path -LiteralPath $stage){Remove-Item -LiteralPath $stage -Recurse -Force}}
if($SkipMigration){Write-Warning 'Run bin/install-lwap-retire-centraldb.php before filing LWAP; migration was skipped.'}
Write-Host 'Central DB removed. LWAP catalog updated. Existing calendar and approvals preserved.' -ForegroundColor Green
Write-Host "Backup: $backup"
Write-Host 'Restart Apache and press Ctrl+F5.'
