<?php

declare(strict_types=1);

/**
 * Release ZIP: ready to upload to a WHMCS folder, one version everywhere, and no stray files.
 */

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/bsv-pack-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);

$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/build-zip.php') . ' --out=' . escapeshellarg($tmp . '/out');
exec($cmd . ' 2>&1', $lines, $code);
assertEquals(0, $code, 'bin/build-zip.php succeeds' . ($code === 0 ? '' : ': ' . implode(' ', $lines)));
$zipPath = $lines[0] ?? '';
assertEquals('whmcs-bsv-gateway-' . BITCOINSV_GATEWAY_VERSION . '.zip', basename($zipPath), 'The ZIP is named after the version');
assertEquals(hash_file('sha256', $zipPath), $lines[2] ?? '', 'The script prints the SHA-256');

$zip = new ZipArchive();
$zip->open($zipPath);
$names = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $names[] = $zip->getNameIndex($i);
}
$foreign = array_filter($names, static fn (string $n): bool => $n !== 'includes/hooks/bitcoinsv.php' && $n !== 'modules/gateways/bitcoinsv.php' && !str_starts_with($n, 'modules/gateways/bitcoinsv/'));
assertEquals([], array_values($foreign), 'Every file is the hook, the gateway file or inside the folder of the gateway');
assertTrue(!array_filter($names, static fn (string $n): bool => (bool) preg_match('#(^|/)\.|tests/|bin/|tools/|dist/|/$#', $n)), 'No hidden, test or build files');
foreach ([
    'includes/hooks/bitcoinsv.php', 'modules/gateways/bitcoinsv.php', 'modules/gateways/bitcoinsv/pay.php', 'modules/gateways/bitcoinsv/status.php',
    'modules/gateways/bitcoinsv/testsetup.php', 'modules/gateways/bitcoinsv/whmcs.json', 'modules/gateways/bitcoinsv/logo.png',
    'modules/gateways/bitcoinsv/assets/pay.js', 'modules/gateways/bitcoinsv/assets/pay.css', 'modules/gateways/bitcoinsv/assets/admin.js',
    'modules/gateways/bitcoinsv/lang/english.php', 'modules/gateways/bitcoinsv/README.md', 'modules/gateways/bitcoinsv/CHANGELOG.md',
    'modules/gateways/bitcoinsv/LICENSE', 'modules/gateways/bitcoinsv/LICENSE-BTCPAY.txt',
] as $file) {
    assertTrue(in_array($file, $names, true), "ZIP has {$file}");
}
preg_match('/^## (\d+\.\d+\.\d+)/m', (string) $zip->getFromName('modules/gateways/bitcoinsv/CHANGELOG.md'), $m);
assertEquals(BITCOINSV_GATEWAY_VERSION, $m[1] ?? '', 'CHANGELOG starts with this version');
$json = json_decode((string) $zip->getFromName('modules/gateways/bitcoinsv/whmcs.json'), true);
assertEquals(['1.0', 'whmcs-gateways', 'bitcoinsv', 'Apache-2.0', 'logo.png'], [$json['schema'], $json['type'], $json['name'], $json['license'], $json['logo']['filename']], 'whmcs.json');

$all = '';
foreach ($names as $n) {
    $text = (string) $zip->getFromName($n);
    $all .= $text;
    if (str_ends_with($n, '.php') && !in_array(basename($n), ['pay.php', 'status.php', 'testsetup.php'], true)) {
        assertTrue(str_contains($text, "if (!defined('WHMCS')) {"), "{$n} refuses a direct call");
    }
}
assertTrue(!preg_match("/define\(\s*'BITCOINSV_API_BASE_URL'/", $all), 'No test API address is defined in the release');
assertTrue(!preg_match('/127\.0\.0\.1|localhost:\d/', $all), 'No local addresses');

exec($cmd . ' 2>&1', $again);
assertEquals($lines[2] ?? '', $again[2] ?? 'x', 'The build is reproducible');

$zip->close();
unlink($zipPath);
@rmdir($tmp . '/out');
@rmdir($tmp);
