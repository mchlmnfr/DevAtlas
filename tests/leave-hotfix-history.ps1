# Run with PowerShell 7 to check both modern and Windows PowerShell JSON output.
$ErrorActionPreference = 'Stop'
if ($PSVersionTable.PSVersion.Major -lt 7) {
    throw 'Use PowerShell 7 (pwsh) to emulate both JSON output styles in this test.'
}
$root = Split-Path $PSScriptRoot -Parent
$payload = Join-Path $root 'bin/leave-approval-fix'
$installer = [System.IO.File]::ReadAllText((Join-Path $root 'bin/Update-LeaveApprovalFix.ps1'))
$start = $installer.IndexOf('$release = ConvertFrom-Json ')
$end = $installer.IndexOf('$stage = ', $start)
if ($start -lt 0 -or $end -le $start) { throw 'Release-history block not found.' }
$historyBlock = [scriptblock]::Create($installer.Substring($start, $end - $start))
$release = Microsoft.PowerShell.Utility\ConvertFrom-Json -InputObject ([System.IO.File]::ReadAllText((Join-Path $payload 'release.json')))
$installedJson = Microsoft.PowerShell.Utility\ConvertTo-Json -InputObject @($release) -Depth 30
$checks = 0

# NoEnumerate reproduces how Windows PowerShell emits the top-level JSON array.
$nested = @(Microsoft.PowerShell.Utility\ConvertFrom-Json -InputObject '[{"order":29},{"order":30}]' -NoEnumerate)
$reproduced = $false
try { $null = $nested | Sort-Object -Property @{ Expression = { [int]$_.order }; Descending = $true } }
catch { $reproduced = $_.Exception.Message -match 'System.Object\[\]' }
if (-not $reproduced) { throw 'The original nested-array error was not reproduced.' }
$checks++

function ConvertFrom-Json {
    param([string]$InputObject)
    if ($script:legacyOutput) {
        Microsoft.PowerShell.Utility\ConvertFrom-Json -InputObject $InputObject -NoEnumerate
    }
    else {
        Microsoft.PowerShell.Utility\ConvertFrom-Json -InputObject $InputObject
    }
}

$cases = @(
    @{ Name = 'multiple releases'; Json = '[{"id":"r29","order":29},{"id":"r30","order":30}]'; Expected = '31,30,29' },
    @{ Name = 'single release'; Json = '[{"id":"r30","order":30}]'; Expected = '31,30' },
    @{ Name = 'empty history'; Json = '[]'; Expected = '31' },
    @{ Name = 'newer local release'; Json = '[{"id":"local","order":100,"custom":"keep me"},{"id":"r30","order":30}]'; Expected = '100,31,30' },
    @{ Name = 'existing installation'; Json = $installedJson; Expected = '31'; Unchanged = $true },
    @{ Name = 'extra release metadata'; Json = '[{"id":"r30","order":30,"date":"2026-11-13","changes":["one","two"],"extra":{"keep":true}}]'; Expected = '31,30' }
)
foreach ($mode in @($false, $true)) {
    $script:legacyOutput = $mode
    foreach ($case in $cases) {
        $originals = @{ 'docs/releases.json' = $case.Json }
        $candidates = [ordered]@{}
        . $historyBlock
        if ($case.Unchanged) {
            if ($candidates.Contains('docs/releases.json')) { throw 'An installed release was rewritten.' }
            $resultJson = $case.Json
        }
        else {
            $resultJson = $candidates['docs/releases.json']
        }
        $result = Microsoft.PowerShell.Utility\ConvertFrom-Json -InputObject $resultJson -NoEnumerate
        if (($result.order -join ',') -ne $case.Expected) { throw "Release order failed: $($case.Name), legacy=$mode" }
        if (@($result | Where-Object { $_ -is [array] }).Count) { throw 'Nested history was serialized.' }
        $before = Microsoft.PowerShell.Utility\ConvertFrom-Json -InputObject $case.Json -NoEnumerate
        foreach ($item in $before) {
            $same = @($result | Where-Object { $_.id -eq $item.id })
            if ($same.Count -ne 1) { throw 'An existing release was lost or duplicated.' }
            $left = Microsoft.PowerShell.Utility\ConvertTo-Json -InputObject $item -Depth 30 -Compress
            $right = Microsoft.PowerShell.Utility\ConvertTo-Json -InputObject $same[0] -Depth 30 -Compress
            if ($left -cne $right) { throw 'Existing release metadata changed.' }
        }
        $checks++
        Write-Host "PASS $($case.Name), legacy=$mode"
    }
}
Write-Host "Leave hotfix history: $checks checks passed."
