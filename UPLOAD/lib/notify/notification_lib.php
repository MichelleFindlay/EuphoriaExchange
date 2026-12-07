<?php
declare(strict_types=1);

const MEMBER_NOTIFICATION_TYPES = [
    'new_message',
    'account_approved',
    'listing_submitted',
    'listing_approved',
    'search_digest',
    'listing_availability',
    'wanted',
    'meetup_checkin',
    'report_update',
    'account_warning',
    'account_status',
    'saved_search',
    'price_drop',
    'listing_sold',
    'break_over',
    'meetup_reminder',
];

/** How many notifications the header dropdown shows (the page shows the rest). */
const NOTIFICATION_DROPDOWN_LIMIT = 8;

function notification_target_is_safe(string $url): bool
{
    $urlParts = parse_url($url);
    return $url !== '' && strlen($url) <= 500 && $url[0] !== '/' && !str_contains($url, '\\')
        && !preg_match('/[\x00-\x20]/', $url) && is_array($urlParts)
        && !isset($urlParts['scheme']) && !isset($urlParts['host']) && !isset($urlParts['user']);
}

function create_notification(int $userId, string $type, string $title, string $body, string $url): void
{
    if ($userId < 1 || !in_array($type, MEMBER_NOTIFICATION_TYPES, true)
        || !notification_target_is_safe($url)) {
        throw new InvalidArgumentException('Invalid notification details.');
    }
    db()->prepare(
        'INSERT INTO notifications (user_id, type, title, body, target_url, created_at)
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())'
    )->execute([$userId, $type, mb_substr($title, 0, 120), mb_substr($body, 0, 500), $url]);
    db()->prepare(
        'DELETE FROM notifications WHERE user_id = ? AND created_at < UTC_TIMESTAMP() - INTERVAL 90 DAY'
    )->execute([$userId]);
}

function unread_notification_count(int $userId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL');
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}
