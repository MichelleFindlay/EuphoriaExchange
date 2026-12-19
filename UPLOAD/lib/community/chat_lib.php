<?php
declare(strict_types=1);

/*
 * Posting to a community chat (Admin → Settings → Community chat): new listings and new
 * events and places can be posted to a Discord channel (through a webhook) and/or a Matrix
 * room (through a bot account's access token), so groups that organise there see them.
 *
 * Posts say what the item is, its category, price or type and a link. They never include the
 * lister's name, photos or area. Posts go through the outbox (see jobs_lib.php), so failed ones
 * are retried while cron is running; without cron they're sent straight away.
 */

/** A Discord webhook address, as Discord shows it under Channel settings → Integrations → Webhooks. */
function chat_discord_url_valid(string $url): bool
{
    return (bool) preg_match('~^https://(?:(?:ptb|canary)\.)?discord(?:app)?\.com/api/webhooks/\d{5,30}/[A-Za-z0-9_\-]{20,200}$~', $url);
}

/** A Matrix homeserver address, e.g. https://matrix.org (no path). */
function chat_matrix_homeserver_valid(string $url): bool
{
    return (bool) preg_match('~^https://[A-Za-z0-9.\-]+(?::\d{1,5})?$~', $url);
}

/** A Matrix room ID, e.g. !AbCdEf123:matrix.org (Room settings → Advanced). Aliases (#room:server) aren't accepted. */
function chat_matrix_room_valid(string $room): bool
{
    return (bool) preg_match('~^![A-Za-z0-9._=\-/+]{1,200}:[A-Za-z0-9.\-]+(?::\d{1,5})?$~', $room);
}

/** The chats set up to post to: ['discord' => [...], 'matrix' => [...]], only those complete. */
function chat_targets(): array
{
    $targets = [];
    $discord = trim(setting('chat_discord_webhook') ?? '');
    if ($discord !== '' && chat_discord_url_valid($discord)) {
        $targets['discord'] = ['url' => $discord];
    }
    $homeserver = trim(setting('chat_matrix_homeserver') ?? '');
    $room = trim(setting('chat_matrix_room') ?? '');
    $token = setting('chat_matrix_token') ?? '';
    if (chat_matrix_homeserver_valid($homeserver) && chat_matrix_room_valid($room) && $token !== '') {
        $targets['matrix'] = ['homeserver' => $homeserver, 'room' => $room, 'token' => $token];
    }
    return $targets;
}

const CHAT_TARGET_NAMES = ['discord' => 'Discord', 'matrix' => 'Matrix'];

/** Whether to post this kind of thing ('listings' or 'events') to the chat. */
function chat_posts_enabled(string $what): bool
{
    return setting('chat_post_' . $what) === '1' && chat_targets() !== [];
}

/** Categories whose listings are never posted (Settings → Community chat). */
function chat_skipped_categories(): array
{
    return array_values(array_filter(explode(',', setting('chat_skip_categories') ?? '')));
}

/** The text posted for a new listing. Nothing about who listed it. */
function chat_listing_text(array $listing): string
{
    $categories = categories();
    $category = $categories[$listing['category']]['name'] ?? '';
    $sub = $categories[$listing['category']]['subs'][$listing['subcategory']]['name'] ?? '';
    $price = match ($listing['kind']) {
        'sell' => money($listing['price_pence'] !== null ? (int) $listing['price_pence'] : null),
        'free' => 'Free',
        'swap' => 'To swap',
        'time' => 'Time-swap',
        'lend' => 'To borrow',
        default => '',
    };
    $parts = array_filter([
        $listing['title'],
        trim($category . ($sub !== '' ? ' › ' . $sub : '')),
        $listing['size'] !== '' ? 'Size ' . $listing['size'] : '',
        $price,
    ], static fn (string $part): bool => $part !== '');
    return 'New listing: ' . implode(' · ', $parts) . "\n" . site_url('listing?id=' . (int) $listing['id']);
}

/** The text posted for a new event or place. */
function chat_meetup_text(array $meetup): string
{
    $when = meetup_when($meetup);
    $parts = array_filter([
        $meetup['name'],
        $when,
        $meetup['location'],
    ], static fn (string $part): bool => trim($part) !== '');
    $label = $meetup['kind'] === 'event' ? 'New event' : 'New meeting place';
    return $label . ': ' . implode(' · ', $parts) . "\n" . site_url('meetups#event-' . (int) $meetup['id']);
}

/**
 * Posts this text to every chat that's set up: queued while cron is running (so failures are
 * retried), otherwise straight away. Returns how many chats it went (or will go) to.
 */
function chat_post(string $text): int
{
    if (function_exists('demo_active') && demo_active()) {
        return 0;
    }
    $count = 0;
    foreach (array_keys(chat_targets()) as $target) {
        // The transaction ID makes a retried Matrix post replace, not repeat, the first attempt.
        $payload = ['target' => $target, 'text' => $text, 'txn' => bin2hex(random_bytes(12))];
        if (should_queue() && queue_job('chat', $payload)) {
            $count++;
            continue;
        }
        try {
            deliver_chat($payload);
            $count++;
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: posting to ' . CHAT_TARGET_NAMES[$target] . ' failed: ' . $ex->getMessage());
        }
    }
    return $count;
}

/** Sends one chat post. Throws RuntimeException with the reason if it failed. */
function deliver_chat(array $payload): void
{
    $target = (string) ($payload['target'] ?? '');
    $settings = chat_targets()[$target] ?? null;
    if ($settings === null) {
        throw new RuntimeException((CHAT_TARGET_NAMES[$target] ?? 'Chat') . ' posting is no longer set up in admin → Settings');
    }
    $text = mb_substr((string) ($payload['text'] ?? ''), 0, 1900);
    if ($target === 'discord') {
        $body = json_encode([
            'content' => $text,
            'allowed_mentions' => ['parse' => []], // a title can never ping @everyone
            'flags' => 4,                          // no link preview: Discord doesn't fetch the page
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        [$status, $reply] = chat_http('POST', $settings['url'], ['Content-Type: application/json'], (string) $body);
    } else {
        $txn = preg_replace('/[^A-Za-z0-9]/', '', (string) ($payload['txn'] ?? '')) ?: bin2hex(random_bytes(12));
        $url = $settings['homeserver'] . '/_matrix/client/v3/rooms/' . rawurlencode($settings['room'])
            . '/send/m.room.message/' . $txn;
        $body = json_encode(['msgtype' => 'm.notice', 'body' => $text],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        [$status, $reply] = chat_http('PUT', $url, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $settings['token'],
        ], (string) $body);
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException(CHAT_TARGET_NAMES[$target] . ' answered ' . ($status ?: 'nothing')
            . ($reply !== '' ? ': ' . mb_strimwidth($reply, 0, 200, '…') : ''));
    }
}

/** A small HTTPS request. Returns [HTTP status (0 if none), start of the reply]. */
function chat_http(string $method, string $url, array $headers, string $body): array
{
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", [...$headers, 'Content-Length: ' . strlen($body), 'Connection: close']),
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => 10,
            'max_redirects' => 0,
            'protocol_version' => 1.1,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $response = @file_get_contents($url, false, $context, 0, 2048);
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match)) {
            $status = (int) $match[1];
        }
    }
    return [$status, $response === false ? '' : trim((string) $response)];
}

/**
 * Posts a listing that has just gone live, once. Skipped while posting listings is off, for
 * skipped categories, and when the lister is taking a break or can't be seen.
 */
function chat_announce_listing(int $listingId): void
{
    try {
        $stmt = db()->prepare(
            "SELECT l.*, u.is_banned AS owner_banned, u.listings_paused_at AS owner_paused, u.approval AS owner_approval
             FROM listings l JOIN users u ON u.id = l.user_id
             WHERE l.id = ? AND l.status = 'active' AND l.chat_posted = 0"
        );
        $stmt->execute([$listingId]);
        $listing = $stmt->fetch();
        if (!$listing) {
            return; // not live yet, or already dealt with
        }
        $mark = db()->prepare('UPDATE listings SET chat_posted = 1 WHERE id = ? AND chat_posted = 0');
        if (!chat_posts_enabled('listings') || in_array($listing['category'], chat_skipped_categories(), true)
            || in_array($listing['category'], disabled_categories(), true)
            || in_array($listing['category'] . '/' . $listing['subcategory'], disabled_subcategories(), true)
            || $listing['owner_banned'] || $listing['owner_paused'] !== null || $listing['owner_approval'] !== 'approved') {
            // Only posted when it first goes live and others can see it, never later on (say, when
            // posting is switched on, or the lister comes back from a break, and it's edited).
            $mark->execute([$listingId]);
            return;
        }
        // Marked first, so two saves at once can't post it twice.
        $mark->execute([$listingId]);
        if ($mark->rowCount() === 1) {
            chat_post(chat_listing_text($listing));
        }
    } catch (Throwable $ex) {
        // Never stop a listing being saved because the chat couldn't be reached.
        error_log('Euphoria Exchange: could not post listing ' . $listingId . ' to the community chat: ' . $ex->getMessage());
    }
}

/** Posts a new event or place. */
function chat_announce_meetup(int $meetupId): void
{
    try {
        if (!chat_posts_enabled('events')) {
            return;
        }
        $stmt = db()->prepare('SELECT * FROM meetups WHERE id = ? AND active = 1');
        $stmt->execute([$meetupId]);
        if ($meetup = $stmt->fetch()) {
            chat_post(chat_meetup_text($meetup));
        }
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: could not post event ' . $meetupId . ' to the community chat: ' . $ex->getMessage());
    }
}
