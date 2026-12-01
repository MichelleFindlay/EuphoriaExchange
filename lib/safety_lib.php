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

    $private = in_array($listing['status'], ['pending', 'rejected', 'stale', 'removed'], true)
        || !empty($listing['owner_banned']);
    return !$private
        || can_moderate($viewer)
        || ($viewer !== null && (int) $viewer['id'] === (int) $listing['owner_id'] && empty($listing['owner_banned']));
}

function member_is_blocking(int $blocker, int $blocked): bool
{
    $stmt = db()->prepare('SELECT 1 FROM member_blocks WHERE blocker_id = ? AND blocked_id = ?');
    $stmt->execute([$blocker, $blocked]);
    return (bool) $stmt->fetchColumn();
}
