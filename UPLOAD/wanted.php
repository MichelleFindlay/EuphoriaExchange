<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_member_if_locked();
if (!wanted_enabled()) {
    wanted_unavailable();
}

/*
 * The wanted board (?id= shows one post). See lib/community/wanted_lib.php.
 */
$user = current_user();
$uid = $user && is_approved($user) ? (int) $user['id'] : 0;
$isAdmin = is_admin($user);
$cats = enabled_categories();

/* ---------- One wanted post ---------- */
$id = (int) ($_GET['id'] ?? 0);
if ($id) {
    $w = find_wanted($id);
    $isOwner = $w && (int) $w['user_id'] === $uid;
    $hidden = !$w
        || ($w['status'] === 'removed' && !$isAdmin)
        || ($w['is_banned'] && !$isAdmin)
        || ($uid && !$isOwner && member_blocked_between($uid, (int) $w['user_id']));
    if ($hidden) {
        http_response_code(404);
        render_header('Not found');
        echo '<div class="empty">' . site_cat('page', '{Cat} may have knocked it off the table.', ['peek']) . '<h1>Wanted post not found</h1><p>It may have been removed. <a href="wanted">Back to the wanted board</a>.</p></div>';
        render_footer();
        exit;
    }
    // Something the viewer has muted: ask before showing it.
    if ($uid && !$isOwner && ($_GET['show'] ?? '') !== '1' && listing_is_muted($w, $user)) {
        render_header('Hidden wanted post');
        ?>
        <div class="empty muted-listing">
            <h1>This wanted post is hidden</h1>
            <p>It matches one of your muted words or categories, so we've hidden it.</p>
            <p><a class="button ghost" href="wanted">Back to the wanted board</a>
                <a class="button ghost" href="wanted?id=<?= (int) $id ?>&amp;show=1">Show it anyway</a></p>
            <p class="hint"><a href="account?section=muted">Change what you've muted</a></p>
        </div>
        <?php
        render_footer();
        exit;
    }
    $offers = array_values(array_filter(wanted_offers($id), static fn (array $l): bool => !$uid || !listing_is_muted($l, $user)));
    $myListings = [];
    if ($uid && !$isOwner && $w['status'] === 'open') {
        $stmt = db()->prepare(
            "SELECT id, title FROM listings WHERE user_id = ? AND status = 'active'
             AND id NOT IN (SELECT listing_id FROM wanted_offers WHERE wanted_id = ?) ORDER BY created_at DESC LIMIT 50"
        );
        $stmt->execute([$uid, $id]);
        $myListings = $stmt->fetchAll();
    }
    $catLabel = category_name($w['category']) . ($w['subcategory'] !== '' ? ' › ' . subcategory_name($w['category'], $w['subcategory']) : '');
    // A help request (Skills and services): who offers that skill, so the poster can ask them.
    $isHelp = is_help_request($w);
    $helpers = $isHelp && $w['status'] === 'open' ? help_request_helpers($w, $uid) : [];
    if ($helpers && $uid) {
        $helpers = array_values(array_filter($helpers, static fn (array $l): bool => !listing_is_muted($l, $user)));
    }
    if ($helpers) {
        favourite_counts(array_column($helpers, 'id'));
    }
    $action = fn (string $a, string $label, string $class = 'ghost', string $confirm = ''): string =>
        '<form method="post" action="wanted-action" class="inline"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '>'
        . csrf_field() . '<input type="hidden" name="id" value="' . $id . '"><button class="button small ' . e($class)
        . '" name="action" value="' . e($a) . '">' . e($label) . '</button></form>';

    render_header(($isHelp ? 'Help wanted: ' : 'Wanted: ') . $w['title']);
    ?>
    <p class="breadcrumbs"><a href="wanted">Wanted</a> › <?= e($catLabel) ?></p>
    <article class="wanted-post">
        <p>
            <?php if ($isHelp): ?><span class="kind kind-help">Help wanted</span><?php else: ?><span class="kind kind-wanted">Wanted</span><?php endif; ?>
            <?php if ($w['status'] !== 'open'): ?><span class="tag"><?= e(WANTED_STATUSES[$w['status']]) ?></span><?php endif; ?>
            <?php if ($w['needed_by']): ?><span class="tag needed-by"><?= e(wanted_needed_by($w['needed_by'])) ?></span><?php endif; ?>
        </p>
        <h1><?= e($w['title']) ?></h1>
        <dl class="facts">
            <dt>Category</dt><dd><?= e($catLabel) ?></dd>
            <?php if ($w['size'] !== ''): ?><dt>Size</dt><dd><?= e($w['size']) ?></dd><?php endif; ?>
            <?php foreach (function_exists('listing_measurements') ? listing_measurements($w) : [] as $measKey => $measMm): ?>
                <dt><?= e(MEASUREMENTS[$measKey][0]) ?></dt><dd>About <?= e(measurement_label($measMm)) ?> <span class="meta">laid flat</span></dd>
            <?php endforeach; ?>
            <?php if ($w['area'] !== ''): ?><dt>Area</dt><dd><?= e($w['area']) ?></dd><?php endif; ?>
            <dt>Posted</dt><dd><?= e(nice_date($w['created_at'])) ?></dd>
        </dl>
        <div class="description"><?= nl2br(e($w['description'])) ?></div>
        <?= lift_notice((string) $w['category'], (string) $w['subcategory']) ?>
        <p class="lister-line">
            Posted by <a href="member?id=<?= (int) $w['user_id'] ?>"><strong><?= e($w['display_name']) ?></strong></a>
            <?php if ($w['pronouns'] !== ''): ?><span class="pronouns">(<?= e($w['pronouns']) ?>)</span><?php endif; ?>
            <?= good_swaps_badge((int) $w['user_id']) ?>
        </p>

        <?php if ($isOwner): ?>
            <div class="owner-actions">
                <?php if ($w['status'] === 'open'): ?>
                    <a class="button small" href="wanted-form?id=<?= $id ?>">Edit</a>
                    <?= $action('found', 'Mark as found', '') ?>
                    <?= $action('close', 'Close') ?>
                <?php elseif ($w['status'] !== 'removed'): ?>
                    <?= $action('reopen', 'Reopen') ?>
                <?php endif; ?>
                <?= $action('delete', 'Delete', 'danger', 'Delete this wanted post for good?') ?>
            </div>
            <?php if ($helpers): ?>
                <section class="help-helpers" aria-labelledby="help-helpers-title">
                    <h2 id="help-helpers-title">Members who offer this</h2>
                    <p class="hint">They list this skill as a time-swap. Open one to message them about your request.</p>
                    <div class="grid"><?php foreach ($helpers as $l): ?><?= listing_card($l) ?><?php endforeach; ?></div>
                </section>
            <?php endif; ?>
            <h2>Offers <span class="count"><?= count($offers) ?></span></h2>
            <?php if (!$offers): ?>
                <p class="empty">No offers yet. We'll let you know when someone offers something, or when a matching item is listed.</p>
            <?php else: ?>
                <p class="hint">Open a listing to message the person about it and arrange a meet-up, as usual.</p>
                <div class="grid"><?php foreach ($offers as $l): ?><?= listing_card($l) ?><?php endforeach; ?></div>
            <?php endif; ?>
        <?php elseif ($w['status'] === 'open'): ?>
            <section class="admin-panel wanted-help">
                <h2>Can you help?</h2>
                <?php if (!$uid): ?>
                    <p><a class="button" href="login?next=<?= e(urlencode('wanted?id=' . $id)) ?>">Log in to offer something</a></p>
                <?php else: ?>
                    <p><?= $isHelp ? 'Offer one of your skills listings, or list your skill as a time-swap for this.' : 'Offer one of your listings, or list something new for this.' ?> <?= e($w['display_name']) ?> will be told and can message you about it.</p>
                    <?php if ($myListings): ?>
                        <form method="post" action="wanted-action" class="code-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= $id ?>">
                            <label class="sr-only" for="offer-listing">Your listing</label>
                            <select id="offer-listing" name="listing_id">
                                <?php foreach ($myListings as $ml): ?><option value="<?= (int) $ml['id'] ?>"><?= e($ml['title']) ?></option><?php endforeach; ?>
                            </select>
                            <button class="button small" name="action" value="offer">Offer this listing</button>
                        </form>
                    <?php endif; ?>
                    <p><a class="button small ghost" href="listing-form?cat=<?= e(urlencode($w['category'] . '/' . $w['subcategory'])) ?>&amp;wanted=<?= $id ?>"><?= $isHelp ? '+ List your skill for this' : '+ List something for this' ?></a></p>
                    <?php if ($offers): ?><p class="meta"><?= count($offers) ?> <?= count($offers) === 1 ? 'offer' : 'offers' ?> so far.</p><?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($isAdmin && !$isOwner && $w['status'] !== 'removed'): ?>
            <div class="admin-panel"><strong>Admin</strong> <?= $action('remove', 'Remove wanted post', 'danger', 'Remove this wanted post? The poster will no longer see it on the board.') ?></div>
        <?php endif; ?>
    </article>
    <?php
    render_footer();
    exit;
}

/* ---------- The board ---------- */
$cat = input($_GET, 'cat', 50);
$q = input($_GET, 'q', 100);
if (!isset($cats[$cat])) {
    $cat = '';
}
[$blockSql, $blockParams] = wanted_block_filter($uid);
$where = ["w.status = 'open'", 'u.is_banned = 0',
    'w.category IN (' . implode(',', array_fill(0, count($cats), '?')) . ')'];
$params = array_keys($cats);
if ($cat !== '') {
    $where[] = 'w.category = ?';
    $params[] = $cat;
}
// The viewer's muted words and categories (see lib/members/mute_lib.php).
[$muteSql, $muteParams] = $uid ? muted_wanted_filter($user) : ['', []];
if ($muteSql !== '') {
    $where[] = $muteSql;
    array_push($params, ...$muteParams);
}
if ($q !== '') {
    $where[] = '(w.title LIKE ? OR w.description LIKE ? OR w.size LIKE ?)';
    $like = '%' . like_escape($q) . '%';
    array_push($params, $like, $like, $like);
}
$stmt = db()->prepare(
    'SELECT w.*, u.display_name, (SELECT COUNT(*) FROM wanted_offers o WHERE o.wanted_id = w.id) AS offer_count
     FROM wanted_posts w JOIN users u ON u.id = w.user_id
     WHERE ' . implode(' AND ', $where) . $blockSql . '
     ORDER BY (w.needed_by IS NULL), w.needed_by, w.created_at DESC LIMIT 100'
);
$stmt->execute([...$params, ...$blockParams]);
$posts = $stmt->fetchAll();

$mine = [];
if ($uid) {
    $stmt = db()->prepare("SELECT w.*, (SELECT COUNT(*) FROM wanted_offers o WHERE o.wanted_id = w.id) AS offer_count
                           FROM wanted_posts w WHERE w.user_id = ? AND w.status <> 'removed' ORDER BY w.status = 'open' DESC, w.created_at DESC");
    $stmt->execute([$uid]);
    $mine = $stmt->fetchAll();
}

render_header('Wanted');
?>
<div class="page-head">
    <h1>Wanted</h1>
    <?php if ($uid): ?><span><a class="button" href="wanted-form">+ Post a wanted ask</a> <a class="button ghost" href="wanted-form?help=1">Ask for help</a></span><?php endif; ?>
</div>
<p class="lede">Looking for something specific, like a binder in your size, a lift to an appointment or help with a form? Ask here. Members who can help offer a listing, and you'll be told when a matching item is listed.</p>
<p class="hint">Need a hand with something, like taking in some trousers or doing your makeup for an event? <strong>Ask for help</strong>, and members who offer that skill are told.</p>

<?php if ($mine): ?>
    <section class="admin-panel wide-panel">
        <h2>Your wanted posts</h2>
        <ul class="wanted-list compact">
            <?php foreach ($mine as $w): ?>
                <li><a href="wanted?id=<?= (int) $w['id'] ?>"><?= e($w['title']) ?></a>
                    <span class="tag"><?= e(WANTED_STATUSES[$w['status']]) ?></span>
                    <?php if ($w['offer_count']): ?><span class="badge"><?= (int) $w['offer_count'] ?> <?= (int) $w['offer_count'] === 1 ? 'offer' : 'offers' ?></span><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<form class="filters" method="get" action="wanted">
    <label class="sr-only" for="q">Search</label>
    <input id="q" name="q" type="search" placeholder="Search wanted posts" value="<?= e($q) ?>">
    <label class="sr-only" for="cat">Category</label>
    <select id="cat" name="cat">
        <option value="">All categories</option>
        <?php foreach ($cats as $slug => $c): ?><option value="<?= e($slug) ?>" <?= $cat === $slug ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
    </select>
    <button type="submit" class="button">Search</button>
</form>

<?php if ($muteSql !== ''): ?>
    <p class="hint muted-note">Wanted posts with your muted words or categories are hidden. <a href="account?section=muted">Change what you've muted</a></p>
<?php endif; ?>
<?php if (!$posts): ?>
    <div class="empty"><p>No open wanted posts<?= $cat !== '' || $q !== '' ? ' match' : ' yet' ?>.</p>
        <?php if ($uid): ?><p><a class="button" href="wanted-form">Post the first one</a></p><?php endif; ?></div>
<?php else: ?>
    <ul class="wanted-list">
        <?php foreach ($posts as $w): ?>
            <li>
                <a class="wanted-item" href="wanted?id=<?= (int) $w['id'] ?>">
                    <span class="wanted-title"><?= is_help_request($w) ? '<span class="kind kind-help">Help wanted</span>' : '<span class="kind kind-wanted">Wanted</span>' ?> <?= e($w['title']) ?></span>
                    <span class="meta">
                        <?= e(category_name($w['category'])) ?><?= $w['size'] !== '' ? ' · size ' . e($w['size']) : '' ?>
                        <?= $w['area'] !== '' ? ' · ' . e($w['area']) : '' ?> · <?= e($w['display_name']) ?> · <?= e(nice_date($w['created_at'])) ?>
                    </span>
                    <span class="wanted-tags">
                        <?php if ($w['needed_by']): ?><span class="tag needed-by"><?= e(wanted_needed_by($w['needed_by'])) ?></span><?php endif; ?>
                        <?php if ($w['offer_count']): ?><span class="tag"><?= (int) $w['offer_count'] ?> <?= (int) $w['offer_count'] === 1 ? 'offer' : 'offers' ?></span><?php endif; ?>
                    </span>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php render_footer();
