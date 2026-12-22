<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Make or edit a bundle: group some of your live listings into one deal (lib/listings/bundle_lib.php).
 */
$user = require_login();
$uid = (int) $user['id'];

$id = (int) ($_GET['id'] ?? 0);
$existing = null;
if ($id) {
    $existing = find_bundle($id);
    if (!$existing || (int) $existing['user_id'] !== $uid || in_array($existing['status'], ['removed', 'done'], true)) {
        flash('error', 'You can only edit your own bundles that haven\'t been sold.');
        redirect('my-listings');
    }
}

$candidates = bundle_candidate_listings($uid);
$candidateIds = array_map('intval', array_column($candidates, 'id'));
$errors = [];
$v = $existing
    ? ['title' => $existing['title'], 'description' => $existing['description'],
       'price' => $existing['price_pence'] !== null && (int) $existing['price_pence'] > 0 ? number_format($existing['price_pence'] / 100, 2, '.', '') : '',
       'free' => $existing['price_pence'] !== null && (int) $existing['price_pence'] === 0]
    : ['title' => '', 'description' => '', 'price' => '', 'free' => false];
$chosen = $existing
    ? array_map('intval', array_column(bundle_items((int) $existing['id']), 'id'))
    : array_map('intval', is_array($_GET['listings'] ?? null) ? $_GET['listings'] : []);

if (is_post()) {
    verify_csrf();
    [$data, $chosen, $errors] = validate_bundle($_POST, $candidateIds);
    if (!$errors) {
        // Review words set by admins send it for a check first, even when review is off.
        $review = needs_review($user) || (!is_admin($user) && find_review_terms($data['title'] . ' ' . $data['description']));
        if ($existing) {
            $status = $review ? 'pending' : 'active';
            db()->prepare('UPDATE bundles SET title = ?, description = ?, price_pence = ?, status = ?, review_note = ?, updated_at = UTC_TIMESTAMP()
                           WHERE id = ? AND user_id = ?')
                ->execute([$data['title'], $data['description'], $data['price_pence'], $status,
                    $status === 'pending' ? '' : $existing['review_note'], $existing['id'], $uid]);
            $bundleId = (int) $existing['id'];
        } else {
            db()->prepare('INSERT INTO bundles (user_id, title, description, price_pence, status) VALUES (?, ?, ?, ?, ?)')
                ->execute([$uid, $data['title'], $data['description'], $data['price_pence'], $review ? 'pending' : 'active']);
            $bundleId = (int) db()->lastInsertId();
        }
        save_bundle_listings($bundleId, $chosen);
        flash('success', $review
            ? 'Thanks! An admin will check your bundle before it goes live.'
            : ($existing ? 'Bundle updated.' : 'Your bundle is live. It shows on your profile and on each item in it.'));
        if (listings_paused($user)) {
            flash('info', 'Your listings are paused, so other members won\'t see this bundle until you bring them back.');
        }
        redirect('bundle?id=' . $bundleId);
    }
    $v = [
        'title' => $data['title'], 'description' => $data['description'],
        'price' => input($_POST, 'price', 20), 'free' => !empty($_POST['free']),
    ];
}

render_header($existing ? 'Edit bundle' : 'Make a bundle');
?>
<section class="form-page">
    <h1><?= $existing ? 'Edit bundle' : 'Make a bundle' ?></h1>
    <p class="lede">Group some of your live listings into one deal, such as “all 5 for <?= e(money(2000)) ?>” or “take the lot”. Each item stays listed on its own as well, and buyers can ask about the whole bundle in one conversation.</p>

    <?php if (needs_review($user)): ?>
        <div class="flash flash-info">New bundles and changes are checked by an admin before they go live.</div>
    <?php endif; ?>
    <?php if (isset($errors['rules'])): ?>
        <div class="flash flash-error" role="alert"><?= e($errors['rules']) ?></div>
    <?php endif; ?>

    <?php if (count($candidates) < BUNDLE_MIN_ITEMS): ?>
        <div class="empty">
            <p>You need at least <?= BUNDLE_MIN_ITEMS ?> live listings to make a bundle.</p>
            <p><a class="button" href="listing-form">List something</a></p>
        </div>
    <?php else: ?>
    <form method="post" novalidate>
        <?= csrf_field() ?>
        <label for="title">Bundle title</label>
        <input id="title" name="title" maxlength="120" required value="<?= e($v['title']) ?>" placeholder="e.g. Size 12 wardrobe clear-out">
        <?= field_error($errors, 'title') ?>

        <fieldset class="bundle-picker">
            <legend>Which listings are in it? <span class="hint">choose <?= BUNDLE_MIN_ITEMS ?> to <?= BUNDLE_MAX_ITEMS ?></span></legend>
            <?= field_error($errors, 'listings') ?>
            <div class="bundle-picker-grid">
                <?php foreach ($candidates as $l): $photo = photo_thumb_url($l['photo']); ?>
                    <label class="bundle-pick">
                        <input type="checkbox" name="listings[]" value="<?= (int) $l['id'] ?>" <?= in_array((int) $l['id'], $chosen, true) ? 'checked' : '' ?>>
                        <span class="bundle-pick-photo<?= $photo ? '' : ' no-photo' ?>" aria-hidden="true">
                            <?php if ($photo): ?><img src="<?= e($photo) ?>" alt="" loading="lazy"><?php else: ?><?= listing_placeholder((string) $l['category'], (string) ($l['subcategory'] ?? '')) ?><?php endif; ?>
                        </span>
                        <span><strong><?= e($l['title']) ?></strong> <span class="hint"><?= listing_card_price($l) ?></span></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <label for="price">Price for the lot (<?= e(config('currency')) ?>) <span class="hint">optional. Leave blank to let buyers make an offer</span></label>
        <input id="price" name="price" inputmode="decimal" value="<?= e($v['price']) ?>" placeholder="e.g. 20">
        <?= field_error($errors, 'price') ?>
        <label class="check"><input type="checkbox" name="free" value="1" <?= $v['free'] ? 'checked' : '' ?>> They're free to whoever takes them all</label>

        <label for="description">Anything else? <span class="hint">optional, e.g. “I'd rather they all go together”</span></label>
        <textarea id="description" name="description" rows="3" maxlength="1000"><?= e($v['description']) ?></textarea>

        <button type="submit" class="button"><?= $existing ? 'Save changes' : 'Publish bundle' ?></button>
        <a class="button ghost" href="<?= $existing ? 'bundle?id=' . (int) $existing['id'] : 'my-listings' ?>">Cancel</a>
    </form>
    <?php endif; ?>
</section>
<?php render_footer();
