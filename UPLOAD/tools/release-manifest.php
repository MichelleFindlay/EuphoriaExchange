<?php
declare(strict_types=1);

/*
 * Signs releases so sites only install code you published (see lib/core/updates_lib.php).
 *
 *   php tools/release-manifest.php keygen ~/.config/euphoria-release.key
 *       Makes a signing key. Keep the key file private and backed up, and never commit it.
 *       Paste the printed public key into APP_UPDATE_PUBLIC_KEY in lib/core/updates_lib.php.
 *
 *   php tools/release-manifest.php build v1.2.0 --key ~/.config/euphoria-release.key
 *       Writes release-manifest.json (the SHA-256 of every tracked file) and
 *       release-manifest.sig. Run it on a clean checkout, then commit both files and tag.
 *
 *   php tools/release-manifest.php verify
 *       Checks the committed manifest and signature against the working tree and the
 *       public key in lib/core/updates_lib.php.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
// Only the constants and pure functions are used; nothing here touches the database.
require $root . '/lib/core/updates_lib.php';

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function need_sodium(): void
{
    if (!function_exists('sodium_crypto_sign_detached')) {
        fail('This needs the PHP sodium extension.');
    }
}

/** Runs git in the repository and returns its output. */
function git(string $root, array $args): string
{
    $command = array_merge(['git', '-C', $root], $args);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        fail('Could not run git.');
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        fail('git ' . implode(' ', $args) . ' failed: ' . trim($err));
    }
    return $out;
}

/** [path => sha256] for every tracked file, as GitHub's archive of the tag will contain them. */
function tracked_file_hashes(string $root): array
{
    $attributes = $root . '/.gitattributes';
    if (is_file($attributes) && str_contains((string) file_get_contents($attributes), 'export-ignore')) {
        fail('.gitattributes uses export-ignore, which this tool does not handle yet.');
    }
    $files = [];
    foreach (array_filter(explode("\0", git($root, ['ls-files', '-z']))) as $path) {
        if ($path === APP_UPDATE_MANIFEST || $path === APP_UPDATE_SIGNATURE) {
            continue;
        }
        if (!app_update_safe_relative_path($path)) {
            fail('Unsupported file name: ' . $path);
        }
        $full = $root . '/' . $path;
        if (is_link($full) || !is_file($full)) {
            fail('Releases can only contain regular files: ' . $path);
        }
        $files[$path] = hash_file('sha256', $full);
    }
    ksort($files, SORT_STRING);
    return $files;
}

$command = $argv[1] ?? '';

if ($command === 'keygen') {
    need_sodium();
    $keyFile = $argv[2] ?? '';
    if ($keyFile === '') {
        fail('Usage: php tools/release-manifest.php keygen <path-outside-the-repository>');
    }
    $absolute = realpath(dirname($keyFile));
    if ($absolute === false) {
        fail('The folder for the key file does not exist.');
    }
    if (str_starts_with($absolute . '/', $root . '/')) {
        fail('Keep the signing key outside the repository, so it can never be committed.');
    }
    if (file_exists($keyFile)) {
        fail('That key file already exists; refusing to overwrite it.');
    }
    $keypair = sodium_crypto_sign_keypair();
    $old = umask(0077);
    $written = file_put_contents($keyFile, base64_encode(sodium_crypto_sign_secretkey($keypair)) . "\n", LOCK_EX);
    umask($old);
    if ($written === false) {
        fail('Could not write the key file.');
    }
    chmod($keyFile, 0600);
    echo "Secret key saved to {$keyFile} (keep it private and backed up).\n";
    echo "Public key for APP_UPDATE_PUBLIC_KEY in lib/core/updates_lib.php:\n\n";
    echo base64_encode(sodium_crypto_sign_publickey($keypair)), "\n";
    exit(0);
}

if ($command === 'build') {
    $tag = $argv[2] ?? '';
    if (!preg_match(APP_UPDATE_TAG_PATTERN, $tag)) {
        fail('Usage: php tools/release-manifest.php build <tag, e.g. v1.2.0> [--key <secret key file>]');
    }
    if (APP_VERSION !== $tag) {
        fwrite(STDERR, "Note: APP_VERSION in lib/core/updates_lib.php is " . APP_VERSION . ", not {$tag}.\n");
    }
    $dirty = array_filter(explode("\n", git($root, ['status', '--porcelain'])), static fn (string $line): bool =>
        $line !== '' && !str_ends_with($line, ' ' . APP_UPDATE_MANIFEST) && !str_ends_with($line, ' ' . APP_UPDATE_SIGNATURE));
    if ($dirty) {
        fail("Commit or stash your changes first, so the manifest matches what gets tagged:\n" . implode("\n", $dirty));
    }
    $manifest = json_encode(['version' => $tag, 'files' => tracked_file_hashes($root)],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    file_put_contents($root . '/' . APP_UPDATE_MANIFEST, $manifest);
    echo 'Wrote ' . APP_UPDATE_MANIFEST . "\n";

    $keyIndex = array_search('--key', $argv, true);
    if ($keyIndex === false) {
        echo "Not signed (no --key given). Sites with APP_UPDATE_PUBLIC_KEY set will refuse this release.\n";
        exit(0);
    }
    need_sodium();
    $secret = base64_decode(trim((string) @file_get_contents((string) ($argv[$keyIndex + 1] ?? ''))), true);
    if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        fail('Could not read the signing key.');
    }
    $signature = base64_encode(sodium_crypto_sign_detached($manifest, $secret));
    $publicKey = base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
    sodium_memzero($secret);
    file_put_contents($root . '/' . APP_UPDATE_SIGNATURE, $signature . "\n");
    echo 'Wrote ' . APP_UPDATE_SIGNATURE . "\n";
    if (APP_UPDATE_PUBLIC_KEY !== $publicKey) {
        fwrite(STDERR, "Warning: this key doesn't match APP_UPDATE_PUBLIC_KEY in lib/core/updates_lib.php.\n"
            . "Its public key is: {$publicKey}\n");
    }
    echo "Next: git add " . APP_UPDATE_MANIFEST . ' ' . APP_UPDATE_SIGNATURE . ", commit, then tag {$tag}.\n";
    exit(0);
}

if ($command === 'verify') {
    $manifestJson = @file_get_contents($root . '/' . APP_UPDATE_MANIFEST);
    $manifest = is_string($manifestJson) ? app_update_parse_manifest($manifestJson) : null;
    if ($manifest === null) {
        fail('No readable ' . APP_UPDATE_MANIFEST . '.');
    }
    if (APP_UPDATE_PUBLIC_KEY === '') {
        echo "APP_UPDATE_PUBLIC_KEY is empty, so the signature isn't checked.\n";
    } elseif (!app_update_signature_valid($manifestJson, (string) @file_get_contents($root . '/' . APP_UPDATE_SIGNATURE), APP_UPDATE_PUBLIC_KEY)) {
        fail('The signature does not match APP_UPDATE_PUBLIC_KEY.');
    } else {
        echo "Signature OK.\n";
    }
    if ($manifest['files'] !== tracked_file_hashes($root)) {
        fail('The manifest does not match the working tree. Rebuild it with "build".');
    }
    echo "Manifest for {$manifest['version']} matches the working tree.\n";
    exit(0);
}

fail("Usage: php tools/release-manifest.php keygen|build|verify (see the top of this file)");
