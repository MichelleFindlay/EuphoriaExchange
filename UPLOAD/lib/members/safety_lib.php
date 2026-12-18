<?php
declare(strict_types=1);

const MEMBER_REPORT_REASONS = ['safety concern', 'harassment', 'spam', 'scam', 'inappropriate content', 'other'];

/** SQL predicate and bindings that hide a member's listings from either side of a block. */
function member_listing_visibility_filter(int $viewerId): array
{
    if ($viewerId < 1) {
        return ['', []];
    }
    return [
        'NOT EXISTS (
            SELECT 1 FROM member_blocks mb
            WHERE (mb.blocker_id = ? AND mb.blocked_id = l.user_id)
               OR (mb.blocker_id = l.user_id AND mb.blocked_id = ?)
        )',
        [$viewerId, $viewerId],
    ];
}

function member_blocked_between(int $first, int $second): bool
{
    if ($first < 1 || $second < 1 || $first === $second) {
        return false;
    }
    $stmt = db()->prepare(
        'SELECT 1 FROM member_blocks
         WHERE (blocker_id = ? AND blocked_id = ?) OR (blocker_id = ? AND blocked_id = ?)
         LIMIT 1'
    );
    $stmt->execute([$first, $second, $second, $first]);
    return (bool) $stmt->fetchColumn();
}

/** Matches the visibility rules used by the listing detail page. */
function listing_visible_to(?array $listing, ?array $viewer, bool $blocked): bool
{
    if ($listing === null || $listing['status'] === 'removed' || $blocked) {
        return false;
    }
    // The lister, or someone running the organisation it's listed for (see organisation_lib.php).
    $isLister = $viewer !== null && ((int) $viewer['id'] === (int) $listing['owner_id']
        || (function_exists('acts_for') && acts_for($viewer, (int) $listing['owner_id'])));
    if ($listing['status'] === 'draft') { // a half-finished listing: only its writer, not even moderators
        return $isLister && empty($listing['owner_banned']);
    }

    $private = in_array($listing['status'], ['pending', 'rejected', 'stale', 'removed'], true)
        || !empty($listing['owner_banned'])
        || !empty($listing['owner_paused']); // the lister has paused all their listings
    return !$private
        || can_moderate($viewer)
        || ($isLister && empty($listing['owner_banned']));
}

/**
 * True when a member has paused all their listings (taking a break). Their listings stay
 * as they are but are hidden from everyone else, and nobody can start a new conversation
 * about them, until the member brings them back.
 */
function listings_paused(?array $user): bool
{
    return !empty($user['listings_paused_at']);
}

/** Pauses or un-pauses all of a member's listings. */
function set_listings_paused(int $userId, bool $paused): void
{
    if ($paused) {
        db()->prepare('UPDATE users SET listings_paused_at = COALESCE(listings_paused_at, UTC_TIMESTAMP()) WHERE id = ?')
            ->execute([$userId]);
        return;
    }
    // The away message and return date go with the break.
    db()->prepare("UPDATE users SET listings_paused_at = NULL, away_message = '', away_until = NULL, away_autoreply = 0 WHERE id = ?")->execute([$userId]);
    // Time away doesn't count against them: live listings start a fresh 30 days before the
    // "still available?" reminder.
    db()->prepare("UPDATE listings SET availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL
                   WHERE user_id = ? AND status = 'active'")->execute([$userId]);
}

/** Furthest ahead a Take a break return date can be set. */
const AWAY_UNTIL_MAX_DAYS = 365;

/**
 * A return date typed into the Take a break form (YYYY-MM-DD, as date boxes send it), or null
 * when it's empty, not a real date, not after $today, or more than a year away.
 */
function parse_away_until(string $value, string $today): ?string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $today);
    if (!$date || !$start || $date->format('Y-m-d') !== trim($value)) {
        return null;
    }
    $days = (int) $start->diff($date)->format('%r%a');
    return $days >= 1 && $days <= AWAY_UNTIL_MAX_DAYS ? $date->format('Y-m-d') : null;
}

/** Today's date where the site is (return dates are whole days there). */
function site_today(): string
{
    return (new DateTimeImmutable('now', site_tz()))->format('Y-m-d');
}

function set_away_until(int $userId, ?string $date): void
{
    db()->prepare('UPDATE users SET away_until = ? WHERE id = ?')->execute([$date, $userId]);
}

/** "Back on Saturday 20 December" for a member on a break with a return date, or ''. */
function away_until_label(?array $user): string
{
    $date = listings_paused($user) ? (string) ($user['away_until'] ?? '') : '';
    $when = $date !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
    return $when ? 'Back on ' . $when->format('l j F') : '';
}

/**
 * Ends breaks whose return date has come (run by cron): the listings come back, as if the
 * member had pressed "Bring my listings back", and they're told. Returns how many ended.
 */
function end_finished_breaks(): int
{
    $stmt = db()->prepare('SELECT id FROM users WHERE listings_paused_at IS NOT NULL AND away_until IS NOT NULL AND away_until <= ? LIMIT 200');
    $stmt->execute([site_today()]);
    $ended = 0;
    foreach (array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) as $userId) {
        set_listings_paused($userId, false);
        $ended++;
        try {
            create_notification($userId, 'break_over', 'Welcome back',
                'Your break has ended, so your listings are visible again and people can message you about them.', 'my-listings');
            send_push_to_user($userId, 'Welcome back', 'Your break has ended, so your listings are visible again.', site_url('my-listings'), 'break-over');
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: could not tell a member their break ended: ' . $ex->getMessage());
        }
    }
    return $ended;
}

/** Longest away message, in characters. */
const AWAY_MESSAGE_MAX = 200;

/**
 * The note a member taking a break shows people they're already talking to ("Back on the
 * 20th"), or '' when they aren't on a break or haven't written one.
 */
function away_message(?array $user): string
{
    return listings_paused($user) ? trim((string) ($user['away_message'] ?? '')) : '';
}

function set_away_message(int $userId, string $message): void
{
    // One line: it's shown in a short notice.
    $message = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $message)), 0, AWAY_MESSAGE_MAX);
    db()->prepare('UPDATE users SET away_message = ? WHERE id = ?')->execute([$message, $userId]);
}

/** How an automatic away reply starts, so it's clear nobody typed it. */
const AWAY_AUTOREPLY_PREFIX = 'Automatic reply: ';

function set_away_autoreply(int $userId, bool $on): void
{
    db()->prepare('UPDATE users SET away_autoreply = ? WHERE id = ?')->execute([$on ? 1 : 0, $userId]);
}

/**
 * Taking a break with "reply automatically" on: someone who messages them gets the away
 * message back as a reply ("Automatic reply: Back on the 20th"), once per conversation per
 * break. $away is the member on a break (with listings_paused_at, away_message and away_autoreply).
 * Returns whether one was sent.
 */
function maybe_send_away_autoreply(array $away, int $listingId, int $toId): bool
{
    if (!listings_paused($away) || empty($away['away_autoreply']) || (int) $away['id'] === $toId) {
        return false;
    }
    $message = away_message($away);
    if ($message === '') {
        $message = 'I\'m taking a break, so I may be slow to reply.';
    }
    $stmt = db()->prepare(
        'SELECT 1 FROM messages WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND body LIKE ? AND created_at >= ? LIMIT 1'
    );
    $stmt->execute([$listingId, (int) $away['id'], $toId, AWAY_AUTOREPLY_PREFIX . '%', (string) $away['listings_paused_at']]);
    if ($stmt->fetchColumn()) {
        return false; // already told them during this break
    }
    $back = function_exists('away_until_label') ? away_until_label($away) : '';
    send_message($listingId, (int) $away['id'], $toId, AWAY_AUTOREPLY_PREFIX . $message . ($back !== '' && !str_contains($message, $back) ? ' (' . $back . ')' : ''));
    return true;
}

function member_is_blocking(int $blocker, int $blocked): bool
{
    $stmt = db()->prepare('SELECT 1 FROM member_blocks WHERE blocker_id = ? AND blocked_id = ?');
    $stmt->execute([$blocker, $blocked]);
    return (bool) $stmt->fetchColumn();
}
