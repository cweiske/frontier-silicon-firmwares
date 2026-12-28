#!/usr/bin/env php
<?php
/**
 * Extract the radio name (web UI title) and device info (model name,
 * manufacturer, product code) from a downloaded FS2340 firmware file.
 *
 * The firmware is deflate-compressed with a non-standard bit order, so it is
 * first decompressed with extract-fs2340.php (see issue #98). The decompressed
 * chains are then searched with the "strings" and "grep" command line tools;
 * this script only parses the few matching lines.
 *
 * Usage:
 *   ./extract-fs2340-name.php FIRMWARE.isu.bin
 *
 * Needs on PATH: strings, grep
 * and extract-fs2340.php next to this file.
 */

if ($argc < 2) {
    fwrite(STDERR, "Usage: extract-fs2340-name.php FIRMWARE.isu.bin\n");
    exit(1);
}

$firmware = $argv[1];
if (!is_file($firmware)) {
    fwrite(STDERR, "File not found: $firmware\n");
    exit(1);
}

$extractor = __DIR__ . '/extract-fs2340.php';
if (!is_file($extractor)) {
    fwrite(STDERR, "extract-fs2340.php not found next to this script\n");
    exit(1);
}

requireTools(['strings', 'grep']);

$outDir = decompress($extractor, $firmware);
if ($outDir === null) {
    fwrite(STDERR, "Decompression failed for $firmware\n");
    exit(2);
}

//grep the decompressed chains for the interesting lines
$title  = pickTitle($outDir);
$fields = pickJsonFields(
    $outDir,
    ['modelName', 'manufacturer', 'productCode', 'isuProductName']
);

rrmdir($outDir);

echo "Firmware:     " . basename($firmware) . "\n";
echo "Title:        " . ($title ?? '?') . "\n";
echo "Model name:   " . ($fields['modelName'] ?? '?') . "\n";
echo "Manufacturer: " . ($fields['manufacturer'] ?? '?') . "\n";
echo "Product code: " . ($fields['productCode'] ?? '?') . "\n";

/**
 * Make sure the required command line tools are available.
 */
function requireTools(array $tools): void
{
    foreach ($tools as $tool) {
        $which = trim((string) shell_exec('command -v ' . escapeshellarg($tool) . ' 2>/dev/null'));
        if ($which === '') {
            fwrite(STDERR, "Required tool not found on PATH: $tool\n");
            exit(1);
        }
    }
}

/**
 * Decompress the firmware into a fresh temp directory with extract-fs2340.php.
 * Returns the directory, or null on failure.
 */
function decompress(string $extractor, string $firmware): ?string
{
    $outDir = sys_get_temp_dir() . '/fwname_' . getmypid() . '_' . mt_rand();
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($extractor)
        . ' ' . escapeshellarg($firmware)
        . ' ' . escapeshellarg($outDir)
        . ' >/dev/null 2>&1';
    exec($cmd, $out, $code);

    if ($code !== 0 || !is_dir($outDir)) {
        if (is_dir($outDir)) {
            rrmdir($outDir);
        }
        return null;
    }
    return $outDir;
}

/**
 * "strings" of every decompressed chain in $dir, filtered by a grep regex.
 * The firmware content stays in the files and the pipe; only the matching
 * lines come back to PHP.
 */
function grepStrings(string $dir, string $regex): string
{
    $cmd = 'strings -n 4 ' . escapeshellarg($dir) . '/* 2>/dev/null'
        . ' | grep --only-matching --extended-regexp ' . escapeshellarg($regex)
        . ' | sort --unique';
    return (string) shell_exec($cmd);
}

/**
 * Pick the device title from the web UI, ignoring the HTTP error page
 * titles ("404 Not Found" etc.).
 */
function pickTitle(string $dir): ?string
{
    $out = grepStrings($dir, '<title>[^<]+</title>');
    foreach (explode("\n", $out) as $line) {
        if (!preg_match('#<title>([^<]+)</title>#', $line, $m)) {
            continue;
        }
        //skip HTTP status titles like "404 Not Found"
        if (preg_match('/^\d{3} /', $m[1])) {
            continue;
        }
        return trim($m[1]);
    }
    return null;
}

/**
 * Pull the given keys out of the device-info JSON that is embedded as a
 * single string ("modelName":"...","manufacturer":"..." ...).
 */
function pickJsonFields(string $dir, array $keys): array
{
    $alternatives = implode('|', array_map('preg_quote', $keys));
    $out = grepStrings($dir, '"(' . $alternatives . ')":"[^"]*"');

    $fields = [];
    foreach (explode("\n", $out) as $line) {
        if (preg_match('/"([^"]+)":"([^"]*)"/', $line, $m)) {
            //keep the first value seen per key
            $fields[$m[1]] = $fields[$m[1]] ?? $m[2];
        }
    }
    return $fields;
}

/**
 * Recursively remove a directory.
 */
function rrmdir(string $dir): void
{
    foreach (glob($dir . '/*') ?: [] as $f) {
        is_dir($f) ? rrmdir($f) : unlink($f);
    }
    @rmdir($dir);
}
