<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
$uid = (int) $user['id'];

$stmt = db()->prepare(
    'SELECT l.id, l.title, l.category, l.subcategory, l.kind, l.price_pence, l.area, l.show_area, l.created_at, l.photo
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

$stmt = db()->prepare('SELECT * FROM saved_searches WHERE user_id = ? ORDER BY created_at DESC');
$stmt->execute([$uid]);
$savedSearches = $stmt->fetchAll();

$stmt = db()->prepare(
    'SELECT u.id, u.display_name, u.username
     FROM member_blocks b JOIN users u ON u.id = b.blocked_id
     WHERE b.blocker_id = ? ORDER BY u.display_name'
);
$stmt->execute([$uid]);
$blockedMembers = $stmt->fetchAll();

render_header('Favourites');
?>
<h1>Favourites</h1>
<section>
    <h2>Your favourites</h2>
    <?php if (!$savedListings): ?>
        <div class="empty"><p>No favourites yet. Tap the &#9825; heart on any listing to add it here.</p></div>
    <?php else: ?>
        <ul class="saved-list">
            <?php foreach ($savedListings as $listing): ?>
                <li>
                    <a href="listing?id=<?= (int) $listing['id'] ?>"><?= e($listing['title']) ?></a>
                    <span class="meta"><?= !empty($listing['show_area']) && $listing['area'] !== '' ? e($listing['area']) . ' · ' : '' ?><?= e(nice_date($listing['created_at'])) ?></span>
                    <form method="post" action="saved-action" class="inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="remove_listing">
                        <input type="hidden" name="listing_id" value="<?= (int) $listing['id'] ?>">
                        <input type="hidden" name="return" value="saved">
                        <button class="button small ghost" aria-label="Remove <?= e($listing['title']) ?> from favourites">Remove from favourites</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<section>
    <h2>Saved searches</h2>
    <p class="hint">Daily email alerts are sent when enabled in your account’s Email notifications.</p>
    <?php if (!$savedSearches): ?>
        <div class="empty"><p>No saved searches yet. Choose filters on Browse and select “Save this search”.</p></div>
    <?php else: ?>
        <ul class="saved-list">
            <?php foreach ($savedSearches as $search): $criteria = json_decode($search['criteria'], true) ?: []; ?>
                <li>
                    <a href="<?= e('./?' . http_build_query(array_filter($criteria, static fn ($value): bool => is_array($value)
                        ? $value !== []
                        : ($value !== '' && $value !== 0)))) ?>"><?= e($search['name']) ?></a>
                    <span class="meta">Created <?= e(nice_date($search['created_at'])) ?></span>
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

<section>
    <h2>Blocked members</h2>
    <?php if (!$blockedMembers): ?>
        <p class="hint">You haven’t blocked anyone.</p>
    <?php else: ?>
        <ul class="saved-list">
            <?php foreach ($blockedMembers as $blocked): ?>
                <li>
                    <span><strong><?= e($blocked['display_name']) ?></strong> <span class="meta">@<?= e($blocked['username']) ?></span></span>
                    <form method="post" action="member-action" class="inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="user_id" value="<?= (int) $blocked['id'] ?>">
                        <input type="hidden" name="return" value="saved">
                        <button class="button small ghost" name="action" value="unblock">Unblock</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
<?php render_footer(); ?>
