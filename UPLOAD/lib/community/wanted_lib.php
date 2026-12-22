<?php
declare(strict_types=1);

/*
 * Wanted posts: members asking for something ("binder, size L", "a lift to an
 * appointment on the 12th"). Someone who can help offers one of their listings
 * (or lists something new for it), and the poster then messages them about that
 * listing as usual, so blocking, reporting and meet-up planning all still apply.
 *
 * New listings that match an open wanted post are alerted to the poster
 * (by cron, or every few minutes during normal browsing if cron isn't set up).
 */

const WANTED_MAX_OPEN = 10;      // open wanted posts per member
const WANTED_EXPIRE_DAYS = 60;   // posts close automatically after this (or after their "needed by" date)
const WANTED_SCAN_MINUTES = 5;   // fallback scan interval when cron isn't running

/** The Wanted section is off until an admin switches it on (admin → Settings). */
function wanted_enabled(): bool
{
    return setting('wanted_enabled') === '1';
}

/** Shown on wanted pages while the section is switched off. */
function wanted_unavailable(): never
{
    http_response_code(404);
    render_header('Not available');
    echo '<div class="empty"><h1>Wanted posts aren\'t available</h1><p>This part of the site is switched off. <a href="./">Back to browsing</a>.</p></div>';
    render_footer();
    exit;
}

const WANTED_STATUSES = ['open' => 'Open', 'found' => 'Found', 'closed' => 'Closed', 'removed' => 'Removed'];

/** SQL that hides posts between members who have blocked each other. Returns [sql, params]. */
function wanted_block_filter(int $viewerId): array
{
    if ($viewerId < 1) {
        return ['', []];
    }
    return [' AND NOT EXISTS (SELECT 1 FROM member_blocks mb
                WHERE (mb.blocker_id = ? AND mb.blocked_id = w.user_id) OR (mb.blocker_id = w.user_id AND mb.blocked_id = ?))',
        [$viewerId, $viewerId]];
}

function find_wanted(int $id): ?array
{
    $stmt = db()->prepare(
        'SELECT w.*, u.display_name, u.pronouns, u.email, u.is_banned, u.discreet_mode, u.email_notify_wanted
         FROM wanted_posts w JOIN users u ON u.id = w.user_id WHERE w.id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Validates the wanted post form. Returns [data, errors]. */
function validate_wanted(array $in): array
{
    $errors = [];
    $cats = enabled_categories();
    [$cat, $sub] = array_pad(explode('/', input($in, 'category', 100), 2), 2, '');
    if (!isset($cats[$cat])) {
        $errors['category'] = 'Choose a category.';
    } elseif ($sub !== '' && !isset($cats[$cat]['subs'][$sub])) {
        $sub = '';
    }
    $data = [
        'category'    => $cat,
        'subcategory' => $sub,
        'title'       => input($in, 'title', 120),
        'description' => input($in, 'description', 2000),
        'size'        => submitted_size($in, 'size'),
        'area'        => input($in, 'area', 100),
        'needed_by'   => null,
        // Roughly the measurements wanted (clothing; measure_lib.php): matched against listings' own.
        'meas_chest' => null, 'meas_waist' => null, 'meas_inside_leg' => null, 'meas_length' => null,
    ];
    if (function_exists('wanted_measurement_keys') && ($measureKeys = wanted_measurement_keys($cat, $sub))) {
        [$measured, $measureErrors] = submitted_measurements($in, $measureKeys);
        foreach ($measured as $key => $mm) {
            $data[MEASUREMENTS[$key][2]] = $mm;
        }
        if ($measureErrors) {
            $errors['measurements'] = implode(' ', $measureErrors);
        }
    }
    if (mb_strlen($data['title']) < 3) {
        $errors['title'] = 'Say what you\'re looking for (at least 3 characters).';
    }
    if (mb_strlen($data['description']) < 10) {
        $errors['description'] = 'Add a few details (at least 10 characters).';
    }
    $needed = input($in, 'needed_by', 10);
    if ($needed !== '') {
        if (!valid_date($needed)) {
            $errors['needed_by'] = 'That date doesn\'t look right.';
        } elseif ($needed < (new DateTimeImmutable('now', site_tz()))->format('Y-m-d')) {
            $errors['needed_by'] = 'Choose today or a later date.';
        } else {
            $data['needed_by'] = $needed;
        }
    }
    if ($banned = find_banned_terms($data['title'] . ' ' . $data['description'])) {
        $errors['rules'] = 'Wanted posts can\'t ask for hormones, prescription medication, needles or sharps (flagged: '
            . implode(', ', $banned) . '). If this was a false alarm, try rewording it.';
    }
    return [$data, $errors];
}

/** Lets the poster know, by in-site notification, push alert and (if they want) email. */
function notify_wanted_poster(array $wanted, string $title, string $body, string $url): void
{
    $uid = (int) $wanted['user_id'];
    try {
        create_notification($uid, 'wanted', $title, $body, $url);
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: wanted notification failed: ' . $ex->getMessage());
    }
    send_push_to_user($uid, $title, $body, $url, 'wanted-' . (int) $wanted['id']);
    if (mail_enabled() && email_notification_enabled('wanted', $wanted)) {
        $site = site_name();
        send_email($wanted['email'], "{$title} | {$site}",
            "Hi {$wanted['display_name']},\n\n{$body}\n\n" . site_url($url)
            . "\n\nYour wanted post: " . site_url('wanted?id=' . (int) $wanted['id'])
            . "\n\nYou can change these emails in your account settings.\n\n{$site}\n");
    }
}

/**
 * Offers a listing for a wanted post. Returns '' on success, or a reason it can't be offered.
 * The poster is told straight away if the listing is live.
 */
function offer_for_wanted(int $wantedId, int $listingId, array $user): string
{
    if (!wanted_enabled()) {
        return 'Wanted posts are switched off.';
    }
    $wanted = find_wanted($wantedId);
    $uid = (int) $user['id'];
    if (!$wanted || $wanted['status'] !== 'open' || $wanted['is_banned']) {
        return 'That wanted post is no longer open.';
    }
    if ((int) $wanted['user_id'] === $uid) {
        return 'You can\'t offer something for your own post.';
    }
    if (member_blocked_between($uid, (int) $wanted['user_id'])) {
        return 'You can\'t offer something for this post.';
    }
    $stmt = db()->prepare("SELECT id, title, status FROM listings WHERE id = ? AND user_id = ? AND status IN ('active', 'pending')");
    $stmt->execute([$listingId, $uid]);
    $listing = $stmt->fetch();
    if (!$listing) {
        return 'Choose one of your live listings.';
    }
    $insert = db()->prepare('INSERT IGNORE INTO wanted_offers (wanted_id, listing_id, user_id) VALUES (?, ?, ?)');
    $insert->execute([$wantedId, $listingId, $uid]);
    if (!$insert->rowCount()) {
        return 'You\'ve already offered that listing for this post.';
    }
    if ($listing['status'] === 'active') {
        notify_wanted_poster($wanted, 'Someone can help with your wanted post',
            "{$user['display_name']} offered “{$listing['title']}” for “{$wanted['title']}”. Open the listing to message them.",
            'listing?id=' . $listingId);
    }
    return '';
}

/** Offers on a post that people can see (live listings only). */
function wanted_offers(int $wantedId): array
{
    $stmt = db()->prepare(
        "SELECT l.*, o.created_at AS offered_at FROM wanted_offers o
         JOIN listings l ON l.id = o.listing_id JOIN users u ON u.id = l.user_id
         WHERE o.wanted_id = ? AND l.status = 'active' AND u.is_banned = 0 AND u.listings_paused_at IS NULL ORDER BY o.created_at DESC"
    );
    $stmt->execute([$wantedId]);
    return $stmt->fetchAll();
}

/**
 * Finds new listings that match open wanted posts and alerts the posters, once per match.
 * Also closes posts that have expired. Returns the number of new matches.
 */
function wanted_match_scan(): int
{
    db()->exec("UPDATE wanted_posts SET status = 'closed', updated_at = UTC_TIMESTAMP()
                WHERE status = 'open' AND ((needed_by IS NOT NULL AND needed_by < CURDATE() - INTERVAL 1 DAY)
                   OR created_at < UTC_TIMESTAMP() - INTERVAL " . WANTED_EXPIRE_DAYS . ' DAY)');

    // A listing matches when it's in the same category (and subcategory, if the post chose one),
    // appeared after the post, and is in the size (if the post gave one) or close to the post's
    // measurements. Measurements they share must always be close.
    [$measShared, $measWithin] = function_exists('measurement_pair_sql') ? measurement_pair_sql('w', 'l') : ['FALSE', 'TRUE'];
    $rows = db()->query(
        "SELECT w.id AS wanted_id, l.id AS listing_id, l.title AS listing_title,
                l.category, l.subcategory, l.title, l.description, l.swap_for, l.size, l.details,
                wu.muted_words, wu.muted_categories
         FROM wanted_posts w
         JOIN users wu ON wu.id = w.user_id
         JOIN listings l ON l.category = w.category
              AND (w.subcategory = '' OR l.subcategory = w.subcategory)
              AND (w.size = '' OR l.size = w.size OR l.size LIKE CONCAT(w.size, ' %') OR {$measShared})
              AND {$measWithin}
              AND l.user_id <> w.user_id AND l.created_at >= w.created_at
         JOIN users lu ON lu.id = l.user_id AND lu.is_banned = 0 AND lu.listings_paused_at IS NULL
         LEFT JOIN wanted_matches m ON m.wanted_id = w.id AND m.listing_id = l.id
         WHERE w.status = 'open' AND l.status = 'active' AND l.reserved = 0
           AND l.created_at > UTC_TIMESTAMP() - INTERVAL 14 DAY
           AND m.wanted_id IS NULL
           AND NOT EXISTS (SELECT 1 FROM member_blocks mb
               WHERE (mb.blocker_id = w.user_id AND mb.blocked_id = l.user_id) OR (mb.blocker_id = l.user_id AND mb.blocked_id = w.user_id))
         ORDER BY l.id LIMIT 200"
    )->fetchAll();

    $insert = db()->prepare('INSERT IGNORE INTO wanted_matches (wanted_id, listing_id) VALUES (?, ?)');
    $alerted = [];
    $new = 0;
    foreach ($rows as $r) {
        $insert->execute([$r['wanted_id'], $r['listing_id']]);
        if (!$insert->rowCount()) {
            continue;
        }
        $new++;
        if (listing_is_muted($r, $r)) {
            continue; // recorded, but the poster has muted something in it
        }
        $wid = (int) $r['wanted_id'];
        $alerted[$wid] = ($alerted[$wid] ?? 0) + 1;
        if ($alerted[$wid] > 3) {
            continue; // recorded, but don't flood the poster in one go
        }
        if ($wanted = find_wanted($wid)) {
            notify_wanted_poster($wanted, 'A new listing may match your wanted post',
                "“{$r['listing_title']}” was just listed and may match “{$wanted['title']}”.",
                'listing?id=' . (int) $r['listing_id']);
        }
    }
    set_setting('wanted_scan_last', gmdate('Y-m-d H:i:s'));
    return $new;
}

/** When cron isn't running, scan every few minutes during normal browsing instead. */
function maybe_run_wanted_scan(): void
{
    if (function_exists('demo_active') && demo_active()) {
        return; // nothing real to match in the demo
    }
    if (!wanted_enabled()) {
        return;
    }
    if (function_exists('cron_running') && cron_running()) {
        return;
    }
    $last = setting('wanted_scan_last') ?? '';
    if ($last !== '' && strtotime($last . ' UTC') > time() - WANTED_SCAN_MINUTES * 60) {
        return;
    }
    try {
        set_setting('wanted_scan_last', gmdate('Y-m-d H:i:s')); // first, so parallel page views don't all scan
        wanted_match_scan();
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: wanted match scan failed: ' . $ex->getMessage());
    }
}

/** The "needed by" text, e.g. "Needed by Sat 12 Dec". */
function wanted_needed_by(?string $date): string
{
    return $date ? 'Needed by ' . (new DateTimeImmutable($date, site_tz()))->format('D j M') : '';
}

/* ---------- Help requests ---------- */

/*
 * A wanted post in Skills and services is a help request: "Can someone take in these trousers?",
 * "Help with my makeup for an event". It works like any wanted post, and it also shows the members
 * who list that skill as a time-swap, so the poster can ask one of them straight away. When it's
 * posted, those members are told (unless they've turned it off in Account → Notifications), at
 * most once a day each, so a busy week doesn't flood anyone.
 */

const HELP_REQUEST_HELPERS_SHOWN = 6;     // time-swap listings shown on a help request
const HELP_REQUEST_NOTIFY_MAX = 20;       // most members told about one new request
const HELP_REQUEST_NOTIFY_HOURS = 24;     // each member is told about one request at most this often

/** True for a wanted post asking for help with a skill (a service category). */
function is_help_request(array $wanted): bool
{
    return is_service_category((string) ($wanted['category'] ?? ''));
}

/**
 * Live time-swap listings for the skill a help request asks for (its subcategory, or anything in
 * its category), from members in good standing, not the poster's, and none blocked either way with
 * the poster or the viewer. Newest first.
 */
function help_request_helpers(array $wanted, int $viewerId = 0, int $limit = HELP_REQUEST_HELPERS_SHOWN): array
{
    $posterId = (int) $wanted['user_id'];
    $params = [(string) $wanted['category']];
    $subSql = '';
    if ((string) $wanted['subcategory'] !== '') {
        $subSql = ' AND l.subcategory = ?';
        $params[] = (string) $wanted['subcategory'];
    }
    $blockSql = '';
    foreach (array_unique(array_filter([$posterId, $viewerId])) as $who) {
        $blockSql .= ' AND NOT EXISTS (SELECT 1 FROM member_blocks mb WHERE (mb.blocker_id = ? AND mb.blocked_id = l.user_id) OR (mb.blocker_id = l.user_id AND mb.blocked_id = ?))';
        array_push($params, $who, $who);
    }
    $params[] = $posterId;
    $stmt = db()->prepare(
        "SELECT l.* FROM listings l JOIN users u ON u.id = l.user_id
         WHERE l.status = 'active' AND l.kind = 'time' AND l.category = ?{$subSql}
           AND u.is_banned = 0 AND u.listings_paused_at IS NULL{$blockSql} AND l.user_id <> ?
         ORDER BY l.created_at DESC LIMIT " . max(1, min(24, $limit))
    );
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Tells the members who offer the skill about a new help request. Returns how many were told.
 * Each is told once per HELP_REQUEST_NOTIFY_HOURS at most, and never about their own post.
 */
function notify_help_request_helpers(array $wanted): int
{
    if (!is_help_request($wanted) || $wanted['status'] !== 'open') {
        return 0;
    }
    $helpers = [];
    foreach (help_request_helpers($wanted, 0, 24) as $listing) {
        $helpers[(int) $listing['user_id']] = true;
    }
    if (!$helpers) {
        return 0;
    }
    $ids = array_slice(array_keys($helpers), 0, HELP_REQUEST_NOTIFY_MAX);
    // Only members who want these, and haven't had one recently. Organisation accounts reach the
    // people running them through create_notification().
    $stmt = db()->prepare('SELECT u.id, u.muted_words, u.muted_categories FROM users u
        WHERE u.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND u.help_alerts = 1
          AND NOT EXISTS (SELECT 1 FROM notifications n WHERE n.user_id = u.id AND n.type = \'help_request\'
                          AND n.created_at > UTC_TIMESTAMP() - INTERVAL ' . HELP_REQUEST_NOTIFY_HOURS . ' HOUR)');
    $stmt->execute($ids);
    $what = (string) $wanted['subcategory'] !== '' ? subcategory_name((string) $wanted['category'], (string) $wanted['subcategory']) : category_name((string) $wanted['category']);
    $told = 0;
    foreach ($stmt->fetchAll() as $helper) {
        if (listing_is_muted($wanted, $helper)) {
            continue; // they've muted something in it
        }
        $url = 'wanted?id=' . (int) $wanted['id'];
        try {
            create_notification((int) $helper['id'], 'help_request', 'Someone is asking for help: ' . mb_strimwidth((string) $wanted['title'], 0, 60, '…'),
                "A member is asking for help with {$what}, a skill you offer. If you can help, offer your listing on their post. You can turn these off in Account → Notifications.", $url);
            send_push_to_user((int) $helper['id'], 'Someone is asking for help', "With {$what}, a skill you offer.", $url, 'wanted-help-' . (int) $wanted['id']);
            $told++;
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: help request notice failed: ' . $ex->getMessage());
        }
    }
    return $told;
}
