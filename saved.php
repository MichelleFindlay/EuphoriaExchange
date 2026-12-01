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

render_header('Favourites');
?>
<h1>Favourites</h1>
<section>
    <h2>Your favourites</h2>
    <div class="empty" id="saved-favourites-empty" <?= $savedListings ? 'hidden' : '' ?>>
        <p>No favourites yet. Tap the heart on any listing to add it here.</p>
    </div>
    <div class="grid saved-items-grid" <?= !$savedListings ? 'hidden' : '' ?>>
        <?php foreach ($savedListings as $listing): ?>
            <?= listing_card($listing) ?>
        <?php endforeach; ?>
    </div>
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
<?php render_footer(); ?>
