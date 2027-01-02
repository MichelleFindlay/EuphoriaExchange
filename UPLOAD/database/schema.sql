-- Euphoria Exchange database schema (MySQL 5.7+ / MariaDB 10.3+).
-- The site creates these tables automatically on first visit,
-- or you can import this file yourself with phpMyAdmin.

CREATE TABLE IF NOT EXISTS users (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(30)  NOT NULL,
    email         VARCHAR(254) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    display_name  VARCHAR(50)  NOT NULL,
    pronouns      VARCHAR(30)  NOT NULL DEFAULT '',
    area          VARCHAR(100) NOT NULL DEFAULT '',
    profile_text  VARCHAR(500) NOT NULL DEFAULT '',
    profile_photo VARCHAR(64) NULL,
    profile_area_visible TINYINT(1) NOT NULL DEFAULT 0,
    show_last_seen TINYINT(1) NOT NULL DEFAULT 1,
    last_seen_at  DATETIME NULL,
    size_clothing VARCHAR(255) NOT NULL DEFAULT '',
    size_shoes    VARCHAR(255) NOT NULL DEFAULT '',
    size_gear     VARCHAR(255) NOT NULL DEFAULT '',
    measurements  VARCHAR(200) NOT NULL DEFAULT '',    -- private: a well-fitting garment's measurements, JSON in mm, for Fits me (measure_lib.php)
    cat_skin      VARCHAR(20)  NOT NULL DEFAULT '',
    cat_name      VARCHAR(20)  NOT NULL DEFAULT '',
    cat_where     VARCHAR(10)  NOT NULL DEFAULT '',
    is_admin      TINYINT(1)   NOT NULL DEFAULT 0,
    is_moderator  TINYINT(1)   NOT NULL DEFAULT 0,
    is_banned     TINYINT(1)   NOT NULL DEFAULT 0,
    approval      ENUM('approved','pending','rejected') NOT NULL DEFAULT 'approved',
    approval_note VARCHAR(500) NOT NULL DEFAULT '',
    join_note     VARCHAR(1000) NOT NULL DEFAULT '',
    email_verified_at DATETIME NULL,
    discreet_mode TINYINT(1)   NOT NULL DEFAULT 0,
    email_notify_new_message TINYINT(1) NOT NULL DEFAULT 1,
    email_notify_account_approved TINYINT(1) NOT NULL DEFAULT 1,
    email_notify_listing_submitted TINYINT(1) NOT NULL DEFAULT 1,
    email_notify_listing_approved TINYINT(1) NOT NULL DEFAULT 1,
    email_notify_search_digest TINYINT(1) NOT NULL DEFAULT 1,
    search_digest_sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    email_notify_listing_availability TINYINT(1) NOT NULL DEFAULT 1,
    email_notify_wanted TINYINT(1) NOT NULL DEFAULT 1,
    totp_secret   VARCHAR(64)  NULL,
    totp_last_step BIGINT      NULL,
    webauthn_handle VARCHAR(64) NULL,
    session_version INT UNSIGNED NOT NULL DEFAULT 0,
    listings_paused_at DATETIME NULL,
    browse_seen_at DATETIME NULL,
    away_until    DATE NULL,
    away_autoreply TINYINT(1) NOT NULL DEFAULT 0,      -- taking a break: answer new messages with the away message
    help_alerts   TINYINT(1) NOT NULL DEFAULT 1,       -- told when someone asks for help with a skill they offer (wanted_lib.php)
    admin_digest  TINYINT(1) NOT NULL DEFAULT 1,       -- admins: the weekly summary email (admin_digest_lib.php)
    quiet_from    TIME NULL,                           -- quiet hours: no push alerts or Discord DMs from this time (site time)
    quiet_until   TIME NULL,                           -- ... until this time, the next day if it's earlier (quiet_lib.php)
    quiet_held    SMALLINT UNSIGNED NOT NULL DEFAULT 0, -- alerts held back in the current quiet hours, summed up after
    swap_match_searches TINYINT(1) NOT NULL DEFAULT 0, -- private saved searches may suggest swaps to others (swap_match_lib.php), off unless chosen
    swap_match_seen VARCHAR(600) NOT NULL DEFAULT '', -- members already told about as swap matches (comma-separated ids)
    swap_match_alerted_at DATETIME NULL,               -- when they were last checked for new swap matches (at most weekly)
    swap_match_alerts TINYINT(1) NOT NULL DEFAULT 1,   -- tell them about new swap matches
    quick_replies_folded TINYINT(1) NOT NULL DEFAULT 0,
    read_receipts TINYINT(1) NOT NULL DEFAULT 0,
    hidden_badges VARCHAR(255) NOT NULL DEFAULT '',
    manual_badges VARCHAR(255) NOT NULL DEFAULT '',
    messages_paused_until DATETIME NULL,
    review_until  DATETIME NULL,
    discord_dm    TINYINT(1) NOT NULL DEFAULT 1,
    discord_dm_channel VARCHAR(25) NULL,
    discord_muted VARCHAR(255) NOT NULL DEFAULT '',
    away_message  VARCHAR(200) NOT NULL DEFAULT '',
    muted_words   VARCHAR(2000) NOT NULL DEFAULT '',
    muted_categories VARCHAR(2000) NOT NULL DEFAULT '',
    push_muted    VARCHAR(255) NOT NULL DEFAULT '',
    signup_ip_hash CHAR(64)    NULL,
    last_ip_hash  CHAR(64)     NULL,
    checklist     VARCHAR(100) NOT NULL DEFAULT '',
    discord_id    VARCHAR(25)  NULL,
    discord_username VARCHAR(40) NOT NULL DEFAULT '',
    discord_role_ok TINYINT(1) NOT NULL DEFAULT 0,
    discord_checked_at DATETIME NULL,
    approved_by_discord TINYINT(1) NOT NULL DEFAULT 0,
    is_system     TINYINT(1)   NOT NULL DEFAULT 0,        -- the site's own account (lib/members/site_account_lib.php)
    prelaunch     TINYINT(1)   NOT NULL DEFAULT 0,        -- 1: pre-registered, waiting for launch, 2: told it's open  (prelaunch_lib.php)
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY users_username (username),
    UNIQUE KEY users_email (email),
    UNIQUE KEY users_discord (discord_id),
    KEY users_discord_check (discord_checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS member_follows (
    follower_id INT UNSIGNED NOT NULL,
    followed_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (follower_id, followed_id),
    KEY member_follows_followed (followed_id, created_at),
    CONSTRAINT member_follows_follower_fk FOREIGN KEY (follower_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT member_follows_followed_fk FOREIGN KEY (followed_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_subscriptions (
    subscription_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    endpoint TEXT NOT NULL,
    p256dh VARCHAR(100) NOT NULL,
    auth_secret VARCHAR(100) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY push_subscriptions_user (user_id),
    CONSTRAINT push_subscriptions_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    type VARCHAR(30) NOT NULL,
    title VARCHAR(120) NOT NULL,
    body VARCHAR(500) NOT NULL,
    target_url VARCHAR(500) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at DATETIME NULL,
    KEY notifications_user_recent (user_id, created_at),
    KEY notifications_user_unread (user_id, read_at),
    CONSTRAINT notifications_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_audit_log (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    admin_id INT UNSIGNED NULL,
    action VARCHAR(40) NOT NULL,
    target_type VARCHAR(30) NOT NULL,
    target_id INT UNSIGNED NULL,
    target_label VARCHAR(200) NOT NULL DEFAULT '',
    note VARCHAR(500) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY admin_audit_recent (created_at, id),
    CONSTRAINT admin_audit_admin_fk FOREIGN KEY (admin_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Charities sellers can donate part of a sale to (managed by admins).
CREATE TABLE IF NOT EXISTS charities (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(120) NOT NULL,
    number      VARCHAR(40)  NOT NULL DEFAULT '',
    website     VARCHAR(255) NOT NULL DEFAULT '',
    description TEXT         NOT NULL,
    active      TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS listings (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id        INT UNSIGNED NOT NULL,
    category       VARCHAR(50)  NOT NULL,
    subcategory    VARCHAR(50)  NOT NULL,
    title          VARCHAR(120) NOT NULL,
    description    TEXT         NOT NULL,
    kind           ENUM('sell','swap','free','time','lend') NOT NULL,  -- lend: books to borrow (book_lib.php)
    price_pence    INT UNSIGNED NULL,
    was_price_pence INT UNSIGNED NULL,               -- the price before a recent drop ("was £12, now £8")
    price_dropped_at DATETIME   NULL,
    swap_for       VARCHAR(300) NOT NULL DEFAULT '',
    item_condition VARCHAR(20)  NULL,
    washed         TINYINT(1)   NOT NULL DEFAULT 0,
    size           VARCHAR(60)  NOT NULL DEFAULT '',
    meas_chest     SMALLINT UNSIGNED NULL,             -- clothing measurements in mm, laid flat: armpit to armpit
    meas_waist     SMALLINT UNSIGNED NULL,             -- waist, laid flat
    meas_inside_leg SMALLINT UNSIGNED NULL,            -- inside leg
    meas_length    SMALLINT UNSIGNED NULL,             -- length (shoulder to hem, or outside leg)
    details        TEXT         NULL,
    area           VARCHAR(100) NOT NULL,
    show_area      TINYINT(1)   NOT NULL DEFAULT 0,
    area_precision ENUM('town','exact') NOT NULL DEFAULT 'town',
    area_shown     VARCHAR(100) NOT NULL DEFAULT '',
    photo          VARCHAR(64)  NULL,
    charity_id     INT UNSIGNED NULL,
    charity_percent TINYINT UNSIGNED NULL,
    charity_name  VARCHAR(120) NOT NULL DEFAULT '',
    status         ENUM('active','done','pending','rejected','stale','removed','draft') NOT NULL DEFAULT 'active',
    reserved       TINYINT(1)   NOT NULL DEFAULT 0,
    reserved_for   INT UNSIGNED NULL,                 -- who it's held for (told if it lapses)
    reserved_until DATETIME     NULL,                 -- when the reservation ends by itself (UTC)
    chat_posted    TINYINT(1)   NOT NULL DEFAULT 0,
    review_note    VARCHAR(500) NOT NULL DEFAULT '',
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    availability_confirmed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    availability_reminder_at DATETIME NULL,
    view_count     INT UNSIGNED NOT NULL DEFAULT 0,
    sold_to        INT UNSIGNED NULL,
    removed_at     DATETIME     NULL,
    removed_from   VARCHAR(20)  NULL,
    lendable       TINYINT(1)   NOT NULL DEFAULT 0,   -- a book that can be borrowed (kind 'lend', or 'sell' as well)
    loan_max_days  SMALLINT UNSIGNED NULL,            -- the longest loan its owner offers
    paused_at      DATETIME     NULL,                 -- put away for now by its owner: off the shelf and browse
    KEY listings_browse (status, category, subcategory, created_at),
    KEY listings_recent (status, created_at),
    KEY listings_photo (photo),
    FULLTEXT KEY listings_search (title, description, size, swap_for, details),
    KEY listings_area_shown (area_shown),
    KEY listings_user (user_id),
    KEY listings_availability_confirmed (status, availability_confirmed_at),
    KEY listings_availability_reminder (status, availability_reminder_at),
    CONSTRAINT listings_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT listings_charity_fk FOREIGN KEY (charity_id) REFERENCES charities (id) ON DELETE SET NULL,
    CONSTRAINT listings_sold_to_fk FOREIGN KEY (sold_to) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bundles: a seller groups several of their own listings ("all 5 for £20", "take the lot").
CREATE TABLE IF NOT EXISTS bundles (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    title       VARCHAR(120) NOT NULL,
    description VARCHAR(1000) NOT NULL DEFAULT '',
    price_pence INT UNSIGNED NULL,
    status      ENUM('active','pending','rejected','done','removed') NOT NULL DEFAULT 'active',
    review_note VARCHAR(500) NOT NULL DEFAULT '',
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY bundles_user (user_id, status),
    CONSTRAINT bundles_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bundle_listings (
    bundle_id  INT UNSIGNED NOT NULL,
    listing_id INT UNSIGNED NOT NULL,
    position   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (bundle_id, listing_id),
    KEY bundle_listings_listing (listing_id),
    CONSTRAINT bundle_listings_bundle_fk FOREIGN KEY (bundle_id) REFERENCES bundles (id) ON DELETE CASCADE,
    CONSTRAINT bundle_listings_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seller-confirmed donations. Snapshots keep impact totals if a listing, member,
-- or charity is later removed.
CREATE TABLE IF NOT EXISTS charity_donations (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    listing_id     INT UNSIGNED NULL,
    seller_id      INT UNSIGNED NULL,
    charity_name   VARCHAR(120) NOT NULL,
    amount_pence   INT UNSIGNED NOT NULL,
    donated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY charity_donations_listing (listing_id),
    KEY charity_donations_name (charity_name),
    CONSTRAINT charity_donations_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE SET NULL,
    CONSTRAINT charity_donations_seller_fk FOREIGN KEY (seller_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messages (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    listing_id   INT UNSIGNED NOT NULL,
    sender_id    INT UNSIGNED NOT NULL,
    recipient_id INT UNSIGNED NOT NULL,
    body         TEXT         NOT NULL,
    risk_flags   VARCHAR(120) NOT NULL DEFAULT '',
    listing_refs VARCHAR(255) NOT NULL DEFAULT '',
    bundle_id    INT UNSIGNED NULL,
    meetup_id    INT UNSIGNED NULL,                   -- an event or place shared as a card
    offer_id     INT UNSIGNED NULL,                   -- an offer shown as a card (listing_offers)
    proposal_id  INT UNSIGNED NULL,                   -- a meet-up suggestion shown as a card (meetup_proposals)
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at      DATETIME     NULL,
    seen_at      DATETIME     NULL,
    deleted_at   DATETIME     NULL,
    reply_to_id  INT UNSIGNED NULL,
    hidden_at    DATETIME     NULL,
    hidden_by    INT UNSIGNED NULL,
    sent_by      INT UNSIGNED NULL,                   -- who wrote it, when sent from an organisation's shared inbox
    KEY messages_recipient (recipient_id, read_at),
    KEY messages_thread (listing_id, sender_id, recipient_id),
    KEY messages_sent (sender_id, listing_id, recipient_id),
    KEY messages_received (recipient_id, listing_id, sender_id, read_at),
    CONSTRAINT messages_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT messages_sender_fk FOREIGN KEY (sender_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT messages_recipient_fk FOREIGN KEY (recipient_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT messages_bundle_fk FOREIGN KEY (bundle_id) REFERENCES bundles (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS member_blocks (
    blocker_id INT UNSIGNED NOT NULL,
    blocked_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (blocker_id, blocked_id),
    KEY member_blocks_blocked (blocked_id),
    CONSTRAINT member_blocks_blocker_fk FOREIGN KEY (blocker_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT member_blocks_blocked_fk FOREIGN KEY (blocked_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS member_reports (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    reporter_id INT UNSIGNED NULL,
    target_user_id INT UNSIGNED NULL,
    listing_id INT UNSIGNED NULL,
    message_id INT UNSIGNED NULL,
    bundle_id INT UNSIGNED NULL,
    reason VARCHAR(100) NOT NULL,
    details VARCHAR(1000) NOT NULL DEFAULT '',
    status ENUM('open','reviewed','dismissed') NOT NULL DEFAULT 'open',
    admin_note VARCHAR(500) NOT NULL DEFAULT '',
    reviewed_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at DATETIME NULL,
    claimed_by INT UNSIGNED NULL,
    claimed_at DATETIME NULL,
    team_note VARCHAR(1000) NOT NULL DEFAULT '',
    KEY member_reports_status (status, created_at),
    CONSTRAINT member_reports_reporter_fk FOREIGN KEY (reporter_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT member_reports_target_fk FOREIGN KEY (target_user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT member_reports_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE SET NULL,
    CONSTRAINT member_reports_message_fk FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE SET NULL,
    CONSTRAINT member_reports_bundle_fk FOREIGN KEY (bundle_id) REFERENCES bundles (id) ON DELETE SET NULL,
    CONSTRAINT member_reports_reviewer_fk FOREIGN KEY (reviewed_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS saved_listings (
    user_id INT UNSIGNED NOT NULL,
    listing_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_notified_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_price_pence INT UNSIGNED NULL,
    last_seen_status VARCHAR(20) NOT NULL DEFAULT 'active',
    last_seen_reserved TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, listing_id),
    KEY saved_listings_listing (listing_id),
    CONSTRAINT saved_listings_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT saved_listings_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS saved_searches (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    name VARCHAR(120) NOT NULL,
    criteria TEXT NOT NULL,
    alert_now TINYINT(1) NOT NULL DEFAULT 0,
    alert_checked_at DATETIME NULL,
    last_sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY saved_searches_user (user_id, created_at),
    KEY saved_searches_alert (alert_now, alert_checked_at),
    CONSTRAINT saved_searches_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meetup_proposals (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    listing_id INT UNSIGNED NOT NULL,
    proposer_id INT UNSIGNED NOT NULL,
    recipient_id INT UNSIGNED NOT NULL,
    meetup_id INT UNSIGNED NULL,
    meetup_name VARCHAR(120) NOT NULL DEFAULT '',
    starts_at DATETIME NOT NULL,
    location VARCHAR(200) NOT NULL,
    note VARCHAR(500) NOT NULL DEFAULT '',
    status ENUM('pending','accepted','declined','cancelled','completed') NOT NULL DEFAULT 'pending',
    proposer_completed_at DATETIME NULL,
    recipient_completed_at DATETIME NULL,
    proposer_checkin VARCHAR(10) NULL,
    recipient_checkin VARCHAR(10) NULL,
    checkin_sent_at DATETIME NULL,
    reminder_sent_at DATETIME NULL,
    eve_reminder_sent_at DATETIME NULL,               -- "Meet-up tomorrow" the evening before
    -- A drop-off instead of meeting (dropoff_lib.php): the lister (proposer) leaves it at a place
    -- (meetup_id) or an organisation (dropoff_org_id) by starts_at, and the other member collects it.
    -- proposer_completed_at is "I've left it", recipient_completed_at is "collected".
    handover ENUM('meet','dropoff') NOT NULL DEFAULT 'meet',
    dropoff_org_id INT UNSIGNED NULL,
    dropoff_code VARCHAR(8) NULL,                     -- quoted by the collector
    collected_by INT UNSIGNED NULL,                   -- who marked it collected (the collector, or someone at the organisation)
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY meetup_proposals_thread (listing_id, proposer_id, recipient_id, status),
    KEY meetup_proposals_meetup (meetup_id),
    KEY meetup_proposals_dropoff_org (dropoff_org_id, status),
    KEY meetup_proposals_checkin (checkin_sent_at, starts_at),
    CONSTRAINT meetup_proposals_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT meetup_proposals_proposer_fk FOREIGN KEY (proposer_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT meetup_proposals_recipient_fk FOREIGN KEY (recipient_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
    ip           VARCHAR(45) NOT NULL,
    attempted_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY login_attempts_ip (ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
    name  VARCHAR(50) NOT NULL PRIMARY KEY,
    value TEXT        NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Swap events and regular meeting places, managed by admins.
-- One-off times (starts_at/ends_at) are stored in UTC. Repeating events store
-- local wall-clock times and dates (start_time, repeat_from, ...) in the site timezone.
CREATE TABLE IF NOT EXISTS meetups (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind        ENUM('event','place') NOT NULL,
    name        VARCHAR(120) NOT NULL,
    location    VARCHAR(200) NOT NULL DEFAULT '',
    description TEXT         NOT NULL,
    starts_at   DATETIME     NULL,
    ends_at     DATETIME     NULL,
    repeat_rule ENUM('none','weekly','fortnightly','monthly') NOT NULL DEFAULT 'none',
    repeat_weekday TINYINT UNSIGNED NULL,
    repeat_week TINYINT UNSIGNED NULL,
    start_time  TIME         NULL,
    end_time    TIME         NULL,
    repeat_from DATE         NULL,
    repeat_until DATE        NULL,
    schedule_note VARCHAR(200) NOT NULL DEFAULT '',
    dropoff     TINYINT(1)   NOT NULL DEFAULT 0,      -- a place where items can be left for someone to collect
    dropoff_notes VARCHAR(500) NOT NULL DEFAULT '',   -- how to leave and collect things there
    dropoff_days TINYINT UNSIGNED NOT NULL DEFAULT 127, -- days open for drop-offs, a bit each: Monday 1 ... Sunday 64
    dropoff_opens TIME NULL,
    dropoff_closes TIME NULL,                         -- "leave it by" a day means by this time
    dropoff_closed_from  DATE NULL,                   -- closed for a while, such as over the holidays (both days included)
    dropoff_closed_until DATE NULL,
    active      TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY meetups_current (active, kind, ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- RSVPs are for one event occurrence, including a date in a repeating series.
CREATE TABLE IF NOT EXISTS meetup_rsvps (
    meetup_id  INT UNSIGNED NOT NULL,
    event_date DATE NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (meetup_id, event_date, user_id),
    KEY meetup_rsvps_user (user_id, event_date),
    CONSTRAINT meetup_rsvps_meetup_fk FOREIGN KEY (meetup_id) REFERENCES meetups (id) ON DELETE CASCADE,
    CONSTRAINT meetup_rsvps_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which events and places a lister can bring each item to.
CREATE TABLE IF NOT EXISTS listing_meetups (
    listing_id INT UNSIGNED NOT NULL,
    meetup_id  INT UNSIGNED NOT NULL,
    PRIMARY KEY (listing_id, meetup_id),
    KEY listing_meetups_meetup (meetup_id),
    CONSTRAINT listing_meetups_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT listing_meetups_meetup_fk FOREIGN KEY (meetup_id) REFERENCES meetups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- All photos for a listing, in display order. listings.photo holds the cover (first) photo.
CREATE TABLE IF NOT EXISTS listing_photos (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    listing_id INT UNSIGNED NOT NULL,
    file       VARCHAR(64)  NOT NULL,
    alt_text   VARCHAR(250) NOT NULL DEFAULT '',
    source_hash CHAR(64)    NULL,                     -- SHA-256 of the uploaded file, to spot the same photo twice
    position   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    KEY listing_photos_listing (listing_id, position),
    KEY listing_photos_file (file),
    CONSTRAINT listing_photos_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-time links sent by email (e.g. "confirm your email"). Only a hash of the token is stored.
CREATE TABLE IF NOT EXISTS email_tokens (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    purpose    VARCHAR(20)  NOT NULL,
    token_hash CHAR(64)     NOT NULL,
    expires_at DATETIME     NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY email_tokens_hash (token_hash),
    KEY email_tokens_user (user_id, purpose),
    CONSTRAINT email_tokens_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Single-use recovery codes for two-factor sign-in (only hashes are stored).
CREATE TABLE IF NOT EXISTS recovery_codes (
    id        INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id   INT UNSIGNED NOT NULL,
    code_hash CHAR(64)     NOT NULL,
    used_at   DATETIME     NULL,
    KEY recovery_codes_user (user_id, code_hash),
    CONSTRAINT recovery_codes_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Passkeys (WebAuthn credentials). credential_id is base64url text.
CREATE TABLE IF NOT EXISTS passkeys (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id       INT UNSIGNED NOT NULL,
    credential_id VARCHAR(1400) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    public_key    TEXT         NOT NULL,
    algorithm     SMALLINT     NOT NULL,
    sign_count    INT UNSIGNED NOT NULL DEFAULT 0,
    name          VARCHAR(60)  NOT NULL DEFAULT 'Passkey',
    transports    VARCHAR(100) NOT NULL DEFAULT '',
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at  DATETIME     NULL,
    KEY passkeys_user (user_id),
    KEY passkeys_credential (credential_id(255)),
    CONSTRAINT passkeys_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Outbox for background sending by cron.php: emails and push alerts waiting to go out.
CREATE TABLE IF NOT EXISTS outbox (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind       ENUM('email','push','chat','discord','launch') NOT NULL,
    payload    MEDIUMTEXT   NOT NULL,
    status     ENUM('queued','sent','failed') NOT NULL DEFAULT 'queued',
    attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    run_after  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_error VARCHAR(500) NOT NULL DEFAULT '',
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at    DATETIME     NULL,
    KEY outbox_due (status, run_after),
    KEY outbox_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Wanted posts: members asking for something ("binder, size L", "a lift on the 12th").
CREATE TABLE IF NOT EXISTS wanted_posts (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    category    VARCHAR(50)  NOT NULL,
    subcategory VARCHAR(50)  NOT NULL DEFAULT '',
    title       VARCHAR(120) NOT NULL,
    description TEXT         NOT NULL,
    size        VARCHAR(60)  NOT NULL DEFAULT '',
    meas_chest      SMALLINT UNSIGNED NULL,          -- roughly the garment measurements wanted, in mm (measure_lib.php)
    meas_waist      SMALLINT UNSIGNED NULL,
    meas_inside_leg SMALLINT UNSIGNED NULL,
    meas_length     SMALLINT UNSIGNED NULL,
    area        VARCHAR(100) NOT NULL DEFAULT '',
    needed_by   DATE         NULL,
    status      ENUM('open','found','closed','removed') NOT NULL DEFAULT 'open',
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY wanted_browse (status, category, created_at),
    KEY wanted_user (user_id),
    CONSTRAINT wanted_posts_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A listing offered in reply to a wanted post (the poster then messages about the listing as usual).
CREATE TABLE IF NOT EXISTS wanted_offers (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    wanted_id  INT UNSIGNED NOT NULL,
    listing_id INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY wanted_offers_pair (wanted_id, listing_id),
    CONSTRAINT wanted_offers_wanted_fk FOREIGN KEY (wanted_id) REFERENCES wanted_posts (id) ON DELETE CASCADE,
    CONSTRAINT wanted_offers_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT wanted_offers_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- New listings that matched a wanted post (so each match is only alerted once).
CREATE TABLE IF NOT EXISTS wanted_matches (
    wanted_id  INT UNSIGNED NOT NULL,
    listing_id INT UNSIGNED NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (wanted_id, listing_id),
    CONSTRAINT wanted_matches_wanted_fk FOREIGN KEY (wanted_id) REFERENCES wanted_posts (id) ON DELETE CASCADE,
    CONSTRAINT wanted_matches_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "This swap went well": positive-only, no text, one per person per meet-up.
CREATE TABLE IF NOT EXISTS swap_feedback (
    proposal_id  INT UNSIGNED NOT NULL,
    from_user_id INT UNSIGNED NOT NULL,
    to_user_id   INT UNSIGNED NOT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (proposal_id, from_user_id),
    KEY swap_feedback_to (to_user_id),
    CONSTRAINT swap_feedback_proposal_fk FOREIGN KEY (proposal_id) REFERENCES meetup_proposals (id) ON DELETE CASCADE,
    CONSTRAINT swap_feedback_from_fk FOREIGN KEY (from_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT swap_feedback_to_fk FOREIGN KEY (to_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Price offers on items for sale. Each counter-offer is a new row answering the previous one.
CREATE TABLE IF NOT EXISTS listing_offers (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    listing_id   INT UNSIGNED NOT NULL,
    buyer_id     INT UNSIGNED NOT NULL,
    seller_id    INT UNSIGNED NOT NULL,
    made_by      ENUM('buyer','seller') NOT NULL,
    amount_pence INT UNSIGNED NOT NULL,
    status       ENUM('pending','accepted','declined','countered','withdrawn','expired') NOT NULL DEFAULT 'pending',
    parent_id    INT UNSIGNED NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    responded_at DATETIME     NULL,
    reminded_at  DATETIME     NULL,                   -- "runs out soon" reminder sent
    KEY listing_offers_thread (listing_id, buyer_id, status),
    KEY listing_offers_pending (status, created_at),
    CONSTRAINT listing_offers_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT listing_offers_buyer_fk FOREIGN KEY (buyer_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT listing_offers_seller_fk FOREIGN KEY (seller_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Site-wide notices from admins, shown at the top of every page until dismissed or ended.
CREATE TABLE IF NOT EXISTS announcements (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    body       VARCHAR(500) NOT NULL,
    link_url   VARCHAR(300) NOT NULL DEFAULT '',
    audience   ENUM('everyone','members') NOT NULL DEFAULT 'everyone',
    ends_at    DATETIME     NULL,
    active     TINYINT(1)   NOT NULL DEFAULT 1,
    pushed_at  DATETIME     NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY announcements_current (active, ends_at),
    CONSTRAINT announcements_created_by_fk FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A member's own view of a conversation: archived (hidden from their inbox) or kept in the inbox.
-- Only applies to messages up to updated_at; a newer message brings an archived conversation back.
CREATE TABLE IF NOT EXISTS conversation_states (
    user_id    INT UNSIGNED NOT NULL,
    listing_id INT UNSIGNED NOT NULL,
    other_id   INT UNSIGNED NOT NULL,
    archived   TINYINT(1)   NOT NULL DEFAULT 1,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    pinned_at  DATETIME     NULL,
    muted      TINYINT(1)   NOT NULL DEFAULT 0,
    snoozed_until DATETIME  NULL,                     -- "Snooze": hidden until then, then back as unread
    snoozed_at    DATETIME  NULL,                     -- when it was snoozed (a newer message brings it back early)
    note          VARCHAR(500) NOT NULL DEFAULT '',   -- a private note, only for this member
    PRIMARY KEY (user_id, listing_id, other_id),
    CONSTRAINT conversation_states_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT conversation_states_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT conversation_states_other_fk FOREIGN KEY (other_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "Kit is typing…": when a member last typed in a conversation (kept for seconds, tidied daily).
CREATE TABLE IF NOT EXISTS typing_states (
    user_id    INT UNSIGNED NOT NULL,
    listing_id INT UNSIGNED NOT NULL,
    other_id   INT UNSIGNED NOT NULL,
    typed_at   DATETIME     NOT NULL,
    PRIMARY KEY (user_id, listing_id, other_id),
    CONSTRAINT typing_states_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT typing_states_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT typing_states_other_fk FOREIGN KEY (other_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reactions on messages (a small fixed set: thumbs, heart, check), one per person per message.
CREATE TABLE IF NOT EXISTS message_reactions (
    message_id INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    reaction   VARCHAR(40)  NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (message_id, user_id),
    CONSTRAINT message_reactions_message_fk FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE,
    CONSTRAINT message_reactions_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A member's own quick replies (shown with the ready-made ones under the message box).
CREATE TABLE IF NOT EXISTS member_quick_replies (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    body       VARCHAR(300) NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY member_quick_replies_user (user_id),
    CONSTRAINT member_quick_replies_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Messages a member has starred to find again (an address, an agreed time). Private to them.
CREATE TABLE IF NOT EXISTS message_stars (
    user_id    INT UNSIGNED NOT NULL,
    message_id INT UNSIGNED NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, message_id),
    KEY message_stars_message (message_id),
    CONSTRAINT message_stars_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT message_stars_message_fk FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Invite codes for invite-only sign-up (Settings): each works a number of times, until a date.
CREATE TABLE IF NOT EXISTS invite_codes (
    code       VARCHAR(20)  NOT NULL PRIMARY KEY,
    created_by INT UNSIGNED NULL,
    uses_left  INT UNSIGNED NOT NULL DEFAULT 1,
    expires_at DATETIME     NULL,
    note       VARCHAR(100) NOT NULL DEFAULT '',
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT invite_codes_creator_fk FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Private team notes on a member (a dated history only admins and moderators can see).
CREATE TABLE IF NOT EXISTS member_notes (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    author_id  INT UNSIGNED NULL,
    note       VARCHAR(1000) NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY member_notes_user (user_id, created_at),
    CONSTRAINT member_notes_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT member_notes_author_fk FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Listing photos a moderator hid: kept for the record (the file too) but no longer shown.
CREATE TABLE IF NOT EXISTS hidden_photos (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    listing_id INT UNSIGNED NOT NULL,
    file       VARCHAR(64)  NOT NULL,
    alt_text   VARCHAR(250) NOT NULL DEFAULT '',
    hidden_by  INT UNSIGNED NULL,
    hidden_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY hidden_photos_listing (listing_id),
    CONSTRAINT hidden_photos_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Formal warnings from admins (a step before suspension), shown to the member and to admins.
CREATE TABLE IF NOT EXISTS member_warnings (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    admin_id   INT UNSIGNED NULL,
    reason     VARCHAR(1000) NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY member_warnings_user (user_id, created_at),
    CONSTRAINT member_warnings_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT member_warnings_admin_fk FOREIGN KEY (admin_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Signed-in devices (Account -> Signed-in devices). Each sign-in gets a random token kept in its
-- session; only a hash of it is stored. The label is a rough description such as "Firefox on
-- Android", never the full browser string or an IP address. Deleting a row signs that device out.
CREATE TABLE IF NOT EXISTS user_sessions (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id      INT UNSIGNED NOT NULL,
    token_hash   CHAR(64)     NOT NULL,
    label        VARCHAR(100) NOT NULL DEFAULT '',
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY user_sessions_token (token_hash),
    KEY user_sessions_user (user_id, last_seen_at),
    CONSTRAINT user_sessions_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Photos sent in private messages ("here's the label"). Only the two members in the
-- conversation can see them (and moderators, once the message is reported).
CREATE TABLE IF NOT EXISTS message_photos (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    message_id INT UNSIGNED NOT NULL,
    file       VARCHAR(64)  NOT NULL,
    alt_text   VARCHAR(250) NOT NULL DEFAULT '',
    position   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    KEY message_photos_message (message_id, position),
    KEY message_photos_file (file),
    CONSTRAINT message_photos_message_fk FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Organisations: a shared profile for a group, charity, collective or small business, run by
-- several members. A member asks for one; it stays hidden until the team approves it
-- (Admin → Review). A new name for an approved profile waits in pending_name until approved.
CREATE TABLE IF NOT EXISTS organisations (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(120) NOT NULL,
    kind         VARCHAR(20)  NOT NULL DEFAULT 'group',
    description  TEXT         NOT NULL,
    website      VARCHAR(255) NOT NULL DEFAULT '',
    area         VARCHAR(100) NOT NULL DEFAULT '',
    status       ENUM('pending','approved','rejected','hidden') NOT NULL DEFAULT 'pending',
    request_note VARCHAR(1000) NOT NULL DEFAULT '',   -- for the team: how the asker is connected to it
    review_note  VARCHAR(500) NOT NULL DEFAULT '',    -- the team's reason, shown to its owners
    pending_name VARCHAR(120) NOT NULL DEFAULT '',    -- a new name waiting for approval
    photo        VARCHAR(64)  NULL,                   -- its logo or picture (an upload, served by photo.php)
    cover        VARCHAR(64)  NULL,                   -- the wide banner across the top of its profile (also an upload)
    account_id   INT UNSIGNED NULL,                   -- its own account (users.is_system = 2): owns its listings, has its inbox
    dropoff      TINYINT(1)   NOT NULL DEFAULT 0,     -- members can leave items here for someone to collect (dropoff_lib.php)
    dropoff_address VARCHAR(200) NOT NULL DEFAULT '', -- where to leave them
    dropoff_notes VARCHAR(500) NOT NULL DEFAULT '',   -- opening times, who to ask
    dropoff_days TINYINT UNSIGNED NOT NULL DEFAULT 127, -- days open for drop-offs, a bit each: Monday 1 ... Sunday 64
    dropoff_opens TIME NULL,
    dropoff_closes TIME NULL,                         -- "leave it by" a day means by this time
    dropoff_closed_from  DATE NULL,                   -- closed for a while, such as over the holidays (both days included)
    dropoff_closed_until DATE NULL,
    requested_by INT UNSIGNED NULL,
    reviewed_by  INT UNSIGNED NULL,
    reviewed_at  DATETIME     NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY organisations_status (status, name),
    CONSTRAINT organisations_requested_by_fk FOREIGN KEY (requested_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT organisations_reviewed_by_fk FOREIGN KEY (reviewed_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT organisations_account_fk FOREIGN KEY (account_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who runs each organisation's profile. Owners can invite and remove people and change roles;
-- managers can edit the profile. Someone invited isn't part of it until they accept (accepted_at).
CREATE TABLE IF NOT EXISTS organisation_members (
    organisation_id INT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    role            ENUM('owner','manager') NOT NULL DEFAULT 'manager',
    shown           TINYINT(1)   NOT NULL DEFAULT 1,   -- listed on the profile (and theirs) as part of it
    invited_by      INT UNSIGNED NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    accepted_at     DATETIME     NULL,
    PRIMARY KEY (organisation_id, user_id),
    KEY organisation_members_user (user_id),
    CONSTRAINT organisation_members_org_fk FOREIGN KEY (organisation_id) REFERENCES organisations (id) ON DELETE CASCADE,
    CONSTRAINT organisation_members_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT organisation_members_invited_by_fk FOREIGN KEY (invited_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Borrowing books (book_lib.php, bookshelf.php, loans.php): a member asks to borrow a book, its owner
-- (or anyone running the organisation that owns it) says yes or no, and marks it returned.
CREATE TABLE IF NOT EXISTS book_loans (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    listing_id    INT UNSIGNED NOT NULL,
    owner_id      INT UNSIGNED NOT NULL,               -- the book's owner when asked (a member or an organisation's account)
    borrower_id   INT UNSIGNED NOT NULL,
    status        ENUM('requested','declined','cancelled','on_loan','returned') NOT NULL DEFAULT 'requested',
    days          SMALLINT UNSIGNED NOT NULL,          -- how long they asked for
    note          VARCHAR(500) NOT NULL DEFAULT '',    -- the borrower's note with the request
    owner_note    VARCHAR(500) NOT NULL DEFAULT '',    -- the owner's reason, when saying no
    decided_by    INT UNSIGNED NULL,                   -- who said yes or no (for an organisation: which of its people)
    due_on        DATE         NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at    DATETIME     NULL,
    returned_at   DATETIME     NULL,
    reminded_at   DATETIME     NULL,                   -- "due back soon" sent
    overdue_at    DATETIME     NULL,                   -- "overdue" sent
    PRIMARY KEY (id),
    KEY book_loans_listing (listing_id, status),
    KEY book_loans_borrower (borrower_id, status),
    KEY book_loans_owner (owner_id, status),
    KEY book_loans_due (status, due_on),
    CONSTRAINT book_loans_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT book_loans_owner_fk FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT book_loans_borrower_fk FOREIGN KEY (borrower_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT book_loans_decided_by_fk FOREIGN KEY (decided_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Members waiting for a book that's out on loan: told when it's back on the shelf.
CREATE TABLE IF NOT EXISTS book_waitlist (
    listing_id INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (listing_id, user_id),
    KEY book_waitlist_user (user_id),
    CONSTRAINT book_waitlist_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT book_waitlist_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What happened to an organisation's profile, and who did it: shown to its owners (and site admins)
-- on organisation-log.php. Kept with the organisation and deleted with it.
CREATE TABLE IF NOT EXISTS organisation_log (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    organisation_id INT UNSIGNED NOT NULL,
    actor_id        INT UNSIGNED NULL,                 -- who did it (NULL: automatic, or their account is gone)
    by_team         TINYINT(1)   NOT NULL DEFAULT 0,   -- done by the site team, so shown as the team
    action          VARCHAR(40)  NOT NULL,
    detail          VARCHAR(500) NOT NULL DEFAULT '',
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY organisation_log_org (organisation_id, id),
    CONSTRAINT organisation_log_org_fk FOREIGN KEY (organisation_id) REFERENCES organisations (id) ON DELETE CASCADE,
    CONSTRAINT organisation_log_actor_fk FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seller insights (insights_lib.php): views of each listing per day, counted the same way as
-- listings.view_count (once per visitor session, never the lister or robots). Kept for 90 days.
CREATE TABLE IF NOT EXISTS listing_view_days (
    listing_id INT UNSIGNED NOT NULL,
    day        DATE         NOT NULL,
    views      INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (listing_id, day),
    KEY listing_view_days_day (day),
    CONSTRAINT listing_view_days_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Time-swap hours (timeswap_lib.php): a private note of time shared through a skills listing, seen
-- only by the two people in it. giver_id shared their time, receiver_id was helped. Either can remove it.
CREATE TABLE IF NOT EXISTS time_swap_hours (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    listing_id  INT UNSIGNED NOT NULL,
    giver_id    INT UNSIGNED NOT NULL,
    receiver_id INT UNSIGNED NOT NULL,
    minutes     SMALLINT UNSIGNED NOT NULL,
    session_on  DATE         NOT NULL,
    logged_by   INT UNSIGNED NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY time_swap_hours_giver (giver_id, session_on),
    KEY time_swap_hours_receiver (receiver_id, session_on),
    KEY time_swap_hours_thread (listing_id, giver_id, receiver_id),
    CONSTRAINT time_swap_hours_listing_fk FOREIGN KEY (listing_id) REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT time_swap_hours_giver_fk FOREIGN KEY (giver_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT time_swap_hours_receiver_fk FOREIGN KEY (receiver_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT time_swap_hours_logged_by_fk FOREIGN KEY (logged_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Listings posted to the Discord channel (chat_lib.php), so each post can be marked reserved or gone, or deleted,
-- along with its listing. listing_id has no foreign key on purpose: when a listing's row goes with its
-- lister's account, this row is how the post is found and deleted. card is what was posted (JSON).
CREATE TABLE IF NOT EXISTS chat_posts (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    listing_id  INT UNSIGNED NOT NULL,
    webhook_id  VARCHAR(30)  NOT NULL,
    message_id  VARCHAR(30)  NOT NULL,
    state       VARCHAR(10)  NOT NULL DEFAULT 'live',     -- live, reserved, gone or away
    card        TEXT         NOT NULL,
    attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    run_after   DATETIME     NULL,                        -- when to try again after a failure
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY chat_posts_message (message_id),
    KEY chat_posts_webhook (webhook_id, run_after),
    KEY chat_posts_listing (listing_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The launch list (prelaunch_lib.php): people to tell, once, when the site opens. address is an email
-- address or a Discord user ID (name is the Discord username). They aren't members. confirmed_at is set
-- when an email link is opened or the first Discord message arrives; notified_at when the launch message is queued.
CREATE TABLE IF NOT EXISTS launch_signups (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    channel         ENUM('email','discord') NOT NULL,
    address         VARCHAR(254) NOT NULL,
    name            VARCHAR(40)  NOT NULL DEFAULT '',
    dm_channel      VARCHAR(25)  NULL,
    confirm_sent_at DATETIME     NULL,
    confirmed_at    DATETIME     NULL,
    notified_at     DATETIME     NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY launch_signups_address (channel, address),
    KEY launch_signups_to_tell (notified_at, confirmed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
