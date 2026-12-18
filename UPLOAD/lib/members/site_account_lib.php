<?php
declare(strict_types=1);

/*
 * The site's own account: messages from the team (such as "your listing was approved") come
 * from it, named the same as the site, rather than from whichever admin or moderator acted.
 * It can't sign in (no usable password, an address that can't receive email, a username nobody
 * can register), isn't listed with members, and replies to it are answered by the team from
 * the Review tab (Replies to the site).
 */

/** The username it's made with: "~" isn't allowed in usernames people register (see helpers.php). */
const SITE_ACCOUNT_USERNAME = '~site';

/** The site account's id, made the first time it's needed; its name always matches the site's. */
function site_account_id(): int
{
    static $id = null;
    if ($id !== null) {
        return $id;
    }
    $name = mb_substr(site_name(), 0, 50);
    $row = db()->query('SELECT id, display_name FROM users WHERE is_system = 1 ORDER BY id LIMIT 1')->fetch();
    if ($row) {
        if ($row['display_name'] !== $name) {
            db()->prepare('UPDATE users SET display_name = ? WHERE id = ?')->execute([$name, (int) $row['id']]);
        }
        return $id = (int) $row['id'];
    }
    db()->prepare(
        "INSERT INTO users (username, email, password_hash, display_name, approval, email_verified_at, is_system,
            show_last_seen, email_notify_new_message, email_notify_account_approved, email_notify_listing_submitted,
            email_notify_listing_approved, email_notify_search_digest, email_notify_listing_availability, email_notify_wanted, discord_dm)
         VALUES (?, ?, '!', ?, 'approved', UTC_TIMESTAMP(), 1, 0, 0, 0, 0, 0, 0, 0, 0, 0)"
    )->execute([SITE_ACCOUNT_USERNAME, 'site-account@site.invalid', $name]);
    return $id = (int) db()->lastInsertId();
}

/** True for the site's own account (a users row, or its id). */
function is_site_account(array|int|null $user): bool
{
    if (is_array($user)) {
        return (int) ($user['is_system'] ?? 0) === 1; // 2 is an organisation's account (organisation_lib.php)
    }
    return $user !== null && $user > 0 && $user === site_account_id();
}

/**
 * Conversations where a member has written to the site account and the team hasn't answered or
 * marked them handled: [listing_id, member_id, username, display_name, title, last_body, last_at, waiting].
 */
function site_account_replies(int $limit = 30): array
{
    $site = site_account_id();
    $stmt = db()->prepare(
        "SELECT m.listing_id, m.sender_id AS member_id, u.username, u.display_name, l.title,
                COUNT(*) AS waiting, MAX(m.created_at) AS last_at,
                (SELECT x.body FROM messages x WHERE x.listing_id = m.listing_id AND x.sender_id = m.sender_id AND x.recipient_id = ?
                    AND x.deleted_at IS NULL ORDER BY x.id DESC LIMIT 1) AS last_body
         FROM messages m JOIN users u ON u.id = m.sender_id JOIN listings l ON l.id = m.listing_id
         WHERE m.recipient_id = ? AND m.read_at IS NULL AND m.deleted_at IS NULL
         GROUP BY m.listing_id, m.sender_id, u.username, u.display_name, l.title
         ORDER BY last_at LIMIT " . max(1, $limit)
    );
    $stmt->execute([$site, $site]);
    return $stmt->fetchAll();
}

/** How many conversations are waiting for the team in Replies to the site. */
function site_account_reply_count(): int
{
    $stmt = db()->prepare('SELECT COUNT(DISTINCT listing_id, sender_id) FROM messages WHERE recipient_id = ? AND read_at IS NULL AND deleted_at IS NULL');
    $stmt->execute([site_account_id()]);
    return (int) $stmt->fetchColumn();
}

/** The latest messages between the site account and a member about a listing, oldest first. */
function site_account_thread(int $listingId, int $memberId, int $limit = 8): array
{
    $site = site_account_id();
    $stmt = db()->prepare(
        'SELECT * FROM (SELECT id, sender_id, body, created_at FROM messages
            WHERE listing_id = ? AND deleted_at IS NULL AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
            ORDER BY id DESC LIMIT ' . max(1, $limit) . ') t ORDER BY id'
    );
    $stmt->execute([$listingId, $site, $memberId, $memberId, $site]);
    return $stmt->fetchAll();
}

/** Marks a member's messages to the site account about a listing as read (answered or handled). */
function site_account_mark_handled(int $listingId, int $memberId): void
{
    db()->prepare('UPDATE messages SET read_at = UTC_TIMESTAMP() WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND read_at IS NULL')
        ->execute([$listingId, $memberId, site_account_id()]);
}
