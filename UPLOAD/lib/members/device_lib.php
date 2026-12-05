<?php
declare(strict_types=1);

/*
 * Signed-in devices (Account → Signed-in devices).
 *
 * Each sign-in gets a random token, kept in that browser's session. The database keeps only a
 * hash of it, a rough label ("Firefox on Android") and when it was signed in and last used:
 * never the full browser string or an IP address. Removing the row signs that device out on its
 * next page (see current_user()).
 *
 * PHP sessions end on their own after a while without use (session.gc_maxlifetime), so rows not
 * used for longer than that are hidden from the list and tidied away by cron.
 */

/** How often "last used" is updated, in seconds (so every page isn't a database write). */
const DEVICE_TOUCH_SECONDS = 300;

/** How long a device can go unused before its session has certainly ended, in seconds. */
function device_idle_seconds(): int
{
    // PHP's default is 24 minutes; hosts often allow longer. An hour's margin covers the
    // "last used" updates only happening every few minutes and slow session clean-up.
    return max(1440, (int) ini_get('session.gc_maxlifetime')) + 3600;
}

/** "Firefox on Android", "Safari on iPhone", or "Unknown browser". Never stores the full string. */
function device_label(string $userAgent): string
{
    $browser = match (true) {
        (bool) preg_match('~\bEdg(e|A|iOS)?/~', $userAgent) => 'Edge',
        (bool) preg_match('~\b(OPR|Opera|OPT)/~', $userAgent) => 'Opera',
        str_contains($userAgent, 'SamsungBrowser/') => 'Samsung Internet',
        (bool) preg_match('~\b(Firefox|FxiOS)/~', $userAgent) => 'Firefox',
        (bool) preg_match('~\b(Chrome|CriOS|Chromium)/~', $userAgent) => 'Chrome',
        str_contains($userAgent, 'Safari/') || str_contains($userAgent, 'AppleWebKit/') => 'Safari',
        default => '',
    };
    $system = match (true) {
        str_contains($userAgent, 'iPhone') => 'iPhone',
        str_contains($userAgent, 'iPad') => 'iPad',
        str_contains($userAgent, 'Android') => 'Android',
        str_contains($userAgent, 'CrOS') => 'ChromeOS',
        str_contains($userAgent, 'Windows') => 'Windows',
        str_contains($userAgent, 'Macintosh') || str_contains($userAgent, 'Mac OS X') => 'Mac',
        str_contains($userAgent, 'Linux') => 'Linux',
        default => '',
    };
    if ($browser === '' && $system === '') {
        return 'Unknown browser';
    }
    if ($browser === '') {
        return 'A browser on ' . $system;
    }
    return $system === '' ? $browser : $browser . ' on ' . $system;
}

function device_token_hash(string $token): string
{
    return hash('sha256', $token);
}

/** Records a new sign-in for this browser. Called by log_in(). */
function device_session_start(int $userId): void
{
    if (function_exists('demo_active') && demo_active()) {
        return; // demo pages are rolled back, so the row would never stay
    }
    $token = bin2hex(random_bytes(32));
    try {
        db()->prepare('INSERT INTO user_sessions (user_id, token_hash, label, created_at, last_seen_at)
                       VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
            ->execute([$userId, device_token_hash($token), device_label((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))]);
        $_SESSION['device_token'] = $token;
    } catch (PDOException $ex) {
        error_log('Euphoria Exchange: could not record a signed-in device: ' . $ex->getMessage());
    }
}

/**
 * Checks this browser is still signed in on the member's device list, and notes that it was
 * used. Returns false if the member signed it out from another device.
 * Sessions from before the list existed are added to it.
 */
function device_session_check(array $user): bool
{
    if (function_exists('demo_active') && demo_active()) {
        return true;
    }
    $token = $_SESSION['device_token'] ?? null;
    if (!is_string($token) || $token === '') {
        if (!defined('EE_SESSION_READ_ONLY')) { // a read-only session couldn't keep the new token
            device_session_start((int) $user['id']);
        }
        return true;
    }
    try {
        $stmt = db()->prepare('SELECT id, user_id, last_seen_at FROM user_sessions WHERE token_hash = ?');
        $stmt->execute([device_token_hash($token)]);
        $row = $stmt->fetch();
    } catch (PDOException $ex) {
        error_log('Euphoria Exchange: could not check a signed-in device: ' . $ex->getMessage());
        return true; // don't sign everyone out because of a database hiccup
    }
    if (!$row || (int) $row['user_id'] !== (int) $user['id']) {
        unset($_SESSION['device_token']);
        return false;
    }
    if (!defined('EE_SESSION_READ_ONLY') && strtotime($row['last_seen_at'] . ' UTC') < time() - DEVICE_TOUCH_SECONDS) {
        db()->prepare('UPDATE user_sessions SET last_seen_at = UTC_TIMESTAMP() WHERE id = ?')->execute([(int) $row['id']]);
    }
    return true;
}

/** Removes this browser from the device list (logging out). */
function device_session_end(): void
{
    $token = $_SESSION['device_token'] ?? null;
    if (!is_string($token) || $token === '' || (function_exists('demo_active') && demo_active())) {
        return;
    }
    try {
        db()->prepare('DELETE FROM user_sessions WHERE token_hash = ?')->execute([device_token_hash($token)]);
    } catch (PDOException) {
        // before the database upgrade
    }
}

/** The member's signed-in devices, most recently used first. 'current' marks this browser. */
function device_sessions_for(int $userId): array
{
    $stmt = db()->prepare(
        'SELECT id, token_hash, label, created_at, last_seen_at FROM user_sessions
         WHERE user_id = ? AND last_seen_at > UTC_TIMESTAMP() - INTERVAL ? SECOND
         ORDER BY last_seen_at DESC, id DESC LIMIT 50'
    );
    $stmt->execute([$userId, device_idle_seconds()]);
    $token = $_SESSION['device_token'] ?? '';
    $currentHash = is_string($token) && $token !== '' ? device_token_hash($token) : '';
    return array_map(static function (array $row) use ($currentHash): array {
        $row['current'] = $currentHash !== '' && hash_equals($row['token_hash'], $currentHash);
        unset($row['token_hash']);
        return $row;
    }, $stmt->fetchAll());
}

/** Signs out one of the member's devices. Returns its label, or null if it wasn't theirs. */
function device_session_revoke(int $userId, int $sessionId): ?string
{
    $stmt = db()->prepare('SELECT label FROM user_sessions WHERE id = ? AND user_id = ?');
    $stmt->execute([$sessionId, $userId]);
    $label = $stmt->fetchColumn();
    if ($label === false) {
        return null;
    }
    db()->prepare('DELETE FROM user_sessions WHERE id = ? AND user_id = ?')->execute([$sessionId, $userId]);
    return (string) $label;
}

/**
 * Removes the member's devices from the list, except this browser when it belongs to them.
 * Used with bump_session_version(), which is what actually ends those sessions.
 */
function device_sessions_forget_others(int $userId): void
{
    $token = $_SESSION['device_token'] ?? '';
    $keep = (int) ($_SESSION['user_id'] ?? 0) === $userId && is_string($token) && $token !== ''
        ? device_token_hash($token) : '';
    try {
        db()->prepare('DELETE FROM user_sessions WHERE user_id = ? AND token_hash <> ?')->execute([$userId, $keep]);
    } catch (PDOException) {
        // before the database upgrade
    }
}
