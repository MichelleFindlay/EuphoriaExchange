<?php
declare(strict_types=1);

function normalize_detail_search_filters(mixed $source, string $category, string $subcategory): array
{
    if ($category === '' || !is_array($source)) {
        return [];
    }

    $fields = listing_detail_field_catalog()[$category] ?? [];
    if ($subcategory !== '') {
        $fields = array_filter(
            $fields,
            static fn (array $field): bool => empty($field['subcategories'])
                || in_array($subcategory, $field['subcategories'], true)
        );
    }
    $filters = [];
    foreach ($fields as $key => $_field) {
        $value = $source[$key] ?? '';
        if (!is_scalar($value)) {
            continue;
        }
        $value = mb_substr(trim((string) $value), 0, 100);
        if ($value !== '') {
            $filters[$key] = $value;
        }
    }
    return $filters;
}

function listing_detail_filter_query(array $filters): array
{
    $allowed = [];
    foreach (listing_detail_field_catalog() as $fields) {
        $allowed += array_fill_keys(array_keys($fields), true);
    }

    $where = [];
    $params = [];
    foreach ($filters as $key => $value) {
        if (!is_string($key) || !isset($allowed[$key]) || !is_scalar($value) || (string) $value === '') {
            continue;
        }
        $where[] = "JSON_UNQUOTE(JSON_EXTRACT(l.details, '$." . $key . "')) LIKE ?";
        $params[] = '%' . like_escape((string) $value) . '%';
    }
    return [$where, $params];
}

/** Words MySQL/MariaDB full-text search ignores (InnoDB's default list), so they're left out of searches. */
const SEARCH_STOPWORDS = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in',
    'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];

/**
 * The search box as SQL. With the full-text index (listings_search), each word of three or
 * more letters must appear, as a whole word or the start of one ("boot" finds "boots"),
 * which stays fast as listings grow. Shorter words ("M", "UK 9") are matched as text.
 * Without the index, or for a search of only short words, it falls back to LIKE.
 * $fulltext is passed in by tests; normally it comes from the search_fulltext setting.
 */
function listing_search_clause(string $q, ?bool $fulltext = null): array
{
    $fulltext ??= function_exists('setting') && setting('search_fulltext') === '1';
    $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($q)) ?: [], 'strlen'));
    $long = array_values(array_unique(array_filter($words,
        static fn (string $w): bool => mb_strlen($w) >= 3 && !in_array($w, SEARCH_STOPWORDS, true))));
    if (!$fulltext || !$long) {
        $like = '%' . like_escape($q) . '%';
        return ['(l.title LIKE ? OR l.description LIKE ? OR l.size LIKE ? OR l.item_condition LIKE ? OR l.details LIKE ?)',
            [$like, $like, $like, $like, $like]];
    }
    $clauses = ['MATCH(l.title, l.description, l.size, l.swap_for, l.details) AGAINST (? IN BOOLEAN MODE)'];
    $params = [implode(' ', array_map(static fn (string $w): string => '+' . $w . '*', $long))];
    foreach (array_unique(array_filter($words, static fn (string $w): bool => mb_strlen($w) < 3)) as $short) {
        $clauses[] = "CONCAT_WS(' ', l.title, l.description, l.size, COALESCE(l.details, '')) LIKE ?";
        $params[] = '%' . like_escape($short) . '%';
    }
    return ['(' . implode(' AND ', $clauses) . ')', $params];
}

/** Detail fields searched by the general Brand, Colour and Material filters (any category). */
const BRAND_DETAIL_KEYS = ['brand', 'brand_model', 'make_model', 'author'];
const COLOUR_DETAIL_KEYS = ['colour', 'accessory_colour', 'shade'];
const MATERIAL_DETAIL_KEYS = ['material', 'accessory_material', 'craft_quantity_material'];

/**
 * Brand, colour, material and price filters, shared by browsing and saved searches.
 * $c holds 'brand', 'colour', 'material' (text) and 'price_min', 'price_max' (pence, 0 = none).
 * Returns [where clauses, params].
 */
function browse_extra_filters(array $c): array
{
    $where = [];
    $params = [];
    foreach (['brand' => BRAND_DETAIL_KEYS, 'colour' => COLOUR_DETAIL_KEYS, 'material' => MATERIAL_DETAIL_KEYS] as $field => $keys) {
        $value = trim((string) ($c[$field] ?? ''));
        if ($value === '') {
            continue;
        }
        $like = '%' . like_escape($value) . '%';
        $where[] = '(' . implode(' OR ', array_map(
            static fn (string $k): string => "JSON_UNQUOTE(JSON_EXTRACT(l.details, '$.{$k}')) LIKE ?",
            $keys
        )) . ')';
        array_push($params, ...array_fill(0, count($keys), $like));
    }
    $min = (int) ($c['price_min'] ?? 0);
    $max = (int) ($c['price_max'] ?? 0);
    if ($min > 0) {
        $where[] = "(l.kind = 'sell' AND l.price_pence >= ?)";
        $params[] = $min;
    }
    if ($max > 0) {
        // Free items count as £0, so they're included under any maximum.
        $where[] = "(l.kind = 'free' OR (l.kind = 'sell' AND l.price_pence <= ?))";
        $params[] = $max;
    }
    return [$where, $params];
}

/**
 * The listings a visitor may see when browsing or searching: live, in switched-on categories,
 * from members who aren't suspended or paused, minus members blocked either way (admins see
 * past blocks) and, for members, their muted words and categories.
 * Returns [where clauses, params, whether a mute filter applies]. Needs "listings l JOIN users u".
 */
function browse_visible_where(?array $viewer): array
{
    $available = [];
    $params = [];
    foreach (enabled_categories() as $slug => $category) {
        $available[] = '(l.category = ? AND l.subcategory IN (' . implode(',', array_fill(0, count($category['subs']), '?')) . '))';
        $params[] = $slug;
        array_push($params, ...array_keys($category['subs']));
    }
    // paused_at: a book its owner has put away for now (book_lib.php).
    $where = ["l.status = 'active'", 'l.paused_at IS NULL', 'u.is_banned = 0', 'u.listings_paused_at IS NULL',
        $available ? '(' . implode(' OR ', $available) . ')' : '0 = 1'];
    [$blockSql, $blockParams] = member_listing_visibility_filter($viewer && !is_admin($viewer) ? (int) $viewer['id'] : 0);
    if ($blockSql !== '') {
        $where[] = $blockSql;
        array_push($params, ...$blockParams);
    }
    [$muteSql, $muteParams] = $viewer && is_approved($viewer) ? muted_listing_filter($viewer) : ['', []];
    if ($muteSql !== '') {
        $where[] = $muteSql;
        array_push($params, ...$muteParams);
    }
    return [$where, $params, $muteSql !== ''];
}

/** The filter-bar lists filled from listings (see browse_facets()). */
const BROWSE_FACETS = ['kind', 'condition', 'size', 'brand', 'colour', 'material', 'area'];
/** How many listings browse_facets() reads, newest first, and how many values each list shows. */
const BROWSE_FACET_ROW_LIMIT = 3000;
const BROWSE_FACET_LIST_LIMIT = 40;

/**
 * Pick-lists for the browse filter bar, from the listings a visitor could see.
 * $baseWhereSql/$baseParams are every filter except the ones with a list; $facetWhere holds
 * those ([sql, params] by facet name). Each list counts the listings the *other* filters leave,
 * so picking a brand still shows the other brands, but narrows the colours.
 */
function browse_facets(string $baseWhereSql, array $baseParams, array $facetWhere): array
{
    $flags = '';
    $params = [];
    foreach ($facetWhere as $facet => [$sql, $facetParams]) {
        if (!in_array($facet, BROWSE_FACETS, true)) {
            continue;
        }
        $flags .= ", ($sql) AS m_$facet";
        array_push($params, ...$facetParams);
    }
    try {
        $stmt = db()->prepare("SELECT l.kind, l.item_condition, l.size, l.details, l.show_area, l.area_shown$flags
            FROM listings l JOIN users u ON u.id = l.user_id WHERE $baseWhereSql
            ORDER BY l.created_at DESC LIMIT " . BROWSE_FACET_ROW_LIMIT);
        $stmt->execute([...$params, ...$baseParams]);
        return browse_facet_counts($stmt->fetchAll(), array_keys($facetWhere));
    } catch (PDOException $ex) {
        error_log('Euphoria Exchange: could not build browse filter lists: ' . $ex->getMessage());
        return browse_facet_counts([], []);
    }
}

/**
 * Counts each facet's values over $rows (listing rows with m_<facet> flags for the $active
 * filters). Returns facet => list of ['value' => ..., 'label' => ..., 'count' => n], most
 * listings first. Text values are grouped ignoring case and shown in their most used spelling.
 */
function browse_facet_counts(array $rows, array $active): array
{
    $tally = array_fill_keys(BROWSE_FACETS, []);
    foreach ($rows as $row) {
        try {
            $details = listing_detail_values($row);
        } catch (JsonException) {
            $details = [];
        }
        foreach (BROWSE_FACETS as $facet) {
            foreach ($active as $other) {
                if ($other !== $facet && empty($row['m_' . $other])) {
                    continue 2; // another filter rules this listing out
                }
            }
            $values = match ($facet) {
                'kind' => [(string) ($row['kind'] ?? '')],
                'condition' => [(string) ($row['item_condition'] ?? '')],
                'size' => preg_split('/\s*[,;\/|\r\n]+\s*/u', (string) ($row['size'] ?? '')) ?: [],
                'area' => !empty($row['show_area']) ? [(string) ($row['area_shown'] ?? '')] : [],
                default => array_map(
                    static fn (string $k): string => $details[$k] ?? '',
                    match ($facet) { 'brand' => BRAND_DETAIL_KEYS, 'colour' => COLOUR_DETAIL_KEYS, default => MATERIAL_DETAIL_KEYS }
                ),
            };
            $seen = [];
            foreach ($values as $value) {
                $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
                $key = mb_strtolower($value);
                if ($value === '' || mb_strlen($value) > 60 || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $tally[$facet][$key]['count'] = ($tally[$facet][$key]['count'] ?? 0) + 1;
                $tally[$facet][$key]['spellings'][$value] = ($tally[$facet][$key]['spellings'][$value] ?? 0) + 1;
            }
        }
    }
    $lists = [];
    foreach ($tally as $facet => $entries) {
        $list = [];
        foreach ($entries as $entry) {
            arsort($entry['spellings']);
            $label = (string) array_key_first($entry['spellings']);
            $list[] = ['value' => $label, 'label' => $label, 'count' => $entry['count']];
        }
        usort($list, static fn (array $a, array $b): int => [$b['count'], mb_strtolower($a['label'])] <=> [$a['count'], mb_strtolower($b['label'])]);
        $lists[$facet] = array_slice($list, 0, BROWSE_FACET_LIST_LIMIT);
    }
    return $lists;
}

/** A facet list as value => count, for looking up the count of a known option. */
function browse_facet_count_map(array $list): array
{
    $map = [];
    foreach ($list as $item) {
        $map[$item['value']] = $item['count'];
    }
    return $map;
}

/** A price filter box ("12", "12.50", "£12") as pence, or 0 if empty or invalid. */
function price_filter_pence(string $value): int
{
    return $value === '' ? 0 : (parse_money($value) ?? 0);
}

function normalize_saved_search(array $source): array
{
    $enabled = enabled_categories();
    $category = input($source, 'cat', 50);
    if (!isset($enabled[$category])) {
        $category = '';
    }
    $subcategory = input($source, 'sub', 50);
    if ($category === '' || !isset($enabled[$category]['subs'][$subcategory])) {
        $subcategory = '';
    }
    $kind = input($source, 'kind', 10);
    if (!isset(LISTING_KINDS[$kind])) {
        $kind = '';
    }
    $condition = input($source, 'condition', 20);
    if (!isset(CONDITIONS[$condition])) {
        $condition = '';
    }
    $meetupValue = $source['meetup'] ?? 0;
    $meetupId = is_scalar($meetupValue) ? max(0, (int) $meetupValue) : 0;
    if ($meetupId) {
        $meetup = find_meetup($meetupId);
        if (!$meetup || !$meetup['is_current']) {
            $meetupId = 0;
        }
    }
    return [
        'cat' => $category,
        'sub' => $subcategory,
        'kind' => $kind,
        'condition' => $condition,
        'size' => input($source, 'size', 60),
        'q' => input($source, 'q', 100),
        'area' => input($source, 'area', 100),
        'meetup' => $meetupId,
        'details' => normalize_detail_search_filters($source['details'] ?? [], $category, $subcategory),
        'brand' => input($source, 'brand', 60),
        'colour' => input($source, 'colour', 60),
        'material' => input($source, 'material', 60),
        'price_min' => price_filter_pence(input($source, 'price_min', 12)),
        'price_max' => price_filter_pence(input($source, 'price_max', 12)),
        // "In my sizes": the member's sizes at the time of matching (Account → Sizes), so changing
        // them changes what the search finds. Browse calls this "Fits me" (might_fit=1).
        'my_sizes' => !empty($source['my_sizes']) || input($source, 'might_fit', 1) === '1' ? 1 : 0,
    ];
}

/** Every saved-search setting, empty: for reading searches saved before a setting existed. */
function saved_search_defaults(): array
{
    return [
        'cat' => '', 'sub' => '', 'kind' => '', 'condition' => '', 'size' => '',
        'q' => '', 'area' => '', 'meetup' => 0, 'details' => [],
        'brand' => '', 'colour' => '', 'material' => '', 'price_min' => 0, 'price_max' => 0, 'my_sizes' => 0,
    ];
}

/** A saved search as stored, with any missing settings filled in. */
function decode_saved_search(string $json): ?array
{
    $decoded = json_decode($json, true);
    if (!is_array($decoded)) {
        return null;
    }
    $criteria = array_replace(saved_search_defaults(), $decoded);
    if (!is_array($criteria['details'])) {
        $criteria['details'] = [];
    }
    return $criteria;
}

/** The browse page address for a saved search (my_sizes is "Fits me" there). */
function saved_search_url(array $criteria): string
{
    if (!empty($criteria['my_sizes'])) {
        $criteria['might_fit'] = '1';
    }
    unset($criteria['my_sizes']);
    return './?' . http_build_query(array_filter($criteria, static fn ($value): bool => is_array($value)
        ? $value !== []
        : ($value !== '' && $value !== 0)));
}

function saved_search_name(array $criteria): string
{
    return mb_substr(implode(' · ', array_column(saved_search_chips($criteria), 'label')) ?: 'All listings', 0, 120);
}

/**
 * A saved search's filters as chips, like the ones on Browse: each ['label' => ..., 'key' => ...],
 * where the key names what saved_search_without() clears ("brand", "price", "details:author"...).
 */
function saved_search_chips(array $criteria): array
{
    $criteria = array_replace(saved_search_defaults(), $criteria);
    $chips = [];
    if ($criteria['q'] !== '') {
        $chips[] = ['label' => '“' . $criteria['q'] . '”', 'key' => 'q'];
    }
    if ($criteria['sub'] !== '') {
        $chips[] = ['label' => subcategory_name($criteria['cat'], $criteria['sub']), 'key' => 'sub'];
    } elseif ($criteria['cat'] !== '') {
        $chips[] = ['label' => category_name($criteria['cat']), 'key' => 'cat'];
    }
    if ($criteria['area'] !== '') {
        $chips[] = ['label' => $criteria['area'], 'key' => 'area'];
    }
    if ($criteria['kind'] !== '' && isset(LISTING_KINDS[$criteria['kind']])) {
        $chips[] = ['label' => LISTING_KINDS[$criteria['kind']], 'key' => 'kind'];
    }
    if ($criteria['condition'] !== '' && isset(CONDITIONS[$criteria['condition']])) {
        $chips[] = ['label' => CONDITIONS[$criteria['condition']], 'key' => 'condition'];
    }
    if ($criteria['size'] !== '') {
        $chips[] = ['label' => 'Size ' . $criteria['size'], 'key' => 'size'];
    }
    if (!empty($criteria['my_sizes'])) {
        $chips[] = ['label' => 'In my sizes', 'key' => 'my_sizes'];
    }
    foreach (['brand' => 'Brand', 'colour' => 'Colour', 'material' => 'Material'] as $key => $label) {
        if (($criteria[$key] ?? '') !== '') {
            $chips[] = ['label' => $label . ': ' . $criteria[$key], 'key' => $key];
        }
    }
    if (!empty($criteria['price_min']) || !empty($criteria['price_max'])) {
        $chips[] = ['label' => !empty($criteria['price_max'])
            ? (!empty($criteria['price_min']) ? money((int) $criteria['price_min']) . '–' . money((int) $criteria['price_max']) : 'Up to ' . money((int) $criteria['price_max']))
            : 'From ' . money((int) $criteria['price_min']), 'key' => 'price'];
    }
    if ($criteria['meetup'] && function_exists('find_meetup') && ($meetup = find_meetup((int) $criteria['meetup']))) {
        $chips[] = ['label' => meetup_label($meetup), 'key' => 'meetup'];
    }
    foreach (is_array($criteria['details']) ? $criteria['details'] : [] as $key => $value) {
        foreach (listing_detail_field_catalog() as $fields) {
            if (isset($fields[$key])) {
                $chips[] = ['label' => $fields[$key]['label'] . ': ' . $value, 'key' => 'details:' . $key];
                break;
            }
        }
    }
    return $chips;
}

/** A saved search with one chip's filter taken off (see saved_search_chips()). */
function saved_search_without(array $criteria, string $key): array
{
    $criteria = array_replace(saved_search_defaults(), $criteria);
    $defaults = saved_search_defaults();
    if (str_starts_with($key, 'details:')) {
        unset($criteria['details'][substr($key, 8)]);
    } elseif ($key === 'price') {
        $criteria['price_min'] = $criteria['price_max'] = 0;
    } elseif ($key === 'cat') {
        $criteria['cat'] = $criteria['sub'] = '';
        $criteria['details'] = []; // details belong to a category
    } elseif ($key === 'sub') {
        $criteria['sub'] = '';
        $criteria['details'] = [];
    } elseif (array_key_exists($key, $defaults)) {
        $criteria[$key] = $defaults[$key];
    }
    return $criteria;
}

/**
 * Returns a parameterized query for recent active listings matching saved criteria.
 * Pass the member's row as $member to leave out listings they've muted, and $ownerId for only
 * one member's listings (swap matches, swap_match_lib.php).
 */
function saved_search_query(array $criteria, int $userId, ?string $createdAfter = null, ?array $member = null, ?int $ownerId = null): array
{
    [$blockSql, $blockParams] = member_listing_visibility_filter($userId);
    $where = [
        "l.status = 'active'",
        'l.reserved = 0',
        'u.is_banned = 0',
        'u.listings_paused_at IS NULL',
        'l.user_id <> ?',
        $blockSql,
    ];
    $params = [$userId, ...$blockParams];
    if ($criteria['cat'] !== '') {
        $where[] = 'l.category = ?';
        $params[] = $criteria['cat'];
    }
    if ($criteria['sub'] !== '') {
        $where[] = 'l.subcategory = ?';
        $params[] = $criteria['sub'];
    }
    if ($criteria['kind'] !== '') {
        $where[] = 'l.kind = ?';
        $params[] = $criteria['kind'];
    }
    if (($criteria['condition'] ?? '') !== '') {
        $where[] = 'l.item_condition = ?';
        $params[] = $criteria['condition'];
    }
    if (($criteria['size'] ?? '') !== '') {
        [$sizeSql, $sizeParam] = size_filter_clause($criteria['size']); // whole sizes only
        $where[] = $sizeSql;
        $params[] = $sizeParam;
    }
    if ($criteria['q'] !== '') {
        [$searchSql, $searchParams] = listing_search_clause($criteria['q']);
        $where[] = $searchSql;
        array_push($params, ...$searchParams);
    }
    if ($criteria['area'] !== '') {
        $where[] = 'l.show_area = 1 AND l.area_shown LIKE ?'; // only the part listers chose to show is searchable
        $params[] = '%' . like_escape($criteria['area']) . '%';
    }
    if ($criteria['meetup']) {
        $where[] = 'EXISTS (SELECT 1 FROM listing_meetups lm WHERE lm.listing_id = l.id AND lm.meetup_id = ?)';
        $params[] = (int) $criteria['meetup'];
    }
    [$extraWhere, $extraParams] = browse_extra_filters($criteria);
    array_push($where, ...$extraWhere);
    array_push($params, ...$extraParams);
    [$detailWhere, $detailParams] = listing_detail_filter_query($criteria['details'] ?? []);
    array_push($where, ...$detailWhere);
    array_push($params, ...$detailParams);
    if (!empty($criteria['my_sizes'])) {
        // With no sizes saved (or no member to read them from), "in my sizes" matches nothing.
        [$sizeSql, $sizeParams] = $member !== null ? size_profile_filter($member) : ['', []];
        $where[] = $sizeSql !== '' ? $sizeSql : '0 = 1';
        array_push($params, ...$sizeParams);
    }
    if ($member !== null) {
        [$muteSql, $muteParams] = muted_listing_filter($member);
        if ($muteSql !== '') {
            $where[] = $muteSql;
            array_push($params, ...$muteParams);
        }
    }
    if ($createdAfter !== null) {
        $where[] = 'l.created_at > ?';
        $params[] = $createdAfter;
    }
    if ($ownerId !== null) {
        $where[] = 'l.user_id = ?';
        $params[] = $ownerId;
    }
    return [
        'SELECT l.id, l.title, l.area_shown, l.show_area, l.price_pence, l.kind, l.created_at, l.user_id
         FROM listings l JOIN users u ON u.id = l.user_id
         WHERE ' . implode(' AND ', $where) . '
         ORDER BY l.created_at DESC, l.id DESC LIMIT 20',
        $params,
    ];
}

/* ---------- Instant alerts ("tell me as soon as something matches") ---------- */

const SAVED_SEARCH_ALERT_MINUTES = 10;  // without cron, check this often during normal browsing
const SAVED_SEARCH_ALERTS_PER_RUN = 3;  // alerts per search per check; more are summed up in one

/**
 * Checks saved searches with instant alerts for listings that appeared since they were last
 * checked, and tells each member by notification and push alert (the weekly email digest still
 * includes them). Mutes, blocks and "in my sizes" are applied as in the digest. Returns alerts sent.
 */
function saved_search_alert_scan(): int
{
    $now = gmdate('Y-m-d H:i:s');
    $searches = db()->query(
        "SELECT s.id AS search_id, s.user_id, s.name, s.criteria, s.alert_checked_at,
                u.muted_words, u.muted_categories, u.size_clothing, u.size_shoes, u.size_gear, u.measurements
         FROM saved_searches s JOIN users u ON u.id = s.user_id
         WHERE s.alert_now = 1 AND u.approval = 'approved' AND u.is_banned = 0
         ORDER BY s.alert_checked_at IS NOT NULL, s.alert_checked_at LIMIT 500"
    )->fetchAll();
    $mark = db()->prepare('UPDATE saved_searches SET alert_checked_at = ? WHERE id = ?');
    $sent = 0;
    foreach ($searches as $search) {
        $mark->execute([$now, (int) $search['search_id']]);
        $criteria = decode_saved_search((string) $search['criteria']);
        if ($criteria === null || $search['alert_checked_at'] === null) {
            continue; // just switched on: start from now rather than alerting about older listings
        }
        [$sql, $params] = saved_search_query($criteria, (int) $search['user_id'], (string) $search['alert_checked_at'], $search);
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $matches = array_values(array_filter($stmt->fetchAll(), static fn (array $l): bool => $l['created_at'] <= $now));
        if (!$matches) {
            continue;
        }
        $userId = (int) $search['user_id'];
        foreach (array_slice($matches, 0, SAVED_SEARCH_ALERTS_PER_RUN) as $listing) {
            $body = '“' . $listing['title'] . '” was just listed and matches your saved search “' . $search['name'] . '”.';
            $link = 'listing?id=' . (int) $listing['id'];
            create_notification($userId, 'saved_search', 'New match for a saved search', $body, $link);
            send_push_to_user($userId, 'New match for a saved search', $body, site_url($link), 'search-' . (int) $search['search_id'] . '-' . (int) $listing['id']);
            $sent++;
        }
        if (($more = count($matches) - SAVED_SEARCH_ALERTS_PER_RUN) > 0) {
            $body = $more . ' more new ' . ($more === 1 ? 'listing matches' : 'listings match') . ' your saved search “' . $search['name'] . '”.';
            create_notification($userId, 'saved_search', 'More matches for a saved search', $body, saved_search_url($criteria));
            $sent++;
        }
    }
    set_setting('saved_search_alert_last', $now);
    return $sent;
}

/** When cron isn't running, check instant alerts every few minutes during normal browsing instead. */
function maybe_run_saved_search_alerts(): void
{
    if ((function_exists('demo_active') && demo_active()) || (function_exists('cron_running') && cron_running())) {
        return;
    }
    $last = setting('saved_search_alert_last') ?? '';
    if ($last !== '' && strtotime($last . ' UTC') > time() - SAVED_SEARCH_ALERT_MINUTES * 60) {
        return;
    }
    try {
        set_setting('saved_search_alert_last', gmdate('Y-m-d H:i:s')); // first, so parallel page views don't all check
        saved_search_alert_scan();
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: saved search alerts failed: ' . $ex->getMessage());
    }
}
