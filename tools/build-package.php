<?php

/**
 * Build the internal installable candidate from a clean, committed source tree.
 */

declare(strict_types=1);

/**
 * Run a local tool without shell expansion.
 *
 * Tool output is withheld on failure because it can contain local configuration.
 *
 * @param list<string> $arguments
 * @param array<string, string>|null $environment
 */
function runTool(array $arguments, string $directory, ?array $environment = null): string
{
    $process = proc_open(
        $arguments,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $directory,
        $environment
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start a build tool.');
    }

    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $output === false) {
        throw new RuntimeException(basename($arguments[0]) . ' failed during ' . $arguments[1] . '.');
    }

    return trim($output);
}

/**
 * Use a new output directory outside Git so existing builds cannot be overwritten.
 */
function outputDirectory(string $requested, string $root): string
{
    $requested = rtrim(str_replace('\\', '/', $requested), '/');
    $parent = realpath(dirname($requested));
    $name = basename($requested);
    if ($parent === false || !is_dir($parent) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $name)) {
        throw new RuntimeException('Provide a new named output directory with an existing parent.');
    }
    $directory = str_replace('\\', '/', $parent) . '/' . $name;
    if (str_starts_with(strtolower($directory) . '/', strtolower($root) . '/')) {
        throw new RuntimeException('The output directory must be outside the source checkout.');
    }
    if (file_exists($directory) || is_link($directory)) {
        throw new RuntimeException('The output directory already exists.');
    }

    return $directory;
}

/**
 * @return list<string>
 */
function productionPaths(array $git, string $root, string $revision): array
{
    $paths = [
        'LICENSE',
        'README.md',
        'assets/css/catalog-estimate.css',
        'assets/js/catalog-estimate.js',
        'assets/js/checkout-review.js',
        'build/admin.css',
        'build/admin.js',
        'composer.json',
        'composer.lock',
        'docs/catalog-estimates.md',
        'docs/foundation-api.md',
        'docs/historical-order-audit.md',
        'docs/merchant-workspace.md',
        'docs/package.md',
        'docs/pricing-engine.md',
        'docs/schema.md',
        'docs/woocommerce-contract.md',
        'tradematrix.php',
        'uninstall.php',
    ];
    $tracked = explode("\n", runTool([...$git, 'ls-tree', '-r', '--name-only', $revision], $root));
    foreach ($tracked as $path) {
        if (preg_match('~^src/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.php$~D', $path)) {
            $paths[] = $path;
        }
    }
    if (array_diff($paths, $tracked)) {
        throw new RuntimeException('An allowlisted production file is absent from the commit.');
    }
    sort($paths, SORT_STRING);

    return $paths;
}

/**
 * Read an allowlisted regular file and screen its text for private material.
 */
function productionFile(string $directory, string $path): string
{
    $file = $directory . '/' . $path;
    if (!is_file($file) || is_link($file)) {
        throw new RuntimeException('Missing or unexpected production file ' . $path);
    }
    $data = file_get_contents($file);
    if ($data === false || preg_match(
        '~Meridian Supply|tmx4c_review|tmx-owner-demo|synthetic-login\.local\.json|'
        . '-----BEGIN [A-Z ]*PRIVATE KEY-----|(?:ghp_|github_pat_|glpat-)[_A-Za-z0-9]{20,}'
        . '|(?:DB_PASSWORD|COMPOSER_AUTH|AWS_SECRET_ACCESS_KEY)[\'"]?\s*(?:=|,|:)\s*[\'"][^\'"]{8,}[\'"]~i',
        $data
    )) {
        throw new RuntimeException('Unreadable or private material detected in ' . $path);
    }

    return $data;
}

/**
 * Generate an offline runtime-only autoloader and confirm its exact file set.
 *
 * @return array{files: list<string>, version: string}
 */
function productionAutoload(string $directory, string $composer, string $workspace, string $version): array
{
    $lock = json_decode(productionFile($directory, 'composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    if (($lock['packages'] ?? null) !== []) {
        throw new RuntimeException('Review runtime dependency files and licenses before extending the package allowlist.');
    }
    $environment = getenv();
    unset($environment['COMPOSER'], $environment['COMPOSER_AUTH'], $environment['COMPOSER_VENDOR_DIR'], $environment['COMPOSER_IGNORE_PLATFORM_REQS'], $environment['COMPOSER_IGNORE_PLATFORM_REQ']);
    $environment['COMPOSER_HOME'] = $workspace . '/composer-home';
    $environment['COMPOSER_CACHE_DIR'] = $workspace . '/composer-cache';
    $environment['COMPOSER_DISABLE_NETWORK'] = '1';
    $environment['COMPOSER_ROOT_VERSION'] = $version;

    $ini = php_ini_loaded_file();
    $tool = [PHP_BINARY, ...($ini === false ? [] : ['-c', $ini]), '-d', 'sys_temp_dir=' . $workspace, $composer];
    $toolVersion = runTool([...$tool, '--version', '--no-ansi'], $directory, $environment);
    if (!preg_match('/Composer version (\d+\.\d+\.\d+)/', $toolVersion, $matches)) {
        throw new RuntimeException('Could not determine the local Composer version.');
    }
    runTool([...$tool, 'install', '--no-dev', '--no-plugins', '--no-scripts', '--no-interaction', '--no-ansi'], $directory, $environment);
    $files = [
        'vendor/autoload.php',
        'vendor/composer/ClassLoader.php',
        'vendor/composer/InstalledVersions.php',
        'vendor/composer/LICENSE',
        'vendor/composer/autoload_classmap.php',
        'vendor/composer/autoload_namespaces.php',
        'vendor/composer/autoload_psr4.php',
        'vendor/composer/autoload_real.php',
        'vendor/composer/autoload_static.php',
        'vendor/composer/installed.json',
        'vendor/composer/installed.php',
        'vendor/composer/platform_check.php',
    ];
    $installed = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory . '/vendor', FilesystemIterator::SKIP_DOTS));
    $actual = [];
    foreach ($installed as $item) {
        if (!$item->isFile() || $item->isLink()) {
            throw new RuntimeException('Composer produced an unexpected filesystem entry.');
        }
        $actual[] = substr(str_replace('\\', '/', $item->getPathname()), strlen($directory) + 1);
    }
    if (array_diff($actual, $files) || array_diff($files, $actual)) {
        throw new RuntimeException('Composer output differs from the runtime allowlist.');
    }

    return ['files' => $files, 'version' => $matches[1]];
}

function openArchive(string $path, int $flags): ZipArchive
{
    $zip = new ZipArchive();
    if ($zip->open($path, $flags) !== true) {
        throw new RuntimeException('Could not open a package archive.');
    }

    return $zip;
}

/**
 * @return array<string, array{bytes: int, sha256: string}>
 */
function writeArchive(string $directory, array $paths, string $destination): array
{
    sort($paths, SORT_STRING);
    $entries = [];
    $zip = openArchive($destination, ZipArchive::CREATE | ZipArchive::EXCL);
    try {
        foreach ($paths as $path) {
            $name = 'tradematrix/' . $path;
            $data = productionFile($directory, $path);
            if (!$zip->addFromString($name, $data)
                || !$zip->setMtimeName($name, 946684800)
                || !$zip->setCompressionName($name, ZipArchive::CM_STORE)
                || !$zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16)) {
                throw new RuntimeException('Could not write package entry ' . $path);
            }
            $entries[$name] = ['bytes' => strlen($data), 'sha256' => hash('sha256', $data)];
        }
    } finally {
        if (!$zip->close()) {
            throw new RuntimeException('Could not finalize the package archive.');
        }
    }

    return $entries;
}

function removeWorkspace(string $workspace, string $destination): void
{
    $resolved = realpath($workspace);
    if ($resolved === false || is_link($workspace)
        || str_replace('\\', '/', $resolved) !== $destination . '/staging') {
        throw new RuntimeException('Build workspace ownership could not be verified for cleanup.');
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $path = $item->getPathname();
        $removed = $item->isDir() && !$item->isLink() ? rmdir($path) : unlink($path);
        if (!$removed) {
            throw new RuntimeException('Temporary build workspace cleanup failed.');
        }
    }
    if (!rmdir($resolved)) {
        throw new RuntimeException('Temporary build directory cleanup failed.');
    }
}

function buildPackage(string $composer, string $output): void
{
    $composer = realpath($composer);
    $root = str_replace('\\', '/', dirname(__DIR__));
    if ($composer === false || !is_file($composer) || !class_exists(ZipArchive::class)) {
        throw new RuntimeException('A local Composer PHAR and the PHP zip extension are required.');
    }

    $destination = outputDirectory($output, $root);
    $git = ['git', '-c', 'safe.directory=' . $root];
    if (runTool([...$git, 'status', '--porcelain'], $root) !== '') {
        throw new RuntimeException('Commit the intended source and generated assets before building.');
    }
    $revision = runTool([...$git, 'rev-parse', 'HEAD'], $root);
    $paths = productionPaths($git, $root, $revision);

    $workspace = $destination . '/staging';
    $stage = $workspace . '/source';
    if (!mkdir($stage, 0700, true)) {
        throw new RuntimeException('Could not initialize the build directory.');
    }
    $sourceArchive = $workspace . '/source.zip';
    runTool([
        ...$git,
        '-c', 'core.autocrlf=false',
        '-c', 'core.eol=lf',
        'archive', '--format=zip', '--output=' . $sourceArchive, $revision, '--', ...$paths,
    ], $root);
    $zip = openArchive($sourceArchive, ZipArchive::RDONLY);
    try {
        foreach ($paths as $path) {
            $data = $zip->getFromName($path);
            if ($data === false) {
                throw new RuntimeException('Git archive lacks ' . $path);
            }
            $parent = dirname($stage . '/' . $path);
            if (!is_dir($parent) && !mkdir($parent, 0700, true)) {
                throw new RuntimeException('Could not create a source staging path.');
            }
            if (file_put_contents($stage . '/' . $path, $data) !== strlen($data)) {
                throw new RuntimeException('Could not stage ' . $path);
            }
        }
    } finally {
        $zip->close();
    }

    $main = productionFile($stage, 'tradematrix.php');
    if (!preg_match('/^\s*\*\s*Version:\s*(\d+\.\d+\.\d+)\s*$/m', $main, $matches)) {
        throw new RuntimeException('No supported plugin version was found.');
    }
    $version = $matches[1];
    $autoload = productionAutoload($stage, $composer, $workspace, $version);
    $name = "tradematrix-$version-internal.zip";
    $entries = writeArchive($stage, [...$paths, ...$autoload['files']], $workspace . '/' . $name);
    $manifest = [
        'qualification' => 'internal-non-production',
        'plugin_version' => $version,
        'source_commit' => $revision,
        'composer_version' => $autoload['version'],
        'composer_sha256' => hash_file('sha256', $composer),
        'archive' => ['name' => $name, 'sha256' => hash_file('sha256', $workspace . '/' . $name)],
        'entries' => $entries,
    ];
    $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    if (file_put_contents($destination . '/manifest.json', $json) !== strlen($json)
        || !rename($workspace . '/' . $name, $destination . '/' . $name)) {
        throw new RuntimeException('Could not publish build files to the local output directory.');
    }
    removeWorkspace($workspace, $destination);
    echo $destination . '/' . $name . PHP_EOL;
    echo 'SHA-256 ' . $manifest['archive']['sha256'] . PHP_EOL;
}

try {
    date_default_timezone_set('UTC');
    $options = getopt('', ['composer:', 'output:'], $end);
    if ($end !== $argc || !is_string($options['composer'] ?? null) || !is_string($options['output'] ?? null)) {
        throw new InvalidArgumentException('Usage: php tools/build-package.php --composer=/path/composer.phar --output=/new/output');
    }
    buildPackage($options['composer'], $options['output']);
} catch (Throwable $failure) {
    fwrite(STDERR, $failure->getMessage() . PHP_EOL);
    exit(1);
}
