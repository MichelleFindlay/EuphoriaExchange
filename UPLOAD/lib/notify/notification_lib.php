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
    'reservation_ended',
    'reservation_made',
    'offer_reminder',
    'badge_given',
    'organisation_invite',
    'organisation_update',
    'book_loan',
    'book_due',
    'book_waitlist',
    'dropoff',
    'help_request',
    'time_hours',
    'swap_match',
];

/**
 * An icon for each kind of notification: [colour group, SVG path drawn on a 24×24 grid].
 * The groups: message, listing, meetup, good (good news) and alert (warnings and reports).
 */
const NOTIFICATION_ICONS = [
    'new_message'          => ['message', 'M4 5h16v11H9l-5 4z'],
    'account_approved'     => ['good', 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM8 12l3 3 5-6'],
    'listing_submitted'    => ['listing', 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 7v5l3 2'],
    'listing_approved'     => ['good', 'M3 12V4h8l10 10-8 8zM7.5 8h.01'],
    'search_digest'        => ['listing', 'M3 6h18v12H3zM3 6l9 7 9-7'],
    'listing_availability' => ['listing', 'M20 12a8 8 0 1 1-2.3-5.7M20 4v4h-4'],
    'wanted'               => ['listing', 'M3 10v4l12 5V5zM15 9a3 3 0 0 1 0 6M6 15l1.5 5h3L9 16'],
    'meetup_checkin'       => ['meetup', 'M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10z'],
    'report_update'        => ['alert', 'M5 21V4h11l-1 4h5l-2 6H5'],
    'account_warning'      => ['alert', 'M12 3 2 20h20zM12 9v5M12 17h.01'],
    'account_status'       => ['alert', 'M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z'],
    'saved_search'         => ['listing', 'M11 18a7 7 0 1 0 0-14 7 7 0 0 0 0 14zM21 21l-5-5'],
    'price_drop'           => ['listing', 'M3 7l6 6 4-4 8 8M21 11v6h-6'],
    'listing_sold'         => ['good', 'M5 8h14l-1 12H6zM9 8V6a3 3 0 0 1 6 0v2'],
    'break_over'           => ['good', 'M12 16a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4'],
    'meetup_reminder'      => ['meetup', 'M4 6h16v14H4zM4 10h16M8 3v4M16 3v4'],
    'reservation_ended'    => ['listing', 'M6 3h12v18l-6-4-6 4zM9 9l6 6M15 9l-6 6'],
    'reservation_made'     => ['good', 'M6 3h12v18l-6-4-6 4z'],
    'offer_reminder'       => ['listing', 'M12 7v5l3 2M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z'],
    'badge_given'          => ['good', 'M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1-4.4-4.3 6.1-.9z'],
    'organisation_invite'  => ['good', 'M4 21V8l8-5 8 5v13zM9 21v-6h6v6M16 10h-2M10 10H8'],
    'organisation_update'  => ['listing', 'M4 21V8l8-5 8 5v13zM9 21v-6h6v6'],
    'book_loan'            => ['listing', 'M4 5a2 2 0 0 1 2-2h12v16H6a2 2 0 0 0-2 2zM4 21V5M8 7h6'],
    'book_due'             => ['meetup', 'M4 5a2 2 0 0 1 2-2h12v16H6a2 2 0 0 0-2 2zM4 21V5M11 7v4l2 1'],
    'book_waitlist'        => ['good', 'M4 5a2 2 0 0 1 2-2h12v16H6a2 2 0 0 0-2 2zM4 21V5M8 9l2 2 4-4'],
    'dropoff'              => ['meetup', 'M3 8l9-5 9 5v8l-9 5-9-5zM3 8l9 5 9-5M12 13v8'],
    'help_request'         => ['listing', 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM9.5 9a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6V14M12 17h.01'],
    'time_hours'           => ['good', 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 7v5l3 2'],
    'swap_match'           => ['good', 'M7 7h13l-4-4M17 17H4l4 4'],
];
/** For anything not in the list above: a bell. */
const NOTIFICATION_ICON_DEFAULT = ['listing', 'M6 16v-5a6 6 0 0 1 12 0v5l2 2H4zM10 21h4'];

/** [colour group, SVG path] for a kind of notification. */
function notification_icon_parts(string $type): array
{
    return NOTIFICATION_ICONS[$type] ?? NOTIFICATION_ICON_DEFAULT;
}

/** A notification's icon (decorative: the title says what it's about). */
function notification_icon(string $type): string
{
    [$tone, $path] = notification_icon_parts($type);
    return '<span class="notify-icon notify-icon-' . $tone . '" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" focusable="false"><path d="'
        . $path . '"/></svg></span>';
}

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
    // For an organisation's account (such as "your listing was approved"): to everyone running it instead.
    if (function_exists('organisation_for_account') && ($org = organisation_account_people($userId)) !== null) {
        foreach ($org['people'] as $personId) {
            create_notification($personId, $type, mb_substr($org['name'] . ': ' . $title, 0, 120), $body, $url);
        }
        return;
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
