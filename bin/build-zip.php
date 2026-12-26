<?php

declare(strict_types=1);

/**
 * Builds the release file: dist/whmcs-bsv-gateway-<version>.zip.
 *
 * Usage: php bin/build-zip.php [--out=<dir>]
 *
 * The ZIP holds the modules and includes folders, ready to upload to a WHMCS folder. The documents go into the
 * folder of the gateway, so nothing lands in the WHMCS root.
 */

const DOCUMENTS = ['CHANGELOG.md', 'LICENSE', 'LICENSE-BTCPAY.txt', 'README.md'];
const FOLDERS = ['includes', 'modules'];
const HOME = 'modules/gateways/bitcoinsv/';

function fail(string $message): never
{
    fwrite(STDERR, 'Error: ' . $message . "\n");
    exit(1);
}

$root = dirname(__DIR__);
$out = $root . '/dist';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--out=')) {
        $out = rtrim(substr($arg, 6), '/\\');
    } else {
        fail('Unknown option ' . $arg);
    }
}

/** @var array<string, string> $files name in the ZIP => file */
$files = [];
foreach (DOCUMENTS as $name) {
    // scandir() keeps the check case-sensitive on every system.
    if (!in_array($name, scandir($root) ?: [], true)) {
        fail('Missing file (names are case-sensitive): ' . $name);
    }
    $files[HOME . $name] = $root . '/' . $name;
}
foreach (FOLDERS as $folder) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = $file->getPathname();
    }
}
ksort($files);

if (preg_match("/define\('BITCOINSV_GATEWAY_VERSION', '((0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*))'\)/", (string) file_get_contents($root . '/' . HOME . 'lib/load.php'), $m) !== 1) {
    fail('BITCOINSV_GATEWAY_VERSION in lib/load.php is not a semantic version.');
}
$version = $m[1];
if (preg_match('/^## (\S+)/m', (string) file_get_contents($root . '/CHANGELOG.md'), $m) !== 1 || $m[1] !== $version) {
    fail('The first entry of CHANGELOG.md must be version ' . $version . '.');
}
if (!is_array(json_decode((string) file_get_contents($root . '/' . HOME . 'whmcs.json'), true))) {
    fail('whmcs.json is not valid JSON.');
}

foreach ($files as $name => $path) {
    if (str_ends_with($name, '.png')) {
        continue;
    }
    $text = (string) file_get_contents($path);
    if (str_contains($text, "\r\n")) {
        fail($name . ' has Windows line endings. Check out the files with LF line endings.');
    }
    if (str_ends_with($name, '.php') && !str_starts_with($text, '<?php')) {
        fail($name . ' must start with <?php.');
    }
}

$logo = @getimagesize($root . '/' . HOME . 'logo.png');
if ($logo === false || $logo[2] !== IMAGETYPE_PNG) {
    fail('logo.png must be a PNG.');
}

if (!is_dir($out) && !mkdir($out, 0775, true) && !is_dir($out)) {
    fail('Cannot create ' . $out);
}
$zipPath = $out . '/whmcs-bsv-gateway-' . $version . '.zip';
if (is_file($zipPath)) {
    unlink($zipPath);
}

$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
    fail('Cannot write ' . $zipPath);
}
foreach ($files as $name => $path) {
    $zip->addFile($path, $name);
    $zip->setCompressionName($name, ZipArchive::CM_DEFLATE);
    $zip->setMtimeName($name, gmmktime(0, 0, 0, 1, 1, 2026));
    $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16);
}
if (!$zip->close()) {
    fail('Cannot finish ' . $zipPath);
}

echo $zipPath . "\n" . count($files) . " files\n" . hash_file('sha256', $zipPath) . "\n";
