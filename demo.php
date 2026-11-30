<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
if (setting('demo_enabled') !== '1') {
    flash('info', 'The demo is currently turned off.');
    redirect('./');
}
require __DIR__ . '/demo_data.php';

/*
 * A read-only demo with example data only. It never reads or writes real listings
 * or members, has no working forms, and is viewable even when the site is members-only.
 */

$cats = enabled_categories();
$members = demo_members();
$canViewMeetups = can_view_meetups();
$meetups = $canViewMeetups ? demo_meetups() : [];
$all = array_values(array_filter(demo_listings(), fn ($l) => isset($cats[$l['category']]['subs'][$l['subcategory']])));
$view = input($_GET, 'view', 20);

function demo_banner(): void
{
    ?>
    <div class="demo-banner" role="note">
        <strong>Demo</strong> · Example listings and people only. Nothing here is real, and you can't post, message or change anything.
        <span class="demo-links">
            <a href="demo">Browse</a><?php if (can_view_meetups()): ?> · <a href="demo?view=events">Events &amp; places</a><?php endif; ?> ·
            <?php if (current_user()): ?><a href="./">Back to the real site</a><?php else: ?><a href="register">Join for real</a> · <a href="login">Log in</a><?php endif; ?>
        </span>
    </div>
    <?php
}

/* ---------- One listing ---------- */
if ($view === 'listing') {
    $id = (int) ($_GET['id'] ?? 0);
    $l = null;
    foreach ($all as $row) {
        if ($row['id'] === $id) {
            $l = $row;
        }
    }
    if ($l === null) {
        redirect('demo');
    }
    $listingMeetups = $canViewMeetups ? $l['meetups'] : [];
    $who = $members[$l['member']];
    render_header('Demo: ' . $l['title']);
    demo_banner();
    ?>
    <p class="breadcrumbs">
        <a href="demo">Demo</a> ›
        <a href="demo?cat=<?= e(urlencode($l['category'])) ?>"><?= e(category_name($l['category'])) ?></a> ›
        <?= e(subcategory_name($l['category'], $l['subcategory'])) ?>
    </p>
    <article class="listing demo-listing">
        <div class="listing-info">
            <span class="kind kind-<?= e($l['kind']) ?>"><?= e(LISTING_KINDS[$l['kind']]) ?></span>
            <h1><?= e($l['title']) ?></h1>
            <p class="price big"><?= listing_price_label($l) ?></p>
            <?php if ($l['demo_donation']): $pct = $l['demo_donation']['percent']; ?>
                <div class="donation">
                    <p><?= donation_box_icon() ?> <strong><?= (int) $pct ?>% of the sale price</strong>
                        <?php if ($l['price_pence']): ?>(<?= e(money((int) round($l['price_pence'] * $pct / 100))) ?>)<?php endif; ?>
                        goes to <strong><?= e($l['demo_donation']['charity']['name']) ?></strong>.</p>
                    <p class="meta">The seller has pledged this donation and is responsible for making it.</p>
                </div>
            <?php endif; ?>
            <dl class="facts">
                <?php if ($l['item_condition']): ?><dt>Condition</dt><dd><?= e(CONDITIONS[$l['item_condition']]) ?></dd><?php endif; ?>
                <?php if ($l['washed']): ?><dt>Washed</dt><dd>Yes, confirmed by the lister</dd><?php endif; ?>
                <?php if ($l['size'] !== ''): ?><dt>Size</dt><dd><?= e($l['size']) ?></dd><?php endif; ?>
                <?php if ($listingMeetups): ?>
                    <dt>Can bring to</dt>
                    <dd><ul class="plain">
                        <?php foreach ($listingMeetups as $mid): $m = $meetups[$mid]; ?>
                            <li><a href="demo?meetup=<?= (int) $mid ?>"><?= e($m['name']) ?></a>
                                <span class="meta"><?= e(trim($m['when'] . ($m['when'] !== '' ? ' · ' : '') . $m['location'])) ?></span></li>
                        <?php endforeach; ?>
                    </ul></dd>
                <?php endif; ?>
                <dt><?= $listingMeetups ? 'Or meet around' : 'Meet around' ?></dt><dd><?= e($l['area']) ?></dd>
                <dt>Listed</dt><dd><?= e(nice_date($l['created_at'])) ?></dd>
            </dl>
            <div class="description"><?= nl2br(e($l['description'])) ?></div>
            <div class="lister">
                <strong><?= e($who['display_name']) ?></strong> <span class="pronouns">(<?= e($who['pronouns']) ?>)</span>
                <span class="meta">Member since <?= e(date('M Y', strtotime($who['since']))) ?></span>
            </div>
            <div class="demo-disabled">
                <label for="demo-msg">Message <?= e($who['display_name']) ?> to arrange a meet-up</label>
                <textarea id="demo-msg" rows="3" disabled placeholder="Messaging is switched off in the demo."></textarea>
                <button type="button" class="button" disabled>Send message</button>
                <p class="hint">On the real site, members message each other here to arrange a meet-up, without sharing phone numbers or emails.</p>
            </div>
        </div>
    </article>
    <?php
    render_footer();
    exit;
}

/* ---------- Events and places ---------- */
if ($view === 'events') {
    if (!$canViewMeetups) {
        redirect('demo');
    }
    render_header('Demo: Events & places');
    demo_banner();
    ?>
    <section class="prose wide">
        <h1>Events &amp; places</h1>
        <p class="lede">Swap events and regular spots where members meet. When listing something, members tick the ones they can bring it to.</p>
        <?php foreach (['event' => 'Swap events', 'place' => 'Regular places'] as $kind => $heading): ?>
            <h2><?= e($heading) ?></h2>
            <div class="meetup-list">
                <?php foreach ($meetups as $m): if ($m['kind'] !== $kind) continue;
                    $count = count(array_filter($all, fn ($l) => in_array($m['id'], $l['meetups'], true))); ?>
                    <article class="meetup">
                        <?php if ($kind === 'event'): ?>
                            <div class="meetup-date" aria-hidden="true"><span class="day"><?= e($m['day']) ?></span><span class="month"><?= e($m['month']) ?></span></div>
                        <?php endif; ?>
                        <div class="meetup-body">
                            <h3><?= e($m['name']) ?></h3>
                            <?php if ($m['when'] !== ''): ?><p class="meetup-when"><?php if ($m['repeats']): ?><span class="tag">Repeats</span> <?php endif; ?><?= e($m['when']) ?></p><?php endif; ?>
                            <p class="meetup-where"><?= e($m['location']) ?></p>
                            <div class="meetup-desc"><?= nl2br(e($m['description'])) ?></div>
                            <p class="meetup-actions"><a href="demo?meetup=<?= (int) $m['id'] ?>"><?= $count ?> <?= $count === 1 ? 'item' : 'items' ?> coming</a></p>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </section>
    <?php
    render_footer();
    exit;
}

/* ---------- Browse ---------- */
$cat = input($_GET, 'cat', 50);
$kind = input($_GET, 'kind', 10);
$q = input($_GET, 'q', 100);
$meetupId = (int) ($_GET['meetup'] ?? 0);
if (!isset($cats[$cat])) {
    $cat = '';
}
if (!isset(LISTING_KINDS[$kind])) {
    $kind = '';
}
if (!isset($meetups[$meetupId])) {
    $meetupId = 0;
}
$shown = array_filter($all, function ($l) use ($cat, $kind, $q, $meetupId) {
    return ($cat === '' || $l['category'] === $cat)
        && ($kind === '' || $l['kind'] === $kind)
        && ($meetupId === 0 || in_array($meetupId, $l['meetups'], true))
        && ($q === '' || stripos($l['title'] . ' ' . $l['description'] . ' ' . $l['size'], $q) !== false);
});
$counts = array_count_values(array_column($all, 'category'));

render_header('Demo');
demo_banner();
?>
<div class="browse">
    <aside class="sidebar" aria-label="Categories">
        <h2>Categories</h2>
        <ul class="cat-list">
            <li><a href="demo" <?= $cat === '' ? 'aria-current="page"' : '' ?>>Everything <span class="count"><?= count($all) ?></span></a></li>
            <?php foreach ($cats as $slug => $c): ?>
                <li><a href="demo?cat=<?= e(urlencode($slug)) ?>" <?= $cat === $slug ? 'aria-current="page"' : '' ?>><?= e($c['name']) ?> <span class="count"><?= (int) ($counts[$slug] ?? 0) ?></span></a></li>
            <?php endforeach; ?>
        </ul>
    </aside>
    <section class="results">
        <form class="filters" method="get" action="demo">
            <?php if ($cat !== ''): ?><input type="hidden" name="cat" value="<?= e($cat) ?>"><?php endif; ?>
            <label class="sr-only" for="q">Search</label>
            <input id="q" name="q" type="search" placeholder="Search the demo, e.g. boots" value="<?= e($q) ?>">
            <label class="sr-only" for="kind">Type</label>
            <select id="kind" name="kind">
                <option value="">Any type</option>
                <?php foreach (LISTING_KINDS as $k => $label): ?>
                    <option value="<?= e($k) ?>" <?= $kind === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($meetups): ?>
                <label class="sr-only" for="meetup">Event or place</label>
                <select id="meetup" name="meetup">
                    <option value="">Any event or place</option>
                    <?php foreach ($meetups as $m): ?>
                        <option value="<?= (int) $m['id'] ?>" <?= $m['id'] === $meetupId ? 'selected' : '' ?>><?= e($m['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <button type="submit" class="button">Search</button>
        </form>
        <h1 class="results-heading"><?= e($cat !== '' ? category_name($cat) : 'Everything') ?>
            <span class="count"><?= count($shown) ?> <?= count($shown) === 1 ? 'listing' : 'listings' ?></span></h1>
        <?php if (!$shown): ?>
            <div class="empty"><p>No demo listings match. <a href="demo">Show everything</a></p></div>
        <?php else: ?>
            <div class="grid">
                <?php foreach ($shown as $l): ?><?= listing_card($l, 'demo?view=listing&id=') ?><?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>
<?php render_footer();
