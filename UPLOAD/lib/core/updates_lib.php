<?php
declare(strict_types=1);

const APP_VERSION = 'v1.3.5';
const APP_UPDATE_REPOSITORY = 'MichelleFindlay/EuphoriaExchange';
const APP_UPDATE_CHECK_INTERVAL = 21600;
const APP_UPDATE_MAX_ARCHIVE_BYTES = 52428800;
const APP_UPDATE_MAX_UNPACKED_BYTES = 157286400;
const APP_UPDATE_MAX_FILES = 4000;
const APP_UPDATE_TAG_PATTERN = '/^v?\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/';

/*
 * Release signing. Each release commits release-manifest.json (the SHA-256 of every
 * shipped file, and the version it belongs to) and release-manifest.sig (an Ed25519
 * signature of the manifest), made with tools/release-manifest.php. Both arrive inside
 * the GitHub archive.
 *
 * APP_UPDATE_PUBLIC_KEY is the base64 public key from "php tools/release-manifest.php keygen".
 * Once it is set, only signed releases install, so someone who takes over the GitHub
 * account can't push code to sites. While it is empty, unsigned releases still install
 * (so older sites keep updating), and a manifest, if present, is still checked.
 */
const APP_UPDATE_PUBLIC_KEY = 'YNhjU0My1BOs7cYWuEguHBiWAmZ+QiJHx//N41ZyOCU=';
const APP_UPDATE_MANIFEST = 'release-manifest.json';
const APP_UPDATE_SIGNATURE = 'release-manifest.sig';

function app_version(): string
{
    // The newer of what the updater last installed and this code's own version, so a site
    // whose files were uploaded by hand doesn't keep reporting the release before.
    $version = setting('updates_installed_release') ?? '';
    if (!preg_match(APP_UPDATE_TAG_PATTERN, $version)) {
        return APP_VERSION;
    }
    return version_compare(ltrim($version, 'v'), ltrim(APP_VERSION, 'v'), '>') ? $version : APP_VERSION;
}

function app_update_root(): string
{
    return dirname(__DIR__, 2);
}

function app_update_is_newer(array $release): bool
{
    $tag = (string) ($release['tag_name'] ?? '');
    if (!preg_match(APP_UPDATE_TAG_PATTERN, $tag)) {
        return false;
    }
    return version_compare(ltrim($tag, 'v'), ltrim(app_version(), 'v')) > 0;
}

function app_update_cached_release(): ?array
{
    $json = setting('updates_latest_release') ?? '';
    if ($json === '') {
        return null;
    }
    $release = json_decode($json, true);
    $tag = is_array($release) ? (string) ($release['tag_name'] ?? '') : '';
    if (!preg_match(APP_UPDATE_TAG_PATTERN, $tag)) {
        return null;
    }
    return [
        'tag_name' => $tag,
        'name' => is_string($release['name'] ?? null) ? $release['name'] : $tag,
        'published_at' => is_string($release['published_at'] ?? null) ? $release['published_at'] : '',
        'body' => is_string($release['body'] ?? null) ? $release['body'] : '',
        'html_url' => 'https://github.com/' . APP_UPDATE_REPOSITORY . '/releases/tag/' . rawurlencode($tag),
    ];
}

function app_update_http_status(array $headers): int
{
    $status = 0;
    foreach ($headers as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/i', (string) $header, $matches)) {
            $status = (int) $matches[1];
        }
    }
    return $status;
}

function app_update_open_url(string $url, string $accept, bool $followRedirects): array
{
    for ($redirect = 0; $redirect <= 4; $redirect++) {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new RuntimeException('GitHub returned an unsafe release archive URL.');
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https'
            || !in_array($host, ['api.github.com', 'codeload.github.com'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            throw new RuntimeException('GitHub returned an unsafe release archive URL.');
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 30,
                'ignore_errors' => true,
                'follow_location' => 0,
                'header' => "User-Agent: EuphoriaExchange-Updater\r\n"
                    . "Accept: {$accept}\r\n"
                    . "X-GitHub-Api-Version: 2022-11-28\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $stream = @fopen($url, 'rb', false, $context);
        $headers = $http_response_header ?? [];
        if (!is_resource($stream)) {
            throw new RuntimeException('Could not connect to GitHub over HTTPS. Check that the server permits outbound HTTPS requests.');
        }
        $status = app_update_http_status($headers);
        if ($followRedirects && in_array($status, [301, 302, 303, 307, 308], true)) {
            fclose($stream);
            $location = '';
            foreach ($headers as $header) {
                if (stripos((string) $header, 'Location:') === 0) {
                    $location = trim(substr((string) $header, 9));
                }
            }
            if ($location === '' || $redirect === 4) {
                throw new RuntimeException('GitHub returned an invalid redirect for the release archive.');
            }
            $url = $location;
            continue;
        }
        return [$stream, $status];
    }
    throw new RuntimeException('GitHub returned too many redirects for the release archive.');
}

function app_update_fetch_latest(): ?array
{
    $url = 'https://api.github.com/repos/' . APP_UPDATE_REPOSITORY . '/releases/latest';
    [$stream, $status] = app_update_open_url($url, 'application/vnd.github+json', false);
    if ($status === 404) {
        fclose($stream);
        return null;
    }
    if ($status !== 200) {
        fclose($stream);
        throw new RuntimeException('GitHub returned HTTP ' . $status . ' while checking for releases.');
    }
    $body = stream_get_contents($stream, 1048577);
    fclose($stream);
    if (!is_string($body) || strlen($body) > 1048576) {
        throw new RuntimeException('GitHub returned an invalid or oversized release response.');
    }
    try {
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $ex) {
        throw new RuntimeException('GitHub returned unreadable release information.', 0, $ex);
    }
    if (!is_array($data)) {
        throw new RuntimeException('GitHub returned unreadable release information.');
    }
    $tag = trim((string) ($data['tag_name'] ?? ''));
    if (!preg_match(APP_UPDATE_TAG_PATTERN, $tag)) {
        throw new RuntimeException('The latest GitHub release has an unsupported version tag.');
    }
    $zipballUrl = 'https://api.github.com/repos/' . APP_UPDATE_REPOSITORY . '/zipball/' . rawurlencode($tag);
    if (($data['zipball_url'] ?? '') !== $zipballUrl) {
        throw new RuntimeException('The GitHub release archive URL did not match the expected repository.');
    }
    $name = is_string($data['name'] ?? null) ? trim($data['name']) : $tag;
    $publishedAt = is_string($data['published_at'] ?? null) ? $data['published_at'] : '';
    $bodyText = is_string($data['body'] ?? null) ? $data['body'] : '';
    return [
        'tag_name' => $tag,
        'name' => substr($name, 0, 200),
        'published_at' => substr($publishedAt, 0, 40),
        'body' => substr($bodyText, 0, 12000),
        'html_url' => 'https://github.com/' . APP_UPDATE_REPOSITORY . '/releases/tag/' . rawurlencode($tag),
        'zipball_url' => $zipballUrl,
    ];
}

function app_update_check(): ?array
{
    $release = app_update_fetch_latest();
    set_setting('updates_last_checked', gmdate('Y-m-d H:i:s'));
    set_setting('updates_last_error', '');
    set_setting('updates_latest_release', $release === null
        ? ''
        : json_encode($release, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    return $release;
}

function app_update_temp_directory(): string
{
    $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR . 'euphoria-update-' . bin2hex(random_bytes(12));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('The server could not create a temporary update directory.');
    }
    return $directory;
}

function app_update_remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            app_update_remove_tree($path . DIRECTORY_SEPARATOR . $entry);
        }
    }
    @rmdir($path);
}

function app_update_download(string $url, string $destination): void
{
    [$input, $status] = app_update_open_url($url, 'application/vnd.github+json, application/zip', true);
    if ($status !== 200) {
        fclose($input);
        throw new RuntimeException('GitHub returned HTTP ' . $status . ' while downloading the release archive.');
    }
    $output = @fopen($destination, 'wb');
    if (!is_resource($output)) {
        fclose($input);
        throw new RuntimeException('The server could not save the release archive.');
    }
    $bytes = 0;
    try {
        while (!feof($input)) {
            $chunk = fread($input, 65536);
            if ($chunk === false) {
                throw new RuntimeException('The release archive download was interrupted.');
            }
            $bytes += strlen($chunk);
            if ($bytes > APP_UPDATE_MAX_ARCHIVE_BYTES) {
                throw new RuntimeException('The release archive is larger than the 50 MB safety limit.');
            }
            if ($chunk !== '' && fwrite($output, $chunk) !== strlen($chunk)) {
                throw new RuntimeException('The server ran out of space while saving the release archive.');
            }
        }
    } finally {
        fclose($input);
        fclose($output);
    }
    if ($bytes === 0) {
        throw new RuntimeException('GitHub returned an empty release archive.');
    }
}

function app_update_preserves(string $relativePath): bool
{
    return $relativePath === 'config.php'
        || $relativePath === 'error.log'
        || $relativePath === '.update-in-progress'
        || $relativePath === 'uploads'
        || str_starts_with($relativePath, 'uploads/');
}

function app_update_stage_archive(string $archivePath, string $stageDirectory): array
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('The PHP ZIP extension (ZipArchive) is required to install updates.');
    }
    $zip = new ZipArchive();
    if ($zip->open($archivePath) !== true) {
        throw new RuntimeException('GitHub returned an invalid ZIP release archive.');
    }
    try {
        if ($zip->numFiles > APP_UPDATE_MAX_FILES) {
            throw new RuntimeException('The release archive contains too many files.');
        }
        // Since v1.3.0 the repository keeps the site in an UPLOAD folder (README, tests and
        // GitHub files sit beside it), so install only what's inside that folder. Older
        // releases have the site at the top level of the archive.
        $appPrefix = '';
        for ($index = 0; $index < $zip->numFiles; $index++) {
            if (preg_match('#^[^/]+/UPLOAD/bootstrap\.php$#', (string) $zip->getNameIndex($index))) {
                $appPrefix = 'UPLOAD/';
                break;
            }
        }
        $root = null;
        $entries = [];
        $totalBytes = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entryName = $zip->getNameIndex($index);
            if (!is_string($entryName) || $entryName === '' || str_contains($entryName, '\\')
                || str_starts_with($entryName, '/') || str_contains($entryName, "\0")) {
                throw new RuntimeException('The release archive contains an unsafe path.');
            }
            $trimmed = rtrim($entryName, '/');
            if (!app_update_safe_relative_path($trimmed)) {
                throw new RuntimeException('The release archive contains an unsafe path.');
            }
            $parts = explode('/', $trimmed);
            $entryRoot = array_shift($parts);
            if ($root !== null && $entryRoot !== $root) {
                throw new RuntimeException('The release archive has an unexpected directory structure.');
            }
            $root = $entryRoot;
            $relative = implode('/', $parts);
            if ($appPrefix !== '') {
                if (!str_starts_with($relative . '/', $appPrefix)) {
                    continue;   // README, tests, GitHub files: not part of the site
                }
                $relative = substr($relative, strlen($appPrefix));
            }
            if ($relative === '' || str_ends_with($entryName, '/') || app_update_preserves($relative)) {
                continue;
            }
            $opsys = 0;
            $attributes = 0;
            if ($zip->getExternalAttributesIndex($index, $opsys, $attributes)
                && $opsys === ZipArchive::OPSYS_UNIX) {
                $type = ($attributes >> 16) & 0170000;
                if ($type === 0120000) {
                    throw new RuntimeException('The release archive contains a symbolic link.');
                }
                if ($type !== 0 && $type !== 0100000) {
                    throw new RuntimeException('The release archive contains an unsupported file type.');
                }
            }
            $stat = $zip->statIndex($index);
            $size = (int) ($stat['size'] ?? 0);
            $totalBytes += $size;
            if ($totalBytes > APP_UPDATE_MAX_UNPACKED_BYTES) {
                throw new RuntimeException('The uncompressed release archive exceeds the 150 MB safety limit.');
            }
            if (isset($entries[$relative])) {
                throw new RuntimeException('The release archive contains duplicate file paths.');
            }
            $entries[$relative] = [$index, $entryName, $size];
        }
        if ($root === null || !$entries) {
            throw new RuntimeException('The GitHub release archive contains no application files.');
        }
        $staged = [];
        foreach ($entries as $relative => [$index, $entryName, $size]) {
            $destination = $stageDirectory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $parent = dirname($destination);
            if (!is_dir($parent) && !mkdir($parent, 0700, true)) {
                throw new RuntimeException('The server could not unpack the release archive.');
            }
            $input = $zip->getStream($entryName);
            $output = @fopen($destination, 'wb');
            if (!is_resource($input) || !is_resource($output)) {
                if (is_resource($input)) {
                    fclose($input);
                }
                if (is_resource($output)) {
                    fclose($output);
                }
                throw new RuntimeException('The server could not unpack a release file.');
            }
            $copied = stream_copy_to_stream($input, $output);
            fclose($input);
            fclose($output);
            if ($copied === false || $copied !== $size) {
                throw new RuntimeException('A release file could not be unpacked completely.');
            }
            $staged[$relative] = $destination;
        }
        foreach (['admin.php', 'bootstrap.php', 'database/schema.sql', 'lib/core/updates_lib.php'] as $requiredFile) {
            if (!isset($staged[$requiredFile])) {
                throw new RuntimeException('The GitHub archive is missing a required application file.');
            }
        }
        return $staged;
    } finally {
        $zip->close();
    }
}

/** True for a safe relative file path: no absolute paths, backslashes, empty, "." or ".." parts. */
function app_update_safe_relative_path(string $path): bool
{
    if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, "\0")) {
        return false;
    }
    $parts = explode('/', $path);
    return !in_array('', $parts, true) && !in_array('.', $parts, true) && !in_array('..', $parts, true);
}

/** Reads a release manifest. Returns ['version' => tag, 'files' => [path => sha256]] or null if malformed. */
function app_update_parse_manifest(string $json): ?array
{
    $data = json_decode($json, true, 8);
    if (!is_array($data) || !is_string($data['version'] ?? null) || !preg_match(APP_UPDATE_TAG_PATTERN, $data['version'])
        || !is_array($data['files'] ?? null) || !$data['files'] || count($data['files']) > APP_UPDATE_MAX_FILES) {
        return null;
    }
    $files = [];
    foreach ($data['files'] as $path => $hash) {
        $path = (string) $path;
        if (!app_update_safe_relative_path($path) || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/', $hash)
            || $path === APP_UPDATE_MANIFEST || $path === APP_UPDATE_SIGNATURE) {
            return null;
        }
        $files[$path] = $hash;
    }
    return ['version' => $data['version'], 'files' => $files];
}

/** Checks an Ed25519 signature (both values base64). */
function app_update_signature_valid(string $message, string $signatureBase64, string $publicKeyBase64): bool
{
    if (!function_exists('sodium_crypto_sign_verify_detached')) {
        throw new RuntimeException('Checking release signatures needs the PHP sodium extension.');
    }
    $signature = base64_decode(trim($signatureBase64), true);
    $publicKey = base64_decode(trim($publicKeyBase64), true);
    if ($signature === false || $publicKey === false
        || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
        return false;
    }
    return sodium_crypto_sign_verify_detached($signature, $message, $publicKey);
}

/**
 * Checks the unpacked release against its manifest (and signature, when a public key is set).
 * Every unpacked file must be listed with a matching hash, every listed file must be present,
 * and the manifest must be for this exact version. Returns the manifest, or null for an
 * unsigned release without one (only allowed while no public key is set).
 */
function app_update_verify_manifest(array $staged, string $tag, string $publicKey = APP_UPDATE_PUBLIC_KEY): ?array
{
    $manifestPath = $staged[APP_UPDATE_MANIFEST] ?? null;
    $signaturePath = $staged[APP_UPDATE_SIGNATURE] ?? null;
    if ($manifestPath === null) {
        if ($publicKey !== '') {
            throw new RuntimeException('This release isn\'t signed, so it wasn\'t installed.');
        }
        return null;
    }
    $manifestJson = (string) file_get_contents($manifestPath);
    if ($publicKey !== '') {
        if ($signaturePath === null
            || !app_update_signature_valid($manifestJson, (string) file_get_contents($signaturePath), $publicKey)) {
            throw new RuntimeException('The release signature didn\'t check out, so it wasn\'t installed.');
        }
    }
    $manifest = app_update_parse_manifest($manifestJson);
    if ($manifest === null) {
        throw new RuntimeException('The release manifest is unreadable.');
    }
    if ($manifest['version'] !== $tag) {
        throw new RuntimeException('The release manifest is for ' . $manifest['version'] . ', not ' . $tag . '.');
    }
    foreach ($staged as $relative => $path) {
        if ($relative === APP_UPDATE_MANIFEST || $relative === APP_UPDATE_SIGNATURE) {
            continue;
        }
        $expected = $manifest['files'][$relative] ?? null;
        if ($expected === null || !hash_equals($expected, (string) hash_file('sha256', $path))) {
            throw new RuntimeException('A release file doesn\'t match the release manifest (' . $relative . ').');
        }
    }
    foreach (array_keys($manifest['files']) as $relative) {
        if (!isset($staged[$relative]) && !app_update_preserves($relative)) {
            throw new RuntimeException('A file listed in the release manifest is missing (' . $relative . ').');
        }
    }
    return $manifest;
}

/**
 * Files the installed release shipped that the new one no longer has, so they can be
 * removed (a deleted page shouldn't stay reachable). Needs a manifest from both releases.
 */
function app_update_obsolete_files(?array $installedManifest, ?array $newManifest): array
{
    if ($installedManifest === null || $newManifest === null) {
        return [];
    }
    $obsolete = [];
    foreach (array_keys(array_diff_key($installedManifest['files'], $newManifest['files'])) as $relative) {
        if (!app_update_preserves($relative)) {
            $obsolete[] = $relative;
        }
    }
    sort($obsolete);
    return $obsolete;
}

/** The absolute path for a release file, refusing paths that go through a symbolic link. */
function app_update_target_path(string $root, string $relative): string
{
    $target = $root;
    foreach (explode('/', $relative) as $segment) {
        $target .= DIRECTORY_SEPARATOR . $segment;
        if (is_link($target)) {
            throw new RuntimeException('The update would change a symbolic link; installation was stopped.');
        }
    }
    return $target;
}

function app_update_install(array $release): void
{
    if (!app_update_is_newer($release)) {
        throw new RuntimeException('The latest GitHub release is not newer than the installed version.');
    }
    $tag = (string) $release['tag_name'];
    $expectedZipball = 'https://api.github.com/repos/' . APP_UPDATE_REPOSITORY . '/zipball/' . rawurlencode($tag);
    if (($release['zipball_url'] ?? '') !== $expectedZipball) {
        throw new RuntimeException('The release archive URL did not match the expected repository.');
    }
    $root = app_update_root();
    $lockPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        . 'euphoria-update-' . hash('sha256', $root) . '.lock';
    $lock = @fopen($lockPath, 'c');
    if (!is_resource($lock) || !flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) {
            fclose($lock);
        }
        throw new RuntimeException('Another update is already running. Try again shortly.');
    }
    $temporaryDirectory = null;
    $marker = $root . '/.update-in-progress';
    $applied = [];
    $keepMaintenance = false;
    try {
        if (is_file($marker)) {
            throw new RuntimeException('A previous update left the site in maintenance mode. Check the server before retrying.');
        }
        $temporaryDirectory = app_update_temp_directory();
        $archivePath = $temporaryDirectory . '/release.zip';
        $stageDirectory = $temporaryDirectory . '/stage';
        $backupDirectory = $temporaryDirectory . '/backup';
        if (!mkdir($stageDirectory, 0700) || !mkdir($backupDirectory, 0700)) {
            throw new RuntimeException('The server could not prepare update staging folders.');
        }
        app_update_download($expectedZipball, $archivePath);
        $staged = app_update_stage_archive($archivePath, $stageDirectory);
        $newManifest = app_update_verify_manifest($staged, $tag);
        $installedManifestPath = $root . DIRECTORY_SEPARATOR . APP_UPDATE_MANIFEST;
        $installedManifest = is_file($installedManifestPath) && !is_link($installedManifestPath)
            ? app_update_parse_manifest((string) file_get_contents($installedManifestPath))
            : null;
        $obsolete = app_update_obsolete_files($installedManifest, $newManifest);

        foreach (array_keys($staged) as $relative) {
            $target = app_update_target_path($root, $relative);
            if (file_exists($target) && !is_file($target)) {
                throw new RuntimeException('The update file conflicts with an existing directory.');
            }
        }
        foreach ($obsolete as $relative) {
            app_update_target_path($root, $relative);
        }
        if (file_put_contents($marker, gmdate('Y-m-d H:i:s') . "\n", LOCK_EX) === false) {
            throw new RuntimeException('The server could not enter maintenance mode for the update.');
        }
        @chmod($marker, 0600);
        error_log('Euphoria Exchange: installing ' . $tag . '; update recovery staging directory: ' . $temporaryDirectory);

        try {
            foreach ($staged as $relative => $source) {
                $target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $parent = dirname($target);
                if (!is_dir($parent) && !mkdir($parent, 0755, true)) {
                    throw new RuntimeException('The server could not create an application folder.');
                }
                $hadOriginal = is_file($target);
                $backup = $backupDirectory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                if ($hadOriginal) {
                    $backupParent = dirname($backup);
                    if (!is_dir($backupParent) && !mkdir($backupParent, 0700, true)) {
                        throw new RuntimeException('The server could not create a rollback copy.');
                    }
                    if (!copy($target, $backup)) {
                        throw new RuntimeException('The server could not save a rollback copy.');
                    }
                }
                $temporaryTarget = @tempnam($parent, '.ee-update-');
                if ($temporaryTarget === false) {
                    throw new RuntimeException('The server could not prepare an application file for replacement.');
                }
                if (!copy($source, $temporaryTarget)) {
                    @unlink($temporaryTarget);
                    throw new RuntimeException('The server could not copy an updated application file.');
                }
                $mode = $hadOriginal ? (fileperms($target) & 0777) : 0644;
                @chmod($temporaryTarget, $mode ?: 0644);
                if (!@rename($temporaryTarget, $target)) {
                    @unlink($temporaryTarget);
                    throw new RuntimeException('The server could not replace an application file.');
                }
                $applied[] = [$target, $backup, $hadOriginal];
            }
            // Remove files this release no longer ships (backed up first, like replaced files).
            foreach ($obsolete as $relative) {
                $target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                if (!is_file($target)) {
                    continue;
                }
                $backup = $backupDirectory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $backupParent = dirname($backup);
                if (!is_dir($backupParent) && !mkdir($backupParent, 0700, true)) {
                    throw new RuntimeException('The server could not create a rollback copy.');
                }
                if (!copy($target, $backup)) {
                    throw new RuntimeException('The server could not save a rollback copy.');
                }
                if (!@unlink($target)) {
                    throw new RuntimeException('The server could not remove an old application file (' . $relative . ').');
                }
                $applied[] = [$target, $backup, true]; // rollback copies it back
            }
            $pdo = db();
            $pdo->beginTransaction();
            try {
                set_setting('updates_installed_release', $tag);
                set_setting('updates_last_checked', gmdate('Y-m-d H:i:s'));
                set_setting('updates_last_auto_check', gmdate('Y-m-d H:i:s'));
                set_setting('updates_last_error', '');
                set_setting('updates_latest_release', json_encode($release, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                $pdo->commit();
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $ex;
            }
        } catch (Throwable $ex) {
            $rollbackErrors = [];
            foreach (array_reverse($applied) as [$target, $backup, $hadOriginal]) {
                $restored = $hadOriginal ? @copy($backup, $target) : @unlink($target);
                if (!$restored) {
                    $rollbackErrors[] = basename($target);
                }
            }
            if ($rollbackErrors) {
                $keepMaintenance = true;
                error_log('Euphoria Exchange: update rollback was incomplete; recovery files retained at '
                    . $temporaryDirectory . ' for ' . implode(', ', $rollbackErrors));
                throw new RuntimeException(
                    'Update failed and rollback was incomplete for: ' . implode(', ', $rollbackErrors)
                    . '. The site remains in maintenance mode; recovery files were retained on the server.',
                    0,
                    $ex
                );
            }
            throw $ex;
        }
    } finally {
        if (!$keepMaintenance) {
            @unlink($marker);
        }
        if ($temporaryDirectory !== null && !$keepMaintenance) {
            app_update_remove_tree($temporaryDirectory);
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function app_update_install_latest(): ?string
{
    $release = app_update_check();
    if ($release === null || !app_update_is_newer($release)) {
        return null;
    }
    app_update_install($release);
    return (string) $release['tag_name'];
}

function app_update_run_automatic(): string
{
    if (setting('auto_updates') !== '1') {
        return '';
    }
    $lastCheck = strtotime((setting('updates_last_auto_check') ?? '') . ' UTC') ?: 0;
    if (time() - $lastCheck < APP_UPDATE_CHECK_INTERVAL) {
        return '';
    }
    set_setting('updates_last_auto_check', gmdate('Y-m-d H:i:s'));
    try {
        $release = app_update_fetch_latest();
        set_setting('updates_last_checked', gmdate('Y-m-d H:i:s'));
        set_setting('updates_last_error', '');
        set_setting('updates_latest_release', $release === null
            ? ''
            : json_encode($release, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if ($release === null || !app_update_is_newer($release)) {
            return '';
        }
        app_update_install($release);
        return 'Automatically updated to ' . $release['tag_name'] . '.';
    } catch (Throwable $ex) {
        $message = substr($ex->getMessage(), 0, 500);
        set_setting('updates_last_error', $message);
        error_log('Euphoria Exchange: automatic update failed: ' . $message);
        return 'Automatic update failed: ' . $message;
    }
}
