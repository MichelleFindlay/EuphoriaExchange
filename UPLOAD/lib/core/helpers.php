<?php
declare(strict_types=1);

/** Escape for HTML output. */
function e(string|int|float|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/** Trimmed string from an input array, never null. */
function input(array $source, string $key, int $maxLen = 10000): string
{
    $v = $source[$key] ?? '';
    if (!is_string($v)) {
        return '';
    }
    return mb_substr(trim($v), 0, $maxLen);
}

/* ---------- CSRF ---------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/** Call at the top of every POST handler. */
function verify_csrf(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(400);
        exit('Your session expired or the form was tampered with. Go back, refresh the page and try again.');
    }
}

/* ---------- JSON endpoints ---------- */

/** Sends a JSON response and stops. */
function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** verify_csrf() for endpoints called by app.js: answers with a JSON error instead of a text page. */
function verify_csrf_json(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        json_response(['error' => 'Your session expired. Please reload the page and try again.'], 400);
    }
}

/* ---------- Flash messages ---------- */

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/**
 * A success message with an Undo button, shown once on the next page (instead of asking "Are you
 * sure?" first). Undo posts $fields to $action (a page on this site), with the CSRF token.
 */
function flash_undo(string $message, string $action, array $fields): void
{
    $_SESSION['flash_undo'] = ['message' => $message, 'action' => $action, 'fields' => $fields];
}

/** The waiting Undo message, once: ['message', 'action', 'fields'] or null. */
function take_flash_undo(): ?array
{
    $undo = $_SESSION['flash_undo'] ?? null;
    unset($_SESSION['flash_undo']);
    return is_array($undo) && preg_match('/^[a-z-]+$/', (string) ($undo['action'] ?? '')) ? $undo : null;
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/* ---------- Auth ---------- */

function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    // A demo login is only ever valid in demo mode: its id belongs to the demo tables and could
    // match a real member's id, so if the demo flag is missing, log the session out.
    if (!empty($_SESSION['user_is_demo']) && !(function_exists('demo_active') && demo_active())) {
        unset($_SESSION['user_id'], $_SESSION['user_is_demo']);
    }
    $id = $_SESSION['user_id'] ?? null;
    if (!$id) {
        return $user = null;
    }
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $user = $stmt->fetch() ?: null;
    if ($user !== null && $user['is_banned']) {
        // Suspended while logged in: end their session.
        flash('error', 'This account has been suspended.');
        $user = null;
    } elseif ($user !== null && (int) ($_SESSION['session_version'] ?? 0) !== (int) ($user['session_version'] ?? 0)) {
        // The password was changed or reset (or 2FA reset) since this session signed in.
        flash('info', 'Your password or sign-in settings changed, so please log in again.');
        $user = null;
    } elseif ($user !== null && function_exists('device_session_check') && !device_session_check($user)) {
        // Signed out from another device (Account → Signed-in devices), or unused for a long time.
        flash('info', 'You\'ve been signed out on this device. Please log in again.');
        $user = null;
    }
    if ($user === null) {
        unset($_SESSION['user_id'], $_SESSION['session_version'], $_SESSION['device_token']);
    } elseif (!empty($user['show_last_seen']) && !defined('EE_SESSION_READ_ONLY')) { // background checks aren't being seen
        db()->prepare(
            'UPDATE users SET last_seen_at = UTC_TIMESTAMP()
             WHERE id = ? AND (last_seen_at IS NULL OR last_seen_at < UTC_TIMESTAMP() - INTERVAL 5 MINUTE)'
        )->execute([(int) $user['id']]);
    }
    return $user;
}

function is_admin(?array $user = null): bool
{
    $user ??= current_user();
    return $user !== null && (bool) $user['is_admin'] && $user['approval'] === 'approved';
}

function is_moderator(?array $user = null): bool
{
    $user ??= current_user();
    return $user !== null && (bool) ($user['is_moderator'] ?? false)
        && !(bool) ($user['is_banned'] ?? false) && $user['approval'] === 'approved';
}

function can_moderate(?array $user = null): bool
{
    $user ??= current_user();
    return is_admin($user) || is_moderator($user);
}

/** Builds a private, category-aware size match filter for a member's saved profile. */
/** "Fits me" on Browse stays on, on this device, until it's turned off. */
const FITS_ME_COOKIE = 'fits_me';

function remember_fits_me(bool $on): void
{
    if (headers_sent()) {
        return;
    }
    setcookie(FITS_ME_COOKIE, $on ? '1' : '', ['expires' => $on ? time() + 31536000 : time() - 3600, 'path' => '/', 'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true]);
    $_COOKIE[FITS_ME_COOKIE] = $on ? '1' : '';
}

/**
 * A member's saved sizes as [[categories, terms], ...]: clothing sizes (which also cover
 * accessories such as hats, gloves and belts), shoe sizes and gear sizes. With $convert,
 * each UK size also brings its usual equivalents in other systems (size_equivalents()).
 */
function size_profile_terms(array $user, bool $convert = false): array
{
    $groups = [];
    $fieldCategories = ['size_clothing' => ['clothing', 'accessories'], 'size_shoes' => ['shoes'], 'size_gear' => ['gear']];
    // Which size lists each field's sizes come from, for matching UK sizes in other systems too.
    $fieldTypes = ['size_clothing' => ['clothing'], 'size_shoes' => ['footwear'], 'size_gear' => ['gear', 'clothing']];
    foreach ($fieldCategories as $field => $categories) {
        $raw = is_string($user[$field] ?? null) ? $user[$field] : '';
        $terms = [];
        foreach (preg_split('/[,;\r\n]+/u', $raw) ?: [] as $term) {
            $term = trim($term);
            if ($term !== '' && mb_strlen($term) <= 60) {
                array_push($terms, ...($convert && function_exists('size_equivalents') ? size_equivalents($term, $fieldTypes[$field]) : [$term]));
            }
        }
        if ($terms) {
            $groups[] = [$categories, array_values(array_unique($terms))];
        }
    }
    return $groups;
}

/** True when the member has saved sizes or measurements, so "Fits me" has something to go on. */
function has_fit_profile(array $user): bool
{
    return size_profile_terms($user) !== [] || (function_exists('member_measurements') && member_measurements($user) !== []);
}

function size_profile_filter(array $user): array
{
    $clauses = [];
    $params = [];
    foreach (size_profile_terms($user, true) as [$categories, $terms]) {
        $quotedTerms = array_map(static fn (string $term): string => strtr($term, [
            '\\' => '\\\\', '.' => '\.', '^' => '\^', '$' => '\$', '*' => '\*',
            '+' => '\+', '?' => '\?', '(' => '\(', ')' => '\)', '[' => '\[',
            ']' => '\]', '{' => '\{', '}' => '\}', '|' => '\|',
        ]), $terms);
        array_push($params, ...$categories);
        // A dot counts as part of a size (like the Size filter), so "UK 7" doesn't match "UK 7.5".
        $params[] = '(^|[^[:alnum:].])(' . implode('|', $quotedTerms) . ')([^[:alnum:].]|$)';
        $clauses[] = '(l.category IN (' . implode(', ', array_fill(0, count($categories), '?')) . ') AND l.size REGEXP ?)';
    }
    // Clothing whose measurements are close to the member's saved ones fits too (measure_lib.php).
    if (function_exists('measurement_fit_filter')) {
        [$measureSql, $measureParams] = measurement_fit_filter($user);
        if ($measureSql !== '') {
            $clauses[] = $measureSql;
            array_push($params, ...$measureParams);
        }
    }
    return [$clauses ? '(' . implode(' OR ', $clauses) . ')' : '', $params];
}

/**
 * Whether a listing is in one of the member's saved sizes: the same test as "Fits me" on
 * Browse (a whole size within the listing's size, capital letters ignored, or measurements
 * close to the member's), for the "Your size" tag on cards.
 */
function listing_fits_sizes(array $listing, array $user): bool
{
    if (function_exists('listing_fits_measurements') && listing_fits_measurements($listing, $user)) {
        return true;
    }
    $size = (string) ($listing['size'] ?? '');
    if ($size === '') {
        return false;
    }
    foreach (size_profile_terms($user, true) as [$categories, $terms]) {
        if (!in_array((string) ($listing['category'] ?? ''), $categories, true)) {
            continue;
        }
        $pattern = '/(^|[^\p{L}\p{N}.])(' . implode('|', array_map(static fn (string $t): string => preg_quote($t, '/'), $terms)) . ')([^\p{L}\p{N}.]|$)/iu';
        if (preg_match($pattern, $size) === 1) {
            return true;
        }
    }
    return false;
}

// Admins aren't held back by email verification: they're created verified, and
// making someone an admin marks their email as verified too.

/**
 * True for members who can take part: approved by an admin (when approval is used)
 * and, when email verification is required, with a confirmed email address.
 */
function is_approved(?array $user): bool
{
    return $user !== null && $user['approval'] === 'approved'
        && (is_email_verified($user) || !email_verification_required());
}

/**
 * Requires a logged-in, approved member. Members still waiting for approval
 * (or refused) are sent to account-status instead.
 */
function require_login(string $message = 'Please log in first.'): array
{
    $user = current_user();
    if ($user === null) {
        flash('info', $message);
        $here = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php', '.php');
        $qs = $_SERVER['QUERY_STRING'] ?? '';
        redirect('login?next=' . urlencode($here . ($qs !== '' ? '?' . $qs : '')));
    }
    if (!is_approved($user)) {
        redirect('account-status');
    }
    return $user;
}

/** True when new sign-ups must be approved by an admin. */
function member_approval_on(): bool
{
    return setting('require_member_approval') === '1';
}

/** The question new members are asked when approval is on (set in admin Settings). */
function join_question(): string
{
    $q = setting('join_question') ?? '';
    return $q !== '' ? $q : 'How did you hear about us, and what brings you here?';
}

function pending_member_count(): int
{
    return (int) db()->query("SELECT COUNT(*) FROM users WHERE approval = 'pending' AND is_banned = 0")->fetchColumn();
}

/** Call on pages that should be hidden from visitors when the site is members-only. */
function require_member_if_locked(): void
{
    if (members_only()) {
        require_login('This community is members-only. Please log in or join to see listings.');
    }
}

function require_admin(): array
{
    $user = require_login();
    if (!is_admin($user)) {
        http_response_code(403);
        exit('Only admins can see this page.');
    }
    return $user;
}

function require_moderator(): array
{
    $user = require_login();
    if (!can_moderate($user)) {
        http_response_code(403);
        exit('Only admins and moderators can see this page.');
    }
    return $user;
}

/**
 * Checks a member's current password before a sensitive change. Wrong guesses count
 * towards the same limits as logging in, so a stolen session can't be used to guess it.
 * Returns '' when the password is right, otherwise a message to show.
 */
function current_password_problem(array $user, string $password): string
{
    $userId = (int) $user['id'];
    if (too_many_login_attempts($userId)) {
        return 'Too many wrong passwords. Please wait ' . (int) config('login_window_minutes') . ' minutes and try again.';
    }
    if ($password === '' || !password_verify($password, (string) $user['password_hash'])) {
        record_failed_login($userId);
        return 'That isn\'t your current password.';
    }
    return '';
}

/* ---------- Admin re-confirmation ("sudo mode") ---------- */

const ADMIN_REAUTH_MINUTES = 15;

/**
 * True when this admin re-entered their password in the last few minutes. Changes that
 * could hand over the whole site (email routing, new admins, backups, code updates)
 * need this, so a hijacked admin session alone isn't enough.
 */
function admin_recently_confirmed(array $user): bool
{
    $at = $_SESSION['admin_reauth'] ?? null;
    return is_array($at) && (int) ($at['uid'] ?? 0) === (int) $user['id']
        && time() - (int) ($at['at'] ?? 0) <= ADMIN_REAUTH_MINUTES * 60;
}

function admin_mark_confirmed(array $user): void
{
    $_SESSION['admin_reauth'] = ['uid' => (int) $user['id'], 'at' => time()];
}

/**
 * Checks what an admin typed to confirm it's them: their password, or a 6-digit code from
 * their authenticator app (passwords are at least 10 characters, so the two can't be confused).
 * A passkey confirms through passkey.php instead. Wrong tries count like wrong passwords.
 * Returns '' when it's right, otherwise a message to show.
 */
function admin_reauth_problem(array $user, string $typed): string
{
    $code = preg_replace('/\s+/', '', $typed);
    if (preg_match('/^\d{6}$/', (string) $code) && !empty($user['totp_secret']) && function_exists('totp_match')) {
        $userId = (int) $user['id'];
        if (too_many_login_attempts($userId)) {
            return 'Too many wrong tries. Please wait ' . (int) config('login_window_minutes') . ' minutes and try again.';
        }
        $step = totp_match((string) $user['totp_secret'], (string) $code, $user['totp_last_step'] !== null ? (int) $user['totp_last_step'] : null);
        if ($step === null) {
            record_failed_login($userId);
            return 'That code didn\'t work. Codes change every 30 seconds; try the newest one, or use your password.';
        }
        db()->prepare('UPDATE users SET totp_last_step = ? WHERE id = ?')->execute([$step, $userId]); // each code works once
        return '';
    }
    $problem = current_password_problem($user, $typed);
    return $problem === 'That isn\'t your current password.' && !empty($user['totp_secret'])
        ? 'That isn\'t your current password or a current code from your authenticator app.' : $problem;
}

/**
 * Validates the shared sign-up fields (used by registration and admin setup).
 * Returns [array $values, string $password, array $errors].
 */
function validate_account(array $in): array
{
    $v = [
        'username'     => input($in, 'username', 30),
        'display_name' => input($in, 'display_name', 50),
        'email'        => input($in, 'email', 254),
        'pronouns'     => input($in, 'pronouns', 30),
        'area'         => input($in, 'area', 100),
    ];
    $password = is_string($in['password'] ?? null) ? $in['password'] : '';
    $confirm = is_string($in['password_confirm'] ?? null) ? $in['password_confirm'] : '';
    $errors = [];

    if (!preg_match('/^[A-Za-z0-9_.-]{3,30}$/', $v['username'])) {
        $errors['username'] = 'Usernames are 3–30 characters: letters, numbers, dots, dashes and underscores.';
    }
    if ($v['display_name'] === '') {
        $errors['display_name'] = 'Tell people what to call you.';
    }
    if (!filter_var($v['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter a valid email address.';
    }
    if (strlen($password) < 10) {
        $errors['password'] = 'Use at least 10 characters for your password.';
    } elseif (strlen($password) > 1000) {
        $errors['password'] = 'That password is too long.';
    } elseif ($password !== $confirm) {
        $errors['password_confirm'] = 'The passwords don\'t match.';
    }

    if (!isset($errors['username']) || !isset($errors['email'])) {
        $stmt = db()->prepare('SELECT username, email FROM users WHERE username = ? OR email = ?');
        $stmt->execute([$v['username'], $v['email']]);
        foreach ($stmt->fetchAll() as $row) {
            if (strcasecmp($row['username'], $v['username']) === 0) {
                $errors['username'] = 'That username is taken.';
            }
            if (strcasecmp($row['email'], $v['email']) === 0) {
                $errors['email'] = 'An account with that email already exists. Try logging in.';
            }
        }
    }

    return [$v, $password, $errors];
}

/** Creates an account and returns its id. */
function create_account(array $v, string $password, bool $admin = false, bool $pending = false, string $joinNote = ''): int
{
    $stmt = db()->prepare(
        'INSERT INTO users (username, email, password_hash, display_name, pronouns, area, is_admin, approval, join_note, signup_ip_hash, show_last_seen, email_verified_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ' . ($admin ? 'UTC_TIMESTAMP()' : 'NULL') . ')'
    );
    $stmt->execute([
        $v['username'], $v['email'], password_hash($password, PASSWORD_DEFAULT),
        $v['display_name'], $v['pronouns'], $v['area'], $admin ? 1 : 0,
        $pending && !$admin ? 'pending' : 'approved', $joinNote,
        function_exists('network_hash') ? network_hash() : null, // a keyed hash, never the address itself
        // "Show my last seen time" (and with it typing and reply time) starts as the admin chose.
        function_exists('default_show_last_seen') && !default_show_last_seen() ? 0 : 1,
    ]);
    return (int) db()->lastInsertId();
}

/** Deletes a user, their profile and listing photos, listings and messages. */
function delete_account(int $userId): void
{
    $stmt = db()->prepare(
        'SELECT p.file FROM listing_photos p JOIN listings l ON l.id = p.listing_id WHERE l.user_id = ?
         UNION SELECT photo FROM listings WHERE user_id = ? AND photo IS NOT NULL
         UNION SELECT h.file FROM hidden_photos h JOIN listings l ON l.id = h.listing_id WHERE l.user_id = ?'
    );
    $stmt->execute([$userId, $userId, $userId]);
    $photos = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $stmt = db()->prepare('SELECT profile_photo FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $profilePhoto = $stmt->fetchColumn();
    if ($profilePhoto) {
        $photos[] = $profilePhoto;
    }
    // Their conversations go too (both sides), so the photos sent in them do as well.
    if (function_exists('message_photo_files_for_member')) {
        try {
            $photos = array_merge($photos, message_photo_files_for_member($userId));
        } catch (PDOException) {
            // before the database upgrade
        }
    }
    // Organisation profiles only they ran are hidden (Admin → Organisations can delete them or find new people).
    try {
        // Their owners see why someone's gone (with no name on it: the entry outlives the account).
        $ran = db()->prepare('SELECT organisation_id FROM organisation_members WHERE user_id = ? AND accepted_at IS NOT NULL');
        $ran->execute([$userId]);
        foreach ($ran->fetchAll(PDO::FETCH_COLUMN) as $ranOrgId) {
            log_organisation((int) $ranOrgId, null, 'left', 'Someone who helped run it deleted their account');
        }
        db()->prepare("UPDATE organisations o SET o.status = IF(o.status = 'approved', 'hidden', 'rejected'), o.review_note = 'Nobody runs this profile any more.'
                       WHERE o.status IN ('approved','pending')
                         AND EXISTS (SELECT 1 FROM organisation_members om WHERE om.organisation_id = o.id AND om.user_id = ? AND om.accepted_at IS NOT NULL)
                         AND NOT EXISTS (SELECT 1 FROM organisation_members om2 WHERE om2.organisation_id = o.id AND om2.user_id <> ? AND om2.accepted_at IS NOT NULL)")
            ->execute([$userId, $userId]);
        // ...and so are their listings (an organisation's account is paused like a member on a break).
        db()->exec("UPDATE users u JOIN organisations o ON o.account_id = u.id
                    SET u.listings_paused_at = COALESCE(u.listings_paused_at, UTC_TIMESTAMP()) WHERE o.status <> 'approved'");
    } catch (PDOException) {
        // before the database upgrade
    }
    db()->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
    foreach ($photos as $photo) {
        delete_photo($photo);
    }
}

/** True when this member's new or edited listings must be approved by an admin first. */
function needs_review(array $user): bool
{
    // Site-wide review, or a moderator's temporary "review their listings" restriction.
    return (setting('require_approval') === '1' && !is_admin($user))
        || (function_exists('listings_under_review') && listings_under_review($user));
}

/** Listings and bundles waiting for review. */
function pending_count(): int
{
    return (int) db()->query("SELECT COUNT(*) FROM listings WHERE status = 'pending'")->fetchColumn()
        + (function_exists('pending_bundle_count') ? pending_bundle_count() : 0);
}

/** Sends a site message about a listing (used for review decisions). */
function send_message(int $listingId, int $from, int $to, string $body, ?int $offerId = null, ?int $proposalId = null): void
{
    db()->prepare('INSERT INTO messages (listing_id, sender_id, recipient_id, body, offer_id, proposal_id) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$listingId, $from, $to, $body, $offerId, $proposalId]);
}

const LISTING_STATUSES = [
    'active'   => 'Live',
    'done'     => 'Sold',
    'pending'  => 'Waiting for review',
    'rejected' => 'Not approved',
    'stale'    => 'Needs confirmation',
    'removed'  => 'Removed',
    'draft'    => 'Draft',
];

function admin_count(): int
{
    return (int) db()->query('SELECT COUNT(*) FROM users WHERE is_admin = 1 AND is_banned = 0')->fetchColumn();
}

function log_in(array $user): void
{
    session_regenerate_id(true);
    if (function_exists('device_session_start')) {
        device_session_end(); // a previous sign-in in this browser that never logged out
    }
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['session_version'] = (int) ($user['session_version'] ?? 0);
    // Listed under Account → Signed-in devices, where it can be signed out remotely.
    if (function_exists('device_session_start')) {
        device_session_start((int) $user['id']);
    }
    // A keyed hash of where they signed in from (never the address itself), so admins can be
    // told if a suspended member seems to be back (see lib/members/moderation_lib.php).
    if (function_exists('network_hash')) {
        try {
            db()->prepare('UPDATE users SET last_ip_hash = ? WHERE id = ?')->execute([network_hash(), (int) $user['id']]);
        } catch (PDOException) {
            // before the database upgrade
        }
    }
}

/**
 * Signs the member out everywhere else: every session that logged in before this call
 * stops working on its next request. Returns the new version, so the caller's own
 * session can keep going by storing it.
 */
function bump_session_version(int $userId): int
{
    db()->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = ?')->execute([$userId]);
    if (function_exists('device_sessions_forget_others')) {
        device_sessions_forget_others($userId); // keep Account → Signed-in devices accurate
    }
    $stmt = db()->prepare('SELECT session_version FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}

/** Only allow redirects back to a local page. */
function safe_next(string $next): string
{
    // A page name on this site, e.g. "listing?id=3" (old "listing.php?id=3" links also accepted).
    if (!preg_match('~^([a-z0-9_\-]+)(?:\.php)?(\?[^\s]*)?$~i', ltrim($next, '/'), $m)) {
        return './';
    }
    $page = strtolower($m[1]) === 'index' ? './' : $m[1];
    return $page . ($m[2] ?? '');
}

function unread_count(int $userId): int
{
    if (function_exists('wake_snoozed_conversations')) {
        wake_snoozed_conversations($userId); // snoozed conversations whose time has come count as unread again
    }
    // Muted conversations still show their own unread count in the list, but not in the badge.
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM messages m WHERE m.recipient_id = ? AND m.read_at IS NULL
           AND NOT EXISTS (SELECT 1 FROM conversation_states cs
                           WHERE cs.user_id = m.recipient_id AND cs.listing_id = m.listing_id AND cs.other_id = m.sender_id AND cs.muted = 1)'
    );
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}

/* ---------- Formatting ---------- */

function money(?int $pence): string
{
    if ($pence === null) {
        return '';
    }
    return config('currency') . number_format($pence / 100, $pence % 100 === 0 ? 0 : 2);
}

/** Parse "12", "12.5", "£12.50" into pence, or null if invalid. */
function parse_money(string $s): ?int
{
    $s = trim(str_replace([config('currency'), ',', ' '], '', $s));
    if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $s)) {
        return null;
    }
    return (int) round(((float) $s) * 100);
}

function nice_date(string $sqlDate): string
{
    $ts = strtotime($sqlDate . ' UTC');
    $diff = time() - $ts;
    if ($diff < 60) {
        return 'just now';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' min ago';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' h ago';
    }
    if ($diff < 86400 * 7) {
        $d = (int) floor($diff / 86400);
        return $d . ($d === 1 ? ' day ago' : ' days ago');
    }
    return date('j M Y', $ts);
}

function photo_url(?string $file): ?string
{
    // The demo's example listings (and GIFs) use built-in images rather than uploads.
    if ($file !== null && preg_match('/^demo-[a-z0-9-]+\.(svg|gif)$/', $file)) {
        return 'images/demo/' . $file;
    }
    return $file ? 'photo?file=' . rawurlencode($file) : null;
}

/**
 * A smaller copy of a photo (at most PHOTO_THUMB_EDGE pixels) for cards, thumbnails and
 * avatars, so a page of listings doesn't download every photo at full size.
 */
function photo_thumb_url(?string $file): ?string
{
    $url = photo_url($file);
    return $url !== null && str_starts_with($url, 'photo?') ? $url . '&size=small' : $url;
}

/** A member's profile photo. The v= part changes with the photo, so browsers can keep it cached. */
function profile_photo_url(int $userId, ?string $file, bool $small = true): string
{
    // The demo's example members use built-in illustrations rather than uploads.
    if ($file !== null && preg_match('/^demo-avatar-[a-z0-9-]+\.svg$/', $file)) {
        return 'images/demo/' . $file;
    }
    return 'profile-photo?id=' . $userId . '&v=' . substr((string) $file, 0, 8) . ($small ? '&size=small' : '');
}

/** Longest edge of the small copies of photos, in pixels (big enough for sharp cards on phones). */
const PHOTO_THUMB_EDGE = 640;

/** The sizes of copy a photo can be served at: size => [longest edge, folder in uploads]. */
const PHOTO_SIZES = ['small' => [PHOTO_THUMB_EDGE, 'thumbs'], 'medium' => [1024, 'medium']];

/** The main photo on a listing page: a 1024px copy, which is plenty on most screens. */
function photo_medium_url(?string $file): ?string
{
    $url = photo_url($file);
    return $url !== null && str_starts_with($url, 'photo?') ? $url . '&size=medium' : $url;
}

/** srcset for a listing's main photo: the medium copy, and the full size for large, sharp screens. */
function photo_srcset(?string $file): string
{
    $full = photo_url($file);
    if ($full === null || !str_starts_with($full, 'photo?')) {
        return '';
    }
    return photo_medium_url($file) . ' ' . PHOTO_SIZES['medium'][0] . 'w, ' . $full . ' 1600w';
}

/**
 * The path to a smaller copy of a photo ('small' or 'medium'), kept in its own folder in
 * uploads. If the copy hasn't been made yet, the original is used.
 *
 * Copies are only made when $create is true: when a listing is saved, and a few at a time
 * by cron or tools/make-photo-copies.php (see make_missing_photo_copies()). Never while
 * serving a page: resizing a whole page of photos at once can use up every PHP worker on
 * shared hosting and take the site down.
 * GIFs, animations and photos already that small get a plain copy of the original.
 */
function photo_thumbnail_path(string $name, string $size = 'small', bool $create = false): string
{
    $original = config('upload_dir') . '/' . $name;
    [$edge, $folder] = PHOTO_SIZES[$size] ?? PHOTO_SIZES['small'];
    if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $name)) {
        return $original;
    }
    $dir = config('upload_dir') . '/' . $folder;
    $thumb = $dir . '/' . $name;
    if (is_file($thumb)) {
        return $thumb;
    }
    if (!$create || !is_file($original) || !function_exists('imagecreatefromstring')) {
        return $original;
    }
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        return $original; // can't keep copies, so don't do the work (Admin → Site health shows this)
    }
    $info = @getimagesize($original);
    if ($info === false) {
        return $original;
    }
    if (max($info[0], $info[1]) <= $edge || !photo_can_rotate($name)) {
        // Already small enough, or animated: a plain copy, so it's never looked at again.
        return @copy($original, $thumb) ? $thumb : $original;
    }
    $image = @imagecreatefromstring((string) file_get_contents($original));
    if (!$image) {
        return $original;
    }
    $scale = $edge / max($info[0], $info[1]);
    $width = max(1, (int) round($info[0] * $scale));
    $height = max(1, (int) round($info[1] * $scale));
    $small = imagecreatetruecolor($width, $height);
    $alpha = $info[2] !== IMAGETYPE_JPEG;
    if ($alpha) {
        imagealphablending($small, false);
        imagesavealpha($small, true);
        imagefill($small, 0, 0, imagecolorallocatealpha($small, 0, 0, 0, 127));
    }
    imagecopyresampled($small, $image, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
    imagedestroy($image);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $temp = $thumb . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $saved = match ($info[2]) {
        IMAGETYPE_JPEG => imagejpeg($small, $temp, 78),
        IMAGETYPE_PNG => imagepng($small, $temp, 9),
        IMAGETYPE_WEBP => imagewebp($small, $temp, 78),
        default => false,
    };
    imagedestroy($small);
    // Written under a temporary name first, so a half-written file is never served.
    if (!$saved || !@rename($temp, $thumb)) {
        @unlink($temp);
        return $original;
    }
    return $thumb;
}

/** Escape a user string for use inside SQL LIKE (backslash is the escape character). */
function like_escape(string $s): string
{
    return addcslashes($s, '%_\\');
}

/* ---------- Photo uploads ---------- */

/** Applies EXIF rotation so JPEGs remain correctly oriented after metadata is removed. */
function orient_uploaded_jpeg(GdImage $image, string $path): GdImage
{
    $exif = @exif_read_data($path);
    $orientation = (int) ($exif['Orientation'] ?? 1);
    if ($orientation === 2 || $orientation === 4) {
        imageflip($image, $orientation === 2 ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
    } elseif (in_array($orientation, [3, 5, 6, 7, 8], true)) {
        if ($orientation === 5 || $orientation === 7) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
        };
        $rotated = imagerotate($image, $angle, 0);
        if (!$rotated) {
            imagedestroy($image);
            throw new RuntimeException('The photo could not be processed. Try another image.');
        }
        imagedestroy($image);
        $image = $rotated;
    }
    return $image;
}

function photo_upload_directory(): string
{
    $dir = config('upload_dir');
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $htaccess = $dir . '/.htaccess';
    // Written when missing, and upgraded from the older rules that only blocked scripts.
    if (!is_file($htaccess) || !preg_match('/^Require all denied\s*$/m', (string) @file_get_contents($htaccess))) {
        // Nothing in the uploads folder is served directly: photos go through photo.php,
        // which checks who may see them, and nothing here can ever run as a script.
        file_put_contents($htaccess, "# Uploaded files are only served through photo.php, which checks listing visibility.\nRequire all denied\n"
            . "<IfModule mod_headers.c>\n    Header set X-Robots-Tag \"noindex, nofollow, noarchive, noimageindex, noai, noimageai\"\n</IfModule>\n");
    }
    return $dir;
}

/**
 * Validates and stores an uploaded photo. Returns the stored filename,
 * null if nothing was uploaded, or throws RuntimeException with a user-facing message.
 */
function store_photo(?array $file): ?string
{
    if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The photo could not be uploaded. Try a smaller image.');
    }
    if ($file['size'] > config('max_upload_bytes')) {
        throw new RuntimeException('Photos must be under ' . round(config('max_upload_bytes') / 1048576) . ' MB.');
    }
    $info = @getimagesize($file['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
    if ($info === false || !isset($types[$info[2]])) {
        throw new RuntimeException('Photos must be JPEG, PNG, WebP or GIF images.');
    }
    if ($info[0] < 1 || $info[1] < 1 || $info[0] > intdiv(24_000_000, $info[1])) {
        throw new RuntimeException('This photo has too many pixels to process. Please resize it and try again.');
    }
    $bytes = file_get_contents($file['tmp_name']);
    if ($bytes === false) {
        throw new RuntimeException('The photo could not be read. Please try uploading it again.');
    }
    // GIFs and animated PNG/WebP are kept as uploaded (GD would lose their frames), minus their metadata.
    if ($info[2] === IMAGETYPE_GIF
        || ($info[2] === IMAGETYPE_PNG && strpos($bytes, 'acTL') !== false)
        || ($info[2] === IMAGETYPE_WEBP && (strpos($bytes, 'ANIM') !== false || strpos($bytes, 'ANMF') !== false))) {
        return store_original_photo($bytes, $info[2], $types[$info[2]]);
    }
    if (!function_exists('imagecreatefromstring')) {
        throw new RuntimeException('Photo compression is unavailable. The site needs PHP GD enabled; please contact the site administrator.');
    }
    if ($info[2] === IMAGETYPE_JPEG && !function_exists('exif_read_data')) {
        throw new RuntimeException('JPEG compression is unavailable. The site needs PHP EXIF enabled; please contact the site administrator.');
    }
    $encoder = match ($info[2]) {
        IMAGETYPE_JPEG => 'imagejpeg',
        IMAGETYPE_PNG => 'imagepng',
        IMAGETYPE_WEBP => 'imagewebp',
    };
    if (!function_exists($encoder)) {
        throw new RuntimeException(strtoupper($types[$info[2]]) . ' compression is unavailable. Please contact the site administrator.');
    }
    $dir = photo_upload_directory();
    $image = @imagecreatefromstring($bytes);
    unset($bytes);
    if (!$image) {
        throw new RuntimeException('The photo could not be decoded. Please try another image.');
    }
    if ($info[2] === IMAGETYPE_PNG || $info[2] === IMAGETYPE_WEBP) {
        imagealphablending($image, false);
        imagesavealpha($image, true);
    }
    if ($info[2] === IMAGETYPE_JPEG) {
        $image = orient_uploaded_jpeg($image, $file['tmp_name']);
    }

    $width = imagesx($image);
    $height = imagesy($image);
    $scale = min(1, 1600 / max($width, $height));
    if ($scale < 1) {
        $resizedWidth = max(1, (int) round($width * $scale));
        $resizedHeight = max(1, (int) round($height * $scale));
        $resized = imagecreatetruecolor($resizedWidth, $resizedHeight);
        if (!$resized) {
            imagedestroy($image);
            throw new RuntimeException('The photo could not be resized. Please try another image.');
        }
        if ($info[2] === IMAGETYPE_PNG || $info[2] === IMAGETYPE_WEBP) {
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            $transparent = imagecolorallocatealpha($resized, 0, 0, 0, 127);
            imagefill($resized, 0, 0, $transparent);
        } else {
            $white = imagecolorallocate($resized, 255, 255, 255);
            imagefill($resized, 0, 0, $white);
        }
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $resizedWidth, $resizedHeight, $width, $height);
        imagedestroy($image);
        $image = $resized;
    }

    $name = bin2hex(random_bytes(16)) . '.' . $types[$info[2]];
    $destination = $dir . '/' . $name;
    $saved = match ($info[2]) {
        IMAGETYPE_JPEG => imagejpeg($image, $destination, 82),
        IMAGETYPE_PNG => imagepng($image, $destination, 9),
        IMAGETYPE_WEBP => imagewebp($image, $destination, 82),
    };
    imagedestroy($image);
    if (!$saved || !is_file($destination)) {
        @unlink($destination);
        throw new RuntimeException('The photo could not be compressed. Please try another image.');
    }
    // The re-encoded copy is always kept, even if it's larger than the upload: it's the
    // version without the original's hidden metadata (such as where the photo was taken).
    return $name;
}

/**
 * Stores a GIF or animated PNG/WebP as uploaded (GD would discard its animation frames),
 * with its metadata removed (see lib/core/image_meta_lib.php).
 */
function store_original_photo(string $bytes, int $imageType, string $extension): string
{
    $clean = strip_image_metadata($bytes, $imageType);
    if ($clean === null || @getimagesizefromstring($clean) === false) {
        throw new RuntimeException('The photo could not be processed. Please try another image.');
    }
    $dir = photo_upload_directory();
    $name = bin2hex(random_bytes(16)) . '.' . $extension;
    if (file_put_contents($dir . '/' . $name, $clean, LOCK_EX) !== strlen($clean)) {
        @unlink($dir . '/' . $name);
        throw new RuntimeException('The photo could not be saved.');
    }
    return $name;
}

/* ---------- Multiple photos per listing ---------- */

/** A listing's photos in display order: [['id' => ..., 'file' => ..., 'alt_text' => ..., 'source_hash' => ...], ...] */
function listing_photos(int $listingId): array
{
    $stmt = db()->prepare('SELECT id, file, alt_text, source_hash FROM listing_photos WHERE listing_id = ? ORDER BY position, id');
    $stmt->execute([$listingId]);
    return $stmt->fetchAll();
}

/**
 * Leaves out uploads that are the same file as a photo already on the listing, or as an
 * earlier upload in the same batch (picked twice by mistake). Compares SHA-256 fingerprints.
 * Returns [kept uploads, their fingerprints, the left-out files' names, the kept indexes].
 */
function without_duplicate_photos(array $uploads, array $knownHashes): array
{
    $seen = array_fill_keys(array_filter($knownHashes, 'is_string'), true);
    $kept = $hashes = $skipped = $keptIndexes = [];
    foreach (array_values($uploads) as $i => $upload) {
        $tmp = (string) ($upload['tmp_name'] ?? '');
        $hash = $tmp !== '' && is_file($tmp) ? (string) hash_file('sha256', $tmp) : '';
        if ($hash !== '' && isset($seen[$hash])) {
            $skipped[] = basename((string) ($upload['name'] ?? 'photo'));
            continue;
        }
        if ($hash !== '') {
            $seen[$hash] = true;
        }
        $kept[] = $upload;
        $hashes[] = $hash !== '' ? $hash : null;
        $keptIndexes[] = $i;
    }
    return [$kept, $hashes, $skipped, $keptIndexes];
}

/** Turns a multiple file input ($_FILES['photos']) into a list of single-file arrays, skipping empty slots. */
function uploaded_files(string $field): array
{
    $f = $_FILES[$field] ?? null;
    if (!is_array($f) || !isset($f['name'])) {
        return [];
    }
    if (!is_array($f['name'])) {
        return ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE ? [] : [$f];
    }
    $files = [];
    foreach (array_keys($f['name']) as $i) {
        if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $files[] = [
            'name' => $f['name'][$i], 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i],
            'error' => $f['error'][$i], 'size' => $f['size'][$i],
        ];
    }
    return $files;
}

/**
 * Stores several uploaded photos. All or nothing: if one fails, any already
 * stored are removed and a RuntimeException is thrown. Returns the filenames.
 */
function store_photos(array $files): array
{
    $stored = [];
    try {
        foreach ($files as $i => $file) {
            try {
                $name = store_photo($file);
            } catch (RuntimeException $ex) {
                $label = count($files) > 1 ? 'Photo ' . ($i + 1) . ' (' . basename((string) $file['name']) . '): ' : '';
                throw new RuntimeException($label . $ex->getMessage());
            }
            if ($name !== null) {
                $stored[] = $name;
            }
        }
    } catch (RuntimeException $ex) {
        foreach ($stored as $name) {
            delete_photo($name);
        }
        throw $ex;
    }
    return $stored;
}

/**
 * Replaces a listing's photos with this ordered list and updates its cover photo.
 * Each item is a filename, or ['file' => ..., 'alt' => 'description for screen readers',
 * 'hash' => the uploaded file's fingerprint]. A photo kept from before keeps its fingerprint.
 */
function save_listing_photos(int $listingId, array $photos): void
{
    $photos = array_values(array_map(
        static fn (string|array $p): array => is_array($p)
            ? ['file' => (string) $p['file'], 'alt' => mb_substr(trim((string) ($p['alt'] ?? '')), 0, PHOTO_ALT_MAX), 'hash' => $p['hash'] ?? null]
            : ['file' => $p, 'alt' => '', 'hash' => null],
        $photos
    ));
    $before = db()->prepare('SELECT file, source_hash FROM listing_photos WHERE listing_id = ?');
    $before->execute([$listingId]);
    $knownHashes = $before->fetchAll(PDO::FETCH_KEY_PAIR);
    db()->prepare('DELETE FROM listing_photos WHERE listing_id = ?')->execute([$listingId]);
    $insert = db()->prepare('INSERT INTO listing_photos (listing_id, file, alt_text, source_hash, position) VALUES (?, ?, ?, ?, ?)');
    foreach ($photos as $pos => $photo) {
        $hash = $photo['hash'] ?? $knownHashes[$photo['file']] ?? null;
        $insert->execute([$listingId, $photo['file'], $photo['alt'], is_string($hash) && preg_match('/^[0-9a-f]{64}$/', $hash) ? $hash : null, $pos]);
    }
    db()->prepare('UPDATE listings SET photo = ? WHERE id = ?')->execute([$photos ? $photos[0]['file'] : null, $listingId]);
    // Make the smaller copies now (cheap if they already exist), so nobody browsing waits for them.
    foreach ($photos as $photo) {
        foreach (array_keys(PHOTO_SIZES) as $size) {
            photo_thumbnail_path($photo['file'], $size, true);
        }
    }
}

/**
 * Makes smaller copies of photos that don't have them yet (listing photos, then profile
 * photos), working through them in order and remembering where it got to, so each run only
 * does a few. Used by cron.php and tools/make-photo-copies.php. Returns how many photos it did.
 */
function make_missing_photo_copies(float $deadline, int $limit = 25): int
{
    $done = 0;
    $sources = [
        // [setting that remembers progress, query for the next photos after an id, sizes to make]
        ['photo_copies_listing_after', 'SELECT id, file FROM listing_photos WHERE id > ? ORDER BY id LIMIT 50', array_keys(PHOTO_SIZES)],
        ['photo_copies_profile_after', 'SELECT id, profile_photo AS file FROM users WHERE id > ? AND profile_photo IS NOT NULL ORDER BY id LIMIT 50', ['small']],
    ];
    foreach ($sources as [$progressKey, $sql, $sizes]) {
        $after = (int) (setting($progressKey) ?? 0);
        while ($done < $limit && microtime(true) < $deadline) {
            $stmt = db()->prepare($sql);
            $stmt->execute([$after]);
            $rows = $stmt->fetchAll();
            if (!$rows) {
                break; // this source is finished (new photos get copies when they're saved)
            }
            foreach ($rows as $row) {
                if ($done >= $limit || microtime(true) >= $deadline) {
                    break 2;
                }
                foreach ($sizes as $size) {
                    photo_thumbnail_path((string) $row['file'], $size, true);
                }
                $after = (int) $row['id'];
                $done++;
            }
            set_setting($progressKey, (string) $after);
        }
        set_setting($progressKey, (string) $after);
    }
    return $done;
}

/** How many listing and profile photos are still waiting for their smaller copies. */
function photo_copies_waiting(): int
{
    $stmt = db()->prepare(
        'SELECT (SELECT COUNT(*) FROM listing_photos WHERE id > ?)
              + (SELECT COUNT(*) FROM users WHERE id > ? AND profile_photo IS NOT NULL)'
    );
    $stmt->execute([(int) (setting('photo_copies_listing_after') ?? 0), (int) (setting('photo_copies_profile_after') ?? 0)]);
    return (int) $stmt->fetchColumn();
}

/**
 * Puts a listing's kept photos in the order the lister chose ($order: photo ids, first is
 * the cover), then applies one "id:up" / "id:down" move from the no-JavaScript buttons.
 */
function order_kept_photos(array $kept, array $order, string $move = ''): array
{
    $rank = array_flip(array_values(array_map('intval', $order)));
    usort($kept, static fn (array $a, array $b): int =>
        ($rank[(int) $a['id']] ?? PHP_INT_MAX) <=> ($rank[(int) $b['id']] ?? PHP_INT_MAX));
    if (preg_match('/^(\d+):(up|down)$/', $move, $m)) {
        $ids = array_map(static fn (array $p): int => (int) $p['id'], $kept);
        $i = array_search((int) $m[1], $ids, true);
        $j = $i === false ? false : ($m[2] === 'up' ? $i - 1 : $i + 1);
        if ($i !== false && $j >= 0 && $j < count($kept)) {
            [$kept[$i], $kept[$j]] = [$kept[$j], $kept[$i]];
        }
    }
    return array_values($kept);
}

/** Longest photo description (alt text) a lister can write. */
const PHOTO_ALT_MAX = 250;

/**
 * The alt text for a listing photo: the lister's own description when there is one,
 * otherwise "Photo 2 of 4: Black boots".
 */
function listing_photo_alt(array $photo, int $index, int $count, string $title): string
{
    $alt = trim((string) ($photo['alt_text'] ?? ''));
    return $alt !== '' ? $alt : 'Photo ' . ($index + 1) . ' of ' . $count . ': ' . $title;
}

/** How long "Undo" can bring back a listing its owner removed (the default; admins can change it). */
const LISTING_UNDO_SECONDS = 600;

/** The Undo window in seconds: the admin's setting, or the default. */
function undo_seconds(): int
{
    return function_exists('site_limit') ? site_limit('undo_minutes') * 60 : LISTING_UNDO_SECONDS;
}

/**
 * Removes a member's listing so it can still be brought back with "Undo": it disappears at
 * once (status 'removed'), but its photos, favourites and meet-ups are kept until
 * purge_removed_listings() cleans it up for good, LISTING_UNDO_SECONDS later.
 */
function remove_listing_with_undo(int $listingId): bool
{
    $stmt = db()->prepare("UPDATE listings SET removed_from = status, status = 'removed', removed_at = UTC_TIMESTAMP()
                           WHERE id = ? AND status <> 'removed'");
    $stmt->execute([$listingId]);
    return $stmt->rowCount() > 0;
}

/** "Undo": brings back this member's listings removed in the last LISTING_UNDO_SECONDS. Returns how many. */
function undo_listing_removal(int $userId, array $listingIds): int
{
    $ids = array_values(array_filter(array_map('intval', $listingIds), static fn (int $i): bool => $i > 0));
    if (!$ids) {
        return 0;
    }
    // Their own listings, and those of organisations they help run (organisation_lib.php).
    $owners = function_exists('member_account_ids') ? member_account_ids($userId) : [$userId];
    $stmt = db()->prepare('UPDATE listings SET status = removed_from, removed_from = NULL, removed_at = NULL
        WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND user_id IN (' . implode(',', array_fill(0, count($owners), '?')) . ") AND status = 'removed'
          AND removed_from IS NOT NULL AND removed_at > UTC_TIMESTAMP() - INTERVAL " . undo_seconds() . ' SECOND');
    $stmt->execute([...$ids, ...$owners]);
    return $stmt->rowCount();
}

/** Finishes removals that can no longer be undone (photos, favourites, meet-ups). Returns how many. */
function purge_removed_listings(): int
{
    $stmt = db()->query("SELECT id FROM listings WHERE status = 'removed' AND removed_from IS NOT NULL
        AND removed_at <= UTC_TIMESTAMP() - INTERVAL " . undo_seconds() . ' SECOND LIMIT 100');
    $n = 0;
    foreach (array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) as $listingId) {
        try {
            delete_listing($listingId);
            $n++;
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: could not finish removing listing ' . $listingId . ': ' . $ex->getMessage());
        }
    }
    return $n;
}

/** Offers "Undo" on the next page for listings just removed (shown once, by render_header()). */
function offer_undo_removal(array $listingIds): void
{
    $_SESSION['undo_removal'] = ['ids' => array_values(array_map('intval', $listingIds)), 'at' => time()];
}

/** The listing ids to offer "Undo" for on this page, or [] (each offer is shown once, while it can still work). */
function take_undo_removal(): array
{
    $offer = $_SESSION['undo_removal'] ?? null;
    unset($_SESSION['undo_removal']);
    return is_array($offer) && time() - (int) ($offer['at'] ?? 0) < undo_seconds() && is_array($offer['ids'] ?? null)
        ? $offer['ids'] : [];
}

/** Most listings one tick-box action on My Listings changes at once. */
const BULK_LISTING_LIMIT = 200;

/** Hides a listing while retaining its message history. */
function delete_listing(int $listingId): void
{
    $stmt = db()->prepare('SELECT photo FROM listings WHERE id = ?');
    $stmt->execute([$listingId]);
    $listing = $stmt->fetch();
    if (!$listing) {
        return;
    }
    $files = array_column(listing_photos($listingId), 'file');
    if ($listing['photo']) {
        $files[] = $listing['photo'];
    }
    // Photos a moderator hid go too (kept until now for the record).
    $hiddenStmt = db()->prepare('SELECT file FROM hidden_photos WHERE listing_id = ?');
    $hiddenStmt->execute([$listingId]);
    array_push($files, ...$hiddenStmt->fetchAll(PDO::FETCH_COLUMN));
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE listings SET status = 'removed', reserved = 0, photo = NULL, updated_at = UTC_TIMESTAMP(),
                removed_from = NULL, removed_at = COALESCE(removed_at, UTC_TIMESTAMP()) WHERE id = ?")
            ->execute([$listingId]);
        $pdo->prepare('DELETE FROM listing_photos WHERE listing_id = ?')->execute([$listingId]);
        $pdo->prepare('DELETE FROM hidden_photos WHERE listing_id = ?')->execute([$listingId]);
        $pdo->prepare('DELETE FROM listing_meetups WHERE listing_id = ?')->execute([$listingId]);
        $pdo->prepare('DELETE FROM saved_listings WHERE listing_id = ?')->execute([$listingId]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
    foreach (array_unique($files) as $file) {
        delete_photo($file);
    }
}

/** Whether a stored photo can be turned: a still JPEG, PNG or WebP (GD would lose an animation's frames). */
function photo_can_rotate(string $name): bool
{
    if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $name)) {
        return false;
    }
    // Animation markers sit near the start of the file, so the first 64 KB is enough.
    $bytes = @file_get_contents(config('upload_dir') . '/' . $name, false, null, 0, 1 << 16);
    return $bytes !== false && strpos($bytes, 'acTL') === false && strpos($bytes, 'ANIM') === false && strpos($bytes, 'ANMF') === false;
}

/**
 * Turns a stored photo clockwise by 90, 180 or 270 degrees and saves it under a new name
 * (so browsers don't show the old one from their cache). Returns the new name; the caller
 * deletes the old file once the listing is saved. Throws RuntimeException with a message to show.
 */
function rotate_stored_photo(string $name, int $clockwise): string
{
    if (!in_array($clockwise, [90, 180, 270], true) || !photo_can_rotate($name)) {
        throw new RuntimeException('That photo can\'t be rotated. Animated photos and GIFs keep their original way up.');
    }
    $source = config('upload_dir') . '/' . $name;
    $info = @getimagesize($source);
    $image = $info ? @imagecreatefromstring((string) file_get_contents($source)) : false;
    if (!$image) {
        throw new RuntimeException('The photo could not be rotated. Please try again.');
    }
    $keepAlpha = $info[2] === IMAGETYPE_PNG || $info[2] === IMAGETYPE_WEBP;
    if ($keepAlpha) {
        imagealphablending($image, false);
        imagesavealpha($image, true);
    }
    // GD turns anticlockwise for positive angles.
    $rotated = imagerotate($image, -$clockwise, $keepAlpha ? imagecolorallocatealpha($image, 0, 0, 0, 127) : 0);
    imagedestroy($image);
    if (!$rotated) {
        throw new RuntimeException('The photo could not be rotated. Please try again.');
    }
    if ($keepAlpha) {
        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);
    }
    $extension = pathinfo($name, PATHINFO_EXTENSION);
    $newName = bin2hex(random_bytes(16)) . '.' . $extension;
    $destination = photo_upload_directory() . '/' . $newName;
    $saved = match ($info[2]) {
        IMAGETYPE_JPEG => imagejpeg($rotated, $destination, 82),
        IMAGETYPE_PNG => imagepng($rotated, $destination, 9),
        IMAGETYPE_WEBP => imagewebp($rotated, $destination, 82),
        default => false,
    };
    imagedestroy($rotated);
    if (!$saved || !is_file($destination)) {
        @unlink($destination);
        throw new RuntimeException('The rotated photo could not be saved. Please try again.');
    }
    return $newName;
}

function delete_photo(?string $name): void
{
    if ($name && preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|gif)$/', $name)) {
        @unlink(config('upload_dir') . '/' . $name);
        foreach (PHOTO_SIZES as [, $folder]) {
            @unlink(config('upload_dir') . '/' . $folder . '/' . $name); // its smaller copies, if made
        }
    }
}

/**
 * Sends a stored photo to the browser and stops, or a 404 if it isn't a valid image.
 * Callers decide who may see it first. The type is read from the file itself.
 */
function serve_upload(string $name, string $cacheControl, string $size = ''): never
{
    $small = isset(PHOTO_SIZES[$size]);
    if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|gif)$/', $name) || !is_file(config('upload_dir') . '/' . $name)) {
        http_response_code(404);
        exit;
    }
    $path = $small ? photo_thumbnail_path($name, $size) : config('upload_dir') . '/' . $name;
    // Stored photos never change (a turned photo gets a new name), so a browser that already
    // has this one just gets "not modified".
    $etag = '"' . substr($name, 0, 32) . ($small ? '-' . $size : '') . '-' . (string) @filemtime($path) . '"';
    header('Cache-Control: ' . $cacheControl);
    header('ETag: ' . $etag);
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    $image = @getimagesize($path);
    $types = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp', IMAGETYPE_GIF => 'image/gif'];
    if ($image === false || !isset($types[$image[2]])) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $types[$image[2]]);
    header('Content-Length: ' . (string) filesize($path));
    readfile($path);
    exit;
}

/** "m***@example.org": enough to tell addresses apart in error.log without storing them. */
function mask_email(string $email): string
{
    $at = strrpos($email, '@');
    return $at === false ? '***' : mb_substr($email, 0, 1) . '***' . substr($email, $at);
}
