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

// "List another like this": start a new listing from one of your own (without its title or photos).
$copyFrom = null;
if (!$existing && ($copyId = (int) ($_GET['copy'] ?? 0)) > 0) {
    $stmt = db()->prepare("SELECT * FROM listings WHERE id = ? AND user_id = ? AND status <> 'removed'");
    $stmt->execute([$copyId, $user['id']]);
    $copyFrom = $stmt->fetch() ?: null;
}

$errors = [];
// Unsaved changes are kept in this browser while typing (see "drafts" in js/app.js), per member and listing.
$draftKey = (demo_active() ? 'demolisting' : 'listing') . ':' . (int) $user['id'] . ':' . ($existing ? (int) $existing['id'] : 'new');
if ($existing) {
    $v = $existing;
    $v['category'] = $existing['category'] . '/' . $existing['subcategory'];
    $v['price'] = $existing['price_pence'] !== null ? number_format($existing['price_pence'] / 100, 2, '.', '') : '';
    $v['details'] = listing_detail_values($existing);
} elseif ($copyFrom) {
    $v = [
        'category' => $copyFrom['category'] . '/' . $copyFrom['subcategory'],
        'title' => '', 'description' => $copyFrom['description'], 'kind' => $copyFrom['kind'],
        'price' => $copyFrom['price_pence'] !== null ? number_format($copyFrom['price_pence'] / 100, 2, '.', '') : '',
        'swap_for' => $copyFrom['swap_for'], 'item_condition' => (string) $copyFrom['item_condition'],
        'washed' => 0, // binders and gaffs: confirm again for each item
        'size' => $copyFrom['size'], 'area' => $copyFrom['area'] !== '' ? $copyFrom['area'] : $user['area'],
        'show_area' => (int) $copyFrom['show_area'], 'area_precision' => $copyFrom['area_precision'] ?? 'town',
        'details' => listing_detail_values($copyFrom),
        'charity_id' => $copyFrom['charity_id'], 'charity_percent' => $copyFrom['charity_percent'],
    ];
    $copyPct = $copyFrom['charity_id'] ? (int) $copyFrom['charity_percent'] : 0;
    $v['charity_choice'] = $copyFrom['kind'] !== 'sell' ? '' : ($copyPct === 0 ? '0' : (in_array($copyPct, DONATION_PRESETS, true) ? (string) $copyPct : 'other'));
    $v['charity_other'] = $copyPct && !in_array($copyPct, DONATION_PRESETS, true) ? (string) $copyPct : '';
} else {
    // A new listing starts with the area choices from the member's last one, so a clear-out of
    // ten things doesn't mean typing the same area ten times.
    $lastListing = last_listing_choices((int) $user['id']);
    $v = [
        'category' => input($_GET, 'cat', 100),
        'title' => '', 'description' => '', 'kind' => 'sell', 'price' => '', 'swap_for' => '',
        'item_condition' => '', 'washed' => 0, 'size' => '',
        'area' => $lastListing && $lastListing['show_area'] ? $lastListing['area'] : $user['area'],
        'show_area' => $lastListing ? (int) $lastListing['show_area'] : 0,
        'area_precision' => $lastListing['area_precision'] ?? 'town',
        'details' => [], 'charity_id' => null, 'charity_percent' => null,
    ];
}

// Events and places this item can be brought to.
$currentMeetups = current_meetups();
if ($existing || $copyFrom) {
    $chosenMeetups = array_map('intval', array_column(listing_meetups((int) ($existing ?? $copyFrom)['id']), 'id'));
} elseif (isset($_GET['meetup'])) {
    $chosenMeetups = [(int) $_GET['meetup']];
} else {
    // ...and the same events and places, where they're still coming up.
    $currentIds = array_map('intval', array_column($currentMeetups, 'id'));
    $chosenMeetups = $lastListing
        ? array_values(array_intersect(array_map('intval', array_column(listing_meetups((int) $lastListing['id']), 'id')), $currentIds))
        : [];
}

if (is_post()) {
    verify_csrf();
    [$data, $errors] = validate_listing($_POST);
    // "Save as draft": kept on the server for only its writer to see, so it can be finished later
    // (on another device too). Only a title is needed; everything is checked when it's published.
    $asDraft = ($_POST['save_as'] ?? '') === 'draft' && (!$existing || $existing['status'] === 'draft');
    // Site paused by an admin: drafts can still be saved and live listings edited, but nothing new goes up.
    if (paused_for($user) && !$asDraft && (!$existing || $existing['status'] === 'draft')) {
        $errors['rules'] = site_pause_message() . ' You can save this as a draft for now.';
    }
    if ($asDraft) {
        $errors = array_intersect_key($errors, ['title' => true]);
        $data = draft_listing_data($data);
    }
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
    // Photo order: the first photo is the cover. app.js moves photos straight away; without
    // JavaScript, an up/down button saves the listing with that one photo moved.
    $photoOrder = array_map('intval', is_array($_POST['photo_order'] ?? null) ? $_POST['photo_order'] : []);
    $movePhoto = input($_POST, 'move_photo', 30);
    $kept = array_values(array_filter($existingPhotos, fn ($p) => !in_array((int) $p['id'], $removeIds, true)));
    $removed = array_values(array_filter($existingPhotos, fn ($p) => in_array((int) $p['id'], $removeIds, true)));
    $uploads = uploaded_files('photos');
    // Descriptions for screen readers: one box per kept photo, and one per new upload (added by app.js).
    $altInput = static fn (mixed $v): string => is_string($v) ? mb_substr(trim($v), 0, PHOTO_ALT_MAX) : '';
    $keptAlts = is_array($_POST['photo_alt'] ?? null) ? array_map($altInput, $_POST['photo_alt']) : [];
    $newAlts = is_array($_POST['new_photo_alt'] ?? null) ? array_values(array_map($altInput, $_POST['new_photo_alt'])) : [];
    foreach ($kept as &$keptPhoto) {
        $keptPhoto['alt_text'] = $keptAlts[(int) $keptPhoto['id']] ?? (string) $keptPhoto['alt_text'];
    }
    unset($keptPhoto);
    $maxPhotos = site_limit('max_photos');
    if (count($kept) + count($uploads) > $maxPhotos) {
        $errors['photo'] = "You can have up to {$maxPhotos} photos on a listing"
            . ($kept ? ' (you\'re keeping ' . count($kept) . ').' : '.');
    }
    if (!$asDraft && !isset($errors['rules']) && ($banned = find_banned_terms(implode(' ', [...array_column($kept, 'alt_text'), ...$newAlts])))) {
        $errors['rules'] = 'Photo descriptions can\'t mention hormones, prescription medication, needles or sharps (flagged: '
            . implode(', ', $banned) . '). If this was a false alarm, try rewording it.';
    }

    $newPhotos = [];
    if (!$errors) {
        try {
            $newPhotos = store_photos($uploads);
        } catch (RuntimeException $ex) {
            $errors['photo'] = $ex->getMessage();
        }
    }
    // Turning photos the right way up: each turned photo is saved as a new file, and the
    // old one is deleted once the listing is saved.
    $rotations = is_array($_POST['photo_rotate'] ?? null) ? $_POST['photo_rotate'] : [];
    $rotatedOriginals = [];
    if (!$errors) {
        try {
            foreach ($kept as &$keptPhoto) {
                $degrees = (int) ($rotations[(int) $keptPhoto['id']] ?? 0);
                if ($degrees !== 0) {
                    $turned = rotate_stored_photo($keptPhoto['file'], $degrees);
                    $rotatedOriginals[$turned] = $keptPhoto['file'];
                    $keptPhoto['file'] = $turned;
                }
            }
            unset($keptPhoto);
        } catch (RuntimeException $ex) {
            unset($keptPhoto);
            foreach ([...$newPhotos, ...array_keys($rotatedOriginals)] as $file) {
                delete_photo($file);
            }
            $newPhotos = [];
            $errors['photo'] = $ex->getMessage();
        }
    }

    if (!$errors) {
        // Review words set by admins send it for a check first, even when review is off.
        $review = needs_review($user) || (!is_admin($user) && find_review_terms(implode(' ', [
            $data['title'], $data['description'], $data['swap_for'], ...array_values($detailValues),
            ...array_column($kept, 'alt_text'), ...$newAlts,
        ])));
        $notificationStatus = null;
        if ($existing) {
            // Edits to a live (or waiting / rejected) listing go back for review; "gone" listings stay gone.
            $status = $existing['status'];
            $publishingDraft = $status === 'draft' && !$asDraft;
            if ($status === 'draft') {
                $status = $asDraft ? 'draft' : ($review ? 'pending' : 'active');
            } elseif ($review && $status !== 'done') {
                $status = 'pending';
            } elseif (!$review && in_array($status, ['pending', 'rejected', 'stale'], true)) {
                $status = 'active';
            }
            $row = $data + [
                'photo' => $existing['photo'], // updated by save_listing_photos() below
                'status' => $status,
                // A listing sent back for review starts with a clean slate.
                'review_note' => $status === 'pending' ? '' : $existing['review_note'],
            ];
            if ($publishingDraft) {
                $row['created_at'] = gmdate('Y-m-d H:i:s'); // listed now, not when the draft was started
            }
            // Column names are the fixed keys built in code (validate_listing() and above), never form input.
            $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($row)));
            db()->prepare(
                "UPDATE listings SET {$set}, updated_at = CURRENT_TIMESTAMP,
                    availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL
                 WHERE id = ? AND user_id = ?"
            )->execute([...array_values($row), $existing['id'], $user['id']]);
            $listingId = (int) $existing['id'];
            $notificationStatus = $publishingDraft ? $status : ($status === 'pending' ? 'pending' : null);
            // Cheaper and still live: tell the members who favourited it straight away.
            if ($status === 'active' && !(int) $existing['reserved'] && !listings_paused($user) && is_price_drop($existing, $data)) {
                notify_price_drop($listingId, (int) $user['id'], $data['title'], (int) $existing['price_pence'], (int) $data['price_pence']);
            }
            if ($status === 'draft') {
                flash('success', 'Draft saved. Only you can see it. Finish it any time from My Listings, on any device.');
            } elseif ($publishingDraft) {
                flash('success', $status === 'pending'
                    ? 'Thanks! An admin will review your listing, and it will go live once approved. You\'ll get a message.'
                    : 'Your listing is live.');
            } else {
                flash('success', $status === 'pending'
                    ? 'Changes saved. An admin will review your listing before it goes live again.'
                    : 'Listing updated.');
            }
        } else {
            $row = $data + ['photo' => null, 'user_id' => $user['id'], 'status' => $asDraft ? 'draft' : ($review ? 'pending' : 'active')];
            db()->prepare(
                'INSERT INTO listings (' . implode(', ', array_keys($row)) . ')
                 VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
            )->execute(array_values($row));
            $listingId = (int) db()->lastInsertId();
            $notificationStatus = $asDraft ? null : ($review ? 'pending' : 'active');
            flash('success', $asDraft
                ? 'Draft saved. Only you can see it. Finish it any time from My Listings, on any device.'
                : ($review
                    ? 'Thanks! An admin will review your listing, and it will go live once approved. You\'ll get a message.'
                    : 'Your listing is live.'));
        }
        // Chosen cover first, then the other kept photos, then new uploads.
        $kept = order_kept_photos($kept, $photoOrder, $movePhoto);
        save_listing_photos($listingId, [
            ...array_map(static fn (array $p): array => ['file' => $p['file'], 'alt' => $p['alt_text']], $kept),
            ...array_map(static fn (string $file, int $i): array => ['file' => $file, 'alt' => $newAlts[$i] ?? ''], $newPhotos, array_keys($newPhotos)),
        ]);
        foreach ($removed as $p) {
            delete_photo($p['file']);
        }
        foreach ($rotatedOriginals as $original) {
            delete_photo($original);
        }
        set_listing_meetups($listingId, $chosenMeetups);
        chat_announce_listing($listingId); // to the community chat, if set up, once it's live
        // Listed in reply to a wanted post: offer it to that post straight away.
        $wantedId = (int) ($_POST['wanted_id'] ?? 0);
        if (!$existing && !$asDraft && $wantedId && wanted_enabled()) {
            $problem = offer_for_wanted($wantedId, $listingId, $user);
            flash($problem === '' ? 'success' : 'info', $problem === ''
                ? ($review ? 'It will be offered to the wanted post once it\'s approved.' : 'It\'s been offered to the wanted post, and they\'ve been told.')
                : $problem);
        }
        if ($notificationStatus !== null) {
            send_listing_submission_email($user, $data['title'], $listingId, $notificationStatus === 'pending');
        }
        if (listings_paused($user)) {
            flash('info', 'Your listings are paused, so other members won\'t see this one until you bring them back from My Listings.');
        }
        $_SESSION['clear_drafts'][] = $draftKey; // saved, so the browser can forget its unsaved copy
        if ($movePhoto !== '' && $existing) {
            redirect('listing-form?id=' . $listingId . '#photos-heading'); // keep arranging
        }
        if ($asDraft) {
            redirect('listing-form?id=' . $listingId); // carry on writing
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

$isDraft = $existing && $existing['status'] === 'draft';
render_header($isDraft ? 'Draft listing' : ($existing ? 'Edit listing' : 'New listing'));
?>
<section class="form-page">
    <h1><?= $isDraft ? 'Finish your draft' : ($existing ? 'Edit listing' : 'List something') ?></h1>
    <?php if ($isDraft): ?>
        <p class="flash flash-info">This is a draft, so only you can see it. Publish it when it's ready.</p>
    <?php endif; ?>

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

    <?php if ($copyFrom && !is_post()): ?>
        <div class="flash flash-info">We've copied the details from “<?= e($copyFrom['title']) ?>”. Give this one its own title and photos, and change anything that's different.<?= subcategory_rules($copyFrom['category'], $copyFrom['subcategory'])['washed'] ? ' Please confirm it\'s been washed again.' : '' ?></div>
    <?php endif; ?>

    <?php if (listings_paused($user)): ?>
        <div class="flash flash-info">Your listings are paused, so anything you list or change stays hidden until you <a href="my-listings#pause">bring them back</a>.</div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" data-size-types="<?= e(json_encode(CATEGORY_SIZE_TYPES)) ?>" id="listing-form"
          data-rules="<?= e(json_encode($rulesMap, JSON_THROW_ON_ERROR)) ?>" novalidate
          data-draft="<?= e($draftKey) ?>" <?= is_post() || $copyFrom ? '' : 'data-draft-restore' ?>>
        <?= csrf_field() ?>
        <?php // Pressing Enter in a field uses the first button in the form, so make that "save" rather than a photo arrow. ?>
        <button type="submit" class="sr-only" tabindex="-1" aria-hidden="true"><?= $existing && !$isDraft ? 'Save changes' : 'Publish listing' ?></button>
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
            <legend>Type of listing <?= help_tip('Type of listing', 'For sale has a price. To swap says what you\'d like in return. Free is free to a good home. Time-swaps are for skills and help.', 'listing-an-item') ?></legend>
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
                    <legend>Would you like to donate part of the sale to <?= $single ? e($single['name']) : 'charity' ?>? <?= help_tip('Donating part of the sale', 'Optional. You pass the money on yourself after the sale, then confirm the amount, and it\'s added to the totals on the home page.', 'listing-an-item') ?></legend>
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
                <legend>Can you bring it to any of these? <span class="hint">optional</span> <?= help_tip('Events and places', 'Organised events and places are the safest way to meet. People can filter listings by the event they\'re going to.', 'where-to-meet') ?></legend>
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
            <div class="label-row"><label for="area">Roughly where can you meet? <span class="hint">a town or neighbourhood, never your address</span></label><?= places_info_tip() ?></div>
            <input id="area" name="area" maxlength="100" value="<?= e($v['area']) ?>" list="area-suggestions" autocomplete="off"><?= area_datalist() ?>
            <?= field_error($errors, 'area') ?>
            <fieldset class="area-precision">
                <legend>How much of it to show on your listing <?= help_tip('Area privacy', 'We can show just the town (“Gloucester”) instead of your neighbourhood, so your listing doesn\'t point too closely to where you live. What you type stays private.', 'where-to-meet') ?></legend>
                <?php $precision = ($v['area_precision'] ?? 'town') === 'exact' ? 'exact' : 'town'; ?>
                <label class="radio"><input type="radio" name="area_precision" value="town" <?= $precision === 'town' ? 'checked' : '' ?>>
                    <span><strong>Just the town or city</strong> <span class="hint">recommended: “Kingsholm, Gloucester” shows as “Gloucester”, and a village as “near Stroud”</span></span></label>
                <label class="radio"><input type="radio" name="area_precision" value="exact" <?= $precision === 'exact' ? 'checked' : '' ?>>
                    <span><strong>Exactly as I've written it</strong></span></label>
                <?php if ($existing && !empty($existing['show_area']) && ($existing['area_shown'] ?? '') !== ''): ?>
                    <p class="hint">Shown on your listing now as: <strong><?= e($existing['area_shown']) ?></strong></p>
                <?php endif; ?>
                <p class="hint">What you type here is kept private either way; only the part above is shown.</p>
            </fieldset>
        </div>

        <?php $maxPhotos = site_limit('max_photos'); $currentPhotos = $existing ? listing_photos((int) $existing['id']) : []; ?>
        <label for="photos">Photos <span class="hint">optional, up to <?= $maxPhotos ?> JPEG/PNG/WebP/GIF, <?= round(config('max_upload_bytes') / 1048576) ?> MB each. JPEG/PNG/WebP stills are resized to 1600px and compressed; GIFs and animations are preserved<?= $existing ? '' : '. The first is the cover photo' ?></span></label>
        <?php if ($currentPhotos): ?>
            <p class="hint" id="photos-heading">The first photo is the cover. Use the arrows to change the order.</p>
            <p class="sr-only" id="photo-order-status" aria-live="polite"></p>
            <div class="photo-manager" id="photo-manager">
                <?php foreach ($currentPhotos as $i => $p):
                    $altValue = is_post() && is_string($_POST['photo_alt'][$p['id']] ?? null) ? (string) $_POST['photo_alt'][$p['id']] : (string) $p['alt_text']; ?>
                    <div class="photo-tile">
                        <img src="<?= e(photo_thumb_url($p['file'])) ?>" alt="<?= e(listing_photo_alt($p, $i, count($currentPhotos), (string) $v['title'])) ?>">
                        <input type="hidden" name="photo_order[]" value="<?= (int) $p['id'] ?>">
                        <p class="photo-position"><span class="photo-position-text">Photo <?= $i + 1 ?><?= $i === 0 ? ' (cover)' : '' ?></span></p>
                        <div class="photo-move">
                            <button type="submit" class="button small ghost" name="move_photo" value="<?= (int) $p['id'] ?>:up" data-move="up"
                                    aria-label="Move photo <?= $i + 1 ?> earlier" <?= $i === 0 ? 'disabled' : '' ?>>&uarr;<span class="sr-only"> Earlier</span></button>
                            <button type="submit" class="button small ghost" name="move_photo" value="<?= (int) $p['id'] ?>:down" data-move="down"
                                    aria-label="Move photo <?= $i + 1 ?> later" <?= $i === count($currentPhotos) - 1 ? 'disabled' : '' ?>>&darr;<span class="sr-only"> Later</span></button>
                        </div>
                        <label class="check"><input type="checkbox" name="remove_photos[]" value="<?= (int) $p['id'] ?>"> Remove</label>
                        <?php if (photo_can_rotate($p['file'])): ?>
                            <label for="photo-rotate-<?= (int) $p['id'] ?>" class="photo-alt-label">Turn</label>
                            <select id="photo-rotate-<?= (int) $p['id'] ?>" name="photo_rotate[<?= (int) $p['id'] ?>]" data-rotate-photo>
                                <option value="0">Keep as it is</option>
                                <option value="90">Right (clockwise)</option>
                                <option value="270">Left (anticlockwise)</option>
                                <option value="180">Upside down</option>
                            </select>
                        <?php endif; ?>
                        <label for="photo-alt-<?= (int) $p['id'] ?>" class="photo-alt-label">Describe this photo <span class="hint">optional</span></label>
                        <input id="photo-alt-<?= (int) $p['id'] ?>" name="photo_alt[<?= (int) $p['id'] ?>]" maxlength="<?= PHOTO_ALT_MAX ?>"
                               value="<?= e($altValue) ?>" placeholder="e.g. Front view, laid flat">
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="hint">Add more below. New photos go after the ones you keep.</p>
        <?php endif; ?>
        <input id="photos" name="photos[]" type="file" multiple accept="image/jpeg,image/png,image/webp,image/gif" data-max="<?= $maxPhotos - count($currentPhotos) ?>"
               aria-describedby="photo-alt-help">
        <p class="hint" id="photos-note" aria-live="polite"></p>
        <div class="new-photo-alts" id="new-photo-alts" hidden></div>
        <p class="hint" id="photo-alt-help">Describing your photos helps members who use screen readers, for example “Navy jumper laid flat, small bobbling on the cuffs”. <?= $currentPhotos ? 'You can describe each photo above.' : 'You can describe each one after picking them, or by editing the listing later.' ?></p>
        <?= field_error($errors, 'photo') ?>

        <?php /* Filled in by app.js as the form changes; just advice, never required. */ ?>
        <section class="listing-tips" id="listing-tips" aria-labelledby="listing-tips-heading" hidden
                 data-brand-keys="<?= e(implode(',', BRAND_DETAIL_KEYS)) ?>" data-colour-keys="<?= e(implode(',', COLOUR_DETAIL_KEYS)) ?>">
            <h2 id="listing-tips-heading">Help people find it</h2>
            <ul id="listing-tips-list"></ul>
        </section>

        <button type="submit" class="button"><?= $existing && !$isDraft ? 'Save changes' : 'Publish listing' ?></button>
        <?php if (!$existing || $isDraft): ?>
            <button type="submit" class="button ghost" name="save_as" value="draft" formnovalidate>Save as draft</button>
        <?php endif; ?>
        <?php if ($existing): ?><a class="button ghost" href="<?= $isDraft ? 'my-listings?filter=drafts' : 'listing?id=' . (int) $existing['id'] ?>">Cancel</a><?php endif; ?>
    </form>
</section>
<?php render_footer();
