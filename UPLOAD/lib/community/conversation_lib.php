<?php
declare(strict_types=1);

/*
 * Conversations (a listing plus the two members talking about it), and the archive.
 *
 * Members can archive a conversation to hide it from their inbox; it's still there under
 * "Archived". A new message from either side brings it back to the inbox. Admins can also
 * have conversations about sold or removed items archived automatically after a number
 * of days (Admin → Settings). Archiving only changes that member's own view: nothing is
 * deleted, and the other member isn't told.
 */

/** Messages shown at a time in a conversation (older ones load with "Show earlier messages"). */
const MESSAGES_PER_PAGE = 50;

/** Days after which conversations about sold or removed items are archived (0 = never). */
function auto_archive_days(): int
{
    return max(0, min(3650, (int) (setting('auto_archive_days') ?? 0)));
}

/**
 * Whether a conversation is archived for this member.
 * $thread needs: created_at (the last message), status (the listing's), and
 * state_archived / state_at from conversation_states (null when there's no row).
 * A member's own choice only counts for messages up to when they made it.
 */
function conversation_is_archived(array $thread, int $autoDays, ?int $now = null): bool
{
    $stateAt = $thread['state_at'] ?? null;
    if ($stateAt !== null && (string) $stateAt >= (string) $thread['created_at']) {
        return (bool) $thread['state_archived'];
    }
    return $autoDays > 0
        && in_array($thread['status'], ['done', 'removed'], true)
        && strtotime($thread['created_at'] . ' UTC') < ($now ?? time()) - $autoDays * 86400;
}

/** A member's conversations, newest first: the inbox, or the archive when $archived. */
function message_threads_for_user(int $me, bool $archived = false): array
{
    return message_threads_split($me)[$archived ? 1 : 0];
}

/**
 * A member's conversations split into [inbox, archive], from one query. Kept for the rest
 * of the page, so asking for both (the list and the Archived count) doesn't run it twice.
 */
function message_threads_split(int $me): array
{
    static $cache = [];
    if (isset($cache[$me])) {
        return $cache[$me];
    }
    // Messages sent and received are found separately (UNION ALL), so each half reads its
    // own index (messages_sent / messages_received) instead of scanning for "sender OR recipient".
    $stmt = db()->prepare(
        "SELECT t.listing_id, t.other_id, t.unread, m.id AS last_id, m.body, m.created_at, m.sender_id,
                l.title, l.status, l.reserved, l.user_id, u.display_name,
                cs.archived AS state_archived, cs.updated_at AS state_at
         FROM (
             SELECT listing_id, other_id, MAX(id) AS last_id, SUM(unread) AS unread
             FROM (
                 SELECT listing_id, recipient_id AS other_id, id, 0 AS unread
                 FROM messages WHERE sender_id = :me1
                 UNION ALL
                 SELECT listing_id, sender_id, id, CASE WHEN read_at IS NULL THEN 1 ELSE 0 END
                 FROM messages WHERE recipient_id = :me2
             ) mine
             GROUP BY listing_id, other_id
         ) t
         JOIN messages m ON m.id = t.last_id
         JOIN listings l ON l.id = t.listing_id
         JOIN users u ON u.id = t.other_id
         LEFT JOIN conversation_states cs ON cs.user_id = :me5 AND cs.listing_id = t.listing_id AND cs.other_id = t.other_id
         ORDER BY t.last_id DESC"
    );
    $stmt->execute([':me1' => $me, ':me2' => $me, ':me5' => $me]);
    $days = auto_archive_days();
    $split = [[], []];
    foreach ($stmt->fetchAll() as $thread) {
        $split[conversation_is_archived($thread, $days) ? 1 : 0][] = $thread;
    }
    return $cache[$me] = $split;
}

/** How many conversations are in the member's archive. */
function archived_thread_count(int $me): int
{
    return count(message_threads_for_user($me, true));
}

/** Whether one conversation is archived for this member. */
function thread_is_archived(int $me, int $listingId, int $otherId, string $lastMessageAt, string $listingStatus): bool
{
    $stmt = db()->prepare('SELECT archived, updated_at FROM conversation_states WHERE user_id = ? AND listing_id = ? AND other_id = ?');
    $stmt->execute([$me, $listingId, $otherId]);
    $state = $stmt->fetch() ?: null;
    return conversation_is_archived([
        'created_at' => $lastMessageAt, 'status' => $listingStatus,
        'state_archived' => $state['archived'] ?? null, 'state_at' => $state['updated_at'] ?? null,
    ], auto_archive_days());
}

/** Archives a conversation (marking it read), or moves it back to the inbox. */
function set_conversation_archived(int $me, int $listingId, int $otherId, bool $archived): void
{
    db()->prepare(
        'INSERT INTO conversation_states (user_id, listing_id, other_id, archived, updated_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE archived = VALUES(archived), updated_at = VALUES(updated_at)'
    )->execute([$me, $listingId, $otherId, $archived ? 1 : 0]);
    if ($archived) {
        db()->prepare('UPDATE messages SET read_at = UTC_TIMESTAMP()
                       WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND read_at IS NULL')
            ->execute([$listingId, $otherId, $me]);
    }
}

/* ---------- Quick replies ---------- */

/** Ready-made replies: key => text. Sellers and buyers get different ones. */
function quick_replies(bool $isSeller, bool $firstMessage = false): array
{
    if ($isSeller) {
        return [
            'available' => 'Yes, it\'s still available. When and where suits you?',
            'reserved' => 'I\'ve reserved it for you. When can you meet?',
            'event' => 'Could we swap at the next site event?',
            'gone' => 'Sorry, it\'s gone now.',
            'thanks' => 'Thanks! See you then.',
        ];
    }
    $replies = [
        'still' => 'Hi! Is this still available?',
        'event' => 'Could we meet at the next site event?',
    ];
    if (!$firstMessage) {
        $replies += [
            'thanks' => 'Thanks! See you then.',
            'cant' => 'Sorry, I can\'t make it any more.',
        ];
    }
    return $replies;
}

/** The text for a quick reply key, or '' if it isn't one. */
function quick_reply_text(string $key, bool $isSeller): string
{
    return quick_replies($isSeller)[$key] ?? '';
}

/** The quick reply buttons for a message form. Already escaped. */
function render_quick_replies(bool $isSeller, bool $firstMessage = false): string
{
    $html = '<div class="quick-replies" role="group" aria-label="Quick replies">'
        . '<span class="hint">Quick replies:</span>';
    foreach (quick_replies($isSeller, $firstMessage) as $key => $text) {
        $html .= '<button type="submit" class="quick-reply" name="quick" value="' . e($key) . '" formnovalidate'
            . ' data-text="' . e($text) . '">' . e($text) . '</button>';
    }
    return $html . '</div>';
}
