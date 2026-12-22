<?php
declare(strict_types=1);

/*
 * Time-swap hours: an optional, private note of time shared through skills listings (time-swaps),
 * such as "1½ hours of makeup lessons". Either person in the conversation can note a session; both
 * see it there, and each sees their own balance ("gave 6h · received 4h") on Time-swap hours
 * (time-swaps.php). Nobody else sees anyone's hours: there's no money, no ranking and nothing on
 * profiles, in keeping with "good swaps". Either of the two can remove a note that isn't right.
 * The community impact page counts the total hours shared across the site, never whose.
 */

/** The longest single session that can be noted, and the shortest. */
const TIME_HOURS_MAX_MINUTES = 600;
const TIME_HOURS_MIN_MINUTES = 15;
/** How far back a session can be dated. */
const TIME_HOURS_BACKDATE_DAYS = 365;

function time_hours_enabled(): bool
{
    return feature_on('time_hours');
}

/**
 * Minutes from the hours box: "1.5", "1,5", "2", "0.25" (in hours) or "1:30" (hours and minutes).
 * Rounded to 5 minutes. Null if it isn't a time between TIME_HOURS_MIN_MINUTES and TIME_HOURS_MAX_MINUTES.
 */
function time_minutes_from_input(string $raw): ?int
{
    $raw = trim(str_replace(',', '.', $raw));
    if (preg_match('/^(\d{1,2}):([0-5]\d)$/', $raw, $m)) {
        $minutes = (int) $m[1] * 60 + (int) $m[2];
    } elseif (preg_match('/^\d{0,2}(\.\d{1,2})?$/', $raw) && $raw !== '' && $raw !== '.') {
        $minutes = (int) round((float) $raw * 60);
    } else {
        return null;
    }
    $minutes = (int) (round($minutes / 5) * 5);
    return $minutes >= TIME_HOURS_MIN_MINUTES && $minutes <= TIME_HOURS_MAX_MINUTES ? $minutes : null;
}

/** "1h 30m", "45m", "6h", "0h". */
function time_hours_label(int $minutes): string
{
    $hours = intdiv(max(0, $minutes), 60);
    $rest = max(0, $minutes) % 60;
    if ($hours && $rest) {
        return "{$hours}h {$rest}m";
    }
    return $rest ? "{$rest}m" : "{$hours}h";
}

/** A member's balance: ['gave' => minutes, 'received' => minutes, 'sessions' => n]. */
function time_balance(int $userId): array
{
    try {
        $stmt = db()->prepare('SELECT COALESCE(SUM(CASE WHEN giver_id = ? THEN minutes END), 0) AS gave,
                                      COALESCE(SUM(CASE WHEN receiver_id = ? THEN minutes END), 0) AS received, COUNT(*) AS sessions
                               FROM time_swap_hours WHERE giver_id = ? OR receiver_id = ?');
        $stmt->execute([$userId, $userId, $userId, $userId]);
        $row = $stmt->fetch() ?: [];
    } catch (PDOException) {
        $row = []; // part-way through an upgrade
    }
    return ['gave' => (int) ($row['gave'] ?? 0), 'received' => (int) ($row['received'] ?? 0), 'sessions' => (int) ($row['sessions'] ?? 0)];
}

/** "gave 6h · received 4h". */
function time_balance_text(array $balance): string
{
    return 'gave ' . time_hours_label((int) $balance['gave']) . ' · received ' . time_hours_label((int) $balance['received']);
}

/** The sessions noted in one conversation (a time-swap listing, between two members), newest first. */
function thread_time_hours(int $listingId, int $a, int $b): array
{
    try {
        $stmt = db()->prepare('SELECT t.*, g.display_name AS giver_name, r.display_name AS receiver_name
                               FROM time_swap_hours t JOIN users g ON g.id = t.giver_id JOIN users r ON r.id = t.receiver_id
                               WHERE t.listing_id = ? AND ((t.giver_id = ? AND t.receiver_id = ?) OR (t.giver_id = ? AND t.receiver_id = ?))
                               ORDER BY t.session_on DESC, t.id DESC LIMIT 100');
        $stmt->execute([$listingId, $a, $b, $b, $a]);
        return $stmt->fetchAll();
    } catch (PDOException) {
        return [];
    }
}

/** Every session a member was part of, newest first, with the other person and the listing. */
function member_time_hours(int $userId, int $limit = 200): array
{
    $stmt = db()->prepare('SELECT t.*, l.title, g.display_name AS giver_name, r.display_name AS receiver_name
                           FROM time_swap_hours t JOIN listings l ON l.id = t.listing_id
                           JOIN users g ON g.id = t.giver_id JOIN users r ON r.id = t.receiver_id
                           WHERE t.giver_id = ? OR t.receiver_id = ?
                           ORDER BY t.session_on DESC, t.id DESC LIMIT ' . max(1, min(500, $limit)));
    $stmt->execute([$userId, $userId]);
    return $stmt->fetchAll();
}

/** A session's date from the form (YYYY-MM-DD, not in the future, within the last year), or null. */
function time_session_date(string $day, ?int $now = null): ?string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, site_tz());
    if (!$date || $date->format('Y-m-d') !== $day) {
        return null;
    }
    $today = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(site_tz())->setTime(0, 0);
    return $date <= $today && $date >= $today->modify('-' . TIME_HOURS_BACKDATE_DAYS . ' days') ? $day : null;
}

/**
 * Notes a session in a time-swap conversation. $giverId is whichever of the two shared their time.
 * Returns '' when it's saved, or what's wrong. The other person is told, so a wrong note gets noticed.
 */
function log_time_hours(array $listing, array $me, int $withId, int $giverId, string $hours, string $day): string
{
    $meId = (int) $me['id'];
    if (!time_hours_enabled()) {
        return 'Time-swap hours are switched off.';
    }
    if (($listing['kind'] ?? '') !== 'time') {
        return 'Hours can only be noted for skills listings (time-swaps).';
    }
    $ownerId = (int) $listing['user_id'];
    if ($withId === $meId || ($ownerId !== $meId && $ownerId !== $withId) || !in_array($giverId, [$meId, $withId], true)) {
        return 'Hours can only be noted between the two people in this conversation.';
    }
    if (member_blocked_between($meId, $withId)) {
        return 'Hours can\'t be noted in this conversation.';
    }
    $thread = db()->prepare('SELECT 1 FROM messages WHERE listing_id = ? AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?)) LIMIT 1');
    $thread->execute([(int) $listing['id'], $meId, $withId, $withId, $meId]);
    if (!$thread->fetchColumn()) {
        return 'Send a message first.';
    }
    $minutes = time_minutes_from_input($hours);
    if ($minutes === null) {
        return 'Enter how long it took, in hours, such as 1.5 for an hour and a half (between a quarter of an hour and '
            . intdiv(TIME_HOURS_MAX_MINUTES, 60) . ' hours).';
    }
    $date = time_session_date($day);
    if ($date === null) {
        return 'Choose the day it happened: today or an earlier day this year.';
    }
    $receiverId = $giverId === $meId ? $withId : $meId;
    db()->prepare('INSERT INTO time_swap_hours (listing_id, giver_id, receiver_id, minutes, session_on, logged_by) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([(int) $listing['id'], $giverId, $receiverId, $minutes, $date, $meId]);
    $who = $giverId === $meId ? "{$me['display_name']} shared " . time_hours_label($minutes) . ' with you'
        : 'you shared ' . time_hours_label($minutes) . " with {$me['display_name']}";
    try {
        create_notification($withId, 'time_hours', 'Time-swap hours noted',
            "{$me['display_name']} noted that {$who} for “{$listing['title']}”. Only you two see this. If it's not right, you can remove it in the conversation.",
            'messages?listing=' . (int) $listing['id'] . '&with=' . $meId . '#time-hours');
    } catch (Throwable) {
        // the note is still saved
    }
    return '';
}

/** Removes a session note: either of its two people can. Returns false if it wasn't theirs to remove. */
function remove_time_hours(int $entryId, int $userId): bool
{
    $stmt = db()->prepare('DELETE FROM time_swap_hours WHERE id = ? AND (giver_id = ? OR receiver_id = ?)');
    $stmt->execute([$entryId, $userId, $userId]);
    return $stmt->rowCount() > 0;
}
