<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_member_if_locked();

$cats = enabled_categories();
$cat = input($_GET, 'cat', 50);
$sub = input($_GET, 'sub', 50);
$kind = input($_GET, 'kind', 10);
$condition = input($_GET, 'condition', 20);
$size = input($_GET, 'size', 60);
$q = input($_GET, 'q', 100);
$area = input($_GET, 'area', 100);
$brand = input($_GET, 'brand', 60);
$colour = input($_GET, 'colour', 60);
$material = input($_GET, 'material', 60);
$priceMinText = input($_GET, 'price_min', 12);
$priceMaxText = input($_GET, 'price_max', 12);
$priceMin = price_filter_pence($priceMinText);
$priceMax = price_filter_pence($priceMaxText);
$priceMinText = $priceMin ? number_format($priceMin / 100, $priceMin % 100 ? 2 : 0, '.', '') : '';
$priceMaxText = $priceMax ? number_format($priceMax / 100, $priceMax % 100 ? 2 : 0, '.', '') : '';
const BROWSE_SORTS = [
    ''           => 'Newest first',
    'price_low'  => 'Price: low to high',
    'price_high' => 'Price: high to low',
    'popular'    => 'Most favourited',
];
$sort = input($_GET, 'sort', 20);
if (!isset(BROWSE_SORTS[$sort])) {
    $sort = '';
}
$viewer = current_user();
// "Fits me" (might_fit): only what's in the sizes saved on the member's account. Turning it on
// or off is remembered on this device (a cookie), so it stays on until it's turned off;
// might_fit=1 / might_fit=0 in the address change it.
[$sizeProfileSql, $sizeProfileParams] = size_profile_filter($viewer ?? []);
$canFit = $viewer !== null && is_approved($viewer) && $sizeProfileSql !== '';
$fitsAsked = $_GET['might_fit'] ?? null;
$fitsRemembered = ($_COOKIE[FITS_ME_COOKIE] ?? '') === '1';
if ($canFit && ($fitsAsked === '1' || $fitsAsked === '0') && ($fitsAsked === '1') !== $fitsRemembered) {
    $fitsRemembered = $fitsAsked === '1';
    remember_fits_me($fitsRemembered);
}
$mightFit = $canFit && ($fitsAsked === '1' || ($fitsAsked !== '0' && $fitsRemembered));
$canViewMeetups = can_view_meetups();
$meetupId = $canViewMeetups ? (int) ($_GET['meetup'] ?? 0) : 0;
$meetup = $meetupId ? find_meetup($meetupId) : null;
if ($meetup === null || !$meetup['active']) {
    $meetup = null;
    $meetupId = 0;
}
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 24;

if (!isset($cats[$cat])) {
    $cat = '';
}
if ($cat === '' || !isset($cats[$cat]['subs'][$sub])) {
    $sub = '';
}
if (!isset(LISTING_KINDS[$kind])) {
    $kind = '';
}
if (!isset(CONDITIONS[$condition])) {
    $condition = '';
}
$detailsFilters = normalize_detail_search_filters($_GET['details'] ?? [], $cat, $sub);
$detailFilterFields = listing_detail_field_catalog()[$cat] ?? [];
if ($sub !== '') {
    $detailFilterFields = array_filter(
        $detailFilterFields,
        static fn (array $field): bool => empty($field['subcategories'])
            || in_array($sub, $field['subcategories'], true)
    );
}

// What this visitor may see at all: live listings in switched-on categories, minus blocked
// members and (for members) their muted words and categories. Shared with search suggestions.
[$visibleWhere, $visibleParams, $muted] = browse_visible_where($viewer);
$where = $visibleWhere;
$params = $visibleParams;
// "New since your last visit": a count, a filter for just those, and a tag on their cards.
$newSince = browse_new_since($viewer);
$onlyNew = $newSince !== null && ($_GET['new'] ?? '') === '1';
if ($onlyNew) {
    $where[] = 'l.created_at > ?';
    $params[] = $newSince;
}
if ($cat !== '') {
    $where[] = 'l.category = ?';
    $params[] = $cat;
}
if ($sub !== '') {
    $where[] = 'l.subcategory = ?';
    $params[] = $sub;
}
if ($mightFit) {
    $where[] = $sizeProfileSql;
    array_push($params, ...$sizeProfileParams);
}
if ($q !== '') {
    [$searchSql, $searchParams] = listing_search_clause($q); // full-text when available
    $where[] = $searchSql;
    array_push($params, ...$searchParams);
}
if ($meetupId) {
    $where[] = 'EXISTS (SELECT 1 FROM listing_meetups lm WHERE lm.listing_id = l.id AND lm.meetup_id = ?)';
    $params[] = $meetupId;
}
[$extraWhere, $extraParams] = browse_extra_filters(['price_min' => $priceMin, 'price_max' => $priceMax]);
array_push($where, ...$extraWhere);
array_push($params, ...$extraParams);
[$detailWhere, $detailParams] = listing_detail_filter_query($detailsFilters);
array_push($where, ...$detailWhere);
array_push($params, ...$detailParams);

// The filters that have a pick-list in the filter bar. They're kept apart so each list can
// count what the other filters leave (see browse_facets()); the results use all of them.
$facetWhere = [];
if ($kind !== '') {
    $facetWhere['kind'] = ['l.kind = ?', [$kind]];
}
if ($condition !== '') {
    $facetWhere['condition'] = ['l.item_condition = ?', [$condition]];
}
if ($size !== '') {
    [$sizeSql, $sizeParam] = size_filter_clause($size); // whole sizes only: "UK 1" isn't "UK 14"
    $facetWhere['size'] = [$sizeSql, [$sizeParam]];
}
if ($area !== '') {
    // only the part listers chose to show is searchable
    $facetWhere['area'] = ['l.show_area = 1 AND l.area_shown LIKE ?', ['%' . like_escape($area) . '%']];
}
foreach (['brand' => $brand, 'colour' => $colour, 'material' => $material] as $facet => $value) {
    [$facetSql, $facetParams] = browse_extra_filters([$facet => $value]);
    if ($facetSql) {
        $facetWhere[$facet] = [$facetSql[0], $facetParams];
    }
}
$baseWhereSql = implode(' AND ', $where);
$baseParams = $params;
foreach ($facetWhere as [$facetSql, $facetParams]) {
    $where[] = $facetSql;
    array_push($params, ...$facetParams);
}
$whereSql = implode(' AND ', $where);

$stmt = db()->prepare("SELECT COUNT(*) FROM listings l JOIN users u ON u.id = l.user_id WHERE $whereSql");
$stmt->execute($params);
$total = (int) $stmt->fetchColumn();
$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);
$offset = ($page - 1) * $perPage;

// Free counts as £0; swaps and time-swaps have no price, so they go last when sorting by price.
$orderSql = match ($sort) {
    'price_low'  => "(l.kind NOT IN ('sell', 'free')), CASE WHEN l.kind = 'free' THEN 0 ELSE l.price_pence END ASC, l.created_at DESC",
    'price_high' => "(l.kind NOT IN ('sell', 'free')), CASE WHEN l.kind = 'free' THEN 0 ELSE l.price_pence END DESC, l.created_at DESC",
    'popular'    => '(SELECT COUNT(*) FROM saved_listings s WHERE s.listing_id = l.id) DESC, l.created_at DESC',
    default      => 'l.created_at DESC',
};
$stmt = db()->prepare("SELECT l.* FROM listings l JOIN users u ON u.id = l.user_id WHERE $whereSql ORDER BY $orderSql, l.id DESC LIMIT $perPage OFFSET $offset");
$stmt->execute($params);
$listings = $stmt->fetchAll();
favourite_counts(array_column($listings, 'id')); // one query for every card's heart

$countStmt = db()->prepare('SELECT l.category, COUNT(*) AS n FROM listings l JOIN users u ON u.id = l.user_id WHERE '
    . implode(' AND ', $visibleWhere) . ' GROUP BY l.category');
$countStmt->execute($visibleParams);
$counts = $countStmt->fetchAll(PDO::FETCH_KEY_PAIR);

$newCount = 0;
if ($newSince !== null && !$onlyNew) {
    $newStmt = db()->prepare('SELECT COUNT(*) FROM listings l JOIN users u ON u.id = l.user_id WHERE '
        . implode(' AND ', $visibleWhere) . ' AND l.created_at > ? AND l.user_id <> ?');
    $newStmt->execute([...$visibleParams, $newSince, (int) $viewer['id']]);
    $newCount = (int) $newStmt->fetchColumn();
}

/** Build a browse URL keeping current filters, overriding some. */
$url = function (array $override) use ($cat, $sub, $kind, $condition, $size, $q, $area, $meetupId, $detailsFilters, $mightFit, $fitsRemembered,
                                    $brand, $colour, $material, $priceMinText, $priceMaxText, $sort, $onlyNew): string {
    $p = array_merge([
        'cat' => $cat, 'sub' => $sub, 'kind' => $kind, 'condition' => $condition, 'size' => $size, 'q' => $q,
        'area' => $area, 'meetup' => $meetupId, 'details' => $detailsFilters, 'might_fit' => $mightFit ? '1' : ($fitsRemembered ? '0' : ''),
        'brand' => $brand, 'colour' => $colour, 'material' => $material,
        'price_min' => $priceMinText, 'price_max' => $priceMaxText, 'sort' => $sort, 'new' => $onlyNew ? '1' : '',
    ], $override);
    if (($p['cat'] ?? '') !== $cat || ($p['sub'] ?? '') !== $sub) {
        $p['details'] = [];
    }
    if (($p['page'] ?? 1) === 1) {
        unset($p['page']);
    }
    $p = array_filter($p, fn ($v) => $v !== '' && $v !== null && $v !== 0);
    return './' . ($p ? '?' . http_build_query($p) : '');
};

$heading = $sub !== '' ? subcategory_name($cat, $sub) : ($cat !== '' ? category_name($cat) : 'Everything');
$charityImpact = charity_impact_totals();
$charityImpactTotal = array_sum(array_map(static fn (array $row): int => (int) $row['amount_pence'], $charityImpact));

// More listings as the visitor scrolls (app.js): the next page's cards only, and where the one after is.
if (($_GET['format'] ?? '') === 'cards') {
    $cardsHtml = '';
    foreach ($listings as $l) {
        $cardsHtml .= listing_card($l + ['is_new' => $newSince !== null && $l['created_at'] > $newSince && (int) $l['user_id'] !== (int) ($viewer['id'] ?? 0)]);
    }
    json_response([
        'html' => $cardsHtml,
        'page' => $page,
        'pages' => $pages,
        'shown' => min($total, $page * $perPage),
        'total' => $total,
        'next' => $page < $pages ? $url(['page' => $page + 1]) : null,
    ]);
}

render_header($cat !== '' ? $heading : ($meetup ? $meetup['name'] : ''));
?>

<?php if (!current_user() && $cat === '' && $q === '' && !$meetup): ?>
<section class="hero">
    <h2 class="hero-title">Swap, sell and share, in person.</h2>
    <p>Clothes that fit who you are, gear that helps, and skills people are happy to share. Find something nearby, message the person and meet up.</p>
    <p><a class="button" href="register">Join for free</a> <?php if (setting('demo_enabled') === '1'): ?><a class="button ghost" href="demo">Try the demo</a> <?php endif; ?><a class="button ghost" href="rules">Read the house rules</a></p>
</section>
<?php endif; ?>
<?php if ($charityImpactTotal > 0): ?>
    <?php // Folds away like "Getting started"; the choice is remembered on this device (see app.js). ?>
    <details class="charity-impact collapsible" data-collapsible="impact"<?= section_collapsed('impact') ? '' : ' open' ?>>
        <summary><h2 id="charity-impact-title">Our give-back impact <span class="impact-total"><?= e(money($charityImpactTotal)) ?></span></h2></summary>
        <p><strong><?= e(money($charityImpactTotal)) ?> donated so far</strong></p>
        <p class="meta">Totals are based on sellers confirming donations after a sale.</p>
        <ul>
            <?php foreach ($charityImpact as $impact): ?>
                <li><?= e(money((int) $impact['amount_pence'])) ?> given to <?= e($impact['charity_name']) ?></li>
            <?php endforeach; ?>
        </ul>
    </details>
<?php endif; ?>

<?php
// ---------- Filter bar data ----------
// Category-specific details that aren't already covered by Brand / Colour / Material.
$moreFields = array_diff_key($detailFilterFields, array_flip([...BRAND_DETAIL_KEYS, ...COLOUR_DETAIL_KEYS, ...MATERIAL_DETAIL_KEYS]));
$priceLabel = $priceMin || $priceMax
    ? ($priceMax ? ($priceMin ? money($priceMin) . '–' . money($priceMax) : 'Up to ' . money($priceMax)) : 'From ' . money($priceMin))
    : '';

// Active filters, each removable as a chip.
$chips = [];
if ($onlyNew) { $chips[] = ['New since your last visit', ['new' => '']]; }
if ($q !== '') { $chips[] = ['“' . $q . '”', ['q' => '']]; }
if ($cat !== '') { $chips[] = [category_name($cat), ['cat' => '', 'sub' => '']]; }
if ($sub !== '') { $chips[] = [subcategory_name($cat, $sub), ['sub' => '']]; }
if ($size !== '') { $chips[] = ['Size ' . $size, ['size' => '']]; }
if ($mightFit) { $chips[] = ['Fits me', ['might_fit' => '0']]; }
if ($brand !== '') { $chips[] = [$brand, ['brand' => '']]; }
if ($condition !== '') { $chips[] = [CONDITIONS_SHORT[$condition] ?? CONDITIONS[$condition], ['condition' => '']]; }
if ($colour !== '') { $chips[] = [$colour, ['colour' => '']]; }
if ($material !== '') { $chips[] = [$material, ['material' => '']]; }
if ($priceLabel !== '') { $chips[] = [$priceLabel, ['price_min' => '', 'price_max' => '']]; }
if ($kind !== '') { $chips[] = [LISTING_KINDS[$kind], ['kind' => '']]; }
if ($area !== '') { $chips[] = [$area, ['area' => '']]; }
if ($meetup) { $chips[] = [meetup_label($meetup), ['meetup' => 0]]; }
foreach ($detailsFilters as $key => $value) {
    $chips[] = [($detailFilterFields[$key]['label'] ?? $key) . ': ' . $value, ['details' => array_diff_key($detailsFilters, [$key => true])]];
}
$canSaveSearch = $viewer && is_approved($viewer) && $chips; // "Fits me" saves as "In my sizes"

/** One filter pill: a button that opens a small panel. */
$pill = function (string $id, string $label, bool $active, string $panel, bool $apply = false): string {
    return '<details class="filter-pill' . ($active ? ' is-active' : '') . '" id="pill-' . e($id) . '">'
        . '<summary>' . e($label) . '<svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16"><path d="M6 9l6 6 6-6"/></svg></summary>'
        . '<div class="filter-panel">' . $panel
        . ($apply ? '<button type="submit" class="button small filter-apply">Apply</button>' : '')
        . '</div></details>';
};
/** Radio options for a single-choice filter (applies straight away). With $counts, each option
    shows how many listings it would find, and options that would find none are greyed out. */
$radios = function (string $name, array $options, string $current, ?array $counts = null): string {
    $html = '';
    foreach ($options as $value => $label) {
        $value = (string) $value;
        $n = $counts === null || $value === '' ? null : ($counts[$value] ?? 0);
        $none = $n === 0 && $value !== $current;
        $html .= '<label class="filter-option' . ($none ? ' is-empty' : '') . '"><input type="radio" name="' . e($name) . '" value="' . e($value) . '" data-autosubmit'
            . ($value === $current ? ' checked' : '') . ($none ? ' disabled' : '') . '> ' . e($label)
            . ($n !== null ? ' <span class="count">' . $n . '</span>' : '') . '</label>';
    }
    return $html;
};

// Pick-lists filled from what's actually listed, counted against the other filters.
$facets = browse_facets($baseWhereSql, $baseParams, $facetWhere);
/**
 * A filter's list of values in use, as links (so it works without JavaScript), then a text box
 * for anything else. Typing in the box also narrows the list (see app.js, data-facet-filter).
 */
$facetList = function (string $param, string $current, string $anyLabel, string $inputHtml) use ($facets, $url): string {
    $items = $facets[$param] ?? [];
    $html = '';
    if ($items) {
        $html .= '<ul class="facet-list" id="facet-' . e($param) . '">'
            . '<li><a class="facet-option" href="' . e($url([$param => '', 'page' => 1])) . '"' . ($current === '' ? ' aria-current="true"' : '') . '>' . e($anyLabel) . '</a></li>';
        foreach ($items as $item) {
            $on = mb_strtolower($item['value']) === mb_strtolower($current);
            $html .= '<li><a class="facet-option" href="' . e($url([$param => $item['value'], 'page' => 1])) . '"' . ($on ? ' aria-current="true"' : '')
                . ' data-facet-label="' . e(mb_strtolower($item['label'])) . '">'
                . '<span>' . e($item['label']) . '</span> <span class="count">' . $item['count'] . '</span></a></li>';
        }
        $html .= '<li class="facet-none hint" hidden>No matches listed. Apply to search anyway.</li></ul>';
    }
    return $html . $inputHtml;
};
?>

<div class="browse-page">
    <nav class="browse-skip" aria-label="Skip on this page">
        <a href="#browse-filters">Skip to filters</a>
        <a href="#listings">Skip to listings</a>
    </nav>
    <nav class="breadcrumbs" aria-label="Breadcrumb">
        <a href="./">Browse</a>
        <?php if ($cat !== ''): ?> / <a href="<?= e($url(['cat' => $cat, 'sub' => '', 'details' => [], 'page' => 1])) ?>"><?= e(category_name($cat)) ?></a><?php endif; ?>
        <?php if ($sub !== ''): ?> / <a href="<?= e($url(['sub' => $sub, 'page' => 1])) ?>"><?= e(subcategory_name($cat, $sub)) ?></a><?php endif; ?>
    </nav>

    <div class="browse-head">
        <h1><?= e($heading) ?> <span class="count"><?= $total ?> <?= $total === 1 ? 'listing' : 'listings' ?></span></h1>
        <?php if ($cat === BOOK_CATEGORY && bookshelf_enabled()): ?><p class="browse-bookshelf-link"><a href="bookshelf">See books in the Booknook</a>, where you can borrow them too.</p><?php endif; ?>
        <div class="browse-head-tools">
            <?php if ($canSaveSearch): ?>
                <form method="post" action="saved-action" class="save-search-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_search">
                    <?php foreach (['cat' => $cat, 'sub' => $sub, 'q' => $q, 'area' => $area, 'kind' => $kind, 'condition' => $condition,
                        'size' => $size, 'meetup' => $meetupId, 'brand' => $brand, 'colour' => $colour, 'material' => $material,
                        'price_min' => $priceMinText, 'price_max' => $priceMaxText, 'might_fit' => $mightFit ? '1' : ''] as $name => $value): ?>
                        <input type="hidden" name="<?= e($name) ?>" value="<?= e((string) $value) ?>">
                    <?php endforeach; ?>
                    <?php foreach ($detailsFilters as $key => $value): ?>
                        <input type="hidden" name="details[<?= e($key) ?>]" value="<?= e($value) ?>">
                    <?php endforeach; ?>
                    <input type="hidden" name="alert_now" value="1"><?php // instant alerts start on; Favourites turns them off ?>
                    <button type="submit" class="button small ghost save-search-button" title="Save this search (manage it under Favourites)">
                        <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16"><path d="M6 3h12v18l-6-4-6 4z"/></svg>Save search
                    </button>
                </form>
            <?php endif; ?>
            <?php // Search: beside Save search, opening the search box (it's sent with the filters below). ?>
            <details class="browse-search-toggle<?= $q !== '' ? ' has-query' : '' ?>">
                <summary class="button small ghost" title="Search listings"><svg aria-hidden="true" viewBox="0 0 24 24" width="18" height="18"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/></svg><span class="browse-search-label"><?= $q !== '' ? '“' . e(mb_strimwidth($q, 0, 24, '…')) . '”' : 'Search' ?></span></summary>
                <div class="browse-search-panel">
                    <div class="browse-search<?= $q !== '' ? ' has-query' : '' ?>" role="search">
                        <label class="sr-only" for="q">Search listings</label>
                        <svg class="browse-search-icon" aria-hidden="true" viewBox="0 0 24 24" width="20" height="20"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/></svg>
                        <input id="q" class="browse-search-input" name="q" type="search" form="browse-filters" placeholder="Search, e.g. black boots" value="<?= e($q) ?>" autocomplete="off" enterkeyhint="search">
                        <?php if ($q !== ''): ?>
                            <a class="browse-search-clear" href="<?= e($url(['q' => '', 'page' => 1])) ?>" aria-label="Clear search">
                                <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16"><path d="M6 6l12 12M18 6L6 18"/></svg>
                            </a>
                        <?php endif; ?>
                        <button type="submit" class="button browse-search-go" form="browse-filters">Search</button>
                    </div>
                </div>
            </details>
        </div>
    </div>

    <?php // Categories: a tab per section; each opens its categories (left) and the chosen one's subcategories (right). ?>
    <nav class="category-nav mega-nav" aria-label="Categories">
        <ul class="mega-tabs">
            <li><a class="mega-all" href="<?= e($url(['cat' => '', 'sub' => '', 'page' => 1])) ?>" <?= $cat === '' ? 'aria-current="page"' : '' ?>>All <span class="count"><?= array_sum($counts) ?></span></a></li>
            <?php foreach (category_sections($cats) as $sectionSlug => $section):
                $sectionCurrent = $cat !== '' && isset($section['cats'][$cat]);
                $activeCat = $sectionCurrent ? $cat : (string) array_key_first($section['cats']); ?>
                <li>
                    <details class="mega-tab<?= $sectionCurrent ? ' is-current' : '' ?>">
                        <summary><?= e($section['name']) ?></summary>
                        <div class="mega-panel">
                            <ul class="mega-cats">
                                <?php foreach ($section['cats'] as $slug => $c): ?>
                                    <li><a class="mega-cat<?= $slug === $activeCat ? ' is-active' : '' ?>" href="<?= e($url(['cat' => $slug, 'sub' => '', 'page' => 1])) ?>" data-mega-cat="<?= e($slug) ?>"
                                           <?= $cat === $slug && $sub === '' ? 'aria-current="page"' : '' ?>>
                                        <?= category_icon_svg(CATEGORY_ICONS[$slug] ?? CATEGORY_ICON_DEFAULT) ?>
                                        <span class="mega-cat-name"><?= e($c['name']) ?></span>
                                        <span class="count"><?= (int) ($counts[$slug] ?? 0) ?></span>
                                        <svg class="mega-chevron" aria-hidden="true" viewBox="0 0 24 24" width="18" height="18"><path d="m9 6 6 6-6 6"/></svg></a></li>
                                <?php endforeach; ?>
                            </ul>
                            <?php foreach ($section['cats'] as $slug => $c): ?>
                                <ul class="mega-subs" data-mega-subs="<?= e($slug) ?>" aria-label="<?= e($c['name']) ?>"<?= $slug === $activeCat ? '' : ' hidden' ?>>
                                    <li><a href="<?= e($url(['cat' => $slug, 'sub' => '', 'page' => 1])) ?>" <?= $cat === $slug && $sub === '' ? 'aria-current="page"' : '' ?>>All<span class="sr-only"> <?= e($c['name']) ?></span></a></li>
                                    <?php foreach ($c['subs'] as $sslug => $sc): ?>
                                        <li><a href="<?= e($url(['cat' => $slug, 'sub' => $sslug, 'page' => 1])) ?>" <?= $cat === $slug && $sub === $sslug ? 'aria-current="page"' : '' ?>><?= e($sc['name']) ?></a></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endforeach; ?>
                        </div>
                    </details>
                </li>
            <?php endforeach; ?>
        </ul>
    </nav>

    <form method="get" action="./" class="filter-bar" id="browse-filters" tabindex="-1">
        <?php if ($cat !== ''): ?><input type="hidden" name="cat" value="<?= e($cat) ?>"><?php endif; ?>
        <?php if ($sub !== ''): ?><input type="hidden" name="sub" value="<?= e($sub) ?>"><?php endif; ?>

        <div class="filter-pills">
            <?php // Fits me: one tap for only your sizes; stays on (on this device) until it's turned off. ?>
            <?php if ($canFit): ?>
                <?php if ($mightFit || $fitsRemembered): ?><input type="hidden" name="might_fit" value="<?= $mightFit ? '1' : '0' ?>"><?php endif; ?>
                <a class="fits-toggle<?= $mightFit ? ' is-on' : '' ?>" href="<?= e($url(['might_fit' => $mightFit ? '0' : '1', 'page' => 1])) ?>"
                   title="<?= $mightFit ? 'Showing only your sizes. Tap to show every size' : 'Show only things in the sizes saved on your account' ?>">
                    <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16"><path d="M8 3 3 6l2 5 3-1v11h8V10l3 1 2-5-5-3a4 4 0 0 1-8 0z"/></svg>Fits me<span class="sr-only"><?= $mightFit ? ': on' : ': off' ?></span><?php if ($mightFit): ?><svg class="fits-check" aria-hidden="true" viewBox="0 0 24 24" width="14" height="14"><path d="m5 12 5 5 9-10"/></svg><?php endif; ?></a>
            <?php elseif ($viewer && is_approved($viewer)): ?>
                <a class="fits-toggle" href="account?section=sizes" title="Save your sizes to see only things that fit">Fits me: add your sizes</a>
            <?php endif; ?>
            <?php
            // Size: standard sizes (applies on choosing), plus "Fits me".
            $sizePanel = $facetList('size', $size, 'Any size', '')
                . '<label class="' . ($facets['size'] ? '' : 'sr-only') . '" for="size">' . ($facets['size'] ? 'All sizes' : 'Size') . '</label><select id="size" name="size" data-autosubmit><option value="">Any size</option>'
                . size_options($size, CATEGORY_SIZE_TYPES[$cat] ?? [])
                . ($size !== '' && !is_standard_size($size) ? '<option value="' . e($size) . '" selected>' . e($size) . '</option>' : '')
                . '</select>';
            echo $pill('size', 'Size', $size !== '', $sizePanel);

            /** The text box under a list: types to narrow the list, or Apply to search for anything. */
            $facetInput = fn (string $name, string $value, string $label, string $typeLabel, string $placeholder, string $extra = ''): string =>
                '<label for="f-' . $name . '">' . e($facets[$name] ? $typeLabel : $label) . '</label>'
                . '<input id="f-' . $name . '" name="' . $name . '" value="' . e($value) . '" placeholder="' . e($placeholder) . '" autocomplete="off"'
                . ($facets[$name] ? ' data-facet-filter="facet-' . $name . '"' : '') . $extra . '>';

            echo $pill('brand', 'Brand', $brand !== '',
                $facetList('brand', $brand, 'Any brand', $facetInput('brand', $brand, 'Brand or maker', 'Or type a brand', 'e.g. Loungefly')), true);
            echo $pill('condition', 'Condition', $condition !== '',
                $radios('condition', ['' => 'Any condition'] + CONDITIONS, $condition, browse_facet_count_map($facets['condition'])));
            echo $pill('colour', 'Colour', $colour !== '',
                $facetList('colour', $colour, 'Any colour', $facetInput('colour', $colour, 'Colour', 'Or type a colour', 'e.g. navy')), true);
            echo $pill('material', 'Material', $material !== '',
                $facetList('material', $material, 'Any material', $facetInput('material', $material, 'Material', 'Or type a material', 'e.g. cotton, leather')), true);
            echo $pill('price', 'Price', $priceLabel !== '',
                '<div class="price-range"><label>From<span class="money-input"><span>' . e(config('currency')) . '</span><input name="price_min" inputmode="decimal" value="' . e($priceMinText) . '" placeholder="0"></span></label>'
                . '<label>To<span class="money-input"><span>' . e(config('currency')) . '</span><input name="price_max" inputmode="decimal" value="' . e($priceMaxText) . '" placeholder="Any"></span></label></div>'
                . '<p class="hint">Free items count as ' . e(money(0) ?: config('currency') . '0') . '. Swaps have no price.</p>', true);
            echo $pill('type', 'Type', $kind !== '',
                $radios('kind', ['' => 'Everything'] + LISTING_KINDS, $kind, browse_facet_count_map($facets['kind'])));
            echo $pill('area', 'Area', $area !== '',
                $facetList('area', $area, 'Anywhere', $facetInput('area', $area, 'Area', 'Or type an area', 'e.g. Gloucester',
                    $facets['area'] ? '' : ' list="area-suggestions"') . ($facets['area'] ? '' : area_datalist()))
                . '<p class="hint">Only listings that show an area can match. ' . places_info_tip() . '</p>', true);
            if ($moreFields) {
                $morePanel = '';
                foreach ($moreFields as $key => $field) {
                    $morePanel .= '<label for="detail-filter-' . e($key) . '">' . e($field['label']) . '</label>'
                        . '<input id="detail-filter-' . e($key) . '" name="details[' . e($key) . ']" value="' . e($detailsFilters[$key] ?? '') . '">';
                }
                echo $pill('more', 'More filters', (bool) array_intersect_key($detailsFilters, $moreFields), $morePanel, true);
            }
            ?>
        </div>
    </form>

    <?php if ($chips): ?>
        <div class="filter-chips" aria-label="Active filters">
            <?php foreach ($chips as [$label, $override]): ?>
                <a class="filter-chip" href="<?= e($url($override + ['page' => 1])) ?>" aria-label="Remove filter: <?= e($label) ?>">
                    <?= e($label) ?> <span aria-hidden="true">&times;</span>
                </a>
            <?php endforeach; ?>
            <a class="clear-filters" href="./<?= $sort !== '' ? '?sort=' . e($sort) : '' ?>">Clear filters</a>
        </div>
    <?php endif; ?>

    <?php if (!$chips && $page === 1): ?>
        <?php /* Filled by app.js from this browser's own list; nothing about it is kept on the server. */ ?>
        <?php /* The heading folds it away (a <details>); Clear sits beside it, outside the summary, so it's never a button inside a button. */ ?>
        <section class="recently-viewed" id="recently-viewed" aria-labelledby="recently-viewed-heading" hidden>
            <details class="collapsible" data-collapsible="recent"<?= section_collapsed('recent') ? '' : ' open' ?>>
                <summary class="section-head"><h2 id="recently-viewed-heading">Recently viewed</h2></summary>
                <div class="grid grid-row" id="recently-viewed-list"></div>
                <p class="hint">Only kept in this browser. It's cleared when you log out or use Quick exit.</p>
            </details>
            <button type="button" class="link-button recently-viewed-clear" id="recently-viewed-clear">Clear<span class="sr-only"> recently viewed</span></button>
        </section>
    <?php endif; ?>

    <section class="results" id="listings" tabindex="-1" aria-label="Listings">
        <?= render_checklist($viewer, 'index' . substr($url([]), 2)) ?>
        <?php if ($newCount > 0): ?>
            <p class="new-since"><span class="new-dot" aria-hidden="true"></span>
                <a href="<?= e($url(['new' => '1', 'page' => 1])) ?>"><?= $newCount ?> new listing<?= $newCount === 1 ? '' : 's' ?> since your last visit</a>
                <span class="meta">(you were last here <?= e(nice_date($newSince)) ?>)</span></p>
        <?php endif; ?>
        <?php if ($muted): ?>
            <p class="hint muted-note">Listings with your muted words or categories are hidden. <a href="account?section=muted">Change what you've muted</a></p>
        <?php endif; ?>
        <?php if ($meetup): ?>
            <div class="meetup-banner">
                <strong>Items coming to <?= e($meetup['name']) ?></strong>
                <span><?= e(trim(meetup_when($meetup) . ($meetup['kind'] === 'event' ? ' · ' : '') . $meetup['location'])) ?></span>
                <?php if (!$meetup['is_current']): ?><span class="tag">this event has finished</span><?php endif; ?>
                <a href="<?= e($url(['meetup' => 0, 'page' => 1])) ?>">Show everything</a>
            </div>
        <?php endif; ?>


        <?php if (!$listings): ?>
            <div class="empty">
                <?= site_cat('box', '{Cat} looked in every box.', ['peek']) ?>
                <p>Nothing here yet.</p>
                <?php if (current_user()): ?>
                    <p><a class="button" href="listing-form<?= $cat !== '' ? '?cat=' . e(urlencode($cat . '/' . $sub)) : '' ?>">Be the first to list something</a></p>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="grid" id="browse-grid">
                <?php foreach ($listings as $l): ?>
                    <?= listing_card($l + ['is_new' => $newSince !== null && $l['created_at'] > $newSince && (int) $l['user_id'] !== (int) ($viewer['id'] ?? 0)]) ?>
                <?php endforeach; ?>
            </div>
            <?php // With JavaScript, the next page's listings are added as you scroll (app.js); the page links stay as a fallback. ?>
            <p class="sr-only" id="browse-more-status" aria-live="polite"></p>
            <?php if ($pages > 1): ?>
                <nav class="pager" aria-label="Pages" data-more-pages data-total="<?= (int) $total ?>" data-shown="<?= (int) min($total, $page * $perPage) ?>"
                     <?= $page < $pages ? 'data-next="' . e($url(['page' => $page + 1])) . '"' : '' ?>>
                    <?php if ($page > 1): ?><a href="<?= e($url(['page' => $page - 1])) ?>">← Previous</a><?php endif; ?>
                    <span>Page <?= $page ?> of <?= $pages ?></span>
                    <?php if ($page < $pages): ?><a href="<?= e($url(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>

<?php render_footer();
