param(
    [Parameter(Mandatory)][string] $LaneRoot,
    [Parameter(Mandatory)][string] $EvidenceDirectory
)

$ErrorActionPreference = 'Stop'
$project = (Get-Item -LiteralPath (Join-Path $PSScriptRoot '../..')).FullName
$runtime = (Get-Item -LiteralPath (Join-Path $project '../tradematrix-runtime')).FullName
$lane = (Get-Item -LiteralPath $LaneRoot).FullName
if ($lane -notin @((Join-Path $runtime 'current'), (Join-Path $runtime 'minimum'))) {
    throw 'Use one of the two established synthetic TradeMatrix lanes.'
}

$evidenceRoot = Get-Item -LiteralPath (Join-Path $runtime 'evidence')
$evidence = [IO.Path]::GetFullPath($EvidenceDirectory)
if ([IO.Path]::GetDirectoryName($evidence) -ne $evidenceRoot.FullName -or (Test-Path -LiteralPath $evidence)) {
    throw 'Use a new evidence directory directly under the TradeMatrix runtime evidence directory.'
}
$php = Join-Path $lane 'php/php.exe'
$ini = Join-Path $lane 'php/php.ini'
$site = Join-Path $lane 'wordpress'
$cli = Join-Path $runtime 'downloads/wp-cli-3.0.1.phar'
$fixture = Join-Path $PSScriptRoot 'group-journal.php'
foreach ($path in @($runtime, $lane, $evidenceRoot.FullName, $php, $ini, $site, $cli, $fixture)) {
    if ((Get-Item -LiteralPath $path).Attributes -band [IO.FileAttributes]::ReparsePoint) {
        throw "Unexpected reparse point: $path"
    }
}
[void][IO.Directory]::CreateDirectory($evidence)

$environment = @{
    PHP_INI_SCAN_DIR = (Join-Path $lane 'tmp')
    WP_CLI_CONFIG_PATH = (Join-Path $runtime 'wp-cli-local.yml')
    WP_CLI_CACHE_DIR = (Join-Path $lane 'wp-cli-cache')
    TRADEMATRIX_INTEGRATION = '1'
}
$workers = [Collections.Generic.List[object]]::new()

function Start-JournalCheck([string] $Name, [string[]] $Arguments) {
    $info = [Diagnostics.ProcessStartInfo]::new()
    $info.FileName = $php
    $info.WorkingDirectory = $site
    $info.UseShellExecute = $false
    $info.CreateNoWindow = $true
    $info.RedirectStandardOutput = $true
    $info.RedirectStandardError = $true
    foreach ($argument in (@('-c', $ini, '-d', 'memory_limit=256M', $cli, "--path=$site") + $Arguments)) {
        $info.ArgumentList.Add($argument)
    }
    foreach ($entry in $environment.GetEnumerator()) {
        $info.Environment[$entry.Key] = $entry.Value
    }
    $process = [Diagnostics.Process]::Start($info)
    $worker = [pscustomobject]@{
        Name = $Name
        Process = $process
        Stdout = $process.StandardOutput.ReadToEndAsync()
        Stderr = $process.StandardError.ReadToEndAsync()
    }
    $workers.Add($worker)
    return $worker
}

function Complete-JournalCheck($Worker, [switch] $ExpectRejection) {
    if (-not $Worker.Process.WaitForExit(25000)) {
        throw "Timed out waiting for group journal worker $($Worker.Name)."
    }
    $stdout = $Worker.Stdout.GetAwaiter().GetResult()
    $stderr = $Worker.Stderr.GetAwaiter().GetResult()
    $logText = ($stdout + $stderr) -replace '("token"\s*:\s*")[a-f0-9]{64}(")', '$1[redacted]$2'
    [IO.File]::WriteAllText((Join-Path $evidence "$($Worker.Name).log"), $logText)
    if ($ExpectRejection) {
        if ($Worker.Process.ExitCode -eq 0 -or ($stdout + $stderr) -notmatch 'writers-stopped') {
            throw "Group journal worker $($Worker.Name) did not explicitly reject missing drain confirmation."
        }
        return
    }
    if ($Worker.Process.ExitCode -ne 0) {
        throw "Group journal worker $($Worker.Name) failed. See its local log."
    }
    return $stdout
}

$release = Join-Path $evidence 'group-journal-release.json'
try {
    Write-Host (Complete-JournalCheck (Start-JournalCheck 'prepare' @('eval-file', $fixture, 'prepare', $evidence))).TrimEnd()
    $writer = Start-JournalCheck 'writer' @('eval-file', $fixture, 'writer', $evidence)
    $ready = Join-Path $evidence 'group-journal-writer-ready.json'
    $timer = [Diagnostics.Stopwatch]::StartNew()
    while (-not (Test-Path -LiteralPath $ready -PathType Leaf) -or (Get-Item -LiteralPath $ready).Length -eq 0) {
        if ($writer.Process.HasExited) {
            $null = Complete-JournalCheck $writer
            throw 'The writer stopped before reaching its native role barrier.'
        }
        if ($timer.Elapsed.TotalSeconds -gt 15) { throw 'Timed out waiting for the writer barrier.' }
        Start-Sleep -Milliseconds 35
    }
    $barrier = Get-Content -Raw -LiteralPath $ready | ConvertFrom-Json
    if ($writer.Process.HasExited -or $barrier.pid -ne $writer.Process.Id) {
        throw 'The synthetic role writer is no longer paused.'
    }
    $contender = Complete-JournalCheck (Start-JournalCheck 'contender' @(
        'eval-file', $fixture, 'contender', $evidence, "$($writer.Process.Id)"
    ))
    if ($writer.Process.HasExited) { throw 'The original writer was not alive during rejection of the contender.' }
    [IO.File]::WriteAllText($release, '{"writer_alive_after_contender":true}')
    Write-Host $contender.TrimEnd()
    $null = Complete-JournalCheck $writer
    $seed = Get-Content -Raw -LiteralPath (Join-Path $evidence 'group-journal-seed.json') | ConvertFrom-Json
    $arguments = @('--user=lane_admin', 'tradematrix', 'reconcile-group', "$($seed.target)")
    Complete-JournalCheck (Start-JournalCheck 'reconcile-without-assertion' $arguments) -ExpectRejection
    Complete-JournalCheck (Start-JournalCheck 'reconcile-negated-assertion' ($arguments + '--no-writers-stopped')) -ExpectRejection
    $null = Complete-JournalCheck (Start-JournalCheck 'verify-pending' @('eval-file', $fixture, 'verify-pending', $evidence))
    $null = Complete-JournalCheck (Start-JournalCheck 'reconcile' ($arguments + '--writers-stopped'))
    Write-Host (Complete-JournalCheck (Start-JournalCheck 'verify' @('eval-file', $fixture, 'verify-recovered', $evidence))).TrimEnd()
} finally {
    if (-not (Test-Path -LiteralPath $release)) {
        [IO.File]::WriteAllText($release, '{"writer_alive_after_contender":false}')
    }
    foreach ($worker in $workers) {
        if (-not $worker.Process.HasExited -and -not $worker.Process.WaitForExit(4000)) {
            $worker.Process.Kill()
            if (-not $worker.Process.WaitForExit(4000)) {
                throw "The owned group journal worker $($worker.Name) could not be stopped."
            }
        }
        $log = Join-Path $evidence "$($worker.Name).log"
        if (-not (Test-Path -LiteralPath $log)) {
            $rawLog = $worker.Stdout.GetAwaiter().GetResult() + $worker.Stderr.GetAwaiter().GetResult()
            $logText = $rawLog -replace '("token"\s*:\s*")[a-f0-9]{64}(")', '$1[redacted]$2'
            [IO.File]::WriteAllText($log, $logText)
        }
        $worker.Process.Dispose()
    }
}

Write-Host "Group journal integration checks passed. Evidence: $evidence"
