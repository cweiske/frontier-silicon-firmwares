#!/usr/bin/env php
<?php
/**
 * Download all known firmware versions that are not stored locally yet.
 *
 * For every line in known-versions.txt the script:
 * - determines the target folder ("FS2340-0000") and file name
 *   ("<line>.isu.bin")
 * - skips the version if the firmware is already stored locally
 *   (.isu.bin or .sap.bin)
 * - skips it if it is listed in unavailable-versions.txt (previous 404)
 * - asks find-update.php for the download URL of that exact version
 * - downloads the file; a 404 is recorded in unavailable-versions.txt so
 *   that it is not tried again on the next run
 *
 * Usage:
 *   ./download-firmwares.php
 */

$baseDir      = __DIR__;
$knownFile    = $baseDir . '/known-versions.txt';
$unavailFile  = $baseDir . '/unavailable-versions.txt';
$findUpdate   = $baseDir . '/find-update.php';

$unavailable = loadList($unavailFile);

$stats = ['have' => 0, 'skip' => 0, 'ok' => 0, 'fail' => 0, 'unavailable' => 0];

foreach (file($knownFile, FILE_IGNORE_NEW_LINES) as $line) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }

    $folder = getFolder($line);
    if ($folder === null) {
        //not an FS* device line we can place into a folder
        $stats['skip']++;
        continue;
    }

    if (isset($unavailable[$line])) {
        $stats['unavailable']++;
        continue;
    }

    if (haveLocalFirmware($baseDir, $folder, $line)) {
        $stats['have']++;
        continue;
    }

    [$device, $version] = splitDeviceVersion($line);
    if ($device === null) {
        $stats['skip']++;
        continue;
    }

    $url = getDownloadUrl($findUpdate, $device, $version);
    if ($url === null) {
        //find-update.php cannot handle that module
        echo "SKIP  $line (no download URL)\n";
        $stats['skip']++;
        continue;
    }

    $targetDir  = $baseDir . '/' . $folder;
    $targetFile = $targetDir . '/' . $line . '.isu.bin';
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }

    echo "GET   $line ... ";
    $result = download($url, $targetFile);
    if ($result === 200) {
        echo "ok\n";
        $stats['ok']++;
    } elseif ($result === 404) {
        echo "404 (unavailable)\n";
        file_put_contents($unavailFile, $line . "\n", FILE_APPEND | LOCK_EX);
        $unavailable[$line] = true;
        $stats['unavailable']++;
    } else {
        echo "FAILED (HTTP $result)\n";
        $stats['fail']++;
    }
}

echo sprintf(
    "\nDone. %d downloaded, %d already present, %d unavailable, "
        . "%d skipped, %d failed.\n",
    $stats['ok'], $stats['have'], $stats['unavailable'],
    $stats['skip'], $stats['fail']
);

/**
 * Read a file into an associative array (value => true) for quick lookup.
 */
function loadList(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $list = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim($line);
        if ($line !== '') {
            $list[$line] = true;
        }
    }
    return $list;
}

/**
 * "ir-cui-FS2340-0000-0013_V4.5..." => "FS2340-0000"
 */
function getFolder(string $line): ?string
{
    if (preg_match('/(FS\d{4}-\d{4})/', $line, $m)) {
        return $m[1];
    }
    return null;
}

/**
 * Is the firmware for this known-versions line already stored locally?
 * Matches both .isu.bin and .sap.bin.
 */
function haveLocalFirmware(string $baseDir, string $folder, string $line): bool
{
    foreach (['isu', 'sap'] as $ext) {
        if (is_file($baseDir . '/' . $folder . '/' . $line . '.' . $ext . '.bin')) {
            return true;
        }
    }
    return false;
}

/**
 * Split a known-versions line into the radio id and the version, the same
 * way find-update.php expects them.
 *
 * "ir-cui-FS2340-0000-0013_V4.5.10.46f70b-1A30"
 *   => ["ir-cui-FS2340-0000-0013", "V4.5.10.46f70b-1A30"]
 *
 * Dot-separated lines (ir-mmi-FS2028-0000-0016.3.2.7...) are not supported
 * by find-update.php and return null.
 */
function splitDeviceVersion(string $line): array
{
    $pos = strpos($line, '_');
    if ($pos === false) {
        return [null, null];
    }
    return [substr($line, 0, $pos), substr($line, $pos + 1)];
}

/**
 * Call find-update.php and return the "Current version download URL".
 * Returns null when the script cannot handle the device.
 */
function getDownloadUrl(string $findUpdate, string $device, string $version): ?string
{
    //find-update.php prints the URL on the line after the label; grep -A1
    //grabs both, "tail -n1" keeps the URL line
    $cmd = escapeshellarg(PHP_BINARY) . ' '
        . escapeshellarg($findUpdate) . ' '
        . escapeshellarg($device) . ' '
        . escapeshellarg($version) . ' 2>/dev/null'
        . ' | grep --after-context=1 --fixed-strings'
        . ' ' . escapeshellarg('Current version download URL:')
        . ' | tail -n1';
    $url = trim((string) shell_exec($cmd));

    return $url !== '' ? $url : null;
}

/**
 * Download $url to $target using the wget command line tool.
 *
 * Returns 200 on success, 404 when the firmware is not available (a real
 * 404, or a 200 HTML landing page the server returns for missing files),
 * and 0 on any other error.
 *
 * The file is only kept when the download succeeded and the response was a
 * firmware binary (Content-Type: application/octet-stream).
 */
function download(string $url, string $target): int
{
    $tmp = $target . '.part';

    //--content-on-error=off: do not save the body of an error response
    //-S writes the server response headers to stderr, which we capture to
    //tell a real firmware (octet-stream) from a 200 HTML landing page
    $cmd = 'wget --quiet --server-response --content-on-error=off'
        . ' --timeout=300 --tries=2'
        . ' --output-document=' . escapeshellarg($tmp)
        . ' ' . escapeshellarg($url)
        . ' 2>&1';

    exec($cmd, $output, $exitCode);
    $headers = implode("\n", $output);

    if ($exitCode !== 0) {
        //8 = server issued an error response (e.g. 404)
        @unlink($tmp);
        return 404;
    }

    //success exit, but make sure we really got a firmware and not an HTML
    //landing page served with status 200
    if (stripos($headers, 'octet-stream') === false) {
        @unlink($tmp);
        return 404;
    }

    rename($tmp, $target);
    return 200;
}
