<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Asking for an organisation profile, or editing one you help run. A new profile waits for the
 * team (Admin → Review). On an approved profile a new name waits for the team too; the rest
 * changes straight away. A profile that wasn't approved goes back to the team when it's saved.
 */
$user = require_login();
$uid = (int) $user['id'];
$id = (int) ($_GET['id'] ?? 0);
$org = $id ? find_organisation($id) : null;
if ($id) {
    if (!$org || !organisation_can(organisation_membership($id, $uid), 'edit', is_admin($user))) {
        flash('error', 'Only the people running an organisation\'s profile can edit it.');
        redirect($org ? 'organisation?id=' . $id : 'organisations');
    }
}
$isNew = $org === null;

$errors = [];
$v = $org
    ? ['name' => $org['pending_name'] !== '' ? $org['pending_name'] : $org['name']] + $org
    : ['name' => '', 'kind' => 'group', 'area' => '', 'website' => '', 'description' => '', 'request_note' => ''];

if (is_post()) {
    verify_csrf();
    [$data, $errors] = validate_organisation($_POST, $isNew);
    if ($isNew && paused_for($user)) {
        $errors['rules'] = site_pause_message();
    }
    if ($isNew && member_pending_organisation_count($uid) >= ORGANISATION_MAX_PENDING) {
        $errors['rules'] = 'You already have ' . ORGANISATION_MAX_PENDING . ' organisation profiles waiting for the team. Please wait until they\'ve been looked at.';
    }
    // Its picture (a logo, say) and its cover image (the wide banner across the top of its profile):
    // stored like profile photos, with hidden details such as location removed.
    $newImages = ['photo' => null, 'cover' => null];
    $removeImages = [];
    foreach (array_keys($newImages) as $imageField) {
        $removeImages[$imageField] = !$isNew && !empty($_POST['remove_' . $imageField]) && $org[$imageField] !== null;
    }
    if (!$errors) {
        foreach (array_keys($newImages) as $imageField) {
            try {
                $newImages[$imageField] = store_photo(is_array($_FILES[$imageField] ?? null) ? $_FILES[$imageField] : null);
                if ($imageField === 'photo' && $newImages['photo'] !== null) {
                    fit_organisation_picture($newImages['photo']); // trims a logo's empty margin so it fills the circle
                }
            } catch (RuntimeException $ex) {
                $errors[$imageField] = $ex->getMessage();
            }
        }
        if ($errors) {
            foreach (array_filter($newImages) as $storedImage) {
                delete_photo($storedImage); // the other one failed: nothing is saved, so don't keep this
            }
        }
    }
    if (!$errors) {
        if ($isNew) {
            $pdo = db();
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO organisations (name, kind, area, website, description, request_note, requested_by, status, updated_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', UTC_TIMESTAMP())")
                ->execute([$data['name'], $data['kind'], $data['area'], $data['website'], $data['description'], $data['request_note'], $uid]);
            $id = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO organisation_members (organisation_id, user_id, role, invited_by, accepted_at) VALUES (?, ?, 'owner', NULL, UTC_TIMESTAMP())")
                ->execute([$id, $uid]);
            $pdo->commit();
            log_organisation($id, $uid, 'asked', $data['name']);
            flash('success', 'Thanks! The team will look at your organisation profile, and you\'ll get a notification when they have. Only you can see it until then.');
        } else {
            $renamed = $data['name'] !== $org['name'];
            // For the activity log: which parts changed (the text itself isn't copied there).
            $changed = array_keys(array_filter(['kind' => 'kind', 'area' => 'area', 'website' => 'website', 'description' => 'description'],
                static fn (string $field): bool => (string) $data[$field] !== (string) $org[$field]));
            $asTeam = is_admin($user) && organisation_role(organisation_membership($id, $uid)) !== 'owner';
            if (in_array($org['status'], ['approved', 'hidden'], true)) {
                // Everything but the name changes now; a new name waits for the team (also while
                // hidden, so showing it again never brings in a name nobody approved).
                db()->prepare('UPDATE organisations SET kind = ?, area = ?, website = ?, description = ?, pending_name = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')
                    ->execute([$data['kind'], $data['area'], $data['website'], $data['description'], $renamed ? $data['name'] : '', $id]);
                flash('success', $renamed
                    ? 'Saved. The new name shows once the team has approved it; until then it\'s still "' . $org['name'] . '".'
                    : 'Profile saved.');
            } else {
                // Still waiting, or not approved: it (all) goes to the team.
                db()->prepare("UPDATE organisations SET name = ?, kind = ?, area = ?, website = ?, description = ?, pending_name = '', status = 'pending', updated_at = UTC_TIMESTAMP() WHERE id = ?")
                    ->execute([$data['name'], $data['kind'], $data['area'], $data['website'], $data['description'], $id]);
                flash('success', $org['status'] === 'rejected' ? 'Saved and sent to the team again.' : 'Profile saved.');
            }
            if ($renamed && in_array($org['status'], ['approved', 'hidden'], true)) {
                log_organisation($id, $uid, 'rename_asked', '"' . $org['name'] . '" to "' . $data['name'] . '"', $asTeam);
            }
            if ($renamed && !in_array($org['status'], ['approved', 'hidden'], true)) {
                array_unshift($changed, 'name'); // still waiting for the team, so the name changes now
            }
            if ($changed) {
                log_organisation($id, $uid, 'edited', 'Changed: ' . implode(', ', $changed), $asTeam);
            }
            notify_organisation_people($id, 'Profile changed: ' . $data['name'], $user['display_name'] . ' changed the organisation\'s profile.', false, $uid);
        }
        foreach ($newImages as $imageField => $newImage) {
            if ($newImage !== null || $removeImages[$imageField]) {
                // The column name is one of the two fixed keys above, never form input.
                db()->prepare("UPDATE organisations SET {$imageField} = ? WHERE id = ?")->execute([$newImage, $id]);
                if (!$isNew && $org[$imageField] !== null) {
                    delete_photo((string) $org[$imageField]);
                }
                if (!$isNew) {
                    log_organisation($id, $uid, $imageField === 'photo' ? 'picture' : 'cover', $newImage !== null ? 'New image' : 'Removed', $asTeam ?? false);
                }
            }
            if ($newImage !== null) {
                // The smaller copies the profile, listings and messages use, made now rather than by cron.
                photo_thumbnail_path($newImage, 'small', true);
                photo_thumbnail_path($newImage, 'medium', true);
            }
        }
        sync_organisation_account($id); // its account's picture and area follow it
        redirect('organisation?id=' . $id);
    }
    $v = array_merge($v, $data);
}

$title = $isNew ? 'Ask for an organisation profile' : 'Edit ' . $org['name'];
render_header($title);
?>
<section class="form-page">
    <h1><?= e($title) ?></h1>
    <?php if ($isNew): ?>
        <p class="lede">A shared profile for a community group, charity, collective or small business that you help run. Other members can run it with you: once it's approved, invite them from its page.</p>
        <p class="hint">The site team checks every new profile before anyone else can see it.</p>
    <?php elseif ($org['status'] === 'approved'): ?>
        <p class="hint">Changes show straight away, except a new name: the team approves that first.</p>
    <?php endif; ?>
    <?php if (isset($errors['rules'])): ?><div class="flash flash-error" role="alert"><?= e($errors['rules']) ?></div><?php endif; ?>

    <form method="post" enctype="multipart/form-data" novalidate>
        <?= csrf_field() ?>
        <label for="name">Name</label>
        <input id="name" name="name" maxlength="120" value="<?= e($v['name']) ?>" required>
        <?= field_error($errors, 'name') ?>

        <label for="photo">Picture <span class="hint">optional: a logo or photo, JPEG, PNG, WebP or GIF. Shown round on its profile, listings and messages; any empty space around a logo is trimmed so it fills the circle</span></label>
        <?php if (!$isNew && $org['photo'] !== null): ?>
            <div class="profile-photo-preview">
                <img class="organisation-picture" src="<?= e((string) photo_thumb_url($org['photo'])) ?>" alt="<?= e($org['name']) ?>'s current picture">
                <label class="check"><input type="checkbox" name="remove_photo" value="1" <?= !empty($_POST['remove_photo']) ? 'checked' : '' ?>> Remove this picture</label>
            </div>
        <?php endif; ?>
        <input id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp,image/gif">
        <?= field_error($errors, 'photo') ?>

        <label for="cover">Cover image <span class="hint">optional: a wide picture across the top of its profile, such as a photo of an event. Landscape works best (about 3 times as wide as it is tall); the middle is shown on narrow screens</span></label>
        <?php if (!$isNew && $org['cover'] !== null): ?>
            <div class="organisation-cover-preview">
                <img src="<?= e((string) photo_medium_url($org['cover'])) ?>" alt="<?= e($org['name']) ?>'s current cover image">
                <label class="check"><input type="checkbox" name="remove_cover" value="1" <?= !empty($_POST['remove_cover']) ? 'checked' : '' ?>> Remove the cover image</label>
            </div>
        <?php endif; ?>
        <input id="cover" name="cover" type="file" accept="image/jpeg,image/png,image/webp,image/gif">
        <?= field_error($errors, 'cover') ?>

        <label for="kind">What kind of organisation is it?</label>
        <select id="kind" name="kind">
            <?php foreach (ORGANISATION_KINDS as $value => $label): ?>
                <option value="<?= e($value) ?>" <?= $v['kind'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <?= field_error($errors, 'kind') ?>

        <label for="description">About it <span class="hint">what it does and who it's for</span></label>
        <textarea id="description" name="description" rows="6" maxlength="3000"><?= e($v['description']) ?></textarea>
        <?= field_error($errors, 'description') ?>

        <div class="charity-row">
            <div>
                <label for="area">Area <span class="hint">optional, a town or region</span></label>
                <input id="area" name="area" maxlength="100" value="<?= e($v['area']) ?>" list="area-suggestions" autocomplete="off"><?= area_datalist() ?>
            </div>
            <div>
                <label for="website">Website <span class="hint">optional</span></label>
                <input id="website" name="website" maxlength="255" value="<?= e($v['website']) ?>" placeholder="https://">
                <?= field_error($errors, 'website') ?>
            </div>
        </div>

        <?php if ($isNew): ?>
            <label for="request_note">For the team: how are you connected to it? <span class="hint">only the site team sees this</span></label>
            <textarea id="request_note" name="request_note" rows="3" maxlength="1000" placeholder="e.g. I'm the volunteer coordinator. Our website lists me on the team page."><?= e($v['request_note']) ?></textarea>
            <?= field_error($errors, 'request_note') ?>
        <?php endif; ?>

        <button type="submit" class="button"><?= $isNew ? 'Send to the team' : 'Save changes' ?></button>
        <a class="button ghost" href="<?= $isNew ? 'organisations' : 'organisation?id=' . (int) $org['id'] ?>">Cancel</a>
        <?php if (!$isNew): ?><a class="button ghost" href="organisation?id=<?= (int) $org['id'] ?>&amp;preview=1">View public profile</a><?php endif; ?>
    </form>
</section>
<?php render_footer();
