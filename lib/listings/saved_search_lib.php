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
    ];
}

function saved_search_name(array $criteria): string
{
    $parts = [];
    if ($criteria['q'] !== '') {
        $parts[] = '“' . $criteria['q'] . '”';
    }
    if ($criteria['sub'] !== '') {
        $parts[] = subcategory_name($criteria['cat'], $criteria['sub']);
    } elseif ($criteria['cat'] !== '') {
        $parts[] = category_name($criteria['cat']);
    }
    if ($criteria['area'] !== '') {
        $parts[] = $criteria['area'];
    }
    if ($criteria['kind'] !== '') {
        $parts[] = LISTING_KINDS[$criteria['kind']];
    }
    if ($criteria['condition'] !== '') {
        $parts[] = CONDITIONS[$criteria['condition']];
    }
    if ($criteria['size'] !== '') {
        $parts[] = 'Size ' . $criteria['size'];
    }
    foreach (['brand' => 'Brand', 'colour' => 'Colour', 'material' => 'Material'] as $key => $label) {
        if (($criteria[$key] ?? '') !== '') {
            $parts[] = $label . ': ' . $criteria[$key];
        }
    }
    if (!empty($criteria['price_min']) || !empty($criteria['price_max'])) {
        $parts[] = !empty($criteria['price_max'])
            ? (!empty($criteria['price_min']) ? money((int) $criteria['price_min']) . '–' . money((int) $criteria['price_max']) : 'Up to ' . money((int) $criteria['price_max']))
            : 'From ' . money((int) $criteria['price_min']);
    }
    if ($criteria['meetup']) {
        $meetup = find_meetup((int) $criteria['meetup']);
        if ($meetup) {
            $parts[] = meetup_label($meetup);
        }
    }
    foreach ($criteria['details'] ?? [] as $key => $value) {
        foreach (listing_detail_field_catalog() as $fields) {
            if (isset($fields[$key])) {
                $parts[] = $fields[$key]['label'] . ': ' . $value;
                break;
            }
        }
    }
    return mb_substr(implode(' · ', $parts) ?: 'All listings', 0, 120);
}

/**
 * Returns a parameterized query for recent active listings matching saved criteria.
 * Pass the member's row as $member to leave out listings they've muted.
 */
function saved_search_query(array $criteria, int $userId, ?string $createdAfter = null, ?array $member = null): array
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
        $where[] = 'l.show_area = 1 AND l.area LIKE ?'; // hidden areas are never searchable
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
    return [
        'SELECT l.id, l.title, l.area, l.show_area, l.price_pence, l.kind, l.created_at
         FROM listings l JOIN users u ON u.id = l.user_id
         WHERE ' . implode(' AND ', $where) . '
         ORDER BY l.created_at DESC, l.id DESC LIMIT 20',
        $params,
    ];
}
