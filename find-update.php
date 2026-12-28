#!/usr/bin/env php
<?php
/**
 * Check if an update exists for a frontier smart radio
 *
 * Radio ID:
 * ./find-update.php FS2026-0500-0612
 * ./find-update.php FS2340-0000-0095
 * ./find-update.php ir-mmi-FS2026-0500-0612
 * ./find-update.php ir-cui-FS2340-0000-0095
 *
 * Radio ID + version:
 * ./find-update.php FS2026-0500-0612 2.12.21c.EX70178-1A27
 */
class DeviceInfo
{
    /* ir, dab, ns, ser */
    public string $radiotype;

    /* mmi, cui */
    public string $ui;

    /* "FS2340" */
    public string $module;

    /* "0500" */
    public string $subModule;

    /* "0312" */
    public string $model;

    /* seldom used. optional: "-RD93i", "_NUMAN_ONE" */
    public ?string $modelTag = null;

    public function __toString(): string
    {
        $modelString = implode(
            '-',
            [
                $this->radiotype, $this->ui,
                $this->module, $this->subModule, $this->model
            ]
        );
        if ($this->modelTag !== null) {
            $modelString .= $this->modelTag;
        }

        return $modelString;
    }
}

list($deviceInfo, $version) = handleCliArgs();
if ($version === null) {
    error('No known version for this radio in known-versions.txt');
}

echo sprintf(
    "Device: %s version %s\n\n",
    (string) $deviceInfo, $version
);

$downloadUrl = getVersionDownloadUrl($deviceInfo, $version);
echo "Current version download URL:\n"
    . $downloadUrl . "\n\n";

$updateInfoUrl = getUpdateInfoUrl($deviceInfo, $version);
echo "Update info URL:\n" . $updateInfoUrl . "\n\n";

$updateDownloadUrl = getUpdateDownloadUrl($updateInfoUrl);
if ($updateDownloadUrl !== null) {
    echo "Update available!\n";
    echo "Update download URL:\n" . $updateDownloadUrl . "\n";
    exit(0);
}

echo "No update available\n";
exit(0);

/**
 *
 */
function getUpdateDownloadUrl($updateInfoUrl)
{
    $context = stream_context_create(
        [
            'http' => [
                'ignore_errors' => true
            ]
        ]
    );
    $body = file_get_contents($updateInfoUrl, false, $context);
    $firstHeader = $http_response_header[0] ?? null;
    if ($firstHeader === null) {
        error('Download failed');
    }

    $parts = explode(' ', $firstHeader);
    $statusCode = $parts[1] ?? null;
    if ($statusCode == 404) {
        error('No update available');
    }
    if (intval($statusCode / 100) != 2) {
        error('Status code is not 200 but ' . $statusCode);
    }

    //we cannot check for MIME type; it's always text/plain
    $sx = simplexml_load_string(trim($body));
    if ($sx === false) {
        error(
            "Unexpected response: Cannot parse XML\n\n"
            . var_export($http_response_header, true)
            .  $body
        );
    }

    $url = $sx->software?->download ?? null;
    if ($url !== null) {
        return (string) $url;
    } else {
        return null;
    }
}

/**
 * @param $version   "V4.5.11.0d97db-1A21"
 */
function getUpdateInfoUrl(DeviceInfo $deviceInfo, $version)
{
    if ($deviceInfo->module == 'FS2026' && $deviceInfo->subModule == '0500') {
        return 'https://update.wifiradiofrontier.com/FindUpdate.aspx'
            . '?mac=0022616C4223'
            . '&customisation=' . (string) $deviceInfo
            . '&version=' . urlencode($version);

    } elseif ($deviceInfo->module == 'FS2340' && $deviceInfo->subModule == '0000') {
        return 'https://update.wifiradiofrontier.com/sr/FindUpdate.aspx'
            . '?mac=0022616C4223'
            . '&customisation=' . (string) $deviceInfo
            . '&version=' . urlencode($version);
    }

    error(
        'Download script cannot handle that device: '
            . $deviceInfo->module . '-' . $deviceInfo->subModule
    );
}

/**
 * @param $version   "V4.5.11.0d97db-1A21"
 */
function getVersionDownloadUrl(DeviceInfo $deviceInfo, $version)
{
    $versionNoV = ltrim($version, 'V');

    if ($deviceInfo->module == 'FS2026' && $deviceInfo->subModule == '0500') {
        return 'https://update.wifiradiofrontier.com/Update.aspx'
            . '?f='
            . '/updates'
            . '/' . $deviceInfo . '.' . $versionNoV . '.isu.bin';

    } elseif ($deviceInfo->module == 'FS2340' && $deviceInfo->subModule == '0000') {
        return 'https://update.wifiradiofrontier.com/sr/Update.aspx'
            . '?f='
            . '/srupdates'
            . '/' . (string) $deviceInfo
            . '/' . (string) $deviceInfo . '_' . $version . '.isu.bin';
    }

    error(
        'Download script cannot handle that device: '
            . $deviceInfo->module . '-' . $deviceInfo->subModule
    );
}

/**
 * @param string $customization "FS2340-0000-0321"
 *
 * @return ['ir', 'mmi']
 */
function findRadioTypeAndUi(string $customization): ?array
{
    $lines = file(__DIR__ . '/known-versions.txt', FILE_IGNORE_NEW_LINES);
    $last = null;
    foreach ($lines as $line) {
        if (strpos($line, $customization) !== false) {
            $last = $line;
            break;
        }
    }
    if ($last === null) {
        return null;
    }

    $parts = explode('-', $last, 3);
    return [$parts[0], $parts[1]];
}

/**
 * @return "V4.5.6.9526d3-2A1"
 */
function findVersion(DeviceInfo $deviceInfo)
{
    $needle = (string) $deviceInfo;

    $lines = array_reverse(file(__DIR__ . '/known-versions.txt', FILE_IGNORE_NEW_LINES));
    $last = null;
    foreach ($lines as $line) {
        if (strpos($line, $needle) !== false) {
            $last = $line;
            break;
        }
    }
    if ($last === null) {
        return null;
    }

    $parts = explode('_V', $last, 2);
    if (!isset($parts[1])) {
        error("Invalid known version:\n" . $last);
    }
    return 'V' . $parts[1];
}

function handleCliArgs()
{
    if (!isset($GLOBALS['argv'][1])
        || $GLOBALS['argv'][1] == '-h' || $GLOBALS['argv'][1] == '--help'
    ) {
        fwrite(
            STDOUT, <<<TXT
            Usage:

            Radio ID:
                ./find-update.php FS2026-0500-0612
                ./find-update.php FS2340-0000-0095
                ./find-update.php ir-mmi-FS2026-0500-0612
                ./find-update.php ir-cui-FS2340-0000-0095

            Radio ID + version:
                ./find-update.php FS2026-0500-0612 2.12.21c.EX70178-1A27

            TXT
        );
        exit(0);
    }

    $customization = $GLOBALS['argv'][1] ?? null;
    $version       = $GLOBALS['argv'][2] ?? null;

    if ($customization === null) {
        fwrite(STDERR, "customization parameter missing ('FS2026-0200-0048')\n");
        exit(1);
    }

    $custParts = explode('-', $customization, 5);
    if (count($custParts) === 3) {
        //find radio type + UI type in known versions
        $typeAndUi = findRadioTypeAndUi($customization);
        if ($typeAndUi === null) {
            fwrite(STDERR, "Cannot find known version to determine radio type + ui\n");
            exit(1);
        }
        array_unshift($custParts, $typeAndUi[1]);
        array_unshift($custParts, $typeAndUi[0]);
    }
    if (count($custParts) !== 5) {
        fwrite(STDERR, "Customization incomplete\n");
        exit(1);
    }

    $deviceInfo = new DeviceInfo();
    $deviceInfo->radiotype = $custParts[0];
    $deviceInfo->ui        = $custParts[1];
    $deviceInfo->module    = $custParts[2];
    $deviceInfo->subModule = $custParts[3];
    $deviceInfo->model     = $custParts[4];
    if (strlen($custParts[4]) > 4) {
        $deviceInfo->model    = substr($custParts[4], 0, 4);
        $deviceInfo->modelTag = substr($custParts[4], 4);
    }

    if (!str_starts_with($deviceInfo->module, 'FS')) {
        fwrite(STDERR, "Customization misses 'FS' part\n");
        exit(1);
    }

    if ($version === null) {
        $version = findVersion($deviceInfo);
    }

    return [$deviceInfo, $version];
}

function error($msg)
{
    fwrite(STDERR, $msg . "\n");
    exit(1);
}
