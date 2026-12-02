param(
    [Parameter(Mandatory)][string]$LaneRoot,
    [Parameter(Mandatory)][string]$EvidenceDirectory
)

$ErrorActionPreference = 'Stop'
$project = (Get-Item -LiteralPath (Join-Path $PSScriptRoot '../..')).FullName
$lane = (Get-Item -LiteralPath $LaneRoot).FullName
$runtime = Split-Path -Parent $lane
$evidence = [IO.Path]::GetFullPath($EvidenceDirectory)
$evidenceParent = Get-Item -LiteralPath (Split-Path -Parent $evidence)
$projectPrefix = $project + [IO.Path]::DirectorySeparatorChar
if ($evidence -eq $project -or $evidence.StartsWith($projectPrefix, [StringComparison]::OrdinalIgnoreCase) -or
    ($evidenceParent.Attributes -band [IO.FileAttributes]::ReparsePoint) -or
    (Test-Path -LiteralPath $evidence)) {
    throw 'Use a new evidence directory outside the product repository.'
}

$php = Join-Path $lane 'php/php.exe'
$ini = Join-Path $lane 'php/php.ini'
$site = Join-Path $lane wordpress
$cli = Join-Path $runtime 'downloads/wp-cli-3.0.1.phar'
$fixture = Join-Path $PSScriptRoot foundation.php
$transactions = Join-Path $PSScriptRoot transactions.php
$lifecycle = Join-Path $PSScriptRoot lifecycle.php
foreach ($path in @($runtime, $lane, $php, $ini, $site, $cli, $fixture, $transactions, $lifecycle)) {
    if ((Get-Item -LiteralPath $path).Attributes -band [IO.FileAttributes]::ReparsePoint) {
        throw "Unexpected reparse point: $path"
    }
}
[void][IO.Directory]::CreateDirectory($evidence)

$environment = @{
    PHP_INI_SCAN_DIR = (Join-Path $lane tmp)
    WP_CLI_CONFIG_PATH = (Join-Path $runtime wp-cli-local.yml)
    WP_CLI_CACHE_DIR = (Join-Path $lane wp-cli-cache)
    TRADEMATRIX_INTEGRATION = '1'
}
$workers = [Collections.Generic.List[object]]::new()

function Start-Check([string]$Name, [string[]]$Arguments) {
    $info = [Diagnostics.ProcessStartInfo]::new()
    $info.FileName = $php
    $info.WorkingDirectory = $site
    $info.UseShellExecute = $false
    $info.CreateNoWindow = $true
    $info.RedirectStandardOutput = $true
    $info.RedirectStandardError = $true
    foreach ($argument in (@('-c', $ini, $cli, "--path=$site") + $Arguments)) {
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

function Complete-Check($Worker) {
    if (-not $Worker.Process.WaitForExit(30000)) {
        throw "Integration process $($Worker.Name) timed out."
    }
    $stdout = $Worker.Stdout.GetAwaiter().GetResult()
    $stderr = $Worker.Stderr.GetAwaiter().GetResult()
    [IO.File]::WriteAllText((Join-Path $evidence "$($Worker.Name).log"), $stdout + $stderr)
    if ($Worker.Process.ExitCode -ne 0) {
        throw "Integration process $($Worker.Name) failed with exit $($Worker.Process.ExitCode). Inspect its local log."
    }
    if ($stdout) { Write-Host $stdout.TrimEnd() }
}

function Await-Barriers([string[]]$Names) {
    $timer = [Diagnostics.Stopwatch]::StartNew()
    do {
        $missing = @($Names | Where-Object { -not (Test-Path -LiteralPath (Join-Path $evidence $_) -PathType Leaf) })
        if ($missing.Count -eq 0) { return }
        foreach ($worker in $workers) {
            if ($worker.Process.HasExited -and $worker.Process.ExitCode -ne 0) { Complete-Check $worker }
        }
        Start-Sleep -Milliseconds 40
    } while ($timer.Elapsed.TotalSeconds -lt 20)
    throw "Timed out waiting for integration barriers: $($missing -join ', ')"
}

try {
    Complete-Check (Start-Check 'woocommerce-skipped' @('--skip-plugins=woocommerce', 'eval-file', $lifecycle, 'woocommerce-skipped', $evidence))
    Complete-Check (Start-Check 'foundation' @('eval-file', $fixture, 'exercise', $evidence))
    Complete-Check (Start-Check 'deactivate' @('plugin', 'deactivate', 'tradematrix'))
    Complete-Check (Start-Check 'activate' @('plugin', 'activate', 'tradematrix'))
    Complete-Check (Start-Check 'verify-reactivation' @('eval-file', $fixture, 'verify-reactivation', $evidence))
    Complete-Check (Start-Check 'transaction-prepare' @('eval-file', $transactions, 'prepare', $evidence))

    $reader = Start-Check 'transaction-reader' @('eval-file', $transactions, 'reader', $evidence)
    $first = Start-Check 'transaction-first' @('eval-file', $transactions, 'writer', $evidence, 'first')
    $second = Start-Check 'transaction-second' @('eval-file', $transactions, 'writer', $evidence, 'second')
    Await-Barriers @('reader-ready.json', 'first-ready.json', 'second-ready.json')
    [IO.File]::WriteAllText((Join-Path $evidence 'start-writers.json'), '{}')
    Complete-Check $first
    Complete-Check $second
    [IO.File]::WriteAllText((Join-Path $evidence 'writers-finished.json'), '{}')
    Complete-Check $reader
    Complete-Check (Start-Check 'transaction-verify' @('eval-file', $transactions, 'verify', $evidence))
    Complete-Check (Start-Check 'lifecycle-retention' @('eval-file', $lifecycle, 'retention', $evidence))
} finally {
    foreach ($worker in $workers) {
        if (-not $worker.Process.HasExited -and -not $worker.Process.WaitForExit(27500)) {
            $worker.Process.Kill()
            if (-not $worker.Process.WaitForExit(5000)) {
                throw "Integration worker $($worker.Name) could not be stopped."
            }
        }
        if (-not (Test-Path -LiteralPath (Join-Path $evidence "$($worker.Name).log"))) {
            [IO.File]::WriteAllText((Join-Path $evidence "$($worker.Name).log"), $worker.Stdout.GetAwaiter().GetResult() + $worker.Stderr.GetAwaiter().GetResult())
        }
        $worker.Process.Dispose()
    }
}

Write-Host "Foundation integration checks passed. Evidence: $evidence"
