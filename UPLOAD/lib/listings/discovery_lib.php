<?php
declare(strict_types=1);

/*
 * Helping people find things: search suggestions, "More like this", recently viewed,
 * price-drop alerts on favourites, and the simple view counts sellers see on My Listings.
 * Everything here uses browse_visible_where(), so nothing shows up that Browse would hide.
 */

/** Search suggestions: shortest search that asks, and how many of each kind come back. */
const SUGGEST_QUERY_MIN = 2;
const SUGGEST_CATEGORY_LIMIT = 3;
const SUGGEST_BRAND_LIMIT = 4;
const SUGGEST_TITLE_LIMIT = 5;
/** How many listings "More like this" and "Recently viewed" show. */
const SIMILAR_LISTING_LIMIT = 6;
const RECENTLY_VIEWED_LIMIT = 12;
/** How many listings a session remembers having counted a view for (so refreshing doesn't count). */
const VIEWED_SESSION_LIMIT = 300;

/**
 * Suggestions for a search box as someone types: matching categories and brands (with how many
 * listings each would find, the same counts as the filter lists) and matching listing titles.
 * Returns a list of ['type' => category|brand|listing, 'label', 'hint', 'count' (or null), 'url'].
 */
function search_suggestions(string $query, ?array $viewer): array
{
    $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
    if (mb_strlen($query) < SUGGEST_QUERY_MIN) {
        return [];
    }
    [$visibleWhere, $visibleParams] = browse_visible_where($viewer);
    $from = 'FROM listings l JOIN users u ON u.id = l.user_id WHERE ' . implode(' AND ', $visibleWhere);
    $like = '%' . like_escape($query) . '%';
    $suggestions = [];

    // Categories and subcategories whose name matches, with their listing counts.
    $stmt = db()->prepare("SELECT l.category, l.subcategory, COUNT(*) AS n $from GROUP BY l.category, l.subcategory");
    $stmt->execute($visibleParams);
    $catCounts = [];
    $subCounts = [];
    foreach ($stmt->fetchAll() as $row) {
        $catCounts[$row['category']] = ($catCounts[$row['category']] ?? 0) + (int) $row['n'];
        $subCounts[$row['category'] . '/' . $row['subcategory']] = (int) $row['n'];
    }
    $categories = [];
    foreach (enabled_categories() as $slug => $category) {
        if (mb_stripos($category['name'], $query) !== false && ($catCounts[$slug] ?? 0) > 0) {
            $categories[] = ['type' => 'category', 'label' => $category['name'], 'hint' => 'Category',
                'count' => $catCounts[$slug], 'url' => './?' . http_build_query(['cat' => $slug])];
        }
        foreach ($category['subs'] as $subSlug => $sub) {
            $n = $subCounts[$slug . '/' . $subSlug] ?? 0;
            if ($n > 0 && mb_stripos($sub['name'], $query) !== false) {
                $categories[] = ['type' => 'category', 'label' => $sub['name'], 'hint' => 'in ' . $category['name'],
                    'count' => $n, 'url' => './?' . http_build_query(['cat' => $slug, 'sub' => $subSlug])];
            }
        }
    }
    usort($categories, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
    array_push($suggestions, ...array_slice($categories, 0, SUGGEST_CATEGORY_LIMIT));

    // Brands in use that contain what's typed, counted the same way as the Brand filter list.
    $stmt = db()->prepare("SELECT l.details $from AND l.details LIKE ? ORDER BY l.created_at DESC LIMIT " . BROWSE_FACET_ROW_LIMIT);
    $stmt->execute([...$visibleParams, $like]);
    $brands = array_filter(browse_facet_counts($stmt->fetchAll(), [])['brand'],
        static fn (array $item): bool => mb_stripos($item['label'], $query) !== false);
    foreach (array_slice(array_values($brands), 0, SUGGEST_BRAND_LIMIT) as $brand) {
        $suggestions[] = ['type' => 'brand', 'label' => $brand['label'], 'hint' => 'Brand', 'count' => $brand['count'],
            'url' => './?' . http_build_query(['brand' => $brand['value']])];
    }

    // Listings whose title matches, newest first.
    $stmt = db()->prepare("SELECT l.id, l.title $from AND l.title LIKE ? ORDER BY l.created_at DESC LIMIT " . SUGGEST_TITLE_LIMIT);
    $stmt->execute([...$visibleParams, $like]);
    foreach ($stmt->fetchAll() as $row) {
        $suggestions[] = ['type' => 'listing', 'label' => (string) $row['title'], 'hint' => 'Listing', 'count' => null,
            'url' => 'listing?id=' . (int) $row['id']];
    }
    return $suggestions;
}

/** A listing's brand (the first brand-like detail it has), or ''. */
function listing_brand(array $listing): string
{
    try {
        $details = listing_detail_values($listing);
    } catch (JsonException) {
        return '';
    }
    foreach (BRAND_DETAIL_KEYS as $key) {
        if (trim($details[$key] ?? '') !== '') {
            return trim($details[$key]);
        }
    }
    return '';
}

/**
 * "More like this": other listings in the same subcategory, those with the same brand or size
 * first, then the newest. Only listings the viewer could find by browsing.
 */
function similar_listings(array $listing, ?array $viewer, int $limit = SIMILAR_LISTING_LIMIT): array
{
    [$where, $params] = browse_visible_where($viewer);
    $where[] = 'l.category = ?';
    $where[] = 'l.subcategory = ?';
    $where[] = 'l.id <> ?';
    array_push($params, $listing['category'], $listing['subcategory'], (int) $listing['id']);

    $score = [];
    $scoreParams = [];
    $brand = listing_brand($listing);
    if ($brand !== '') {
        $score[] = '(' . implode(' OR ', array_map(
            static fn (string $k): string => "JSON_UNQUOTE(JSON_EXTRACT(l.details, '$.{$k}')) = ?",
            BRAND_DETAIL_KEYS
        )) . ')';
        array_push($scoreParams, ...array_fill(0, count(BRAND_DETAIL_KEYS), $brand));
    }
    $size = trim((string) ($listing['size'] ?? ''));
    if ($size !== '') {
        $score[] = 'l.size = ?';
        $scoreParams[] = $size;
    }
    $order = $score ? '(' . implode(') + (', array_map(static fn (string $s): string => "COALESCE($s, 0)", $score)) . ') DESC, ' : '';
    try {
        $stmt = db()->prepare('SELECT l.* FROM listings l JOIN users u ON u.id = l.user_id WHERE ' . implode(' AND ', $where)
            . " ORDER BY {$order}l.created_at DESC LIMIT " . max(1, $limit));
        $stmt->execute([...$params, ...$scoreParams]);
        return $stmt->fetchAll();
    } catch (PDOException $ex) {
        error_log('Euphoria Exchange: could not load similar listings: ' . $ex->getMessage());
        return [];
    }
}

/**
 * The listings for "Recently viewed", in the order given (most recent first), keeping only
 * ones the viewer could still find by browsing. The ids come from the visitor's own browser.
 */
function recently_viewed_listings(array $ids, ?array $viewer): array
{
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0))), 0, RECENTLY_VIEWED_LIMIT);
    if (!$ids) {
        return [];
    }
    [$where, $params] = browse_visible_where($viewer);
    $where[] = 'l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    array_push($params, ...$ids);
    $stmt = db()->prepare('SELECT l.* FROM listings l JOIN users u ON u.id = l.user_id WHERE ' . implode(' AND ', $where));
    $stmt->execute($params);
    $byId = [];
    foreach ($stmt->fetchAll() as $row) {
        $byId[(int) $row['id']] = $row;
    }
    return array_values(array_filter(array_map(static fn (int $id): ?array => $byId[$id] ?? null, $ids)));
}

/** True for user agents that are search engines, link previews and other robots. */
function is_robot_user_agent(string $agent): bool
{
    return $agent === '' || (bool) preg_match('/bot|crawl|spider|slurp|preview|fetch|monitor|curl|wget|python|headless/i', $agent);
}

/**
 * Counts a view of a listing for its seller's stats: once per visitor session, never the
 * seller's own views or robots. Only the total is kept, not who looked.
 */
function record_listing_view(array $listing, ?array $viewer): void
{
    if (($viewer && (int) $viewer['id'] === (int) $listing['user_id']) || $listing['status'] !== 'active'
        || is_robot_user_agent((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')) || session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $id = (int) $listing['id'];
    $seen = is_array($_SESSION['viewed_listings'] ?? null) ? $_SESSION['viewed_listings'] : [];
    if (in_array($id, $seen, true)) {
        return;
    }
    $seen[] = $id;
    $_SESSION['viewed_listings'] = array_slice($seen, -VIEWED_SESSION_LIMIT);
    try {
        db()->prepare('UPDATE listings SET view_count = view_count + 1 WHERE id = ?')->execute([$id]);
    } catch (PDOException $ex) {
        error_log('Euphoria Exchange: could not count a listing view: ' . $ex->getMessage());
    }
    if (function_exists('record_listing_view_day')) {
        record_listing_view_day($id); // "views this week" for the lister's insights
    }
}

/** True when a save turns a listing for sale into a cheaper one (the case for a price-drop alert). */
function is_price_drop(array $before, array $after): bool
{
    return ($before['kind'] ?? '') === 'sell' && ($after['kind'] ?? '') === 'sell'
        && ($before['price_pence'] ?? null) !== null && ($after['price_pence'] ?? null) !== null
        && (int) $after['price_pence'] < (int) $before['price_pence'];
}

/* ---------- Price history ("was £12, now £8") ---------- */

const PRICE_DROP_SHOW_DAYS = 30; // how long "was £12" shows after a price drop

/**
 * The price history to save with an edit: [was_price_pence, price_dropped_at]. A drop remembers
 * the price before it (or the first, higher price, through several drops in a row); going back
 * up to that price or more, or no longer selling, clears it. Drafts have no history.
 * $now is the current UTC time ('Y-m-d H:i:s'), so tests can fix it.
 */
function price_history_after(array $before, array $after, ?string $now = null): array
{
    $now ??= gmdate('Y-m-d H:i:s');
    if (($before['status'] ?? '') === 'draft' || ($after['kind'] ?? '') !== 'sell' || ($after['price_pence'] ?? null) === null) {
        return [null, null];
    }
    $oldWas = listing_was_price($before, $now);
    if (is_price_drop($before, $after)) {
        $was = max((int) $before['price_pence'], (int) ($oldWas ?? 0));
        return [$was, $now];
    }
    if ($oldWas !== null && (int) $after['price_pence'] < $oldWas) {
        return [$oldWas, $before['price_dropped_at']]; // unchanged (or up a little): keep showing the drop
    }
    return [null, null];
}

/** The price before a recent drop, in pence, while it's worth showing ("was £12"); otherwise null. */
function listing_was_price(array $l, ?string $now = null): ?int
{
    $was = $l['was_price_pence'] ?? null;
    $at = $l['price_dropped_at'] ?? null;
    if (($l['kind'] ?? '') !== 'sell' || $was === null || $at === null || ($l['price_pence'] ?? null) === null
        || (int) $was <= (int) $l['price_pence']) {
        return null;
    }
    $age = strtotime(($now ?? gmdate('Y-m-d H:i:s')) . ' UTC') - strtotime($at . ' UTC');
    return $age >= 0 && $age <= PRICE_DROP_SHOW_DAYS * 86400 ? (int) $was : null;
}

/** " was £12" after a price, for a listing that's recently gone down (already escaped), or ''. */
function listing_was_price_html(array $l, string $class = 'was-price'): string
{
    $was = listing_was_price($l);
    if ($was === null) {
        return '';
    }
    $when = !empty($l['price_dropped_at']) ? ' on ' . (new DateTimeImmutable((string) $l['price_dropped_at'], new DateTimeZone('UTC')))->setTimezone(site_tz())->format('j M') : '';
    return ' ' . tip_label('was <s>' . e(money($was)) . '</s>', e('The price was lowered from ' . money($was) . $when . '.'), $class);
}

/**
 * Tells members who favourited a listing that its price has gone down, straight away (in
 * Notifications and by push, which they can turn off under "Price drops on my favourites").
 * Skips the seller, suspended members and anyone blocked either way. Returns how many were told.
 */
function notify_price_drop(int $listingId, int $ownerId, string $title, int $oldPence, int $newPence): int
{
    $stmt = db()->prepare(
        "SELECT s.user_id FROM saved_listings s JOIN users u ON u.id = s.user_id
         WHERE s.listing_id = ? AND s.user_id <> ? AND u.approval = 'approved' AND u.is_banned = 0
           AND NOT EXISTS (SELECT 1 FROM member_blocks mb
                           WHERE (mb.blocker_id = s.user_id AND mb.blocked_id = ?) OR (mb.blocker_id = ? AND mb.blocked_id = s.user_id))"
    );
    $stmt->execute([$listingId, $ownerId, $ownerId, $ownerId]);
    $members = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $body = $title . ': now ' . money($newPence) . ' (was ' . money($oldPence) . ')';
    $link = 'listing?id=' . $listingId;
    $told = 0;
    foreach ($members as $memberId) {
        try {
            create_notification($memberId, 'price_drop', 'Price drop on a favourite', $body, $link);
            send_push_to_user($memberId, 'Price drop on a favourite', $body, site_url($link), 'favourite-' . $listingId);
            $told++;
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: price-drop alert failed: ' . $ex->getMessage());
        }
    }
    if ($members) {
        // The weekly digest only reports changes since this, so the drop isn't sent twice.
        db()->prepare('UPDATE saved_listings SET last_seen_price_pence = ? WHERE listing_id = ?')->execute([$newPence, $listingId]);
    }
    return $told;
}

/**
 * The members who've talked to the seller about a listing (newest conversation first), for
 * "who did it go to?" when marking it sold. Each is ['id', 'display_name'].
 */
function listing_conversation_partners(int $listingId, int $ownerId): array
{
    $stmt = db()->prepare(
        'SELECT u.id, u.display_name, MAX(m.id) AS last_id FROM messages m
         JOIN users u ON u.id = IF(m.sender_id = ?, m.recipient_id, m.sender_id)
         WHERE m.listing_id = ? AND (m.sender_id = ? OR m.recipient_id = ?) AND u.id <> ?
         GROUP BY u.id, u.display_name ORDER BY last_id DESC LIMIT 50'
    );
    $stmt->execute([$ownerId, $listingId, $ownerId, $ownerId, $ownerId]);
    return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'display_name' => (string) $r['display_name']], $stmt->fetchAll());
}

/**
 * After a listing is marked sold: tells the buyer (if one was picked) with a link to their
 * conversation, where a meet-up both of them confirm can be marked as having gone well, and,
 * if asked, sends everyone else who asked about it a short "sorry, it's gone" message from the
 * seller. Members blocked either way, and suspended members, are skipped. Returns how many
 * others were told.
 */
function announce_listing_sold(array $listing, array $seller, ?int $buyerId, bool $tellOthers): int
{
    $listingId = (int) $listing['id'];
    $sellerId = (int) $seller['id'];
    $title = (string) $listing['title'];
    if ($buyerId) {
        try {
            create_notification($buyerId, 'listing_sold', 'Marked as sold to you',
                $seller['display_name'] . ' marked “' . $title . '” as sold to you. If you met up, you can confirm it and say it went well in your conversation.',
                'messages?listing=' . $listingId . '&with=' . $sellerId);
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: could not tell a buyer about a sale: ' . $ex->getMessage());
        }
    }
    if (!$tellOthers) {
        return 0;
    }
    $told = 0;
    foreach (listing_conversation_partners($listingId, $sellerId) as $partner) {
        if ($partner['id'] === $buyerId || member_blocked_between($sellerId, $partner['id'])) {
            continue;
        }
        $stmt = db()->prepare("SELECT 1 FROM users WHERE id = ? AND is_banned = 0 AND approval = 'approved'");
        $stmt->execute([$partner['id']]);
        if (!$stmt->fetchColumn()) {
            continue;
        }
        try {
            send_message($listingId, $sellerId, $partner['id'],
                'Sorry, “' . $title . '” has gone now. Thanks for asking about it. (Sent automatically when it was marked as sold.)');
            if (conversation_is_muted($partner['id'], $listingId, $sellerId)) {
                $told++;
                continue; // they muted this conversation: the message arrives without a notification
            }
            create_notification($partner['id'], 'new_message', 'New message', 'You have a new private message. Sign in to read it.',
                'messages?listing=' . $listingId . '&with=' . $sellerId);
            $told++;
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: could not send a "sorry, it\'s gone" message: ' . $ex->getMessage());
        }
    }
    return $told;
}

/**
 * "Back to results": the Browse page (with its filters and page number) a listing was opened
 * from, worked out from the Referer header, or '' when it came from somewhere else. Only ever
 * a link to this site's own Browse page, with the query string rebuilt from parsed values.
 */
function browse_return_url(string $referer): string
{
    $parts = $referer !== '' ? parse_url($referer) : false;
    if (!$parts || empty($parts['host'])) {
        return '';
    }
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $from = strtolower($parts['host']);
    if ($from !== $host && $from . ':' . ($parts['port'] ?? '') !== $host) {
        return '';
    }
    $here = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
    $path = (string) ($parts['path'] ?? '/');
    if (!in_array($path, [$here, $here . 'index', $here . 'index.php'], true)) {
        return '';
    }
    parse_str((string) ($parts['query'] ?? ''), $query);
    return './' . ($query ? '?' . http_build_query($query) : '');
}

/** A Browse visit ends after this long without opening Browse; the next one counts "new" from then. */
const BROWSE_VISIT_GAP_SECONDS = 2 * 3600;

/**
 * When this member's previous visit to Browse was (UTC, as stored), for "new since your last
 * visit", or null (guests, the demo, and a member's first visit). It stays the same for the whole
 * visit, so the "New" tags don't vanish while someone is still looking around.
 */
function browse_new_since(?array $viewer): ?string
{
    if (!$viewer || !is_approved($viewer) || (function_exists('demo_active') && demo_active()) || session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }
    $now = time();
    $last = (int) ($_SESSION['browse_last'] ?? 0);
    if ($now - $last > BROWSE_VISIT_GAP_SECONDS) {
        $stmt = db()->prepare('SELECT browse_seen_at FROM users WHERE id = ?');
        $stmt->execute([(int) $viewer['id']]);
        $seen = $stmt->fetchColumn();
        $_SESSION['browse_since'] = is_string($seen) && $seen !== '' ? $seen : null;
    }
    if ($now - $last > 300) { // note this visit, at most every five minutes
        try {
            db()->prepare('UPDATE users SET browse_seen_at = UTC_TIMESTAMP() WHERE id = ?')->execute([(int) $viewer['id']]);
        } catch (PDOException $ex) {
            error_log('Euphoria Exchange: could not note a Browse visit: ' . $ex->getMessage());
        }
        $_SESSION['browse_last'] = $now;
    }
    $since = $_SESSION['browse_since'] ?? null;
    return is_string($since) ? $since : null;
}

/** How far back "Show sold" on profiles goes, in days (a sale's date is when it was marked sold). */
const SOLD_SHOWN_DAYS = 90;

/* ---------- Reservations that end ---------- */

/*
 * Every reservation is for someone and has an end. The seller picks who (the person they're
 * messaging, anyone else who asked about it, or any member by username) and when it ends: by
 * default the end of the day they've agreed to meet, or a few days ahead if there's no plan yet.
 * When the time's up the item is live again and both of them are told.
 */
const RESERVE_END_TIME = '23:59';  // the end of a day, in site time
const RESERVE_DEFAULT_DAYS = 3;    // with no meet-up agreed: the end of the day this many days ahead
const RESERVE_MAX_DAYS = 60;       // the furthest ahead a reservation can end

/** The end of a day (site time) as UTC "Y-m-d H:i:s". */
function reserve_end_of_day(DateTimeImmutable $day): string
{
    [$hour, $minute] = array_map('intval', explode(':', RESERVE_END_TIME));
    return $day->setTimezone(site_tz())->setTime($hour, $minute)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/**
 * When a reservation ends if the seller doesn't choose: the end of the agreed meet-up's day
 * (a UTC start, if there is one still to come), or the end of the day RESERVE_DEFAULT_DAYS ahead.
 */
function reserve_default_until(?string $meetupStartUtc, ?DateTimeImmutable $now = null): string
{
    $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(site_tz());
    if ($meetupStartUtc !== null && $meetupStartUtc !== '') {
        $end = reserve_end_of_day(new DateTimeImmutable($meetupStartUtc, new DateTimeZone('UTC')));
        if ($end > $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')) {
            return $end;
        }
    }
    return reserve_end_of_day($now->modify('+' . RESERVE_DEFAULT_DAYS . ' days'));
}

/** The next agreed meet-up about this item for each member the seller's meeting: [member id => UTC start]. */
function reserve_meetup_starts(int $listingId, int $ownerId): array
{
    $stmt = db()->prepare(
        "SELECT IF(proposer_id = ?, recipient_id, proposer_id) AS member_id, MIN(starts_at) AS starts_at FROM meetup_proposals
         WHERE listing_id = ? AND status = 'accepted' AND starts_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY
           AND (proposer_id = ? OR recipient_id = ?)
         GROUP BY member_id"
    );
    $stmt->execute([$ownerId, $listingId, $ownerId, $ownerId]);
    $starts = [];
    foreach ($stmt->fetchAll() as $row) {
        $starts[(int) $row['member_id']] = (string) $row['starts_at'];
    }
    return $starts;
}

/** A UTC time as the value of a datetime-local box, in site time. */
function reserve_input_value(string $utc): string
{
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(site_tz())->format('Y-m-d\TH:i');
}

/**
 * Reads a typed end (a datetime-local value, site time): [UTC "Y-m-d H:i:s" or null, problem].
 * It has to be in the future and no more than RESERVE_MAX_DAYS ahead.
 */
function reserve_until_input(string $local, ?DateTimeImmutable $now = null): array
{
    $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(site_tz());
    $local = trim($local);
    $at = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $local, site_tz());
    if ($at === false || $at->format('Y-m-d\TH:i') !== $local) {
        return [null, 'Choose a date and time for the reservation to end.'];
    }
    if ($at <= $now) {
        return [null, 'The reservation has to end some time after now.'];
    }
    if ($at > $now->modify('+' . RESERVE_MAX_DAYS . ' days')) {
        return [null, 'A reservation can last up to ' . RESERVE_MAX_DAYS . ' days. Choose an earlier end.'];
    }
    return [$at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), ''];
}

/**
 * Who a seller is reserving an item for: someone who messaged about it (picked from the list)
 * or any member by username (which wins if both are given). Returns [member row or null, problem].
 */
function reserve_member(int $ownerId, int $listingId, int $pickedId, string $username): array
{
    $username = ltrim(trim($username), '@');
    if ($username !== '') {
        $stmt = db()->prepare('SELECT id, username, display_name, is_banned, approval FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $member = $stmt->fetch() ?: null;
        if (!$member) {
            return [null, "There's no member called @{$username}. Check their username on their profile."];
        }
    } elseif ($pickedId > 0) {
        $partners = array_column(listing_conversation_partners($listingId, $ownerId), null, 'id');
        if (!isset($partners[$pickedId])) {
            return [null, 'Choose who you\'re reserving it for.'];
        }
        $stmt = db()->prepare('SELECT id, username, display_name, is_banned, approval FROM users WHERE id = ?');
        $stmt->execute([$pickedId]);
        $member = $stmt->fetch() ?: null;
    } else {
        return [null, 'Choose who you\'re reserving it for.'];
    }
    if (!$member) {
        return [null, 'Choose who you\'re reserving it for.'];
    }
    if ((int) $member['id'] === $ownerId) {
        return [null, 'You can\'t reserve your own item for yourself. Choose who it\'s for.'];
    }
    if ((int) $member['is_banned'] || $member['approval'] !== 'approved' || member_blocked_between($ownerId, (int) $member['id'])) {
        return [null, 'You can\'t reserve it for that member right now.'];
    }
    return [$member, ''];
}

/** "until Sat 19 Dec" for a reserved listing with an end date, or ''. */
function reservation_until_label(array $listing): string
{
    if (empty($listing['reserved']) || empty($listing['reserved_until'])) {
        return '';
    }
    return 'until ' . (new DateTimeImmutable((string) $listing['reserved_until'], new DateTimeZone('UTC')))->setTimezone(site_tz())->format('D j M');
}

/** The end of a reservation in full: "Saturday 19 December, 11:59pm". */
function reservation_until_text(string $untilUtc): string
{
    return (new DateTimeImmutable($untilUtc, new DateTimeZone('UTC')))->setTimezone(site_tz())->format('l j F, g:ia');
}

/** What a conversation says about a reserved item, for whoever's looking ($me). */
function reservation_notice(array $listing, int $me): string
{
    if (empty($listing['reserved'])) {
        return '';
    }
    $forMe = !empty($listing['reserved_for']) && (int) $listing['reserved_for'] === $me;
    $until = !empty($listing['reserved_until']) ? reservation_until_text((string) $listing['reserved_until']) : '';
    return ($forMe ? 'This item is reserved for you' : 'This item is reserved right now')
        . ($until !== '' ? ' until ' . $until . ', then it\'s available to everyone again' : '')
        . '. Your conversation remains available.';
}

/**
 * The reserve form, the same on the listing page and in a conversation: who it's for (the
 * person you're messaging is picked already; anyone else who asked is in the list; or type any
 * member's username) and when it ends (the end of the day you've agreed to meet, or a few days
 * ahead). Each person in the list carries their own default end, which the page's script puts in
 * the box when you pick them, unless you've changed it yourself.
 */
function render_reserve_form(array $listing, int $ownerId, int $withId, string $class, string $idPrefix): string
{
    $listingId = (int) $listing['id'];
    $partners = listing_conversation_partners($listingId, $ownerId);
    $starts = reserve_meetup_starts($listingId, $ownerId);
    $currentFor = !empty($listing['reserved']) ? (int) ($listing['reserved_for'] ?? 0) : 0;
    $partnerIds = array_column($partners, 'id');
    $picked = in_array($withId, $partnerIds, true) ? $withId : (in_array($currentFor, $partnerIds, true) ? $currentFor : ($partnerIds[0] ?? 0));
    $defaultFor = static function (int $memberId) use ($listing, $currentFor, $starts): string {
        if ($memberId > 0 && $memberId === $currentFor && !empty($listing['reserved_until'])) {
            return (string) $listing['reserved_until']; // already held for them: keep the end they have
        }
        return reserve_default_until($starts[$memberId] ?? null);
    };
    $now = new DateTimeImmutable('now', site_tz());
    $html = '<form method="post" action="listing-action" class="' . e($class) . '" data-reserve-form>'
        . csrf_field()
        . '<input type="hidden" name="id" value="' . $listingId . '">'
        . ($withId > 0 ? '<input type="hidden" name="with" value="' . $withId . '">' : '')
        . '<input type="hidden" name="action" value="reserve">';
    if (!empty($listing['reserved'])) {
        $forName = '';
        if ($currentFor) {
            $nameStmt = db()->prepare('SELECT display_name FROM users WHERE id = ?');
            $nameStmt->execute([$currentFor]);
            $forName = (string) $nameStmt->fetchColumn();
        }
        $html .= '<p class="reserve-now"><strong>Reserved' . ($forName !== '' ? ' for ' . e($forName) : '') . '</strong>'
            . (!empty($listing['reserved_until']) ? ' until ' . e(reservation_until_text((string) $listing['reserved_until'])) . '.' : ', with no end date. Choose who it\'s for and when it ends.')
            . '</p>';
    }
    if ($partners) {
        $html .= '<label for="' . e($idPrefix) . '-for">Reserve for</label><select id="' . e($idPrefix) . '-for" name="reserve_for">';
        foreach ($partners as $p) {
            $meet = isset($starts[$p['id']]) ? ' (meeting ' . utc_to_local($starts[$p['id']])->format('D j M') . ')' : '';
            $html .= '<option value="' . (int) $p['id'] . '" data-until="' . e(reserve_input_value($defaultFor((int) $p['id']))) . '"'
                . ((int) $p['id'] === $picked ? ' selected' : '') . '>' . e($p['display_name']) . e($meet) . '</option>';
        }
        $html .= '</select>'
            . '<label for="' . e($idPrefix) . '-user">Or someone else on the site <span class="hint">their username, from their profile</span></label>';
    } else {
        $html .= '<label for="' . e($idPrefix) . '-user">Reserve for <span class="hint">their username, from their profile</span></label>';
    }
    $html .= '<input id="' . e($idPrefix) . '-user" name="reserve_for_username" maxlength="40" autocomplete="off" spellcheck="false" placeholder="username"'
        . ($partners ? '' : ' required') . ' data-until="' . e(reserve_input_value(reserve_default_until(null))) . '">'
        . '<label for="' . e($idPrefix) . '-until">Until</label>'
        . '<input type="datetime-local" id="' . e($idPrefix) . '-until" name="reserve_until" required'
        . ' value="' . e(reserve_input_value($defaultFor($picked))) . '"'
        . ' min="' . e($now->format('Y-m-d\TH:i')) . '" max="' . e($now->modify('+' . RESERVE_MAX_DAYS . ' days')->format('Y-m-d\TH:i')) . '">'
        . '<p class="hint">Starts at the end of the day you\'ve agreed to meet, or ' . RESERVE_DEFAULT_DAYS . ' days from now if you haven\'t. '
        . 'They\'re told it\'s held for them. When it ends, it\'s live again and you\'re both told.</p>'
        . '<button type="submit" class="button small">' . (!empty($listing['reserved']) ? 'Update reservation' : 'Reserve') . '</button>'
        . '</form>';
    return $html;
}

/**
 * Reserves an active listing for a member until a time (UTC). Returns false if it isn't active.
 * The member is told, unless it was already held for them (then only the end moved).
 */
function reserve_listing(array $listing, array $owner, int $forUserId, string $untilUtc): bool
{
    $listingId = (int) $listing['id'];
    $wasFor = !empty($listing['reserved']) && (int) ($listing['reserved_for'] ?? 0) === $forUserId;
    $stmt = db()->prepare("UPDATE listings SET reserved = 1, reserved_for = ?, reserved_until = ?, updated_at = CURRENT_TIMESTAMP,
        availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL
        WHERE id = ? AND status = 'active'");
    $stmt->execute([$forUserId, $untilUtc, $listingId]);
    if (!$stmt->rowCount()) {
        $check = db()->prepare("SELECT 1 FROM listings WHERE id = ? AND status = 'active'");
        $check->execute([$listingId]);
        if (!$check->fetchColumn()) {
            return false;
        }
    }
    reservation_tell_member($listing, $owner, $forUserId, $untilUtc, $wasFor);
    return true;
}

/** Tells a member an item is now held for them (or that the end changed), in notifications and by push. */
function reservation_tell_member(array $listing, array $owner, int $forUserId, string $untilUtc, bool $changed = false): void
{
    $listingId = (int) $listing['id'];
    $ownerId = (int) $owner['id'];
    $title = (string) $listing['title'];
    $until = reservation_until_text($untilUtc);
    $thread = db()->prepare('SELECT 1 FROM messages WHERE listing_id = ?
        AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?)) LIMIT 1');
    $thread->execute([$listingId, $ownerId, $forUserId, $forUserId, $ownerId]);
    $link = $thread->fetchColumn() ? "messages?listing={$listingId}&with={$ownerId}" : "listing?id={$listingId}";
    $heading = $changed ? 'Reservation changed' : 'Reserved for you';
    $body = $changed
        ? "{$owner['display_name']} is now holding “{$title}” for you until {$until}."
        : "{$owner['display_name']} has reserved “{$title}” for you until {$until}. After that it's available to everyone again, so arrange to collect it before then.";
    try {
        create_notification($forUserId, 'reservation_made', $heading, $body, $link);
        send_push_to_user($forUserId, $heading, "“{$title}” is held for you until {$until}.", site_url($link), 'listing-reservation-' . $listingId);
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: reservation notice failed for listing ' . $listingId . ': ' . $ex->getMessage());
    }
}

/**
 * When two members agree a meet-up about an item one of them is holding for the other, and
 * the reservation would end before that day is out, it's stretched to the end of that day.
 */
function reservation_stretch_to_meetup(int $listingId, int $memberA, int $memberB, string $startsAtUtc): void
{
    $end = reserve_end_of_day(new DateTimeImmutable($startsAtUtc, new DateTimeZone('UTC')));
    db()->prepare("UPDATE listings SET reserved_until = ?, updated_at = UTC_TIMESTAMP()
        WHERE id = ? AND status = 'active' AND reserved = 1 AND reserved_until IS NOT NULL AND reserved_until < ?
          AND ((user_id = ? AND reserved_for = ?) OR (user_id = ? AND reserved_for = ?))")
        ->execute([$end, $listingId, $end, $memberA, $memberB, $memberB, $memberA]);
}

/** Items held for a member right now (soonest end first), with the seller's name. */
function reservations_held_for(int $memberId): array
{
    $stmt = db()->prepare(
        "SELECT l.id, l.title, l.photo, l.price_pence, l.kind, l.reserved_until, l.user_id AS owner_id, u.display_name AS owner_name
         FROM listings l JOIN users u ON u.id = l.user_id
         WHERE l.reserved = 1 AND l.reserved_for = ? AND l.status = 'active' AND u.is_banned = 0
         ORDER BY l.reserved_until IS NULL, l.reserved_until LIMIT 50"
    );
    $stmt->execute([$memberId]);
    return $stmt->fetchAll();
}

/**
 * Ends reservations whose time is up: the item is live again, and the seller and the person
 * it was held for are both told. Returns how many ended. (Cron, or every few minutes during
 * normal browsing.)
 */
function reservation_expiry_scan(?int $now = null): int
{
    $at = gmdate('Y-m-d H:i:s', $now ?? time());
    $stmt = db()->prepare(
        "SELECT l.id, l.title, l.user_id, l.reserved_for, o.display_name AS owner_name, f.display_name AS for_name
         FROM listings l JOIN users o ON o.id = l.user_id LEFT JOIN users f ON f.id = l.reserved_for
         WHERE l.reserved = 1 AND l.status = 'active' AND l.reserved_until IS NOT NULL AND l.reserved_until <= ?
         ORDER BY l.reserved_until LIMIT 200"
    );
    $stmt->execute([$at]);
    $end = db()->prepare("UPDATE listings SET reserved = 0, reserved_for = NULL, reserved_until = NULL, updated_at = UTC_TIMESTAMP()
                          WHERE id = ? AND reserved = 1 AND reserved_until IS NOT NULL AND reserved_until <= ?");
    $ended = 0;
    foreach ($stmt->fetchAll() as $l) {
        $end->execute([(int) $l['id'], $at]);
        if (!$end->rowCount()) {
            continue; // changed in the meantime (sold, unreserved, extended)
        }
        $ended++;
        $ownerId = (int) $l['user_id'];
        $forId = $l['reserved_for'] !== null ? (int) $l['reserved_for'] : 0;
        $title = (string) $l['title'];
        try {
            $ownerLink = $forId ? "messages?listing={$l['id']}&with={$forId}" : "listing?id={$l['id']}";
            $ownerBody = $forId
                ? "Your reservation of “{$title}” for {$l['for_name']} has ended, so it's available to everyone again. Reserve it again from your conversation if they still want it."
                : "Your reservation of “{$title}” has ended, so it's available to everyone again.";
            create_notification($ownerId, 'reservation_ended', 'Reservation ended', $ownerBody, $ownerLink);
            send_push_to_user($ownerId, 'Reservation ended', "“{$title}” is available again.", site_url($ownerLink), 'listing-reservation-' . (int) $l['id']);
            if ($forId && $l['for_name'] !== null && !member_blocked_between($ownerId, $forId)) {
                $forLink = "messages?listing={$l['id']}&with={$ownerId}";
                create_notification($forId, 'reservation_ended', 'Reservation ended',
                    "{$l['owner_name']}'s reservation of “{$title}” for you has ended, so others can ask about it now. Message them if you'd still like it.", $forLink);
                send_push_to_user($forId, 'Reservation ended', "“{$title}” is no longer held for you.", site_url($forLink), 'listing-reservation-' . (int) $l['id']);
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: reservation-ended notice failed for listing ' . (int) $l['id'] . ': ' . $ex->getMessage());
        }
    }
    return $ended;
}
