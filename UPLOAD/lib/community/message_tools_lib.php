<?php
declare(strict_types=1);

/*
 * Things members can do with messages in a conversation: mute it, delete a message they sent
 * (within a few minutes), react, reply to a particular message, and opt-in read receipts.
 *
 * Deleting only hides a message from the two members. Its text and photos are kept, so if the
 * conversation is reported, moderators still see what was sent (deleting can't hide harassment).
 * Read receipts are off unless BOTH members switch them on; they use seen_at, which is never
 * cleared, so "Mark as unread" can't make a "Seen" disappear for the sender.
 */

/** How long after sending a message it can still be deleted, unless an admin changes it (site_limit('message_delete_minutes')). */
const MESSAGE_DELETE_MINUTES = 10;

/** The quick reactions shown first in the React menu (any emoji can be chosen from the full picker). */
const MESSAGE_REACTIONS = ['👍', '❤️', '😂', '😮', '🙏', '✅'];

/** Reactions saved before any emoji could be used, by their old names. */
const LEGACY_REACTIONS = ['thumbs' => '👍', 'heart' => '❤️', 'check' => '✅'];

/**
 * Whether a reaction is one real emoji (it's shown to the other person, so no letters or other
 * text can be slipped in): up to 10 code points, all from the emoji ranges, at least one a picture.
 * Joiners, variation selectors, skin tones and keycaps are allowed as parts of one emoji.
 */
function emoji_reaction_valid(string $reaction): bool
{
    if ($reaction === '' || strlen($reaction) > 40 || !mb_check_encoding($reaction, 'UTF-8')) {
        return false;
    }
    $points = array_map('mb_ord', mb_str_split($reaction));
    if (count($points) > 10) {
        return false;
    }
    $picture = false;
    foreach ($points as $cp) {
        $isPicture = ($cp >= 0x1F000 && $cp <= 0x1FAFF) || ($cp >= 0x2600 && $cp <= 0x27BF) || ($cp >= 0x2190 && $cp <= 0x21FF)
            || ($cp >= 0x2300 && $cp <= 0x23FF) || ($cp >= 0x2B00 && $cp <= 0x2BFF) || ($cp >= 0x25A0 && $cp <= 0x25FF)
            || in_array($cp, [0x00A9, 0x00AE, 0x203C, 0x2049, 0x2122, 0x2139, 0x2934, 0x2935, 0x3030, 0x303D, 0x3297, 0x3299, 0x20E3, 0x24C2], true);
        $isPart = in_array($cp, [0xFE0F, 0x200D], true) || ($cp >= 0x1F3FB && $cp <= 0x1F3FF) || ($cp >= 0xE0020 && $cp <= 0xE007F)
            || $cp === 0x23 || $cp === 0x2A || ($cp >= 0x30 && $cp <= 0x39); // keycaps, and subdivision flags
        if (!$isPicture && !$isPart) {
            return false;
        }
        $picture = $picture || $isPicture;
    }
    return $picture;
}

/** A reaction as sent: an old name ("heart") becomes its emoji; anything that isn't one emoji is ''. */
function normalise_reaction(string $reaction): string
{
    $reaction = LEGACY_REACTIONS[$reaction] ?? trim($reaction);
    return emoji_reaction_valid($reaction) ? $reaction : '';
}

/* ---------- Muting ---------- */

/** Whether this member has muted the conversation (no notifications, push or email for it). */
function conversation_is_muted(int $me, int $listingId, int $otherId): bool
{
    $stmt = db()->prepare('SELECT muted FROM conversation_states WHERE user_id = ? AND listing_id = ? AND other_id = ?');
    $stmt->execute([$me, $listingId, $otherId]);
    return (bool) $stmt->fetchColumn();
}

/**
 * Mutes or unmutes a conversation for this member. A new row gets an old updated_at, so it says
 * nothing about whether the conversation is archived (see conversation_is_archived()).
 */
function set_conversation_muted(int $me, int $listingId, int $otherId, bool $muted): void
{
    db()->prepare(
        "INSERT INTO conversation_states (user_id, listing_id, other_id, archived, updated_at, muted)
         VALUES (?, ?, ?, 0, '2000-01-01 00:00:00', ?)
         ON DUPLICATE KEY UPDATE muted = VALUES(muted)"
    )->execute([$me, $listingId, $otherId, $muted ? 1 : 0]);
}

/* ---------- Deleting a message you sent ---------- */

/** Whether this member can still delete this message (they sent it, a few minutes ago at most). */
function can_delete_message(array $message, int $me, ?int $now = null): bool
{
    return (int) $message['sender_id'] === $me && empty($message['deleted_at'])
        && site_limit('message_delete_minutes') > 0
        && strtotime($message['created_at'] . ' UTC') > ($now ?? time()) - site_limit('message_delete_minutes') * 60;
}

/** Deletes a message this member sent, if it's recent enough. The text is kept for moderators. */
function delete_own_message(int $me, int $messageId): bool
{
    $stmt = db()->prepare('UPDATE messages SET deleted_at = UTC_TIMESTAMP()
        WHERE id = ? AND sender_id = ? AND deleted_at IS NULL AND created_at > UTC_TIMESTAMP() - INTERVAL ' . site_limit('message_delete_minutes') . ' MINUTE');
    $stmt->execute([$messageId, $me]);
    return $stmt->rowCount() > 0;
}

/* ---------- Reactions ---------- */

/** A message this member is part of (sender or recipient), or null. */
function message_for_member(int $me, int $messageId): ?array
{
    $stmt = db()->prepare('SELECT * FROM messages WHERE id = ? AND (sender_id = ? OR recipient_id = ?)');
    $stmt->execute([$messageId, $me, $me]);
    return $stmt->fetch() ?: null;
}

/* ---------- Starred messages ---------- */

/** Which of these messages this member has starred: [message id => true]. Stars are private. */
function message_stars_for(int $me, array $messageIds): array
{
    $ids = array_values(array_filter(array_map('intval', $messageIds)));
    if (!$ids) {
        return [];
    }
    $stmt = db()->prepare('SELECT message_id FROM message_stars WHERE user_id = ? AND message_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $stmt->execute([$me, ...$ids]);
    return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
}

/** Stars or unstars a message in one of the member's own conversations. Returns whether it's starred now. */
function toggle_message_star(int $me, int $messageId): bool
{
    if (message_stars_for($me, [$messageId])) {
        db()->prepare('DELETE FROM message_stars WHERE user_id = ? AND message_id = ?')->execute([$me, $messageId]);
        return false;
    }
    db()->prepare('INSERT IGNORE INTO message_stars (user_id, message_id) VALUES (?, ?)')->execute([$me, $messageId]);
    return true;
}

/** How many messages this member has starred in one conversation (deleted ones don't count). */
function conversation_star_count(int $me, int $listingId, int $otherId): int
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM message_stars s JOIN messages m ON m.id = s.message_id
         WHERE s.user_id = ? AND m.listing_id = ? AND m.deleted_at IS NULL AND m.hidden_at IS NULL
           AND ((m.sender_id = ? AND m.recipient_id = ?) OR (m.sender_id = ? AND m.recipient_id = ?))'
    );
    $stmt->execute([$me, $listingId, $me, $otherId, $otherId, $me]);
    return (int) $stmt->fetchColumn();
}

/** The star button beside a message (a form, so it works without JavaScript). */
function render_star_tool(int $messageId, bool $starred): string
{
    $name = $starred ? 'Unstar this message' : 'Star this message';
    return '<form method="post" action="message-action" class="inline star-form">' . csrf_field()
        . '<input type="hidden" name="action" value="star"><input type="hidden" name="message_id" value="' . $messageId . '">'
        . '<button type="submit" class="bubble-tool star-tool' . ($starred ? ' is-on' : '') . '" aria-pressed="' . ($starred ? 'true' : 'false') . '" title="'
        . ($starred ? 'Unstar' : 'Star, to find it again') . '">' . message_tool_icon('star') . '<span class="sr-only">' . $name . '</span></button></form>';
}

/** Reactions for some messages: [message id => [emoji => [user ids]]], in the order they were first used. */
function message_reactions_for(array $messageIds): array
{
    $ids = array_values(array_filter(array_map('intval', $messageIds)));
    if (!$ids) {
        return [];
    }
    $stmt = db()->prepare('SELECT message_id, user_id, reaction FROM message_reactions WHERE message_id IN ('
        . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY created_at');
    $stmt->execute($ids);
    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $emoji = LEGACY_REACTIONS[$row['reaction']] ?? (string) $row['reaction'];
        if (emoji_reaction_valid($emoji)) {
            $out[(int) $row['message_id']][$emoji][] = (int) $row['user_id'];
        }
    }
    return $out;
}

/**
 * Adds a reaction to a message, swaps it for another, or takes it away when it's the same one
 * again (one reaction per person per message). Returns false if it can't be reacted to.
 */
function toggle_message_reaction(int $me, int $messageId, string $reaction): bool
{
    $reaction = normalise_reaction($reaction);
    $message = message_for_member($me, $messageId);
    // Reactions go on the other person's messages, never your own.
    if ($message && (int) $message['recipient_id'] !== $me) {
        return false;
    }
    if (!feature_on('reactions') || !$message || !empty($message['deleted_at']) || !empty($message['hidden_at']) || $reaction === ''
        || member_blocked_between((int) $message['sender_id'], (int) $message['recipient_id'])) {
        return false;
    }
    $stmt = db()->prepare('SELECT reaction FROM message_reactions WHERE message_id = ? AND user_id = ?');
    $stmt->execute([$messageId, $me]);
    if ($stmt->fetchColumn() === $reaction) {
        db()->prepare('DELETE FROM message_reactions WHERE message_id = ? AND user_id = ?')->execute([$messageId, $me]);
    } else {
        db()->prepare('INSERT INTO message_reactions (message_id, user_id, reaction) VALUES (?, ?, ?)
                       ON DUPLICATE KEY UPDATE reaction = VALUES(reaction), created_at = UTC_TIMESTAMP()')
            ->execute([$messageId, $me, $reaction]);
    }
    return true;
}

/** The small icons used for the tools beside each message (app.js has the same paths). */
const MESSAGE_TOOL_ICONS = [
    'reply'  => 'M9 14 4 9l5-5M4 9h10a6 6 0 0 1 6 6v4',
    'react'  => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM8.5 14.5a4.5 4.5 0 0 0 7 0M9 9.5h.01M15 9.5h.01',
    'delete' => 'M4 7h16M10 11v6M14 11v6M5 7l1 13h12l1-13M9 7V4h6v3',
    'report' => 'M5 21V4h11l-1 4h5l-2 6H5',
    'star'   => 'M12 3l2.8 5.7 6.2.9-4.5 4.4 1.1 6.2L12 17.3 6.4 20.2l1.1-6.2L3 9.6l6.2-.9z',
];

/** One tool icon (decorative: the button or link it's in carries the name). */
function message_tool_icon(string $name): string
{
    return '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="16" height="16"><path d="' . MESSAGE_TOOL_ICONS[$name] . '"/></svg>';
}

/** The reactions under a message (chips with counts), as HTML. */
function render_message_reactions(int $messageId, array $reactions, int $me): string
{
    $chips = '';
    foreach ($reactions as $emoji => $people) {
        $mineToo = in_array($me, $people, true);
        // Screen readers read the emoji's own name; the note says whether it's yours.
        $chips .= '<span class="reaction-chip' . ($mineToo ? ' is-mine' : '') . '">'
            . '<span class="sr-only">Reaction: </span>' . e((string) $emoji) . (count($people) > 1 ? ' ' . count($people) : '')
            . ($mineToo ? '<span class="sr-only"> (including you)</span>' : '') . '</span>';
    }
    return '<div class="bubble-reactions" data-reactions-for="' . $messageId . '">' . $chips . '</div>';
}

/** The React icon and its little menu of reactions (a form, so it works without JavaScript). */
function render_react_menu(int $messageId, array $reactions, int $me, string $return): string
{
    $buttons = '';
    foreach (MESSAGE_REACTIONS as $emoji) {
        $mine = in_array($me, $reactions[$emoji] ?? [], true);
        $buttons .= '<button type="submit" class="react-option" name="reaction" value="' . e($emoji) . '" aria-pressed="' . ($mine ? 'true' : 'false') . '">'
            . e($emoji) . '</button>';
    }
    // "+" opens the full emoji picker (app.js); without JavaScript the quick ones still work.
    $buttons .= '<button type="button" class="react-option react-more" data-react-more hidden aria-label="More emoji" title="More emoji">＋</button>';
    return '<details class="react-menu"><summary class="bubble-tool" title="React">' . message_tool_icon('react') . '<span class="sr-only">React</span></summary>'
        . '<form method="post" action="message-action" class="react-options">' . csrf_field()
        . '<input type="hidden" name="action" value="react"><input type="hidden" name="message_id" value="' . $messageId . '">'
        . '<input type="hidden" name="return" value="' . e($return) . '">' . $buttons . '</form></details>';
}

/** Reactions as plain data for app.js: [message id => [emoji => [count, reacted by me]]]. */
function message_reactions_json(array $reactions, int $me): array
{
    $out = [];
    foreach ($reactions as $messageId => $byKey) {
        foreach ($byKey as $key => $people) {
            $out[$messageId][$key] = [count($people), in_array($me, $people, true)];
        }
    }
    return $out;
}

/* ---------- Replying to a message ---------- */

/** A message the other person sent in this conversation, which can be replied to, or null (not your own). */
function reply_target(int $listingId, int $me, int $otherId, int $messageId): ?array
{
    if ($messageId < 1) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM messages WHERE id = ? AND listing_id = ? AND deleted_at IS NULL AND hidden_at IS NULL
        AND sender_id = ? AND recipient_id = ?');
    $stmt->execute([$messageId, $listingId, $otherId, $me]);
    return $stmt->fetch() ?: null;
}

/** The messages some replies point to: [id => row]. */
function reply_targets_for(array $messages): array
{
    $ids = array_values(array_unique(array_filter(array_map(static fn (array $m): int => (int) ($m['reply_to_id'] ?? 0), $messages))));
    if (!$ids) {
        return [];
    }
    $stmt = db()->prepare('SELECT id, sender_id, body, IFNULL(deleted_at, hidden_at) AS deleted_at FROM messages WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $stmt->execute($ids);
    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $out[(int) $row['id']] = $row;
    }
    return $out;
}

/** What a reply shows of the message it answers: ['id', 'who', 'text'] (text is plain, not escaped). */
function reply_quote(array $target, int $me, string $otherName): array
{
    return [
        'id' => (int) $target['id'],
        'who' => (int) $target['sender_id'] === $me ? 'You' : $otherName,
        'text' => !empty($target['deleted_at']) ? 'Message deleted' : mb_strimwidth(listing_link_preview(message_preview_text((string) $target['body'])), 0, 80, '…'),
    ];
}

/** The "Re: …" line at the top of a reply, as HTML (a link up to the message it answers). */
function render_reply_quote(?array $quote): string
{
    if (!$quote) {
        return '';
    }
    return '<a class="bubble-quote" href="#message-' . (int) $quote['id'] . '"><span class="sr-only">In reply to </span>'
        . '<strong>' . e($quote['who']) . ':</strong> ' . e($quote['text']) . '</a>';
}

/* ---------- Read receipts ---------- */

/** "Seen" is only shown when both members have switched read receipts on. */
function read_receipts_shared(?array $a, ?array $b): bool
{
    return !empty($a['read_receipts']) && !empty($b['read_receipts']) && feature_on('read_receipts');
}

/** The newest message this member sent in the conversation, if the other person has seen it: its id, or 0. */
function newest_seen_message(int $listingId, int $me, int $otherId): int
{
    $stmt = db()->prepare('SELECT id, seen_at FROM messages WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND deleted_at IS NULL
        ORDER BY id DESC LIMIT 1');
    $stmt->execute([$listingId, $me, $otherId]);
    $row = $stmt->fetch();
    return $row && $row['seen_at'] !== null ? (int) $row['id'] : 0;
}

/* ---------- Listing links shown as cards ---------- */

/** Most listing cards under one message. */
const MESSAGE_LINK_CARDS_MAX = 3;

/** A link to a listing: "https://host/…/listing?id=12" (host in group 1) or just "listing?id=12"; the id is group 2. */
const MESSAGE_LISTING_LINK_PATTERN = '~(?:https?://([^\s/?#]+)(?:/[^\s?#]*)?/|(?<![\w./-]))listing(?:\.php)?\?(?:[^\s#]*?&)?id=(\d{1,10})\b(?:[&#][^\s]*[^\s.,!?;:)\]])?~i';

/** Whether a link's host (group 1, '' for a link without one) is this site. */
function listing_link_host_ok(string $host, string $siteHost): bool
{
    $host = strtolower(preg_replace('/:\d+$/', '', $host) ?? '');
    return $host === '' || $host === strtolower($siteHost);
}

/** This site's host name, for telling its listing links apart ('' if it can't be worked out). */
function message_site_host(): string
{
    static $host = null;
    if ($host === null) {
        try {
            $host = (string) parse_url(site_url(), PHP_URL_HOST);
        } catch (Throwable) {
            $host = '';
        }
    }
    return $host;
}

/**
 * The message text without the listing links that are shown as cards under it (so "Is this
 * still going? listing?id=13" reads "Is this still going?" above the card). $ids: those cards'
 * listings; null removes every link to a listing on this site.
 */
function strip_listing_links(string $body, string $siteHost, ?array $ids = null): string
{
    $out = preg_replace_callback(MESSAGE_LISTING_LINK_PATTERN, static function (array $m) use ($siteHost, $ids): string {
        $ours = listing_link_host_ok($m[1], $siteHost) && ($ids === null || in_array((int) $m[2], $ids, true));
        return $ours ? '' : $m[0];
    }, $body);
    if ($out === null || $out === $body) {
        return $body;
    }
    $out = preg_replace('/[ \t]+([,.!?;:])/u', '$1', $out) ?? $out; // no space left before punctuation
    $out = preg_replace('/[ \t]{2,}/u', ' ', $out) ?? $out;
    $out = trim(preg_replace('/[ \t]+$/mu', '', $out) ?? $out);
    return preg_match('/^[\s\p{P}]*$/u', $out) ? '' : $out; // nothing left but a stray full stop
}

/** A conversation-list preview with listing links shown as "🏷️" (or "🏷️ Listing" if that's all it was). */
function listing_link_preview(string $text): string
{
    if (stripos($text, 'listing') === false) {
        return $text;
    }
    $stripped = strip_listing_links($text, message_site_host());
    if ($stripped === $text) {
        return $text;
    }
    return '🏷️ ' . ($stripped !== '' ? $stripped : 'Listing');
}

/**
 * The listings a message links to ("https://this-site/listing?id=12", or just "listing?id=12"),
 * in order, without repeats. Links to other websites are ignored.
 */
function message_listing_link_ids(string $body, string $siteHost): array
{
    if (!preg_match_all(MESSAGE_LISTING_LINK_PATTERN, $body, $found, PREG_SET_ORDER)) {
        return [];
    }
    $ids = [];
    foreach ($found as $match) {
        if (!listing_link_host_ok($match[1], $siteHost)) {
            continue;
        }
        $id = (int) $match[2];
        if ($id > 0 && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
        if (count($ids) >= MESSAGE_LINK_CARDS_MAX) {
            break;
        }
    }
    return $ids;
}

/**
 * Cards for the listings linked in these messages: [message id => [listing row, ...]]. Only
 * listings this member could open (live or sold, from someone in good standing and not blocked
 * either way, or their own), and not the conversation's own listing (it's at the top already).
 */
function message_link_cards_for(array $messages, int $viewerId, int $threadListingId): array
{
    $siteHost = message_site_host();
    $byMessage = [];
    $all = [];
    foreach ($messages as $m) {
        if (!empty($m['deleted_at']) || !empty($m['hidden_at'])) {
            continue;
        }
        $ids = array_values(array_diff(message_listing_link_ids((string) $m['body'], $siteHost), [$threadListingId]));
        if ($ids) {
            $byMessage[(int) $m['id']] = $ids;
            $all = array_merge($all, $ids);
        }
    }
    if (!$all) {
        return [];
    }
    $all = array_values(array_unique($all));
    $stmt = db()->prepare(
        'SELECT l.id, l.title, l.photo, l.kind, l.price_pence, l.swap_for, l.category, l.subcategory, l.status, l.reserved, l.user_id
         FROM listings l JOIN users u ON u.id = l.user_id
         WHERE l.id IN (' . implode(',', array_fill(0, count($all), '?')) . ')
           AND (l.user_id = ? OR (l.status IN (\'active\', \'done\') AND u.is_banned = 0 AND u.listings_paused_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM member_blocks mb WHERE (mb.blocker_id = ? AND mb.blocked_id = l.user_id)
                                                                OR (mb.blocker_id = l.user_id AND mb.blocked_id = ?))))
           AND l.status <> \'removed\''
    );
    $stmt->execute([...$all, $viewerId, $viewerId, $viewerId]);
    $listings = [];
    foreach ($stmt->fetchAll() as $l) {
        $listings[(int) $l['id']] = $l;
    }
    $out = [];
    foreach ($byMessage as $messageId => $ids) {
        $cards = array_values(array_filter(array_map(static fn (int $id): ?array => $listings[$id] ?? null, $ids)));
        if ($cards) {
            $out[$messageId] = $cards;
        }
    }
    return $out;
}

/** One message's listing cards (photo, title, price), or '' for none. */
function render_message_link_cards(array $listings): string
{
    if (!$listings) {
        return '';
    }
    $html = '<div class="link-cards">';
    foreach ($listings as $l) {
        $thumb = (string) photo_thumb_url($l['photo'] ?? null);
        $state = $l['status'] === 'done' ? 'Sold' : ($l['status'] !== 'active' ? 'Unavailable' : (!empty($l['reserved']) ? 'Reserved' : ''));
        $html .= '<a class="link-card" href="listing?id=' . (int) $l['id'] . '">'
            . ($thumb !== '' ? '<span class="link-card-thumb"><img src="' . e($thumb) . '" alt="" loading="lazy" data-no-lightbox></span>'
                : '<span class="link-card-thumb link-card-thumb-empty" aria-hidden="true"></span>')
            . '<span class="link-card-text"><span class="link-card-title">' . e((string) $l['title']) . '</span>'
            . '<span class="link-card-price">' . listing_price_label($l) . '</span>'
            . ($state !== '' ? '<span class="link-card-state">' . $state . '</span>' : '')
            . '</span></a>';
    }
    return $html . '</div>';
}

/**
 * A message's text as HTML: escaped, with web addresses made into links. Links to other
 * websites then go through the "You're leaving" warning page (route_external_links()).
 * Punctuation straight after an address ("see https://x.example.") stays as text.
 */
function message_text_html(string $text): string
{
    $parts = preg_split('~(https?://[^\s<>"]+)~i', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
    $html = '';
    foreach ($parts as $i => $part) {
        if ($i % 2 === 0) {
            $html .= e($part);
            continue;
        }
        preg_match('~^(.*?)([.,!?;:)\]]*)$~s', $part, $m);
        $html .= '<a href="' . e($m[1]) . '" target="_blank" rel="nofollow noopener noreferrer">' . e($m[1]) . '</a>' . e($m[2]);
    }
    return $html;
}
