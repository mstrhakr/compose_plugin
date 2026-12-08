<?php

require_once(__DIR__ . '/ProjectNameSanitizer.php');
require_once(__DIR__ . '/ProjectIdentity.php');
require_once("/usr/local/emhttp/plugins/compose.manager/include/Defines.php");
require_once("/usr/local/emhttp/plugins/dynamix/include/Wrappers.php");

/**
 * Utility functions for Compose Manager
 *
 * This file contains shared utility functions used across the Compose Manager plugin.
 * Functions include logging, string sanitization, path handling, and stack operation locking.
 *
 * These functions are designed to be reusable and testable. They are used by both the
 * main plugin code and the AJAX action handlers.
 */

if (!function_exists('composeLogger')) {
    function composeLogger($message, $data = null, $type = 'user', $level = 'info', $category = '')
    {
        $message = (string) $message;
        if ($type == '' || $type == null) {
            $type = 'user';
        }
        switch ($level) {
            case 'debug':
                $logLevel = "$type.debug";
                $displayLevel = '[DEBUG]';
                break;
            case 'error':
            case 'err':
                $logLevel = "$type.err";
                $displayLevel = '[ERROR]';
                break;
            case 'warning':
            case 'warn':
                $logLevel = "$type.warning";
                $displayLevel = '[WARN]';
                break;
            case 'info':
            default:
                $logLevel = "$type.info";
                $displayLevel = '[INFO]';
        }
        $cfg = @parse_ini_file("/boot/config/plugins/compose.manager/compose.manager.cfg", true, INI_SCANNER_RAW);
        $debugMode = ((($cfg['DEBUG_TO_LOG'] ?? 'false') == 'true'));
        // Skip debug messages if debug logging is disabled in plugin settings
        if (!$debugMode && $level == 'debug') {
            return;
        }

        $category = trim((string) $category);
        if ($category !== '') {
            $category = preg_replace('/[^A-Za-z0-9_.-]+/', '-', $category) ?? '';
            $category = trim($category, '-');
        }
        if ($debugMode) {
            $messageParts = ["[$logLevel]"];
        } else {
            $messageParts = [$displayLevel];
        }
        if ($category !== '') {
            $messageParts[] = '[' . $category . ']';
        }
        $messageParts[] = $message;

        if ($data !== null && $data !== '' && $data !== 'null') {
            if (is_array($data) || is_object($data)) {
                $data = json_encode($data);
            }
            $messageParts[] = ' - Data: ' . (string) $data;
        }

        $formattedMessage = implode(' ', $messageParts);
        $logCmd = "logger -t 'compose.manager' -p '$logLevel' " . escapeshellarg($formattedMessage);
        exec($logCmd);
    }
}

function sanitizeLogText(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if (!function_exists('compose_get_autoupdate_parallel_limit')) {
    function compose_get_autoupdate_parallel_limit(array $config): int
    {
        $limit = filter_var(
            $config['defaults']['parallel_limit'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 16]]
        );

        return $limit === false ? 4 : $limit;
    }
}

if (!function_exists('compose_get_icon_cache_path')) {
    function compose_get_icon_cache_path(string $source): string
    {
        $source = trim($source);
        if ($source === '') {
            return rtrim(COMPOSE_ICON_CACHE_DIR, '/') . '/missing.png';
        }

        $hash = sha1($source);
        return rtrim(COMPOSE_ICON_CACHE_DIR, '/') . '/' . $hash . '.png';
    }
}

if (!function_exists('compose_bytes_are_png')) {
    function compose_bytes_are_png(string $bytes): bool
    {
        return substr($bytes, 0, 8) === "\x89PNG\r\n\x1a\n";
    }
}

if (!function_exists('compose_file_is_png')) {
    function compose_file_is_png(string $path): bool
    {
        if ($path === '' || !is_file($path)) {
            return false;
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return false;
        }
        $head = (string) fread($fh, 8);
        fclose($fh);
        return compose_bytes_are_png($head);
    }
}

if (!function_exists('compose_icon_cache_is_stale')) {
    /** Cached icons revalidate once per TTL window; local sources follow mtime. */
    function compose_icon_cache_is_stale(string $source, string $cachePath, int $ttlSeconds = 86400): bool
    {
        if (!is_file($cachePath)) {
            return true;
        }
        if (!compose_file_is_png($cachePath)) {
            return true;
        }

        $cachedAt = (int) @filemtime($cachePath);
        if ($cachedAt <= 0) {
            return true;
        }

        if (strpos($source, '/') === 0 && is_file($source)) {
            return (int) @filemtime($source) > $cachedAt;
        }

        return (time() - $cachedAt) > $ttlSeconds;
    }
}

if (!function_exists('compose_icon_ext_to_mime')) {
    function compose_icon_ext_to_mime(string $ext): string
    {
        return match (strtolower($ext)) {
            'png'        => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif'        => 'image/gif',
            'webp'       => 'image/webp',
            'ico'        => 'image/x-icon',
            'svg'        => 'image/svg+xml',
            default      => '',
        };
    }
}

if (!function_exists('compose_icon_browser_url')) {
    /**
     * Return the URL the browser should use: proxy for http(s), passthrough otherwise.
     * Data URIs are never proxied — the base64 payload would blow past URL length limits.
     */
    function compose_icon_browser_url(string $src): string
    {
        $src = trim($src);
        if ($src === '') {
            return '';
        }
        if (str_starts_with($src, '/plugins/compose.manager/IconCache.php?')) {
            return $src;
        }
        if (str_starts_with($src, '/plugins/compose.manager/images/question.png')) {
            return $src;
        }

        $isRemote = strncasecmp($src, 'http://', 7) === 0 || strncasecmp($src, 'https://', 8) === 0;
        $isCacheableLocal = str_starts_with($src, '/mnt/') || str_starts_with($src, '/boot/config/plugins/compose.manager/');

        if ($isRemote || $isCacheableLocal) {
            return '/plugins/compose.manager/IconCache.php?src=' . urlencode($src);
        }

        return $src;
    }
}

if (!function_exists('compose_icon_is_safe_host')) {    /** Block loopback, private, and link-local hosts (SSRF prevention). */
    function compose_icon_is_safe_host(string $host, ?callable $resolver = null): bool
    {
        $host = trim($host, '[]');
        $addresses = [];

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $addresses[] = $host;
        } else {
            $records = $resolver !== null
                ? $resolver($host)
                : dns_get_record($host, DNS_A | DNS_AAAA);

            foreach ($records ?: [] as $record) {
                if (isset($record['ip'])) {
                    $addresses[] = $record['ip'];
                }
                if (isset($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        if ($addresses === []) {
            return false;
        }

        foreach ($addresses as $address) {
            $packedAddress = @inet_pton($address);
            if (
                $packedAddress !== false
                && strlen($packedAddress) === 16
                && substr($packedAddress, 0, 12) === str_repeat("\0", 10) . "\xff\xff"
            ) {
                $mappedIpv4 = inet_ntop(substr($packedAddress, 12));
                if ($mappedIpv4 !== false) {
                    $address = $mappedIpv4;
                }
            }

            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('compose_icon_to_png_bytes')) {
    /**
     * Convert raw image bytes to PNG. Returns null when conversion is impossible.
     * SVG: tries the bundled resvg binary. Raster: uses GD when available.
     */
    function compose_icon_to_png_bytes(string $rawBytes, string $mimeHint): ?string
    {
        $isSvg = $mimeHint === 'image/svg+xml' || stripos(substr($rawBytes, 0, 512), '<svg') !== false;
        $isPng = substr($rawBytes, 0, 8) === "\x89PNG\r\n\x1a\n";

        if ($isSvg) {
            // Prefer bundled resvg (reads SVG from stdin, writes PNG to a temp file)
            $bin = defined('COMPOSE_RESVG_BIN') ? COMPOSE_RESVG_BIN : '';
            if ($bin !== '' && is_executable($bin)) {
                $tmpOut = tempnam(sys_get_temp_dir(), 'resvg_') . '.png';
                $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
                $proc = proc_open([$bin, '--resources-dir', sys_get_temp_dir(), '-', $tmpOut], $descriptors, $pipes);
                if (is_resource($proc)) {
                    fwrite($pipes[0], $rawBytes);
                    fclose($pipes[0]);
                    stream_get_contents($pipes[1]);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    $exit = proc_close($proc);
                    $out  = ($exit === 0 && file_exists($tmpOut)) ? file_get_contents($tmpOut) : null;
                    @unlink($tmpOut);
                    if ($out !== false && $out !== '' && $out !== null) {
                        return $out;
                    }
                }
            }

            // Fallback: rsvg-convert (common on Unraid and most Linux systems)
            $rsvg = trim((string) shell_exec('command -v rsvg-convert 2>/dev/null'));
            if ($rsvg !== '') {
                $tmpSvg = tempnam(sys_get_temp_dir(), 'cmpi_') . '.svg';
                $tmpPng = substr($tmpSvg, 0, -4) . '.png';
                if (@file_put_contents($tmpSvg, $rawBytes) !== false) {
                    exec(escapeshellarg($rsvg) . ' -w 64 -h 64 -o ' . escapeshellarg($tmpPng)
                        . ' ' . escapeshellarg($tmpSvg) . ' 2>/dev/null', $_out, $rc);
                    @unlink($tmpSvg);
                    if ($rc === 0 && is_file($tmpPng)) {
                        $out = file_get_contents($tmpPng);
                        @unlink($tmpPng);
                        if ($out !== false && $out !== '') {
                            return $out;
                        }
                    }
                    @unlink($tmpPng);
                }
            }

            return null;
        }

        if ($isPng) {
            return $rawBytes;
        }

        if (!function_exists('imagecreatefromstring')) {
            // GD absent — pass through only if bytes are already PNG
            return substr($rawBytes, 0, 8) === "\x89PNG\r\n\x1a\n" ? $rawBytes : null;
        }

        $gd = @imagecreatefromstring($rawBytes);
        if ($gd === false) {
            return null;
        }

        // Required to preserve alpha channel; without these GD composites onto white
        imagealphablending($gd, false);
        imagesavealpha($gd, true);

        ob_start();
        imagepng($gd, null, 6);
        $out = ob_get_clean();
        imagedestroy($gd);

        return ($out !== false && $out !== '') ? $out : null;
    }
}

if (!function_exists('compose_fetch_icon_to_cache')) {
    /**
     * Download / read an icon source and store as a PNG in the plugin cache dir.
     * Returns the cache file path on success, or '' on failure.
     */
    function compose_fetch_icon_to_cache(string $source, bool $forceRefresh = false): string
    {
        $source = trim($source);
        if ($source === '') {
            return '';
        }

        $cachePath = compose_get_icon_cache_path($source);

        if (!$forceRefresh && compose_file_is_png($cachePath)) {
            composeLogger('Icon cache hit', ['source' => $source, 'cache' => $cachePath], 'system', 'debug', 'icon-cache');
            return $cachePath;
        }

        $cacheDir = rtrim(COMPOSE_ICON_CACHE_DIR, '/');
        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0755, true)) {
            return '';
        }

        $rawBytes = null;
        $mimeHint = '';

        if (strncasecmp($source, 'data:', 5) === 0) {
            if (preg_match('#^data:(image/[a-z0-9.+\-]+)(?:;[^,]*)?;base64,([A-Za-z0-9+/=\s]+)$#i', $source, $m)) {
                $mimeHint = strtolower($m[1]);
                $decoded  = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
                if ($decoded === false) {
                    return '';
                }
                $rawBytes = $decoded;
            } elseif (preg_match('#^data:(image/[a-z0-9.+\-]+)(?:;[^,]*)?,(.+)$#is', $source, $m)) {
                $mimeHint = strtolower($m[1]);
                $rawBytes = rawurldecode($m[2]);
            } else {
                return '';
            }
        } elseif (strncasecmp($source, 'http://', 7) === 0 || strncasecmp($source, 'https://', 8) === 0) {
            $host = parse_url($source, PHP_URL_HOST);
            if (!$host || !compose_icon_is_safe_host((string) $host)) {
                return '';
            }
            if (!function_exists('curl_init')) {
                return '';
            }
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => $source,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_TIMEOUT        => 10,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_NOPROGRESS     => false,
                CURLOPT_PROGRESSFUNCTION => static function ($ch, $dlTotal, $dlNow) {
                    // Abort if response body exceeds 512 KB
                    return $dlNow > 524288 ? 1 : 0;
                },
                CURLOPT_USERAGENT      => 'ComposeManager/1.0',
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $body     = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $ct       = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            curl_close($ch);

            if ($body === false || $httpCode < 200 || $httpCode >= 300) {
                return '';
            }
            $rawBytes = $body;
            if ($ct !== '') {
                $mimeHint = strtolower(trim(explode(';', $ct)[0]));
            }
            if ($mimeHint === '') {
                $ext      = strtolower(pathinfo((string) parse_url($source, PHP_URL_PATH), PATHINFO_EXTENSION));
                $mimeHint = compose_icon_ext_to_mime($ext);
            }
        } elseif (strpos($source, '/') === 0) {
            if (strpos($source, '..') !== false) {
                return '';
            }
            if (
                strpos($source, '/mnt/') !== 0
                && strpos($source, '/boot/config/plugins/compose.manager/') !== 0
            ) {
                return '';
            }
            if (!is_file($source)) {
                return '';
            }
            $raw = file_get_contents($source);
            if ($raw === false) {
                return '';
            }
            $rawBytes = $raw;
            $mimeHint = compose_icon_ext_to_mime(strtolower(pathinfo($source, PATHINFO_EXTENSION)));
        } else {
            return '';
        }

        if ($rawBytes === null || $rawBytes === '') {
            return '';
        }

        $pngBytes = compose_icon_to_png_bytes($rawBytes, $mimeHint);
        if ($pngBytes === null) {
            composeLogger('Icon conversion returned null; not caching', ['source' => $source, 'mime' => $mimeHint], 'system', 'debug', 'icon-cache');
            return '';
        }

        // Docker Manager renders cache files as PNG by extension, so never
        // store non-PNG bytes even if conversion silently passed them through.
        if (!compose_bytes_are_png($pngBytes)) {
            composeLogger('Icon conversion did not produce PNG; not caching', ['source' => $source, 'mime' => $mimeHint], 'system', 'warning', 'icon-cache');
            return '';
        }

        $written = false;
        $tmpPath = @tempnam($cacheDir, 'icon_');
        if ($tmpPath !== false) {
            // Publish atomically so a failed refresh never truncates a good icon.
            // chmod is best-effort on some filesystems; the rename is the real
            // success gate for the published cache entry.
            if (file_put_contents($tmpPath, $pngBytes) !== false) {
                @chmod($tmpPath, 0644);
                if (@rename($tmpPath, $cachePath)) {
                    $written = true;
                } else {
                    @unlink($tmpPath);
                }
            } else {
                @unlink($tmpPath);
            }
        }
        if (!$written) {
            return '';
        }

        composeLogger('Icon cached', ['source' => $source, 'cache' => $cachePath, 'bytes' => strlen($pngBytes)], 'system', 'debug', 'icon-cache');
        compose_sync_docker_manager_icons_for_source($source, $cachePath);

        return $cachePath;
    }
}

if (!function_exists('compose_seed_docker_manager_icon')) {
    /**
     * Mirror a cached PNG into both Docker Manager icon cache locations.
     *
     * Docker Manager downloads icon label URLs verbatim, so an SVG (or any
     * non-PNG) source leaves a corrupt `<container>-icon.png` behind that the
     * browser cannot render. Existing files are therefore replaced whenever
     * they are not byte-identical PNG copies of our converted cache entry.
     */
    function compose_seed_docker_manager_icon(string $cachedPngPath, string $containerName): void
    {
        if ($cachedPngPath === '' || !compose_file_is_png($cachedPngPath)) {
            return;
        }
        if (!preg_match('#^[a-zA-Z0-9][a-zA-Z0-9._-]*$#', $containerName)) {
            return;
        }

        $iconName = $containerName . '-icon.png';
        $ramPath  = COMPOSE_DM_ICON_RAM_DIR . '/' . $iconName;
        $targets  = [$ramPath, COMPOSE_DM_ICON_PERSIST_DIR . '/' . $iconName];

        $sourceHash = @md5_file($cachedPngPath);
        $seeded = false;

        foreach ($targets as $dest) {
            if (is_file($dest) && compose_file_is_png($dest) && @md5_file($dest) === $sourceHash) {
                continue;
            }

            $dir = dirname($dest);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                continue;
            }

            $tmp = @tempnam($dir, 'dmicon_');
            if ($tmp === false) {
                continue;
            }
            if (@copy($cachedPngPath, $tmp)) {
                @chmod($tmp, 0644);
                if (@rename($tmp, $dest)) {
                    $seeded = true;
                    composeLogger('Seeded Docker Manager icon cache', ['container' => $containerName, 'dest' => $dest], 'system', 'debug', 'icon-cache');
                } else {
                    @unlink($tmp);
                }
            } else {
                @unlink($tmp);
            }
        }

        if ($seeded || is_file($ramPath)) {
            compose_point_docker_manager_metadata_at_icon($containerName);
        }
    }
}

if (!function_exists('compose_point_docker_manager_metadata_at_icon')) {
    /**
     * Repair Docker Manager's docker.json entry for a container.
     *
     * Docker Manager only re-resolves an icon when the recorded path is
     * missing, so a stored question.png fallback sticks permanently. Pointing
     * the entry at the seeded file makes the Docker page use our cached PNG
     * instead of re-fetching the label URL.
     */
    function compose_point_docker_manager_metadata_at_icon(string $containerName): void
    {
        $metadataFile = COMPOSE_DM_WEBUI_INFO_FILE;
        if (!is_file($metadataFile)) {
            return;
        }

        $webPath = '/state/plugins/dynamix.docker.manager/images/' . $containerName . '-icon.png';

        $fh = @fopen($metadataFile, 'r+');
        if ($fh === false) {
            return;
        }
        if (!flock($fh, LOCK_EX)) {
            fclose($fh);
            return;
        }

        $raw = stream_get_contents($fh);
        $info = is_string($raw) ? json_decode($raw, true) : null;

        if (
            is_array($info)
            && isset($info[$containerName])
            && is_array($info[$containerName])
            && ($info[$containerName]['icon'] ?? '') !== $webPath
        ) {
            $info[$containerName]['icon'] = $webPath;
            $encoded = json_encode($info);
            if ($encoded !== false) {
                rewind($fh);
                ftruncate($fh, 0);
                fwrite($fh, $encoded);
                fflush($fh);
                composeLogger('Repaired Docker Manager icon metadata', ['container' => $containerName, 'icon' => $webPath], 'system', 'debug', 'icon-cache');
            }
        }

        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

if (!function_exists('compose_sync_docker_manager_icons_for_source')) {
    /**
     * Seed every container whose icon label matches a freshly cached source.
     *
     * Keeps the Docker Manager cache aligned with ours even when the icon was
     * cached from a page that did not know the owning container names.
     */
    function compose_sync_docker_manager_icons_for_source(string $source, string $cachedPngPath): void
    {
        static $syncedSources = [];
        static $dockerLabelRows = null;

        $source = trim($source);
        if ($source === '' || isset($syncedSources[$source]) || !compose_file_is_png($cachedPngPath)) {
            return;
        }
        if (!is_dir(COMPOSE_DM_ICON_RAM_DIR)) {
            return; // Docker Manager not present (CI/test environments)
        }
        $syncedSources[$source] = true;

        if ($dockerLabelRows === null) {
            $format = '{{.Names}}\t{{index .Config.Labels "' . COMPOSE_DOCKER_LABEL_ICON . '"}}';
            $output = shell_exec('docker ps -a --no-trunc --format ' . escapeshellarg($format) . ' 2>/dev/null');
            $dockerLabelRows = is_string($output) ? preg_split('/\R/', trim($output)) : [];
        }

        foreach ($dockerLabelRows as $line) {
            if (strpos($line, "\t") === false) {
                continue;
            }
            [$name, $label] = explode("\t", $line, 2);
            if (trim($label) === $source) {
                compose_seed_docker_manager_icon($cachedPngPath, trim($name));
            }
        }
    }
}

if (!function_exists('composeSendNotification')) {
    function composeSendNotification(string $subject, string $message, string $icon = ''): void
    {
        $notifyScript = '/usr/local/emhttp/webGui/scripts/notify';
        if (!is_executable($notifyScript)) {
            return;
        }

        $command = escapeshellarg($notifyScript)
            . ' -e ' . escapeshellarg('Compose Manager')
            . ' -s ' . escapeshellarg($subject)
            . ' -d ' . escapeshellarg($message);

        if ($icon !== '') {
            $command .= ' -i ' . escapeshellarg($icon);
        }

        exec($command);
    }
}

if (!function_exists('getElement')) {
    /**
     * Convert an element name to a safe HTML ID.
     * Replaces dots with dashes and removes spaces.
     */
    function getElement($element)
    {
        $return = str_replace('.', '-', $element);
        $return = str_replace(' ', '', $return);
        return $return;
    }
}

function getComposeStackOrderKey(string $composeRoot): string
{
    $normalized = realpath($composeRoot);
    if ($normalized === false || $normalized === null) {
        $normalized = rtrim($composeRoot, '/');
    }
    return (string) $normalized;
}

function getComposeStackOrderMap(): array
{
    if (!is_file(COMPOSE_STACK_ORDER_FILE)) {
        return [];
    }

    $json = @file_get_contents(COMPOSE_STACK_ORDER_FILE);
    if ($json === false || $json === '') {
        return [];
    }

    $decoded = json_decode($json, true);
    return is_array($decoded) ? $decoded : [];
}

function getComposeStackOrder(string $composeRoot): array
{
    $map = getComposeStackOrderMap();
    $key = getComposeStackOrderKey($composeRoot);
    $order = $map[$key] ?? [];
    return is_array($order) ? array_values(array_filter($order, 'is_string')) : [];
}

function saveComposeStackOrder(string $composeRoot, array $projects): bool
{
    $map = getComposeStackOrderMap();
    $map[getComposeStackOrderKey($composeRoot)] = array_values($projects);

    $dir = dirname(COMPOSE_STACK_ORDER_FILE);
    if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
        return false;
    }

    $json = json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    return @file_put_contents(COMPOSE_STACK_ORDER_FILE, $json . "\n", LOCK_EX) !== false;
}

/**
 * Find the first compose file in a directory using Docker Compose spec priority.
 *
 * @param string $dir The directory to check
 * @return string|false Full path to compose file, or false if none found
 */
function findComposeFile($dir)
{
    foreach (COMPOSE_FILE_NAMES as $name) {
        if (is_file("$dir/$name")) {
            return "$dir/$name";
        }
    }
    return false;
}

/**
 * Check whether a stack directory has a compose file (any of the supported names).
 *
 * @param string $dir The directory to check
 * @return bool
 */
function hasComposeFile($dir)
{
    return findComposeFile($dir) !== false;
}

/**
 * Delete a stack folder under compose root using guarded recursive deletion.
 *
 * @param string $composeRoot Base compose root directory
 * @param string $stackName Stack directory name
 * @param string $errorMessage Populated when deletion fails
 * @param array<string,mixed> $meta Populated with debug metadata
 * @return bool True when deleted (or already absent), false on guard/failure
 */
function composeDeleteStackFolder(string $composeRoot, string $stackName, string &$errorMessage = '', array &$meta = []): bool
{
    $errorMessage = '';
    $meta = [
        'composeRoot' => $composeRoot,
        'stackName' => $stackName,
        'removedCount' => 0,
        'removedPreview' => [],
    ];

    $appendRemovedPath = static function (string $path) use (&$meta): void {
        $meta['removedCount']++;
        $preview = $meta['removedPreview'];
        if (count($preview) < 40) {
            $preview[] = $path;
            $meta['removedPreview'] = $preview;
        }
    };

    $safeStackName = basename(trim($stackName));
    $meta['safeStackName'] = $safeStackName;
    if ($safeStackName === '' || $safeStackName === '.' || $safeStackName === '..') {
        $errorMessage = 'Invalid stack name.';
        return false;
    }

    $composeRootReal = realpath($composeRoot);
    $meta['composeRootReal'] = $composeRootReal;
    if ($composeRootReal === false) {
        $errorMessage = 'Compose root is not available.';
        return false;
    }

    $targetPath = rtrim($composeRootReal, '/') . '/' . $safeStackName;
    $meta['targetPath'] = $targetPath;
    if (!file_exists($targetPath)) {
        return true;
    }

    if (is_link($targetPath)) {
        if (!@unlink($targetPath) && file_exists($targetPath)) {
            $errorMessage = 'Failed to remove stack symlink.';
            return false;
        }
        $appendRemovedPath($targetPath . ' [symlink]');
        return true;
    }

    $targetReal = realpath($targetPath);
    $meta['targetReal'] = $targetReal;
    if ($targetReal === false || !Path::isAllowedPath($targetReal, [$composeRootReal]) || $targetReal === $composeRootReal) {
        $errorMessage = 'Invalid stack path resolved for deletion.';
        return false;
    }

    if (!is_dir($targetPath)) {
        if (!@unlink($targetPath) && file_exists($targetPath)) {
            $errorMessage = 'Failed to remove stack file.';
            return false;
        }
        $appendRemovedPath($targetPath . ' [file]');
        return true;
    }

    $removeTree = static function (string $path) use (&$removeTree, &$errorMessage, &$meta, $appendRemovedPath): bool {
        $entries = @scandir($path);
        if (!is_array($entries)) {
            $errorMessage = 'Failed to enumerate stack folder for deletion.';
            $meta['failedPath'] = $path;
            return false;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $itemPath = rtrim($path, '/') . '/' . $entry;
            if (is_link($itemPath)) {
                if (!@unlink($itemPath) && file_exists($itemPath)) {
                    $errorMessage = 'Failed to remove stack symlink contents.';
                    $meta['failedPath'] = $itemPath;
                    return false;
                }
                $appendRemovedPath($itemPath . ' [symlink]');
                continue;
            }

            if (is_dir($itemPath)) {
                if (!$removeTree($itemPath)) {
                    return false;
                }
                if (!@rmdir($itemPath)) {
                    $errorMessage = 'Failed to remove stack directory contents.';
                    $meta['failedPath'] = $itemPath;
                    return false;
                }
                $appendRemovedPath($itemPath . ' [dir]');
                continue;
            }

            if (!@unlink($itemPath)) {
                $errorMessage = 'Failed to remove stack file contents.';
                $meta['failedPath'] = $itemPath;
                return false;
            }
            $appendRemovedPath($itemPath . ' [file]');
        }

        return true;
    };

    if (!$removeTree($targetPath)) {
        return false;
    }

    if (!@rmdir($targetPath)) {
        $errorMessage = 'Failed to remove stack folder.';
        return false;
    }
    $appendRemovedPath($targetPath . ' [dir]');

    return true;
}

/**
 * Resolve the config file path used by auto-update.
 *
 * Prefers a persistent path under /boot/config when available and writable,
 * with environment override support for tests.
 *
 * @return string
 */
function getAutoUpdateConfigFilePath(): string
{
    global $plugin_root;

    $override = getenv('COMPOSE_MANAGER_AUTOUPDATE_FILE');
    if ($override !== false && $override !== '') {
        return $override;
    }

    $persistentPath = '/boot/config/plugins/compose.manager/autoupdate.json';
    $persistentDir  = dirname($persistentPath);

    // Prefer a persistent, writable location under /boot/config when possible.
    if ((is_dir('/boot/config') || is_dir($persistentDir) || @mkdir($persistentDir, 0755, true)) && is_dir($persistentDir)) {
        if (is_writable($persistentDir)) {
            // If the file already exists but is not writable, fall back to plugin_root.
            if (!file_exists($persistentPath) || is_writable($persistentPath)) {
                return $persistentPath;
            }
        }
    }

    return rtrim($plugin_root ?? '', '/') . '/autoupdate.json';
}

/**
 * Validate that a path is allowed for auto-update operations.
 * Must be under compose_root, /mnt/, or /boot/config/.
 *
 * @param string $path The path to validate
 * @return bool
 */
function isAllowedAutoUpdatePath($path): bool
{
    global $compose_root;

    $realPath = realpath($path);
    if ($realPath === false) {
        return false;
    }

    return Path::isAllowedPath($realPath, [$compose_root, '/mnt', '/boot/config']);
}

/**
 * Pure string checks for path validation.
 */
class Path
{
    private static function normalizePath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }

        $realPath = realpath($path);
        if ($realPath !== false) {
            $path = $realPath;
        }

        if ($path !== DIRECTORY_SEPARATOR) {
            $path = rtrim($path, '/\\');
        }

        return $path === '' ? DIRECTORY_SEPARATOR : $path;
    }

    public static function refersToSamePath(string $left, string $right): bool
    {
        $normalizedLeft = self::normalizePath($left);
        $normalizedRight = self::normalizePath($right);

        return $normalizedLeft !== '' && $normalizedLeft === $normalizedRight;
    }

    public static function isAllowedPath(string $path, array $allowedRoots): bool
    {
        $normalizedPath = self::normalizePath($path);
        if ($normalizedPath === '') {
            return false;
        }

        foreach ($allowedRoots as $allowedRoot) {
            if (!is_string($allowedRoot)) {
                continue;
            }

            $normalizedRoot = self::normalizePath($allowedRoot);
            if ($normalizedRoot === '') {
                continue;
            }

            if ($normalizedPath === $normalizedRoot || str_starts_with($normalizedPath, $normalizedRoot . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    public static function hasNewline(string $path): bool
    {
        return strpos($path, "\n") !== false;
    }

    public static function hasSeparator(string $path): bool
    {
        return strpos($path, '/') !== false || strpos($path, DIRECTORY_SEPARATOR) !== false;
    }

    public static function hasWindowsStylePath(string $path): bool
    {
        return DIRECTORY_SEPARATOR === '/' && strpos($path, '\\') !== false;
    }

    public static function hasTraversal(string $path): bool
    {
        return strpos($path, '/..') !== false || strpos($path, '../') !== false;
    }

    public static function isAbsolutePath(string $path): bool
    {
        return preg_match('#^([A-Za-z]:|/|\\\\)#', $path) === 1;
    }
}

/**
 * Generic shared string helper utilities.
 */
class Strings
{
    public static function stripQuotes(string $value): string
    {
        if ((str_starts_with($value, '"') && str_ends_with($value, '"')) ||
            (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
            return substr($value, 1, -1);
        }

        return $value;
    }
}

/**
 * Validate a WebUI URL, allowing [IP] and [PORT]/[PORT:xxxx] placeholders.
 */
function isValidWebuiUrl(string $url): bool
{
    if ($url === '') {
        return false;
    }
    // Replace placeholders with dummy values so the URL can be validated structurally
    $normalized = preg_replace(
        ['/\[IP\]/i', '/\[PORT:\d+\]/i', '/\[PORT\]/i'],
        ['localhost', '8080', '8080'],
        $url
    );
    if ($normalized === null) {
        return false;
    }
    return (bool) filter_var($normalized, FILTER_VALIDATE_URL)
        && (strpos($normalized, 'http://') === 0 || strpos($normalized, 'https://') === 0);
}

/**
 * Ports that are reliably not associated with HTTP-based WebUI endpoints.
 *
 * This blocklist is used as a conservative exclusion step during WebUI detection to
 * avoid treating well-known infrastructure and database ports as browser-accessible
 * interfaces. A blocklist is preferred here because many applications expose WebUIs on
 * arbitrary high ports, so an allowlist of "known good" ports would create too many
 * false negatives.
 *
 * Extend this list only for ports that are consistently reserved for non-WebUI
 * protocols across common deployments. If a port is sometimes used by application
 * dashboards or other HTTP services, leave it out so detection can continue to inspect
 * it normally.
 */
const NON_WEBUI_PORTS = [
    22,    // SSH
    25,    // SMTP
    53,    // DNS
    67,    // DHCP
    68,    // DHCP
    69,    // TFTP
    123,   // NTP
    143,   // IMAP
    161,   // SNMP
    389,   // LDAP
    465,   // SMTPS
    514,   // Syslog
    587,   // SMTP submission
    636,   // LDAPS
    993,   // IMAPS
    995,   // POP3S
    1194,  // OpenVPN
    1883,  // MQTT
    3306,  // MySQL
    5432,  // PostgreSQL
    5672,  // AMQP/RabbitMQ
    6379,  // Redis
    6881,  // BitTorrent
    11211, // Memcached
    27017, // MongoDB
    51820, // WireGuard
];

/** Ports that imply HTTPS rather than HTTP. */
const HTTPS_PORTS = [443, 8443];

/**
 * Detect a likely WebUI URL from a stack's compose file and override labels.
 *
 * Uses a blocklist approach: any TCP port NOT in NON_WEBUI_PORTS is a candidate.
 * First candidate wins; use the first service's first eligible port.
 *
 * @param string $composeRoot Compose projects root directory
 * @param string $project     Stack folder name
 * @return array{url: string, source: string}|null Detected URL template + source description, or null
 */
function detectWebuiUrl(string $composeRoot, string $project): ?array
{
    if (!function_exists('yaml_parse')) {
        return null;
    }

    try {
        $stackInfo = \StackInfo::fromProject($composeRoot, $project);
    } catch (\Throwable $e) {
        return null;
    }

    // 1. Check override labels for explicit net.unraid.docker.webui
    $overridePath = $stackInfo->getOverridePath();
    if ($overridePath && is_file($overridePath)) {
        $overrideContent = @file_get_contents($overridePath);
        if ($overrideContent !== false) {
            $override = @yaml_parse($overrideContent);
            if (is_array($override) && !empty($override['services'])) {
                foreach ($override['services'] as $svcName => $svc) {
                    $webui = $svc['labels']['net.unraid.docker.webui'] ?? null;
                    if (is_string($webui) && $webui !== '' && isValidWebuiUrl($webui)) {
                        return ['url' => $webui, 'source' => "label on service '$svcName'"];
                    }
                }
            }
        }
    }

    // 2. Parse main compose file for port mappings
    $composePath = $stackInfo->composeFilePath;
    if (!$composePath || !is_file($composePath)) {
        return null;
    }
    $content = @file_get_contents($composePath);
    if ($content === false) {
        return null;
    }
    $parsed = @yaml_parse($content);
    if (!is_array($parsed) || empty($parsed['services'])) {
        return null;
    }

    // Collect all services with eligible port mappings (not in blocklist)
    $candidates = [];
    foreach ($parsed['services'] as $svcName => $svc) {
        if (empty($svc['ports']) || !is_array($svc['ports'])) {
            continue;
        }
        foreach ($svc['ports'] as $portEntry) {
            $proto = 'tcp';
            if (is_string($portEntry)) {
                if (preg_match('/\/udp$/i', $portEntry)) {
                    continue; // skip UDP-only ports
                }
                $clean = preg_replace('/\/\w+$/', '', $portEntry);
                $parts = explode(':', $clean);
                $containerPort = (int) end($parts);
            } elseif (is_array($portEntry) && isset($portEntry['target'])) {
                $proto = $portEntry['protocol'] ?? 'tcp';
                if ($proto !== 'tcp') {
                    continue;
                }
                $containerPort = (int) $portEntry['target'];
            } else {
                continue;
            }
            if ($containerPort > 0 && !in_array($containerPort, NON_WEBUI_PORTS, true)) {
                $candidates[] = ['service' => $svcName, 'port' => $containerPort];
            }
        }
    }

    if (empty($candidates)) {
        return null;
    }

    // 3. First eligible candidate wins
    $c = $candidates[0];
    $scheme = in_array($c['port'], HTTPS_PORTS, true) ? 'https' : 'http';
    return [
        'url' => "{$scheme}://[IP]:[PORT:{$c['port']}]/",
        'source' => "port {$c['port']} on service '{$c['service']}'"
    ];
}

function pruneOverrideContentServices(string $overrideContent, array $validServices): array
{
    $validMap = [];
    foreach ($validServices as $service) {
        if (is_string($service) && $service !== '') {
            $validMap[$service] = true;
        }
    }

    if (empty($validMap) || $overrideContent === '') {
        return ['content' => $overrideContent, 'removed' => [], 'changed' => false];
    }

    $lineEnding = (strpos($overrideContent, "\r\n") !== false) ? "\r\n" : "\n";
    $normalized = str_replace(["\r\n", "\r"], "\n", $overrideContent);
    $hadTrailingNewline = substr($normalized, -1) === "\n";
    $lines = explode("\n", $normalized);

    $servicesStart = null;
    $servicesEnd = count($lines);

    for ($i = 0; $i < count($lines); $i++) {
        $line = $lines[$i];
        if ($servicesStart === null) {
            if (preg_match('/^services\s*:/', $line)) {
                $servicesStart = $i;
            }
            continue;
        }

        // Detect the end of the services section by finding the next top-level YAML key:
        // - a non-indented, non-comment line that looks like "key:" (optionally followed by a comment)
        // - excluding the "services:" key itself
        if (preg_match('/^[^\s#][^:]*:\s*(?:#.*)?$/', $line) && !preg_match('/^services\s*:/', $line)) {
            $servicesEnd = $i;
            break;
        }
    }

    if ($servicesStart === null || $servicesStart + 1 >= $servicesEnd) {
        return ['content' => $overrideContent, 'removed' => [], 'changed' => false];
    }

    $serviceRanges = [];
    $currentServiceName = null;
    $currentServiceStart = null;

    for ($i = $servicesStart + 1; $i < $servicesEnd; $i++) {
        $line = $lines[$i];
        // Match a single service definition line under `services:` with:
        // - exactly two spaces of indentation
        // - an optional quote character (single or double) around the service name (captured in group 1)
        // - a service name that cannot start with or contain quotes, colon, hash, or whitespace
        // - a trailing colon after the service name, optional whitespace, and an optional inline `# comment`
        if (preg_match('/^ {2}(["\']?)([^"\':#\s][^"\':#]*)\1\s*:\s*(?:#.*)?$/', $line, $matches)) {
            if ($currentServiceName !== null) {
                $serviceRanges[] = [
                    'name' => $currentServiceName,
                    'start' => $currentServiceStart,
                    'end' => $i - 1
                ];
            }
            $currentServiceName = trim($matches[2]);
            $currentServiceStart = $i;
        }
    }

    if ($currentServiceName !== null) {
        $serviceRanges[] = [
            'name' => $currentServiceName,
            'start' => $currentServiceStart,
            'end' => $servicesEnd - 1
        ];
    }

    if (empty($serviceRanges)) {
        return ['content' => $overrideContent, 'removed' => [], 'changed' => false];
    }

    $removedRanges = [];
    $removedServices = [];
    foreach ($serviceRanges as $range) {
        if (!isset($validMap[$range['name']])) {
            $removedRanges[] = $range;
            $removedServices[] = $range['name'];
        }
    }

    if (empty($removedRanges)) {
        return ['content' => $overrideContent, 'removed' => [], 'changed' => false];
    }

    // Safety check: if ALL services in the override would be removed, don't prune.
    // This likely indicates a rename scenario rather than genuine orphans.
    // Wiping to "services: {}" would destroy user data (icons, webui labels, etc).
    // Exception: if every orphaned service block is clearly auto-managed by this
    // plugin, it is safe to remove all of them.
    if (count($removedRanges) === count($serviceRanges)) {
        $allAutoManaged = false;
        $singleServiceOrphan = count($removedRanges) === 1;

        if (function_exists('yaml_parse')) {
            $parsedOverride = @yaml_parse($overrideContent);
            if (is_array($parsedOverride) && isset($parsedOverride['services']) && is_array($parsedOverride['services'])) {
                $allowedLabelKeys = [
                    'net.unraid.docker.managed' => true,
                    'net.unraid.docker.icon' => true,
                    'net.unraid.docker.webui' => true,
                    'net.unraid.docker.shell' => true,
                ];

                $allAutoManaged = true;
                foreach ($removedRanges as $range) {
                    $serviceDef = $parsedOverride['services'][$range['name']] ?? null;
                    if (!is_array($serviceDef)) {
                        $allAutoManaged = false;
                        break;
                    }

                    $serviceKeys = array_keys($serviceDef);
                    if ($serviceKeys !== ['labels']) {
                        $allAutoManaged = false;
                        break;
                    }

                    $labels = $serviceDef['labels'] ?? null;
                    if (!is_array($labels) || empty($labels)) {
                        $allAutoManaged = false;
                        break;
                    }

                    $hasManagedLabel = array_key_exists('net.unraid.docker.managed', $labels);
                    if (!$hasManagedLabel && !$singleServiceOrphan) {
                        $allAutoManaged = false;
                        break;
                    }

                    foreach (array_keys($labels) as $labelKey) {
                        if (!isset($allowedLabelKeys[(string) $labelKey])) {
                            $allAutoManaged = false;
                            break 2;
                        }
                    }
                }
            }
        }

        if (!$allAutoManaged) {
            $allAutoManaged = true;
            foreach ($removedRanges as $range) {
                $serviceBlockLines = array_slice($lines, $range['start'], $range['end'] - $range['start'] + 1);
                $serviceBlock = implode("\n", $serviceBlockLines);

                if (strpos($serviceBlock, 'net.unraid.docker.managed') !== false) {
                    continue;
                }

                if (!$singleServiceOrphan) {
                    $allAutoManaged = false;
                    break;
                }

                $hasOnlyAllowedLabels = false;
                $sawLabelsSection = false;
                foreach ($serviceBlockLines as $offset => $blockLine) {
                    if ($offset === 0) {
                        continue;
                    }

                    if (trim($blockLine) === '' || preg_match('/^\s*#/', $blockLine)) {
                        continue;
                    }

                    if (preg_match('/^\s{4}labels\s*:\s*(?:#.*)?$/', $blockLine)) {
                        $sawLabelsSection = true;
                        $hasOnlyAllowedLabels = true;
                        continue;
                    }

                    if (preg_match('/^\s{6}(net\.unraid\.docker\.(?:icon|webui|shell))\s*:\s*/', $blockLine)) {
                        if (!$sawLabelsSection) {
                            $hasOnlyAllowedLabels = false;
                            break;
                        }
                        $hasOnlyAllowedLabels = true;
                        continue;
                    }

                    $hasOnlyAllowedLabels = false;
                    break;
                }

                if (!$hasOnlyAllowedLabels) {
                    $allAutoManaged = false;
                    break;
                }
            }
        }

        if (!$allAutoManaged) {
            return ['content' => $overrideContent, 'removed' => [], 'changed' => false];
        }
    }

    // Only prune specific orphaned services while preserving others
    $removeByLine = [];
    foreach ($removedRanges as $range) {
        for ($lineIndex = $range['start']; $lineIndex <= $range['end']; $lineIndex++) {
            $removeByLine[$lineIndex] = true;
        }
    }

    $newLines = [];
    foreach ($lines as $lineIndex => $line) {
        if (count($removedRanges) === count($serviceRanges) && $lineIndex === $servicesStart) {
            $newLines[] = 'services: {}';
            continue;
        }
        if (!isset($removeByLine[$lineIndex])) {
            $newLines[] = $line;
        }
    }

    $newContent = implode("\n", $newLines);
    if ($hadTrailingNewline && substr($newContent, -1) !== "\n") {
        $newContent .= "\n";
    }

    if ($lineEnding === "\r\n") {
        $newContent = str_replace("\n", "\r\n", $newContent);
    }

    return ['content' => $newContent, 'removed' => $removedServices, 'changed' => true];
}

/**
 * Set or remove `container_name` on services in override content, keeping
 * every other line as it is (comments, quoting, labels).
 *
 * Only a top-level `container_name:` of a service is touched. A name that is
 * already there is never replaced, so a name the user typed in the Labels
 * tab survives. A service that is not in the file yet gets a new block at the
 * end of `services:`. `services: {}` (the template) is opened up first.
 *
 * A service written in flow style (`web: {image: x}`), or a file indented
 * other than the plugin writes it, is left alone and reported in `skipped`,
 * because inserted lines would not fit it.
 *
 * @param string                $overrideContent Current override file content ('' if none)
 * @param array<string, string> $set             Service => container name, added only where none is set
 * @param string[]              $remove          Services whose container_name entry is removed
 * @return array{content: string, changed: bool, set: string[], removed: string[], skipped: string[]}
 */
function applyOverrideContainerNames(string $overrideContent, array $set, array $remove): array
{
    $result = ['content' => $overrideContent, 'changed' => false, 'set' => [], 'removed' => [], 'skipped' => []];
    if (empty($set) && empty($remove)) {
        return $result;
    }

    $lineEnding = (strpos($overrideContent, "\r\n") !== false) ? "\r\n" : "\n";
    $normalized = str_replace(["\r\n", "\r"], "\n", $overrideContent);
    $lines = $normalized === '' ? [] : explode("\n", rtrim($normalized, "\n"));

    // Find `services:` (or the template's `services: {}`).
    $servicesStart = null;
    foreach ($lines as $i => $line) {
        if (preg_match('/^services\s*:\s*(\{\s*\})?\s*(?:#.*)?$/', $line, $m)) {
            $servicesStart = $i;
            if (!empty($m[1])) {
                $lines[$i] = 'services:';
            }
            break;
        }
    }
    if ($servicesStart === null) {
        if (empty($set)) {
            return $result;
        }
        $lines[] = 'services:';
        $servicesStart = count($lines) - 1;
    }

    $servicesEnd = count($lines);
    for ($i = $servicesStart + 1; $i < count($lines); $i++) {
        if (preg_match('/^[^\s#]/', $lines[$i])) {
            $servicesEnd = $i;
            break;
        }
    }

    // The plugin writes services two spaces in. A file indented another way was
    // edited by hand: leave it alone rather than add lines that would not line up.
    for ($i = $servicesStart + 1; $i < $servicesEnd; $i++) {
        if (trim($lines[$i]) === '' || preg_match('/^\s*#/', $lines[$i])) {
            continue;
        }
        if (!preg_match('/^ {2}[^\s]/', $lines[$i])) {
            $result['skipped'] = array_values(array_unique(array_merge(array_map('strval', array_keys($set)), array_map('strval', $remove))));
            return $result;
        }
        break;
    }

    // Service blocks: two-space key lines under services:, as the plugin writes them.
    $blocks = [];
    for ($i = $servicesStart + 1; $i < $servicesEnd; $i++) {
        if (preg_match('/^ {2}(["\']?)([^"\':#\s][^"\':#]*)\1\s*:\s*(.*)$/', $lines[$i], $m)) {
            $name = trim($m[2]);
            $inline = trim(preg_replace('/\s+#.*$/', '', $m[3]));
            $blocks[$name] = ['start' => $i, 'inline' => $inline];
        }
    }
    $starts = array_column($blocks, 'start');
    sort($starts);
    foreach ($blocks as $name => $block) {
        $end = $servicesEnd - 1;
        foreach ($starts as $s) {
            if ($s > $block['start']) {
                $end = $s - 1;
                break;
            }
        }
        $blocks[$name]['end'] = $end;
    }

    $edits = []; // line index => replacement lines (null = delete), applied bottom-up
    $append = [];
    $removeMap = array_fill_keys(array_map('strval', $remove), true);

    foreach ($blocks as $name => $block) {
        $wantsSet = array_key_exists($name, $set) && !isset($removeMap[$name]);
        $wantsRemove = isset($removeMap[$name]);
        if (!$wantsSet && !$wantsRemove) {
            continue;
        }
        if ($block['inline'] !== '' && $block['inline'] !== '{}') {
            $result['skipped'][] = $name;
            continue;
        }

        // The child indentation is that of the first content line, else four spaces.
        $indent = null;
        $nameLine = null;
        for ($i = $block['start'] + 1; $i <= $block['end']; $i++) {
            if (trim($lines[$i]) === '' || preg_match('/^\s*#/', $lines[$i])) {
                continue;
            }
            preg_match('/^(\s*)/', $lines[$i], $im);
            $indent ??= $im[1];
            if ($im[1] === $indent && preg_match('/^\s*(["\']?)container_name\1\s*:/', $lines[$i])) {
                $nameLine = $i;
                break;
            }
        }
        $indent ??= '    ';

        if ($wantsRemove) {
            if ($nameLine !== null) {
                $edits[$nameLine] = null;
                $result['removed'][] = $name;
                // Keep a service with nothing left a mapping (`web: {}`), not a null entry.
                $rest = false;
                for ($i = $block['start'] + 1; $i <= $block['end']; $i++) {
                    if ($i !== $nameLine && trim($lines[$i]) !== '' && !preg_match('/^\s*#/', $lines[$i])) {
                        $rest = true;
                        break;
                    }
                }
                if (!$rest) {
                    $edits[$block['start']] = [rtrim($lines[$block['start']]) . ' {}'];
                }
            }
            continue;
        }
        if ($nameLine !== null) {
            continue; // never replace a name that is already there
        }
        $insert = [];
        if ($block['inline'] === '{}') {
            $insert[] = preg_replace('/\s*\{\s*\}\s*(#.*)?$/', '', $lines[$block['start']]);
        } else {
            $insert[] = $lines[$block['start']];
        }
        $insert[] = $indent . 'container_name: ' . json_encode($set[$name], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $edits[$block['start']] = $insert;
        $result['set'][] = $name;
    }

    foreach ($set as $name => $containerName) {
        $name = (string) $name;
        if (isset($blocks[$name]) || isset($removeMap[$name])) {
            continue;
        }
        $append[] = '  ' . json_encode($name, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ':';
        $append[] = '    container_name: ' . json_encode($containerName, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $result['set'][] = $name;
    }

    if (empty($edits) && empty($append)) {
        return $result; // nothing to write (opening up `services: {}` alone is not a change)
    }

    // Append new blocks after the last non-blank line of the services section.
    $insertAt = $servicesEnd;
    while ($insertAt - 1 > $servicesStart && trim($lines[$insertAt - 1]) === '') {
        $insertAt--;
    }
    if (!empty($append)) {
        array_splice($lines, $insertAt, 0, $append);
    }
    krsort($edits);
    foreach ($edits as $index => $replacement) {
        array_splice($lines, $index, 1, $replacement === null ? [] : $replacement);
    }

    $content = implode("\n", $lines) . "\n";
    if ($lineEnding === "\r\n") {
        $content = str_replace("\n", "\r\n", $content);
    }
    $result['content'] = $content;
    $result['changed'] = $content !== $overrideContent;
    return $result;
}

/**
 * Data class representing the override file information for a stack, including paths and usage flags.
 * This class encapsulates the logic for determining which override file to use (project vs indirect),
 * handles legacy override migration, and provides utility methods for pruning and migrating override content.
 * 
 * @property string $computedName The computed override filename based on the compose file (e.g. compose.override.yaml)
 * @property string|null $projectOverride The path to the project override file
 * @property string|null $indirectOverride The path to the indirect override file (if applicable)
 * @property bool $useIndirect Whether the indirect override should be used instead of the project override
 * @property bool $mismatchIndirectLegacy Whether there is a legacy-named indirect override that doesn't match the computed name
 * @property string|null $composeFilePath The resolved path to the main compose file for the stack
 * @method static OverrideInfo fromStackInfo(StackInfo $stackInfo) Create an OverrideInfo from a StackInfo instance (preferred)
 * @method string|null getOverridePath() Get the path to the override file that should be used (indirect if present, else project)
 * @method array{changed: bool, removed: string[], before?: string, after?: string} pruneOrphanServices(array $validServices) Prune orphaned services from the override file based on a list of valid service names
 * @method array{migrated: bool, migrations: array<array{oldName: string, newName: string}>} migrateRenamedServices(string $oldComposeContent, string $newComposeContent) Migrate override entries when services are renamed by comparing old and new compose content
 * 
 */
class OverrideInfo
{
    /**
     * @var string Computed override filename (e.g. compose.override.yaml)
     */
    public string $computedName = '';
    /**
     * @var string|null Path to project override file
     */
    public ?string $projectOverride = null;
    /**
     * @var string|null Path to indirect override file
     */
    public ?string $indirectOverride = null;
    /**
     * @var bool True if indirect override should be used
     */
    public bool $useIndirect = false;
    /**
     * @var bool True if indirect contains legacy-named override but not correctly-named one
     */
    public bool $mismatchIndirectLegacy = false;
    /**
     * @var string|null Resolved path to the main compose file
     */
    public ?string $composeFilePath = null;

    private function __construct() {}

    /**
     * Create an OverrideInfo from a StackInfo instance.
     *
     * Primary factory — uses the pre-resolved identity fields from StackInfo
     * (path, composeSource, composeFilePath, isIndirect) so that no duplicate
     * filesystem resolution is needed.
     *
     * @param StackInfo $stackInfo The owning stack (must have identity fields populated)
     * @return OverrideInfo
     */
    public static function fromStackInfo(StackInfo $stackInfo): self
    {
        $indirectPath = $stackInfo->isIndirect ? $stackInfo->composeSource : null;
        return self::resolveOverride($stackInfo->path, $indirectPath, $stackInfo->composeFilePath);
    }

    /**
     * Build the override filename that corresponds to a compose file path.
     *
     * @param string $composePath Compose file path or name
     * @return string
     */
    public static function buildComputedNameForPath(string $composePath): string
    {
        $baseName = basename($composePath);
        $computedName = preg_replace('/(\.[^.]+)$/', '.override$1', $baseName);

        if (!is_string($computedName) || $computedName === '') {
            return $baseName . '.override';
        }

        return $computedName;
    }

    /**
     * Default template content for newly created override files.
     *
     * @return string
     */
    public static function buildTemplateContent(): string
    {
        return "# Override file for UI labels (icon, webui, shell)\n"
            . "# This file is managed by Compose Manager\n"
            . "#\n"
            . "# Manual example:\n"
            . "# services:\n"
            . "#   my-service:\n"
            . "#     labels:\n"
            . "#       net.unraid.docker.icon: https://icon-url\n"
            . "#       net.unraid.docker.webui: https://service-url\n"
            . "#       net.unraid.docker.shell: /bin/bash\n"
            . "services: {}\n";
    }

    /**
     * Default template content for newly created .env files.
     *
     * @return string
     */
    public static function buildEnvTemplateContent(): string
    {
        return "# .env file - define environment variables used by docker compose\n"
            . "# Variables defined here are automatically available in compose.yaml via \${VAR_NAME}\n"
            . "#\n"
            . "# Example:\n"
            . "# IMAGE_TAG=latest\n"
            . "# DATA_DIR=/mnt/user/appdata/myapp\n"
            . "# PORT=8080\n";
    }

    /**
     * Core override resolution logic shared by both factories.
     *
      * Computes the override filename from the compose file and resolves
      * project and indirect override paths while preserving legacy filenames.
     *
     * @param string      $projectPath     Full path to the stack directory
     * @param string|null $indirectPath     Indirect target directory, or null if not indirect
     * @param string|null $composeFilePath  Resolved main compose file path, or null if none
     * @return OverrideInfo
     */
    private static function resolveOverride(string $projectPath, ?string $indirectPath, ?string $composeFilePath): self
    {
        $info = new self();
        $info->composeFilePath = $composeFilePath;

        $composeBaseName = $composeFilePath !== null ? $composeFilePath : COMPOSE_FILE_NAMES[0];
        $info->computedName = self::buildComputedNameForPath($composeBaseName);

        $computedProjectOverride = $projectPath . '/' . $info->computedName;
        $computedIndirectOverride = $indirectPath !== null ? ($indirectPath . '/' . $info->computedName) : null;

        $legacyProject = $projectPath . '/docker-compose.override.yml';
        $legacyIndirect = $indirectPath !== null ? ($indirectPath . '/docker-compose.override.yml') : null;

        if (is_file($computedProjectOverride)) {
            $info->projectOverride = $computedProjectOverride;
        } elseif (is_file($legacyProject)) {
            $info->projectOverride = $legacyProject;
        } else {
            $info->projectOverride = $computedProjectOverride;
        }

        if ($computedIndirectOverride !== null && is_file($computedIndirectOverride)) {
            $info->indirectOverride = $computedIndirectOverride;
        } elseif ($legacyIndirect !== null && is_file($legacyIndirect)) {
            $info->indirectOverride = $legacyIndirect;
        } else {
            $info->indirectOverride = $computedIndirectOverride;
        }

        $info->useIndirect = ($info->indirectOverride && is_file($info->indirectOverride));
        $info->mismatchIndirectLegacy = false;

        return $info;
    }

    /**
     * Get the override file to use (indirect if present, else project override)
     * @return string|null
     */
    public function getOverridePath(): ?string
    {
        return $this->useIndirect ? $this->indirectOverride : $this->projectOverride;
    }

    /**
     * Get the project-only override path (for writing only, never indirect)
     * Always returns the project directory override, never the indirect path.
     * @return string|null
     */
    public function getProjectOverridePath(): ?string
    {
        return $this->projectOverride;
    }

    /**
     * Prune orphaned services from the override file.
     *
     * Removes any services in the override that are not present in the
     * provided list of valid service names. The override file is rewritten
     * in place.
     *
     * @param string[] $validServices Service names that are defined in the main compose file
     * @return array{changed: bool, removed: string[], before?: string, after?: string}
     *     When changed: before is the content the prune read, after the content it wrote.
     */
    public function pruneOrphanServices(array $validServices): array
    {
        // Background auto-process: only ever modify app-managed project override, never external/indirect files
        $overridePath = $this->getProjectOverridePath();
        if ($overridePath === null || $overridePath === '' || !is_file($overridePath)) {
            return ['changed' => false, 'removed' => []];
        }

        if (empty($validServices)) {
            return ['changed' => false, 'removed' => []];
        }

        $overrideContent = file_get_contents($overridePath);
        if ($overrideContent === false || $overrideContent === '') {
            return ['changed' => false, 'removed' => []];
        }

        $result = pruneOverrideContentServices($overrideContent, $validServices);
        if (!($result['changed'] ?? false)) {
            return ['changed' => false, 'removed' => []];
        }

        file_put_contents($overridePath, $result['content']);

        $removedServices = $result['removed'] ?? [];
        if (!empty($removedServices)) {
            composeLogger(
                "Pruned orphaned override services from " . basename($overridePath) . ": " . implode(', ', $removedServices),
                null,
                'user',
                'info',
                'override'
            );
        }

        return ['changed' => true, 'removed' => $removedServices, 'before' => $overrideContent, 'after' => $result['content']];
    }

    /**
     * Migrate override entries when services are renamed.
     *
     * Compares old and new compose content to detect service renames and
     * automatically updates the override file to match.
     *
     * @param string $oldComposeContent The old compose file content
     * @param string $newComposeContent The new compose file content
     * @return array{migrated: bool, migrations: array<array{from: string, to: string}>}
     */
    public function migrateOnRename(string $oldComposeContent, string $newComposeContent): array
    {
        $result = ['migrated' => false, 'migrations' => []];

        // Background auto-process: only ever modify app-managed project override, never external/indirect files
        $overridePath = $this->getProjectOverridePath();
        if ($overridePath === null || !is_file($overridePath)) {
            return $result;
        }

        $overrideContent = file_get_contents($overridePath);
        if ($overrideContent === false || trim($overrideContent) === '') {
            return $result;
        }

        // Parse services from old and new compose content using simple YAML parsing
        $oldServices = self::parseServicesFromYaml($oldComposeContent);
        $newServices = self::parseServicesFromYaml($newComposeContent);
        $overrideServices = self::parseServicesFromYaml($overrideContent);

        if (empty($oldServices) || empty($newServices) || empty($overrideServices)) {
            return $result;
        }

        // Find removed services (in old but not in new)
        $removedServices = array_diff(array_keys($oldServices), array_keys($newServices));
        // Find added services (in new but not in old)
        $addedServices = array_diff(array_keys($newServices), array_keys($oldServices));

        if (empty($removedServices) || empty($addedServices)) {
            return $result;
        }

        // Build rename map: match by image, or if same count assume positional rename
        $renameMap = [];

        // First try to match by image
        foreach ($removedServices as $oldName) {
            $oldImage = $oldServices[$oldName]['image'] ?? '';
            if ($oldImage === '') {
                continue;
            }

            foreach ($addedServices as $newName) {
                if (isset($renameMap[$oldName]) || in_array($newName, $renameMap)) {
                    continue;
                }
                $newImage = $newServices[$newName]['image'] ?? '';
                if ($oldImage === $newImage) {
                    $renameMap[$oldName] = $newName;
                    break;
                }
            }
        }

        // If counts match and we couldn't match by image, assume 1:1 positional rename
        if (empty($renameMap) && count($removedServices) === count($addedServices)) {
            $removedList = array_values($removedServices);
            $addedList = array_values($addedServices);
            for ($i = 0; $i < count($removedList); $i++) {
                // Only map if the old name exists in override
                if (isset($overrideServices[$removedList[$i]])) {
                    $renameMap[$removedList[$i]] = $addedList[$i];
                }
            }
        }

        if (empty($renameMap)) {
            return $result;
        }

        // Apply renames to override content
        $newOverrideContent = $overrideContent;
        foreach ($renameMap as $oldName => $newName) {
            // Only migrate if old name exists in override and new name doesn't
            if (!isset($overrideServices[$oldName]) || isset($overrideServices[$newName])) {
                continue;
            }

            // Replace service name in override (careful YAML replacement)
            // Match "  oldname:" at start of line (2 space indent under services:)
            $pattern = '/^(  )' . preg_quote($oldName, '/') . '(\s*:)/m';
            $replacement = '$1' . $newName . '$2';
            $newOverrideContent = preg_replace($pattern, $replacement, $newOverrideContent, 1, $count);

            if ($count > 0) {
                $result['migrations'][] = ['from' => $oldName, 'to' => $newName];
            }
        }

        if (!empty($result['migrations'])) {
            if (@file_put_contents($overridePath, $newOverrideContent) !== strlen($newOverrideContent)) {
                throw new RuntimeException('Unable to save migrated override ' . $overridePath . '.');
            }
            $result['migrated'] = true;

            $migrationLog = array_map(fn($m) => "{$m['from']} -> {$m['to']}", $result['migrations']);
            composeLogger(
                "Migrated renamed services: " . implode(', ', $migrationLog),
                null,
                'user',
                'info',
                'override'
            );
        }

        return $result;
    }

    /**
     * Parse service definitions from YAML content.
     *
     * Simple parser that extracts service names and their image values.
     * Public static method for use in tests and other contexts.
     *
     * @param string $yamlContent The YAML content to parse
     * @return array<string, array{image?: string}> Service name => service data
     */
    public static function parseServicesFromYaml(string $yamlContent): array
    {
        $services = [];
        $lines = explode("\n", $yamlContent);
        $inServices = false;
        $currentService = null;

        foreach ($lines as $line) {
            // Skip empty lines and comments
            if (trim($line) === '' || preg_match('/^\s*#/', $line)) {
                continue;
            }

            // Check for services: section
            if (preg_match('/^services\s*:/', $line)) {
                $inServices = true;
                continue;
            }

            // Check for end of services section (another top-level key)
            if ($inServices && preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]*\s*:/', $line) && !preg_match('/^services\s*:/', $line)) {
                $inServices = false;
                continue;
            }

            if (!$inServices) {
                continue;
            }

            // Match service name (2 spaces indent)
            if (preg_match('/^  (["\']?)([a-zA-Z0-9_-]+)\1\s*:/', $line, $matches)) {
                $currentService = $matches[2];
                $services[$currentService] = [];
                continue;
            }

            // Match image under service (4+ spaces indent)
            if ($currentService && preg_match('/^    image\s*:\s*["\']?([^"\'#\n]+)["\']?/', $line, $matches)) {
                $services[$currentService]['image'] = trim($matches[1]);
            }
        }

        return $services;
    }
}

/**
 * Normalized container information.
 *
 * Provides a single canonical shape for container data regardless of source
 * (docker inspect response, update-check response, or cached status).
 * Eliminates PascalCase/camelCase drift and container-name aliasing issues.
 * 
 * @property string $name Canonical container name (from Name/Service/container)
 * @property string $id Docker container ID
 * @property string $service Compose service name
 * @property string $image Full image reference (e.g. library/nginx:latest)
 * @property string $state Container state (running/exited/paused/restarting)
 * @property bool $isRunning Whether the container is currently running
 * @property bool $hasUpdate Whether an image update is available
 * @property string $updateStatus Update status text (unknown/up-to-date/update-available)
 * @property string $localSha Local image SHA (truncated)
 * @property string $remoteSha Remote image SHA (truncated)
 * @property bool $isPinned Whether the image is pinned to a specific digest
 * @property string|null $pinnedDigest Pinned digest if isPinned is true
 * @property string $icon Icon URL from Docker label
 * @property string $shell Shell path from Docker label
 * @property string $webUI Resolved WebUI URL
 * @property array $ports Port mappings (e.g. ["192.168.1.50:8080->80/tcp"])
 * @property array $networks Network info [{name, ip, driver}]
 * @property array $volumes Volume mounts [{source, destination, type}]
 * @property string $created ISO datetime when container was created
 * @property string $startedAt ISO datetime when container was started
 * @property string $health Container health status (healthy/unhealthy/starting/empty)
 * @method static ContainerInfo fromDockerInspect(array $raw) Create a ContainerInfo from a docker inspect + compose ps result array
 * @method static ContainerInfo fromUpdateResponse(array $raw) Create a ContainerInfo from an update-check response element
 * 
 */
class ContainerInfo
{
    /** @var string Canonical container name (from Name/Service/container) */
    public string $name = '';
    /** @var string Docker container ID */
    public string $id = '';
    /** @var string Compose service name */
    public string $service = '';
    /** @var string Full image reference (e.g. library/nginx:latest) */
    public string $image = '';
    /** @var string Container state (running/exited/paused/restarting) */
    public string $state = '';
    /** @var bool Whether the container is currently running */
    public bool $isRunning = false;
    /** @var bool Whether this container is a Compose run job, not an update target */
    public bool $oneOff = false;
    /** @var bool Whether an image update is available */
    public bool $hasUpdate = false;
    /** @var string Update status text (unknown/up-to-date/update-available) */
    public string $updateStatus = 'unknown';
    /** @var string Local image SHA (truncated) */
    public string $localSha = '';
    /** @var string Remote image SHA (truncated) */
    public string $remoteSha = '';
    public string $localImageSha = '';
    /** @var string image or build-base; base digests are not application digests */
    public string $updateKind = 'image';
    public string $updateReadiness = 'unknown';
    /** @var bool Whether the image is pinned to a specific digest */
    public bool $isPinned = false;
    /** @var string|null Pinned digest if isPinned is true */
    public ?string $pinnedDigest = null;
    /** @var string Icon URL from Docker label */
    public string $icon = '';
    /** @var string Shell path from Docker label */
    public string $shell = '/bin/bash';
    /** @var string Resolved WebUI URL */
    public string $webUI = '';
    /** @var array Port mappings (e.g. ["192.168.1.1:8080->80/tcp"]) */
    public array $ports = [];
    /** @var array Network info [{name, ip, driver}] */
    public array $networks = [];
    /** @var array Volume mounts [{source, destination, type}] */
    public array $volumes = [];
    /** @var string ISO datetime when container was created */
    public string $created = '';
    /** @var string ISO datetime when container was started */
    public string $startedAt = '';
    /** @var string Container health status (healthy/unhealthy/starting/empty) */
    public string $health = '';

    private function __construct() {}

    public static function resolveService(array $raw): string
    {
        $service = trim((string) ($raw['Service'] ?? $raw['service'] ?? ''));
        return $service !== '' ? $service : self::composeLabel($raw, 'service');
    }

    public static function isOneOff(array $raw): bool
    {
        return filter_var($raw['oneOff'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || strtolower(self::composeLabel($raw, 'oneoff')) === 'true';
    }

    private static function composeLabel(array $raw, string $key): string
    {
        $key = 'com.docker.compose.' . $key;
        $labels = $raw['Labels'] ?? $raw['labels'] ?? [];
        if (is_array($labels)) {
            return trim((string) ($labels[$key] ?? ''));
        }
        if (is_string($labels)
            && preg_match('/(?:^|,)\s*' . preg_quote($key, '/') . '=([^,]+)/', $labels, $matches)) {
            return trim($matches[1]);
        }
        return '';
    }

    /**
     * Normalize Docker image name for update checking.
     *
     * Strips docker.io/ prefix and @sha256 digest suffix, then applies
     * DockerUtil::ensureImageTag() to match Unraid's update-status keys.
     */
    public static function normalizeImageForUpdateCheck(string $image): string
    {
        if (strpos($image, 'docker.io/') === 0) {
            $image = substr($image, 10);
        }
        if (($digestPos = strpos($image, '@sha256:')) !== false) {
            $image = substr($image, 0, $digestPos);
        }
        return DockerUtil::ensureImageTag($image);
    }

    /**
     * Create a ContainerInfo from a fully-assembled docker inspect + compose ps result.
     *
     * This is the shape built by the getStackContainers action in exec.php.
     * Accepts either PascalCase or camelCase keys and normalizes them.
     *
     * @param array $raw Associative array with container data
     * @return ContainerInfo
     */
    public static function fromDockerInspect(array $raw): self
    {
        $info = new self();
        $info->oneOff = self::isOneOff($raw);
        $info->name = $raw['Name'] ?? $raw['name'] ?? '';
        $info->id = $raw['ID'] ?? $raw['Id'] ?? $raw['id'] ?? '';
        $info->service = self::resolveService($raw);
        $info->image = $raw['Image'] ?? $raw['image'] ?? '';
        $info->state = strtolower($raw['State'] ?? $raw['state'] ?? '');
        $info->isRunning = ($info->state === 'running');
        $info->icon = $raw['Icon'] ?? $raw['icon'] ?? '';
        $info->shell = $raw['Shell'] ?? $raw['shell'] ?? '/bin/bash';
        $info->webUI = $raw['WebUI'] ?? $raw['webUI'] ?? $raw['webui'] ?? '';
        $info->ports = $raw['Ports'] ?? $raw['ports'] ?? [];
        $info->networks = $raw['Networks'] ?? $raw['networks'] ?? [];
        $info->volumes = $raw['Volumes'] ?? $raw['volumes'] ?? [];
        $info->created = $raw['Created'] ?? $raw['created'] ?? '';
        $info->startedAt = $raw['StartedAt'] ?? $raw['startedAt'] ?? '';
        $info->health = strtolower((string)($raw['Health'] ?? $raw['health'] ?? ''));

        // Normalize update status (accept PascalCase or camelCase)
        $info->updateStatus = $raw['updateStatus'] ?? $raw['UpdateStatus'] ?? $raw['status'] ?? 'unknown';
        $info->localSha = $raw['localSha'] ?? $raw['LocalSha'] ?? '';
        $info->remoteSha = $raw['remoteSha'] ?? $raw['RemoteSha'] ?? '';
        $info->localImageSha = $raw['localImageSha'] ?? '';
        $info->updateKind = $raw['updateKind'] ?? 'image';
        $info->updateReadiness = $raw['updateReadiness'] ?? 'unknown';
        $info->hasUpdate = $raw['hasUpdate']
            ?? ($info->updateStatus === 'update-available');

        // Derive pinned status from @sha256: in image reference
        $info->derivePinned();
        $info->excludeOneOffUpdate();

        return $info;
    }

    /**
     * Create a ContainerInfo from an update-check response element.
     *
     * This is the per-container shape returned by checkStackUpdates (keys:
     * container, image, hasUpdate, status, localSha, remoteSha).
     *
     * @param array $raw Associative array from update check
     * @return ContainerInfo
     */
    public static function fromUpdateResponse(array $raw): self
    {
        $info = new self();
        $info->oneOff = self::isOneOff($raw);
        $info->name = $raw['container'] ?? $raw['name'] ?? $raw['Name'] ?? '';
        $info->id = $raw['ID'] ?? $raw['Id'] ?? $raw['id'] ?? '';
        $info->service = $raw['service'] ?? $raw['Service'] ?? '';
        $info->image = $raw['image'] ?? $raw['Image'] ?? '';
        $info->icon = $raw['icon'] ?? $raw['Icon'] ?? '';
        $info->hasUpdate = $raw['hasUpdate'] ?? false;
        $info->updateStatus = $raw['status'] ?? $raw['updateStatus'] ?? 'unknown';
        $info->localSha = $raw['localSha'] ?? '';
        $info->remoteSha = $raw['remoteSha'] ?? '';
        $info->localImageSha = $raw['localImageSha'] ?? '';
        $info->updateKind = $raw['updateKind'] ?? 'image';
        $info->updateReadiness = $raw['updateReadiness'] ?? 'unknown';

        $info->derivePinned();
        $info->excludeOneOffUpdate();

        return $info;
    }

    /**
     * Merge update-check fields from another ContainerInfo without
     * overwriting identity or runtime state fields.
     *
     * @param ContainerInfo $update The newer update data to merge in
     */
    public function mergeUpdateStatus(ContainerInfo $update): void
    {
        if ($this->oneOff || $update->oneOff) {
            $this->excludeOneOffUpdate();
            return;
        }
        if ($this->name !== '' && $update->name !== '' && $this->name !== $update->name) {
            return;
        }
        if ($this->image !== '' && $update->image !== ''
            && (self::normalizeImageForUpdateCheck($this->image) !== self::normalizeImageForUpdateCheck($update->image)
                || $this->pinnedDigest !== $update->pinnedDigest)) {
            return;
        }
        if ($update->updateStatus === '' || $update->updateStatus === 'unknown') {
            $this->updateReadiness = 'unknown';
            $this->localImageSha = '';
            return;
        }

        $this->hasUpdate = $update->hasUpdate;
        $this->updateStatus = $update->updateStatus;
        $this->localSha = $update->localSha;
        $this->remoteSha = $update->remoteSha;
        $this->localImageSha = $update->localImageSha;
        $this->updateKind = $update->updateKind;
        $this->updateReadiness = $update->updateReadiness;
        if ($update->isPinned) {
            $this->isPinned = $update->isPinned;
            $this->pinnedDigest = $update->pinnedDigest;
        }
    }

    /**
     * Serialize to a consistently camelCase associative array for JSON responses.
     *
     * @return array
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'id' => $this->id,
            'service' => $this->service,
            'image' => $this->image,
            'state' => $this->state,
            'isRunning' => $this->isRunning,
            'oneOff' => $this->oneOff,
            'hasUpdate' => $this->hasUpdate,
            'updateStatus' => $this->updateStatus,
            'localSha' => $this->localSha,
            'remoteSha' => $this->remoteSha,
            'localImageSha' => $this->localImageSha,
            'updateKind' => $this->updateKind,
            'updateReadiness' => $this->updateReadiness,
            'isPinned' => $this->isPinned,
            'pinnedDigest' => $this->pinnedDigest,
            'icon' => $this->icon,
            'shell' => $this->shell,
            'webUI' => $this->webUI,
            'ports' => $this->ports,
            'networks' => $this->networks,
            'volumes' => $this->volumes,
            'created' => $this->created,
            'startedAt' => $this->startedAt,
            'health' => $this->health,
        ];
    }

    /**
     * Serialize only the update-related fields (for update-check responses).
     *
     * @return array
     */
    public function toUpdateArray(): array
    {
        return [
            'name' => $this->name,
            'oneOff' => $this->oneOff,
            'service' => $this->service,
            'image' => $this->image,
            'icon' => $this->icon,
            'hasUpdate' => $this->hasUpdate,
            'updateStatus' => $this->updateStatus,
            'localSha' => $this->localSha,
            'remoteSha' => $this->remoteSha,
            'localImageSha' => $this->localImageSha,
            'updateKind' => $this->updateKind,
            'updateReadiness' => $this->updateReadiness,
            'isPinned' => $this->isPinned,
            'pinnedDigest' => $this->pinnedDigest,
        ];
    }

    public function toMetadataArray(): array
    {
        return array_diff_key($this->toArray(), array_flip([
            'hasUpdate', 'updateStatus', 'localSha', 'remoteSha',
            'localImageSha', 'updateKind', 'updateReadiness',
        ]));
    }

    /**
     * Create a ContainerInfo from a `docker ps --format '{{json .}}'` row.
     *
     * This is a lightweight factory that populates only the fields available
     * from a docker ps row (no inspect, no ports/networks/volumes detail).
     *
     * @param array $raw Decoded JSON row from docker ps
     * @return ContainerInfo
     */
    public static function fromDockerPs(array $raw): self
    {
        $info = new self();
        $info->oneOff = self::isOneOff($raw);
        $info->name = ltrim(trim($raw['Names'] ?? $raw['Name'] ?? $raw['name'] ?? ''), '/');
        $info->service = self::resolveService($raw);
        $info->id = $raw['ID'] ?? $raw['Id'] ?? $raw['id'] ?? '';
        $info->image = $raw['Image'] ?? $raw['image'] ?? '';
        $info->state = strtolower($raw['State'] ?? $raw['state'] ?? '');
        $info->isRunning = ($info->state === 'running');
        $info->derivePinned();
        return $info;
    }

    private function excludeOneOffUpdate(): void
    {
        if (!$this->oneOff) {
            return;
        }
        $this->hasUpdate = false;
        $this->updateStatus = 'unknown';
        $this->updateReadiness = 'unknown';
        $this->localSha = '';
        $this->remoteSha = '';
        $this->localImageSha = '';
    }

    /**
     * Derive isPinned and pinnedDigest from the image reference.
     */
    private function derivePinned(): void
    {
        if ($this->image !== '' && strpos($this->image, '@sha256:') !== false) {
            $this->isPinned = true;
            $parts = explode('@sha256:', $this->image, 2);
            $this->pinnedDigest = $parts[1] ?? null;
        }
    }
}

/**
 * Centralized stack identity and metadata.
 *
 * Resolves and caches the canonical identity for a compose stack: directory
 * name (project), sanitized Docker project name, compose file path, indirect
 * target, override info, and provides lazy access to metadata files (name,
 * description, envpath, icon_url, webui_url, etc.).
 *
 * Construction is intentionally eager for identity fields and override
 * resolution (preserving current side-effect behavior). Metadata files are
 * loaded lazily on first access.
 * 
 * @property string $projectFolder Compose project folder basename (also project string)
 * @property string $displayName Display name (from ./name)
 * @property string $path Full path to the stack directory ($composeRoot/$project)
 * @property string|null $indirectPath Indirect path or null if not indirect
 * @property string|null $indirectMode Indirect mode ('folder' or 'file')
 * @property string $composeSource Resolved compose source directory, direct or indirect
 * @property string|null $composeFilePath Full path to the main compose file, direct or indirect
 * @property bool $isIndirect Whether this stack uses an indirect compose path
 * @property OverrideInfo $overrideInfo Resolved override info (eager)
 * @method static StackInfo fromProject(string $composeRoot, string $project) Create a StackInfo for a project directory under the compose root, with caching
 * @method static void clearCache(?string $key = null) Clear the static instance cache (all or specific key) - primarily for testing
 * @method string|null getMetadata(string $field) Get the value of a metadata file (e.g. name, description, envpath) with lazy loading and caching
 * 
 */
class StackInfo
{
    /**
     * Marker for the services cache semantics.
     *
     * `all_profiles_v1` means the cached `services` file was generated with
     * `docker compose --profile '*' config --services`.
     */
    private const SERVICES_CACHE_MODE = 'all_profiles_v1';

    /** @var string Compose project folder basename (actual directory name on disk) */
    public string $projectFolder;
    /** @var string Sanitized Docker Compose project name (always lowercase, valid for -p flag) */
    public string $projectName;
    /** @var ProjectIdentity Resolved (and pinned) runtime project identity */
    public ProjectIdentity $identity;
    public ?string $inputMigrationError = null;
    /** @var list<string> */
    private array $legacyComposeCandidates = [];
    /** @var string Display name (from ./name) */
    public string $displayName;
    /** @var string Full path to the stack directory ($composeRoot/$project) */
    public string $path;
    /** @var string|null Indirect path or null if not indirect */
    public ?string $indirectPath;
    /** @var string Resolved compose source directory, direct or indirect */
    public string $composeSource;
    /** @var string Full path to the main compose file, direct or indirect */
    public ?string $composeFilePath;
    /** @var bool Whether this stack uses an indirect compose path */
    public bool $isIndirect;
    /** @var string|null Path from a renamed indirect.invalid file, if present (needs user fix) */
    public ?string $invalidIndirectPath;
    /** @var string|null Indirect mode ('folder' or 'file') */
    public ?string $indirectMode;
    /** @var OverrideInfo Resolved override info (eager) */
    public OverrideInfo $overrideInfo;

    /** @var string Compose root directory */
    private string $composeRoot;

    /** @var array Lazy-loaded metadata cache (field => value|null, unset = not loaded) */
    private array $metadataCache = [];

    /** @var string|null Cached path to the transient icon-normalization override, computed once per request */
    private ?string $iconNormalizeOverridePath = null;

    /** @var bool Whether getIconNormalizationOverridePath() has already run this request */
    private bool $iconNormalizeOverrideComputed = false;

    /** @var array<string, StackInfo> Static instance cache keyed by composeRoot/project */
    private static array $instances = [];

    /** @var array[]|null Per-instance lazy cache of docker compose ps rows (null = not yet fetched) */
    private ?array $cachedContainerList = null;

    /** @var array|null Cached aggregate container state counts */
    private ?array $cachedContainerCounts = null;

    /**
     * Pre-populate the container list cache for this stack.
     *
     * Used by allFromRoot() to inject batch-fetched container data so that
     * getContainerList() returns immediately without a per-stack docker call.
     *
     * @param array[] $containers Raw rows (docker ps JSON format)
     */
    public function setContainerList(array $containers): void
    {
        $this->cachedContainerList = $containers;
        $this->cachedContainerCounts = null; // invalidate derived cache
    }

    /**
     * @param string $composeRoot Compose root directory
     * @param string $projectFolder Directory basename of the stack
     */
    private function __construct(string $composeRoot, string $projectFolder)
    {
        // Set the things we know right away: compose root and project folder.
        $this->composeRoot = rtrim($composeRoot, '/');
        $this->projectFolder = $projectFolder;
        $this->setPath();

        if (!is_dir($this->path)) {
            throw new \RuntimeException("Project path is not a directory: $this->path");
        }

        // projectFolder is the directory name as-is; projectName is the sanitized
        // version used for the Docker Compose -p flag. We never rename the folder.
        $this->projectName = self::sanitizeProjectString($this->projectFolder);

        // Resolve display name from metadata (or default to folder name).
        $this->displayName = $this->getDisplayName();

        // Stacks imported from the original compose plugin may still run under a
        // `name`-derived project identity; resolve (and pin) it before anything
        // builds a `docker compose -p` argument from $this->projectName.
        $this->identity = ProjectIdentity::resolve($this->path, $this->projectFolder, $this->displayName);
        $this->projectName = $this->identity->projectName;

        // Resolve indirect path and compose source (indirect if present, else direct)
        $this->isIndirect = $this->isIndirect();
        $this->indirectPath = $this->readMetadata('indirect');
        $this->indirectMode = $this->resolveIndirectMode();
        $this->invalidIndirectPath = $this->readInvalidIndirect();
        if ($this->isIndirect && $this->indirectPath !== null && $this->indirectPath !== '') {
            if ($this->indirectMode === 'file') {
                $this->composeSource = dirname($this->indirectPath);
                $this->composeFilePath = is_file($this->indirectPath) ? $this->indirectPath : null;
            } elseif (is_file($this->indirectPath)) {
                $this->composeFilePath = $this->indirectPath;
                $this->composeSource = dirname($this->indirectPath);
            } else {
                $this->composeSource = $this->indirectPath;
                $this->composeFilePath = self::getComposeFilePath($this->composeSource, $this->path);
            }
        } else {
            $this->composeSource = $this->path;
            $this->composeFilePath = self::getComposeFilePath($this->composeSource, $this->path);
        }
        if ($this->invalidIndirectPath === null && $this->indirectPath !== null && $this->indirectPath !== '' && $this->composeFilePath === null && $this->isIndirect) {
            // Preserve the broken indirect target for repair flows.
            $this->invalidIndirectPath = $this->indirectPath;
        }

        try {
            $legacyFiles = $this->getLegacyComposeFilePaths();
            if ($legacyFiles !== null) {
                $this->composeFilePath = $legacyFiles[0] ?? null;
                if ($legacyFiles !== [] && $this->readInvalidIndirect() === null) {
                    $this->invalidIndirectPath = null;
                }
            }
        } catch (\RuntimeException $error) {
            $this->inputMigrationError = $error->getMessage();
            $this->composeFilePath = $this->legacyComposeCandidates[0] ?? $this->composeFilePath;
            composeLogger('Imported stack inputs need repair', ['project' => $projectFolder, 'error' => $error->getMessage()], 'user', 'warning', 'migration');
        }

        // Resolve compose file
        if ($this->composeFilePath === null) {
            if ($this->invalidIndirectPath !== null || $this->inputMigrationError !== null) {
                // Stack has a broken indirect reference — allow degraded construction
                // so the user can fix it in the Settings editor.
                composeLogger('Preparing degraded stack load due to invalid indirect path', [
                    'project' => $this->projectFolder,
                    'projectPath' => $this->path,
                    'indirectMode' => $this->indirectMode,
                    'indirectPath' => $this->indirectPath,
                    'invalidIndirectPath' => $this->invalidIndirectPath,
                    'composeSource' => $this->composeSource,
                    'composeFilePath' => $this->composeFilePath,
                ], 'user', 'debug', 'stack');
                composeLogger("Stack $this->projectFolder has an invalid indirect path; loading in degraded mode", null, 'user', 'warning', 'stack');
                $this->overrideInfo = OverrideInfo::fromStackInfo($this);
                return;
            }
            throw new \RuntimeException("Not a valid compose stack: no compose file found at $this->composeSource");
        }

        // Eagerly resolve override info using pre-resolved identity (no duplicate I/O)
        $this->overrideInfo = OverrideInfo::fromStackInfo($this);
    }

    /**
     * Create a StackInfo for a project directory under the compose root.
     *
     * Returns a cached instance if one already exists for this composeRoot/project
     * combination, avoiding redundant filesystem and override resolution work.
     *
     * @param string $composeRoot The compose projects root directory
     * @param string $project Directory basename of the stack
     * @return StackInfo
     */
    public static function fromProject(string $composeRoot, string $project): self
    {
        $key = rtrim($composeRoot, '/') . '/' . $project;
        if (!isset(self::$instances[$key])) {
            self::$instances[$key] = new self($composeRoot, $project);
        }
        return self::$instances[$key];
    }

    /**
     * Clear the static instance cache.
     *
     * Primarily useful in tests to ensure a clean state between test cases.
     *
     * @param string|null $key Optional specific key (composeRoot/project) to clear; null clears all.
     */
    public static function clearCache(?string $key = null): void
    {
        if ($key !== null) {
            unset(self::$instances[$key]);
        } else {
            self::$instances = [];
        }
    }

    /**
     * Find the compose file in a directory using Docker Compose spec priority.
     *
     * Checks for compose.yaml, compose.yml, docker-compose.yaml, docker-compose.yml
     * in that order and returns the first one found.
     *
     * @param string $path The compose source directory (where to look for compose files and .env)
     * @param string|null $stackPath Optional stack metadata directory (where to look for envpath metadata);
     *                                 defaults to $path if not provided
     * @return string|null Full path to the compose file if found, or null if none found
     */
    private static function getComposeFilePath(string $path, ?string $stackPath = null): string|null
    {
        $stackPath = $stackPath ?? $path;

        if (is_file($path)) {
            return preg_match('/\.ya?ml$/i', basename($path)) === 1 ? $path : null;
        }

        $composeFilePath = null;
        foreach (COMPOSE_FILE_NAMES as $name) {
            if (is_file("$path/$name")) {
                $composeFilePath = "$path/$name";
                break;
            }
        }
        if ($composeFilePath !== null) {
            return $composeFilePath;
        }

        $envFilePath = self::resolveProjectEnvFilePath($path, $stackPath);
        if ($envFilePath === null) {
            return null;
        }

        return self::resolveComposeFileFromEnvFile($envFilePath);
    }

    /**
     * Resolve the active env file for a project root, respecting explicit
     * envpath metadata before falling back to the local .env file.
     *
     * @param string $path Compose source directory (where to look for .env)
     * @param string $stackPath Stack directory (where to look for envpath metadata)
     * @return string|null Resolved env file path or null if none is usable
     */
    private static function resolveProjectEnvFilePath(string $path, string $stackPath): ?string
    {
        $stackDir = rtrim($stackPath, '/');
        $composeDir = rtrim($path, '/');

        // Check for explicit envpath metadata in stack directory
        $envPathMetadata = $stackDir . '/envpath';
        if (is_file($envPathMetadata)) {
            $raw = @file_get_contents($envPathMetadata);
            $candidate = $raw === false ? '' : trim($raw);
            if ($candidate !== '') {
                $resolved = $candidate;
                if (!Path::isAbsolutePath($resolved)) {
                    $resolved = $stackDir . '/' . $resolved;
                }
                if (is_file($resolved)) {
                    return realpath($resolved) ?: $resolved;
                }
            }
        }

        // Fall back to .env in compose directory
        $defaultEnvPath = $composeDir . '/.env';
        return is_file($defaultEnvPath) ? $defaultEnvPath : null;
    }

    /**
     * Resolve the first valid compose file declared by COMPOSE_FILE in an env file.
     *
     * @param string $envFilePath
     * @return string|null
     */
    private static function resolveComposeFileFromEnvFile(string $envFilePath): ?string
    {
        $content = @file_get_contents($envFilePath);
        if ($content === false) {
            return null;
        }

        $envDir = dirname($envFilePath);
        foreach (preg_split('/\R/', $content) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }
            if (!str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            if (trim($key) !== 'COMPOSE_FILE') {
                continue;
            }

            foreach (self::splitComposeFileValue(trim($value)) as $entry) {
                $entry = Strings::stripQuotes(trim($entry));
                if ($entry === '') {
                    continue;
                }
                $candidate = Path::isAbsolutePath($entry) ? $entry : $envDir . '/' . $entry;
                if (is_file($candidate) && preg_match('/\.ya?ml$/i', basename($candidate)) === 1) {
                    return realpath($candidate) ?: $candidate;
                }
            }
            break;
        }

        return null;
    }


    /**
     * Determine if the stack uses an indirect compose path by checking for a valid 'indirect' file.
     * Validate file path to prevent security issues (e.g. directory traversal, invalid paths) and ensure it points to an existing directory.
     * 
     * @return bool True if the stack is indirect, false otherwise
     */
    private function isIndirect(): bool
    {
        $indirectPath = $this->readMetadata('indirect');
        if ($indirectPath !== null) {
            if (
                $indirectPath === ''
                || Path::hasNewline($indirectPath)
                || !Path::hasSeparator($indirectPath)
                || Path::hasWindowsStylePath($indirectPath)
                || Path::hasTraversal($indirectPath)
            ) {
                // Path is structurally invalid — ignore it and keep stack local without mutating files.
                composeLogger('Invalid indirect metadata rejected during structural validation', [
                    'project' => $this->projectFolder,
                    'indirectFile' => $this->path . '/indirect',
                    'rawIndirectPath' => $indirectPath,
                    'isEmpty' => ($indirectPath === ''),
                    'hasNewline' => Path::hasNewline($indirectPath),
                    'hasSeparator' => Path::hasSeparator($indirectPath),
                    'hasWindowsStylePath' => Path::hasWindowsStylePath($indirectPath),
                    'hasTraversal' => Path::hasTraversal($indirectPath),
                ], 'user', 'debug', 'stack');
                composeLogger("Ignoring structurally invalid indirect path at $this->path/indirect: " . sanitizeLogText($indirectPath), null, 'user', 'warning', 'stack');
                return false;
            }
            return true;
        }
        return false;
    }

    /**
     * Read the indirect.invalid file if present.
     *
     * Legacy compatibility: older versions wrote this file when an indirect
     * path was invalid. Newer versions keep ./indirect unchanged and use
     * non-destructive warning behavior, but still read indirect.invalid.
     *
     * @return string|null The path stored in indirect.invalid, or null if not present
     */
    private function readInvalidIndirect(): ?string
    {
        $invalidFile = "$this->path/indirect.invalid";
        if (is_file($invalidFile)) {
            $content = @file_get_contents($invalidFile);
            return $content !== false ? trim($content) : null;
        }
        return null;
    }

    /**
     * Resolve the indirect mode for this stack.
     *
     * @return string|null
     */
    private function resolveIndirectMode(): ?string
    {
        $rawMode = $this->readMetadata('indirect_mode');
        if ($rawMode !== null) {
            $rawMode = strtolower(trim($rawMode));
            if ($rawMode === 'file' || $rawMode === 'folder') {
                return $rawMode;
            }
        }

        $indirectRaw = $this->readMetadata('indirect');
        if ($indirectRaw === null) {
            return null;
        }

        $indirectRaw = trim($indirectRaw);
        if ($indirectRaw === '') {
            return null;
        }

        return self::inferIndirectMode($indirectRaw);
    }

    /**
     * Infer indirect mode from the stored path value.
     *
     * @return string
     */
    private static function inferIndirectMode(string $indirectRaw): string
    {
        if (is_file($indirectRaw)) {
            return 'file';
        }

        if (preg_match('/\.ya?ml$/i', basename($indirectRaw)) === 1) {
            return 'file';
        }

        return 'folder';
    }

    /**
     * Canonical sanitizer for Display Name to Docker Compose project name.
     *
     * Docker Compose project names must match: [a-z0-9][a-z0-9_-]*
     *
     * @param string $rawProjectString Directory basename of the stack
     * @return string Canonical compose project name
     */
    public static function sanitizeProjectString(string $rawProjectString): string
    {
        $wasEmpty = false;
        $sanitizedProjectString = compose_manager_sanitize_project_name($rawProjectString, $wasEmpty);

        if ($wasEmpty) {
            composeLogger('Project name sanitization produced empty output; fallback name will be used', [
                'input' => $rawProjectString,
            ], 'user', 'debug', 'stack');
            composeLogger("Sanitized project string is empty after processing; defaulting to 'compose'", ['input' => $rawProjectString], 'user', 'warning', 'stack');
        }

        return $sanitizedProjectString;
    }

    // ---------------------------------------------------------------
    // Lazy metadata getters — read from file on first access, cache
    // ---------------------------------------------------------------

    /**
     * Get the display name (from `name` file, falls back to project folder).
     * @return string
     */
    public function getDisplayName(): string
    {
        $displayName = $this->readMetadata('name') ?? null;
        if ($displayName === null && ProjectIdentity::hasLegacyOrigin()) {
            $displayName = $this->readMetadata('Name');
        }
        if ($displayName === null || $displayName === '') {
            // If no display name is set, initialize it from the project folder name.
            $displayName = $this->projectFolder;
            $this->writeMetadata('name', $displayName);
            composeLogger('Missing display name metadata detected; initializing from project folder', [
                'project' => $this->projectFolder,
                'displayName' => $displayName,
                'metadataFile' => $this->path . '/name',
            ], 'user', 'debug', 'stack');
            composeLogger("Initialized missing display name from project folder: '$displayName'", ['project' => $this->projectFolder, 'displayName' => $displayName], 'user', 'warning', 'stack');
        }
        $this->displayName = $displayName;
        return $this->displayName;
    }

    /**
     * Alias for getDisplayName() — backward compatibility.
     * @return string
     */
    public function getName(): string
    {
        return $this->displayName;
    }

    /**
     * Whether the effective `docker compose -p` identity has been proven.
     *
     * Returns false for imported stacks whose runtime project name is still
     * ambiguous. Callers that mutate Docker state must refuse to run.
     */
    public function hasResolvedIdentity(): bool
    {
        return $this->identity->resolved && $this->inputMigrationError === null;
    }

    /**
     * Reason the stack is blocked from mutating actions, or null when it is not.
     */
    public function getIdentityBlockReason(): ?string
    {
        return $this->inputMigrationError ?? ($this->identity->resolved ? null : $this->identity->getMessage());
    }

    /**
     * Pin an owner-selected runtime project identity.
     *
     * @param string $projectName One of the identity's candidates
     * @throws \RuntimeException When the choice is not a candidate
     */
    public function applyIdentityChoice(string $projectName): void
    {
        $this->identity->chooseIdentity($this->path, $projectName);
        $this->projectName = $this->identity->projectName;
        $this->cachedContainerList = null;
        $this->cachedContainerCounts = null;
    }

    /**
     * Whether this stack is deployed from a git repository (has git.json).
     *
     * A git stack is an indirect stack whose target is a clone the plugin
     * manages. The plugin-managed override always lives in the stack folder,
     * never in the clone, so pulling new commits never touches it. The .env
     * does too unless the repository brings its own (see
     * gitStackDefaultEnvPath()).
     */
    public function isGitStack(): bool
    {
        return is_file($this->path . '/git.json');
    }

    /**
     * The .env a git stack uses when no envpath is set.
     *
     * The stack folder's .env if there is one, so secrets can stay out of the
     * repository. Otherwise a .env committed in the repository next to the
     * compose file, for people who keep their settings versioned with the
     * stack (editing that one changes the clone, which the next deploy reports
     * as a local change). With neither, the stack folder's .env, which is where
     * the editor creates it.
     *
     * Only one of the two is used. Overrides can apply both (see
     * getComposeFilePaths()) because the plugin already passes compose a list
     * of -f files. It passes exactly one env file everywhere (compose.sh's -e,
     * autostart, auto-update's COMPOSE_ENV_FILE, the editor), so loading both,
     * with the stack folder's values winning, would change all of those. That
     * may come later, but was too big a change to make here.
     */
    private function gitStackDefaultEnvPath(): string
    {
        $stackFolderEnv = $this->path . '/.env';
        if (is_file($stackFolderEnv)) {
            return $stackFolderEnv;
        }
        $repositoryEnv = $this->composeSource . '/.env';
        if (is_file($repositoryEnv)) {
            return $repositoryEnv;
        }
        return $stackFolderEnv;
    }

    /**
     * Get the stack description.
     * @return string
     */
    public function getDescription(): string
    {
        return $this->readMetadata('description') ?? '';
    }

    /**
     * Get the custom env file path (from `envpath` file).
     *
     * A relative path is returned relative to the stack directory, the same rule
     * getEffectiveEnvFilePath() applies when running compose. The file does not
     * have to exist yet (the editor can create it).
     * @return string|null
     */
    public function getEnvFilePath(): ?string
    {
        $val = $this->getConfiguredEnvPath();
        if ($val === null || $val === '') {
            return $this->isGitStack() ? $this->gitStackDefaultEnvPath() : null;
        }
        if (Path::isAbsolutePath($val)) {
            return $val;
        }
        return $this->path . '/' . $val;
    }

    public function getCredentialId(): ?string
    {
        $value = $this->readMetadata('credential_id');
        return ($value !== null && $value !== '') ? $value : null;
    }

    /**
     * Resolve the effective env file path for this stack.
     *
     * Resolution order:
     * 1) `envpath` metadata (explicit stack setting) when it points to a
     *    readable file
     * 2) Local `.env` in compose source (direct or indirect). A git stack
     *    uses gitStackDefaultEnvPath() here instead.
     *
     * If `envpath` exists but is empty, it is treated as unset.
     * If `envpath` exists but points to a missing file, it is treated as
     * invalid and local `.env` is used as fallback when available.
     *
     * @return string|null
     */
    public function getEffectiveEnvFilePath(): ?string
    {
        $explicitEnvPath = $this->getExplicitEnvFilePath();
        if ($explicitEnvPath !== null) {
            return $explicitEnvPath;
        }

        $defaultEnvPath = $this->isGitStack() ? $this->gitStackDefaultEnvPath() : $this->composeSource . '/.env';
        return is_file($defaultEnvPath) ? $defaultEnvPath : null;
    }

    /**
     * Resolve a valid explicit envpath configured in stack metadata.
     *
     * Supports both absolute and relative paths. Relative paths are resolved
     * relative to the stack directory ($this->path).
     *
     * @return string|null
     */
    private function getExplicitEnvFilePath(): ?string
    {
        $rawEnvPath = $this->getConfiguredEnvPath();
        if ($rawEnvPath === null) {
            return null;
        }

        $rawEnvPath = trim($rawEnvPath);
        if ($rawEnvPath === '') {
            return null;
        }

        // Try as absolute path first
        if (is_file($rawEnvPath)) {
            return realpath($rawEnvPath) ?: $rawEnvPath;
        }

        // Try as relative to stack directory
        if (!Path::isAbsolutePath($rawEnvPath)) {
            $relativePath = $this->path . '/' . $rawEnvPath;
            if (is_file($relativePath)) {
                return realpath($relativePath) ?: $relativePath;
            }
        }

        composeLogger('Explicit envpath is set but not resolvable to a file; falling back to default env resolution', [
            'project' => $this->projectFolder,
            'envpath' => $rawEnvPath,
            'composeSource' => $this->composeSource,
        ], 'user', 'debug', 'stack');
        composeLogger("Ignoring invalid envpath for stack $this->projectFolder: file not found", ['envpath' => $rawEnvPath], 'user', 'warning', 'stack');
        return null;
    }

    public function getConfiguredEnvPath(): ?string
    {
        $path = $this->readMetadata('envpath');
        return $path === null && $this->identity->origin === 'dcflachs'
            ? ($this->readMetadata('envPath') ?? $this->readMetadata('envToUse'))
            : $path;
    }

    /**
     * Parse COMPOSE_FILE values from the configured env file.
     *
     * This is used to support projects that declare additional compose
     * files via COMPOSE_FILE in the env file loaded with the stack.
     *
     * @return string[]
     */
    private function getAdditionalComposeFilesFromEnv(): array
    {
        $envFilePath = $this->getEffectiveEnvFilePath();
        if ($envFilePath === null) {
            return [];
        }
        if (!is_file($envFilePath)) {
            return [];
        }

        $content = @file_get_contents($envFilePath);
        if ($content === false) {
            return [];
        }

        $files = [];
        $envDir = dirname($envFilePath);
        foreach (preg_split('/\R/', $content) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }
            if (!str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            if ($key !== 'COMPOSE_FILE') {
                continue;
            }
            $value = trim($value);
            if ($value === '') {
                continue;
            }
            foreach (self::splitComposeFileValue($value) as $entry) {
                $entry = Strings::stripQuotes(trim($entry));
                if ($entry === '') {
                    continue;
                }
                if (Path::isAbsolutePath($entry)) {
                    $files[] = $entry;
                } else {
                    $files[] = $envDir . '/' . $entry;
                }
            }
            break;
        }

        return array_values(array_unique($files));
    }

    /**
     * Parse additional compose file paths from the `extra_compose_files`
     * metadata file (one path per line; `#` comments allowed).
     *
     * Paths may be absolute or relative to the compose source folder.
     * Missing files are skipped with a warning so a stale entry cannot
     * break stack operations.
     *
     * @return string[]
     */
    /**
     * Whether a raw net.unraid.docker.icon label value is a bare local
     * filesystem path that needs a `file://` scheme added.
     *
     * cURL (used by dynamix.docker.manager's native icon resolver) can only
     * fetch a scheme-qualified URL; a bare absolute path like
     * `/mnt/user/appdata/icons/x.png` fails with "No host part in the URL".
     * Prefixing it with `file://` lets the same cURL-based resolver read it
     * directly from disk.
     *
     * @param string $value
     * @return bool
     */
    private static function isLocalIconPathNeedingScheme(string $value): bool
    {
        $value = trim($value);
        if ($value === '' || $value[0] !== '/') {
            return false;
        }
        return preg_match('#^(https?://|file://|data:)#i', $value) !== 1;
    }

    /**
     * Scan raw override YAML for services whose net.unraid.docker.icon
     * label is a bare local path needing a `file://` scheme.
     *
     * Uses the `yaml` PECL extension when available (same fallback pattern
     * used elsewhere in this class), otherwise falls back to a simple
     * indentation-based line scan of the well-known 2/4/6-space service /
     * labels / label-key structure this plugin always writes.
     *
     * @param string $overrideContent
     * @return array<string,string> Map of service name => raw icon path
     */
    private function extractLocalIconLabelsFromOverride(string $overrideContent): array
    {
        $result = [];

        if (function_exists('yaml_parse')) {
            $parsed = @yaml_parse($overrideContent);
            if (is_array($parsed) && isset($parsed['services']) && is_array($parsed['services'])) {
                foreach ($parsed['services'] as $serviceName => $serviceDef) {
                    if (!is_array($serviceDef) || !isset($serviceDef['labels']) || !is_array($serviceDef['labels'])) {
                        continue;
                    }
                    $icon = $serviceDef['labels']['net.unraid.docker.icon'] ?? null;
                    if (is_string($icon) && self::isLocalIconPathNeedingScheme($icon)) {
                        $result[(string) $serviceName] = trim($icon);
                    }
                }
                return $result;
            }
        }

        $currentService = null;
        foreach (preg_split('/\R/', $overrideContent) as $line) {
            if (preg_match('/^  ([^\s:][^:]*):\s*(?:#.*)?$/', $line, $m)) {
                $currentService = trim($m[1]);
                continue;
            }
            if ($currentService === null) {
                continue;
            }
            if (preg_match('/^      net\.unraid\.docker\.icon\s*:\s*(.*?)\s*$/', $line, $m)) {
                $value = trim($m[1]);
                if (strlen($value) >= 2 && $value[0] === $value[strlen($value) - 1] && ($value[0] === '"' || $value[0] === "'")) {
                    $value = substr($value, 1, -1);
                }
                if (self::isLocalIconPathNeedingScheme($value)) {
                    $result[$currentService] = $value;
                }
            }
        }

        return $result;
    }

    /**
     * Build (or clean up) a small transient compose override that rewrites
     * bare-local-path net.unraid.docker.icon labels to `file://` URIs.
     *
     * Docker Compose reads labels verbatim from compose.override.yaml, but
     * the native Docker tab/dashboard icon resolver only ever fetches icon
     * labels via cURL. We keep the real override.yaml (and the Labels
     * editor / file-browser field) storing clean bare paths, and only
     * inject the `file://` form as a final, highest-precedence `-f` layer
     * at command-build time — so nothing else about the stored config
     * changes.
     *
     * Computed once per request (cached on the instance) and skipped
     * entirely — no extra file write, no extra `-f` flag — when no service
     * needs normalization.
     *
     * @return string|null Path to the transient override file, or null if unneeded
     */
    private function getIconNormalizationOverridePath(): ?string
    {
        if ($this->iconNormalizeOverrideComputed) {
            return $this->iconNormalizeOverridePath;
        }
        $this->iconNormalizeOverrideComputed = true;

        $targetPath = rtrim(COMPOSE_ICON_NORMALIZE_DIR, '/') . '/' . $this->projectName . '.yaml';

        $overridePath = $this->getOverridePath();
        if ($overridePath === null || !is_file($overridePath)) {
            @unlink($targetPath);
            return null;
        }

        $content = @file_get_contents($overridePath);
        if ($content === false || trim($content) === '') {
            @unlink($targetPath);
            return null;
        }

        $iconsNeedingScheme = $this->extractLocalIconLabelsFromOverride($content);
        if (empty($iconsNeedingScheme)) {
            @unlink($targetPath);
            return null;
        }

        $yaml = "services:\n";
        foreach ($iconsNeedingScheme as $serviceName => $path) {
            $yaml .= '  ' . $serviceName . ":\n";
            $yaml .= "    labels:\n";
            $yaml .= "      net.unraid.docker.icon: 'file://" . str_replace("'", "''", $path) . "'\n";
        }

        if (!is_dir(dirname($targetPath)) && !@mkdir(dirname($targetPath), 0755, true) && !is_dir(dirname($targetPath))) {
            composeLogger("Failed to create icon-normalization directory for stack $this->projectFolder", ['dir' => dirname($targetPath)], 'user', 'warning', 'stack');
            return null;
        }
        if (@file_put_contents($targetPath, $yaml) === false) {
            composeLogger("Failed to write icon-normalization override for stack $this->projectFolder", ['path' => $targetPath], 'user', 'warning', 'stack');
            return null;
        }

        $this->iconNormalizeOverridePath = $targetPath;
        return $targetPath;
    }

    /**
     * Container names Docker accepts.
     */
    public const CONTAINER_NAME_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/';

    /**
     * Whether this stack opted in to automatic container names (`auto_container_name` file).
     */
    public function usesAutoContainerNames(): bool
    {
        return strtolower((string) $this->readMetadata('auto_container_name')) === 'true';
    }

    /**
     * Whether the plugin owns the override file Compose applies to this stack.
     *
     * True when Override File Management is Automatic and the managed override
     * is the one Compose actually reads: with default file discovery only an
     * override next to the compose file is found, and an indirect stack that
     * already has its own override uses that one instead.
     *
     * This is the single test for "the plugin may write Compose settings for
     * this stack". A fully plugin-managed ("basic") stack mode could adopt it
     * as its own definition.
     */
    public function hasPluginManagedOverride(): bool
    {
        return $this->pluginManagedOverrideBlocker() === null;
    }

    /**
     * Why the plugin does not manage the override, in words for the UI, or null if it does.
     *
     * @param bool $ignoreMode Leave out the Manual/Automatic check (the page checks the unsaved choice itself)
     */
    public function pluginManagedOverrideBlocker(bool $ignoreMode = false): ?string
    {
        if (!$ignoreMode && strtolower((string) $this->readMetadata('labels_view_mode')) === 'advanced') {
            return 'Override File Management is Manual: you own compose.override.yaml, so the plugin does not write to it. Ex. switch it to Automatic, or set container_name on each service yourself.';
        }
        $managed = $this->overrideInfo->getProjectOverridePath();
        if ($managed === null || $managed === '') {
            return 'The stack has no override file location.';
        }
        if ($this->useDefaultComposeFileDiscovery()) {
            if (!Path::refersToSamePath(dirname($managed), $this->composeSource)) {
                return 'With default compose file discovery, Compose only reads an override next to the compose file, and the plugin\'s override is in the stack folder. Ex. turn off default compose file discovery.';
            }
            return null;
        }
        if ($this->isGitStack()) {
            return null; // git stacks always apply the managed override (see getComposeFilePaths)
        }
        $effective = $this->overrideInfo->getOverridePath();
        if ($effective === null || !Path::refersToSamePath($effective, $managed)) {
            return 'Compose reads the override file next to the compose file (' . basename((string) $effective) . '), not the plugin\'s. Ex. set container_name in that file yourself.';
        }
        return null;
    }

    /**
     * Container names for services that have none: the service named like the
     * project gets the project name, every other service gets
     * `<project>-<service>`. The project name is the sanitized one the plugin
     * passes as `-p`, so it is always a valid start of a container name.
     *
     * Services that set `container_name` in the compose file are left out (that
     * name wins), and so are services with more than one replica, because
     * Compose refuses `container_name` there.
     *
     * @param array<string, mixed> $services Service definitions from the compose files, without the managed override
     * @return array<string, string> Service name => container name
     */
    public static function buildAutoContainerNames(string $projectName, array $services): array
    {
        $names = [];
        foreach ($services as $service => $definition) {
            $service = (string) $service;
            $definition = is_array($definition) ? $definition : [];
            if (self::composeSetsContainerName($definition) || self::runsReplicas($definition)) {
                continue;
            }
            $name = ($service === $projectName) ? $projectName : $projectName . '-' . $service;
            if (preg_match(self::CONTAINER_NAME_PATTERN, $name) === 1) {
                $names[$service] = $name;
            }
        }
        return $names;
    }

    /**
     * Services whose override `container_name` must go: the compose file sets
     * its own (an override would win over it, see Docker's merge rules), or the
     * service runs more than one replica (Compose refuses the name).
     *
     * @param array<string, mixed> $services Service definitions from the compose files, without the managed override
     * @return string[]
     */
    public static function containerNamesToDrop(array $services): array
    {
        $drop = [];
        foreach ($services as $service => $definition) {
            $definition = is_array($definition) ? $definition : [];
            if (self::composeSetsContainerName($definition) || self::runsReplicas($definition)) {
                $drop[] = (string) $service;
            }
        }
        return $drop;
    }

    /** @param array<string, mixed> $definition */
    private static function composeSetsContainerName(array $definition): bool
    {
        return isset($definition['container_name']) && (string) $definition['container_name'] !== '';
    }

    /** @param array<string, mixed> $definition */
    private static function runsReplicas(array $definition): bool
    {
        $deploy = is_array($definition['deploy'] ?? null) ? $definition['deploy'] : [];
        return (int) ($definition['scale'] ?? ($deploy['replicas'] ?? 1)) > 1;
    }

    /**
     * Write automatic container names into the plugin-managed override.
     *
     * Runs before `up` and `update`. A name is written
     * once, for a service that has none, and is then a normal override value
     * the user sees and can edit in the Labels tab. It is never rewritten, so
     * renaming the stack or its folder does not rename containers on the next
     * `up` (see #112 and #183 for what a silent rename can cost).
     *
     * @return array{changed: bool, set: string[], removed: string[], skipped: string[], error?: string}
     */
    public function syncAutoContainerNames(): array
    {
        $result = ['changed' => false, 'set' => [], 'removed' => [], 'skipped' => []];
        if (!$this->usesAutoContainerNames() || !$this->hasPluginManagedOverride()) {
            return $result;
        }
        $path = (string) $this->overrideInfo->getProjectOverridePath();
        try {
            $services = $this->getServiceDefinitionsWithoutManagedOverride();
            $set = self::buildAutoContainerNames($this->projectName, $services);
            $drop = self::containerNamesToDrop($services);
            if ($set === [] && $drop === []) {
                return $result;
            }
            require_once __DIR__ . '/StackSourceEditor.php';
            $written = StackSourceEditor::withFileLocks([$path], function () use ($path, $set, $drop): array {
                $current = StackSourceEditor::read($path);
                $edit = applyOverrideContainerNames($current['content'], $set, $drop);
                if ($edit['changed']) {
                    StackSourceEditor::write($path, $edit['content']);
                    if (!$current['exists']) {
                        $this->identity->registerComposeFile($this->path, $path);
                    }
                }
                return $edit;
            });
        } catch (\Throwable $e) {
            composeLogger("Automatic container names not written for stack $this->projectFolder: " . $e->getMessage(), null, 'user', 'warning', 'stack');
            return $result + ['error' => $e->getMessage()];
        }
        if ($written['changed']) {
            composeLogger(
                "Automatic container names for stack $this->projectFolder written to " . basename($path),
                ['set' => $written['set'], 'removed' => $written['removed']],
                'user',
                'info',
                'override'
            );
        }
        if ($written['skipped'] !== []) {
            composeLogger("Automatic container names skipped for " . implode(', ', $written['skipped']) . ": the override is not laid out the way the plugin writes it (flow style or other indentation)", null, 'user', 'warning', 'override');
        }
        return [
            'changed' => $written['changed'],
            'set' => $written['set'],
            'removed' => $written['removed'],
            'skipped' => $written['skipped'],
        ];
    }

    /**
     * Service definitions from the compose files, leaving out the managed
     * override and the icon layer, with every profile, as `docker compose
     * config` resolves them (variables from the env file included).
     *
     * @return array<string, mixed>
     */
    private function getServiceDefinitionsWithoutManagedOverride(): array
    {
        $args = $this->buildComposeArgs();
        require_once __DIR__ . '/ProcessRunner.php';
        $command = ['docker', 'compose'];
        foreach ($this->getComposeFilePathsWithoutManagedOverride() as $file) {
            array_push($command, '-f', $file);
        }
        if (isset($args['envFilePath'])) {
            array_push($command, '--env-file', $args['envFilePath']);
        }
        array_push($command, '-p', $args['projectName'], '--profile', '*', 'config', '--no-consistency', '--format', 'json');
        $run = ProcessRunner::run($command, $args['projectDirectory'], getenv(), 60);
        if (!$run->succeeded()) {
            throw new RuntimeException('Unable to read the compose services: ' . $run->errorSummary());
        }
        $config = json_decode($run->stdout, true);
        if (!is_array($config) || !is_array($config['services'] ?? null)) {
            throw new RuntimeException('Compose returned no services.');
        }
        return $config['services'];
    }

    private function getExtraComposeFiles(): array
    {
        $raw = $this->readMetadata('extra_compose_files');
        if ($raw === null || $raw === '') {
            return [];
        }

        $files = [];
        foreach (preg_split('/\R/', $raw) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $path = Path::isAbsolutePath($line) ? $line : $this->composeSource . '/' . $line;
            if (!is_file($path)) {
                composeLogger("Ignoring missing extra compose file for stack $this->projectFolder", ['path' => $path], 'user', 'warning', 'stack');
                continue;
            }
            $files[] = $path;
        }

        return $files;
    }

    /**
     * Normalize compose file paths for deduplication.
     *
     * @return string
     */
    private function normalizeComposeFilePath(string $path): string
    {
        // Normalize equivalent paths to avoid duplicate compose file entries
        // when the same file is referenced via slightly different paths.
        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }
        return rtrim($path, '/\\');
    }

    /**
     * Split a COMPOSE_FILE env value into individual file paths.
     *
     * This preserves quoted segments so values like
     * `"compose.debug.yaml":compose.extra.yaml` are parsed correctly.
     *
     * @param string $value
     * @return string[]
     */
    private static function splitComposeFileValue(string $value): array
    {
        $entries = [];
        $current = '';
        $quote = null;
        $length = strlen($value);

        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            if ($quote === null && ($char === '"' || $char === "'")) {
                $quote = $char;
                $current .= $char;
                continue;
            }
            if ($quote !== null && $char === $quote) {
                $quote = null;
                $current .= $char;
                continue;
            }
            if ($quote === null && $char === PATH_SEPARATOR) {
                $entries[] = $current;
                $current = '';
                continue;
            }
            $current .= $char;
        }

        $entries[] = $current;
        return $entries;
    }

    /**
     * Compose files that are directly editable in the stack editor: every
     * existing file that contributes to the compose command, in `-f` order
     * (main compose file, override file, COMPOSE_FILE env entries, and
     * `extra_compose_files` metadata).
     *
     * @return string[]
     */
    public function getEditableComposeFiles(): array
    {
        $files = [];
        foreach ($this->getComposeFilePaths() as $path) {
            if (!is_file($path)) {
                continue;
            }
            $files[] = $path;
        }
        return $files;
    }

    public function getSourceFilePaths(): array
    {
        $paths = $this->getComposeFilePaths(false);
        $paths[] = $this->getEffectiveEnvFilePath() ?? ($this->getEnvFilePath() ?? $this->composeSource . '/.env');
        $paths[] = $this->getPreferredOverridePath();
        $paths[] = $this->overrideInfo->getProjectOverridePath();
        return array_values(array_unique(array_filter($paths, 'is_string')));
    }

    private function getComposeFilePaths(bool $includeDerived = true): array
    {
        if ($this->inputMigrationError !== null) {
            return array_values(array_filter($this->legacyComposeCandidates, 'is_file'));
        }
        $legacyFiles = $this->getLegacyComposeFilePaths();
        if ($legacyFiles !== null) {
            foreach ($this->getExtraComposeFiles() as $extraFile) {
                if (!in_array($extraFile, $legacyFiles, true)) {
                    $legacyFiles[] = $extraFile;
                }
            }
            // Explicitly saved overrides are registered into the frozen list
            // itself (see registerComposeFile()); this only adds the
            // generated icon-normalization layer, which is derived content
            // rather than a Compose input and so is never part of that list.
            $iconNormalizePath = $includeDerived ? $this->getIconNormalizationOverridePath() : null;
            if ($iconNormalizePath !== null && !in_array($iconNormalizePath, $legacyFiles, true)) {
                $legacyFiles[] = $iconNormalizePath;
            }
            return $legacyFiles;
        }
        $paths = [];
        $mainComposeFile = $this->composeFilePath ?? ($this->composeSource . '/' . COMPOSE_FILE_NAMES[0]);
        $paths[] = $mainComposeFile;

        if ($this->isGitStack()) {
            // Git stacks apply both overrides: the repository's own (if it has
            // one), then the plugin-managed one from the stack folder, so a
            // repository override never hides the plugin's labels. Missing
            // files are left out rather than passed to compose.
            $repoOverride = $this->overrideInfo->indirectOverride;
            if ($repoOverride !== null && is_file($repoOverride)) {
                $paths[] = $repoOverride;
            }
            $managedOverride = $this->overrideInfo->getProjectOverridePath();
            if ($managedOverride !== null && is_file($managedOverride)) {
                $paths[] = $managedOverride;
            }
        } else {
            $overridePath = $this->getOverridePath();
            // Keep the preferred path available through getOverridePath() for
            // editor/write operations, but only pass an existing optional
            // override to Compose. Missing overrides are normal for older and
            // manually created stacks.
            if ($overridePath !== null && is_file($overridePath)) {
                $paths[] = $overridePath;
            }
        }

        foreach ($this->getAdditionalComposeFilesFromEnv() as $extraFile) {
            $paths[] = $extraFile;
        }

        foreach ($this->getExtraComposeFiles() as $extraFile) {
            $paths[] = $extraFile;
        }

        // Last (highest precedence) so it can safely override just the icon
        // label without disturbing anything else the user/other files set.
        $iconNormalizePath = $includeDerived ? $this->getIconNormalizationOverridePath() : null;
        if ($iconNormalizePath !== null) {
            $paths[] = $iconNormalizePath;
        }

        $normalized = [];
        $unique = [];
        foreach ($paths as $path) {
            $key = $this->normalizeComposeFilePath($path);
            if ($key !== '' && !isset($unique[$key])) {
                $unique[$key] = true;
                $normalized[] = $path;
            }
        }

        return $normalized;
    }

    private function getLegacyComposeFilePaths(): ?array
    {
        if ($this->identity->origin !== 'dcflachs' || $this->isGitStack()
            || $this->readMetadata('compose_input_mode') === 'plus') {
            return null;
        }
        $files = [];
        if ($this->isIndirect) {
            if (!is_dir($this->composeSource)) {
                return [];
            }
            $directory = @opendir($this->composeSource);
            if ($directory === false) {
                return [];
            }
            try {
                while (($entry = readdir($directory)) !== false) {
                    $path = $this->composeSource . '/' . $entry;
                    if (fnmatch('*compose*.yml', $entry) && is_file($path) && !is_link($path)) {
                        $files[] = $path;
                    }
                }
            } finally {
                closedir($directory);
            }
        } elseif (is_file($this->path . '/docker-compose.yml')) {
            $files[] = $this->path . '/docker-compose.yml';
        } elseif (is_file($this->path . '/compose.yml')) {
            $files[] = $this->path . '/compose.yml';
        }
        $override = $this->path . '/docker-compose.override.yml';
        if ($files !== [] && is_file($override) && !in_array($override, $files, true)) {
            $files[] = $override;
        }
        if ($files === [] && $this->invalidIndirectPath !== null) {
            return [];
        }
        $this->legacyComposeCandidates = $files;
        return $this->identity->resolveLegacyComposeFiles($this->path, $files);
    }

    /**
     * Whether this stack should rely on Docker Compose default file discovery.
     *
     * When enabled, commands omit explicit `-f` flags and run with the stack
     * compose source as project directory so Docker Compose can discover
     * `compose.yaml`/`compose.override.yaml` and honor COMPOSE_FILE from `.env`.
     *
     * @return bool
     */
    public function useDefaultComposeFileDiscovery(): bool
    {
        // A git stack always names its files: discovery could pick up files from the wrong folder.
        if ($this->isGitStack()) {
            return false;
        }
        $raw = $this->readMetadata('use_default_compose_files');
        if ($raw === null) {
            return false;
        }

        if (strtolower(trim($raw)) !== 'true') {
            return false;
        }

        // Default discovery is disabled only when explicit env or indirect-file mode is set.
        return !$this->hasManualComposePathOverrides();
    }

    /**
     * Determine whether this stack has manual settings that require explicit mode.
     *
    * Explicit env-path, extra compose files, and indirect-file selections are
    * treated as explicit-mode signals, so default file discovery is bypassed.
     *
     * @return bool
     */
    private function hasManualComposePathOverrides(): bool
    {
        $configuredEnvPath = $this->readMetadata('envpath');
        if ($configuredEnvPath !== null && trim($configuredEnvPath) !== '') {
            return true;
        }

        $extraComposeFiles = $this->readMetadata('extra_compose_files');
        if ($extraComposeFiles !== null && $extraComposeFiles !== '') {
            return true;
        }

        return $this->indirectMode === 'file';
    }

    /**
     * Build the `-f` flags for all compose file paths used by this stack.
     *
     * @return string
     */
    private function buildComposeFileFlags(): string
    {
        if ($this->useDefaultComposeFileDiscovery()) {
            return '--project-directory ' . escapeshellarg($this->composeSource);
        }

        $flags = [];
        foreach ($this->getComposeFilePaths() as $filePath) {
            if (is_file($filePath)) {
                $flags[] = '-f ' . escapeshellarg($filePath);
            }
        }
        return implode(' ', $flags);
    }

    /**
     * Get the env-file argument for the current stack, if configured.
     *
     * @return string
     */
    private function buildEnvFileFlag(): string
    {
        if ($this->useDefaultComposeFileDiscovery()) {
            $explicitEnvPath = $this->getExplicitEnvFilePath();
            $defaultEnvPath = $this->composeSource . '/.env';

            if ($explicitEnvPath !== null && !Path::refersToSamePath($explicitEnvPath, $defaultEnvPath)) {
                return '--env-file ' . escapeshellarg($explicitEnvPath);
            }

            return '';
        }

        $envPath = $this->getEffectiveEnvFilePath();
        if ($envPath !== null && is_file($envPath)) {
            return '--env-file ' . escapeshellarg($envPath);
        }
        return '';
    }

    /**
     * Get the icon URL (from `icon_url` file), validated.
     * @return string|null
     */
    public function getIconUrl(): ?string
    {
        $url = $this->readMetadata('icon_url');
        if ($url === null) {
            return null;
        }
        // Accept http(s) URLs
        if (
            filter_var($url, FILTER_VALIDATE_URL)
            && (strpos($url, 'http://') === 0 || strpos($url, 'https://') === 0)
        ) {
            return $url;
        }
        // Accept image data URLs used by custom inline SVG/PNG icons
        if (preg_match('/^data:image\/[a-z0-9.+-]+(?:;[a-z0-9.+-]+=[^;,]+)*(?:;base64)?,.+$/i', $url) === 1) {
            return $url;
        }
        // Accept local server paths under allowed prefixes
        if (
            strpos($url, '/') === 0
            && strpos($url, '..') === false
            && (strpos($url, '/mnt/') === 0 || strpos($url, '/boot/config/plugins/compose.manager/projects/') === 0)
        ) {
            return $url;
        }
        return null;
    }

    /**
     * Get the stack-level WebUI URL (from `webui_url` file), validated.
     * @return string|null
     */
    public function getWebUIUrl(): ?string
    {
        $url = $this->readMetadata('webui_url');
        if ($url !== null && isValidWebuiUrl($url)) {
            return $url;
        }
        return null;
    }

    /**
     * Get default profiles (from `default_profile` file), comma-split.
     * @return string[]
     */
    public function getDefaultProfiles(): array
    {
        $raw = $this->readMetadata('default_profile');
        if ($raw === null || $raw === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    /**
     * Get the profiles selected by the last start or Git deployment.
     *
     * Reads the `running_profiles` metadata file written by compose.sh on
     * successful `up` or Git deployment operations. Scoped updates leave it unchanged.
     *
     * @return string[]
     */
    public function getRunningProfiles(): array
    {
        $raw = $this->readMetadata('running_profiles');
        if ($raw === null || $raw === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    /**
     * Get autostart flag (from `autostart` file).
     * @return bool
     */
    public function getAutostart(): bool
    {
        $val = $this->readMetadata('autostart');
        return ($val !== null && strpos($val, 'true') !== false);
    }

    /**
     * Get the started_at timestamp (from `started_at` file).
     * @return string|null
     */
    public function getStartedAt(): ?string
    {
        $val = $this->readMetadata('started_at');
        return ($val !== null && $val !== '') ? $val : null;
    }

    /**
     * Get available profiles (from `profiles` JSON metadata cache).
     *
     * Returns cached profiles if the metadata file is newer than the compose
     * file.  When the cache is missing or stale, delegates to
     * `docker compose config --profiles` and writes the result back.
     *
     * @return string[]
     */
    public function getProfiles(): array
    {
        $raw = $this->readMetadata('profiles');
        if ($raw !== null && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && !$this->isProfilesCacheStale()) {
                return $decoded;
            }
        }

        return $this->extractProfilesFromCompose();
    }

    /**
     * Check whether the cached profiles metadata file is stale.
     *
     * Compares filemtime of the profiles metadata file against compose inputs
     * that can affect profile resolution (compose, override, env-file).
     * Returns true when any input is newer than the cache or when the cache
     * file does not exist.
     *
     * @return bool
     */
    private function isProfilesCacheStale(): bool
    {
        $profilesFile = $this->path . '/profiles';
        if (!is_file($profilesFile)) {
            return true;
        }

        $cacheMtime = filemtime($profilesFile);

        if ($this->composeFilePath === null || !is_file($this->composeFilePath)) {
            return false;
        }

        if (filemtime($this->composeFilePath) > $cacheMtime) {
            return true;
        }

        $overridePath = $this->getOverridePath();
        if ($overridePath !== null && is_file($overridePath) && filemtime($overridePath) > $cacheMtime) {
            return true;
        }

        if ($this->isRepositoryOverrideNewerThan($cacheMtime)) {
            return true;
        }

        $envFilePath = $this->getEffectiveEnvFilePath();
        if ($envFilePath !== null && is_file($envFilePath) && filemtime($envFilePath) > $cacheMtime) {
            return true;
        }

        return false;
    }

    /**
     * Extract available profiles via `docker compose config --profiles`.
     *
     * Mirrors the approach used by {@see getDefinedServices()}.  On success
     * the result, even an empty one, is written back to the profiles metadata
     * file so subsequent reads hit the fast-path cache.
     *
     * @return string[]
     */
    private function extractProfilesFromCompose(): array
    {
        if ($this->composeFilePath === null || !is_file($this->composeFilePath)) {
            return [];
        }

        $cmd = "docker compose " . $this->buildComposeFileFlags();
        $envFlag = $this->buildEnvFileFlag();
        if ($envFlag !== '') {
            $cmd .= " " . $envFlag;
        }
        $cmd .= " config --profiles 2>/dev/null";

        $output = [];
        $exitCode = 0;
        exec($cmd, $output, $exitCode);
        if ($exitCode !== 0) {
            // Compose could not read the stack (a broken compose file, say): nothing is
            // cached, so the next read asks again once it is fixed.
            return [];
        }

        $profiles = array_values(array_filter(
            array_map('trim', $output),
            fn(string $p): bool => $p !== ''
        ));

        // Write-through: persist so future reads hit the cache. An empty list is cached
        // too: most stacks have no profiles, and asking compose again costs about 0.1 s
        // per stack on every load of the stack list.
        $this->writeMetadata('profiles', json_encode($profiles));

        return $profiles;
    }

    // ---------------------------------------------------------------
    // Derived helpers
    // ---------------------------------------------------------------

    /**
     * Get the OverrideInfo for this stack.
     * @return OverrideInfo
     */
    public function getOverrideInfo(): OverrideInfo
    {
        return $this->overrideInfo;
    }

    /**
     * Get the effective override file path (delegates to OverrideInfo).
     * @return string|null
     */
    public function getOverridePath(): ?string
    {
        if ($this->isGitStack()) {
            // The repository's own override is applied too (see
            // getComposeFilePaths), but the one the plugin reads and manages
            // is in the stack folder.
            return $this->overrideInfo->getProjectOverridePath();
        }
        return $this->overrideInfo->getOverridePath();
    }

    /**
     * Whether a git stack's repository override changed after a cache was written.
     *
     * getOverridePath() returns the managed override for a git stack, so the
     * cache staleness checks compare that one; the repository's own override
     * is a compose input too (see getComposeFilePaths). Always false for other stacks.
     *
     * A checkout that removes the override leaves no file to compare, so its
     * folder's modification time stands in: removing a file updates it.
     */
    private function isRepositoryOverrideNewerThan(int|false $cacheMtime): bool
    {
        if (!$this->isGitStack()) {
            return false;
        }
        $repoOverride = $this->overrideInfo->indirectOverride;
        if ($repoOverride === null) {
            return false;
        }
        if (is_file($repoOverride)) {
            return filemtime($repoOverride) > $cacheMtime;
        }
        $folder = dirname($repoOverride);
        clearstatcache(true, $folder);
        return is_dir($folder) && filemtime($folder) > $cacheMtime;
    }

    /**
     * Get the path where a new override template should be created.
     *
     * Uses the indirect target when the stack is indirect, otherwise the
     * project override path. A git stack always uses the project override.
     *
     * @return string|null
     */
    public function getPreferredOverridePath(): ?string
    {
        // Never create or save an override inside a git stack's clone.
        if ($this->isGitStack()) {
            return $this->overrideInfo->getProjectOverridePath();
        }
        if (!$this->isIndirect || $this->indirectPath === null || $this->indirectPath === '') {
            return $this->overrideInfo->getProjectOverridePath();
        }

        if ($this->indirectMode === 'file') {
            $targetDir = dirname($this->indirectPath);
            $targetName = OverrideInfo::buildComputedNameForPath($this->indirectPath);
            return rtrim($targetDir, '/') . '/' . $targetName;
        }

        return rtrim($this->indirectPath, '/') . '/' . $this->overrideInfo->computedName;
    }

    /**
     * Get the list of services defined in the main compose file.
     *
     * Returns cached services from the `services` metadata file when the
     * compose (and override) files have not changed since the cache was
     * written.  On a cache miss delegates to `docker compose config
     * --services` and persists the result for future calls.
     *
     * @return string[] List of service names
     */
    public function getDefinedServices(): array
    {
        if ($this->composeFilePath === null || !is_file($this->composeFilePath)) {
            return [];
        }

        // Persistent file cache – use when fresh
        $raw = $this->readMetadata('services');
        if ($raw !== null && $raw !== '' && !$this->isServicesCacheStale()) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return $this->extractServicesFromCompose();
    }

    /**
     * Check whether the cached `services` metadata file is stale.
     *
     * Compares filemtime of the cache file against the compose file (and
     * override file when present).  Returns true when either source file
     * is newer than the cache or when the cache file does not exist.
     *
     * @return bool
     */
    private function isServicesCacheStale(): bool
    {
        $cacheFile = $this->path . '/services';
        if (!is_file($cacheFile)) {
            return true;
        }

        // Invalidate legacy cache entries created before all-profile service
        // extraction was introduced.
        $modeRaw = $this->readMetadata('services_cache_mode');
        if (!is_string($modeRaw) || trim($modeRaw) !== self::SERVICES_CACHE_MODE) {
            return true;
        }

        $cacheMtime = filemtime($cacheFile);

        if ($this->composeFilePath !== null && is_file($this->composeFilePath)) {
            if (filemtime($this->composeFilePath) > $cacheMtime) {
                return true;
            }
        }

        $overridePath = $this->getOverridePath();
        if ($overridePath !== null && is_file($overridePath)) {
            if (filemtime($overridePath) > $cacheMtime) {
                return true;
            }
        }

        if ($this->isRepositoryOverrideNewerThan($cacheMtime)) {
            return true;
        }

        return false;
    }

    /**
     * Run `docker compose config --services` and persist the result.
     *
     * On success the service list is written to the `services` metadata
     * file so subsequent calls hit the fast-path file cache.
     *
     * @return string[]
     */
    private function extractServicesFromCompose(): array
    {
        if ($this->composeFilePath === null || !is_file($this->composeFilePath)) {
            return [];
        }

        $cmd = "docker compose " . $this->buildComposeFileFlags();
        $envFlag = $this->buildEnvFileFlag();
        if ($envFlag !== '') {
            $cmd .= " " . $envFlag;
        }
        // Include all profile-scoped services so stack totals reflect the
        // full compose definition, not only default-profile services.
        $cmd .= " --profile '*' config --services 2>/dev/null";

        $output = shell_exec($cmd);
        if (!is_string($output) || trim($output) === '') {
            return [];
        }

        $services = array_values(array_filter(
            array_map('trim', explode("\n", trim($output))),
            fn(string $s): bool => $s !== ''
        ));

        // Write-through: persist so future reads hit the cache.
        $this->writeMetadata('services', json_encode($services));
        $this->writeMetadata('services_cache_mode', self::SERVICES_CACHE_MODE);

        return $services;
    }

    /**
     * Prune orphaned services from the override file.
     *
     * Resolves valid services from the main compose file (without override),
     * then delegates to OverrideInfo::pruneOrphanServices().
     *
     * @return array{changed: bool, removed: string[], before?: string, after?: string}
     *     When changed: before is the content the prune read, after the content it wrote.
     */
    public function pruneOrphanOverrideServices(): array
    {
        $validServices = $this->getMainFileServices();
        if (empty($validServices)) {
            return ['changed' => false, 'removed' => []];
        }
        return $this->overrideInfo->pruneOrphanServices($validServices);
    }

    /**
     * Get the list of services defined in the main compose file only (without override).
     *
     * Used internally by pruneOrphanOverrideServices() to determine which services
     * are valid. Excludes the override file so orphaned override services are not
     * counted as valid, but enables all profiles so profile-tagged services remain
     * valid targets for Unraid label metadata stored in the override file.
     *
     * External callers should typically use getDefinedServices() which includes
     * the override file for a complete picture.
     *
     * @return string[] List of service names
     */
    private function getMainFileServices(): array
    {
        if ($this->composeFilePath === null || !is_file($this->composeFilePath)) {
            return [];
        }

        $cmd = "docker compose " . $this->buildComposeFileFlagsWithoutManagedOverride();
        $envFlag = $this->buildEnvFileFlag();
        if ($envFlag !== '') {
            $cmd .= " " . $envFlag;
        }
        $cmd .= " --profile '*' config --services 2>/dev/null";

        $output = shell_exec($cmd);
        if (!is_string($output) || trim($output) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode("\n", trim($output))), function ($service) {
            return $service !== '';
        }));
    }

    /**
     * The -f flags for this stack, leaving out the plugin-managed override and
     * the icon override generated from it.
     *
     * Both files hold only labels. An entry for a service the compose file no
     * longer has defines a service with no image, and compose refuses the
     * whole project over it ("has neither an image nor a build context"), so
     * they must be left out when asking which services are valid.
     *
     * With default file discovery, compose would find the managed override by
     * itself: it sits next to the compose file under the override name
     * compose looks for. So the files are named with -f in that mode too,
     * from the same project directory compose would use.
     *
     * @return string
     */
    private function buildComposeFileFlagsWithoutManagedOverride(): string
    {
        $flags = [];
        if ($this->useDefaultComposeFileDiscovery()) {
            $flags[] = '--project-directory ' . escapeshellarg($this->composeSource);
        }
        foreach ($this->getComposeFilePathsWithoutManagedOverride() as $filePath) {
            $flags[] = '-f ' . escapeshellarg($filePath);
        }
        return implode(' ', $flags);
    }

    /**
     * The existing compose files of this stack, leaving out the plugin-managed
     * override and the icon override generated from it.
     *
     * @return string[]
     */
    private function getComposeFilePathsWithoutManagedOverride(): array
    {
        $leftOut = [];
        foreach ([$this->overrideInfo->getProjectOverridePath(), $this->getIconNormalizationOverridePath()] as $path) {
            if ($path !== null) {
                $leftOut[$this->normalizeComposeFilePath($path)] = true;
            }
        }

        $paths = [];
        foreach ($this->getComposeFilePaths() as $filePath) {
            if (isset($leftOut[$this->normalizeComposeFilePath($filePath)])) {
                continue;
            }
            if (is_file($filePath)) {
                $paths[] = $filePath;
            }
        }
        return $paths;
    }

    /**
     * Build the common compose CLI arguments for this stack.
     *
     * Returns the project name, file flags, env-file flag, and additional
     * metadata needed by callers.
     *
     * @return array{
     *   projectName: string,
     *   files: string,
     *   envFile: string,
        *   projectDirectory: string,
        *   useDefaultFileDiscovery: bool,
     *   envFilePath?: string,
        *   filePaths: string[],
        *   fileList: string
     * }
     */
    public function buildComposeArgs(): array
    {
        if ($this->inputMigrationError !== null) {
            throw new \RuntimeException($this->inputMigrationError);
        }
        if ($this->identity->origin === 'dcflachs') {
            $envPath = $this->getConfiguredEnvPath();
            if ($envPath !== null && trim($envPath) !== '' && $this->getExplicitEnvFilePath() === null) {
                throw new \RuntimeException('The imported stack env file is unavailable. Restore it before running any action.');
            }
            if (($this->readMetadata('indirect') !== null && !$this->isIndirect)
                || $this->invalidIndirectPath !== null || $this->getComposeFilePaths() === []) {
                throw new \RuntimeException('The imported stack Compose source is unavailable. Restore it before running any action.');
            }
        }
        $useDefaultDiscovery = $this->useDefaultComposeFileDiscovery();
        $files = $this->buildComposeFileFlags();
        $envFile = $this->buildEnvFileFlag();
        $envPath = $this->getEffectiveEnvFilePath();

        if ($useDefaultDiscovery) {
            $explicitEnvPath = $this->getExplicitEnvFilePath();
            $defaultEnvPath = $this->composeSource . '/.env';

            if ($explicitEnvPath === null || Path::refersToSamePath($explicitEnvPath, $defaultEnvPath)) {
                $envPath = null;
            } else {
                $envPath = $explicitEnvPath;
            }
        }

        $result = [
            'projectName' => $this->projectName,
            'files' => $files,
            'envFile' => $envFile,
            'projectDirectory' => $this->composeSource,
            'useDefaultFileDiscovery' => $useDefaultDiscovery,
        ];
        if ($envPath !== null) {
            $result['envFilePath'] = $envPath;
        }
        $result['filePaths'] = $useDefaultDiscovery ? [] : $this->getComposeFilePaths();
        $result['fileList'] = $this->buildComposeFileList();

        return $result;
    }

    /**
     * Build a PATH_SEPARATOR-delimited list of compose file paths for shell environment use.
     *
     * @return string
     */
    public function buildComposeFileList(): string
    {
        if ($this->inputMigrationError !== null) {
            throw new \RuntimeException($this->inputMigrationError);
        }
        if ($this->useDefaultComposeFileDiscovery()) {
            return '';
        }

        $filePaths = $this->getComposeFilePaths();
        $filePaths = array_filter($filePaths, static fn(string $value): bool => $value !== '');
        $filePaths = array_map('trim', $filePaths);

        return implode(PATH_SEPARATOR, $filePaths);
    }

    /**
     * Check if any service in the stack has a build configuration.
     *
     * Returns a cached result from the `has_build` metadata file when the
     * compose (and override) files have not changed since the cache was
     * written.  On a cache miss the method falls back to
     * `docker compose config` and persists the result for future calls.
     *
     * @return bool True if any service has a build configuration
     */
    public function hasBuildConfig(): bool
    {
        // In-memory cache (same request)
        if (array_key_exists('has_build', $this->metadataCache)) {
            return (bool) $this->metadataCache['has_build'];
        }

        // Persistent file cache – use when fresh
        $raw = $this->readMetadata('has_build');
        if ($raw !== null && $raw !== '' && !$this->isHasBuildCacheStale()) {
            $val = ($raw === '1');
            $this->metadataCache['has_build'] = $val;
            return $val;
        }

        return $this->extractHasBuildFromCompose();
    }

    /**
     * Resolved build sections for services that build locally, including
     * services behind profiles (hasBuildConfig() only sees default ones).
     * Services Compose never pulls (pull_policy never or build) are included
     * with their pullPolicy, and a null build when they do not build.
     *
     * @return array<string, array{build: ?array<string, mixed>, image: ?string, platform?: string, pullPolicy?: string}> Keyed by service name
     */
    public function getBuildConfigs(): array
    {
        $args = $this->buildComposeArgs();
        require_once __DIR__ . '/ProcessRunner.php';
        $command = ['docker', 'compose'];
        foreach ($args['filePaths'] as $file) {
            array_push($command, '-f', $file);
        }
        if (isset($args['envFilePath'])) {
            array_push($command, '--env-file', $args['envFilePath']);
        }
        // Mutually exclusive profiles can share container names; this inspects
        // build metadata, not the validity of deploying every profile together.
        array_push($command, '-p', $args['projectName'], '--profile', '*', 'config', '--no-consistency', '--format', 'json');
        $result = ProcessRunner::run($command, $args['projectDirectory'], getenv(), 60);
        if (!$result->succeeded()) {
            throw new RuntimeException("Unable to resolve build configuration for {$this->projectFolder}: " . $result->errorSummary());
        }
        try {
            $config = json_decode($result->stdout, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("Invalid Compose configuration for {$this->projectFolder}.", 0, $e);
        }
        if (!is_array($config) || !is_array($config['services'] ?? null)) {
            throw new RuntimeException("Missing Compose services configuration for {$this->projectFolder}.");
        }
        $builds = [];
        foreach ($config['services'] as $service => $definition) {
            if (!is_array($definition)) {
                continue;
            }
            $build = is_array($definition['build'] ?? null) ? $definition['build'] : null;
            $pullPolicy = in_array($definition['pull_policy'] ?? null, ['never', 'build'], true) ? $definition['pull_policy'] : null;
            if ($build === null && $pullPolicy === null) {
                continue;
            }
            $image = trim((string) ($definition['image'] ?? ''));
            $builds[(string) $service] = ['build' => $build, 'image' => $image !== '' ? $image : null];
            if (is_string($definition['platform'] ?? null) && $definition['platform'] !== '') {
                $builds[(string) $service]['platform'] = $definition['platform'];
            }
            if ($pullPolicy !== null) {
                $builds[(string) $service]['pullPolicy'] = $pullPolicy;
            }
        }
        return $builds;
    }

    /**
     * Check whether the cached `has_build` metadata file is stale.
     *
     * Compares filemtime of the cache file against the compose file (and
     * override file when present).  Returns true when either source file
     * is newer than the cache or when the cache file does not exist.
     *
     * @return bool
     */
    private function isHasBuildCacheStale(): bool
    {
        $cacheFile = $this->path . '/has_build';
        if (!is_file($cacheFile)) {
            return true;
        }
        $cacheMtime = filemtime($cacheFile);

        if ($this->composeFilePath !== null && is_file($this->composeFilePath)) {
            if (filemtime($this->composeFilePath) > $cacheMtime) {
                return true;
            }
        }

        $overridePath = $this->getOverridePath();
        if ($overridePath !== null && is_file($overridePath)) {
            if (filemtime($overridePath) > $cacheMtime) {
                return true;
            }
        }

        if ($this->isRepositoryOverrideNewerThan($cacheMtime)) {
            return true;
        }

        return false;
    }

    /**
     * Run `docker compose config` and check for build directives.
     *
     * On success the result is written to the `has_build` metadata file so
     * subsequent calls hit the fast-path file cache.
     *
     * @return bool
     */
    private function extractHasBuildFromCompose(): bool
    {
        if ($this->composeFilePath === null || !is_file($this->composeFilePath)) {
            $this->metadataCache['has_build'] = false;
            return false;
        }

        $cmd = "docker compose " . $this->buildComposeFileFlags();
        $envFlag = $this->buildEnvFileFlag();
        if ($envFlag !== '') {
            $cmd .= " " . $envFlag;
        }
        $cmd .= " config 2>/dev/null";

        $output = shell_exec($cmd);
        if (!is_string($output) || trim($output) === '') {
            $this->metadataCache['has_build'] = false;
            return false;
        }

        $hasBuild = preg_match('/^\s+build:/m', $output) === 1;

        // Persist so future reads hit the cache
        $this->writeMetadata('has_build', $hasBuild ? '1' : '0');
        $this->metadataCache['has_build'] = $hasBuild;
        return $hasBuild;
    }

    // ---------------------------------------------------------------
    // Internal helpers
    // ---------------------------------------------------------------
    /**
     * Read a metadata file from the stack directory (lazy, cached).
     *
     * @param string $filename Metadata filename (e.g. 'name', 'envpath')
     * @param bool $forceRefresh If true, bypass cache and re-read from disk
     * @return string|null Trimmed file contents, or null if file doesn't exist
     */
    private function readMetadata(string $filename, bool $forceRefresh = false): ?string
    {
        if (!$forceRefresh && array_key_exists($filename, $this->metadataCache)) {
            return $this->metadataCache[$filename];
        }

        $filePath = $this->path . '/' . $filename;
        if (is_file($filePath)) {
            $content = @file_get_contents($filePath);
            $this->metadataCache[$filename] = ($content !== false) ? trim($content) : null;
        } else {
            $this->metadataCache[$filename] = null;
        }

        return $this->metadataCache[$filename];
    }

    /** Write a metadata file to the stack directory and update cache.
     *
     * @param string $filename Metadata filename (e.g. 'name', 'envpath')
     * @param string $content Content to write to the file
     * @return bool True on success, false on failure
     */
    private function writeMetadata(string $filename, string $content): bool
    {
        $content = trim($content);
        $result = @file_put_contents($this->path . '/' . $filename, $content) !== false;
        if ($result) {
            $this->metadataCache[$filename] = $content;
        }
        return $result;
    }

    /** 
     * Set the path to $composeRoot/$project.
     * 
     * @return void
     */
    private function setPath(): void
    {
        $this->path = $this->composeRoot . '/' . $this->projectFolder;
    }

    // ---------------------------------------------------------------
    // Static factory: create a new stack on disk
    // ---------------------------------------------------------------

    /**
     * Create a new stack directory with all required files.
     *
     * Handles folder naming (via sanitizeFolderName + collision avoidance),
     * indirect wiring, default compose file creation, metadata files (name,
     * description), and override initialization.
     *
     * Input validation (e.g. allowed indirect path roots) is the caller's
     * responsibility — this method only deals with the filesystem structure.
     *
     * @param string $composeRoot  The compose projects root directory
     * @param string $stackName    Human-readable stack name
     * @param string $description  Optional description text
     * @param string $indirectPath Optional indirect compose source directory
     *
     * @return self The newly created (and cached) StackInfo instance
     *
     * @throws \RuntimeException If the stack directory cannot be created
     */
    public static function createNew(
        string $composeRoot,
        string $stackName,
        string $description = '',
        string $indirectPath = ''
    ): self {
        $composeRoot = rtrim($composeRoot, '/');

        // Validate stack name is not empty
        if (trim($stackName) === '') {
            composeLogger("Attempted to create a new stack with an empty name, which is not allowed.", null, 'user', 'error', 'stack');
            throw new \RuntimeException("Stack name cannot be empty");
        }
        $projectName = $stackName;

        // Set the project name to the folder-and-project sanitized version of the display name.
        $project = self::sanitizeProjectString($stackName);
        if ($project === '') {
            composeLogger("Sanitized stack name is empty, cannot create stack directory.", ['stackName' => $stackName], 'user', 'error', 'stack');
            throw new \RuntimeException("Stack name produced an empty folder name after sanitization.");
        }

        // Set the path to composeRoot/project (even if indirect, we want the folder there for metadata and override)
        $path = $composeRoot . '/' . $project;

        // Verify the resolved path stays within composeRoot (defense-in-depth)
        $realComposeRoot = realpath($composeRoot);
        if ($realComposeRoot === false) {
            composeLogger("Failed to resolve real path for compose root.", ['composeRoot' => $composeRoot], 'user', 'error', 'stack');
            throw new \RuntimeException("Invalid compose root directory.");
        }

        // For new folders, check that the parent resolves correctly
        $resolvedParent = realpath(dirname($path));
        if ($resolvedParent === false || strpos($resolvedParent, $realComposeRoot) !== 0) {
            composeLogger("Invalid stack name: path would escape compose root.", ['stackName' => $stackName, 'resolvedParent' => $resolvedParent, 'realComposeRoot' => $realComposeRoot], 'user', 'error', 'stack');
            throw new \RuntimeException("Invalid stack name: path would escape compose root.");
        }

        try {
            // Ensure the project folder is available, handling collisions by appending suffixes if needed (e.g. "my-stack-001", "my-stack-002", etc.)
            $path = self::getAvailablePath($composeRoot, $project);
        } catch (\RuntimeException $e) {
            composeLogger("Failed to get available path for stack.", ['stackName' => $stackName, 'error' => $e->getMessage()], 'user', 'error', 'stack');
            throw new \RuntimeException("Failed to create stack: " . $e->getMessage());
        }

        // Create the directory
        if (!mkdir($path, 0755, true) && !is_dir($path)) {
            composeLogger("Failed to create stack directory.", ['path' => $path], 'user', 'error', 'stack');
            throw new \RuntimeException("Failed to create stack directory: $path");
        }

        // Create indirect file to store path to indirect project directory
        if ($indirectPath !== '') {
            file_put_contents("$path/indirect", $indirectPath);
            file_put_contents("$path/indirect_mode", self::inferIndirectMode($indirectPath));
        } elseif (is_file("$path/indirect_mode")) {
            @unlink("$path/indirect_mode");
        }

        // Write metadata
        file_put_contents("$path/name", $projectName);
        // Pin the runtime identity up front. Without this a collision-suffixed
        // folder (my-stack-001) would look like a legacy stack whose display
        // name resolves to an existing project (my-stack) and could adopt it.
        ProjectIdentity::initializeNew($path, self::sanitizeProjectString(basename($path)));
        if ($description !== '') {
            file_put_contents("$path/description", $description);
        }

        // Create default compose file for local stacks and indirect-directory
        // stacks. For indirect-file stacks, the selected file already exists.
        if ($indirectPath === '' || is_dir($indirectPath)) {
            $composeTarget = ($indirectPath !== '') ? $indirectPath : $path;
            self::writeDefaultComposeFile($composeTarget);
        }

        // Build + cache the instance (resolves override, etc.).
        // New stacks must always have an app-managed project override template
        // so shell/autostart flows that pass explicit -f lists do not point to
        // a missing override file.
        $stack = self::fromProject($composeRoot, basename($path));
        $projectOverridePath = $stack->overrideInfo->getProjectOverridePath();
        if (
            $projectOverridePath !== null
            && $projectOverridePath !== ''
            && !is_file($projectOverridePath)
            && !is_dir($projectOverridePath)
        ) {
            if (@file_put_contents($projectOverridePath, OverrideInfo::buildTemplateContent()) === false) {
                throw new \RuntimeException("Failed to create override template: $projectOverridePath");
            }
        }

        return $stack;
    }

    /**
     * Write a blank compose file to the given path if one doesn't already exist.
     * 
     * @param string $dir The directory to check for an existing compose file and write to if missing
     * @return string The path to the compose file (existing or newly created)
     * @throws \RuntimeException If the compose file cannot be created
     */
    private static function writeDefaultComposeFile(string $dir): string
    {
        // Check for any existing compose file before creating a new one
        $existing = self::getComposeFilePath($dir);
        if ($existing !== null) {
            return $existing;
        }

        $filePath = "$dir/" . COMPOSE_FILE_NAMES[0];
        if (file_put_contents($filePath, "services:\n") === false) {
            throw new \RuntimeException("Failed to create default compose file: $filePath");
        }
        return $filePath;
    }

    /**
     * Get an available project folder path under the compose root, handling name collisions by appending numeric suffixes.
     * 
     * @param string $composeRoot
     * @param string $baseName
     * @return string An available project name (folder name) that doesn't collide with existing stacks
     * @throws \RuntimeException If an available name cannot be found after many attempts
     */
    private static function getAvailablePath(string $composeRoot, string $baseName): string
    {
        $candidate = $composeRoot . '/' . $baseName;
        $project = $baseName;

        // Handle name collision by appending a suffix (if the folder already exists)
        if (is_dir($candidate)) {
            $maxAttempts = 100;
            $attempts = 0;
            do {
                if ($attempts < 1) {
                    composeLogger("Name collision detected for preferred folder, '$candidate', attempting to find an available name.", ['candidate' => $candidate], 'user', 'info', 'stack');
                } else {
                    composeLogger("Name collision detected for suffixed name, '$candidate'.", ['candidate' => $candidate], 'user', 'info', 'stack');
                }
                $attempts++;
                $candidate = $composeRoot . '/' . $project . '-' . sprintf('%03d', $attempts);
                composeLogger("Checking candidate stack name: '$candidate'", ['candidate' => $candidate], 'user', 'debug', 'stack');
                if ($attempts > $maxAttempts) {
                    throw new \RuntimeException("Unable to find a unique folder name for stack '$baseName' after $maxAttempts attempts");
                }
            } while (is_dir($candidate));
        }
        return $candidate;
    }

    /**
     * List project folder basenames under a compose root, skipping reserved entries.
     *
     * Excludes the standard '.'/'..', plus the plugin-managed {@see COMPOSE_ROOT_VERSION_FILE}
     * that lives at the compose root level (written by compose.manager.plg on install/upgrade).
     * Only directory entries are returned, so plain files are always ignored.
     *
     * Use this everywhere project folders need to be enumerated to guarantee consistent
     * behaviour across allFromRoot(), backup, and any future callers.
     *
     * @param string $composeRoot Compose projects root directory
     * @return string[] Directory basenames (unsorted, filesystem order)
     */
    public static function listProjectFolders(string $composeRoot): array
    {
        $root = rtrim($composeRoot, '/');
        $result = [];
        foreach (@scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === COMPOSE_ROOT_VERSION_FILE) {
                continue;
            }
            if (is_dir("$root/$entry")) {
                $result[] = $entry;
            }
        }

        $savedOrder = getComposeStackOrder($composeRoot);
        if ($savedOrder) {
            $positions = array_flip($savedOrder);
            usort($result, function ($left, $right) use ($positions) {
                $leftPos = $positions[$left] ?? PHP_INT_MAX;
                $rightPos = $positions[$right] ?? PHP_INT_MAX;
                if ($leftPos === $rightPos) {
                    return strnatcasecmp($left, $right);
                }
                return $leftPos <=> $rightPos;
            });
        }

        return $result;
    }

    /**
     * Return all valid StackInfo instances under a compose root.
     *
     * Scans the root directory and returns one StackInfo per valid stack,
     * silently skipping folders with no compose file or invalid structure.
     *
     * @param string $composeRoot Compose projects root directory
     * @param bool   $skipDocker  If true, skip the batch docker ps preload
     *                            (returns stacks with empty container lists
     *                            for fast skeleton rendering).
     * @return self[]
     */
    public static function allFromRoot(string $composeRoot, bool $skipDocker = false): array
    {
        $stacks = [];
        foreach (self::listProjectFolders($composeRoot) as $project) {
            try {
                $stacks[] = self::fromProject($composeRoot, $project);
            } catch (\Throwable $e) {
                // skip non-stack directories (no compose file, invalid structure, etc.)
                composeLogger("Skipped project '$project': " . $e->getMessage(), null, 'user', 'debug', 'allFromRoot');
            }
        }

        if ($skipDocker) {
            // Set empty container lists so getContainerList() won't trigger
            // per-stack docker calls.
            foreach ($stacks as $stack) {
                $stack->setContainerList([]);
            }
            return $stacks;
        }

        // Batch-preload container data with a single docker ps call to avoid
        // O(n) docker invocations when callers iterate getContainerList().
        $containersByProject = self::containersByProject();
        foreach ($stacks as $stack) {
            $key = $stack->projectName;
            $stack->setContainerList($containersByProject[$key] ?? []);
        }

        return $stacks;
    }

    /**
     * The containers of compose projects, from a single `docker ps` call, by project name.
     *
     * Rows are `docker ps --format json` rows, filtered on the compose project label.
     * That is much quicker than `docker compose ps` for each stack, which has to read
     * the stack's compose files first. Pass a project name to get only that project's
     * containers.
     *
     * @param string|null $projectName One project, or null for every compose project
     * @param bool $strict Fail rather than report an empty snapshot on command/parse errors
     * @return array<string, array[]> Rows by project name
     */
    public static function containersByProject(?string $projectName = null, bool $strict = false): array
    {
        $filter = 'label=com.docker.compose.project' . ($projectName === null ? '' : '=' . $projectName);
        $containersByProject = [];
        if ($strict) {
            require_once __DIR__ . '/ProcessRunner.php';
            $result = ProcessRunner::run(
                ['docker', 'ps', '-a', '--filter', $filter, '--format', 'json'],
                __DIR__, getenv(), 60
            );
            if (!$result->succeeded()) {
                throw new RuntimeException('Unable to enumerate Compose containers: ' . $result->errorSummary());
            }
            $psOutput = $result->stdout;
        } else {
            $psOutput = shell_exec('docker ps -a --filter ' . escapeshellarg($filter) . ' --format json 2>/dev/null');
        }
        if ($psOutput) {
            foreach (explode("\n", trim($psOutput)) as $line) {
                if ($line === '') {
                    continue;
                }
                $ct = $strict ? json_decode($line, true, 512, JSON_THROW_ON_ERROR) : @json_decode($line, true);
                if ($strict && (!is_array($ct) || !is_string($ct['Labels'] ?? null)
                    || !is_string($ct['Names'] ?? null) || trim($ct['Names']) === ''
                    || !is_string($ct['Image'] ?? null) || trim($ct['Image']) === '')) {
                    throw new RuntimeException('Invalid Docker container row in update snapshot.');
                }
                if (!is_array($ct) || !$ct) {
                    continue;
                }
                // Extract project name from Labels string
                $labels = $ct['Labels'] ?? '';
                if (preg_match('/com\.docker\.compose\.project=([^,]+)/', $labels, $m)) {
                    $containersByProject[$m[1]][] = $ct;
                } elseif ($strict) {
                    throw new RuntimeException('Missing Compose project label in update snapshot.');
                }
            }
        }
        return $containersByProject;
    }

    /**
     * Get the raw docker compose ps rows for this stack.
     *
     * Runs `docker compose ps --all --format json` scoped to this stack using
     * the resolved compose file, env file, and project name. Results are cached
     * on the instance so repeated calls are free.
     *
     * @return array[] Raw rows from `docker compose ps --all --format json`
     */
    public function getContainerList(): array
    {
        if ($this->cachedContainerList !== null) {
            return $this->cachedContainerList;
        }
        $this->cachedContainerList = [];
        $args = $this->buildComposeArgs();
        $cmd = "docker compose {$args['files']} {$args['envFile']} -p "
            . escapeshellarg($args['projectName'])
            . " ps --all --format json 2>/dev/null";
        $output = shell_exec($cmd);
        if (!$output) {
            return $this->cachedContainerList;
        }
        foreach (explode("\n", trim($output)) as $line) {
            if ($line === '') {
                continue;
            }
            $container = @json_decode($line, true);
            if ($container) {
                $this->cachedContainerList[] = $container;
            }
        }
        return $this->cachedContainerList;
    }

    /**
     * Get the containers for this stack as ContainerInfo objects.
     *
     * Uses the same cached docker ps data as getContainerList().
     *
     * @return ContainerInfo[]
     */
    public function getContainers(): array
    {
        return array_map(
            fn($raw) => ContainerInfo::fromDockerPs($raw),
            $this->getContainerList()
        );
    }

    /**
     * Get aggregate container state counts for this stack.
     *
     * Counts are based on actually created containers (from docker ps),
     * not on the services defined in the compose file. This means
     * services in inactive profiles are excluded from the total.
     *
     * @return array{running: int, stopped: int, paused: int, restarting: int, total: int}
     */
    public function getContainerCounts(): array
    {
        if ($this->cachedContainerCounts !== null) {
            return $this->cachedContainerCounts;
        }

        $counts = ['running' => 0, 'stopped' => 0, 'paused' => 0, 'restarting' => 0, 'total' => 0];

        foreach ($this->getContainerList() as $ct) {
            $counts['total']++;
            $state = $ct['State'] ?? '';
            if ($state === 'running') {
                $counts['running']++;
            } elseif ($state === 'paused') {
                $counts['paused']++;
            } elseif ($state === 'restarting') {
                $counts['restarting']++;
            } else {
                // Any created but non-running/non-paused/non-restarting
                // container state is treated as stopped.
                $counts['stopped']++;
            }
        }

        $this->cachedContainerCounts = $counts;
        return $counts;
    }

    /**
     * Derive the display state of this stack from its container counts.
     *
     * Returns everything needed to render the status icon, label, and
     * colour class in both the stack list and the dashboard tile.
     *
     * @return array{state: string, label: string, shape: string, color: string, running: int, total: int}
     */
    public function getStackState(): array
    {
        $counts = $this->getContainerCounts();
        $running = $counts['running'];
        $total   = $counts['total'];

        if ($running > 0 && $running < $total) {
            $state = 'partial';
        } elseif ($running > 0) {
            $state = 'started';
        } elseif ($counts['paused'] > 0 && $total > 0) {
            $state = 'paused';
        } else {
            $state = 'stopped';
        }

        $label = $state;
        if ($state === 'partial') {
            $label = "partial ($running/$total)";
        }

        switch ($state) {
            case 'started':
                $shape = 'play';
                $color = 'green-text';
                break;
            case 'partial':
                $shape = 'exclamation-circle';
                $color = 'orange-text';
                break;
            case 'paused':
                $shape = 'pause';
                $color = 'orange-text';
                break;
            default: // stopped
                $shape = 'square';
                $color = 'grey-text';
                break;
        }

        return [
            'state'   => $state,
            'label'   => $label,
            'shape'   => $shape,
            'color'   => $color,
            'running' => $running,
            'total'   => $total,
        ];
    }

    /**
     * Find a StackInfo by its compose source path.
     *
     * Searches all projects to find one whose composeSource matches the given path.
     * Useful for auto-update feature where config stores compose source paths.
     *
     * @param string $composeRoot The compose projects root directory
     * @param string $composePath The compose source path to search for
     * @return self|null The matching StackInfo, or null if not found
     */
    public static function fromComposePath(string $composeRoot, string $composePath): ?self
    {
        $composeRoot = rtrim($composeRoot, '/');
        $normalizedPath = rtrim($composePath, '/');
        $matches = [];
        foreach (self::listProjectFolders($composeRoot) as $folder) {
            $stackPath = $composeRoot . '/' . $folder;
            $sources = [$stackPath];
            $indirect = @file_get_contents($stackPath . '/indirect');
            if (is_string($indirect) && trim($indirect) !== '') {
                $target = trim($indirect);
                $sources[] = is_file($target) || preg_match('/\.ya?ml$/i', $target) === 1 ? dirname($target) : $target;
            }
            foreach ($sources as $source) {
                if ($normalizedPath === rtrim($source, '/') || Path::refersToSamePath($normalizedPath, $source)) {
                    $matches[] = $folder;
                    break;
                }
            }
        }
        if (count($matches) > 1) {
            throw new \RuntimeException('Multiple managed stacks use this Compose path. Select a stack explicitly.');
        }
        return $matches === [] ? null : self::fromProject($composeRoot, $matches[0]);
    }
}

/**
 * Stack operation locking functions
 * Prevents concurrent operations on the same stack
 */

// Lock directory override for testing - set via $GLOBALS['compose_lock_dir']

/**
 * Get the lock directory path
 * @return string
 */
function getLockDir(): string
{
    return $GLOBALS['compose_lock_dir'] ?? "/var/run/compose.manager";
}

/**
 * Acquire a lock for a stack operation
 * @param string $stackName The stack name/folder
 * @param int $timeout Maximum seconds to wait for lock (default 30)
 * @return resource|false File handle if lock acquired, false otherwise
 */
function acquireStackLock($stackName, $timeout = 30)
{
    $lockDir = getLockDir();
    if (!is_dir($lockDir)) {
        @mkdir($lockDir, 0755, true);
    }

    $lockFile = "$lockDir/" . StackInfo::sanitizeProjectString($stackName) . ".lock";
    $fp = @fopen($lockFile, 'w');

    if (!$fp) {
        return false;
    }

    $waited = 0;
    while (!flock($fp, LOCK_EX | LOCK_NB)) {
        if ($waited >= $timeout) {
            fclose($fp);
            return false;
        }
        sleep(1);
        $waited++;
    }

    // Write lock info for debugging
    fwrite($fp, json_encode([
        'pid' => getmypid(),
        'time' => date('c'),
        'stack' => $stackName
    ]));
    fflush($fp);

    return $fp;
}

/**
 * Release a stack lock
 * @param resource $fp File handle from acquireStackLock
 */
function releaseStackLock($fp)
{
    if ($fp) {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

/**
 * Check if a stack is currently locked
 * @param string $stackName The stack name/folder
 * @return array|false Lock info if locked, false if not locked
 */
function isStackLocked($stackName, bool $exactProjectName = false)
{
    $lockName = $exactProjectName
        ? trim((string) $stackName)
        : StackInfo::sanitizeProjectString($stackName);
    if ($exactProjectName && !compose_manager_is_valid_project_name($lockName)) {
        return false;
    }
    $lockDir = getLockDir();
    $lockFile = "$lockDir/" . $lockName . ".lock";

    if (!is_file($lockFile)) {
        return false;
    }

    $fp = @fopen($lockFile, 'r');
    if (!$fp) {
        return false;
    }

    // Try to get a non-blocking lock
    if (flock($fp, LOCK_EX | LOCK_NB)) {
        // Got the lock, so it wasn't locked
        flock($fp, LOCK_UN);
        fclose($fp);
        return false;
    }

    // Couldn't get lock, read the lock info
    $content = file_get_contents($lockFile);
    fclose($fp);

    $info = @json_decode($content, true);
    return $info ?: ['locked' => true];
}

/**
 * Get the last operation result for a stack
 * @param string $stackPath Full path to the stack directory
 * @return array|null Result info or null if not found
 */
function getStackLastResult($stackPath)
{
    $resultFile = "$stackPath/last_result.json";
    if (is_file($resultFile)) {
        $content = @file_get_contents($resultFile);
        if ($content) {
            return @json_decode($content, true);
        }
    }
    return null;
}

/**
 * Determine whether Compose-managed containers should be hidden from the Docker tab
 * Uses parse_plugin_cfg('compose.manager') when available (testable), or falls back to
 * parsing /boot/config/plugins/compose.manager/compose.manager.cfg
 *
 * @return bool
 */
function hide_compose_from_docker(): bool
{
    $cfg = [];
    if (function_exists('parse_plugin_cfg')) {
        $cfg = parse_plugin_cfg('compose.manager');
    } else {
        $cfg = @parse_ini_file('/boot/config/plugins/compose.manager/compose.manager.cfg') ?: [];
    }
    return (isset($cfg['HIDE_COMPOSE_FROM_DOCKER']) && $cfg['HIDE_COMPOSE_FROM_DOCKER'] === 'true');
}
