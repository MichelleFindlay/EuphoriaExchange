<?php
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        config('db_host'),
        (int) (config('db_port') ?: 3306),
        config('db_name')
    );

    // In the demo, a connection that only uses the demo_ tables (see demo_lib.php).
    $class = function_exists('demo_active') && demo_active() ? DemoPDO::class : PDO::class;
    try {
        $pdo = new $class($dsn, config('db_user'), config('db_pass'), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $ex) {
        error_log('Euphoria Exchange: database connection failed: ' . $ex->getMessage());
        http_response_code(503);
        exit('The site can\'t reach its database right now. If you run this site, check the database settings in config.php.');
    }

    // Store and compare all timestamps in UTC.
    $pdo->exec("SET time_zone = '+00:00'");
    install_schema($pdo);
    if ($pdo instanceof DemoPDO) {
        demo_ensure_seeded($pdo);
        $pdo->beginThrowawayTransaction(); // nothing done in the demo is kept
    }
    return $pdo;
}

/** Bump this whenever schema.sql changes, so existing sites upgrade themselves. */
const SCHEMA_VERSION = 26;

/**
 * Creates the tables from schema.sql the first time the site runs, and
 * upgrades databases created by older versions. Every statement in
 * schema.sql is "IF NOT EXISTS", so re-running it only adds what's missing.
 */
function install_schema(PDO $pdo): void
{
    try {
        $stmt = $pdo->query("SELECT value FROM settings WHERE name = 'schema_version'");
        if ((int) $stmt->fetchColumn() >= SCHEMA_VERSION) {
            return;
        }
    } catch (PDOException) {
        // No settings table yet: a new or very old install.
    }

    // Upgrade: databases from before admin accounts existed.
    $hasUsers = $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn() !== false;
    if ($hasUsers && $pdo->query("SHOW COLUMNS FROM users LIKE 'is_admin'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users
            ADD COLUMN is_admin TINYINT(1) NOT NULL DEFAULT 0 AFTER area,
            ADD COLUMN is_banned TINYINT(1) NOT NULL DEFAULT 0 AFTER is_admin');
    }

    $sql = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
    $sql = preg_replace('/^--.*$/m', '', (string) $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        $pdo->exec($statement);
    }
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'is_moderator'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN is_moderator TINYINT(1) NOT NULL DEFAULT 0 AFTER is_admin');
    }

    // Upgrade: listings from before charity donations existed.
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'charity_id'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listings
            ADD COLUMN charity_id INT UNSIGNED NULL AFTER photo,
            ADD COLUMN charity_percent TINYINT UNSIGNED NULL AFTER charity_id,
            ADD CONSTRAINT listings_charity_fk FOREIGN KEY (charity_id) REFERENCES charities (id) ON DELETE SET NULL');
    }

    // Upgrade: listings from before admin review existed.
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'review_note'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE listings
            MODIFY COLUMN status ENUM('active','done','pending','rejected') NOT NULL DEFAULT 'active',
            ADD COLUMN review_note VARCHAR(500) NOT NULL DEFAULT '' AFTER status");
    }
    $pdo->exec("ALTER TABLE listings
        MODIFY COLUMN status ENUM('active','done','pending','rejected','stale','removed') NOT NULL DEFAULT 'active'");

    // Optional category-specific listing details.
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'details'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listings ADD COLUMN details TEXT NULL AFTER size');
    }

    // Reservation state is separate from listing status, so reserved items stay visible.
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'reserved'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listings ADD COLUMN reserved TINYINT(1) NOT NULL DEFAULT 0 AFTER status');
    }
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'availability_confirmed_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listings
            ADD COLUMN availability_confirmed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER updated_at,
            ADD COLUMN availability_reminder_at DATETIME NULL AFTER availability_confirmed_at,
            ADD KEY listings_availability_confirmed (status, availability_confirmed_at),
            ADD KEY listings_availability_reminder (status, availability_reminder_at)');
    }

    // Upgrade: events from before repeating events existed.
    if ($pdo->query("SHOW COLUMNS FROM meetups LIKE 'repeat_rule'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE meetups
            ADD COLUMN repeat_rule ENUM('none','weekly','fortnightly','monthly') NOT NULL DEFAULT 'none' AFTER ends_at,
            ADD COLUMN repeat_weekday TINYINT UNSIGNED NULL AFTER repeat_rule,
            ADD COLUMN repeat_week TINYINT UNSIGNED NULL AFTER repeat_weekday,
            ADD COLUMN start_time TIME NULL AFTER repeat_week,
            ADD COLUMN end_time TIME NULL AFTER start_time,
            ADD COLUMN repeat_from DATE NULL AFTER end_time,
            ADD COLUMN repeat_until DATE NULL AFTER repeat_from,
            ADD COLUMN schedule_note VARCHAR(200) NOT NULL DEFAULT '' AFTER repeat_until");
    }
    if ($pdo->query("SHOW COLUMNS FROM meetup_proposals LIKE 'meetup_id'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE meetup_proposals
            ADD COLUMN meetup_id INT UNSIGNED NULL AFTER recipient_id,
            ADD COLUMN meetup_name VARCHAR(120) NOT NULL DEFAULT \'\' AFTER meetup_id,
            ADD KEY meetup_proposals_meetup (meetup_id)');
    }

    // Upgrade: members from before member approval existed (all count as approved).
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'approval'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE users
            ADD COLUMN approval ENUM('approved','pending','rejected') NOT NULL DEFAULT 'approved' AFTER is_banned,
            ADD COLUMN approval_note VARCHAR(500) NOT NULL DEFAULT '' AFTER approval,
            ADD COLUMN join_note VARCHAR(1000) NOT NULL DEFAULT '' AFTER approval_note");
    }

    // Upgrade: members from before email verification existed count as verified.
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'email_verified_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN email_verified_at DATETIME NULL AFTER join_note');
        $pdo->exec('UPDATE users SET email_verified_at = created_at');
    }

    // Upgrade: member-controlled email notification preferences.
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'email_notify_new_message'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users
            ADD COLUMN email_notify_new_message TINYINT(1) NOT NULL DEFAULT 1 AFTER email_verified_at,
            ADD COLUMN email_notify_account_approved TINYINT(1) NOT NULL DEFAULT 1 AFTER email_notify_new_message,
            ADD COLUMN email_notify_listing_submitted TINYINT(1) NOT NULL DEFAULT 1 AFTER email_notify_account_approved,
            ADD COLUMN email_notify_listing_approved TINYINT(1) NOT NULL DEFAULT 1 AFTER email_notify_listing_submitted');
    }
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'email_notify_search_digest'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN email_notify_search_digest TINYINT(1) NOT NULL DEFAULT 1 AFTER email_notify_listing_approved');
    }
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'email_notify_listing_availability'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN email_notify_listing_availability TINYINT(1) NOT NULL DEFAULT 1 AFTER email_notify_search_digest');
    }
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'search_digest_sent_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN search_digest_sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER email_notify_search_digest');
    }
    $profileColumns = [
        'profile_text' => "ADD COLUMN profile_text VARCHAR(500) NOT NULL DEFAULT '' AFTER area",
        'profile_photo' => 'ADD COLUMN profile_photo VARCHAR(64) NULL AFTER profile_text',
        'profile_area_visible' => 'ADD COLUMN profile_area_visible TINYINT(1) NOT NULL DEFAULT 0 AFTER profile_photo',
        'show_last_seen' => 'ADD COLUMN show_last_seen TINYINT(1) NOT NULL DEFAULT 1 AFTER profile_area_visible',
        'last_seen_at' => 'ADD COLUMN last_seen_at DATETIME NULL AFTER show_last_seen',
    ];
    foreach ($profileColumns as $column => $definition) {
        if ($pdo->query("SHOW COLUMNS FROM users LIKE '{$column}'")->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE users ' . $definition);
        }
    }
    $sizeProfileColumns = [
        'size_clothing' => "ADD COLUMN size_clothing VARCHAR(255) NOT NULL DEFAULT '' AFTER last_seen_at",
        'size_shoes' => "ADD COLUMN size_shoes VARCHAR(255) NOT NULL DEFAULT '' AFTER size_clothing",
        'size_gear' => "ADD COLUMN size_gear VARCHAR(255) NOT NULL DEFAULT '' AFTER size_shoes",
    ];
    foreach ($sizeProfileColumns as $column => $definition) {
        if ($pdo->query("SHOW COLUMNS FROM users LIKE '{$column}'")->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE users ' . $definition);
        }
    }
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'charity_name'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE listings ADD COLUMN charity_name VARCHAR(120) NOT NULL DEFAULT '' AFTER charity_percent");
    }
    $pdo->exec('UPDATE listings l JOIN charities c ON c.id = l.charity_id SET l.charity_name = c.name WHERE l.charity_name = \'\'');
    if ($pdo->query("SHOW COLUMNS FROM saved_listings LIKE 'last_notified_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE saved_listings
            ADD COLUMN last_notified_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER created_at,
            ADD COLUMN last_seen_price_pence INT UNSIGNED NULL AFTER last_notified_at,
            ADD COLUMN last_seen_status VARCHAR(20) NOT NULL DEFAULT \'active\' AFTER last_seen_price_pence,
            ADD COLUMN last_seen_reserved TINYINT(1) NOT NULL DEFAULT 0 AFTER last_seen_status');
        $pdo->exec('UPDATE saved_listings s JOIN listings l ON l.id = s.listing_id
            SET s.last_seen_price_pence = l.price_pence, s.last_seen_status = l.status, s.last_seen_reserved = l.reserved');
    }
    $pdo->exec("ALTER TABLE meetup_proposals
        MODIFY COLUMN status ENUM('pending','accepted','declined','cancelled','completed') NOT NULL DEFAULT 'pending'");
    if ($pdo->query("SHOW COLUMNS FROM meetup_proposals LIKE 'proposer_completed_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE meetup_proposals
            ADD COLUMN proposer_completed_at DATETIME NULL AFTER status,
            ADD COLUMN recipient_completed_at DATETIME NULL AFTER proposer_completed_at');
    }

    // Upgrade: two-factor sign-in and passkeys.
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'totp_secret'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users
            ADD COLUMN totp_secret VARCHAR(64) NULL AFTER email_verified_at,
            ADD COLUMN totp_last_step BIGINT NULL AFTER totp_secret,
            ADD COLUMN webauthn_handle VARCHAR(64) NULL AFTER totp_last_step');
    }

    // Upgrade: copy single photos from before multiple photos existed (safe to re-run).
    $pdo->exec('INSERT INTO listing_photos (listing_id, file, position)
        SELECT l.id, l.photo, 0 FROM listings l
        WHERE l.photo IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM listing_photos p WHERE p.listing_id = l.id)');

    // Upgrade: discreet mode for emails and push alerts.
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'discreet_mode'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN discreet_mode TINYINT(1) NOT NULL DEFAULT 0 AFTER email_verified_at');
    }
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'email_notify_wanted'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN email_notify_wanted TINYINT(1) NOT NULL DEFAULT 1 AFTER email_notify_listing_availability');
    }

    // Upgrade: showing a listing's "meet around" area is now optional and off by default.
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'show_area'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listings ADD COLUMN show_area TINYINT(1) NOT NULL DEFAULT 0 AFTER area');
    }

    // Upgrade: scam and safety warnings remembered on each message.
    if ($pdo->query("SHOW COLUMNS FROM messages LIKE 'risk_flags'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE messages ADD COLUMN risk_flags VARCHAR(120) NOT NULL DEFAULT '' AFTER body");
    }

    // Upgrade: signing out other sessions when a password is changed or reset.
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'session_version'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 0 AFTER webauthn_handle');
    }

    $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
        ->execute(['schema_version', (string) SCHEMA_VERSION]);
}

/* ---------- Site settings changed from the admin panel ---------- */

function setting(string $name): ?string
{
    static $cache = null;
    if ($name === '') { // reset the cache after a change
        $cache = null;
        return null;
    }
    $cache ??= db()->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    return $cache[$name] ?? null;
}

function set_setting(string $name, string $value): void
{
    db()->prepare('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
        ->execute([$name, $value]);
    setting('');
}

function site_name(): string
{
    $name = trim(setting('site_name') ?? '');
    return $name !== '' ? $name : (string) config('site_name');
}

/** True when browsing and listings are only visible to logged-in members. */
function members_only(): bool
{
    $v = setting('members_only');
    return $v === null ? (bool) config('members_only') : $v === '1';
}

/** Whether visitors may see public event and place details. */
function public_meetups_enabled(): bool
{
    return setting('public_meetups') !== '0';
}
