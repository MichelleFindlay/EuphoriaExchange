<?php
declare(strict_types=1);

/*
 * Posting to a community chat (Admin → Settings → Community chat): new listings and new
 * events and places can be posted to a Discord channel (through a webhook) and/or a Matrix
 * room (through a bot account's access token), so groups that organise there see them.
 *
 * Posts are cards (a Discord embed, Matrix formatted text): what the item is, its price or
 * type, category, size, condition and brand, and a link. They never include the lister's name or
 * area. The cover photo goes with them only when an admin ticks *Include the cover photo*
 * (chat_post_photos). Posts go through the outbox (see jobs_lib.php), so failed ones are retried
 * while cron is running; without cron they're sent straight away.
 *
 * Discord's ID for each listing post is kept (chat_posts), so the post can follow its listing:
 * chat_posts_sync() marks it reserved or gone, or deletes it, whenever the two no longer match.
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

/** Embed colours, by what's posted (Discord shows a stripe of it down the card's side). */
const CHAT_COLOURS = [
    'sell' => 0xD6336C, 'free' => 0x2B8A3E, 'swap' => 0x1C7ED6, 'time' => 0xF08C00, 'lend' => 0x0C8599,
    'event' => 0x7048E8, 'place' => 0x7048E8, 'test' => 0x868E96,
    'reserved' => 0xFAB005, 'gone' => 0x868E96, 'away' => 0x868E96,
];

/** How a listing's Discord post is marked once the listing isn't simply live (chat_posts.state). */
const CHAT_STATE_LABELS = ['reserved' => 'Reserved', 'gone' => 'Gone', 'away' => 'Not available right now'];

const CHAT_SYNC_BATCH = 20; // most Discord posts changed per run

/** A listing's price or terms as plain text: "£12", "Free", "Swap for: a skirt", "Free lift". */
function chat_listing_price(array $listing): string
{
    $listing += ['swap_for' => '', 'loan_max_days' => null, 'lendable' => 0, 'price_pence' => null];
    return html_entity_decode(strip_tags(listing_price_label($listing)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * What's posted about a new listing, as a card: its title, price, category, size, condition and
 * brand, and a link. Nothing about who listed it or where. Each target turns the card into its
 * own format (chat_discord_message(), chat_matrix_html(), chat_card_text()).
 */
function chat_listing_card(array $listing, ?string $url = null): array
{
    $categories = categories();
    $category = $categories[$listing['category']]['name'] ?? '';
    $sub = $categories[$listing['category']]['subs'][$listing['subcategory']]['name'] ?? '';
    $details = json_decode((string) ($listing['details'] ?? ''), true);
    $brand = is_array($details) && is_string($details['brand'] ?? null) ? trim($details['brand']) : '';
    $price = chat_listing_price($listing);
    $fields = array_filter([
        ($listing['kind'] === 'sell' && $price !== 'Free lift' ? 'Price' : 'Type') => $price,
        'Category' => trim($category . ($sub !== '' ? ' › ' . $sub : '')),
        'Size' => trim((string) ($listing['size'] ?? '')),
        'Condition' => CONDITIONS_SHORT[(string) ($listing['item_condition'] ?? '')] ?? '',
        'Brand' => $brand,
    ], static fn (string $value): bool => $value !== '');
    return [
        'label' => 'New listing',
        'title' => (string) $listing['title'],
        'url' => $url ?? site_url('listing?id=' . (int) $listing['id']),
        'fields' => $fields,
        'description' => '',
        'colour' => (string) $listing['kind'],
        'listing_id' => (int) $listing['id'],
    ];
}

/** What's posted about a new event or place: when, where and the start of its description. */
function chat_meetup_card(array $meetup): array
{
    $fields = array_filter([
        'When' => trim(meetup_when($meetup)),
        'Where' => trim((string) $meetup['location']),
    ], static fn (string $value): bool => $value !== '');
    return [
        'label' => $meetup['kind'] === 'event' ? 'New event' : 'New meeting place',
        'title' => (string) $meetup['name'],
        'url' => site_url('meetups#event-' . (int) $meetup['id']),
        'fields' => $fields,
        'description' => mb_strimwidth(trim((string) ($meetup['description'] ?? '')), 0, 300, '…'),
        'colour' => $meetup['kind'] === 'event' ? 'event' : 'place',
        'listing_id' => 0,
    ];
}

/** The test message from Settings → Community chat. */
function chat_test_card(): array
{
    return [
        'label' => 'Test message',
        'title' => site_name(),
        'url' => site_url(),
        'fields' => [],
        'description' => 'New listings and events will appear here like this.',
        'colour' => 'test',
        'listing_id' => 0,
    ];
}

/** A card read back from the outbox, with every part the type it should be. */
function chat_card_clean(array $card): array
{
    $fields = [];
    foreach (is_array($card['fields'] ?? null) ? $card['fields'] : [] as $name => $value) {
        if (is_string($name) && is_scalar($value) && trim((string) $value) !== '') {
            $fields[$name] = (string) $value;
        }
    }
    $text = static fn (string $key): string => is_scalar($card[$key] ?? null) ? (string) $card[$key] : '';
    return [
        'label' => $text('label'),
        'title' => $text('title'),
        'url' => $text('url'),
        'fields' => $fields,
        'description' => $text('description'),
        'colour' => $text('colour'),
        'listing_id' => (int) $text('listing_id'),
    ];
}

/** A card as plain text: "New listing: Boots · £12 · Shoes · Size UK 7", the description, then the link. */
function chat_card_text(array $card): string
{
    $details = [];
    foreach ($card['fields'] as $name => $value) {
        $details[] = $name === 'Size' || $name === 'Brand' ? $name . ' ' . $value : $value;
    }
    $text = $card['label'] . ': ' . implode(' · ', [$card['title'], ...$details]);
    if ($card['description'] !== '') {
        $text .= "\n" . $card['description'];
    }
    return mb_strimwidth($text, 0, 1900 - mb_strlen($card['url']) - 1, '…') . "\n" . $card['url'];
}

/** The line above a Discord card, which is what phone alerts show: "**New listing:** Boots · £12 · UK 7". */
function chat_discord_headline(array $card): string
{
    $parts = [];
    foreach ([$card['title'], $card['fields']['Price'] ?? $card['fields']['Type'] ?? '', chat_size_text($card), $card['fields']['When'] ?? ''] as $part) {
        $part = trim((string) preg_replace('/\s+/u', ' ', $part));
        if ($part !== '') {
            $parts[] = discord_escape(mb_strimwidth($part, 0, 150, '…'));
        }
    }
    return '**' . discord_escape($card['label']) . ':** ' . implode(' · ', $parts);
}

/** A card's size, with "Size" before it when it's only a number: "UK 7", "Size 12". */
function chat_size_text(array $card): string
{
    $size = $card['fields']['Size'] ?? '';
    return preg_match('/^\d/', $size) ? 'Size ' . $size : $size;
}

/** A listing's details as two lines for Discord: "**£12** · UK 7 · Good condition · Levi's", then its category. */
function chat_discord_details(array $card): string
{
    $fields = $card['fields'];
    $condition = $fields['Condition'] ?? '';
    if (in_array($condition, [CONDITIONS_SHORT['good'], CONDITIONS_SHORT['fair']], true)) {
        $condition .= ' condition'; // "Good" alone doesn't say what's good
    }
    $short = static fn (string $text): string => discord_escape(mb_strimwidth($text, 0, 300, '…'));
    $price = $short($fields['Price'] ?? $fields['Type'] ?? '');
    $details = array_filter([
        $price !== '' ? '**' . $price . '**' : '',
        $short(chat_size_text($card)),
        $short($condition),
        $short($fields['Brand'] ?? ''),
    ], static fn (string $part): bool => $part !== '');
    return trim(implode(' · ', $details) . "\n" . $short($fields['Category'] ?? ''));
}

/**
 * A card as a Discord message: a short line (what shows in notifications) and an embed with the
 * title linked to the site, the details (two lines for a listing, fields for an event or place),
 * and the photo if one is attached.
 * Discord's formatting characters are escaped, so titles show as typed, and nobody is ever pinged.
 */
function chat_discord_message(array $card, string $siteName, ?array $photo = null, string $state = 'live'): array
{
    $mark = CHAT_STATE_LABELS[$state] ?? '';
    if ($state === 'gone' || $state === 'away') {
        // Only what it was: no details, link or photo ('attachments' => [] takes the photo off the post).
        return [
            'content' => '**' . $mark . ':** ' . discord_escape(mb_strimwidth($card['title'], 0, 150, '…')),
            'embeds' => [[
                'title' => mb_strimwidth(discord_escape($card['title']), 0, 256, '…'),
                'description' => $state === 'gone' ? 'This one has gone.' : 'This isn\'t available at the moment.',
                'color' => CHAT_COLOURS[$state],
                'footer' => ['text' => mb_strimwidth($siteName, 0, 100, '…')],
            ]],
            'attachments' => [],
            'allowed_mentions' => ['parse' => []],
        ];
    }
    if ($mark !== '') {
        $card['label'] = $mark;
        $card['colour'] = $state;
    }
    $embed = [
        'title' => mb_strimwidth(discord_escape($card['title']), 0, 256, '…'),
        'url' => $card['url'],
        'color' => CHAT_COLOURS[$card['colour']] ?? CHAT_COLOURS['test'],
        'footer' => ['text' => mb_strimwidth($siteName, 0, 100, '…')],
    ];
    if ($card['description'] !== '') {
        $embed['description'] = mb_strimwidth(discord_escape($card['description']), 0, 1000, '…');
    }
    $isListing = $card['listing_id'] > 0;
    if ($isListing) {
        $embed['description'] = trim(($mark !== '' ? '**' . $mark . "**\n" : '') . chat_discord_details($card) . "\n" . ($embed['description'] ?? ''));
    }
    foreach ($isListing ? [] : array_slice($card['fields'], 0, 10, true) as $name => $value) {
        $embed['fields'][] = ['name' => mb_strimwidth($name, 0, 100, '…'), 'value' => mb_strimwidth(discord_escape($value), 0, 500, '…'), 'inline' => true];
    }
    $message = [
        'content' => chat_discord_headline($card),
        'embeds' => [$embed],
        'allowed_mentions' => ['parse' => []], // a title can never ping @everyone
    ];
    if ($photo !== null) {
        $embed['image'] = ['url' => 'attachment://' . $photo['filename']];
        $message['embeds'] = [$embed];
        $message['attachments'] = [['id' => 0, 'filename' => $photo['filename'], 'description' => mb_substr($photo['alt'], 0, 1000)]];
    }
    return $message;
}

/** A card as Matrix HTML (formatted_body): the label in bold, the title linked, a line per detail. */
function chat_matrix_html(array $card): string
{
    $h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $html = '<strong>' . $h($card['label']) . ':</strong> <a href="' . $h($card['url']) . '">' . $h($card['title']) . '</a>';
    foreach ($card['fields'] as $name => $value) {
        $html .= '<br><em>' . $h($name) . ':</em> ' . $h($value);
    }
    if ($card['description'] !== '') {
        $html .= '<br>' . nl2br($h($card['description']), false);
    }
    return $html;
}

/**
 * The cover photo to send with a listing's post, or null. Only when an admin has ticked
 * *Include the cover photo*, and only while the listing is still live and its lister can be seen,
 * checked as it's sent (a queued post whose listing was taken down since goes without it).
 */
function chat_listing_photo(int $listingId): ?array
{
    if ($listingId <= 0 || setting('chat_post_photos') !== '1') {
        return null;
    }
    try {
        $stmt = db()->prepare(
            "SELECT l.photo, l.title, l.paused_at, u.is_banned, u.listings_paused_at, u.approval
             FROM listings l JOIN users u ON u.id = l.user_id WHERE l.id = ? AND l.status = 'active'"
        );
        $stmt->execute([$listingId]);
        $row = $stmt->fetch();
        if (!$row || empty($row['photo']) || $row['is_banned'] || $row['listings_paused_at'] !== null
            || $row['approval'] !== 'approved' || ($row['paused_at'] ?? null) !== null) {
            return null;
        }
        $alt = db()->prepare('SELECT alt_text FROM listing_photos WHERE listing_id = ? AND file = ? LIMIT 1');
        $alt->execute([$listingId, $row['photo']]);
        $description = trim((string) $alt->fetchColumn());
        $photo = discord_image_file((string) $row['photo'], 'medium', $description !== '' ? $description : 'Photo of ' . $row['title']);
        if ($photo === null) {
            error_log('Euphoria Exchange: the photo for listing ' . $listingId . ' could not be used, so its chat post goes without it');
        }
        return $photo;
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: the photo for listing ' . $listingId . ' could not be added to its chat post: ' . $ex->getMessage());
        return null;
    }
}

/**
 * Posts this card to every chat that's set up: queued while cron is running (so failures are
 * retried), otherwise straight away. Returns how many chats it went (or will go) to.
 */
function chat_post(array $card): int
{
    if (function_exists('demo_active') && demo_active()) {
        return 0;
    }
    $count = 0;
    foreach (array_keys(chat_targets()) as $target) {
        // The transaction ID makes a retried Matrix post replace, not repeat, the first attempt.
        // The text is kept too, for anything that reads the outbox.
        $payload = ['target' => $target, 'card' => $card, 'text' => chat_card_text($card), 'txn' => bin2hex(random_bytes(12))];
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

/**
 * Sends one chat post. Throws RuntimeException with the reason if it failed. Posts queued before
 * cards existed have only text, and are sent as plain text as before.
 */
function deliver_chat(array $payload): void
{
    $target = (string) ($payload['target'] ?? '');
    $settings = chat_targets()[$target] ?? null;
    if ($settings === null) {
        throw new RuntimeException((CHAT_TARGET_NAMES[$target] ?? 'Chat') . ' posting is no longer set up in admin → Settings');
    }
    $card = is_array($payload['card'] ?? null) ? chat_card_clean($payload['card']) : null;
    $text = $card !== null ? chat_card_text($card) : mb_substr((string) ($payload['text'] ?? ''), 0, 1900);
    $photo = $card !== null ? chat_listing_photo($card['listing_id']) : null;
    $json = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    if ($target === 'discord') {
        $message = $card !== null ? chat_discord_message($card, site_name(), $photo) : [
            'content' => $text,
            'allowed_mentions' => ['parse' => []],
            'flags' => 4, // no link preview: Discord doesn't fetch the page
        ];
        // wait=true: Discord answers with the message it made, so its ID can be kept.
        [$status, $reply] = chat_discord_send('POST', $settings['url'] . '?wait=true', $message, $photo,
            $photo !== null ? chat_discord_message($card, site_name()) : null);
        chat_check_reply($target, $status, $reply);
        if ($card !== null && $card['listing_id'] > 0) {
            chat_remember_post($card, $settings['url'], $reply);
        }
        return;
    }
    $txn = preg_replace('/[^A-Za-z0-9]/', '', (string) ($payload['txn'] ?? '')) ?: bin2hex(random_bytes(12));
    $auth = 'Authorization: Bearer ' . $settings['token'];
    $room = $settings['homeserver'] . '/_matrix/client/v3/rooms/' . rawurlencode($settings['room']) . '/send/m.room.message/';
    $event = ['msgtype' => 'm.notice', 'body' => $text];
    if ($card !== null) {
        $event += ['format' => 'org.matrix.custom.html', 'formatted_body' => chat_matrix_html($card)];
    }
    [$status, $reply] = chat_http('PUT', $room . $txn, ['Content-Type: application/json', $auth], (string) json_encode($event, $json));
    chat_check_reply($target, $status, $reply);
    if ($photo === null) {
        return;
    }
    // The photo follows as an image in the room: uploaded to the homeserver, then posted.
    [$status, $reply] = chat_http('POST', $settings['homeserver'] . '/_matrix/media/v3/upload?filename=' . rawurlencode($photo['filename']),
        ['Content-Type: ' . $photo['type'], $auth], $photo['data']);
    chat_check_reply($target, $status, $reply);
    $uploaded = json_decode($reply, true);
    $uri = is_array($uploaded) ? ($uploaded['content_uri'] ?? '') : '';
    if (!is_string($uri) || !str_starts_with($uri, 'mxc://')) {
        throw new RuntimeException('Matrix didn\'t say where it stored the photo');
    }
    $image = [
        'msgtype' => 'm.image',
        'body' => $photo['alt'],
        'url' => $uri,
        'info' => ['mimetype' => $photo['type'], 'w' => $photo['width'], 'h' => $photo['height'], 'size' => strlen($photo['data'])],
    ];
    [$status, $reply] = chat_http('PUT', $room . $txn . 'p', ['Content-Type: application/json', $auth], (string) json_encode($image, $json));
    chat_check_reply($target, $status, $reply);
}

/** Throws RuntimeException with the chat's answer unless it said yes. */
function chat_check_reply(string $target, int $status, string $reply): void
{
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException(CHAT_TARGET_NAMES[$target] . ' answered ' . ($status ?: 'nothing')
            . ($reply !== '' ? ': ' . mb_strimwidth($reply, 0, 200, '…') : ''));
    }
}

/**
 * Sends or edits a Discord message, with its photo if there is one. If Discord refuses the photo,
 * $withoutPhoto is sent instead. Returns [HTTP status, reply].
 */
function chat_discord_send(string $method, string $url, array $message, ?array $photo = null, ?array $withoutPhoto = null): array
{
    $json = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    [$type, $body] = $photo !== null ? discord_multipart($message, $photo) : ['application/json', (string) json_encode($message, $json)];
    [$status, $reply] = chat_http($method, $url, ['Content-Type: ' . $type], $body, 65536);
    if (($status === 400 || $status === 413) && $photo !== null && $withoutPhoto !== null) {
        error_log('Euphoria Exchange: Discord refused a listing photo (' . $status . '), so its post goes without it: ' . mb_strimwidth($reply, 0, 200, '…'));
        [$status, $reply] = chat_http($method, $url, ['Content-Type: application/json'], (string) json_encode($withoutPhoto, $json), 65536);
    }
    return [$status, $reply];
}

/** The webhook's own ID, from its address: only the webhook that posted a message can change it. */
function chat_webhook_id(string $url): string
{
    return preg_match('~/api/webhooks/(\d{5,30})/~', $url, $match) ? $match[1] : '';
}

/** Keeps Discord's ID for a listing's post. Never throws: the post is out, and a retry would repeat it. */
function chat_remember_post(array $card, string $webhookUrl, string $reply): void
{
    try {
        $made = json_decode($reply, true);
        $messageId = is_array($made) && is_string($made['id'] ?? null) ? $made['id'] : '';
        if (!preg_match('/^\d{5,30}$/', $messageId)) {
            throw new RuntimeException('Discord didn\'t say which message it made');
        }
        db()->prepare('INSERT INTO chat_posts (listing_id, webhook_id, message_id, card) VALUES (?, ?, ?, ?)')
            ->execute([$card['listing_id'], chat_webhook_id($webhookUrl), $messageId,
                json_encode($card, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: the Discord post for listing ' . $card['listing_id'] . ' can\'t be updated later: ' . $ex->getMessage());
    }
}

/**
 * Posts by this webhook that no longer match their listing, oldest first. Each has wanted_state:
 *   live, reserved  the listing is up (and maybe held for someone)
 *   gone            sold, swapped or given away
 *   away            hidden but may come back: a break, waiting for review, not confirmed lately, or just
 *                   removed while "Undo" still works
 *   deleted         taken down or refused, or its lister was banned, refused or has deleted their account
 */
function chat_posts_due(string $webhookId, int $limit = CHAT_SYNC_BATCH): array
{
    $stmt = db()->prepare(
        "SELECT l.*, p.id AS post_id, p.message_id, p.card AS post_card, p.state AS post_state, p.attempts AS post_attempts,
            CASE
                WHEN l.id IS NULL OR u.is_banned = 1 OR u.approval = 'rejected' OR l.status = 'rejected' THEN 'deleted'
                WHEN l.status = 'removed' THEN IF(l.removed_from IS NOT NULL
                    AND l.removed_at > UTC_TIMESTAMP() - INTERVAL " . undo_seconds() . " SECOND, 'away', 'deleted')
                WHEN l.status = 'done' THEN 'gone'
                WHEN l.status <> 'active' OR l.paused_at IS NOT NULL OR u.listings_paused_at IS NOT NULL OR u.approval <> 'approved' THEN 'away'
                WHEN l.reserved = 1 THEN 'reserved'
                ELSE 'live'
            END AS wanted_state
         FROM chat_posts p LEFT JOIN listings l ON l.id = p.listing_id LEFT JOIN users u ON u.id = l.user_id
         WHERE p.webhook_id = ? AND (p.run_after IS NULL OR p.run_after <= UTC_TIMESTAMP())
         HAVING wanted_state <> post_state ORDER BY post_id LIMIT " . max(1, $limit)
    );
    $stmt->execute([$webhookId]);
    return $stmt->fetchAll();
}

/**
 * Brings Discord posts in line with their listings, until the batch or time runs out. Comparing them
 * here, not where listings change, catches everything: reservations that lapse, bans, deleted
 * accounts. One that fails is tried again later, waiting longer each time. Returns how many changed.
 */
function chat_posts_sync(float $deadline): int
{
    $url = chat_targets()['discord']['url'] ?? '';
    if ($url === '' || (function_exists('demo_active') && demo_active())) {
        return 0;
    }
    $changed = 0;
    foreach (chat_posts_due(chat_webhook_id($url)) as $row) {
        if (microtime(true) > $deadline) {
            break;
        }
        $state = (string) $row['wanted_state'];
        $messageUrl = $url . '/messages/' . $row['message_id'];
        $stored = json_decode((string) $row['post_card'], true);
        $card = chat_card_clean(is_array($stored) ? $stored : []);
        if ($state === 'deleted') {
            [$status, $reply] = chat_http('DELETE', $messageUrl, [], '');
        } else {
            $photo = null;
            if ($state === 'live' || $state === 'reserved') {
                // As it is now (the price may have changed). Otherwise the card as posted is used, so
                // an edit still waiting for review never shows.
                $card = chat_listing_card($row);
                $photo = chat_listing_photo((int) $row['id']);
            }
            $plain = ['attachments' => []] + chat_discord_message($card, site_name(), null, $state);
            [$status, $reply] = chat_discord_send('PATCH', $messageUrl,
                $photo !== null ? chat_discord_message($card, site_name(), $photo, $state) : $plain, $photo, $plain);
        }
        $answer = json_decode($reply, true);
        $code = is_array($answer) ? (int) ($answer['code'] ?? 0) : 0;
        if (($status >= 200 && $status < 300 && $state === 'deleted') || ($status === 404 && $code === 10008)) { // 10008: already deleted in Discord
            db()->prepare('DELETE FROM chat_posts WHERE id = ?')->execute([$row['post_id']]);
            $changed++;
            continue;
        }
        if ($status >= 200 && $status < 300) {
            db()->prepare('UPDATE chat_posts SET state = ?, card = ?, attempts = 0, run_after = NULL WHERE id = ?')
                ->execute([$state, json_encode($card, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $row['post_id']]);
            $changed++;
            continue;
        }
        if ($status === 429) {
            break; // too many at once: the rest wait for the next run
        }
        $attempts = min(20, (int) $row['post_attempts'] + 1);
        db()->prepare('UPDATE chat_posts SET attempts = ?, run_after = UTC_TIMESTAMP() + INTERVAL ? MINUTE WHERE id = ?')
            ->execute([$attempts, min(1440, 2 ** $attempts), $row['post_id']]); // 2, 4, 8… minutes, up to a day
        error_log('Euphoria Exchange: the Discord post for listing ' . ($card['listing_id'] ?: '?') . ' could not be changed to ' . $state
            . ' (Discord answered ' . ($status ?: 'nothing') . '): ' . mb_strimwidth($reply, 0, 200, '…'));
        if ($status === 0 || $status >= 500 || $status === 401 || $code === 10015) {
            break; // Discord is down, or the webhook has gone: no use trying the others now
        }
    }
    return $changed;
}

/** Without cron, posts are brought up to date after each form submission, once the page has been sent. */
function chat_posts_sync_after_request(): void
{
    try {
        if (in_cron() || cron_running() || !isset(chat_targets()['discord'])) {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        chat_posts_sync(microtime(true) + 5);
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: updating Discord posts failed: ' . $ex->getMessage());
    }
}

/** A small HTTPS request. Returns [HTTP status (0 if none), start of the reply]. */
function chat_http(string $method, string $url, array $headers, string $body, int $replyBytes = 2048): array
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
    $response = @file_get_contents($url, false, $context, 0, $replyBytes);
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
            chat_post(chat_listing_card($listing));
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
            chat_post(chat_meetup_card($meetup));
        }
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: could not post event ' . $meetupId . ' to the community chat: ' . $ex->getMessage());
    }
}
