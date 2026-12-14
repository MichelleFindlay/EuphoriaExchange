<?php
declare(strict_types=1);

/*
 * Passkeys (WebAuthn): adding a passkey to an account, and signing in with one.
 *
 * Supports ES256 (P-256, used by almost all phones, laptops and password managers)
 * and RS256 (RSA, used by Windows Hello on some PCs). Attestation is not requested
 * ("none"), so any authenticator works.
 *
 * The CBOR decoding and public-key conversion were checked against real OpenSSL keys
 * and signatures before being written here.
 */

const PASSKEY_ALG_ES256 = -7;
const PASSKEY_ALG_RS256 = -257;
const PASSKEY_CHALLENGE_SECONDS = 300;
const CBOR_MAX_DEPTH = 16; // real passkey data nests 3 levels deep; this stops crafted input exhausting the stack

function b64url_encode(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function b64url_decode(string $s): string
{
    $decoded = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    return $decoded === false ? '' : $decoded;
}

/* ---------- Where passkeys are valid ---------- */

/** The "relying party" ID: this site's host name, e.g. code.lp0.uk. */
function passkey_rp_id(): string
{
    return strtolower((string) parse_url(site_url(), PHP_URL_HOST));
}

/** The exact origin browsers will report, e.g. https://code.lp0.uk */
function passkey_origin(): string
{
    $p = parse_url(site_url());
    $origin = strtolower(($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? ''));
    return isset($p['port']) ? $origin . ':' . $p['port'] : $origin;
}

/** Passkeys need HTTPS (browsers allow plain http only on localhost). */
function passkeys_available(): bool
{
    $origin = passkey_origin();
    return str_starts_with($origin, 'https://') || passkey_rp_id() === 'localhost';
}

/* ---------- CBOR (the binary format passkeys use) ---------- */

/** Decodes one CBOR item at $offset. Returns [value, newOffset]. Maps become PHP arrays. */
function cbor_decode(string $b, int $offset = 0, int $depth = 0): array
{
    if ($depth > CBOR_MAX_DEPTH) {
        throw new RuntimeException('CBOR: nested too deeply');
    }
    $len = strlen($b);
    if ($offset >= $len) {
        throw new RuntimeException('CBOR: unexpected end of data');
    }
    $ib = ord($b[$offset++]);
    $major = $ib >> 5;
    $info = $ib & 31;
    $read = function (int $n) use ($b, &$offset, $len): string {
        if ($offset + $n > $len) {
            throw new RuntimeException('CBOR: unexpected end of data');
        }
        $s = substr($b, $offset, $n);
        $offset += $n;
        return $s;
    };
    if ($info < 24) {
        $n = $info;
    } elseif ($info === 24) {
        $n = ord($read(1));
    } elseif ($info === 25) {
        $n = unpack('n', $read(2))[1];
    } elseif ($info === 26) {
        $n = unpack('N', $read(4))[1];
    } elseif ($info === 27) {
        $n = unpack('J', $read(8))[1];
    } else {
        throw new RuntimeException('CBOR: unsupported length');
    }

    switch ($major) {
        case 0:
            return [$n, $offset];
        case 1:
            return [-1 - $n, $offset];
        case 2:
        case 3:
            return [$read($n), $offset];
        case 4:
            $arr = [];
            for ($i = 0; $i < $n; $i++) {
                [$v, $offset] = cbor_decode($b, $offset, $depth + 1);
                $arr[] = $v;
            }
            return [$arr, $offset];
        case 5:
            $map = [];
            for ($i = 0; $i < $n; $i++) {
                [$k, $offset] = cbor_decode($b, $offset, $depth + 1);
                [$v, $offset] = cbor_decode($b, $offset, $depth + 1);
                if (!is_int($k) && !is_string($k)) {
                    throw new RuntimeException('CBOR: unsupported map key');
                }
                $map[$k] = $v;
            }
            return [$map, $offset];
        case 7:
            if ($info === 20) {
                return [false, $offset];
            }
            if ($info === 21) {
                return [true, $offset];
            }
            if ($info === 22) {
                return [null, $offset];
            }
    }
    throw new RuntimeException('CBOR: unsupported type');
}

/* ---------- Public keys ---------- */

function der_length(int $n): string
{
    if ($n < 128) {
        return chr($n);
    }
    $bytes = ltrim(pack('N', $n), "\0");
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function der(int $tag, string $content): string
{
    return chr($tag) . der_length(strlen($content)) . $content;
}

function der_unsigned_int(string $bytes): string
{
    $bytes = ltrim($bytes, "\0");
    if ($bytes === '') {
        $bytes = "\0";
    }
    if (ord($bytes[0]) & 0x80) {
        $bytes = "\0" . $bytes;
    }
    return der(0x02, $bytes);
}

/** Converts a COSE public key (from the passkey) to [PEM, algorithm]. */
function cose_to_pem(array $cose): array
{
    $kty = $cose[1] ?? null;
    $alg = $cose[3] ?? null;
    if ($kty === 2 && $alg === PASSKEY_ALG_ES256 && ($cose[-1] ?? null) === 1) {
        $x = $cose[-2] ?? '';
        $y = $cose[-3] ?? '';
        if (!is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
            throw new RuntimeException('Passkey: malformed EC key');
        }
        $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
    } elseif ($kty === 3 && $alg === PASSKEY_ALG_RS256) {
        $n = $cose[-1] ?? '';
        $e = $cose[-2] ?? '';
        if (!is_string($n) || !is_string($e) || strlen($n) < 256) {
            throw new RuntimeException('Passkey: malformed RSA key');
        }
        $algId = der(0x30, hex2bin('06092a864886f70d010101') . "\x05\x00");
        $key = der(0x30, der_unsigned_int($n) . der_unsigned_int($e));
        $spki = der(0x30, $algId . der(0x03, "\x00" . $key));
    } else {
        throw new RuntimeException('This kind of passkey isn\'t supported yet.');
    }
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    if (openssl_pkey_get_public($pem) === false) {
        throw new RuntimeException('Passkey: the public key couldn\'t be read');
    }
    return [$pem, (int) $alg];
}

/* ---------- Challenges ---------- */

function passkey_new_challenge(string $purpose, ?int $userId = null): string
{
    $challenge = random_bytes(32);
    $_SESSION['webauthn'] = ['challenge' => b64url_encode($challenge), 'purpose' => $purpose,
        'uid' => $userId, 'at' => time()];
    return b64url_encode($challenge);
}

/** Returns the stored challenge for this purpose and forgets it (each can be used once). */
function passkey_take_challenge(string $purpose): ?array
{
    $c = $_SESSION['webauthn'] ?? null;
    unset($_SESSION['webauthn']);
    if (!is_array($c) || $c['purpose'] !== $purpose || time() - (int) $c['at'] > PASSKEY_CHALLENGE_SECONDS) {
        return null;
    }
    return $c;
}

/** Checks clientDataJSON: right type, our challenge, our origin. */
function passkey_check_client_data(string $clientDataJson, string $type, string $challenge): void
{
    $cd = json_decode($clientDataJson, true);
    if (!is_array($cd)) {
        throw new RuntimeException('Passkey: unreadable response');
    }
    if (($cd['type'] ?? '') !== $type) {
        throw new RuntimeException('Passkey: wrong kind of response');
    }
    if (!hash_equals($challenge, (string) ($cd['challenge'] ?? ''))) {
        throw new RuntimeException('Passkey: this request has expired. Please try again.');
    }
    if (strtolower((string) ($cd['origin'] ?? '')) !== passkey_origin()) {
        throw new RuntimeException('Passkey: the site address doesn\'t match. Check the site address in admin → Email.');
    }
}

/** Parses authenticator data. Returns [flags, signCount, credentialId|null, cosePublicKey|null]. */
function passkey_parse_auth_data(string $ad): array
{
    if (strlen($ad) < 37) {
        throw new RuntimeException('Passkey: authenticator data too short');
    }
    if (!hash_equals(hash('sha256', passkey_rp_id(), true), substr($ad, 0, 32))) {
        throw new RuntimeException('Passkey: this passkey belongs to a different site');
    }
    $flags = ord($ad[32]);
    $signCount = unpack('N', substr($ad, 33, 4))[1];
    $credId = null;
    $cose = null;
    if ($flags & 0x40) { // attested credential data present (when adding a passkey)
        if (strlen($ad) < 55) {
            throw new RuntimeException('Passkey: credential data too short');
        }
        $idLen = unpack('n', substr($ad, 53, 2))[1];
        $credId = substr($ad, 55, $idLen);
        [$cose] = cbor_decode($ad, 55 + $idLen);
        if (!is_array($cose)) {
            throw new RuntimeException('Passkey: unreadable public key');
        }
    }
    return [$flags, $signCount, $credId, $cose];
}

/* ---------- Adding a passkey ---------- */

/** A per-member random ID for passkeys (never their username or email). */
function passkey_user_handle(array $user): string
{
    if (!empty($user['webauthn_handle'])) {
        return $user['webauthn_handle'];
    }
    $handle = b64url_encode(random_bytes(16));
    db()->prepare('UPDATE users SET webauthn_handle = ? WHERE id = ?')->execute([$handle, $user['id']]);
    return $handle;
}

function passkey_registration_options(array $user): array
{
    $stmt = db()->prepare('SELECT credential_id, transports FROM passkeys WHERE user_id = ?');
    $stmt->execute([$user['id']]);
    $exclude = array_map(fn ($r) => ['type' => 'public-key', 'id' => $r['credential_id'],
        'transports' => array_values(array_filter(explode(',', (string) $r['transports'])))], $stmt->fetchAll());

    return [
        'challenge' => passkey_new_challenge('register', (int) $user['id']),
        'rp' => ['name' => site_name(), 'id' => passkey_rp_id()],
        'user' => [
            'id' => passkey_user_handle($user),
            'name' => $user['username'],
            'displayName' => $user['display_name'],
        ],
        'pubKeyCredParams' => [
            ['type' => 'public-key', 'alg' => PASSKEY_ALG_ES256],
            ['type' => 'public-key', 'alg' => PASSKEY_ALG_RS256],
        ],
        'authenticatorSelection' => ['residentKey' => 'preferred', 'requireResidentKey' => false, 'userVerification' => 'preferred'],
        'excludeCredentials' => $exclude,
        'attestation' => 'none',
        'timeout' => PASSKEY_CHALLENGE_SECONDS * 1000,
    ];
}

/** Verifies a new passkey from the browser and saves it. */
function passkey_register(array $user, array $in, string $name): void
{
    $c = passkey_take_challenge('register');
    if ($c === null || (int) $c['uid'] !== (int) $user['id']) {
        throw new RuntimeException('That took too long. Please try adding the passkey again.');
    }
    $clientData = b64url_decode((string) ($in['clientDataJSON'] ?? ''));
    passkey_check_client_data($clientData, 'webauthn.create', $c['challenge']);

    [$att] = cbor_decode(b64url_decode((string) ($in['attestationObject'] ?? '')));
    if (!is_array($att) || !is_string($att['authData'] ?? null)) {
        throw new RuntimeException('Passkey: unreadable response');
    }
    [$flags, $signCount, $credId, $cose] = passkey_parse_auth_data($att['authData']);
    if (!($flags & 0x01)) {
        throw new RuntimeException('Passkey: you need to confirm on your device');
    }
    if ($credId === null || $cose === null || $credId === '' || strlen($credId) > 1023) {
        throw new RuntimeException('Passkey: no credential was created');
    }
    if (b64url_encode($credId) !== (string) ($in['id'] ?? '')) {
        throw new RuntimeException('Passkey: the response doesn\'t match');
    }
    [$pem, $alg] = cose_to_pem($cose);

    $transports = implode(',', array_filter(
        is_array($in['transports'] ?? null) ? $in['transports'] : [],
        fn ($t) => is_string($t) && preg_match('/^[a-z-]{2,20}$/', $t)
    ));
    $name = mb_substr(trim($name), 0, 60) ?: 'Passkey';
    db()->prepare('INSERT INTO passkeys (user_id, credential_id, public_key, algorithm, sign_count, name, transports)
                   VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$user['id'], b64url_encode($credId), $pem, $alg, $signCount, $name, $transports]);
}

/* ---------- Signing in with a passkey ---------- */

/**
 * Options for signing in. With a member (second step after the password) only their
 * passkeys are offered; without one (passkey-only sign-in) the browser offers any
 * passkey it has for this site.
 */
function passkey_login_options(?array $user, string $purpose = ''): array
{
    // 'second-step' (after a password), 'sign-in' (a passkey alone) or 'reauth' (an admin
    // confirming it's them before a sensitive change, like retyping the password).
    $purpose = $purpose !== '' ? $purpose : ($user ? 'second-step' : 'sign-in');
    $allow = [];
    if ($user !== null) {
        $stmt = db()->prepare('SELECT credential_id, transports FROM passkeys WHERE user_id = ?');
        $stmt->execute([$user['id']]);
        $allow = array_map(fn ($r) => ['type' => 'public-key', 'id' => $r['credential_id'],
            'transports' => array_values(array_filter(explode(',', (string) $r['transports'])))], $stmt->fetchAll());
    }
    return [
        'challenge' => passkey_new_challenge($purpose, $user ? (int) $user['id'] : null),
        'rpId' => passkey_rp_id(),
        'allowCredentials' => $allow,
        // A passkey on its own (or standing in for the password) must prove it's you (fingerprint, face or PIN).
        'userVerification' => $purpose === 'second-step' ? 'preferred' : 'required',
        'timeout' => PASSKEY_CHALLENGE_SECONDS * 1000,
    ];
}

/**
 * Verifies a passkey sign-in. $purpose is 'second-step', 'sign-in' or 'reauth'.
 * Returns the member it belongs to.
 */
function passkey_verify_login(array $in, string $purpose): array
{
    $c = passkey_take_challenge($purpose);
    if ($c === null) {
        throw new RuntimeException('That took too long. Please try again.');
    }
    $credIdB64 = (string) ($in['id'] ?? '');
    $stmt = db()->prepare('SELECT * FROM passkeys WHERE credential_id = ?');
    $stmt->execute([$credIdB64]);
    $pk = $stmt->fetch();
    if (!$pk) {
        throw new RuntimeException('That passkey isn\'t registered here. It may have been removed.');
    }
    if (($purpose === 'second-step' || $purpose === 'reauth') && (int) $pk['user_id'] !== (int) $c['uid']) {
        throw new RuntimeException('That passkey belongs to a different account.');
    }

    $clientData = b64url_decode((string) ($in['clientDataJSON'] ?? ''));
    passkey_check_client_data($clientData, 'webauthn.get', $c['challenge']);
    $authData = b64url_decode((string) ($in['authenticatorData'] ?? ''));
    [$flags, $signCount] = passkey_parse_auth_data($authData);
    if (!($flags & 0x01)) {
        throw new RuntimeException('Passkey: you need to confirm on your device');
    }
    if (($purpose === 'sign-in' || $purpose === 'reauth') && !($flags & 0x04)) {
        throw new RuntimeException('Your device didn\'t confirm it\'s you (fingerprint, face or PIN). Please try again.');
    }

    $signature = b64url_decode((string) ($in['signature'] ?? ''));
    $ok = openssl_verify($authData . hash('sha256', $clientData, true), $signature, $pk['public_key'], OPENSSL_ALGO_SHA256);
    if ($ok !== 1) {
        throw new RuntimeException('Passkey: the signature didn\'t check out.');
    }

    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$pk['user_id']]);
    $user = $stmt->fetch();
    if (!$user) {
        throw new RuntimeException('That account no longer exists.');
    }
    if (!empty($in['userHandle']) && !empty($user['webauthn_handle'])
        && !hash_equals($user['webauthn_handle'], (string) $in['userHandle'])) {
        throw new RuntimeException('That passkey belongs to a different account.');
    }

    // A counter that goes backwards suggests a cloned key. (Many passkeys always send 0.)
    if ($signCount > 0 || (int) $pk['sign_count'] > 0) {
        if ($signCount <= (int) $pk['sign_count']) {
            error_log('Euphoria Exchange: passkey ' . $pk['id'] . ' counter went backwards; sign-in refused.');
            throw new RuntimeException('This passkey couldn\'t be trusted. Please use another way to sign in.');
        }
    }
    db()->prepare('UPDATE passkeys SET sign_count = ?, last_used_at = UTC_TIMESTAMP() WHERE id = ?')
        ->execute([$signCount, $pk['id']]);
    return $user;
}

/** The member's passkeys, newest first. */
function user_passkeys(int $userId): array
{
    $stmt = db()->prepare('SELECT id, name, created_at, last_used_at FROM passkeys WHERE user_id = ? ORDER BY created_at DESC');
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}
