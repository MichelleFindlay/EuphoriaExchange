<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();

$stmt = db()->prepare(
    "SELECT l.*,
        (SELECT COUNT(*) FROM messages m WHERE m.listing_id = l.id AND m.recipient_id = l.user_id AND m.read_at IS NULL) AS unread,
        (SELECT d.amount_pence FROM charity_donations d WHERE d.listing_id = l.id LIMIT 1) AS donation_amount_pence,
        (SELECT COUNT(*) FROM saved_listings s WHERE s.listing_id = l.id) AS favourite_total,
        (SELECT COUNT(DISTINCT m.sender_id) FROM messages m WHERE m.listing_id = l.id AND m.recipient_id = l.user_id AND m.sender_id <> l.user_id) AS enquirer_total,
        (SELECT b.display_name FROM users b WHERE b.id = l.sold_to) AS sold_to_name
     FROM listings l WHERE l.user_id = ? AND l.status <> 'removed'
     ORDER BY FIELD(l.status, 'draft', 'stale', 'rejected', 'pending', 'active', 'done'), l.created_at DESC"
);
$stmt->execute([$user['id']]);
$listings = $stmt->fetchAll();

$counts = [
    'all' => count($listings),
    'available' => 0,
    'reserved' => 0,
    'sold' => 0,
    'attention' => 0,
    'drafts' => 0,
];
foreach ($listings as $listing) {
    if ($listing['status'] === 'active') {
        $counts[(int) $listing['reserved'] ? 'reserved' : 'available']++;
    } elseif ($listing['status'] === 'done') {
        $counts['sold']++;
    } elseif ($listing['status'] === 'draft') {
        $counts['drafts']++;
    } else {
        $counts['attention']++;
    }
}

$filter = input($_GET, 'filter', 20);
$filters = [
    'all' => ['label' => 'All items', 'matches' => static fn (array $listing): bool => true],
    'available' => ['label' => 'Available', 'matches' => static fn (array $listing): bool => $listing['status'] === 'active' && !(int) $listing['reserved']],
    'reserved' => ['label' => 'Reserved', 'matches' => static fn (array $listing): bool => $listing['status'] === 'active' && (int) $listing['reserved'] === 1],
    'sold' => ['label' => 'Sold', 'matches' => static fn (array $listing): bool => $listing['status'] === 'done'],
    'attention' => ['label' => 'Needs attention', 'matches' => static fn (array $listing): bool => in_array($listing['status'], ['stale', 'rejected', 'pending'], true)],
    'drafts' => ['label' => 'Drafts', 'matches' => static fn (array $listing): bool => $listing['status'] === 'draft'],
];
if (!$counts['drafts']) {
    unset($filters['drafts']); // the tab only appears once there's a draft
}
if (!isset($filters[$filter])) {
    $filter = 'all';
}
$visibleListings = array_values(array_filter($listings, $filters[$filter]['matches']));
$paused = listings_paused($user);
$bundles = owner_bundles((int) $user['id']);
$filterCounts = [
    'all' => $counts['all'],
    'available' => $counts['available'],
    'reserved' => $counts['reserved'],
    'sold' => $counts['sold'],
    'attention' => $counts['attention'],
    'drafts' => $counts['drafts'],
];

render_header('My Listings');
?>
<section class="my-profile">
    <div class="my-profile-avatar">
        <?php if ($user['profile_photo']): ?>
            <img src="<?= e(profile_photo_url((int) $user['id'], $user['profile_photo'])) ?>" alt="Your profile photo">
        <?php else: ?>
            <span aria-hidden="true"><?= e(mb_strtoupper(mb_substr($user['display_name'], 0, 1))) ?></span>
        <?php endif; ?>
    </div>
    <div class="my-profile-details">
        <p class="my-profile-kicker">Your profile</p>
        <h1><?= e($user['display_name']) ?></h1>
        <p class="meta">
            @<?= e($user['username']) ?>
            <?php if ($user['pronouns'] !== ''): ?> · <?= e($user['pronouns']) ?><?php endif; ?>
            · Member since <?= e(date('M Y', strtotime($user['created_at'] . ' UTC'))) ?>
        </p>
        <?php if ($user['profile_area_visible'] && $user['area'] !== ''): ?><p class="member-profile-location"><?= e($user['area']) ?></p><?php endif; ?>
    </div>
    <div class="my-profile-actions">
        <a class="button ghost" href="member?id=<?= (int) $user['id'] ?>">View profile</a>
        <a class="button ghost" href="account">Edit profile</a>
        <a class="button" href="listing-form">+ New Listing</a>
    </div>
    <?php if ($user['profile_text'] !== ''): ?>
        <p class="my-profile-bio"><?= nl2br(e($user['profile_text'])) ?></p>
    <?php endif; ?>
    <div class="my-profile-stats" aria-label="Listing totals">
        <span><strong><?= $counts['all'] ?></strong> <?= $counts['all'] === 1 ? 'item' : 'items' ?></span>
        <span><strong><?= $counts['available'] ?></strong> available</span>
        <span><strong><?= $counts['sold'] ?></strong> sold</span>
    </div>
</section>

<?= render_checklist($user, 'my-listings') ?>

<?php if ($paused): ?>
<form method="post" action="account" class="pause-panel is-paused" id="pause">
    <?= csrf_field() ?>
    <input type="hidden" name="return" value="my-listings">
    <input type="hidden" name="action" value="unpause">
    <p><strong>You're taking a break.</strong><?php if (($backLabel = away_until_label($user)) !== ''): ?> <?= e($backLabel) ?>: your listings come back by themselves that morning.<?php endif; ?> Your listings are hidden from everyone else and nobody can start a new conversation about them.
        <?php if (($away = away_message($user)) !== ''): ?>Your away message: “<?= e($away) ?>” (<a href="account?section=away#away-message-form">change it</a>)<?php else: ?><a href="account?section=away#away-message-form">Add an away message</a> for people you're already talking to.<?php endif; ?></p>
    <button type="submit" class="button">Bring my listings back</button>
</form>
<?php else: // folded away until wanted ?>
<details class="pause-panel pause-fold" id="pause">
    <summary><strong>Need a break?</strong> <span class="meta">Pause all your listings</span></summary>
    <form method="post" action="account">
        <?= csrf_field() ?>
        <input type="hidden" name="return" value="my-listings">
        <input type="hidden" name="action" value="pause">
        <p>Hide all your listings at once and stop new conversations. Everything stays as it is for when you're back.</p>
        <p class="pause-until">
            <label for="pause-away-until">Back on <span class="hint">optional; they come back by themselves that morning</span></label>
            <input id="pause-away-until" name="away_until" type="date"
                   min="<?= e((new DateTimeImmutable(site_today()))->modify('+1 day')->format('Y-m-d')) ?>" max="<?= e((new DateTimeImmutable(site_today()))->modify('+' . AWAY_UNTIL_MAX_DAYS . ' days')->format('Y-m-d')) ?>">
        </p>
        <button type="submit" class="button ghost">Pause all my listings</button>
    </form>
</details>
<?php endif; ?>

<section class="my-bundles" aria-labelledby="my-bundles-title">
    <div class="my-bundles-head">
        <h2 id="my-bundles-title">Bundles <?= help_tip('Bundles', 'Group 2 to 20 of your listings into one deal, like “All 5 for £20”. Each item stays listed on its own too.', 'listing-an-item') ?></h2>
        <?php if ($counts['available'] + $counts['reserved'] >= BUNDLE_MIN_ITEMS): ?>
            <a class="button small" href="bundle-form">+ Make a bundle</a>
        <?php endif; ?>
    </div>
    <?php if (!$bundles): ?>
        <p class="hint">Selling a few things together? Group your listings into a bundle, such as “all 5 for <?= e(money(2000)) ?>”, so buyers can ask about everything in one conversation.<?= $counts['available'] + $counts['reserved'] < BUNDLE_MIN_ITEMS ? ' You need at least ' . BUNDLE_MIN_ITEMS . ' live listings.' : '' ?></p>
    <?php else: ?>
        <ul class="bundle-list">
            <?php foreach ($bundles as $bundle): ?>
                <li class="bundle-row">
                    <?= bundle_summary_link($bundle) ?>
                    <span class="tag"><?= e($bundle['status'] === 'active' && (int) $bundle['item_count'] < BUNDLE_MIN_ITEMS ? 'Hidden: fewer than ' . BUNDLE_MIN_ITEMS . ' items left' : BUNDLE_STATUSES[$bundle['status']]) ?></span>
                    <?php if ($bundle['status'] === 'rejected' && $bundle['review_note'] !== ''): ?><span class="meta"><?= e($bundle['review_note']) ?></span><?php endif; ?>
                    <?php if ($bundle['status'] !== 'done'): ?><a class="button small ghost" href="bundle-form?id=<?= (int) $bundle['id'] ?>">Edit</a><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<nav class="my-listing-filters" aria-label="Filter your listings">
    <?php foreach ($filters as $key => $option): ?>
        <a href="my-listings<?= $key === 'all' ? '' : '?filter=' . e($key) ?>"
           <?= $filter === $key ? 'aria-current="page"' : '' ?>>
            <?= e($option['label']) ?> <span><?= (int) $filterCounts[$key] ?></span>
        </a>
    <?php endforeach; ?>
</nav>

<?php if (!$listings): ?>
    <div class="empty">
        <p>You haven't listed anything yet.</p>
        <p><a class="button" href="listing-form">List your first item or skill</a></p>
    </div>
<?php elseif (!$visibleListings): ?>
    <div class="empty">
        <p>No listings in this section.</p>
        <p><a href="my-listings">View all your listings</a></p>
    </div>
<?php else: ?>
    <?php // The tick boxes on each card belong to this form (form="bulk-form"), so the cards can keep their own forms. ?>
    <form method="post" action="listing-action" id="bulk-form" class="bulk-bar bulk-dock" aria-labelledby="bulk-heading">
        <?= csrf_field() ?>
        <input type="hidden" name="filter" value="<?= e($filter) ?>">
        <h2 id="bulk-heading" class="sr-only">Change several listings</h2>
        <label class="check bulk-select-all" hidden><input type="checkbox" id="bulk-select-all"> Select all</label>
        <p class="bulk-count" id="bulk-count" aria-live="polite">Tick listings below to change several at once.</p>
        <div class="bulk-buttons">
            <button type="submit" class="button small ghost" name="action" value="bulk_done">Mark sold</button>
            <button type="submit" class="button small ghost" name="action" value="bulk_renew"
                    title="Confirms they're still available, and brings back any hidden until you confirmed">Renew</button>
            <button type="submit" class="button small danger" name="action" value="bulk_delete">Delete</button>
        </div>
    </form>
    <div class="grid my-listings-grid">
        <?php foreach ($visibleListings as $listing):
            $photo = photo_thumb_url($listing['photo']);
            $isReserved = $listing['status'] === 'active' && (int) $listing['reserved'] === 1;
            $statusKey = $isReserved ? 'reserved' : $listing['status'];
            if ($paused && $listing['status'] === 'active') {
                $statusKey = 'paused';
            }
            // A short label (so it fits on narrow cards) and what it means, in a tooltip.
            [$statusLabel, $statusTip] = match ($statusKey) {
                'active'   => ['Live', 'Anyone can see it and message you about it.'],
                'reserved' => ['Reserved', 'Still listed, marked as reserved for someone.'],
                'paused'   => ['Paused', 'Hidden while you\'re taking a break.' . ($isReserved ? ' It\'s also reserved for someone.' : '')],
                'done'     => ['Sold', 'Marked as sold or gone. It stays here so you can list a similar one.'],
                'pending'  => ['In review', 'Waiting for the site team to check it. You\'ll get a message when it\'s live.'],
                'rejected' => ['Not approved', 'The site team didn\'t approve it. Edit it to send it again.'],
                'stale'    => ['Check it', 'Hidden until you confirm it\'s still available.'],
                'draft'    => ['Draft', 'Only you can see it. Press Finish to carry on.'],
                default    => [LISTING_STATUSES[$listing['status']] ?? ucfirst((string) $listing['status']), ''],
            };
        ?>
            <article class="card my-listing-card">
                <label class="my-listing-select">
                    <input type="checkbox" name="ids[]" value="<?= (int) $listing['id'] ?>" form="bulk-form" data-bulk-item>
                    <span class="sr-only">Select <?= e($listing['title']) ?></span>
                </label>
                <?php if ($listing['kind'] === 'sell' && $listing['charity_name'] !== '' && (int) $listing['charity_percent'] > 0
                    && $listing['donation_amount_pence'] === null && $listing['status'] !== 'done'): ?>
                    <?php // Over the photo's bottom corner (outside the link, so a tap shows the details rather than opening the listing). ?>
                    <div class="my-listing-overlay">
                        <?= pledge_chip((int) $listing['charity_percent'], (string) $listing['charity_name'], 'When it sells, mark it sold and confirm here how much you donated.') ?>
                    </div>
                <?php endif; ?>
                <a class="my-listing-link" href="<?= $listing['status'] === 'draft' ? 'listing-form?id=' : 'listing?id=' ?><?= (int) $listing['id'] ?>">
                    <div class="card-photo<?= $photo ? '' : ' no-photo' ?>">
                        <?php if ($photo): ?>
                            <img src="<?= e($photo) ?>" alt="" loading="lazy">
                        <?php else: ?>
                            <?= listing_placeholder((string) $listing['category'], (string) $listing['subcategory']) ?>
                        <?php endif; ?>
                        <?= $statusTip !== '' ? tip_label(e($statusLabel), e($statusTip), 'my-listing-status status-' . $statusKey) : '<span class="my-listing-status status-' . e($statusKey) . '">' . e($statusLabel) . '</span>' ?>
                        <span class="kind kind-<?= e($listing['kind']) ?>"><?= e(LISTING_KINDS[$listing['kind']]) ?></span>
                    </div>
                    <div class="card-body">
                        <h3><?= e($listing['title']) ?></h3>
                        <?php if ($listing['status'] === 'done' && $listing['sold_to_name'] !== null): ?>
                            <p class="meta">Sold to <?= e($listing['sold_to_name']) ?></p>
                        <?php endif; ?>
                        <p class="price"><?= listing_price_label($listing) ?><?= listing_was_price_html($listing) ?></p>
                        <p class="meta"><?= e(subcategory_name($listing['category'], $listing['subcategory'])) ?> · <?= e(nice_date($listing['created_at'])) ?></p>
                        <?php $views = (int) ($listing['view_count'] ?? 0); $favs = (int) $listing['favourite_total']; ?>
                        <p class="my-listing-stats">
                            <span><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg><?= $views ?> view<?= $views === 1 ? '' : 's' ?></span>
                            <span><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8l1.1 1.1L12 21l7.8-7.5 1.1-1.1a5.5 5.5 0 0 0-.1-7.8Z"/></svg><?= $favs ?> favourite<?= $favs === 1 ? '' : 's' ?></span>
                            <?php $asked = (int) $listing['enquirer_total']; ?>
                            <span><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 5h16v11H9l-5 4z"/></svg><?= $asked ?> messaged</span>
                        </p>
                        <?php if ($listing['unread']): ?>
                            <p class="my-listing-unread"><?= (int) $listing['unread'] ?> new message<?= (int) $listing['unread'] === 1 ? '' : 's' ?></p>
                        <?php endif; ?>
                        <?php if ($listing['status'] === 'rejected' && $listing['review_note'] !== ''): ?>
                            <p class="meta"><?= e($listing['review_note']) ?></p>
                        <?php endif; ?>
                    </div>
                </a>
                <div class="my-listing-actions">
                    <?php if ($listing['kind'] === 'sell' && $listing['charity_name'] !== '' && (int) $listing['charity_percent'] > 0): ?>
                        <?php if ($listing['donation_amount_pence'] !== null): ?>
                            <p class="meta"><?= e(money((int) $listing['donation_amount_pence'])) ?> donated to <?= e($listing['charity_name']) ?></p>
                        <?php elseif ($listing['status'] === 'done'): ?>
                            <form method="post" action="charity-donation" class="inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int) $listing['id'] ?>">
                                <label class="meta" for="donation-amount-<?= (int) $listing['id'] ?>">Donated (<?= e(config('currency')) ?>)</label>
                                <input id="donation-amount-<?= (int) $listing['id'] ?>" name="amount" type="number" min="0.01" max="999999.99" step="0.01" placeholder="Amount" required>
                                <button class="button small">Confirm donation</button>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($listing['status'] === 'stale' || ($listing['status'] === 'active' && $listing['availability_reminder_at'])): ?>
                        <form method="post" action="listing-action">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int) $listing['id'] ?>">
                            <button class="button small" name="action" value="confirm_available">Confirm available</button>
                        </form>
                    <?php endif; ?>
                    <a class="button small<?= $listing['status'] === 'draft' ? '' : ' ghost' ?>" href="listing-form?id=<?= (int) $listing['id'] ?>"><?= $listing['status'] === 'draft' ? 'Finish' : 'Edit' ?></a>
                    <?php if ($listing['status'] === 'done'): // sold: the next one is the likely step ?>
                        <a class="button small" href="listing-form?copy=<?= (int) $listing['id'] ?>" aria-label="List a similar item to <?= e($listing['title']) ?>">List a similar item</a>
                    <?php else: ?>
                        <a class="button small ghost" href="listing-form?copy=<?= (int) $listing['id'] ?>" aria-label="List another like <?= e($listing['title']) ?>">Copy</a>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php render_footer();
