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
$viewer = current_user();
$mightFit = $viewer !== null && is_approved($viewer) && ($_GET['might_fit'] ?? '') === '1';
[$sizeProfileSql, $sizeProfileParams] = size_profile_filter($viewer ?? []);
if ($sizeProfileSql === '') {
    $mightFit = false;
}
$canViewMeetups = can_view_meetups();
$meetupId = $canViewMeetups ? (int) ($_GET['meetup'] ?? 0) : 0;
$meetup = $meetupId ? find_meetup($meetupId) : null;
if ($meetup === null || !$meetup['active']) {
    $meetup = null;
    $meetupId = 0;
}
$currentMeetups = $canViewMeetups ? current_meetups() : [];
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

$available = [];
$availableParams = [];
foreach ($cats as $slug => $category) {
    $available[] = '(l.category = ? AND l.subcategory IN (' . implode(',', array_fill(0, count($category['subs']), '?')) . '))';
    $availableParams[] = $slug;
    array_push($availableParams, ...array_keys($category['subs']));
}
$availableSql = $available ? '(' . implode(' OR ', $available) . ')' : '0 = 1';
[$blockSql, $blockParams] = member_listing_visibility_filter($viewer && !is_admin($viewer) ? (int) $viewer['id'] : 0);
$where = ["l.status = 'active'", 'u.is_banned = 0', $availableSql];
if ($blockSql !== '') {
    $where[] = $blockSql;
}
$params = [...$availableParams, ...$blockParams];
if ($cat !== '') {
    $where[] = 'l.category = ?';
    $params[] = $cat;
}
if ($sub !== '') {
    $where[] = 'l.subcategory = ?';
    $params[] = $sub;
}
if ($kind !== '') {
    $where[] = 'l.kind = ?';
    $params[] = $kind;
}
if ($condition !== '') {
    $where[] = 'l.item_condition = ?';
    $params[] = $condition;
}
if ($size !== '') {
    $where[] = 'l.size LIKE ?';
    $params[] = '%' . like_escape($size) . '%';
}
if ($mightFit) {
    $where[] = $sizeProfileSql;
    array_push($params, ...$sizeProfileParams);
}
if ($q !== '') {
    $where[] = "(l.title LIKE ? OR l.description LIKE ? OR l.size LIKE ? OR l.item_condition LIKE ? OR l.details LIKE ?)";
    $like = '%' . like_escape($q) . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
if ($area !== '') {
    $where[] = "l.area LIKE ?";
    $params[] = '%' . like_escape($area) . '%';
}
if ($meetupId) {
    $where[] = 'EXISTS (SELECT 1 FROM listing_meetups lm WHERE lm.listing_id = l.id AND lm.meetup_id = ?)';
    $params[] = $meetupId;
}
[$detailWhere, $detailParams] = listing_detail_filter_query($detailsFilters);
array_push($where, ...$detailWhere);
array_push($params, ...$detailParams);
$whereSql = implode(' AND ', $where);

$stmt = db()->prepare("SELECT COUNT(*) FROM listings l JOIN users u ON u.id = l.user_id WHERE $whereSql");
$stmt->execute($params);
$total = (int) $stmt->fetchColumn();
$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);
$offset = ($page - 1) * $perPage;

$stmt = db()->prepare("SELECT l.* FROM listings l JOIN users u ON u.id = l.user_id WHERE $whereSql ORDER BY l.created_at DESC, l.id DESC LIMIT $perPage OFFSET $offset");
$stmt->execute($params);
$listings = $stmt->fetchAll();

$countSql = "SELECT l.category, COUNT(*) AS n FROM listings l JOIN users u ON u.id = l.user_id WHERE l.status = 'active' AND u.is_banned = 0 AND $availableSql";
if ($blockSql !== '') {
    $countSql .= ' AND ' . $blockSql;
}
$countStmt = db()->prepare($countSql . ' GROUP BY l.category');
$countStmt->execute([...$availableParams, ...$blockParams]);
$counts = $countStmt->fetchAll(PDO::FETCH_KEY_PAIR);

/** Build a browse URL keeping current filters, overriding some. */
$url = function (array $override) use ($cat, $sub, $kind, $condition, $size, $q, $area, $meetupId, $detailsFilters, $mightFit): string {
    $p = array_merge([
        'cat' => $cat, 'sub' => $sub, 'kind' => $kind, 'condition' => $condition, 'size' => $size, 'q' => $q,
        'area' => $area, 'meetup' => $meetupId, 'details' => $detailsFilters, 'might_fit' => $mightFit ? '1' : '',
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

render_header($cat !== '' ? $heading : ($meetup ? $meetup['name'] : ''));
?>

<?php if (!current_user() && $cat === '' && $q === '' && !$meetup): ?>
<section class="hero">
    <h1>Swap, sell and share, in person.</h1>
    <p>Clothes that fit who you are, gear that helps, and skills people are happy to share. Find something nearby, message the person and meet up.</p>
    <p><a class="button" href="register">Join for free</a> <?php if (setting('demo_enabled') === '1'): ?><a class="button ghost" href="demo">Try the demo</a> <?php endif; ?><a class="button ghost" href="rules">Read the house rules</a></p>
</section>
<?php endif; ?>
<?php if ($charityImpactTotal > 0): ?>
    <section class="charity-impact" aria-labelledby="charity-impact-title">
        <h2 id="charity-impact-title">Our give-back impact</h2>
        <p><strong><?= e(money($charityImpactTotal)) ?> donated so far</strong></p>
        <p class="meta">Totals are based on sellers confirming donations after a sale.</p>
        <ul>
            <?php foreach ($charityImpact as $impact): ?>
                <li><?= e(money((int) $impact['amount_pence'])) ?> given to <?= e($impact['charity_name']) ?></li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<div class="browse">
    <aside class="sidebar" aria-label="Categories">
        <h2>Categories</h2>
        <ul class="cat-list">
            <li><a href="<?= e($url(['cat' => '', 'sub' => '', 'page' => 1])) ?>" <?= $cat === '' ? 'aria-current="page"' : '' ?>>Everything <span class="count"><?= array_sum($counts) ?></span></a></li>
            <?php foreach ($cats as $slug => $c): ?>
                <li>
                    <a href="<?= e($url(['cat' => $slug, 'sub' => '', 'page' => 1])) ?>" <?= $cat === $slug && $sub === '' ? 'aria-current="page"' : '' ?>>
                        <?= e($c['name']) ?> <span class="count"><?= (int) ($counts[$slug] ?? 0) ?></span>
                    </a>
                    <?php if ($cat === $slug): ?>
                        <ul>
                            <?php foreach ($c['subs'] as $sslug => $s): ?>
                                <li><a href="<?= e($url(['sub' => $sslug, 'page' => 1])) ?>" <?= $sub === $sslug ? 'aria-current="page"' : '' ?>><?= e($s['name']) ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </aside>

    <section class="results">
        <form class="filters" method="get" action="./">
            <?php if ($cat !== ''): ?><input type="hidden" name="cat" value="<?= e($cat) ?>"><?php endif; ?>
            <?php if ($sub !== ''): ?><input type="hidden" name="sub" value="<?= e($sub) ?>"><?php endif; ?>
            <label class="sr-only" for="q">Search</label>
            <input id="q" name="q" type="search" placeholder="Search, e.g. size 9 boots" value="<?= e($q) ?>">
            <label class="sr-only" for="area">Area</label>
            <input id="area" name="area" placeholder="Area, e.g. Gloucester" value="<?= e($area) ?>">
            <label class="sr-only" for="size">Size</label>
            <input id="size" name="size" placeholder="Size, e.g. UK 14" value="<?= e($size) ?>">
            <?php if ($viewer && is_approved($viewer) && $sizeProfileSql !== ''): ?>
                <label class="check"><input type="checkbox" name="might_fit" value="1" <?= $mightFit ? 'checked' : '' ?>> Might fit me</label>
            <?php elseif ($viewer && is_approved($viewer)): ?>
                <a class="hint" href="account#sizes">Add your sizes to use “Might fit me”</a>
            <?php endif; ?>
            <label class="sr-only" for="condition">Condition</label>
            <select id="condition" name="condition">
                <option value="">Any condition</option>
                <?php foreach (CONDITIONS as $key => $label): ?>
                    <option value="<?= e($key) ?>" <?= $condition === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <?php foreach ($detailFilterFields as $key => $field): ?>
                <label class="sr-only" for="detail-filter-<?= e($key) ?>"><?= e($field['label']) ?></label>
                <input id="detail-filter-<?= e($key) ?>" name="details[<?= e($key) ?>]"
                       placeholder="<?= e($field['label']) ?>" value="<?= e($detailsFilters[$key] ?? '') ?>">
            <?php endforeach; ?>
            <label class="sr-only" for="kind">Type</label>
            <select id="kind" name="kind">
                <option value="">Any type</option>
                <?php foreach (LISTING_KINDS as $k => $label): ?>
                    <option value="<?= e($k) ?>" <?= $kind === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <?php
            $meetupOptions = $currentMeetups;
            if ($meetup && !in_array($meetupId, array_map('intval', array_column($meetupOptions, 'id')), true)) {
                array_unshift($meetupOptions, $meetup);
            }
            ?>
            <?php if ($meetupOptions): ?>
                <label class="sr-only" for="meetup">Event or place</label>
                <select id="meetup" name="meetup">
                    <option value="">Any event or place</option>
                    <?php foreach ($meetupOptions as $m): ?>
                        <option value="<?= (int) $m['id'] ?>" <?= (int) $m['id'] === $meetupId ? 'selected' : '' ?>><?= e(meetup_label($m)) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <button type="submit" class="button">Search</button>
        </form>
        <?php if ($viewer && is_approved($viewer) && !$mightFit && ($cat !== '' || $sub !== '' || $q !== '' || $area !== '' || $kind !== '' || $condition !== '' || $size !== '' || $meetupId || $detailsFilters)): ?>
            <form method="post" action="saved-action" class="save-search-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_search">
                <input type="hidden" name="cat" value="<?= e($cat) ?>">
                <input type="hidden" name="sub" value="<?= e($sub) ?>">
                <input type="hidden" name="q" value="<?= e($q) ?>">
                <input type="hidden" name="area" value="<?= e($area) ?>">
                <input type="hidden" name="kind" value="<?= e($kind) ?>">
                <input type="hidden" name="condition" value="<?= e($condition) ?>">
                <input type="hidden" name="size" value="<?= e($size) ?>">
                <input type="hidden" name="meetup" value="<?= $meetupId ?>">
                <?php foreach ($detailsFilters as $key => $value): ?>
                    <input type="hidden" name="details[<?= e($key) ?>]" value="<?= e($value) ?>">
                <?php endforeach; ?>
                <button type="submit" class="button small ghost">Save this search</button>
                <span class="hint">Daily alerts can be managed in your account settings.</span>
            </form>
        <?php endif; ?>

        <?php if ($meetup): ?>
            <div class="meetup-banner">
                <strong>Items coming to <?= e($meetup['name']) ?></strong>
                <span><?= e(trim(meetup_when($meetup) . ($meetup['kind'] === 'event' ? ' · ' : '') . $meetup['location'])) ?></span>
                <?php if (!$meetup['is_current']): ?><span class="tag">this event has finished</span><?php endif; ?>
                <a href="<?= e($url(['meetup' => 0, 'page' => 1])) ?>">Show everything</a>
            </div>
        <?php endif; ?>

        <h1 class="results-heading"><?= e($heading) ?> <span class="count"><?= $total ?> <?= $total === 1 ? 'listing' : 'listings' ?></span></h1>

        <?php if (!$listings): ?>
            <div class="empty">
                <p>Nothing here yet.</p>
                <?php if (current_user()): ?>
                    <p><a class="button" href="listing-form<?= $cat !== '' ? '?cat=' . e(urlencode($cat . '/' . $sub)) : '' ?>">Be the first to list something</a></p>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="grid">
                <?php foreach ($listings as $l): ?>
                    <?= listing_card($l) ?>
                <?php endforeach; ?>
            </div>
            <?php if ($pages > 1): ?>
                <nav class="pager" aria-label="Pages">
                    <?php if ($page > 1): ?><a href="<?= e($url(['page' => $page - 1])) ?>">← Newer</a><?php endif; ?>
                    <span>Page <?= $page ?> of <?= $pages ?></span>
                    <?php if ($page < $pages): ?><a href="<?= e($url(['page' => $page + 1])) ?>">Older →</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>

<?php render_footer();
