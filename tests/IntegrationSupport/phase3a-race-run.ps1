param(
    [Parameter(Mandatory)][string] $LaneRoot,
    [Parameter(Mandatory)][string] $EvidenceDirectory
)

$ErrorActionPreference = 'Stop'
$project = (Get-Item -LiteralPath (Join-Path $PSScriptRoot '../..')).FullName
$runtime = (Get-Item -LiteralPath (Join-Path $project '../tradematrix-runtime')).FullName
$lane = (Get-Item -LiteralPath $LaneRoot).FullName
$evidence = [IO.Path]::GetFullPath($EvidenceDirectory)
$evidenceRoot = (Get-Item -LiteralPath (Join-Path $runtime 'evidence')).FullName
if ($lane -notin @((Join-Path $runtime 'current'), (Join-Path $runtime 'minimum')) -or
    [IO.Path]::GetDirectoryName($evidence) -ne $evidenceRoot -or (Test-Path -LiteralPath $evidence)) {
    throw 'Use an approved synthetic lane and a fresh directory directly under its runtime evidence root.'
}

$php = Join-Path $lane 'php/php.exe'
$ini = Join-Path $lane 'php/php.ini'
$site = Join-Path $lane 'wordpress'
$cli = Join-Path $runtime 'downloads/wp-cli-3.0.1.phar'
$fixture = Join-Path $PSScriptRoot 'phase3a-race.php'
foreach ($path in @($runtime, $lane, $evidenceRoot, $php, $ini, $site, $cli, $fixture)) {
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

function Start-Check([string] $Name, [string[]] $Arguments) {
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

function Save-CheckLog($Worker) {
    $stdout = $Worker.Stdout.GetAwaiter().GetResult()
    $stderr = $Worker.Stderr.GetAwaiter().GetResult()
    $redacted = ($stdout + $stderr) -replace '("[a-z_]*token"\s*:\s*")[a-f0-9]{32}(")', '$1[redacted]$2'
    $log = Join-Path $evidence "$($Worker.Name).log"
    if (-not (Test-Path -LiteralPath $log)) {
        [IO.File]::WriteAllText($log, $redacted)
    }
    return $stdout
}

function Complete-Check($Worker, [switch] $ExpectFailure) {
    if (-not $Worker.Process.WaitForExit(22000)) {
        throw "Timed out waiting for $($Worker.Name)."
    }
    $stdout = Save-CheckLog $Worker
    if (($Worker.Process.ExitCode -ne 0) -ne $ExpectFailure.IsPresent) {
        throw "Unexpected exit $($Worker.Process.ExitCode) from $($Worker.Name). Inspect its local log."
    }
    return $stdout
}

function Run-Fixture([string] $Name, [string] $Action, [string[]] $Extra = @()) {
    return Complete-Check (Start-Check $Name (@('eval-file', $fixture, $Action, $evidence) + $Extra))
}

function Start-Barrier([string] $Name) {
    $worker = Start-Check $Name @('eval-file', $fixture, $Name, $evidence)
    $ready = Join-Path $evidence "$Name-ready.json"
    $timer = [Diagnostics.Stopwatch]::StartNew()
    do {
        if ($worker.Process.HasExited) {
            $null = Save-CheckLog $worker
            throw "$Name exited before reaching its barrier."
        }
        if ((Test-Path -LiteralPath $ready -PathType Leaf) -and (Get-Item -LiteralPath $ready).Length -gt 0) {
            $marker = Get-Content -Raw -LiteralPath $ready | ConvertFrom-Json
            if ($worker.Process.Id -ne $marker.pid) { throw 'Unexpected barrier writer PID.' }
            return $worker
        }
        Start-Sleep -Milliseconds 35
    } while ($timer.Elapsed.TotalSeconds -lt 16)
    throw "Timed out waiting for $Name to reach its expected write boundary."
}

function Confirm-ProcessStop($Worker) {
    if ($Worker.Process.HasExited) { throw "$($Worker.Name) stopped before the controlled interruption." }
    $Worker.Process.Kill()
    if (-not $Worker.Process.WaitForExit(5000)) { throw 'The owned synthetic worker did not stop.' }
    $null = Save-CheckLog $Worker
    [IO.File]::WriteAllText(
        (Join-Path $evidence "$($Worker.Name)-interrupted.json"),
        (@{ pid = $Worker.Process.Id; exit_code = $Worker.Process.ExitCode } | ConvertTo-Json -Compress)
    )
}

function Recover-Pending([string] $Case) {
    Write-Host (Run-Fixture "$Case-pending" 'verify-pending' @($Case)).TrimEnd()
    $snapshot = Complete-Check (Start-Check "$Case-status" @('--user=lane_admin', 'tradematrix', 'binding-status'))
    $json = $snapshot | ConvertFrom-Json -AsHashtable
    $revision = [string] $json['revision']
    $token = [string] $json['token']
    if ($revision -notmatch '^[1-9][0-9]{0,18}$' -or $token -notmatch '^[0-9a-f]{32}$') {
        throw "The $Case pending operation identity could not be verified."
    }
    $operation = @('--user=lane_admin', 'tradematrix', 'reconcile-binding', "--expected-revision=$revision", "--expected-token=$token")
    $null = Complete-Check (Start-Check "$Case-no-drain" $operation) -ExpectFailure
    $wrongToken = [Guid]::NewGuid().ToString('N')
    $wrong = @('--user=lane_admin', 'tradematrix', 'reconcile-binding', "--expected-revision=$revision", "--expected-token=$wrongToken", '--writers-stopped')
    $null = Complete-Check (Start-Check "$Case-wrong-token" $wrong) -ExpectFailure
    $stale = @('--user=lane_admin', 'tradematrix', 'reconcile-binding', "--expected-revision=$([long]$revision - 1)", "--expected-token=$token", '--writers-stopped')
    $null = Complete-Check (Start-Check "$Case-stale-revision" $stale) -ExpectFailure
    $null = Complete-Check (Start-Check "$Case-reconcile" ($operation + '--writers-stopped'))
    $null = Run-Fixture "$Case-review" 'after-recovery'
}

try {
    $null = Run-Fixture 'prepare' 'prepare'
    $writer = Start-Barrier 'race'
    Write-Host (Run-Fixture 'contender' 'contend').TrimEnd()
    $other = Get-Content -Raw -LiteralPath (Join-Path $evidence 'race-contender.json') | ConvertFrom-Json
    if ($writer.Process.HasExited -or $writer.Process.Id -eq $other.pid) {
        throw 'The contender did not run in a separate process while the writer was paused.'
    }
    [IO.File]::WriteAllText((Join-Path $evidence 'race-release.json'), '{"independent_contender_completed":true}')
    $null = Complete-Check $writer
    Write-Host (Run-Fixture 'reverse-currency' 'reverse-currency').TrimEnd()
    foreach ($case in @('before-sql', 'after-sql')) {
        Confirm-ProcessStop (Start-Barrier $case)
        Recover-Pending $case
    }
    $null = Run-Fixture 'reject-write' 'reject-write'
    Recover-Pending 'reject-write'
    Write-Host (Run-Fixture 'unavailable' 'unavailable').TrimEnd()
    Write-Host (Run-Fixture 'finish' 'finish').TrimEnd()
} finally {
    foreach ($worker in $workers) {
        if (-not $worker.Process.HasExited) {
            $worker.Process.Kill()
            if (-not $worker.Process.WaitForExit(4000)) {
                throw "The owned test process $($worker.Name) could not be stopped."
            }
        }
        $null = Save-CheckLog $worker
        $worker.Process.Dispose()
    }
}

Write-Host "Binding observation race and interruption checks passed. Evidence: $evidence"
