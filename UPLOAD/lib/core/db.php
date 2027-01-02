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
const SCHEMA_VERSION = 71; // 42: typing_states; 43: message_reactions (both created from schema.sql); 44: hidden_badges; 45: admin options; 46: Discord DMs; 47: any emoji as a reaction; 48: photo fingerprints, starred messages, meet-up place cards, price history; 49: offer cards in conversations; 50: snoozed conversations, member_quick_replies (from schema.sql); 51: private conversation notes, evening-before meet-up reminders, away auto-reply; 52: reservations that end; 53: offer reminders; 54: room for any badge given by hand; 55: the site's own account; 56: meet-up suggestions as cards in the conversation; 57: Discord notification choices; 58: organisations, organisation_members (from schema.sql); 59: organisation pictures, accounts and shared inboxes; 60: organisation cover images; 61: organisation_log (from schema.sql); 62: the bookshelf: books to borrow, book_loans and book_waitlist (from schema.sql); 63: the Booknook cat's breed (users.cat_skin); 64: its name (users.cat_name); 65: where it shows (users.cat_where); 66: drop-offs (meetups/organisations.dropoff, meetup_proposals.handover), help-request alerts, the admin digest, listing_view_days and time_swap_hours (from schema.sql); 67: drop-off opening hours, clothing measurements, quiet hours, swap matches from saved searches (opt-in); 68: drop-off closures, measurements on wanted posts, swap match alerts; 69: launch_signups (from schema.sql) and 'launch' outbox items; 70: pre-registered accounts (users.prelaunch); 71: chat_posts (from schema.sql)

/**
 * Creates the tables from schema.sql the first time the site runs, and
 * upgrades databases created by older versions. Every statement in
 * schema.sql is "IF NOT EXISTS", so re-running it only adds what's missing.
 */
function install_schema(PDO $pdo): void
{
    try {
        // Read every setting once: it's the version check, and it fills setting()'s cache,
        // so the page doesn't read the settings table a second time.
        $all = $pdo->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
        if ((int) ($all['schema_version'] ?? 0) >= SCHEMA_VERSION) {
            setting('', $all);
            return;
        }
    } catch (PDOException) {
        // No settings table yet: a new or very old install.
    }

    // Only one request upgrades at a time, and it keeps going even if the visitor leaves or
    // the page times out for them, so a slow upgrade can't restart on every page and pile up.
    @ignore_user_abort(true);
    @set_time_limit(600);
    $lock = $pdo instanceof DemoPDO ? 'euphoria-schema-upgrade-demo' : 'euphoria-schema-upgrade';
    if ((int) $pdo->query("SELECT GET_LOCK('{$lock}', 20)")->fetchColumn() !== 1) {
        // Another request is upgrading right now: ask this visitor to come back shortly.
        http_response_code(503);
        header('Retry-After: 30');
        exit('The site is being upgraded. Please try again in a minute.');
    }
    try {
        try {
            // It may have finished while this request waited for the lock.
            $version = (int) $pdo->query("SELECT value FROM settings WHERE name = 'schema_version'")->fetchColumn();
            if ($version >= SCHEMA_VERSION) {
                return;
            }
        } catch (PDOException) {
            // No settings table yet.
        }
        run_schema_upgrade($pdo);
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('{$lock}')");
    }
}

/** Creates any missing tables from schema.sql and brings older databases up to date. */
function run_schema_upgrade(PDO $pdo): void
{
    // Upgrade: databases from before admin accounts existed.
    $hasUsers = $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn() !== false;
    if ($hasUsers && $pdo->query("SHOW COLUMNS FROM users LIKE 'is_admin'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users
            ADD COLUMN is_admin TINYINT(1) NOT NULL DEFAULT 0 AFTER area,
            ADD COLUMN is_banned TINYINT(1) NOT NULL DEFAULT 0 AFTER is_admin');
    }

    $sql = file_get_contents(dirname(__DIR__, 2) . '/database/schema.sql');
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
        MODIFY COLUMN status ENUM('active','done','pending','rejected','stale','removed','draft') NOT NULL DEFAULT 'active'");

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

    // Upgrade: pausing all your listings, and muted words and categories.
    $memberControlColumns = [
        'listings_paused_at' => 'ADD COLUMN listings_paused_at DATETIME NULL AFTER session_version',
        'muted_words' => "ADD COLUMN muted_words VARCHAR(2000) NOT NULL DEFAULT '' AFTER listings_paused_at",
        'muted_categories' => "ADD COLUMN muted_categories VARCHAR(2000) NOT NULL DEFAULT '' AFTER muted_words",
    ];
    foreach ($memberControlColumns as $column => $definition) {
        if ($pdo->query("SHOW COLUMNS FROM users LIKE '{$column}'")->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE users ' . $definition);
        }
    }

    // Upgrade: choosing which push alerts to get, and hashed sign-up / sign-in network
    // addresses for spotting returning suspended members.
    $safetyColumns = [
        'push_muted' => "ADD COLUMN push_muted VARCHAR(255) NOT NULL DEFAULT '' AFTER muted_categories",
        'signup_ip_hash' => 'ADD COLUMN signup_ip_hash CHAR(64) NULL AFTER push_muted',
        'last_ip_hash' => 'ADD COLUMN last_ip_hash CHAR(64) NULL AFTER signup_ip_hash',
    ];
    foreach ($safetyColumns as $column => $definition) {
        if ($pdo->query("SHOW COLUMNS FROM users LIKE '{$column}'")->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE users ' . $definition);
        }
    }

    // Upgrade: photo descriptions for screen readers.
    if ($pdo->query("SHOW COLUMNS FROM listing_photos LIKE 'alt_text'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE listing_photos ADD COLUMN alt_text VARCHAR(250) NOT NULL DEFAULT '' AFTER file");
    }

    // Upgrade: the private "did it go OK?" check-in after meet-ups. Meet-ups already past
    // count as asked, so members aren't sent check-ins for old plans.
    if ($pdo->query("SHOW COLUMNS FROM meetup_proposals LIKE 'checkin_sent_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE meetup_proposals
            ADD COLUMN proposer_checkin VARCHAR(10) NULL AFTER recipient_completed_at,
            ADD COLUMN recipient_checkin VARCHAR(10) NULL AFTER proposer_checkin,
            ADD COLUMN checkin_sent_at DATETIME NULL AFTER recipient_checkin');
        $pdo->exec('UPDATE meetup_proposals SET checkin_sent_at = UTC_TIMESTAMP() WHERE starts_at < UTC_TIMESTAMP()');
    }

    // Upgrade: reporting a bundle.
    if ($pdo->query("SHOW COLUMNS FROM member_reports LIKE 'bundle_id'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE member_reports
            ADD COLUMN bundle_id INT UNSIGNED NULL AFTER message_id,
            ADD CONSTRAINT member_reports_bundle_fk FOREIGN KEY (bundle_id) REFERENCES bundles (id) ON DELETE SET NULL');
    }

    // Upgrade: messages that also ask about other listings, or about a bundle.
    if ($pdo->query("SHOW COLUMNS FROM messages LIKE 'listing_refs'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE messages
            ADD COLUMN listing_refs VARCHAR(255) NOT NULL DEFAULT '' AFTER risk_flags,
            ADD COLUMN bundle_id INT UNSIGNED NULL AFTER listing_refs,
            ADD CONSTRAINT messages_bundle_fk FOREIGN KEY (bundle_id) REFERENCES bundles (id) ON DELETE SET NULL");
    }

    // Upgrade: indexes for the busiest lookups (every photo request, the newest-first browse
    // page and the meet-up check-in scan).
    $indexes = [
        'listings' => ['listings_recent' => '(status, created_at)', 'listings_photo' => '(photo)'],
        'listing_photos' => ['listing_photos_file' => '(file)'],
        'meetup_proposals' => ['meetup_proposals_checkin' => '(checkin_sent_at, starts_at)'],
        'messages' => ['messages_sent' => '(sender_id, listing_id, recipient_id)',
                       'messages_received' => '(recipient_id, listing_id, sender_id, read_at)'],
    ];
    foreach ($indexes as $table => $tableIndexes) {
        foreach ($tableIndexes as $index => $columns) {
            // Table, index and column names are the fixed values above.
            if ($pdo->query("SHOW INDEX FROM {$table} WHERE Key_name = '{$index}'")->fetchColumn() === false) {
                $pdo->exec("ALTER TABLE {$table} ADD KEY {$index} {$columns}");
            }
        }
    }

    // Upgrade: the first-visit checklist for new members.
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'checklist'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE users ADD COLUMN checklist VARCHAR(100) NOT NULL DEFAULT '' AFTER last_ip_hash");
        // Existing members have found their way around already.
        $pdo->exec("UPDATE users SET checklist = 'dismissed'");
    }

    // Upgrade: an away message to go with "Take a break", listings posted to a community
    // chat (Discord or Matrix), and outbox items for those posts (and for the launch list).
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'away_message'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE users ADD COLUMN away_message VARCHAR(200) NOT NULL DEFAULT '' AFTER listings_paused_at");
    }
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'chat_posted'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listings ADD COLUMN chat_posted TINYINT(1) NOT NULL DEFAULT 0 AFTER reserved');
        // Listings already live aren't announced all at once.
        $pdo->exec('UPDATE listings SET chat_posted = 1');
    }
    $pdo->exec("ALTER TABLE outbox MODIFY COLUMN kind ENUM('email','push','chat','discord','launch') NOT NULL");

    // Upgrade: Discord account verification (Admin → Settings → Discord verification).
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'discord_id'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE users
            ADD COLUMN discord_id VARCHAR(25) NULL AFTER checklist,
            ADD COLUMN discord_username VARCHAR(40) NOT NULL DEFAULT '' AFTER discord_id,
            ADD COLUMN discord_role_ok TINYINT(1) NOT NULL DEFAULT 0 AFTER discord_username,
            ADD COLUMN discord_checked_at DATETIME NULL AFTER discord_role_ok,
            ADD COLUMN approved_by_discord TINYINT(1) NOT NULL DEFAULT 0 AFTER discord_checked_at,
            ADD UNIQUE KEY users_discord (discord_id),
            ADD KEY users_discord_check (discord_checked_at)");
    }

    // Upgrade: area privacy. Listings can show just the town ("Gloucester") rather than the area as
    // typed; existing listings keep showing what their listers chose before.
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'area_shown'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE listings
            ADD COLUMN area_precision ENUM('town','exact') NOT NULL DEFAULT 'town' AFTER show_area,
            ADD COLUMN area_shown VARCHAR(100) NOT NULL DEFAULT '' AFTER area_precision,
            ADD KEY listings_area_shown (area_shown)");
        $pdo->exec("UPDATE listings SET area_precision = 'exact', area_shown = IF(show_area = 1, area, '')");
    }

    // Upgrade: instant alerts for saved searches (as soon as something new matches).
    if ($pdo->query("SHOW COLUMNS FROM saved_searches LIKE 'alert_now'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE saved_searches
            ADD COLUMN alert_now TINYINT(1) NOT NULL DEFAULT 0 AFTER criteria,
            ADD COLUMN alert_checked_at DATETIME NULL AFTER alert_now,
            ADD KEY saved_searches_alert (alert_now, alert_checked_at)');
    }

    // Upgrade: descriptions (for screen readers) on photos sent in messages.
    if ($pdo->query("SHOW COLUMNS FROM message_photos LIKE 'alt_text'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE message_photos ADD COLUMN alt_text VARCHAR(250) NOT NULL DEFAULT '' AFTER file");
    }

    // Upgrade: view counts sellers see on My Listings (a total only, not who looked).
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'view_count'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listings ADD COLUMN view_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER availability_reminder_at');
    }

    // Upgrade: who a listing was sold to (picked from its conversations when marking it sold).
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'sold_to'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listings ADD COLUMN sold_to INT UNSIGNED NULL AFTER view_count,
            ADD CONSTRAINT listings_sold_to_fk FOREIGN KEY (sold_to) REFERENCES users (id) ON DELETE SET NULL');
    }

    // Upgrade: when a member last looked at Browse, for "new since your last visit".
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'browse_seen_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN browse_seen_at DATETIME NULL AFTER listings_paused_at');
    }

    // Upgrade: a return date for Take a break ("Back on the 20th"), when listings come back by themselves.
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'away_until'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN away_until DATE NULL AFTER browse_seen_at');
    }

    // Upgrade: "Undo" after removing a listing (it's only cleaned up for good a few minutes later).
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'removed_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listings ADD COLUMN removed_at DATETIME NULL AFTER sold_to, ADD COLUMN removed_from VARCHAR(20) NULL AFTER removed_at');
    }
    // Upgrade: pinned conversations, and reminders before agreed meet-ups.
    if ($pdo->query("SHOW COLUMNS FROM conversation_states LIKE 'pinned_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE conversation_states ADD COLUMN pinned_at DATETIME NULL AFTER updated_at');
    }
    if ($pdo->query("SHOW COLUMNS FROM meetup_proposals LIKE 'reminder_sent_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE meetup_proposals ADD COLUMN reminder_sent_at DATETIME NULL AFTER checkin_sent_at');
    }
    // Upgrade: whether a member keeps the quick replies folded away (remembered on their account).
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'quick_replies_folded'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN quick_replies_folded TINYINT(1) NOT NULL DEFAULT 0 AFTER away_until');
    }
    // Upgrade: muting a conversation, deleting a message you sent, replying to one, and opt-in read receipts.
    if ($pdo->query("SHOW COLUMNS FROM conversation_states LIKE 'muted'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE conversation_states ADD COLUMN muted TINYINT(1) NOT NULL DEFAULT 0 AFTER pinned_at');
    }
    if ($pdo->query("SHOW COLUMNS FROM messages LIKE 'seen_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE messages ADD COLUMN seen_at DATETIME NULL AFTER read_at,
            ADD COLUMN deleted_at DATETIME NULL AFTER seen_at, ADD COLUMN reply_to_id INT UNSIGNED NULL AFTER deleted_at');
    }
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'read_receipts'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN read_receipts TINYINT(1) NOT NULL DEFAULT 0 AFTER quick_replies_folded');
    }
    // Upgrade: profile badges a member has chosen to hide.
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'hidden_badges'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE users ADD COLUMN hidden_badges VARCHAR(255) NOT NULL DEFAULT '' AFTER read_receipts");
    }
    // Upgrade: badges given by admins, temporary restrictions, hidden messages and claimed reports
    // (invite_codes, member_notes and hidden_photos are created from schema.sql).
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'manual_badges'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE users ADD COLUMN manual_badges VARCHAR(100) NOT NULL DEFAULT '' AFTER hidden_badges,
            ADD COLUMN messages_paused_until DATETIME NULL AFTER manual_badges, ADD COLUMN review_until DATETIME NULL AFTER messages_paused_until");
    }
    if ($pdo->query("SHOW COLUMNS FROM messages LIKE 'hidden_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE messages ADD COLUMN hidden_at DATETIME NULL AFTER reply_to_id, ADD COLUMN hidden_by INT UNSIGNED NULL AFTER hidden_at');
    }
    // Upgrade: any emoji as a reaction (stored as the emoji itself; the three old names become theirs).
    if ((int) $pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'message_reactions' AND COLUMN_NAME = 'reaction'")->fetchColumn() < 40) {
        $pdo->exec('ALTER TABLE message_reactions MODIFY COLUMN reaction VARCHAR(40) NOT NULL');
        $pdo->exec("UPDATE message_reactions SET reaction = CASE reaction WHEN 'thumbs' THEN '👍' WHEN 'heart' THEN '❤️' WHEN 'check' THEN '✅' ELSE reaction END");
    }
    // Upgrade: notifications by Discord direct message for verified members (on unless they switch it off).
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'discord_dm'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN discord_dm TINYINT(1) NOT NULL DEFAULT 1 AFTER review_until,
            ADD COLUMN discord_dm_channel VARCHAR(25) NULL AFTER discord_dm');
    }
    // Upgrade: a fingerprint of each uploaded listing photo, to spot the same photo added twice.
    if ($pdo->query("SHOW COLUMNS FROM listing_photos LIKE 'source_hash'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listing_photos ADD COLUMN source_hash CHAR(64) NULL AFTER alt_text');
    }
    // Upgrade: an event or place shared in a conversation as a card (message_stars comes from schema.sql).
    if ($pdo->query("SHOW COLUMNS FROM messages LIKE 'meetup_id'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE messages ADD COLUMN meetup_id INT UNSIGNED NULL AFTER bundle_id');
    }
    // Upgrade: "Snooze" a conversation until a chosen time.
    if ($pdo->query("SHOW COLUMNS FROM conversation_states LIKE 'snoozed_until'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE conversation_states ADD COLUMN snoozed_until DATETIME NULL AFTER muted,
            ADD COLUMN snoozed_at DATETIME NULL AFTER snoozed_until');
    }
    // Upgrade: a reservation for someone, until a time (then the item is live again).
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'reserved_until'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listings ADD COLUMN reserved_for INT UNSIGNED NULL AFTER reserved,
            ADD COLUMN reserved_until DATETIME NULL AFTER reserved_for');
    }
    // Upgrade: a reminder shortly before a waiting offer runs out.
    if ($pdo->query("SHOW COLUMNS FROM listing_offers LIKE 'reminded_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listing_offers ADD COLUMN reminded_at DATETIME NULL AFTER responded_at');
    }
    // Upgrade: a private note on a conversation, only for the member who wrote it.
    if ($pdo->query("SHOW COLUMNS FROM conversation_states LIKE 'note'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE conversation_states ADD COLUMN note VARCHAR(500) NOT NULL DEFAULT '' AFTER snoozed_at");
    }
    // Upgrade: a reminder the evening before an agreed meet-up (as well as the one shortly before).
    if ($pdo->query("SHOW COLUMNS FROM meetup_proposals LIKE 'eve_reminder_sent_at'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE meetup_proposals ADD COLUMN eve_reminder_sent_at DATETIME NULL AFTER reminder_sent_at');
    }
    // Upgrade: while taking a break, answer new messages with the away message automatically.
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'away_autoreply'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN away_autoreply TINYINT(1) NOT NULL DEFAULT 0 AFTER away_until');
    }
    // Upgrade: an offer shown as a card in the conversation, where it can be answered.
    if ($pdo->query("SHOW COLUMNS FROM messages LIKE 'offer_id'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE messages ADD COLUMN offer_id INT UNSIGNED NULL AFTER meetup_id');
    }
    // Upgrade: "was £12, now £8" after a price drop.
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'was_price_pence'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listings ADD COLUMN was_price_pence INT UNSIGNED NULL AFTER price_pence,
            ADD COLUMN price_dropped_at DATETIME NULL AFTER was_price_pence');
    }
    if ($pdo->query("SHOW COLUMNS FROM member_reports LIKE 'claimed_by'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE member_reports ADD COLUMN claimed_by INT UNSIGNED NULL AFTER reviewed_at,
            ADD COLUMN claimed_at DATETIME NULL AFTER claimed_by, ADD COLUMN team_note VARCHAR(1000) NOT NULL DEFAULT '' AFTER claimed_at");
    }
    // Upgrade: admins can give any badge by hand (Members → Give badge), so there's room for them all.
    if ((int) $pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'manual_badges'")->fetchColumn() < 255) {
        $pdo->exec("ALTER TABLE users MODIFY COLUMN manual_badges VARCHAR(255) NOT NULL DEFAULT ''");
    }
    // Upgrade: the site's own account, which messages from the team come from (site_account_lib.php).
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'is_system'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN is_system TINYINT(1) NOT NULL DEFAULT 0 AFTER approved_by_discord');
    }

    // Upgrade: a meet-up suggestion shown as a card in the conversation, answered there.
    if ($pdo->query("SHOW COLUMNS FROM messages LIKE 'proposal_id'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE messages ADD COLUMN proposal_id INT UNSIGNED NULL AFTER offer_id');
    }

    // Upgrade: choosing which notifications go to Discord, apart from push. Until now Discord
    // followed the push choices, so each member starts with those.
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'discord_muted'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE users ADD COLUMN discord_muted VARCHAR(255) NOT NULL DEFAULT '' AFTER discord_dm_channel");
        $pdo->exec('UPDATE users SET discord_muted = push_muted');
    }

    // Upgrade: an organisation's picture, its own account (for its listings and shared inbox), and
    // who in an organisation wrote each message sent from its inbox.
    if ($pdo->query("SHOW COLUMNS FROM organisations LIKE 'account_id'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE organisations ADD COLUMN photo VARCHAR(64) NULL AFTER pending_name,
            ADD COLUMN account_id INT UNSIGNED NULL AFTER photo,
            ADD CONSTRAINT organisations_account_fk FOREIGN KEY (account_id) REFERENCES users (id) ON DELETE SET NULL');
    }
    // Upgrade: an organisation's cover image (the banner across the top of its profile).
    if ($pdo->query("SHOW COLUMNS FROM organisations LIKE 'cover'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE organisations ADD COLUMN cover VARCHAR(64) NULL AFTER photo');
    }
    if ($pdo->query("SHOW COLUMNS FROM messages LIKE 'sent_by'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE messages ADD COLUMN sent_by INT UNSIGNED NULL AFTER hidden_by');
    }

    // Upgrade: the bookshelf. Books to borrow ('lend', or 'sell' and lendable), the longest loan
    // offered, and books put away for now (book_loans and book_waitlist come from schema.sql).
    $kindColumn = $pdo->query("SHOW COLUMNS FROM listings LIKE 'kind'")->fetch();
    if ($kindColumn && !str_contains((string) $kindColumn['Type'], "'lend'")) {
        $pdo->exec("ALTER TABLE listings MODIFY kind ENUM('sell','swap','free','time','lend') NOT NULL");
    }
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'lendable'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listings ADD COLUMN lendable TINYINT(1) NOT NULL DEFAULT 0 AFTER removed_from,
            ADD COLUMN loan_max_days SMALLINT UNSIGNED NULL AFTER lendable,
            ADD COLUMN paused_at DATETIME NULL AFTER loan_max_days');
    }
    // Upgrade: the breed someone chose for the Booknook's cat (BOOKSHELF_CAT_SKINS; '' is the grey tabby).
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'cat_skin'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE users ADD COLUMN cat_skin VARCHAR(20) NOT NULL DEFAULT '' AFTER size_gear");
    }
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'cat_name'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE users ADD COLUMN cat_name VARCHAR(20) NOT NULL DEFAULT '' AFTER cat_skin");
    }
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'cat_where'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE users ADD COLUMN cat_where VARCHAR(10) NOT NULL DEFAULT '' AFTER cat_name");
    }

    // Upgrade: drop-offs, for handing things over without meeting (dropoff_lib.php). Places and
    // organisations can take drop-offs, and a meet-up plan can be a drop-off instead.
    if ($pdo->query("SHOW COLUMNS FROM meetups LIKE 'dropoff'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE meetups ADD COLUMN dropoff TINYINT(1) NOT NULL DEFAULT 0 AFTER schedule_note,
            ADD COLUMN dropoff_notes VARCHAR(500) NOT NULL DEFAULT '' AFTER dropoff");
    }
    if ($pdo->query("SHOW COLUMNS FROM organisations LIKE 'dropoff'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE organisations ADD COLUMN dropoff TINYINT(1) NOT NULL DEFAULT 0 AFTER account_id,
            ADD COLUMN dropoff_address VARCHAR(200) NOT NULL DEFAULT '' AFTER dropoff,
            ADD COLUMN dropoff_notes VARCHAR(500) NOT NULL DEFAULT '' AFTER dropoff_address");
    }
    if ($pdo->query("SHOW COLUMNS FROM meetup_proposals LIKE 'handover'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE meetup_proposals ADD COLUMN handover ENUM('meet','dropoff') NOT NULL DEFAULT 'meet' AFTER eve_reminder_sent_at,
            ADD COLUMN dropoff_org_id INT UNSIGNED NULL AFTER handover,
            ADD COLUMN dropoff_code VARCHAR(8) NULL AFTER dropoff_org_id,
            ADD COLUMN collected_by INT UNSIGNED NULL AFTER dropoff_code,
            ADD KEY meetup_proposals_dropoff_org (dropoff_org_id, status)");
    }
    // Upgrade: "someone needs help with a skill you offer" (help requests), and the admins' weekly summary email.
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'help_alerts'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN help_alerts TINYINT(1) NOT NULL DEFAULT 1 AFTER away_autoreply,
            ADD COLUMN admin_digest TINYINT(1) NOT NULL DEFAULT 1 AFTER help_alerts');
    }

    // Upgrade: drop-off points' opening hours (dropoff_lib.php).
    foreach (['meetups', 'organisations'] as $dropoffTable) {
        if ($pdo->query("SHOW COLUMNS FROM {$dropoffTable} LIKE 'dropoff_days'")->fetchColumn() === false) {
            $pdo->exec("ALTER TABLE {$dropoffTable} ADD COLUMN dropoff_days TINYINT UNSIGNED NOT NULL DEFAULT 127 AFTER dropoff_notes,
                ADD COLUMN dropoff_opens TIME NULL AFTER dropoff_days,
                ADD COLUMN dropoff_closes TIME NULL AFTER dropoff_opens");
        }
    }
    // Upgrade: clothing measurements on listings, and the member's own for "Fits me" (measure_lib.php).
    if ($pdo->query("SHOW COLUMNS FROM listings LIKE 'meas_chest'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE listings ADD COLUMN meas_chest SMALLINT UNSIGNED NULL AFTER size,
            ADD COLUMN meas_waist SMALLINT UNSIGNED NULL AFTER meas_chest,
            ADD COLUMN meas_inside_leg SMALLINT UNSIGNED NULL AFTER meas_waist,
            ADD COLUMN meas_length SMALLINT UNSIGNED NULL AFTER meas_inside_leg');
    }
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'measurements'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE users ADD COLUMN measurements VARCHAR(200) NOT NULL DEFAULT '' AFTER size_gear");
    }
    // Upgrade: quiet hours for push alerts (quiet_lib.php).
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'quiet_from'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN quiet_from TIME NULL AFTER admin_digest,
            ADD COLUMN quiet_until TIME NULL AFTER quiet_from,
            ADD COLUMN quiet_held SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER quiet_until');
    }
    // Upgrade: whether a member's saved searches can suggest swaps to others (swap_match_lib.php).
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'swap_match_searches'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN swap_match_searches TINYINT(1) NOT NULL DEFAULT 0 AFTER quiet_held');
    }

    // Upgrade: drop-off points closed for a while (dropoff_lib.php).
    foreach (['meetups', 'organisations'] as $dropoffTable) {
        if ($pdo->query("SHOW COLUMNS FROM {$dropoffTable} LIKE 'dropoff_closed_from'")->fetchColumn() === false) {
            $pdo->exec("ALTER TABLE {$dropoffTable} ADD COLUMN dropoff_closed_from DATE NULL AFTER dropoff_closes,
                ADD COLUMN dropoff_closed_until DATE NULL AFTER dropoff_closed_from");
        }
    }
    // Upgrade: roughly the measurements wanted, on wanted posts (measure_lib.php).
    if ($pdo->query("SHOW COLUMNS FROM wanted_posts LIKE 'meas_chest'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE wanted_posts ADD COLUMN meas_chest SMALLINT UNSIGNED NULL AFTER size,
            ADD COLUMN meas_waist SMALLINT UNSIGNED NULL AFTER meas_chest,
            ADD COLUMN meas_inside_leg SMALLINT UNSIGNED NULL AFTER meas_waist,
            ADD COLUMN meas_length SMALLINT UNSIGNED NULL AFTER meas_inside_leg');
    }
    // Upgrade: swap match alerts (swap_match_lib.php).
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'swap_match_seen'")->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE users ADD COLUMN swap_match_seen VARCHAR(600) NOT NULL DEFAULT '' AFTER swap_match_searches,
            ADD COLUMN swap_match_alerted_at DATETIME NULL AFTER swap_match_seen,
            ADD COLUMN swap_match_alerts TINYINT(1) NOT NULL DEFAULT 1 AFTER swap_match_alerted_at");
    }

    // Upgrade: accounts made before launch (prelaunch_lib.php).
    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'prelaunch'")->fetchColumn() === false) {
        $pdo->exec('ALTER TABLE users ADD COLUMN prelaunch TINYINT(1) NOT NULL DEFAULT 0 AFTER is_system');
    }

    // Upgrade: a full-text index for search. If the database can't make one, search keeps
    // working the old way (see listing_search_clause()).
    $fulltext = $pdo->query("SHOW INDEX FROM listings WHERE Key_name = 'listings_search'")->fetchColumn() !== false;
    if (!$fulltext) {
        try {
            $pdo->exec('ALTER TABLE listings ADD FULLTEXT KEY listings_search (title, description, size, swap_for, details)');
            $fulltext = true;
        } catch (PDOException $ex) {
            error_log('Euphoria Exchange: full-text search index could not be added, so search uses LIKE: ' . $ex->getMessage());
        }
    }
    $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
        ->execute(['search_fulltext', $fulltext ? '1' : '0']);

    $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
        ->execute(['schema_version', (string) SCHEMA_VERSION]);
}

/* ---------- Site settings changed from the admin panel ---------- */

function setting(string $name, ?array $prime = null): ?string
{
    static $cache = null;
    if ($prime !== null) { // filled in by install_schema(), which has just read them all
        $cache = function_exists('demo_with_site_settings') ? demo_with_site_settings($prime) : $prime;
        return null;
    }
    if ($name === '') { // reset the cache after a change
        $cache = null;
        return null;
    }
    if ($cache === null) {
        $cache = db()->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
        $cache = function_exists('demo_with_site_settings') ? demo_with_site_settings($cache) : $cache; // the demo borrows the GIPHY key
    }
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
