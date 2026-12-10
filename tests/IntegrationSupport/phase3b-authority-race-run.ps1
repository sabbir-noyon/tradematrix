param(
    [Parameter(Mandatory)][string] $LaneRoot,
    [Parameter(Mandatory)][string] $EvidenceDirectory,
    [ValidateSet('standard', 'vip')][string] $Group = 'vip',
    [ValidateSet('rule', 'membership', 'binding')][string] $Case = 'rule'
)

$ErrorActionPreference = 'Stop'
$project = (Get-Item -LiteralPath (Join-Path $PSScriptRoot '../..')).FullName
$runtime = (Get-Item -LiteralPath (Join-Path $project '../tradematrix-runtime')).FullName
$lane = (Get-Item -LiteralPath $LaneRoot).FullName
$laneName = Split-Path -Leaf $lane
$evidence = [IO.Path]::GetFullPath($EvidenceDirectory)
$evidenceRoot = (Get-Item -LiteralPath (Join-Path $runtime 'evidence')).FullName
$namePattern = "^phase-03b-authority-race-$laneName-[0-9a-f]{8}$"
if ($lane -notin @((Join-Path $runtime 'current'), (Join-Path $runtime 'minimum')) -or
    [IO.Path]::GetDirectoryName($evidence) -ne $evidenceRoot -or
    (Split-Path -Leaf $evidence) -cnotmatch $namePattern -or (Test-Path -LiteralPath $evidence)) {
    throw 'Use an approved synthetic lane and a fresh, lane-specific runtime evidence directory.'
}

$php = Join-Path $lane 'php/php.exe'
$ini = Join-Path $lane 'php/php.ini'
$site = Join-Path $lane 'wordpress'
$cli = Join-Path $runtime 'downloads/wp-cli-3.0.1.phar'
$fixture = Join-Path $PSScriptRoot 'phase3b-authority-race.php'
foreach ($path in @($runtime, $lane, $evidenceRoot, $php, $ini, $site, $cli, $fixture)) {
    if ((Get-Item -LiteralPath $path).Attributes -band [IO.FileAttributes]::ReparsePoint) {
        throw "Unexpected reparse point: $path"
    }
}
[void][IO.Directory]::CreateDirectory($evidence)

function Start-RaceProcess([string] $Action) {
    $info = [Diagnostics.ProcessStartInfo]::new()
    $info.FileName = $php
    $info.WorkingDirectory = $site
    $info.UseShellExecute = $false
    $info.CreateNoWindow = $true
    $info.RedirectStandardOutput = $true
    $info.RedirectStandardError = $true
    foreach ($argument in @('-c', $ini, '-d', 'memory_limit=256M', $cli, "--path=$site", 'eval-file', $fixture, $Action, $Case, $Group, $evidence)) {
        [void]$info.ArgumentList.Add($argument)
    }
    $info.Environment['PHP_INI_SCAN_DIR'] = Join-Path $lane 'tmp'
    $info.Environment['WP_CLI_CONFIG_PATH'] = Join-Path $runtime 'wp-cli-isolated.yml'
    $info.Environment['WP_CLI_CACHE_DIR'] = Join-Path $lane 'wp-cli-cache'
    $info.Environment['TRADEMATRIX_INTEGRATION'] = '1'
    $process = [Diagnostics.Process]::Start($info)
    $operations.Add([pscustomobject]@{
        Name = $Action
        Process = $process
        Stdout = $process.StandardOutput.ReadToEndAsync()
        Stderr = $process.StandardError.ReadToEndAsync()
    })
    return $operations[$operations.Count - 1]
}

function Wait-RaceProcess($Operation) {
    if (-not $Operation.Process.WaitForExit(15000)) {
        throw "Timed out waiting for the owned $($Operation.Name) process."
    }
    if ($Operation.Process.ExitCode -ne 0) {
        throw "The owned $($Operation.Name) process exited $($Operation.Process.ExitCode). Check its preserved log."
    }
}

$operations = [Collections.Generic.List[object]]::new()
$mutated = Join-Path $evidence 'mutated.json'
$intent = Join-Path $evidence 'mutation-intent.json'
try {
    if ($Case -eq 'binding') {
        Wait-RaceProcess (Start-RaceProcess 'prepare-binding')
    }
    $worker = Start-RaceProcess 'worker'
    $ready = Join-Path $evidence 'ready.json'
    $timer = [Diagnostics.Stopwatch]::StartNew()
    while (-not (Test-Path -LiteralPath $ready -PathType Leaf)) {
        if ($worker.Process.HasExited -or $timer.Elapsed.TotalSeconds -gt 15) {
            throw 'The native cart worker did not reach its final authority barrier.'
        }
        Start-Sleep -Milliseconds 35
    }
    $workerMarker = Get-Content -LiteralPath $ready -Raw | ConvertFrom-Json
    if ($workerMarker.pid -ne $worker.Process.Id -or $worker.Process.HasExited) {
        throw 'The native cart barrier does not belong to the waiting worker.'
    }

    $writer = Start-RaceProcess 'mutate'
    Wait-RaceProcess $writer
    $writerMarker = Get-Content -LiteralPath $mutated -Raw | ConvertFrom-Json
    if ($writerMarker.pid -ne $writer.Process.Id -or $worker.Process.HasExited -or
        $workerMarker.db_connection -eq $writerMarker.db_connection) {
        throw 'The committed mutation was not attributed to a distinct connection while the cart worker waited.'
    }
    [IO.File]::WriteAllText((Join-Path $evidence 'release.json'), '{"independent_writer_completed":true}')
    Wait-RaceProcess $worker
} finally {
    foreach ($operation in $operations) {
        if (-not $operation.Process.HasExited -and -not $operation.Process.WaitForExit(5000)) {
            throw "The $($operation.Name) process is still running. Reconcile it before any fixture restoration."
        }
        $logs = $operation.Stdout.GetAwaiter().GetResult() + $operation.Stderr.GetAwaiter().GetResult()
        [IO.File]::WriteAllText((Join-Path $evidence "$($operation.Name).log"), $logs)
        $operation.Process.Dispose()
    }
    if (Test-Path -LiteralPath $mutated -PathType Leaf) {
        $restore = Start-RaceProcess 'restore'
        try {
            Wait-RaceProcess $restore
        } finally {
            if ($restore.Process.HasExited) {
                $logs = $restore.Stdout.GetAwaiter().GetResult() + $restore.Stderr.GetAwaiter().GetResult()
                [IO.File]::WriteAllText((Join-Path $evidence 'restore.log'), $logs)
                $restore.Process.Dispose()
            }
        }
    } elseif (Test-Path -LiteralPath $intent -PathType Leaf) {
        throw 'An authority mutation may have committed. Inspect its preserved intent and actual fixture state before proceeding.'
    }
    if ($Case -eq 'binding' -and (Test-Path -LiteralPath (Join-Path $evidence 'fixture-owned.json') -PathType Leaf)) {
        $retire = Start-RaceProcess 'retire-binding'
        try {
            Wait-RaceProcess $retire
        } finally {
            if ($retire.Process.HasExited) {
                $logs = $retire.Stdout.GetAwaiter().GetResult() + $retire.Stderr.GetAwaiter().GetResult()
                [IO.File]::WriteAllText((Join-Path $evidence 'retire-binding.log'), $logs)
                $retire.Process.Dispose()
            }
        }
    }
}

Get-Content -LiteralPath (Join-Path $evidence 'worker-result.json'), (Join-Path $evidence 'restored.json')
Write-Output "Native cart authority race ($Case) passed. Evidence: $evidence"
