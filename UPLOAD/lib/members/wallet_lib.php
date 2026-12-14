<?php
declare(strict_types=1);

/*
 * Wallet passes: a member card with the profile QR code, for Apple Wallet (a signed .pkpass
 * file) and Google Wallet (a signed "Save to Google Wallet" link). Each needs the site's own
 * account with Apple or Google, set up by an admin in Settings → Connections → Wallet passes; until then
 * the buttons don't appear. Passes are made when asked for and never stored.
 */

const WALLET_PASS_COLOUR = '#6242a6';    // the site's theme colour
const WALLET_GOOGLE_CLASS = 'profile_card';
const WALLET_CERT_WARN_DAYS = 30;     // warn admins (Overview) this many days before a certificate runs out

/** The Apple Wallet settings: pass type ID, team ID, certificate and key (PEM), Apple's WWDR certificate (PEM). */
function wallet_apple_settings(): array
{
    return [
        'pass_type_id' => trim(setting('wallet_apple_pass_type_id') ?? ''),
        'team_id'      => trim(setting('wallet_apple_team_id') ?? ''),
        'cert'         => setting('wallet_apple_cert') ?? '',
        'key'          => setting('wallet_apple_key') ?? '',
        'wwdr'         => setting('wallet_apple_wwdr') ?? '',
    ];
}

function wallet_apple_ready(?array $s = null): bool
{
    $s ??= wallet_apple_settings();
    return function_exists('openssl_pkcs7_sign') && class_exists('ZipArchive')
        && $s['pass_type_id'] !== '' && $s['team_id'] !== '' && $s['cert'] !== '' && $s['key'] !== '' && $s['wwdr'] !== '';
}

/** The Google Wallet settings: issuer ID, and the service account's email and private key (PEM). */
function wallet_google_settings(): array
{
    return [
        'issuer_id'    => trim(setting('wallet_google_issuer_id') ?? ''),
        'client_email' => trim(setting('wallet_google_client_email') ?? ''),
        'private_key'  => setting('wallet_google_private_key') ?? '',
    ];
}

function wallet_google_ready(?array $s = null): bool
{
    $s ??= wallet_google_settings();
    return function_exists('openssl_sign') && $s['issuer_id'] !== '' && $s['client_email'] !== '' && $s['private_key'] !== '';
}

/** A Pass Type ID looks like "pass.uk.example.exchange"; a Team ID is 10 letters and numbers. */
function wallet_apple_ids_problem(string $passTypeId, string $teamId): string
{
    if ($passTypeId !== '' && !preg_match('/^pass\.[A-Za-z0-9.-]+$/', $passTypeId)) {
        return 'The Pass Type ID starts with "pass.", like pass.uk.example.exchange (Apple Developer → Identifiers → Pass Type IDs).';
    }
    if ($teamId !== '' && !preg_match('/^[A-Z0-9]{10}$/', $teamId)) {
        return 'The Team ID is 10 capital letters and numbers (Apple Developer → Membership details).';
    }
    return '';
}

/**
 * Reads the pass certificate exported from Keychain Access as a .p12 file: [certificate PEM,
 * key PEM, problem]. The key is kept unencrypted in the settings, like the other secrets.
 */
function wallet_read_p12(string $p12, string $password): array
{
    $certs = [];
    if (!openssl_pkcs12_read($p12, $certs, $password)) {
        return ['', '', 'That certificate file couldn\'t be opened. Check the password. If it\'s right, the file may use old encryption: '
            . 're-export it from Keychain Access, or convert it with "openssl pkcs12 -legacy -in old.p12 -nodes | openssl pkcs12 -export -out new.p12".'];
    }
    $key = '';
    if (!openssl_pkey_export($certs['pkey'], $key)) {
        return ['', '', 'The private key in that certificate file couldn\'t be read.'];
    }
    $info = openssl_x509_parse($certs['cert']);
    if (!is_array($info) || !str_contains((string) ($info['subject']['UID'] ?? $info['subject']['CN'] ?? ''), 'pass.')) {
        return ['', '', 'That doesn\'t look like a Pass Type ID certificate. Make one at Apple Developer → Certificates → Pass Type ID Certificate.'];
    }
    return [(string) $certs['cert'], $key, ''];
}

/** Apple's WWDR intermediate certificate, from a .cer (DER) or PEM file, as PEM; '' if it isn't one. */
function wallet_read_wwdr(string $file): string
{
    $pem = str_contains($file, '-----BEGIN CERTIFICATE-----') ? $file
        : "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($file), 64, "\n") . "-----END CERTIFICATE-----\n";
    $info = openssl_x509_parse($pem);
    return is_array($info) && str_contains((string) ($info['subject']['CN'] ?? ''), 'Apple') ? $pem : '';
}

/** Reads a Google service account key (the JSON file): [client email, private key PEM, problem]. */
function wallet_read_google_key(string $json): array
{
    $data = json_decode($json, true);
    if (!is_array($data) || ($data['type'] ?? '') !== 'service_account' || !is_string($data['client_email'] ?? null) || !is_string($data['private_key'] ?? null)) {
        return ['', '', 'That isn\'t a service account key. In Google Cloud: IAM & Admin → Service accounts → your account → Keys → Add key → JSON.'];
    }
    if (openssl_pkey_get_private($data['private_key']) === false) {
        return ['', '', 'The private key in that file couldn\'t be read.'];
    }
    return [$data['client_email'], $data['private_key'], ''];
}

/** "Name, expires 3 Mar 2027" for a saved certificate, or ''. */
function wallet_cert_summary(string $pem): string
{
    $info = $pem !== '' ? openssl_x509_parse($pem) : false;
    if (!is_array($info)) {
        return '';
    }
    $name = (string) ($info['subject']['UID'] ?? $info['subject']['CN'] ?? 'Certificate');
    $expires = wallet_cert_expires($pem);
    return $name . ($expires ? ', ' . ($expires < time() ? 'expired ' : 'expires ') . date('j M Y', $expires) : '');
}

/** When a saved certificate stops working (a Unix time), or 0 if it can't be read. */
function wallet_cert_expires(string $pem): int
{
    $info = $pem !== '' && function_exists('openssl_x509_parse') ? openssl_x509_parse($pem) : false;
    return is_array($info) ? (int) ($info['validTo_time_t'] ?? 0) : 0;
}

/**
 * Saved Apple Wallet certificates that have run out, or will within WALLET_CERT_WARN_DAYS, for the
 * admin Overview: "The Apple Wallet pass certificate expires on 3 March 2027." Apple's run for a year.
 */
function wallet_cert_warnings(?array $apple = null, ?int $now = null): array
{
    $apple ??= wallet_apple_settings();
    $now ??= time();
    $warnings = [];
    foreach (['cert' => 'Apple Wallet pass certificate', 'wwdr' => 'Apple WWDR certificate'] as $field => $what) {
        $expires = wallet_cert_expires((string) ($apple[$field] ?? ''));
        if ($expires && $expires < $now) {
            $warnings[] = 'The ' . $what . ' expired on ' . date('j F Y', $expires) . ', so Apple Wallet cards can\'t be made.';
        } elseif ($expires && $expires < $now + WALLET_CERT_WARN_DAYS * 86400) {
            $warnings[] = 'The ' . $what . ' expires on ' . date('j F Y', $expires) . '. Make a new one at developer.apple.com and upload it.';
        }
    }
    return $warnings;
}

/** What a member's profile card shows. Nothing more than the profile page itself does. */
function wallet_profile_pass(array $member): array
{
    $since = !empty($member['created_at']) ? date('F Y', (int) strtotime((string) $member['created_at'] . ' UTC')) : '';
    return [
        'serial'  => 'profile-' . (int) $member['id'],
        'site'    => site_name(),
        'name'    => (string) $member['display_name'],
        'since'   => $since,
        'link'    => site_url('member?id=' . (int) $member['id']),
        'about'   => 'Scan to open ' . $member['display_name'] . '\'s profile on ' . site_name() . '.',
        'logo'    => site_url('icons/icon-192.png'),
    ];
}

/** "#6242a6" as Apple's "rgb(98, 66, 166)". */
function wallet_rgb(string $hex): string
{
    [$r, $g, $b] = array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    return "rgb($r, $g, $b)";
}

/** The site icon as a square PNG of this size (scaled when GD is available, otherwise as it is). */
function wallet_icon_png(int $size): string
{
    $source = __DIR__ . '/../../icons/icon-192.png';
    $png = (string) @file_get_contents($source);
    if ($png === '' || !function_exists('imagecreatefromstring')) {
        return $png;
    }
    $image = @imagecreatefromstring($png);
    if ($image === false) {
        return $png;
    }
    $scaled = imagescale($image, $size, $size);
    if ($scaled === false) {
        return $png;
    }
    imagesavealpha($scaled, true);
    ob_start();
    imagepng($scaled);
    return (string) ob_get_clean();
}

/** The pass.json for Apple Wallet. */
function wallet_apple_pass_json(array $pass, array $s): string
{
    $pkpass = [
        'formatVersion'      => 1,
        'passTypeIdentifier' => $s['pass_type_id'],
        'teamIdentifier'     => $s['team_id'],
        'serialNumber'       => $pass['serial'],
        'organizationName'   => $pass['site'],
        'description'        => $pass['site'] . ' profile card',
        'logoText'           => $pass['site'],
        'backgroundColor'    => wallet_rgb(WALLET_PASS_COLOUR),
        'foregroundColor'    => 'rgb(255, 255, 255)',
        'labelColor'         => 'rgb(226, 214, 255)',
        'sharingProhibited'  => true,
        'barcodes'           => [['format' => 'PKBarcodeFormatQR', 'message' => $pass['link'], 'messageEncoding' => 'iso-8859-1']],
        'generic'            => [
            'primaryFields'   => [['key' => 'name', 'label' => 'Member', 'value' => $pass['name']]],
            'secondaryFields' => $pass['since'] !== '' ? [['key' => 'since', 'label' => 'Member since', 'value' => $pass['since']]] : [],
            'backFields'      => [['key' => 'about', 'label' => 'About this card', 'value' => $pass['about'] . ' ' . $pass['link']]],
        ],
    ];
    return (string) json_encode($pkpass, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}

/**
 * Signs a pass's manifest: a detached PKCS#7 signature (DER) with the pass certificate, including
 * Apple's WWDR certificate, as Wallet requires.
 */
function wallet_apple_sign(string $manifest, array $s): string
{
    $dir = sys_get_temp_dir();
    $in = (string) tempnam($dir, 'eew');
    $out = (string) tempnam($dir, 'eew');
    $wwdr = (string) tempnam($dir, 'eew');
    try {
        file_put_contents($in, $manifest);
        file_put_contents($wwdr, $s['wwdr']);
        if (!openssl_pkcs7_sign($in, $out, $s['cert'], $s['key'], [], PKCS7_BINARY | PKCS7_DETACHED, $wwdr)) {
            throw new RuntimeException('The pass couldn\'t be signed: ' . (openssl_error_string() ?: 'check the certificate and key'));
        }
        // The S/MIME output's "smime.p7s" part is the signature, in base64.
        $smime = (string) file_get_contents($out);
        $start = strpos($smime, 'filename="smime.p7s"');
        if ($start === false) {
            throw new RuntimeException('The pass couldn\'t be signed: unexpected signature output.');
        }
        $part = substr($smime, $start + strlen('filename="smime.p7s"'));
        $end = strpos($part, '------');
        $der = base64_decode((string) preg_replace('/\s+/', '', $end === false ? $part : substr($part, 0, $end)), true);
        if ($der === false || $der === '') {
            throw new RuntimeException('The pass couldn\'t be signed: unexpected signature output.');
        }
        return $der;
    } finally {
        @unlink($in);
        @unlink($out);
        @unlink($wwdr);
    }
}

/** A signed Apple Wallet pass (.pkpass: a zip of pass.json, images, manifest and signature). */
function wallet_apple_pkpass(array $pass, array $s): string
{
    $files = [
        'pass.json'    => wallet_apple_pass_json($pass, $s),
        'icon.png'     => wallet_icon_png(29),
        'icon@2x.png'  => wallet_icon_png(58),
        'icon@3x.png'  => wallet_icon_png(87),
        'logo.png'     => wallet_icon_png(50),
        'logo@2x.png'  => wallet_icon_png(100),
    ];
    $manifest = (string) json_encode(array_map('sha1', $files), JSON_UNESCAPED_SLASHES);
    $files['manifest.json'] = $manifest;
    $files['signature'] = wallet_apple_sign($manifest, $s);
    $zipPath = (string) tempnam(sys_get_temp_dir(), 'eew');
    try {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The pass file couldn\'t be made.');
        }
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        return (string) file_get_contents($zipPath);
    } finally {
        @unlink($zipPath);
    }
}

/** An object or class ID for Google Wallet: the issuer ID, a dot, and letters, numbers, ".", "_" or "-". */
function wallet_google_id(string $issuerId, string $suffix): string
{
    return $issuerId . '.' . preg_replace('/[^A-Za-z0-9._-]/', '_', $suffix);
}

/** The "Save to Google Wallet" link: a signed JWT that creates the card (and its class) when saved. */
function wallet_google_save_url(array $pass, array $s, string $origin): string
{
    $text = static fn (string $value): array => ['defaultValue' => ['language' => 'en-GB', 'value' => $value]];
    $classId = wallet_google_id($s['issuer_id'], WALLET_GOOGLE_CLASS);
    $object = [
        'id'                 => wallet_google_id($s['issuer_id'], $pass['serial']),
        'classId'            => $classId,
        'state'              => 'ACTIVE',
        'cardTitle'          => $text($pass['site']),
        'header'             => $text($pass['name']),
        'subheader'          => $text('Member'),
        'hexBackgroundColor' => WALLET_PASS_COLOUR,
        'barcode'            => ['type' => 'QR_CODE', 'value' => $pass['link']],
        'textModulesData'    => array_values(array_filter([
            $pass['since'] !== '' ? ['id' => 'since', 'header' => 'Member since', 'body' => $pass['since']] : null,
            ['id' => 'about', 'header' => 'About this card', 'body' => $pass['about']],
        ])),
    ];
    if (str_starts_with((string) ($pass['logo'] ?? ''), 'https://')) { // Google only fetches logos over HTTPS
        $object['logo'] = ['sourceUri' => ['uri' => $pass['logo']], 'contentDescription' => $text($pass['site'])];
    }
    $claims = [
        'iss'     => $s['client_email'],
        'aud'     => 'google',
        'typ'     => 'savetowallet',
        'iat'     => time(),
        'origins' => [$origin],
        'payload' => ['genericClasses' => [['id' => $classId]], 'genericObjects' => [$object]],
    ];
    $b64 = static fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    $unsigned = $b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64((string) json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $key = openssl_pkey_get_private($s['private_key']);
    $signature = '';
    if ($key === false || !openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('The Google Wallet link couldn\'t be signed. Check the service account key in Settings → Connections → Wallet passes.');
    }
    return 'https://pay.google.com/gp/v/save/' . $unsigned . '.' . $b64($signature);
}
