<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_member_if_locked();

/*
 * One bundle: the items still available, the price for the lot, and a message form.
 * Messages go into a conversation about the bundle's first item, marked as being about
 * the whole bundle (see lib/listings/bundle_lib.php).
 */
$viewer = current_user();
$user = $viewer && is_approved($viewer) ? $viewer : null;
$bundle = find_bundle((int) ($_GET['id'] ?? 0));
$items = $bundle ? bundle_items((int) $bundle['id']) : [];
$isOwner = $bundle && $user && (int) $user['id'] === (int) $bundle['owner_id'];
// Things the viewer has muted are left out (and counted, so the price still makes sense).
$hiddenCount = 0;
if ($bundle && $user && !$isOwner) {
    $shown = array_values(array_filter($items, static fn (array $l): bool => !listing_is_muted($l, $user)));
    $hiddenCount = count($items) - count($shown);
    $items = $shown;
}
if (!$bundle || !bundle_visible_to($bundle, $viewer, count($items) + $hiddenCount)) {
    http_response_code(404);
    render_header('Not found');
    echo '<div class="empty">' . site_cat('page', '{Cat} may have knocked it off the table.', ['peek']) . '<h1>Bundle not found</h1><p>It may have sold or been removed. <a href="./">Back to browsing</a>.</p></div>';
    render_footer();
    exit;
}
favourite_counts(array_column($items, 'id'));
$itemCount = count($items) + $hiddenCount;
$separately = array_sum(array_map(static fn (array $l): int => $l['kind'] === 'sell' ? (int) $l['price_pence'] : 0, $items));
$allForSale = $items && !array_filter($items, static fn (array $l): bool => $l['kind'] !== 'sell');
// The conversation is filed under the first item that's still free to ask about.
$open = array_values(array_filter($items, static fn (array $l): bool => !(int) $l['reserved']));
$anchor = $open[0] ?? null;
$canMessage = $user && !$isOwner && $bundle['status'] === 'active' && $anchor && $itemCount >= BUNDLE_MIN_ITEMS;

render_header($bundle['title']);
?>
<p class="breadcrumbs"><a href="./">Browse</a> › <a href="member?id=<?= (int) $bundle['owner_id'] ?>"><?= e($bundle['display_name']) ?></a> › Bundle</p>

<article class="bundle-page">
    <header class="bundle-head">
        <?php if ($bundle['status'] === 'pending'): ?>
            <p class="flash flash-info">Waiting for review. Only you and the admins can see this bundle until it's approved.</p>
        <?php elseif ($bundle['status'] === 'rejected'): ?>
            <div class="flash flash-error"><strong>This bundle wasn't approved.</strong>
                <?php if ($bundle['review_note'] !== ''): ?><br>Reason: <?= e($bundle['review_note']) ?><?php endif; ?>
                <br>You can edit it and send it for review again.</div>
        <?php elseif ($bundle['status'] === 'done'): ?>
            <p class="flash flash-info">This bundle has been sold.</p>
        <?php elseif ($itemCount < BUNDLE_MIN_ITEMS): ?>
            <p class="flash flash-info">Fewer than <?= BUNDLE_MIN_ITEMS ?> of these items are still available, so the bundle is hidden from other members.<?= $isOwner ? ' Edit it to add more, or remove it.' : '' ?></p>
        <?php endif; ?>
        <?php if ($isOwner && listings_paused($user)): ?>
            <p class="flash flash-info">Your listings are paused, so only you can see this bundle. <a href="my-listings#pause">Bring them back</a></p>
        <?php endif; ?>
        <span class="kind kind-bundle">Bundle</span>
        <h1><?= e($bundle['title']) ?></h1>
        <p class="price big"><?= e(bundle_price_label($bundle, $itemCount)) ?></p>
        <?php if ($allForSale && $separately > 0 && $bundle['price_pence'] !== null && $hiddenCount === 0): ?>
            <p class="meta"><?= e(money($separately)) ?> if bought separately<?= (int) $bundle['price_pence'] < $separately ? ', so you save ' . e(money($separately - (int) $bundle['price_pence'])) : '' ?>.</p>
        <?php endif; ?>
        <?php if ($bundle['description'] !== ''): ?><div class="description"><?= nl2br(e($bundle['description'])) ?></div><?php endif; ?>
        <a class="lister" href="member?id=<?= (int) $bundle['owner_id'] ?>" aria-label="View <?= e($bundle['display_name']) ?>'s profile">
            <?php if ($user && $bundle['profile_photo']): ?><img class="lister-avatar" src="<?= e(profile_photo_url((int) $bundle['owner_id'], $bundle['profile_photo'])) ?>" alt=""><?php endif; ?>
            <span>
                <strong><?= e($bundle['display_name']) ?></strong>
                <?php if ($bundle['pronouns'] !== ''): ?><span class="pronouns">(<?= e($bundle['pronouns']) ?>)</span><?php endif; ?>
                <?= good_swaps_badge((int) $bundle['owner_id']) ?>
            </span>
            <span class="tag">View profile</span>
        </a>
    </header>

    <h2><?= count($items) ?> <?= count($items) === 1 ? 'item' : 'items' ?> in this bundle</h2>
    <?php if ($hiddenCount): ?>
        <p class="hint muted-note"><?= $hiddenCount ?> more <?= $hiddenCount === 1 ? 'item is' : 'items are' ?> hidden because <?= $hiddenCount === 1 ? 'it matches' : 'they match' ?> your muted words or categories. <a href="account?section=muted">Change what you've muted</a></p>
    <?php endif; ?>
    <?php if ($items): ?>
        <div class="grid">
            <?php foreach ($items as $l): ?><?= listing_card($l) ?><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($isOwner): ?>
        <div class="owner-actions">
            <?php if ($bundle['status'] !== 'done'): ?>
                <a class="button" href="bundle-form?id=<?= (int) $bundle['id'] ?>">Edit bundle</a>
            <?php endif; ?>
            <?php if ($bundle['status'] === 'active' && $items): ?>
                <form method="post" action="bundle-action" class="inline" data-confirm="Mark the bundle and all <?= count($items) ?> of its available items as sold?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int) $bundle['id'] ?>">
                    <button class="button" name="action" value="done">Mark all as sold</button>
                </form>
            <?php endif; ?>
            <form method="post" action="bundle-action" class="inline" data-confirm="Remove this bundle? The items stay listed on their own.">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int) $bundle['id'] ?>">
                <button class="button danger" name="action" value="remove">Remove bundle</button>
            </form>
        </div>
        <p class="hint">Removing the bundle keeps each item listed. Marking it sold marks every item still available as sold.</p>
    <?php elseif ($canMessage): ?>
        <form class="contact" method="post" action="messages?listing=<?= (int) $anchor['id'] ?>&amp;with=<?= (int) $bundle['owner_id'] ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="bundle_id" value="<?= (int) $bundle['id'] ?>">
            <label for="body">Message <?= e($bundle['display_name']) ?> about the whole bundle</label>
            <textarea id="body" name="body" rows="4" required maxlength="2000" placeholder="Hi! I'd love to take the lot. I could meet at…"></textarea>
            <button type="submit" class="button">Send message</button>
        </form>
        <p class="safety-note">Meet somewhere public and tell a friend where you're going. Never pay in advance or with gift cards. <a href="rules#safety">Safety tips</a></p>
    <?php elseif (!$viewer && $bundle['status'] === 'active'): ?>
        <p><a class="button" href="login?next=<?= e(urlencode('bundle?id=' . $bundle['id'])) ?>">Log in to message</a></p>
    <?php endif; ?>

    <?php if ($user && !$isOwner): ?>
        <p class="member-safety-actions"><a class="button small ghost" href="report?type=bundle&amp;id=<?= (int) $bundle['id'] ?>">Report bundle</a></p>
    <?php endif; ?>

    <?php if (!$isOwner && is_admin($viewer)): ?>
        <div class="admin-panel">
            <strong>Admin</strong>
            <form method="post" action="bundle-action" class="inline" data-confirm="Remove this bundle from the site? The items stay listed.">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int) $bundle['id'] ?>">
                <button class="button small danger" name="action" value="admin_remove">Remove bundle</button>
            </form>
        </div>
    <?php endif; ?>
</article>
<?php render_footer();
