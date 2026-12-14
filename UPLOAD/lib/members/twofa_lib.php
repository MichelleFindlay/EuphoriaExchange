<?php
declare(strict_types=1);

/*
 * Two-factor sign-in: authenticator app codes (TOTP, RFC 6238), recovery codes,
 * and the "second step" of logging in. Passkeys live in webauthn_lib.php.
 */

const TOTP_PERIOD = 30;
const TOTP_DIGITS = 6;
const RECOVERY_CODE_COUNT = 10;
const TWOFA_LOGIN_MINUTES = 10;   // how long the second step stays open after the password
const TWOFA_MAX_TRIES = 5;

/* ---------- Base32 (authenticator app secrets) ---------- */

function base32_encode(string $bin): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $bits .= str_repeat('0', (5 - strlen($bits) % 5) % 5);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alphabet[bindec($chunk)];
    }
    return $out;
}

function base32_decode(string $s): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $s = rtrim(strtoupper(str_replace([' ', '-'], '', $s)), '=');
    $bits = '';
    foreach (str_split($s) as $c) {
        $i = strpos($alphabet, $c);
        if ($i === false) {
            return '';
        }
        $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    for ($i = 0; $i + 8 <= strlen($bits); $i += 8) {
        $out .= chr(bindec(substr($bits, $i, 8)));
    }
    return $out;
}

/* ---------- Authenticator app codes ---------- */

/** The code for one 30-second time step (checked against the RFC 6238 test values). */
function totp_code(string $secretBase32, int $step): string
{
    $hash = hash_hmac('sha1', pack('J', $step), base32_decode($secretBase32), true);
    $offset = ord($hash[19]) & 0x0F;
    $value = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;
    return str_pad((string) ($value % (10 ** TOTP_DIGITS)), TOTP_DIGITS, '0', STR_PAD_LEFT);
}

function new_totp_secret(): string
{
    return base32_encode(random_bytes(20));
}

/**
 * Checks a code against the current time step and one either side (for clock drift).
 * Returns the matching time step, or null. Callers must reject steps already used.
 */
function totp_match(string $secretBase32, string $code, ?int $lastUsedStep = null): ?int
{
    $code = preg_replace('/\D/', '', $code);
    if (strlen((string) $code) !== TOTP_DIGITS) {
        return null;
    }
    $now = intdiv(time(), TOTP_PERIOD);
    foreach ([$now - 1, $now, $now + 1] as $step) {
        if ($lastUsedStep !== null && $step <= $lastUsedStep) {
            continue; // already used: stops a code being replayed
        }
        if (hash_equals(totp_code($secretBase32, $step), (string) $code)) {
            return $step;
        }
    }
    return null;
}

/** The otpauth:// link authenticator apps understand (also shown as a QR code). */
function totp_uri(array $user, string $secret): string
{
    $issuer = site_name();
    return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($user['username'])
        . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer);
}

/* ---------- Recovery codes ---------- */

function normalise_recovery_code(string $code): string
{
    return strtolower((string) preg_replace('/[^a-z0-9]/i', '', $code));
}

/** Replaces a member's recovery codes and returns the new ones (shown once). */
function new_recovery_codes(int $userId): array
{
    $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789'; // no look-alikes (0/o, 1/l/i)
    $codes = [];
    for ($i = 0; $i < RECOVERY_CODE_COUNT; $i++) {
        $raw = '';
        for ($j = 0; $j < 10; $j++) {
            $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5);
    }
    db()->prepare('DELETE FROM recovery_codes WHERE user_id = ?')->execute([$userId]);
    $insert = db()->prepare('INSERT INTO recovery_codes (user_id, code_hash) VALUES (?, ?)');
    foreach ($codes as $c) {
        $insert->execute([$userId, hash('sha256', normalise_recovery_code($c))]);
    }
    return $codes;
}

/** The recovery codes as a text file, for the Download button where they're shown (once). */
function recovery_codes_text(array $user, array $codes): string
{
    $lines = [
        site_name() . ': backup (recovery) codes',
        'Account: @' . $user['username'],
        'Made: ' . (new DateTimeImmutable('now', site_tz()))->format('j F Y, g:ia'),
        '',
        'If you lose your phone or passkey, each code lets you sign in once,',
        'in place of the second step. Making new codes stops these working.',
        '',
    ];
    foreach ($codes as $code) {
        $lines[] = '  ' . $code;
    }
    $lines[] = '';
    $lines[] = 'Keep this file somewhere safe and private. Anyone with it and your password can sign in.';
    return implode("\r\n", $lines) . "\r\n";
}

function recovery_codes_filename(): string
{
    $site = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', site_name()), '-');
    return ($site !== '' ? $site : 'site') . '-recovery-codes.txt';
}

function recovery_codes_download_url(array $user, array $codes): string
{
    return 'data:text/plain;charset=utf-8,' . rawurlencode(recovery_codes_text($user, $codes));
}

function recovery_codes_left(int $userId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM recovery_codes WHERE user_id = ? AND used_at IS NULL');
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}

/** Uses up a recovery code. Returns true if it was valid and unused. */
function use_recovery_code(int $userId, string $code): bool
{
    $stmt = db()->prepare('UPDATE recovery_codes SET used_at = UTC_TIMESTAMP()
                           WHERE user_id = ? AND code_hash = ? AND used_at IS NULL LIMIT 1');
    $stmt->execute([$userId, hash('sha256', normalise_recovery_code($code))]);
    return $stmt->rowCount() === 1;
}

/* ---------- Status ---------- */

function passkey_count(int $userId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM passkeys WHERE user_id = ?');
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}

/** True when this member must complete a second step after their password. */
function has_two_factor(array $user): bool
{
    return !empty($user['totp_secret']) || passkey_count((int) $user['id']) > 0;
}

/** Removes every second-step method (used by admins when someone is locked out). */
function reset_two_factor(int $userId): void
{
    db()->prepare('UPDATE users SET totp_secret = NULL, totp_last_step = NULL WHERE id = ?')->execute([$userId]);
    db()->prepare('DELETE FROM passkeys WHERE user_id = ?')->execute([$userId]);
    db()->prepare('DELETE FROM recovery_codes WHERE user_id = ?')->execute([$userId]);
}

/** Emails a member about a security change on their account (if email is set up). */
function security_email(array $user, string $what): void
{
    if (!function_exists('mail_enabled') || !mail_enabled()) {
        return;
    }
    $site = site_name();
    send_email($user['email'], "Security change on your {$site} account",
        "Hi {$user['display_name']},\n\n{$what}\n\n"
        . "If this wasn't you, change your password straight away and contact the site admins.\n\n"
        . site_url('account') . "\n\n{$site}\n");
}

/* ---------- Logging in ---------- */

/** Starts the second step after a correct password. */
function begin_two_factor(array $user, string $next): never
{
    session_regenerate_id(true);
    unset($_SESSION['user_id']);
    $_SESSION['twofa'] = ['uid' => (int) $user['id'], 'next' => $next, 'at' => time(), 'tries' => 0];
    redirect('login-verify');
}

/** The member waiting at the second step, or null if there isn't one (or it timed out). */
function pending_two_factor_user(): ?array
{
    $p = $_SESSION['twofa'] ?? null;
    if (!is_array($p) || time() - (int) $p['at'] > TWOFA_LOGIN_MINUTES * 60 || (int) $p['tries'] >= TWOFA_MAX_TRIES) {
        unset($_SESSION['twofa']);
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$p['uid']]);
    return $stmt->fetch() ?: null;
}

/** Fully logs a member in and returns where to send them next. */
function complete_login(array $user, string $next): string
{
    unset($_SESSION['twofa']);
    // Only this account's own failures are forgiven. The IP's failures stay until they
    // expire, otherwise logging in to any account would wipe the limit for that address.
    clear_account_login_failures((int) $user['id']);
    log_in($user);
    if (!is_approved($user)) {
        return 'account-status';
    }
    flash('success', 'Welcome back, ' . $user['display_name'] . '.');
    return safe_next($next);
}

/** Fully logs a member in and sends them on (used after the password or the second step). */
function finish_login(array $user, string $next): never
{
    redirect(complete_login($user, $next));
}

/*
 * Failed sign-in attempts are counted per IP address and, once we know which account is
 * being tried, per account too (stored as "u:<id>" in the same column), so rotating IP
 * addresses doesn't give unlimited guesses at one account. The account limit is higher
 * than the IP limit so strangers can't easily lock a member out; passkey and email-link
 * sign-in are only limited per IP. Requests for sign-in and reset emails are counted
 * separately ("m:<ip>"), so asking for a few emails never blocks password sign-in.
 */

/** True when $ip is inside one of $ranges (single addresses or CIDR ranges, IPv4 or IPv6). */
function ip_in_ranges(string $ip, array $ranges): bool
{
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return false;
    }
    $maxBits = strlen($bin) * 8;
    foreach ($ranges as $range) {
        if (!is_string($range)) {
            continue;
        }
        $parts = explode('/', trim($range), 2);
        $netBin = @inet_pton($parts[0]);
        if ($netBin === false || strlen($netBin) !== strlen($bin)) {
            continue;
        }
        $bits = isset($parts[1]) ? (int) $parts[1] : $maxBits;
        if ($bits < 0 || $bits > $maxBits) {
            continue;
        }
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            continue;
        }
        if ($rem > 0 && ((ord($bin[$bytes]) ^ ord($netBin[$bytes])) & (0xFF << (8 - $rem)) & 0xFF) !== 0) {
            continue;
        }
        return true;
    }
    return false;
}

/**
 * The visitor's IP address. Behind a reverse proxy or CDN listed in config.php's
 * trusted_proxies, it's read from X-Forwarded-For (right to left, skipping our own
 * proxies). The header is ignored otherwise, because anyone can send it.
 */
function client_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $trusted = config('trusted_proxies');
    if (is_array($trusted) && $trusted && ip_in_ranges($ip, $trusted)) {
        $hops = array_reverse(array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))));
        foreach ($hops as $hop) {
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                break;
            }
            $ip = $hop;
            if (!ip_in_ranges($hop, $trusted)) {
                break;
            }
        }
    }
    return $ip !== '' ? $ip : 'unknown';
}

/** The address attempts are counted against. IPv6 counts per /64, as one home or server usually has a whole /64. */
function login_attempt_ip(): string
{
    $ip = client_ip();
    $bin = @inet_pton($ip);
    if ($bin !== false && strlen($bin) === 16 && !str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
        $ip = inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
    return substr($ip, 0, 45);
}

function login_attempt_account_key(int $userId): string
{
    return 'u:' . $userId;
}

function email_request_key(): string
{
    return substr('m:' . login_attempt_ip(), 0, 45);
}

/** True when this IP (or, given $userId, that account) has had too many failed attempts recently. */
function too_many_login_attempts(?int $userId = null): bool
{
    $window = (int) config('login_window_minutes');
    $max = (int) config('login_max_attempts');
    db()->prepare('DELETE FROM login_attempts WHERE attempted_at < UTC_TIMESTAMP() - INTERVAL ? MINUTE')->execute([$window]);
    $stmt = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
    $stmt->execute([login_attempt_ip()]);
    if ((int) $stmt->fetchColumn() >= $max) {
        return true;
    }
    if ($userId !== null && $userId > 0) {
        $stmt->execute([login_attempt_account_key($userId)]);
        return (int) $stmt->fetchColumn() >= $max * 2;
    }
    return false;
}

/** Records a failed attempt (or a rate-limited request) for this IP and, if given, the account. */
function record_failed_login(?int $userId = null): void
{
    $insert = db()->prepare('INSERT INTO login_attempts (ip) VALUES (?)');
    $insert->execute([login_attempt_ip()]);
    if ($userId !== null && $userId > 0) {
        $insert->execute([login_attempt_account_key($userId)]);
    }
}

function clear_account_login_failures(int $userId): void
{
    db()->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([login_attempt_account_key($userId)]);
}

/** True when this address has asked for too many sign-in or password-reset emails recently. */
function too_many_email_requests(): bool
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at >= UTC_TIMESTAMP() - INTERVAL ? MINUTE');
    $stmt->execute([email_request_key(), (int) config('login_window_minutes')]);
    return (int) $stmt->fetchColumn() >= (int) config('login_max_attempts');
}

function record_email_request(): void
{
    db()->prepare('INSERT INTO login_attempts (ip) VALUES (?)')->execute([email_request_key()]);
}
