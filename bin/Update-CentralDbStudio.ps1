[CmdletBinding()]
param([string]$ProjectPath='C:\wamp64\www\AnalystToolkit',[string]$PatchPath,[string]$PhpPath,[switch]$SkipMigration)
$ErrorActionPreference='Stop'
if(!$PatchPath){$PatchPath=Split-Path -Parent $PSScriptRoot}
$source=(Resolve-Path -LiteralPath $PatchPath).Path
$project=(Resolve-Path -LiteralPath $ProjectPath).Path
if($source -eq $project){throw 'Extract the patch into its own folder and run the updater from there.'}
$payload=Join-Path $source 'bin/central-db-studio-patch'
$encoding=New-Object System.Text.UTF8Encoding($false)
$pending=[ordered]@{}
$manifest=[System.IO.File]::ReadAllText((Join-Path $payload 'files.json')) | ConvertFrom-Json
foreach($entry in $manifest){
    $name=[string]$entry.path
    if($name -match '(^|/)\.\.|^[\\/]|:'){throw 'Invalid patch manifest path.'}
    $file=Join-Path $source $name
    if(!(Test-Path -LiteralPath $file -PathType Leaf)){throw "Patch file missing: $name"}
    if((Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash.ToLowerInvariant() -ne $entry.sha256){throw "Patch integrity check failed: $name"}
    $pending[$name]=[System.IO.File]::ReadAllText($file)
}
$integrations=[System.IO.File]::ReadAllText((Join-Path $payload 'integrations.json')) | ConvertFrom-Json
foreach($change in $integrations){
    $name=$change.file
    if(!$pending.Contains($name)){
        $file=Join-Path $project $name
        if(!(Test-Path -LiteralPath $file -PathType Leaf)){throw "DevAtlas prerequisite missing: $name"}
        $pending[$name]=[System.IO.File]::ReadAllText($file)
    }
    $text=$pending[$name].Replace("`r`n","`n")
    $addition=$change.addition.Replace("`r`n","`n")
    if($text.Contains($change.marker)){
        if(!$text.Contains($addition)){throw "Unrecognized Central DB Studio integration in $name. Review local changes first; no files changed."}
        continue
    }
    if($change.strategy -eq 'append'){$text+="`n"+$addition}
    else{
        $anchor=$change.anchor.Replace("`r`n","`n")
        if(!$text.Contains($anchor)){throw "Cannot locate the integration point in $name. No files changed."}
        if($change.strategy -eq 'replace'){$text=$text.Replace($anchor,$addition)}
        else{$text=$text.Replace($anchor,$addition+$anchor)}
    }
    $pending[$name]=$text
}
foreach($name in @('lib/Auth.php','lib/MigrationRunner.php','lib/DataConversion/lib.php','lib/DataConversion/xlsx.php')){
    if(!(Test-Path -LiteralPath (Join-Path $project $name) -PathType Leaf)){throw "DevAtlas prerequisite missing: $name"}
}
$historyPath=Join-Path $project 'docs/releases.json'
$document=('{"entries":'+[System.IO.File]::ReadAllText($historyPath)+'}') | ConvertFrom-Json
$history=$document.entries
if($history -isnot [array]){throw 'Release history must be a flat JSON array.'}
foreach($entry in $history){$order=0;if($entry -is [array] -or $entry.order -is [array] -or ![int]::TryParse([string]$entry.order,[ref]$order)){throw 'Release history must contain numeric order values and no nested arrays.'}}
$release=[System.IO.File]::ReadAllText((Join-Path $payload 'release.json')) | ConvertFrom-Json
$history=@($history | Where-Object {$_.id -ne $release.id})+@($release)
$pending['docs/releases.json']=ConvertTo-Json -InputObject @($history | Sort-Object @{Expression={[int]$_.order};Descending=$true}) -Depth 30
if(!$PhpPath){$command=Get-Command php -ErrorAction SilentlyContinue;if($command){$PhpPath=$command.Source}}
if(!$PhpPath){
    $folder=Join-Path (Split-Path -Parent (Split-Path -Parent $project)) 'bin/php'
    if(Test-Path -LiteralPath $folder){$PhpPath=Get-ChildItem -LiteralPath $folder -Directory | Where-Object {$_.Name -match '^php\d+\.\d+\.\d+$'} | Sort-Object @{Expression={[version]($_.Name.Substring(3))};Descending=$true} | ForEach-Object {Join-Path $_.FullName 'php.exe'} | Where-Object {Test-Path -LiteralPath $_} | Select-Object -First 1}
}
if(!$PhpPath -or !(Test-Path -LiteralPath $PhpPath -PathType Leaf)){throw 'Supply -PhpPath with the actual WAMP PHP executable.'}
$stage=Join-Path ([System.IO.Path]::GetTempPath()) ('devatlas-studio-'+[guid]::NewGuid().ToString('N'))
$backup=Join-Path $project ('writable/backups/central-db-studio-'+(Get-Date -Format 'yyyyMMdd-HHmmss')+'-'+[guid]::NewGuid().ToString('N').Substring(0,6))
$changed=New-Object System.Collections.Generic.List[string]
$createdDirs=New-Object System.Collections.Generic.List[string]
$original=@{}
try{
    foreach($name in $pending.Keys){
        $file=Join-Path $stage $name;[void][System.IO.Directory]::CreateDirectory((Split-Path -Parent $file));[System.IO.File]::WriteAllText($file,$pending[$name],$encoding)
        if($name.EndsWith('.php')){$lint=& $PhpPath -l $file 2>&1;if($LASTEXITCODE -ne 0){throw "PHP syntax failed for ${name}: $lint"}}
    }
    foreach($name in $pending.Keys){
        $file=Join-Path $project $name
        if((Test-Path -LiteralPath $file) -and [System.IO.File]::ReadAllText($file) -ceq $pending[$name]){continue}
        $original[$name]=Test-Path -LiteralPath $file
        if($original[$name]){$copy=Join-Path $backup $name;[void][System.IO.Directory]::CreateDirectory((Split-Path -Parent $copy));Copy-Item -LiteralPath $file -Destination $copy}
        $changed.Add($name)
        $parent=Split-Path -Parent $file
        if(!(Test-Path -LiteralPath $parent)){$createdDirs.Add($parent);[void][System.IO.Directory]::CreateDirectory($parent)}
        Copy-Item -LiteralPath (Join-Path $stage $name) -Destination $file -Force
    }
    if(!$SkipMigration){& $PhpPath (Join-Path $project 'bin/install-central-db-studio.php');if($LASTEXITCODE -ne 0){throw 'PostgreSQL migration failed. Application files will be restored.'}}
}catch{
    foreach($name in $changed){$file=Join-Path $project $name;if($original[$name]){Copy-Item -LiteralPath (Join-Path $backup $name) -Destination $file -Force}elseif(Test-Path -LiteralPath $file){Remove-Item -LiteralPath $file -Force}}
    foreach($folder in ($createdDirs | Sort-Object Length -Descending)){if((Test-Path -LiteralPath $folder) -and @(Get-ChildItem -LiteralPath $folder -Force).Count -eq 0){Remove-Item -LiteralPath $folder -Force}}
    throw
}finally{if(Test-Path -LiteralPath $stage){Remove-Item -LiteralPath $stage -Recurse -Force}}
if($SkipMigration){Write-Warning 'PostgreSQL migration was skipped. Run bin/install-central-db-studio.php before using the module.'}
Write-Host 'Central DB Studio installed under Data Management.' -ForegroundColor Green
if($changed.Count -gt 0){Write-Host "Backup: $backup"}
Write-Host 'Restart Apache through WAMP and press Ctrl+F5. No SQL Server scripts were executed.'
