<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Posting or editing a wanted ask.
 */
$user = require_login();
if (!wanted_enabled()) {
    wanted_unavailable();
}
$uid = (int) $user['id'];
$cats = enabled_categories();

$id = (int) ($_GET['id'] ?? 0);
$existing = null;
if ($id) {
    $stmt = db()->prepare("SELECT * FROM wanted_posts WHERE id = ? AND user_id = ? AND status = 'open'");
    $stmt->execute([$id, $uid]);
    $existing = $stmt->fetch() ?: null;
    if (!$existing) {
        flash('error', 'You can only edit your own open wanted posts.');
        redirect('wanted');
    }
}

$errors = [];
// Unsaved typing is kept in this browser (see "drafts" in js/app.js).
$draftKey = (demo_active() ? 'demowanted' : 'wanted') . ':' . $uid . ':' . ($existing ? (int) $existing['id'] : 'new');
$v = $existing
    ? ['category' => $existing['category'] . '/' . $existing['subcategory']] + $existing
    : ['category' => input($_GET, 'cat', 100), 'title' => '', 'description' => '', 'size' => '', 'area' => $user['area'], 'needed_by' => ''];

if (is_post()) {
    verify_csrf();
    [$data, $errors] = validate_wanted($_POST);
    if (!$existing) {
        $stmt = db()->prepare("SELECT COUNT(*) FROM wanted_posts WHERE user_id = ? AND status = 'open'");
        $stmt->execute([$uid]);
        if ((int) $stmt->fetchColumn() >= WANTED_MAX_OPEN) {
            $errors['rules'] = 'You have ' . WANTED_MAX_OPEN . ' open wanted posts. Close one you no longer need first.';
        }
    }
    if (!$errors) {
        if ($existing) {
            db()->prepare('UPDATE wanted_posts SET category = ?, subcategory = ?, title = ?, description = ?, size = ?, area = ?, needed_by = ?,
                           updated_at = UTC_TIMESTAMP() WHERE id = ? AND user_id = ?')
                ->execute([...array_values($data), $id, $uid]);
            flash('success', 'Wanted post updated.');
        } else {
            db()->prepare('INSERT INTO wanted_posts (category, subcategory, title, description, size, area, needed_by, user_id)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([...array_values($data), $uid]);
            $id = (int) db()->lastInsertId();
            flash('success', 'Your wanted post is up. We\'ll let you know about offers and matching listings.');
        }
        $_SESSION['clear_drafts'][] = $draftKey;
        redirect('wanted?id=' . $id);
    }
    $v = array_merge($v, $data);
    $v['category'] = input($_POST, 'category', 100);
    $v['needed_by'] = input($_POST, 'needed_by', 10);
}

render_header($existing ? 'Edit wanted post' : 'Post a wanted ask');
?>
<section class="form-page">
    <h1><?= $existing ? 'Edit wanted post' : 'Post a wanted ask' ?></h1>
    <p class="lede">Say what you're looking for. You can ask for items or for help, such as a lift or a voice practice buddy.</p>
    <div class="rules-box compact">
        <strong>House rules apply:</strong> no asking for hormones, prescription medication, needles or sharps.
    </div>
    <?php if (isset($errors['rules'])): ?><div class="flash flash-error" role="alert"><?= e($errors['rules']) ?></div><?php endif; ?>

    <form method="post" novalidate data-size-types="<?= e(json_encode(CATEGORY_SIZE_TYPES)) ?>"
          data-draft="<?= e($draftKey) ?>" <?= is_post() ? '' : 'data-draft-restore' ?>>
        <?= csrf_field() ?>
        <label for="category">Category</label>
        <select id="category" name="category" required>
            <option value="">Choose…</option>
            <?php foreach ($cats as $cslug => $c): ?>
                <optgroup label="<?= e($c['name']) ?>">
                    <option value="<?= e($cslug . '/') ?>" <?= $v['category'] === $cslug . '/' ? 'selected' : '' ?>>Anything in <?= e($c['name']) ?></option>
                    <?php foreach ($c['subs'] as $sslug => $s): $val = "$cslug/$sslug"; ?>
                        <option value="<?= e($val) ?>" <?= $v['category'] === $val ? 'selected' : '' ?>><?= e($s['name']) ?></option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endforeach; ?>
        </select>
        <?= field_error($errors, 'category') ?>
        <?php $liftValues = lift_category_values(); ?>
        <div class="rule-hint" id="hint-lift" data-show-for-category="<?= e(implode(',', $liftValues)) ?>" <?= in_array($v['category'], $liftValues, true) ? '' : 'hidden' ?>>
            <strong>Lifts must be free.</strong>
            <ul><?php foreach (lift_rules() as $rule): ?><li><?= e($rule) ?></li><?php endforeach; ?></ul>
        </div>

        <label for="title">What are you looking for?</label>
        <input id="title" name="title" maxlength="120" value="<?= e($v['title']) ?>" placeholder="e.g. Half binder, size L">
        <?= field_error($errors, 'title') ?>

        <label for="description">Details</label>
        <textarea id="description" name="description" rows="5" maxlength="2000" placeholder="Colour, style, how soon you need it, whether you can swap or pay…"><?= e($v['description']) ?></textarea>
        <?= field_error($errors, 'description') ?>

        <div class="charity-row">
            <div>
                <label for="size">Size <span class="hint">optional, helps match listings</span></label>
                <?= size_picker('size', (string) $v['size']) ?>
            </div>
            <div>
                <label for="needed_by">Needed by <span class="hint">optional</span></label>
                <input id="needed_by" name="needed_by" type="date" value="<?= e((string) $v['needed_by']) ?>">
                <?= field_error($errors, 'needed_by') ?>
            </div>
        </div>

        <div class="label-row"><label for="area">Your general area <span class="hint">optional, a town or neighbourhood, never your address</span></label><?= places_info_tip() ?></div>
        <input id="area" name="area" maxlength="100" value="<?= e($v['area']) ?>" list="area-suggestions" autocomplete="off"><?= area_datalist() ?>

        <p class="hint">Posts close automatically after their "needed by" date, or after <?= WANTED_EXPIRE_DAYS ?> days.</p>
        <button type="submit" class="button"><?= $existing ? 'Save changes' : 'Post' ?></button>
        <a class="button ghost" href="<?= $existing ? 'wanted?id=' . (int) $existing['id'] : 'wanted' ?>">Cancel</a>
    </form>
</section>
<?php render_footer();
