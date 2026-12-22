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
// ?help=1: asking for help with a skill (a help request, see wanted_lib.php) starts in Skills and services.
$helpCategory = (string) (array_key_first(array_filter($cats, static fn (array $c): bool => !empty($c['service']))) ?? '');
$askingHelp = !$existing && ($_GET['help'] ?? '') === '1' && $helpCategory !== '';
$v = $existing
    ? ['category' => $existing['category'] . '/' . $existing['subcategory']] + $existing
    : ['category' => $askingHelp && input($_GET, 'cat', 100) === '' ? $helpCategory . '/' : input($_GET, 'cat', 100),
       'title' => '', 'description' => '', 'size' => '', 'area' => $user['area'], 'needed_by' => '',
       'meas_chest' => null, 'meas_waist' => null, 'meas_inside_leg' => null, 'meas_length' => null];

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
                           meas_chest = ?, meas_waist = ?, meas_inside_leg = ?, meas_length = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND user_id = ?')
                ->execute([...array_values($data), $id, $uid]);
            flash('success', 'Wanted post updated.');
        } else {
            db()->prepare('INSERT INTO wanted_posts (category, subcategory, title, description, size, area, needed_by,
                           meas_chest, meas_waist, meas_inside_leg, meas_length, user_id)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([...array_values($data), $uid]);
            $id = (int) db()->lastInsertId();
            $helpersTold = 0;
            if (is_service_category($data['category']) && ($posted = find_wanted($id))) {
                try {
                    $helpersTold = notify_help_request_helpers($posted); // members who offer that skill
                } catch (Throwable $ex) {
                    error_log('Euphoria Exchange: help request notices failed: ' . $ex->getMessage());
                }
            }
            flash('success', is_service_category($data['category'])
                ? 'Your help request is up.' . ($helpersTold ? ' ' . $helpersTold . ($helpersTold === 1 ? ' member who offers this skill has' : ' members who offer this skill have') . ' been told.' : '')
                    . ' We\'ll let you know when someone offers to help.'
                : 'Your wanted post is up. We\'ll let you know about offers and matching listings.');
        }
        $_SESSION['clear_drafts'][] = $draftKey;
        redirect('wanted?id=' . $id);
    }
    $v = array_merge($v, $data);
    $v['category'] = input($_POST, 'category', 100);
    $v['needed_by'] = input($_POST, 'needed_by', 10);
}

$pageTitle = $existing ? 'Edit wanted post' : ($askingHelp ? 'Ask for help' : 'Post a wanted ask');
render_header($pageTitle);
?>
<section class="form-page">
    <h1><?= e($pageTitle) ?></h1>
    <?php if ($askingHelp): ?>
        <p class="lede">Say what you need a hand with, such as taking in some trousers, doing your makeup for an event or a form to fill in. Members who offer that skill as a time-swap will be told, and you'll see who they are on your post.</p>
    <?php else: ?>
        <p class="lede">Say what you're looking for. You can ask for items or for help, such as a lift or a voice practice buddy.</p>
    <?php endif; ?>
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

        <label for="title"><?= $askingHelp ? 'What do you need help with?' : 'What are you looking for?' ?></label>
        <input id="title" name="title" maxlength="120" value="<?= e($v['title']) ?>" placeholder="<?= $askingHelp ? 'e.g. Can someone take in these trousers?' : 'e.g. Half binder, size L' ?>">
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
        <?php if (function_exists('wanted_measurements_for')): ?>
            <?php // Roughly the measurements wanted (clothing): listings close to them match too, even in another size. ?>
            <?php $wantedMeasureFor = wanted_measurements_for(); [$wantCat, $wantSub] = array_pad(explode('/', (string) $v['category'], 2), 2, ''); ?>
            <fieldset class="measure-fieldset" id="wanted-measure-field" data-measure-for="<?= e(json_encode($wantedMeasureFor)) ?>" data-measure-follow="category"
                      <?= isset($wantedMeasureFor[$wantCat . '/' . $wantSub]) ? '' : 'hidden' ?>>
                <legend>Measurements <span class="hint">optional, of something that fits you well, laid flat. Listings within about an inch match, whatever size they say</span></legend>
                <?= measurement_fields(array_keys(array_filter(MEASUREMENTS, static fn (array $m): bool => $m[5] !== null)), listing_measurements($v), (string) ($_SESSION['measure_unit'] ?? 'cm'), 'wanted-meas') ?>
                <?= field_error($errors, 'measurements') ?>
            </fieldset>
        <?php endif; ?>

        <div class="label-row"><label for="area">Your general area <span class="hint">optional, a town or neighbourhood, never your address</span></label><?= places_info_tip() ?></div>
        <input id="area" name="area" maxlength="100" value="<?= e($v['area']) ?>" list="area-suggestions" autocomplete="off"><?= area_datalist() ?>

        <p class="hint">Posts close automatically after their "needed by" date, or after <?= WANTED_EXPIRE_DAYS ?> days.</p>
        <button type="submit" class="button"><?= $existing ? 'Save changes' : 'Post' ?></button>
        <a class="button ghost" href="<?= $existing ? 'wanted?id=' . (int) $existing['id'] : 'wanted' ?>">Cancel</a>
    </form>
</section>
<?php render_footer();
