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
    if ($listing['status'] === 'draft') { // a half-finished listing: only its writer, not even moderators
        return $viewer !== null && (int) $viewer['id'] === (int) $listing['owner_id'] && empty($listing['owner_banned']);
    }

    $private = in_array($listing['status'], ['pending', 'rejected', 'stale', 'removed'], true)
        || !empty($listing['owner_banned'])
        || !empty($listing['owner_paused']); // the lister has paused all their listings
    return !$private
        || can_moderate($viewer)
        || ($viewer !== null && (int) $viewer['id'] === (int) $listing['owner_id'] && empty($listing['owner_banned']));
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
    // The away message goes with the break.
    db()->prepare("UPDATE users SET listings_paused_at = NULL, away_message = '' WHERE id = ?")->execute([$userId]);
    // Time away doesn't count against them: live listings start a fresh 30 days before the
    // "still available?" reminder.
    db()->prepare("UPDATE listings SET availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL
                   WHERE user_id = ? AND status = 'active'")->execute([$userId]);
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

function member_is_blocking(int $blocker, int $blocked): bool
{
    $stmt = db()->prepare('SELECT 1 FROM member_blocks WHERE blocker_id = ? AND blocked_id = ?');
    $stmt->execute([$blocker, $blocked]);
    return (bool) $stmt->fetchColumn();
}
