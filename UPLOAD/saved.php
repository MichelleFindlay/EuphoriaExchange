<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
$uid = (int) $user['id'];

$stmt = db()->prepare(
    'SELECT l.*
     FROM saved_listings s
     JOIN listings l ON l.id = s.listing_id
     JOIN users u ON u.id = l.user_id
     WHERE s.user_id = ? AND l.status = \'active\' AND u.is_banned = 0
       AND NOT EXISTS (
           SELECT 1 FROM member_blocks mb
           WHERE (mb.blocker_id = ? AND mb.blocked_id = l.user_id)
              OR (mb.blocker_id = l.user_id AND mb.blocked_id = ?)
       )
     ORDER BY s.created_at DESC'
);
$stmt->execute([$uid, $uid, $uid]);
$savedListings = $stmt->fetchAll();
favourite_counts(array_column($savedListings, 'id')); // one query for every card's heart

$stmt = db()->prepare('SELECT * FROM saved_searches WHERE user_id = ? ORDER BY created_at DESC');
$stmt->execute([$uid]);
$savedSearches = $stmt->fetchAll();

$heldForMe = reservations_held_for($uid); // items sellers are holding for this member

render_header('Favourites');
?>
<h1>Favourites</h1>
<?php if ($heldForMe): ?>
<section class="held-for-you" id="held">
    <h2>Held for you</h2>
    <p class="hint">Sellers have reserved these for you. Arrange to collect them before the reservation ends, when they're available to everyone again.</p>
    <ul class="held-list">
        <?php foreach ($heldForMe as $held): ?>
            <li>
                <a href="messages?listing=<?= (int) $held['id'] ?>&amp;with=<?= (int) $held['owner_id'] ?>"><?= e($held['title']) ?></a>
                <span class="meta">from <?= e($held['owner_name']) ?><?= $held['reserved_until'] ? ', until ' . e(reservation_until_text((string) $held['reserved_until'])) : '' ?></span>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>
<section>
    <h2>Your favourites <?= help_tip('Favourites', 'Listings you\'ve saved with the heart. If one gets cheaper, we tell you straight away. Your weekly email also tells you if one gets reserved or goes.', 'browsing-and-searching') ?></h2>
    <div class="empty" id="saved-favourites-empty" <?= $savedListings ? 'hidden' : '' ?>>
        <?= site_cat('', '{Cat} is saving you a spot.') ?>
        <p>No favourites yet. Tap the heart on any listing to add it here.</p>
    </div>
    <div class="grid saved-items-grid" <?= !$savedListings ? 'hidden' : '' ?>>
        <?php foreach ($savedListings as $listing): ?>
            <?= listing_card($listing) ?>
        <?php endforeach; ?>
    </div>
</section>

<section>
    <h2>Saved searches <?= help_tip('Saved searches', 'Sets of filters you\'ve saved from Browse. Turn on instant alerts to hear as soon as something new matches.', 'saved-searches-and-alerts') ?></h2>
    <p class="hint">Searches with instant alerts tell you (by notification, and push if it's on) as soon as something new matches. All of them go in your weekly email when that's on in <a href="<?= e(account_url('notifications', 'email-notifications')) ?>">Account → Notifications</a>.</p>
    <?php if (!$savedSearches): ?>
        <div class="empty"><p>No saved searches yet. Choose filters on Browse and select “Save this search”.</p></div>
    <?php else: ?>
        <ul class="saved-list">
            <?php foreach ($savedSearches as $search): $criteria = decode_saved_search((string) $search['criteria']) ?? saved_search_defaults(); ?>
                <li>
                    <?php $chips = saved_search_chips($criteria); ?>
                    <a href="<?= e(saved_search_url($criteria)) ?>"><?= e($search['name']) ?></a>
                    <span class="meta">Created <?= e(nice_date($search['created_at'])) ?><?= $search['alert_now'] ? ' · instant alerts on' : '' ?></span>
                    <?php if ($chips): ?>
                        <ul class="saved-search-chips" aria-label="Filters in this search">
                            <?php foreach ($chips as $chip): ?>
                                <li>
                                    <?php if (count($chips) > 1): ?>
                                        <form method="post" action="saved-action" class="inline">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="remove_search_filter">
                                            <input type="hidden" name="search_id" value="<?= (int) $search['id'] ?>">
                                            <input type="hidden" name="filter" value="<?= e($chip['key']) ?>">
                                            <button type="submit" class="filter-chip" aria-label="Take <?= e($chip['label']) ?> off this search"><?= e($chip['label']) ?> <span aria-hidden="true">&times;</span></button>
                                        </form>
                                    <?php else: ?>
                                        <span class="filter-chip"><?= e($chip['label']) ?></span>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                            <li><a class="saved-search-edit" href="<?= e(saved_search_url($criteria)) ?>#browse-filters">Edit on Browse</a></li>
                        </ul>
                    <?php endif; ?>
                    <form method="post" action="saved-action" class="inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="toggle_alert">
                        <input type="hidden" name="search_id" value="<?= (int) $search['id'] ?>">
                        <input type="hidden" name="alert_now" value="<?= $search['alert_now'] ? '0' : '1' ?>">
                        <button class="button small ghost"><?= $search['alert_now'] ? 'Turn off instant alerts' : 'Tell me straight away' ?></button>
                    </form>
                    <form method="post" action="saved-action" class="inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete_search">
                        <input type="hidden" name="search_id" value="<?= (int) $search['id'] ?>">
                        <button class="button small ghost">Remove</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
<?php render_footer(); ?>
