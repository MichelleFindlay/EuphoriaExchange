<?php
declare(strict_types=1);

/*
 * Profile badges: a row of small icons by a member's name (like Discord's), each explaining
 * itself on hover, focus or tap. They're worked out from what has actually happened on the site,
 * so they can't be faked, and in the spirit of "good swaps": positive only, nothing to lose
 * publicly, no rankings, and nothing about who someone is. Members can hide any or all of them
 * (Account → Privacy & Data).
 */

/** Every badge, in the order shown: key => [icon, tile colour]. Names and wording come from badge_rules(). */
const PROFILE_BADGES = [
    'team'       => ['🛡️', 'team'],
    'verified'   => ['✔️', 'blue'],
    'swaps'      => ['🤝', 'green'],
    'shows_up'   => ['📍', 'green'],
    'quick'      => ['⚡', 'gold'],
    'gifter'     => ['🎁', 'pink'],
    'skills'     => ['🛠️', 'blue'],
    'giving'     => ['💜', 'purple'],
    'wishes'     => ['🌟', 'gold'],
    'events'     => ['🎪', 'pink'],
    'clear_out'  => ['📦', 'gold'],
    'lister'     => ['📸', 'blue'],
    'describes'  => ['💬', 'purple'],
    'years'      => ['🎂', 'pink'],
    'host'       => ['🎟️', 'team'],
    'welcomer'   => ['👋', 'gold'],
];

/** Short names for each badge, for the admin settings (the profile shows tier names, e.g. "Super swapper"). */
const PROFILE_BADGE_NAMES = [
    'team' => 'Site team', 'verified' => 'Verified', 'swaps' => 'Good swapper', 'shows_up' => 'Shows up', 'quick' => 'Quick to reply',
    'gifter' => 'Gifter', 'skills' => 'Skill sharer', 'giving' => 'Giving back', 'wishes' => 'Wish granter', 'events' => 'Event regular',
    'clear_out' => 'Clear-out champion', 'lister' => 'Great lister', 'describes' => 'Describes photos', 'years' => 'Years as a member',
    'host' => 'Event host', 'welcomer' => 'Welcomer',
];

/** Badges admins give by hand (Members tab), because they can't be worked out: key => [name, meaning]. */
const MANUAL_BADGES = [
    'host'     => ['Event host', 'Runs or helps at swap events and meeting places.'],
    'welcomer' => ['Welcomer', 'Helps new members find their feet.'],
];

/**
 * Any other badge can be given by hand too (Members → Give badge), say to a long-standing member
 * from before the site counted swaps. Given, it reads like this unless they've earned it anyway.
 * Site team and Years as a member aren't given: they come from the member's role and join date.
 */
const GIVEN_BADGE_TEXT = [
    'verified'  => 'Confirmed as a member of the community by the site team.',
    'swaps'     => 'Recognised by the site team for their good swaps.',
    'shows_up'  => 'Recognised by the site team for keeping their meet-ups.',
    'quick'     => 'Recognised by the site team for replying quickly.',
    'gifter'    => 'Recognised by the site team for giving things away for free.',
    'skills'    => 'Recognised by the site team for sharing their time and skills.',
    'giving'    => 'Recognised by the site team for giving back to charity.',
    'wishes'    => 'Recognised by the site team for finding things members were looking for.',
    'events'    => 'Recognised by the site team as a regular at swap events.',
    'clear_out' => 'Recognised by the site team for finding new homes for lots of things.',
    'lister'    => 'Recognised by the site team for their clear, helpful listings.',
    'describes' => 'Recognised by the site team for describing their photos for members who use screen readers.',
];

/** Every badge an admin can give by hand: key => [name, meaning], in the badges' display order. */
function giveable_badges(): array
{
    $out = [];
    foreach (array_keys(PROFILE_BADGES) as $key) {
        if (isset(MANUAL_BADGES[$key])) {
            $out[$key] = MANUAL_BADGES[$key];
        } elseif (isset(GIVEN_BADGE_TEXT[$key])) {
            $out[$key] = [PROFILE_BADGE_NAMES[$key], GIVEN_BADGE_TEXT[$key]];
        }
    }
    return $out;
}

/** Badges an admin has switched off for the whole site (Settings). */
function site_disabled_badges(): array
{
    return array_values(array_filter(explode(',', (string) (function_exists('option_setting') ? option_setting('disabled_badges') : ''))));
}

/** How far back "Shows up" looks, and how many meet-ups it needs. */
const BADGE_SHOWS_UP_MONTHS = 6;
const BADGE_SHOWS_UP_MIN = 3;

/**
 * The facts badges are worked out from, for one member: a handful of small counting queries.
 * Anything that fails (say, before a database upgrade) just counts as 0.
 */
function badge_facts(array $member): array
{
    $id = (int) $member['id'];
    $count = static function (string $sql, array $params) : int {
        try {
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            return (int) $stmt->fetchColumn();
        } catch (Throwable) {
            return 0;
        }
    };
    $since = 'UTC_TIMESTAMP() - INTERVAL ' . BADGE_SHOWS_UP_MONTHS . ' MONTH';
    $listingStats = ['total' => 0, 'complete' => 0];
    $photoStats = ['total' => 0, 'described' => 0];
    try {
        $stmt = db()->prepare("SELECT COUNT(*) AS total, SUM(photo IS NOT NULL AND CHAR_LENGTH(description) >= 60) AS complete
            FROM listings WHERE user_id = ? AND status IN ('active', 'done')");
        $stmt->execute([$id]);
        $listingStats = $stmt->fetch() ?: $listingStats;
        $stmt = db()->prepare("SELECT COUNT(*) AS total, SUM(p.alt_text <> '') AS described
            FROM listing_photos p JOIN listings l ON l.id = p.listing_id WHERE l.user_id = ? AND l.status IN ('active', 'done')");
        $stmt->execute([$id]);
        $photoStats = $stmt->fetch() ?: $photoStats;
    } catch (Throwable) {
        // counted as none
    }
    return [
        'team' => !empty($member['is_admin']) || !empty($member['is_moderator']),
        'verified' => !empty($member['discord_role_ok']),
        'good_swaps' => function_exists('good_swap_count') ? good_swap_count($id) : 0,
        // Meet-ups in the last few months that both people confirmed, and ones this member didn't
        // confirm though they were over a week ago (a missed meet-up stops "Shows up").
        'meetups_kept' => $count("SELECT COUNT(*) FROM meetup_proposals WHERE (proposer_id = ? OR recipient_id = ?) AND status = 'completed' AND starts_at > {$since}", [$id, $id]),
        'meetups_missed' => $count("SELECT COUNT(*) FROM meetup_proposals WHERE status = 'accepted' AND starts_at > {$since} AND starts_at < UTC_TIMESTAMP() - INTERVAL 7 DAY
            AND ((proposer_id = ? AND proposer_completed_at IS NULL) OR (recipient_id = ? AND recipient_completed_at IS NULL))", [$id, $id]),
        'reply_label' => !empty($member['show_last_seen']) && function_exists('reply_time_label') ? reply_time_label($id) : '',
        'free_given' => $count("SELECT COUNT(*) FROM listings WHERE user_id = ? AND kind = 'free' AND status = 'done'", [$id]),
        'skills_shared' => $count("SELECT COUNT(*) FROM listings WHERE user_id = ? AND kind = 'time' AND status = 'done'", [$id]),
        'donations' => $count('SELECT COUNT(*) FROM charity_donations WHERE seller_id = ?', [$id]),
        'wishes' => $count("SELECT COUNT(*) FROM wanted_offers o JOIN wanted_posts w ON w.id = o.wanted_id JOIN listings l ON l.id = o.listing_id
            WHERE o.user_id = ? AND w.status = 'found' AND l.status = 'done'", [$id]),
        'events' => $count('SELECT COUNT(*) FROM (SELECT DISTINCT meetup_id, event_date FROM meetup_rsvps WHERE user_id = ? AND event_date < CURDATE()) r', [$id]),
        'bundles_cleared' => $count("SELECT COUNT(*) FROM bundles b WHERE b.user_id = ? AND b.status = 'done'
            AND (SELECT COUNT(*) FROM bundle_listings bl WHERE bl.bundle_id = b.id) >= 5", [$id]),
        'listings_total' => (int) ($listingStats['total'] ?? 0),
        'listings_complete' => (int) ($listingStats['complete'] ?? 0),
        'photos_total' => (int) ($photoStats['total'] ?? 0),
        'photos_described' => (int) ($photoStats['described'] ?? 0),
        'years' => max(0, (int) floor((time() - strtotime(($member['created_at'] ?? 'now') . ' UTC')) / (365.25 * 86400))),
        'manual' => array_values(array_filter(explode(',', (string) ($member['manual_badges'] ?? '')))),
    ];
}

/**
 * The badges a member has earned, from their facts: [key => ['name', 'text']]. Pure, so the rules
 * can be tested on their own.
 */
function badge_rules(array $f): array
{
    $plural = static fn (int $n, string $word): string => $n . ' ' . $word . ($n === 1 ? '' : 's');
    $out = [];
    if (!empty($f['team'])) {
        $out['team'] = ['Site team', 'Helps run and look after this site.'];
    }
    if (!empty($f['verified'])) {
        $out['verified'] = ['Verified', 'Confirmed as a member of the community through Discord.'];
    }
    $swaps = (int) ($f['good_swaps'] ?? 0);
    if ($swaps >= 5) {
        $out['swaps'] = [$swaps >= 100 ? 'Swap legend' : ($swaps >= 25 ? 'Super swapper' : 'Good swapper'),
            $plural($swaps, 'good swap') . ': meet-ups both people said went well.'];
    }
    if (($f['meetups_kept'] ?? 0) >= BADGE_SHOWS_UP_MIN && (int) ($f['meetups_missed'] ?? 0) === 0) {
        $out['shows_up'] = ['Shows up', 'Kept every meet-up they agreed in the last ' . BADGE_SHOWS_UP_MONTHS . ' months.'];
    }
    if (in_array($f['reply_label'] ?? '', ['Usually replies within an hour', 'Usually replies within a few hours'], true)) {
        $out['quick'] = ['Quick to reply', $f['reply_label'] . '.'];
    }
    if (($f['free_given'] ?? 0) >= 5) {
        $out['gifter'] = ['Gifter', 'Has given away ' . $plural((int) $f['free_given'], 'item') . ' for free.'];
    }
    if (($f['skills_shared'] ?? 0) >= 3) {
        $out['skills'] = ['Skill sharer', 'Has shared their time and skills ' . $plural((int) $f['skills_shared'], 'time') . '.'];
    }
    if (($f['donations'] ?? 0) >= 1) {
        $out['giving'] = ['Giving back', 'Has given part of a sale to charity.'];
    }
    if (($f['wishes'] ?? 0) >= 1) {
        $out['wishes'] = ['Wish granter', 'Found something a member was looking for in a wanted post.'];
    }
    if (($f['events'] ?? 0) >= 3) {
        $out['events'] = ['Event regular', 'Has been to ' . $plural((int) $f['events'], 'swap event') . '.'];
    }
    if (($f['bundles_cleared'] ?? 0) >= 1) {
        $out['clear_out'] = ['Clear-out champion', 'Found new homes for a whole bundle of 5 or more items.'];
    }
    $total = (int) ($f['listings_total'] ?? 0);
    if ($total >= 5 && ($f['listings_complete'] ?? 0) >= 0.8 * $total) {
        $out['lister'] = ['Great lister', 'Their listings have photos and helpful descriptions.'];
    }
    $photos = (int) ($f['photos_total'] ?? 0);
    if ($photos >= 5 && ($f['photos_described'] ?? 0) >= 0.8 * $photos) {
        $out['describes'] = ['Describes photos', 'Writes descriptions of their photos for members who use screen readers.'];
    }
    $years = (int) ($f['years'] ?? 0);
    if ($years >= 1) {
        $tier = $years >= 5 ? 5 : ($years >= 2 ? 2 : 1);
        $out['years'] = [$plural($tier, 'year') . ($tier > 1 ? '+' : ''), 'A member for ' . ($years >= 2 ? 'over ' : '') . $plural($years >= 2 ? $years : 1, 'year') . '.'];
    }
    // Given by an admin: kept as earned if they've earned it anyway (with its own wording and tier).
    foreach (giveable_badges() as $key => $badge) {
        if (in_array($key, $f['manual'] ?? [], true) && !isset($out[$key])) {
            $out[$key] = $badge;
        }
    }
    // In the fixed display order.
    return array_intersect_key(array_replace(array_fill_keys(array_keys(PROFILE_BADGES), null), $out), $out);
}

/** The badges a member has chosen to hide (or 'all'). */
function hidden_badges(array $member): array
{
    return array_values(array_filter(explode(',', (string) ($member['hidden_badges'] ?? ''))));
}

/** The badges to show on a member's profile: earned, and not hidden by them. */
function visible_badges(array $member, ?array $earned = null): array
{
    $hidden = hidden_badges($member);
    if (in_array('all', $hidden, true)) {
        return [];
    }
    return array_diff_key($earned ?? badge_rules(badge_facts($member)), array_flip([...$hidden, ...site_disabled_badges()]));
}

/**
 * The row of badges by a name, like Discord's: small tiles that show their name and meaning on
 * hover, keyboard focus or tap. Screen readers get the same words as a list.
 */
function render_profile_badges(array $badges): string
{
    if (!$badges) {
        return '';
    }
    $html = '<ul class="profile-badges" aria-label="Badges">';
    foreach ($badges as $key => [$name, $text]) {
        [$icon, $tone] = PROFILE_BADGES[$key];
        $html .= '<li class="pbadge pbadge-' . e($tone) . '" tabindex="0">'
            . '<span class="pbadge-icon" aria-hidden="true">' . $icon . '</span>'
            . '<span class="pbadge-tip"><strong>' . e($name) . '</strong> ' . e($text) . '</span>'
            . '</li>';
    }
    return $html . '</ul>';
}
