<?php
declare(strict_types=1);

/*
 * Swap matches: "you both have something the other wants". One of my swap listings matches
 * something another member is looking for, and one of their swap listings matches something I'm
 * looking for.
 *
 * What someone is looking for: their open wanted posts (public anyway) and their saved searches.
 * My own saved searches always count for me. Another member's saved searches are private, and can
 * say a lot about someone (a binder, breast forms), so they only count when that member has
 * chosen "Let my saved searches suggest swaps" (users.swap_match_searches), and even then the
 * search itself is never shown: only "they're looking for something like this".
 *
 * Worked out when the page is opened, from what's live now: nothing is stored.
 */

const SWAP_MATCH_MEMBERS = 30;        // most members checked for a match on one page
const SWAP_MATCH_WANTS = 20;          // most wanted posts and saved searches used per member
const SWAP_MATCH_SHOWN_PER_SIDE = 4;  // listings shown on each side of a match

function swap_matches_enabled(): bool
{
    return feature_on('swap_matches');
}

/**
 * What a member is looking for: [['type' => 'wanted'|'search', 'label', 'id', 'wanted' or 'criteria'], ...].
 * $ownSearches: include their saved searches whether or not they've allowed it (true for the viewer themself).
 */
function swap_wants(array $member, bool $ownSearches): array
{
    $uid = (int) $member['id'];
    $wants = [];
    if (function_exists('wanted_enabled') && wanted_enabled()) {
        $stmt = db()->prepare("SELECT * FROM wanted_posts WHERE user_id = ? AND status = 'open' ORDER BY created_at DESC LIMIT " . SWAP_MATCH_WANTS);
        $stmt->execute([$uid]);
        foreach ($stmt->fetchAll() as $w) {
            if (!is_service_category((string) $w['category'])) { // skills are time-swaps, not things to swap
                $wants[] = ['type' => 'wanted', 'label' => (string) $w['title'], 'id' => (int) $w['id'], 'wanted' => $w];
            }
        }
    }
    if ($ownSearches || !empty($member['swap_match_searches'])) {
        $stmt = db()->prepare('SELECT id, name, criteria FROM saved_searches WHERE user_id = ? ORDER BY created_at DESC LIMIT ' . SWAP_MATCH_WANTS);
        $stmt->execute([$uid]);
        foreach ($stmt->fetchAll() as $search) {
            $criteria = decode_saved_search((string) $search['criteria']);
            // A search only for things for sale (or free) isn't looking for a swap.
            if ($criteria !== null && in_array($criteria['kind'], ['', 'swap'], true)) {
                $wants[] = ['type' => 'search', 'label' => (string) $search['name'], 'id' => (int) $search['id'], 'criteria' => ['kind' => 'swap'] + $criteria];
            }
        }
    }
    return array_slice($wants, 0, SWAP_MATCH_WANTS * 2);
}

/**
 * Live swap listings that match one of $wanter's wants: anyone's but the wanter's, or only
 * $ownerId's. Blocks either way and the wanter's mutes are respected. Rows: id, title, user_id…
 */
function swap_listings_for_want(array $want, array $wanter, ?int $ownerId = null): array
{
    $wanterId = (int) $wanter['id'];
    if ($want['type'] === 'search') {
        [$sql, $params] = saved_search_query($want['criteria'], $wanterId, null, $wanter, $ownerId);
    } else {
        $w = $want['wanted'];
        [$blockSql, $blockParams] = member_listing_visibility_filter($wanterId);
        $sql = "SELECT l.id, l.title, l.area_shown, l.show_area, l.price_pence, l.kind, l.created_at, l.user_id
                FROM listings l JOIN users u ON u.id = l.user_id
                WHERE l.status = 'active' AND l.reserved = 0 AND l.kind = 'swap' AND u.is_banned = 0 AND u.listings_paused_at IS NULL
                  AND l.user_id <> ? AND {$blockSql}
                  AND l.category = ? AND (? = '' OR l.subcategory = ?)
                  AND (? = '' OR l.size = ? OR l.size LIKE CONCAT(?, ' %'))"
            . ($ownerId !== null ? ' AND l.user_id = ?' : '') . ' ORDER BY l.created_at DESC LIMIT 20';
        $params = [$wanterId, ...$blockParams, $w['category'], $w['subcategory'], $w['subcategory'],
            $w['size'], $w['size'], $w['size'], ...($ownerId !== null ? [$ownerId] : [])];
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return array_values(array_filter($stmt->fetchAll(), static fn (array $l): bool => $l['kind'] === 'swap'));
}

/**
 * The viewer's swap matches, best first: [['member' => user row, 'theirs' => [listing + 'why'],
 * 'mine' => [listing + 'why']], ...]. 'why' says which of the viewer's wants their listing
 * matched, and for the viewer's listings, the other member's wanted post (or just that they're
 * looking for something like it, for a saved search).
 */
function swap_matches(array $me): array
{
    $meId = (int) $me['id'];
    $stmt = db()->prepare("SELECT COUNT(*) FROM listings WHERE user_id = ? AND kind = 'swap' AND status = 'active' AND reserved = 0");
    $stmt->execute([$meId]);
    if (!(int) $stmt->fetchColumn()) {
        return []; // nothing of mine to swap
    }
    // Their listings I'm looking for, grouped by who listed them.
    $theirs = [];
    foreach (swap_wants($me, true) as $want) {
        foreach (swap_listings_for_want($want, $me) as $l) {
            $owner = (int) $l['user_id'];
            $theirs[$owner][(int) $l['id']] ??= $l + ['why' => []];
            $theirs[$owner][(int) $l['id']]['why'][] = ($want['type'] === 'wanted' ? 'your wanted post “' : 'your saved search “') . $want['label'] . '”';
        }
    }
    uasort($theirs, static fn (array $a, array $b): int => count($b) <=> count($a));
    $matches = [];
    $memberStmt = db()->prepare("SELECT * FROM users WHERE id = ? AND is_banned = 0 AND is_system = 0 AND approval = 'approved'");
    foreach (array_slice($theirs, 0, SWAP_MATCH_MEMBERS, true) as $ownerId => $theirListings) {
        $memberStmt->execute([$ownerId]);
        $member = $memberStmt->fetch();
        if (!$member) {
            continue;
        }
        // My listings they're looking for.
        $mine = [];
        foreach (swap_wants($member, false) as $want) {
            foreach (swap_listings_for_want($want, $member, $meId) as $l) {
                $mine[(int) $l['id']] ??= $l + ['why' => []];
                $mine[(int) $l['id']]['why'][] = $want['type'] === 'wanted'
                    ? 'their wanted post “' . $want['label'] . '”'
                    : 'something they\'re looking for';
            }
        }
        if ($mine) {
            $matches[] = [
                'member' => $member,
                'theirs' => array_slice(array_map(static fn (array $l): array => ['why' => array_values(array_unique($l['why']))] + $l, array_values($theirListings)), 0, SWAP_MATCH_SHOWN_PER_SIDE),
                'mine' => array_slice(array_map(static fn (array $l): array => ['why' => array_values(array_unique($l['why']))] + $l, array_values($mine)), 0, SWAP_MATCH_SHOWN_PER_SIDE),
            ];
        }
    }
    return $matches;
}

/** "your wanted post “Boots” and your saved search “Size 9”". */
function swap_match_reasons(array $why): string
{
    $why = array_values(array_unique($why));
    return count($why) < 2 ? (string) ($why[0] ?? '') : implode(', ', array_slice($why, 0, -1)) . ' and ' . end($why);
}
