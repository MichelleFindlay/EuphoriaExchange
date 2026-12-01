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
    }
    if ($user === null) {
        unset($_SESSION['user_id'], $_SESSION['session_version']);
    } elseif (!empty($user['show_last_seen'])) {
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
function size_profile_filter(array $user): array
{
    $clauses = [];
    $params = [];
    foreach (['clothing' => 'size_clothing', 'shoes' => 'size_shoes', 'gear' => 'size_gear'] as $category => $field) {
        $raw = is_string($user[$field] ?? null) ? $user[$field] : '';
        $terms = preg_split('/[,;\r\n]+/u', $raw) ?: [];
        $quotedTerms = [];
        foreach ($terms as $term) {
            $term = trim($term);
            if ($term === '' || mb_strlen($term) > 60) {
                continue;
            }
            $quotedTerms[] = strtr($term, [
                '\\' => '\\\\', '.' => '\.', '^' => '\^', '$' => '\$', '*' => '\*',
                '+' => '\+', '?' => '\?', '(' => '\(', ')' => '\)', '[' => '\[',
                ']' => '\]', '{' => '\{', '}' => '\}', '|' => '\|',
            ]);
        }
        if ($quotedTerms) {
            $params[] = $category;
            $params[] = '(^|[^[:alnum:]])(' . implode('|', array_unique($quotedTerms)) . ')'
                . '([^[:alnum:]]|$)';
            $clauses[] = '(l.category = ? AND l.size REGEXP ?)';
        }
    }
    return [$clauses ? '(' . implode(' OR ', $clauses) . ')' : '', $params];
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
        'INSERT INTO users (username, email, password_hash, display_name, pronouns, area, is_admin, approval, join_note, email_verified_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ' . ($admin ? 'UTC_TIMESTAMP()' : 'NULL') . ')'
    );
    $stmt->execute([
        $v['username'], $v['email'], password_hash($password, PASSWORD_DEFAULT),
        $v['display_name'], $v['pronouns'], $v['area'], $admin ? 1 : 0,
        $pending && !$admin ? 'pending' : 'approved', $joinNote,
    ]);
    return (int) db()->lastInsertId();
}

/** Deletes a user, their profile and listing photos, listings and messages. */
function delete_account(int $userId): void
{
    $stmt = db()->prepare(
        'SELECT p.file FROM listing_photos p JOIN listings l ON l.id = p.listing_id WHERE l.user_id = ?
         UNION SELECT photo FROM listings WHERE user_id = ? AND photo IS NOT NULL'
    );
    $stmt->execute([$userId, $userId]);
    $photos = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $stmt = db()->prepare('SELECT profile_photo FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $profilePhoto = $stmt->fetchColumn();
    if ($profilePhoto) {
        $photos[] = $profilePhoto;
    }
    db()->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
    foreach ($photos as $photo) {
        delete_photo($photo);
    }
}

/** True when this member's new or edited listings must be approved by an admin first. */
function needs_review(array $user): bool
{
    return setting('require_approval') === '1' && !is_admin($user);
}

function pending_count(): int
{
    return (int) db()->query("SELECT COUNT(*) FROM listings WHERE status = 'pending'")->fetchColumn();
}

/** Sends a site message about a listing (used for review decisions). */
function send_message(int $listingId, int $from, int $to, string $body): void
{
    db()->prepare('INSERT INTO messages (listing_id, sender_id, recipient_id, body) VALUES (?, ?, ?, ?)')
        ->execute([$listingId, $from, $to, $body]);
}

const LISTING_STATUSES = [
    'active'   => 'Live',
    'done'     => 'Sold',
    'pending'  => 'Waiting for review',
    'rejected' => 'Not approved',
    'stale'    => 'Needs confirmation',
    'removed'  => 'Removed',
];

function admin_count(): int
{
    return (int) db()->query('SELECT COUNT(*) FROM users WHERE is_admin = 1 AND is_banned = 0')->fetchColumn();
}

function log_in(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['session_version'] = (int) ($user['session_version'] ?? 0);
}

/**
 * Signs the member out everywhere else: every session that logged in before this call
 * stops working on its next request. Returns the new version, so the caller's own
 * session can keep going by storing it.
 */
function bump_session_version(int $userId): int
{
    db()->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = ?')->execute([$userId]);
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
    $stmt = db()->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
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
    // The demo's example listings use built-in illustrations rather than uploads.
    if ($file !== null && preg_match('/^demo-[a-z0-9-]+\.svg$/', $file)) {
        return 'images/demo/' . $file;
    }
    return $file ? 'photo?file=' . rawurlencode($file) : null;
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
 * with its metadata removed (see lib/image_meta_lib.php).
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

/** A listing's photos in display order: [['id' => ..., 'file' => ...], ...] */
function listing_photos(int $listingId): array
{
    $stmt = db()->prepare('SELECT id, file FROM listing_photos WHERE listing_id = ? ORDER BY position, id');
    $stmt->execute([$listingId]);
    return $stmt->fetchAll();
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

/** Replaces a listing's photos with this ordered list and updates its cover photo. */
function save_listing_photos(int $listingId, array $files): void
{
    db()->prepare('DELETE FROM listing_photos WHERE listing_id = ?')->execute([$listingId]);
    $insert = db()->prepare('INSERT INTO listing_photos (listing_id, file, position) VALUES (?, ?, ?)');
    foreach (array_values($files) as $pos => $file) {
        $insert->execute([$listingId, $file, $pos]);
    }
    db()->prepare('UPDATE listings SET photo = ? WHERE id = ?')->execute([$files ? array_values($files)[0] : null, $listingId]);
}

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
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE listings SET status = 'removed', reserved = 0, photo = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            ->execute([$listingId]);
        $pdo->prepare('DELETE FROM listing_photos WHERE listing_id = ?')->execute([$listingId]);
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

function delete_photo(?string $name): void
{
    if ($name && preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|gif)$/', $name)) {
        @unlink(config('upload_dir') . '/' . $name);
    }
}

/**
 * Sends a stored photo to the browser and stops, or a 404 if it isn't a valid image.
 * Callers decide who may see it first. The type is read from the file itself.
 */
function serve_upload(string $name, string $cacheControl): never
{
    $path = config('upload_dir') . '/' . $name;
    $image = preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|gif)$/', $name) && is_file($path) ? @getimagesize($path) : false;
    $types = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp', IMAGETYPE_GIF => 'image/gif'];
    if ($image === false || !isset($types[$image[2]])) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $types[$image[2]]);
    header('Content-Length: ' . (string) filesize($path));
    header('Cache-Control: ' . $cacheControl);
    readfile($path);
    exit;
}

/** "m***@example.org": enough to tell addresses apart in error.log without storing them. */
function mask_email(string $email): string
{
    $at = strrpos($email, '@');
    return $at === false ? '***' : mb_substr($email, 0, 1) . '***' . substr($email, $at);
}
