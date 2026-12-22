<?php
declare(strict_types=1);

/*
 * Site options admins set in Settings, and the moderation tools behind them:
 *   - switching features on or off (typing, read receipts, reactions, badges, reply time, offline copies)
 *   - limits that used to be fixed in code (new accounts, reminders, delete and undo windows, photos)
 *   - privacy defaults for new members, pausing the site, and invite-only sign-up
 *   - what moderators may do, temporary restrictions on a member, team notes on members,
 *     claiming reports, and hiding a single message or listing photo
 * Settings that can't be read (no database yet, or the regression tests) fall back to the defaults.
 */

/** A setting, or null when it can't be read. */
function option_setting(string $name): ?string
{
    try {
        return function_exists('setting') ? setting($name) : null;
    } catch (Throwable) {
        return null;
    }
}

/* ---------- Features admins can switch off ---------- */

/** key => [label, hint]. All on unless an admin switches them off. */
const FEATURE_SWITCHES = [
    'typing'           => ['“… is typing” in conversations', 'Shows when the other person is typing (only for members who show their last seen time).'],
    'read_receipts'    => ['Read receipts (“Seen”)', 'Lets members switch on “Seen”; it only shows when both have it on.'],
    'reactions'        => ['Reactions on messages', '👍 ❤️ ✅ under messages.'],
    'badges'           => ['Profile badges', 'Small icons on profiles for good swaps, kept meet-ups, gifting and more.'],
    'reply_time'       => ['“Usually replies within…” on profiles', 'Worked out from message times (only for members who show their last seen time).'],
    'gifs'             => ['GIFs in messages', 'A GIF button in conversations, from GIPHY (free; add your API key below). GIFs are stored like message photos.'],
    'discord_dm'       => ['Discord direct messages for verified members', 'Members linked with Discord (and with the role) also get their notifications as a DM from your bot. Needs Discord verification with a bot token; members can switch it off.'],
    'bookshelf'        => ['The Booknook, and lending books', 'A Booknook page showing books on shelves, and books that can be borrowed as well as (or instead of) sold, with requests, due dates and reminders. Switching it off hides the page and lending; loans already running carry on.'],
    'site_cat'         => ['The cat around the site', 'The Booknook\'s cat also curls up on empty pages (an empty inbox, no search results, a page that isn\'t there), on Away Mode and on Borrowing and lending, dressed for the season. Members choose its breed and name, or turn it off, on their profile.'],
    'isbn_lookup'      => ['Look up books by ISBN', 'When listing a book, fills in its title, author and cover from Open Library (openlibrary.org). Only the ISBN is sent, from the server.'],
    'offline_messages' => ['Keep recent conversations readable offline', 'Saves a copy of recently opened conversations on members’ own devices. Switch off if members share devices.'],
    'dropoffs'         => ['Drop-offs (handing things over without meeting)', 'Listers can offer to leave an item at a drop-off point for the other member to collect with a code. Drop-off points are the regular places you tick in Events & places, and organisations that choose to take them.'],
    'time_hours'       => ['Time-swap hours', 'In skills conversations, the two people can keep a private note of the time shared, and each sees their own “gave 6h · received 4h”. Nobody else sees it, and there are no rankings.'],
    'listing_insights' => ['Insights for listers', 'On their own listings, listers see views this week, saves, how many people messaged and offers, with tips worked out from the site\'s own listings.'],
    'impact_page'      => ['Community impact page', 'A page of totals (items rehomed, given free, swaps, hours shared, donations), with small numbers shown as “fewer than 5”. Members can see it; visitors too unless the site is members only. Organisations also get their own totals.'],
    'swap_matches'     => ['Swap matches', 'Shows members pairs of swap listings where each has something the other is looking for (from wanted posts, their own saved searches, and others\' saved searches only if they allow it).'],
    'quiet_hours'      => ['Quiet hours for push alerts', 'Lets members choose hours with no push alerts or Discord messages; what arrived is summed up in one alert afterwards.'],
];

function feature_on(string $feature): bool
{
    return option_setting('feature_' . $feature) !== '0';
}

/* ---------- Limits ---------- */

/** key => [label, hint, default, min, max]. */
const TUNABLE_LIMITS = [
    'new_account_days'          => ['New-account restrictions last (days)', 'No photos in messages, and the daily limits below. 0 turns them off.', 3, 0, 60],
    'new_account_conversations' => ['New conversations a new account can start per day', '', 5, 1, 100],
    'new_account_messages'      => ['Messages a new account can send per day', '', 40, 1, 1000],
    'availability_days'         => ['Ask “still available?” after (days)', 'Listings are hidden a week later if nobody answers.', 30, 7, 365],
    'message_delete_minutes'    => ['Members can delete a message they sent for (minutes)', '0 turns deleting off. Moderators can always see deleted messages that are reported.', 10, 0, 1440],
    'undo_minutes'              => ['“Undo” after removing a listing lasts (minutes)', 'After this the listing’s photos are deleted for good.', 10, 1, 1440],
    'max_photos'                => ['Most photos on a listing', '', 6, 1, 20],
];

/** A limit: the admin's setting (kept within its range), or its default. */
function site_limit(string $key): int
{
    [, , $default, $min, $max] = TUNABLE_LIMITS[$key];
    if ($key === 'max_photos' && function_exists('config')) {
        try {
            $default = (int) (config('max_photos') ?: $default); // config.php still works as the default
        } catch (Throwable) {
            // keep the built-in default
        }
    }
    $value = option_setting('limit_' . $key);
    return $value === null || $value === '' ? $default : max($min, min($max, (int) $value));
}

/* ---------- Privacy defaults, pausing the site, sign-up ---------- */

/** Whether new members start with "show my last seen time" (and with it typing and reply time) on. */
function default_show_last_seen(): bool
{
    return option_setting('default_show_last_seen') !== '0';
}

/** Paused: everything stays readable, but no new listings, messages or sign-ups (admins aren't affected). */
function site_paused(): bool
{
    return option_setting('site_paused') === '1';
}

function site_pause_message(): string
{
    $message = trim((string) option_setting('site_pause_message'));
    return $message !== '' ? $message : 'The site is paused for a little while. You can still look around, but new listings, messages and sign-ups are on hold.';
}

/** Whether this member is stopped by the pause (admins carry on, to sort things out). */
function paused_for(?array $user): bool
{
    return site_paused() && !($user && !empty($user['is_admin']));
}

/** How people join: 'open', 'invite' (needs an invite code) or 'closed'. */
function signup_mode(): string
{
    $mode = (string) option_setting('signup_mode');
    return in_array($mode, ['invite', 'closed'], true) ? $mode : 'open';
}

/** Makes an invite code that works $uses times, for $days days (0 = no end). Returns the code. */
function create_invite_code(int $createdBy, int $uses, int $days, string $note): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O or 1/I, so it's easy to read out
    $code = '';
    for ($i = 0; $i < 10; $i++) {
        $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    db()->prepare('INSERT INTO invite_codes (code, created_by, uses_left, expires_at, note) VALUES (?, ?, ?, ' . ($days > 0 ? 'UTC_TIMESTAMP() + INTERVAL ' . $days . ' DAY' : 'NULL') . ', ?)')
        ->execute([$code, $createdBy, max(1, min(1000, $uses)), mb_substr(trim($note), 0, 100)]);
    return $code;
}

/** Normalises what someone typed as an invite code (spaces, dashes and case don't matter). */
function normalise_invite_code(string $typed): string
{
    return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $typed));
}

/** Uses up one go of an invite code. Returns false if it's wrong, used up or expired. */
function use_invite_code(string $typed): bool
{
    $code = normalise_invite_code($typed);
    if ($code === '') {
        return false;
    }
    $stmt = db()->prepare('UPDATE invite_codes SET uses_left = uses_left - 1
        WHERE code = ? AND uses_left > 0 AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())');
    $stmt->execute([$code]);
    return $stmt->rowCount() > 0;
}

/* ---------- What moderators may do ---------- */

/** key => [label, on unless an admin changes it]. Admins can always do everything. */
const MODERATOR_PERMISSIONS = [
    'review'          => ['Review listings and bundles', true],
    'reports'         => ['Handle reports (claim, note, resolve, hide a message or photo)', true],
    'approve_members' => ['Approve or turn away new members', false],
    'remove_listings' => ['Remove listings', false],
    'members'         => ['See the Members tab: warnings, temporary restrictions and team notes', false],
    'see_emails'      => ['See members’ email addresses', false],
    'organisations'   => ['Approve organisation profiles (and new names for them)', true],
];

function moderator_can(?array $user, string $permission): bool
{
    if (!$user || !empty($user['is_banned'])) {
        return false;
    }
    if (!empty($user['is_admin'])) {
        return true;
    }
    if (empty($user['is_moderator']) || !isset(MODERATOR_PERMISSIONS[$permission])) {
        return false;
    }
    $saved = option_setting('mod_perm_' . $permission);
    return $saved === null || $saved === '' ? MODERATOR_PERMISSIONS[$permission][1] : $saved === '1';
}

/* ---------- Temporary restrictions ---------- */

/** Whether this member can't send messages right now (a moderator paused it for a while). */
function messaging_paused(?array $user): bool
{
    return !empty($user['messages_paused_until']) && strtotime($user['messages_paused_until'] . ' UTC') > time();
}

/** Whether this member's new and changed listings need reviewing for a while. */
function listings_under_review(?array $user): bool
{
    return !empty($user['review_until']) && strtotime($user['review_until'] . ' UTC') > time();
}

/** Restricts a member for some days ('messages' or 'review'), or lifts it ($days = 0). */
function set_member_restriction(int $userId, string $kind, int $days): void
{
    $column = $kind === 'messages' ? 'messages_paused_until' : 'review_until'; // fixed column names, never input
    db()->prepare("UPDATE users SET {$column} = " . ($days > 0 ? 'UTC_TIMESTAMP() + INTERVAL ' . min(90, $days) . ' DAY' : 'NULL') . ' WHERE id = ?')
        ->execute([$userId]);
}

/* ---------- Team notes on members ---------- */

function add_member_note(int $userId, int $authorId, string $note): void
{
    $note = mb_substr(trim($note), 0, 1000);
    if ($note !== '') {
        db()->prepare('INSERT INTO member_notes (user_id, author_id, note) VALUES (?, ?, ?)')->execute([$userId, $authorId, $note]);
    }
}

/** Team notes for some members, newest first: [user id => [rows with note, created_at, author_name]]. */
function member_notes_for(array $userIds): array
{
    $ids = array_values(array_filter(array_map('intval', $userIds)));
    if (!$ids) {
        return [];
    }
    $stmt = db()->prepare('SELECT n.user_id, n.note, n.created_at, a.username AS author_name FROM member_notes n
        LEFT JOIN users a ON a.id = n.author_id WHERE n.user_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
        ORDER BY n.created_at DESC, n.id DESC');
    $stmt->execute($ids);
    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $out[(int) $row['user_id']][] = $row;
    }
    return $out;
}

/* ---------- Hiding one message or photo ---------- */

/** Hides (or unhides) one message. Members see "Hidden by a moderator"; the text is kept. */
function set_message_hidden(int $messageId, int $moderatorId, bool $hidden): ?array
{
    $stmt = db()->prepare('SELECT id, listing_id, sender_id FROM messages WHERE id = ?');
    $stmt->execute([$messageId]);
    $message = $stmt->fetch() ?: null;
    if ($message) {
        db()->prepare('UPDATE messages SET hidden_at = ' . ($hidden ? 'UTC_TIMESTAMP()' : 'NULL') . ', hidden_by = ? WHERE id = ?')
            ->execute([$hidden ? $moderatorId : null, $messageId]);
    }
    return $message;
}

/**
 * Hides one photo from a listing: it moves to hidden_photos (kept for the record, the file
 * too), so the seller editing the listing can't lose the record, and the cover moves on if needed.
 */
function hide_listing_photo(int $listingId, string $file, int $moderatorId): bool
{
    $stmt = db()->prepare('SELECT file, alt_text FROM listing_photos WHERE listing_id = ? AND file = ?');
    $stmt->execute([$listingId, $file]);
    $photo = $stmt->fetch();
    if (!$photo) {
        return false;
    }
    db()->prepare('INSERT INTO hidden_photos (listing_id, file, alt_text, hidden_by) VALUES (?, ?, ?, ?)')
        ->execute([$listingId, $photo['file'], $photo['alt_text'], $moderatorId]);
    $remaining = array_values(array_filter(listing_photos($listingId), static fn (array $p): bool => $p['file'] !== $file));
    save_listing_photos($listingId, array_map(static fn (array $p): array => ['file' => $p['file'], 'alt' => $p['alt_text']], $remaining));
    return true;
}

/** Puts a hidden photo back at the end of the listing's photos. */
function unhide_listing_photo(int $hiddenId): bool
{
    $stmt = db()->prepare('SELECT * FROM hidden_photos WHERE id = ?');
    $stmt->execute([$hiddenId]);
    $photo = $stmt->fetch();
    if (!$photo) {
        return false;
    }
    $photos = array_map(static fn (array $p): array => ['file' => $p['file'], 'alt' => $p['alt_text']], listing_photos((int) $photo['listing_id']));
    $photos[] = ['file' => $photo['file'], 'alt' => $photo['alt_text']];
    save_listing_photos((int) $photo['listing_id'], $photos);
    db()->prepare('DELETE FROM hidden_photos WHERE id = ?')->execute([$hiddenId]);
    return true;
}

function hidden_photos_for(int $listingId): array
{
    $stmt = db()->prepare('SELECT * FROM hidden_photos WHERE listing_id = ? ORDER BY hidden_at');
    $stmt->execute([$listingId]);
    return $stmt->fetchAll();
}
