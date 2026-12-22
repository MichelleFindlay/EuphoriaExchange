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

/** A member's snoozed conversations (hidden from the inbox until their time, or a new message). */
function snoozed_threads_for_user(int $me): array
{
    return message_threads_split($me)[2];
}

/**
 * A member's conversations split into [inbox, archive, snoozed], from one query. Kept for the rest
 * of the page, so asking for both (the list and the Archived count) doesn't run it twice.
 */
function message_threads_split(int $me): array
{
    static $cache = [];
    if (isset($cache[$me])) {
        return $cache[$me];
    }
    wake_snoozed_conversations($me);
    // The photo column is the listing's photo for the inbox, only where photo.php would show it to
    // this member (their own listing, or a live/sold one from someone not suspended, paused or blocked).
    // Messages sent and received are found separately (UNION ALL), so each half reads its
    // own index (messages_sent / messages_received) instead of scanning for "sender OR recipient".
    $stmt = db()->prepare(
        "SELECT t.listing_id, t.other_id, t.unread, m.id AS last_id, IF(m.deleted_at IS NULL AND m.hidden_at IS NULL, m.body, '') AS body, IFNULL(m.deleted_at, m.hidden_at) AS deleted_at, m.created_at, m.sender_id,
                l.title, l.status, l.reserved, l.user_id, u.display_name,
                cs.archived AS state_archived, cs.updated_at AS state_at, cs.pinned_at, cs.snoozed_until, cs.snoozed_at, IFNULL(cs.muted, 0) AS muted,
                CASE WHEN l.user_id = :me6 OR (l.status IN ('active', 'done') AND o.is_banned = 0 AND o.listings_paused_at IS NULL
                          AND NOT EXISTS (SELECT 1 FROM member_blocks mb WHERE (mb.blocker_id = :me7 AND mb.blocked_id = l.user_id)
                                                                         OR (mb.blocker_id = l.user_id AND mb.blocked_id = :me8)))
                     THEN l.photo END AS photo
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
         JOIN users o ON o.id = l.user_id
         JOIN users u ON u.id = t.other_id
         LEFT JOIN conversation_states cs ON cs.user_id = :me5 AND cs.listing_id = t.listing_id AND cs.other_id = t.other_id
         ORDER BY t.last_id DESC"
    );
    $stmt->execute([':me1' => $me, ':me2' => $me, ':me5' => $me, ':me6' => $me, ':me7' => $me, ':me8' => $me]);
    $days = auto_archive_days();
    $split = [[], [], []];
    $now = gmdate('Y-m-d H:i:s');
    foreach ($stmt->fetchAll() as $thread) {
        $split[conversation_is_archived($thread, $days) ? 1 : (conversation_is_snoozed($thread, $now) ? 2 : 0)][] = $thread;
    }
    // Newest message first (by when it was sent), pinned conversations above the rest.
    $split[0] = sort_inbox_threads($split[0], 'newest');
    $split[1] = sort_inbox_threads($split[1], 'newest');
    $split[2] = sort_inbox_threads($split[2], 'newest');
    return $cache[$me] = $split;
}

/* ---------- Inbox filters: Buying, Selling, Unread ---------- */

const INBOX_FILTERS = ['' => 'All', 'buying' => 'Buying', 'selling' => 'Selling', 'unread' => 'Unread'];

/** The filter asked for (?filter=, or the message check's POST), or '' for all. */
function inbox_filter(): string
{
    $asked = is_string($_GET['filter'] ?? null) ? $_GET['filter'] : (is_string($_POST['filter'] ?? null) ? $_POST['filter'] : '');
    return isset(INBOX_FILTERS[$asked]) ? $asked : '';
}

/** Just the conversations about others' items (buying), the member's own (selling), or with unread messages. */
function filter_inbox_threads(array $threads, string $filter, int $me): array
{
    return array_values(array_filter($threads, static fn (array $t): bool => match ($filter) {
        'buying' => (int) $t['user_id'] !== $me,
        'selling' => (int) $t['user_id'] === $me,
        'unread' => (int) $t['unread'] > 0,
        default => true,
    }));
}

/* ---------- Snooze ---------- */

/** Snooze choices: key => label. Times are the site's local time (see snooze_until()). */
const SNOOZE_OPTIONS = [
    'later' => 'Later today (in 3 hours)',
    'tomorrow' => 'Tomorrow morning',
    'saturday' => 'Saturday morning',
    'monday' => 'Monday morning',
];

/** When a snooze choice ends, in UTC ('Y-m-d H:i:s'), or null if it isn't one. "Morning" is 9am. */
function snooze_until(string $key, ?DateTimeImmutable $now = null): ?string
{
    $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(site_tz());
    $at = match ($key) {
        'later' => $now->modify('+3 hours'),
        'tomorrow' => $now->modify('tomorrow 09:00'),
        'saturday' => $now->modify('next saturday 09:00'),
        'monday' => $now->modify('next monday 09:00'),
        default => null,
    };
    return $at?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/** Whether a conversation is snoozed: until a time still to come, with nothing new since it was snoozed. */
function conversation_is_snoozed(array $thread, ?string $nowUtc = null): bool
{
    $until = $thread['snoozed_until'] ?? null;
    return $until !== null && (string) $until > ($nowUtc ?? gmdate('Y-m-d H:i:s'))
        && (string) ($thread['snoozed_at'] ?? '') >= (string) $thread['created_at'];
}

/** Snoozes a conversation until $untilUtc (marking what's there read), or wakes it now (null). */
function set_conversation_snoozed(int $me, int $listingId, int $otherId, ?string $untilUtc): void
{
    db()->prepare(
        'INSERT INTO conversation_states (user_id, listing_id, other_id, archived, updated_at, snoozed_until, snoozed_at)
         VALUES (?, ?, ?, 0, UTC_TIMESTAMP(), ?, IF(? IS NULL, NULL, UTC_TIMESTAMP()))
         ON DUPLICATE KEY UPDATE snoozed_until = VALUES(snoozed_until), snoozed_at = VALUES(snoozed_at)'
    )->execute([$me, $listingId, $otherId, $untilUtc, $untilUtc]);
    if ($untilUtc !== null) {
        db()->prepare('UPDATE messages SET read_at = UTC_TIMESTAMP()
                       WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND read_at IS NULL')
            ->execute([$listingId, $otherId, $me]);
    }
}

/** When this conversation is snoozed until (UTC), or null. */
function conversation_snoozed_until(int $me, int $listingId, int $otherId): ?string
{
    $stmt = db()->prepare('SELECT snoozed_until FROM conversation_states WHERE user_id = ? AND listing_id = ? AND other_id = ? AND snoozed_until > UTC_TIMESTAMP()');
    $stmt->execute([$me, $listingId, $otherId]);
    $until = $stmt->fetchColumn();
    return is_string($until) ? $until : null;
}

/**
 * Snoozes whose time has come: the conversation comes back to the inbox as unread (its newest
 * message from the other person), unless something new arrived meanwhile (it's back already).
 * Run when the inbox or the unread count is read, so no cron is needed.
 */
function wake_snoozed_conversations(int $me): void
{
    $stmt = db()->prepare('SELECT listing_id, other_id, snoozed_at FROM conversation_states
                           WHERE user_id = ? AND snoozed_until IS NOT NULL AND snoozed_until <= UTC_TIMESTAMP()');
    $stmt->execute([$me]);
    foreach ($stmt->fetchAll() as $row) {
        $newer = db()->prepare('SELECT 1 FROM messages WHERE listing_id = ? AND created_at > ?
                                  AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?)) LIMIT 1');
        $newer->execute([(int) $row['listing_id'], (string) $row['snoozed_at'], $me, (int) $row['other_id'], (int) $row['other_id'], $me]);
        if (!$newer->fetchColumn()) {
            mark_conversation_unread($me, (int) $row['listing_id'], (int) $row['other_id']);
        }
        db()->prepare('UPDATE conversation_states SET snoozed_until = NULL, snoozed_at = NULL WHERE user_id = ? AND listing_id = ? AND other_id = ?')
            ->execute([$me, (int) $row['listing_id'], (int) $row['other_id']]);
    }
}

/** How a member can sort their conversations (the dropdown beside "Messages"). */
const INBOX_SORTS = ['newest' => 'Newest first', 'oldest' => 'Oldest first', 'unread' => 'Unread first', 'name' => 'By name'];

/**
 * Puts conversations in the chosen order. Pinned ones always come first. Time is when the newest
 * message was sent (a reply moves a conversation up), with the message id breaking ties.
 */
function sort_inbox_threads(array $threads, string $sort): array
{
    $sort = isset(INBOX_SORTS[$sort]) ? $sort : 'newest';
    $time = static fn (array $t): string => (string) $t['created_at'] . sprintf('%012d', (int) $t['last_id']);
    usort($threads, static function (array $a, array $b) use ($sort, $time): int {
        $pinned = (empty($a['pinned_at']) ? 1 : 0) <=> (empty($b['pinned_at']) ? 1 : 0);
        if ($pinned !== 0) {
            return $pinned;
        }
        return match ($sort) {
            'oldest' => $time($a) <=> $time($b),
            'unread' => [((int) $a['unread'] > 0) ? 0 : 1, $time($b)] <=> [((int) $b['unread'] > 0) ? 0 : 1, $time($a)],
            'name' => [mb_strtolower((string) $a['display_name']), $time($b)] <=> [mb_strtolower((string) $b['display_name']), $time($a)],
            default => $time($b) <=> $time($a),
        };
    });
    return $threads;
}

/** The member's chosen inbox order: from the dropdown (then remembered in a cookie), or the cookie, or newest. */
function inbox_sort(): string
{
    $asked = is_string($_GET['sort'] ?? null) ? $_GET['sort'] : (is_string($_POST['sort'] ?? null) ? $_POST['sort'] : '');
    if (isset(INBOX_SORTS[$asked])) {
        if (!headers_sent() && ($_COOKIE['inbox_sort'] ?? '') !== $asked) {
            setcookie('inbox_sort', $asked, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true]);
        }
        return $asked;
    }
    $saved = is_string($_COOKIE['inbox_sort'] ?? null) ? $_COOKIE['inbox_sort'] : '';
    return isset(INBOX_SORTS[$saved]) ? $saved : 'newest';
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
         ON DUPLICATE KEY UPDATE archived = VALUES(archived), updated_at = VALUES(updated_at),
             pinned_at = IF(VALUES(archived) = 1, NULL, pinned_at)' // archiving unpins
    )->execute([$me, $listingId, $otherId, $archived ? 1 : 0]);
    if ($archived) {
        db()->prepare('UPDATE messages SET read_at = UTC_TIMESTAMP()
                       WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND read_at IS NULL')
            ->execute([$listingId, $otherId, $me]);
    }
}

/**
 * Pins a conversation to the top of the member's inbox, or unpins it. Pinning also brings an
 * archived conversation back to the inbox (archived is set explicitly: the column defaults to 1).
 */
function set_conversation_pinned(int $me, int $listingId, int $otherId, bool $pinned): void
{
    if ($pinned) {
        db()->prepare(
            'INSERT INTO conversation_states (user_id, listing_id, other_id, archived, updated_at, pinned_at)
             VALUES (?, ?, ?, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE archived = 0, updated_at = UTC_TIMESTAMP(), pinned_at = UTC_TIMESTAMP()'
        )->execute([$me, $listingId, $otherId]);
        return;
    }
    db()->prepare('UPDATE conversation_states SET pinned_at = NULL WHERE user_id = ? AND listing_id = ? AND other_id = ?')
        ->execute([$me, $listingId, $otherId]);
}

function thread_is_pinned(int $me, int $listingId, int $otherId): bool
{
    $stmt = db()->prepare('SELECT pinned_at FROM conversation_states WHERE user_id = ? AND listing_id = ? AND other_id = ?');
    $stmt->execute([$me, $listingId, $otherId]);
    return is_string($stmt->fetchColumn()); // false when there's no row, null when not pinned
}

/**
 * "Mark as unread": the newest message the other person sent in this conversation counts as
 * unread again (there are no read receipts, so they can't tell). Returns false when they haven't
 * sent anything yet.
 */
function mark_conversation_unread(int $me, int $listingId, int $otherId): bool
{
    $stmt = db()->prepare('SELECT MAX(id) FROM messages WHERE listing_id = ? AND sender_id = ? AND recipient_id = ?');
    $stmt->execute([$listingId, $otherId, $me]);
    $last = (int) $stmt->fetchColumn();
    if (!$last) {
        return false;
    }
    db()->prepare('UPDATE messages SET read_at = NULL WHERE id = ?')->execute([$last]);
    return true;
}

/** "Mark as read": everything the other person sent in this conversation counts as read. */
function mark_conversation_read(int $me, int $listingId, int $otherId): void
{
    db()->prepare('UPDATE messages SET read_at = UTC_TIMESTAMP() WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND read_at IS NULL')
        ->execute([$listingId, $otherId, $me]);
}

/* ---------- Private notes on a conversation ---------- */

/** Longest private note, in characters. */
const CONVERSATION_NOTE_MAX = 500;

/** This member's private note on a conversation ('' for none). Nobody else ever sees it. */
function conversation_note(int $me, int $listingId, int $otherId): string
{
    $stmt = db()->prepare('SELECT note FROM conversation_states WHERE user_id = ? AND listing_id = ? AND other_id = ?');
    $stmt->execute([$me, $listingId, $otherId]);
    return (string) ($stmt->fetchColumn() ?: '');
}

/**
 * Saves (or, with '', clears) this member's note. A new row gets an old updated_at, so it says
 * nothing about whether the conversation is archived (as set_conversation_muted()).
 */
function set_conversation_note(int $me, int $listingId, int $otherId, string $note): void
{
    $note = mb_substr(trim(str_replace("\r\n", "\n", $note)), 0, CONVERSATION_NOTE_MAX);
    db()->prepare(
        "INSERT INTO conversation_states (user_id, listing_id, other_id, archived, updated_at, note)
         VALUES (?, ?, ?, 0, '2000-01-01 00:00:00', ?)
         ON DUPLICATE KEY UPDATE note = VALUES(note)"
    )->execute([$me, $listingId, $otherId, $note]);
}

/** Most conversations one tick-and-act can change. */
const BULK_CONVERSATIONS_MAX = 200;

/**
 * The conversations ticked in the list ("listingId-otherId" each), as [listingId, otherId]
 * pairs, keeping only real conversations this member is in.
 */
function selected_conversations(int $me, array $raw): array
{
    $check = db()->prepare(
        'SELECT 1 FROM messages WHERE listing_id = ?
         AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?)) LIMIT 1'
    );
    $picked = [];
    foreach (array_slice($raw, 0, BULK_CONVERSATIONS_MAX) as $value) {
        if (!is_string($value) || !preg_match('/^(\d{1,10})-(\d{1,10})$/', $value, $m)) {
            continue;
        }
        [$listingId, $otherId] = [(int) $m[1], (int) $m[2]];
        if ($otherId === $me || isset($picked["{$listingId}-{$otherId}"])) {
            continue;
        }
        $check->execute([$listingId, $me, $otherId, $otherId, $me]);
        if ($check->fetchColumn()) {
            $picked["{$listingId}-{$otherId}"] = [$listingId, $otherId];
        }
    }
    return array_values($picked);
}

/** Shortest and longest message search, and how many conversations it lists. */
const MESSAGE_SEARCH_MIN = 2;
const MESSAGE_SEARCH_MAX = 100;
const MESSAGE_SEARCH_LIMIT = 50;

/**
 * Searches this member's own messages (sent and received) for some text. Returns one row per
 * conversation, newest match first: listing_id, other_id, title, display_name, the matching
 * message's body, sender_id and created_at, and how many messages there matched.
 */
function search_member_messages(int $me, string $query): array
{
    $query = trim($query);
    if (mb_strlen($query) < MESSAGE_SEARCH_MIN) {
        return [];
    }
    $like = '%' . like_escape(mb_substr($query, 0, MESSAGE_SEARCH_MAX)) . '%';
    $stmt = db()->prepare(
        'SELECT x.listing_id, x.other_id, x.matches, m.body, m.sender_id, m.created_at, l.title, u.display_name
         FROM (
             SELECT listing_id, IF(sender_id = ?, recipient_id, sender_id) AS other_id, MAX(id) AS last_id, COUNT(*) AS matches
             FROM messages
             WHERE (sender_id = ? OR recipient_id = ?) AND deleted_at IS NULL AND hidden_at IS NULL AND body LIKE ?
             GROUP BY listing_id, other_id
         ) x
         JOIN messages m ON m.id = x.last_id
         JOIN listings l ON l.id = x.listing_id
         JOIN users u ON u.id = x.other_id
         ORDER BY x.last_id DESC LIMIT ' . MESSAGE_SEARCH_LIMIT
    );
    $stmt->execute([$me, $me, $me, $like]);
    return $stmt->fetchAll();
}

/**
 * A short piece of a message around the first match, for search results, as escaped HTML with
 * the match wrapped in <mark>.
 */
function message_search_snippet(string $body, string $query, int $around = 60): string
{
    $text = message_preview_text($body);
    $pos = $query !== '' ? mb_stripos($text, $query) : false;
    if ($pos === false) {
        return e(mb_strimwidth($text, 0, $around * 2, '…'));
    }
    $start = max(0, $pos - $around);
    $piece = mb_substr($text, $start, $around * 2 + mb_strlen($query));
    $at = $pos - $start;
    return ($start > 0 ? '…' : '') . e(mb_substr($piece, 0, $at)) . '<mark>' . e(mb_substr($piece, $at, mb_strlen($query))) . '</mark>'
        . e(mb_substr($piece, $at + mb_strlen($query))) . ($start + mb_strlen($piece) < mb_strlen($text) ? '…' : '');
}

/** The inbox preview of a conversation's newest message ("You: …", or "Message deleted"). Plain text. */
function inbox_preview(array $thread, int $me): string
{
    $text = !empty($thread['deleted_at']) ? 'Message deleted'
        : mb_strimwidth(listing_link_preview(message_preview_text((string) $thread['body'])), 0, 90, '…'); // a listing link shows as 🏷️
    return ((int) $thread['sender_id'] === $me ? 'You: ' : '') . $text;
}

/* ---------- "Kit is typing…" ---------- */

/** How recently someone must have typed to count as typing (app.js says so every few seconds). */
const TYPING_FRESH_SECONDS = 6;

/**
 * Whether a member's typing is shown to others. It tells people when they're around, so it
 * follows the same choice as their last seen time.
 */
function shares_typing(?array $user): bool
{
    return $user !== null && !empty($user['show_last_seen']) && feature_on('typing');
}

/** Notes that this member is typing to someone in a conversation (only if they share it). */
function note_typing(array $me, int $listingId, int $otherId): void
{
    if (!shares_typing($me)) {
        return;
    }
    db()->prepare('INSERT INTO typing_states (user_id, listing_id, other_id, typed_at) VALUES (?, ?, ?, UTC_TIMESTAMP())
                   ON DUPLICATE KEY UPDATE typed_at = VALUES(typed_at)')->execute([(int) $me['id'], $listingId, $otherId]);
}

/** They've sent their message (or left): stop showing them as typing straight away. */
function clear_typing(int $me, int $listingId, int $otherId): void
{
    db()->prepare('DELETE FROM typing_states WHERE user_id = ? AND listing_id = ? AND other_id = ?')->execute([$me, $listingId, $otherId]);
}

/**
 * Whether the other person is typing to this member in this conversation right now: they typed
 * in the last few seconds, they share their typing, and neither has blocked the other.
 */
function other_is_typing(int $me, int $listingId, int $otherId): bool
{
    if (!feature_on('typing')) {
        return false;
    }
    $stmt = db()->prepare(
        'SELECT 1 FROM typing_states t JOIN users u ON u.id = t.user_id
         WHERE t.user_id = ? AND t.listing_id = ? AND t.other_id = ? AND u.show_last_seen = 1 AND u.is_banned = 0
           AND t.typed_at > UTC_TIMESTAMP() - INTERVAL ' . TYPING_FRESH_SECONDS . ' SECOND'
    );
    $stmt->execute([$otherId, $listingId, $me]);
    return (bool) $stmt->fetchColumn() && !member_blocked_between($me, $otherId);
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

/** "On my way" and friends, offered around an agreed meet-up's time (see meetup_due_now()). */
const MEETUP_NOW_REPLIES = [
    'omw' => 'On my way',
    'late' => 'Running 10 minutes late',
    'here' => 'I\'m here, by the door',
];
/** How long before and after an agreed meet-up's time the buttons show. */
const MEETUP_NOW_HOURS_BEFORE = 3;
const MEETUP_NOW_HOURS_AFTER = 3;

/** The accepted meet-up in this conversation happening around now, or null. */
function meetup_due_now(array $proposals, ?int $now = null): ?array
{
    $now ??= time();
    foreach ($proposals as $p) {
        $at = strtotime($p['starts_at'] . ' UTC');
        if ($p['status'] === 'accepted' && ($p['handover'] ?? 'meet') === 'meet' && $at - MEETUP_NOW_HOURS_BEFORE * 3600 <= $now && $now <= $at + MEETUP_NOW_HOURS_AFTER * 3600) {
            return $p;
        }
    }
    return null;
}

/** The most quick replies of their own a member can keep, and how long each can be. */
const MY_QUICK_REPLIES_MAX = 6;
const MY_QUICK_REPLY_LENGTH = 300;

/** A member's own quick replies: id => text, oldest first. */
function my_quick_replies(int $userId): array
{
    $stmt = db()->prepare('SELECT id, body FROM member_quick_replies WHERE user_id = ? ORDER BY id LIMIT ' . MY_QUICK_REPLIES_MAX);
    $stmt->execute([$userId]);
    return array_map('strval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
}

/**
 * The text for a quick reply key, or '' if it isn't one: a ready-made one, a meet-up day one
 * ("omw"), or one of the member's own ("mine-<id>", only ever their own).
 */
function quick_reply_text(string $key, bool $isSeller, ?int $userId = null): string
{
    if (isset(MEETUP_NOW_REPLIES[$key])) {
        return MEETUP_NOW_REPLIES[$key];
    }
    if ($userId !== null && preg_match('/^mine-(\d{1,10})$/', $key, $m)) {
        return my_quick_replies($userId)[(int) $m[1]] ?? '';
    }
    return quick_replies($isSeller)[$key] ?? '';
}

/** The quick reply buttons for a message form. Already escaped. */
/**
 * The quick replies under a message box, folded into "Quick replies" that the member can open or
 * close. Their choice is remembered on their account (app.js saves it through preference.php), so
 * it's the same on every device. Without JavaScript the fold still works, it just isn't saved.
 */
function render_quick_replies(bool $isSeller, bool $firstMessage = false, string $back = ''): string
{
    $replies = [];
    $me = current_user();
    foreach ($me ? my_quick_replies((int) $me['id']) : [] as $id => $text) {
        $replies['mine-' . $id] = $text; // the member's own come first
    }
    $replies += quick_replies($isSeller, $firstMessage);
    $folded = function_exists('demo_active') && demo_active() && isset($_SESSION['demo_preferences']['quick_replies_folded'])
        ? (bool) $_SESSION['demo_preferences']['quick_replies_folded'] // the demo keeps it for the visit, in the session
        : !empty($me['quick_replies_folded']);
    $html = '<details class="quick-replies" data-preference="quick_replies_folded"' . ($folded ? '' : ' open') . '>'
        . '<summary>Quick replies <span class="hint">(' . count($replies) . ')</span></summary>'
        . '<div class="quick-reply-list" role="group" aria-label="Quick replies">';
    foreach ($replies as $key => $text) {
        $html .= '<button type="submit" class="quick-reply' . (str_starts_with((string) $key, 'mine-') ? ' is-mine' : '') . '" name="quick" value="' . e((string) $key) . '" formnovalidate'
            . ' data-text="' . e($text) . '">' . e($text) . '</button>';
    }
    $html .= '<a class="quick-reply-edit" href="quick-replies' . ($back !== '' ? '?back=' . e(rawurlencode($back)) : '') . '">' . ($me && my_quick_replies((int) $me['id']) ? 'Edit your replies' : '+ Add your own') . '</a>';
    return $html . '</div></details>';
}
