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

/** Returns a parameterized query for recent active listings matching saved criteria. */
function saved_search_query(array $criteria, int $userId, ?string $createdAfter = null): array
{
    [$blockSql, $blockParams] = member_listing_visibility_filter($userId);
    $where = [
        "l.status = 'active'",
        'l.reserved = 0',
        'u.is_banned = 0',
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
        $where[] = 'l.size LIKE ?';
        $params[] = '%' . like_escape($criteria['size']) . '%';
    }
    if ($criteria['q'] !== '') {
        $where[] = '(l.title LIKE ? OR l.description LIKE ? OR l.size LIKE ? OR l.item_condition LIKE ? OR l.details LIKE ?)';
        $like = '%' . like_escape($criteria['q']) . '%';
        array_push($params, $like, $like, $like, $like, $like);
    }
    if ($criteria['area'] !== '') {
        $where[] = 'l.area LIKE ?';
        $params[] = '%' . like_escape($criteria['area']) . '%';
    }
    if ($criteria['meetup']) {
        $where[] = 'EXISTS (SELECT 1 FROM listing_meetups lm WHERE lm.listing_id = l.id AND lm.meetup_id = ?)';
        $params[] = (int) $criteria['meetup'];
    }
    [$detailWhere, $detailParams] = listing_detail_filter_query($criteria['details'] ?? []);
    array_push($where, ...$detailWhere);
    array_push($params, ...$detailParams);
    if ($createdAfter !== null) {
        $where[] = 'l.created_at > ?';
        $params[] = $createdAfter;
    }
    return [
        'SELECT l.id, l.title, l.area, l.price_pence, l.kind, l.created_at
         FROM listings l JOIN users u ON u.id = l.user_id
         WHERE ' . implode(' AND ', $where) . '
         ORDER BY l.created_at DESC, l.id DESC LIMIT 20',
        $params,
    ];
}
