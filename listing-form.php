<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
$cats = enabled_categories();

// Editing an existing listing?
$id = (int) ($_GET['id'] ?? 0);
$existing = null;
if ($id) {
    $stmt = db()->prepare("SELECT * FROM listings WHERE id = ? AND user_id = ? AND status <> 'removed'");
    $stmt->execute([$id, $user['id']]);
    $existing = $stmt->fetch();
    if (!$existing) {
        flash('error', 'You can only edit your own listings.');
        redirect('my-listings');
    }
}

$errors = [];
if ($existing) {
    $v = $existing;
    $v['category'] = $existing['category'] . '/' . $existing['subcategory'];
    $v['price'] = $existing['price_pence'] !== null ? number_format($existing['price_pence'] / 100, 2, '.', '') : '';
    $v['details'] = listing_detail_values($existing);
} else {
    $v = [
        'category' => input($_GET, 'cat', 100),
        'title' => '', 'description' => '', 'kind' => 'sell', 'price' => '', 'swap_for' => '',
        'item_condition' => '', 'washed' => 0, 'size' => '', 'area' => $user['area'], 'show_area' => 0,
        'details' => [], 'charity_id' => null, 'charity_percent' => null,
    ];
}

// Events and places this item can be brought to.
$currentMeetups = current_meetups();
if ($existing) {
    $chosenMeetups = array_map('intval', array_column(listing_meetups((int) $existing['id']), 'id'));
} else {
    $chosenMeetups = isset($_GET['meetup']) ? [(int) $_GET['meetup']] : [];
}

if (is_post()) {
    verify_csrf();
    [$data, $errors] = validate_listing($_POST);
    $detailValues = $data['details'];
    $data['details'] = json_encode($detailValues, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    $preservePledge = $existing && $data['kind'] === 'sell'
        && (!charity_enabled() || !active_charities())
        && (int) $existing['charity_percent'] > 0;
    if ($preservePledge) {
        $data['charity_id'] = $existing['charity_id'];
        $data['charity_percent'] = $existing['charity_percent'];
        $data['charity_name'] = $existing['charity_name'];
    } else {
        $charity = $data['charity_id'] ? find_charity((int) $data['charity_id']) : null;
        $data['charity_name'] = $charity ? (string) $charity['name'] : '';
    }
    $chosenMeetups = array_map('intval', is_array($_POST['meetups'] ?? null) ? $_POST['meetups'] : []);

    // Photos: keep the existing ones not ticked for removal, then add new uploads.
    $existingPhotos = $existing ? listing_photos((int) $existing['id']) : [];
    $removeIds = array_map('intval', is_array($_POST['remove_photos'] ?? null) ? $_POST['remove_photos'] : []);
    $coverId = (int) ($_POST['cover_photo'] ?? 0);
    $kept = array_values(array_filter($existingPhotos, fn ($p) => !in_array((int) $p['id'], $removeIds, true)));
    $removed = array_values(array_filter($existingPhotos, fn ($p) => in_array((int) $p['id'], $removeIds, true)));
    $uploads = uploaded_files('photos');
    $maxPhotos = (int) (config('max_photos') ?: 6);
    if (count($kept) + count($uploads) > $maxPhotos) {
        $errors['photo'] = "You can have up to {$maxPhotos} photos on a listing"
            . ($kept ? ' (you\'re keeping ' . count($kept) . ').' : '.');
    }

    $newPhotos = [];
    if (!$errors) {
        try {
            $newPhotos = store_photos($uploads);
        } catch (RuntimeException $ex) {
            $errors['photo'] = $ex->getMessage();
        }
    }

    if (!$errors) {
        $review = needs_review($user);
        $notificationStatus = null;
        if ($existing) {
            // Edits to a live (or waiting / rejected) listing go back for review; "gone" listings stay gone.
            $status = $existing['status'];
            if ($review && $status !== 'done') {
                $status = 'pending';
            } elseif (!$review && in_array($status, ['pending', 'rejected', 'stale'], true)) {
                $status = 'active';
            }
            $photo = $existing['photo']; // updated by save_listing_photos() below
            $stmt = db()->prepare(
                'UPDATE listings SET category = ?, subcategory = ?, title = ?, description = ?, kind = ?,
                    price_pence = ?, swap_for = ?, item_condition = ?, washed = ?, size = ?, details = ?, area = ?, show_area = ?,
                    charity_id = ?, charity_percent = ?, charity_name = ?, photo = ?, status = ?,
                    review_note = ?, updated_at = CURRENT_TIMESTAMP,
                    availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL
                 WHERE id = ? AND user_id = ?'
            );
            // A listing sent back for review starts with a clean slate.
            $reviewNote = $status === 'pending' ? '' : $existing['review_note'];
            $stmt->execute([...array_values($data), $photo, $status, $reviewNote, $existing['id'], $user['id']]);
            $listingId = (int) $existing['id'];
            $notificationStatus = $status === 'pending' ? 'pending' : null;
            flash('success', $status === 'pending'
                ? 'Changes saved. An admin will review your listing before it goes live again.'
                : 'Listing updated.');
        } else {
            $stmt = db()->prepare(
                'INSERT INTO listings (category, subcategory, title, description, kind, price_pence, swap_for,
                    item_condition, washed, size, details, area, show_area, charity_id, charity_percent, charity_name, photo, user_id, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([...array_values($data), null, $user['id'], $review ? 'pending' : 'active']);
            $listingId = (int) db()->lastInsertId();
            $notificationStatus = $review ? 'pending' : 'active';
            flash('success', $review
                ? 'Thanks! An admin will review your listing, and it will go live once approved. You\'ll get a message.'
                : 'Your listing is live.');
        }
        // Chosen cover first, then the other kept photos, then new uploads.
        usort($kept, fn ($a, $b) => ((int) $b['id'] === $coverId) <=> ((int) $a['id'] === $coverId));
        save_listing_photos($listingId, [...array_column($kept, 'file'), ...$newPhotos]);
        foreach ($removed as $p) {
            delete_photo($p['file']);
        }
        set_listing_meetups($listingId, $chosenMeetups);
        // Listed in reply to a wanted post: offer it to that post straight away.
        $wantedId = (int) ($_POST['wanted_id'] ?? 0);
        if (!$existing && $wantedId && wanted_enabled()) {
            $problem = offer_for_wanted($wantedId, $listingId, $user);
            flash($problem === '' ? 'success' : 'info', $problem === ''
                ? ($review ? 'It will be offered to the wanted post once it\'s approved.' : 'It\'s been offered to the wanted post, and they\'ve been told.')
                : $problem);
        }
        if ($notificationStatus !== null) {
            send_listing_submission_email($user, $data['title'], $listingId, $notificationStatus === 'pending');
        }
        redirect('listing?id=' . $listingId);
    }

    // Re-show the form with what they typed.
    $v = array_merge($v, $data);
    $v['details'] = $detailValues;
    $v['category'] = input($_POST, 'category', 100);
    $v['price'] = input($_POST, 'price', 20);
    $v['kind'] = input($_POST, 'kind', 10);
    $v['charity_id'] = (int) input($_POST, 'charity_id', 10) ?: null;
    $v['charity_choice'] = input($_POST, 'charity_choice', 10);
    $v['charity_other'] = input($_POST, 'charity_other', 5);
}
if (!isset($v['charity_choice'])) {
    // Pre-fill the donation question from the saved listing.
    $pct = $existing && $existing['charity_id'] ? (int) $existing['charity_percent'] : 0;
    $isPreset = in_array($pct, DONATION_PRESETS, true);
    $v['charity_choice'] = $existing ? ($pct === 0 ? '0' : ($isPreset ? (string) $pct : 'other')) : '';
    $v['charity_other'] = $pct && !$isPreset ? (string) $pct : '';
}
$charities = charity_enabled() ? active_charities() : [];

// Rule flags for the browser script (hints only; the server enforces them).
$rulesMap = [];
foreach ($cats as $cslug => $c) {
    foreach ($c['subs'] as $sslug => $s) {
        $rulesMap["$cslug/$sslug"] = subcategory_rules($cslug, $sslug);
    }
}
$detailFieldCatalog = listing_detail_field_catalog();
[$selectedDetailCategory, $selectedDetailSubcategory] = array_pad(explode('/', (string) $v['category'], 2), 2, '');
$selectedDetailFields = listing_detail_fields($selectedDetailCategory, $selectedDetailSubcategory);

render_header($existing ? 'Edit listing' : 'New listing');
?>
<section class="form-page">
    <h1><?= $existing ? 'Edit listing' : 'List something' ?></h1>

    <?php if (needs_review($user)): ?>
        <div class="flash flash-info">New listings and changes are checked by an admin before they go live. This usually doesn't take long.</div>
    <?php endif; ?>

    <div class="rules-box compact">
        <strong>Before you list:</strong>
        <ul>
            <?php foreach (house_rules() as $rule): ?><li><?= e($rule) ?></li><?php endforeach; ?>
        </ul>
    </div>

    <?php if (isset($errors['rules'])): ?>
        <div class="flash flash-error" role="alert"><?= e($errors['rules']) ?></div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" data-size-types="<?= e(json_encode(CATEGORY_SIZE_TYPES)) ?>" id="listing-form"
          data-rules="<?= e(json_encode($rulesMap, JSON_THROW_ON_ERROR)) ?>" novalidate>
        <?= csrf_field() ?>
        <?php $forWanted = !$existing && wanted_enabled() ? find_wanted((int) ($_GET['wanted'] ?? $_POST['wanted_id'] ?? 0)) : null; ?>
        <?php if ($forWanted && $forWanted['status'] === 'open' && (int) $forWanted['user_id'] !== (int) $user['id']): ?>
            <input type="hidden" name="wanted_id" value="<?= (int) $forWanted['id'] ?>">
            <p class="flash flash-info">You're listing this for <?= e($forWanted['display_name']) ?>'s wanted post:
                <a href="wanted?id=<?= (int) $forWanted['id'] ?>"><?= e($forWanted['title']) ?></a>. It'll be offered to them when you publish.</p>
        <?php endif; ?>

        <label for="category">Category</label>
        <select id="category" name="category" required>
            <option value="">Choose…</option>
            <?php foreach ($cats as $cslug => $c): ?>
                <optgroup label="<?= e($c['name']) ?>">
                    <?php foreach ($c['subs'] as $sslug => $s): $val = "$cslug/$sslug"; ?>
                        <option value="<?= e($val) ?>" <?= $v['category'] === $val ? 'selected' : '' ?>><?= e($s['name']) ?></option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endforeach; ?>
        </select>
        <?= field_error($errors, 'category') ?>
        <p class="rule-hint" id="hint-new-only" hidden>House rule: this category is for new, unworn or sealed items only.</p>
        <p class="rule-hint" id="hint-washed" hidden>House rule: binders and gaffs must be washed, and please describe their condition honestly (stretching, pilling, marks). Some people only accept them new.</p>
        <p class="rule-hint" id="hint-service" hidden>Skills and services are time-swaps: say what you can offer and, if you like, what you'd appreciate in return.</p>

        <label for="title">Title</label>
        <input id="title" name="title" maxlength="120" value="<?= e($v['title']) ?>" required placeholder="e.g. Black ankle boots, UK 9">
        <?= field_error($errors, 'title') ?>

        <fieldset id="kind-field">
            <legend>Type of listing</legend>
            <div class="radio-row">
                <?php foreach (LISTING_KINDS as $k => $label): if ($k === 'time') continue; ?>
                    <label class="radio"><input type="radio" name="kind" value="<?= e($k) ?>" <?= $v['kind'] === $k ? 'checked' : '' ?>> <?= e($label) ?></label>
                <?php endforeach; ?>
            </div>
            <?= field_error($errors, 'kind') ?>
        </fieldset>

        <div id="price-field">
            <label for="price">Price (<?= e(config('currency')) ?>)</label>
            <input id="price" name="price" inputmode="decimal" value="<?= e($v['price']) ?>" placeholder="e.g. 8">
            <?= field_error($errors, 'price') ?>

            <?php if (!$charities && is_admin($user)): ?>
                <div class="flash flash-info admin-only">
                    <strong>Admins only:</strong> the charity donation question isn't showing here because
                    <?= !charity_enabled()
                        ? 'charity donations are switched off'
                        : 'there are no active charities yet' ?>.
                    <a href="admin?tab=charity">Set it up in Admin → Charity</a>
                    <?= !charity_enabled() ? '(tick "Let sellers donate…", save, then add a charity)' : '(add a charity below the settings)' ?>.
                </div>
            <?php endif; ?>

            <?php if ($charities): $single = count($charities) === 1 ? $charities[0] : null; ?>
                <fieldset class="charity-box" id="charity-box" data-currency="<?= e(config('currency')) ?>">
                    <legend>Would you like to donate part of the sale to <?= $single ? e($single['name']) : 'charity' ?>?</legend>
                    <?php if ($single && $single['description'] !== ''): ?>
                        <p class="hint"><?= e($single['description']) ?></p>
                    <?php endif; ?>
                    <div class="radio-row">
                        <label class="radio"><input type="radio" name="charity_choice" value="0" <?= $v['charity_choice'] === '0' ? 'checked' : '' ?>> No thanks</label>
                        <?php foreach (DONATION_PRESETS as $pct): ?>
                            <label class="radio"><input type="radio" name="charity_choice" value="<?= $pct ?>" <?= $v['charity_choice'] === (string) $pct ? 'checked' : '' ?>> <?= $pct ?>%</label>
                        <?php endforeach; ?>
                        <label class="radio"><input type="radio" name="charity_choice" value="other" <?= $v['charity_choice'] === 'other' ? 'checked' : '' ?>> Other</label>
                    </div>
                    <?= field_error($errors, 'charity_choice') ?>

                    <div class="charity-row" id="charity-details">
                        <?php if ($single): ?>
                            <input type="hidden" name="charity_id" value="<?= (int) $single['id'] ?>">
                        <?php else: ?>
                            <div>
                                <label for="charity_id">Which charity?</label>
                                <select id="charity_id" name="charity_id">
                                    <option value="">Choose…</option>
                                    <?php foreach ($charities as $c): ?>
                                        <option value="<?= (int) $c['id'] ?>" <?= (int) $v['charity_id'] === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?= field_error($errors, 'charity_id') ?>
                            </div>
                        <?php endif; ?>
                        <div id="charity-other-field">
                            <label for="charity_other">Percentage</label>
                            <div class="suffix-input">
                                <input id="charity_other" name="charity_other" type="number" min="1" max="100" step="1" inputmode="numeric" value="<?= e($v['charity_other']) ?>" placeholder="1–100">
                                <span aria-hidden="true">%</span>
                            </div>
                            <?= field_error($errors, 'charity_percent') ?>
                        </div>
                    </div>
                    <p class="hint" id="charity-amount" aria-live="polite"></p>
                    <?php if (charity_info() !== ''): ?>
                        <p class="hint"><?= nl2br(e(charity_info())) ?></p>
                    <?php endif; ?>
                </fieldset>
            <?php endif; ?>
        </div>

        <div id="swap-field">
            <label for="swap_for"><span id="swap-label">What would you like in return?</span> <span class="hint">optional</span></label>
            <input id="swap_for" name="swap_for" maxlength="300" value="<?= e($v['swap_for']) ?>" placeholder="e.g. size 12 jeans, or anything in Home and living">
        </div>

        <div id="condition-field">
            <label for="item_condition">Condition</label>
            <select id="item_condition" name="item_condition">
                <option value="">Choose…</option>
                <?php foreach (CONDITIONS as $c => $label): ?>
                    <option value="<?= e($c) ?>" <?= $v['item_condition'] === $c ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <?= field_error($errors, 'item_condition') ?>
        </div>

        <div id="washed-field">
            <label class="check"><input type="checkbox" name="washed" value="1" <?= !empty($v['washed']) ? 'checked' : '' ?>> I confirm this has been washed and I've described its condition honestly</label>
            <?= field_error($errors, 'washed') ?>
        </div>

        <div id="size-field">
            <label for="size">Size <span class="hint">optional. Pick the sizing system printed on the label</span></label>
            <?= size_picker('size', (string) $v['size']) ?>
        </div>

        <fieldset id="category-details" <?= $selectedDetailFields ? '' : 'hidden' ?>>
            <legend>Extra details <span class="hint">optional</span></legend>
            <?php foreach ($detailFieldCatalog as $detailCategory => $fields): ?>
                <?php foreach ($fields as $key => $field):
                    $subcategories = $field['subcategories'] ?? [];
                    $visible = $detailCategory === $selectedDetailCategory
                        && (!$subcategories || in_array($selectedDetailSubcategory, $subcategories, true));
                    $fieldId = 'detail-' . $detailCategory . '-' . $key;
                    $maxLength = (int) ($field['max'] ?? 160);
                    $value = $v['details'][$key] ?? '';
                    ?>
                    <div class="detail-field" data-category="<?= e($detailCategory) ?>"
                         data-subcategories="<?= e(implode(',', $subcategories)) ?>" <?= $visible ? '' : 'hidden' ?>>
                        <label for="<?= e($fieldId) ?>"><?= e($field['label']) ?> <span class="hint">optional</span></label>
                        <?php if (($field['type'] ?? 'text') === 'textarea'): ?>
                            <textarea id="<?= e($fieldId) ?>" name="details[<?= e($key) ?>]" rows="3" maxlength="<?= $maxLength ?>"
                                      placeholder="<?= e($field['placeholder'] ?? '') ?>"><?= e($value) ?></textarea>
                        <?php else: ?>
                            <input id="<?= e($fieldId) ?>" name="details[<?= e($key) ?>]" maxlength="<?= $maxLength ?>"
                                   value="<?= e($value) ?>" placeholder="<?= e($field['placeholder'] ?? '') ?>">
                        <?php endif; ?>
                        <?= field_error($errors, 'details_' . $key) ?>
                    </div>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </fieldset>

        <label for="description">Description</label>
        <textarea id="description" name="description" rows="6" maxlength="5000" required><?= e($v['description']) ?></textarea>
        <?= field_error($errors, 'description') ?>

        <?php if ($currentMeetups): ?>
            <fieldset class="meetup-picker">
                <legend>Can you bring it to any of these? <span class="hint">optional</span></legend>
                <?php foreach ($currentMeetups as $m): ?>
                    <label class="check">
                        <input type="checkbox" name="meetups[]" value="<?= (int) $m['id'] ?>" <?= in_array((int) $m['id'], $chosenMeetups, true) ? 'checked' : '' ?>>
                        <span><?= e(meetup_label($m)) ?> <span class="hint"><?= e($m['kind'] === 'event' ? meetup_when($m) . ', ' . $m['location'] : $m['location']) ?></span></span>
                    </label>
                <?php endforeach; ?>
                <p class="hint">See <a href="meetups" target="_blank">events &amp; places</a> for details.</p>
            </fieldset>
        <?php endif; ?>

        <label class="check">
            <input type="checkbox" name="show_area" value="1" id="show_area" <?= !empty($v['show_area']) ? 'checked' : '' ?>>
            <span><strong>I'm also happy to meet somewhere other than an organised event or place</strong><br>
            <span class="hint">Off by default. If you leave it off, buyers can only suggest meeting at one of the site's organised events or places. If you tick it, they can also suggest their own public place and time, and your general area is shown on the listing.</span></span>
        </label>
        <div id="area-field">
            <label for="area">Roughly where can you meet? <span class="hint">a town or neighbourhood, never your address</span></label>
            <input id="area" name="area" maxlength="100" value="<?= e($v['area']) ?>">
            <?= field_error($errors, 'area') ?>
        </div>

        <?php $maxPhotos = (int) (config('max_photos') ?: 6); $currentPhotos = $existing ? listing_photos((int) $existing['id']) : []; ?>
        <label for="photos">Photos <span class="hint">optional, up to <?= $maxPhotos ?> JPEG/PNG/WebP/GIF, <?= round(config('max_upload_bytes') / 1048576) ?> MB each. JPEG/PNG/WebP stills are resized to 1600px and compressed; GIFs and animations are preserved<?= $existing ? '' : '. The first is the cover photo' ?></span></label>
        <?php if ($currentPhotos): ?>
            <div class="photo-manager">
                <?php foreach ($currentPhotos as $i => $p): ?>
                    <div class="photo-tile">
                        <img src="<?= e(photo_url($p['file'])) ?>" alt="Photo <?= $i + 1 ?>">
                        <label class="check"><input type="radio" name="cover_photo" value="<?= (int) $p['id'] ?>" <?= $i === 0 ? 'checked' : '' ?>> Cover</label>
                        <label class="check"><input type="checkbox" name="remove_photos[]" value="<?= (int) $p['id'] ?>"> Remove</label>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="hint">Add more below. New photos go after the ones you keep.</p>
        <?php endif; ?>
        <input id="photos" name="photos[]" type="file" multiple accept="image/jpeg,image/png,image/webp,image/gif" data-max="<?= $maxPhotos - count($currentPhotos) ?>">
        <p class="hint" id="photos-note" aria-live="polite"></p>
        <?= field_error($errors, 'photo') ?>

        <button type="submit" class="button"><?= $existing ? 'Save changes' : 'Publish listing' ?></button>
        <?php if ($existing): ?><a class="button ghost" href="listing?id=<?= (int) $existing['id'] ?>">Cancel</a><?php endif; ?>
    </form>
</section>
<?php render_footer();
