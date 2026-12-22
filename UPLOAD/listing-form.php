<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
$cats = enabled_categories();

/*
 * Whose listing it is ($owner): the member's own, or (?org=N, or editing one listed for it) an
 * organisation they help run, whose account then owns it (see organisation_lib.php). $user is
 * always the member doing it: their restrictions and review settings still apply.
 */
$owner = $user;
$listingOrg = null;
$ownerIds = member_account_ids((int) $user['id']);
$ownerIn = implode(',', array_fill(0, count($ownerIds), '?'));
$useOwner = static function (int $accountId) use (&$owner, &$listingOrg, $user): void {
    if ($accountId === (int) $user['id']) {
        return;
    }
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$accountId]);
    $owner = $stmt->fetch() ?: $user;
    $listingOrg = organisation_for_account($accountId);
};

// Editing an existing listing?
$id = (int) ($_GET['id'] ?? 0);
$existing = null;
if ($id) {
    $stmt = db()->prepare("SELECT * FROM listings WHERE id = ? AND user_id IN ({$ownerIn}) AND status <> 'removed'");
    $stmt->execute([$id, ...$ownerIds]);
    $existing = $stmt->fetch();
    if ($existing) {
        $useOwner((int) $existing['user_id']);
    }
    if (!$existing) {
        flash('error', 'You can only edit your own listings.');
        redirect('my-listings');
    }
}

// "List a similar item" / "List another like this": start a new listing from one of your own, with its
// category, size, details and wording, ready for new photos (photos are never copied).
$copyFrom = null;
if (!$existing && ($copyId = (int) ($_GET['copy'] ?? 0)) > 0) {
    $stmt = db()->prepare("SELECT * FROM listings WHERE id = ? AND user_id IN ({$ownerIn}) AND status <> 'removed'");
    $stmt->execute([$copyId, ...$ownerIds]);
    $copyFrom = $stmt->fetch() ?: null;
    if ($copyFrom) {
        $useOwner((int) $copyFrom['user_id']); // a copy of an organisation's listing is listed for it too
    }
}
// A new listing for an organisation (its page's "Add listing"): only once it's approved.
if (!$existing && !$copyFrom && ($orgParam = (int) ($_GET['org'] ?? 0)) > 0) {
    $askedOrg = find_organisation($orgParam);
    if (!$askedOrg || $askedOrg['status'] !== 'approved' || !organisation_can(organisation_membership($orgParam, (int) $user['id']), 'edit')) {
        flash('error', 'You can only add listings for an approved organisation you help run.');
        redirect($askedOrg ? 'organisation?id=' . $orgParam : 'organisations');
    }
    $useOwner(organisation_account_id($askedOrg));
}

$errors = [];
// Unsaved changes are kept in this browser while typing (see "drafts" in js/app.js), per member and listing.
$draftKey = (demo_active() ? 'demolisting' : 'listing') . ':' . (int) $owner['id'] . ':' . ($existing ? (int) $existing['id'] : 'new');
if ($existing) {
    $v = $existing;
    $v['category'] = $existing['category'] . '/' . $existing['subcategory'];
    $v['price'] = $existing['price_pence'] !== null ? number_format($existing['price_pence'] / 100, 2, '.', '') : '';
    $v['details'] = listing_detail_values($existing);
} elseif ($copyFrom) {
    $v = [
        'category' => $copyFrom['category'] . '/' . $copyFrom['subcategory'],
        'title' => $copyFrom['title'], 'description' => $copyFrom['description'], 'kind' => $copyFrom['kind'],
        'price' => $copyFrom['price_pence'] !== null ? number_format($copyFrom['price_pence'] / 100, 2, '.', '') : '',
        'swap_for' => $copyFrom['swap_for'], 'item_condition' => (string) $copyFrom['item_condition'],
        'washed' => 0, // binders and gaffs: confirm again for each item
        'size' => $copyFrom['size'], 'area' => $copyFrom['area'] !== '' ? $copyFrom['area'] : $user['area'],
        'show_area' => (int) $copyFrom['show_area'], 'area_precision' => $copyFrom['area_precision'] ?? 'town',
        'details' => listing_detail_values($copyFrom),
        'charity_id' => $copyFrom['charity_id'], 'charity_percent' => $copyFrom['charity_percent'],
        'lendable' => (int) $copyFrom['lendable'], 'loan_max_days' => $copyFrom['loan_max_days'],
    ];
    foreach (MEASUREMENTS as [, , $measureColumn]) {
        $v[$measureColumn] = $copyFrom[$measureColumn] ?? null; // measurements copy over too
    }
    $copyPct = $copyFrom['charity_id'] ? (int) $copyFrom['charity_percent'] : 0;
    $v['charity_choice'] = $copyFrom['kind'] !== 'sell' ? '' : ($copyPct === 0 ? '0' : (in_array($copyPct, DONATION_PRESETS, true) ? (string) $copyPct : 'other'));
    $v['charity_other'] = $copyPct && !in_array($copyPct, DONATION_PRESETS, true) ? (string) $copyPct : '';
} else {
    // A new listing starts with the area choices from the member's last one, so a clear-out of
    // ten things doesn't mean typing the same area ten times.
    $lastListing = last_listing_choices((int) $owner['id']);
    $v = [
        'category' => input($_GET, 'cat', 100),
        'title' => '', 'description' => '', 'kind' => 'sell', 'price' => '', 'swap_for' => '',
        'item_condition' => '', 'washed' => 0, 'size' => '',
        'area' => $lastListing && $lastListing['show_area'] ? $lastListing['area'] : $user['area'],
        // Always starts unticked: meeting away from organised events and places is opted into each time.
        'show_area' => 0,
        'area_precision' => $lastListing['area_precision'] ?? 'town',
        'details' => [], 'charity_id' => null, 'charity_percent' => null,
        'lendable' => 0, 'loan_max_days' => BOOK_LOAN_DEFAULT_DAYS,
    ];
    // "Lend a book" from the Booknook: To borrow, ready chosen.
    if (($_GET['kind'] ?? '') === 'lend' && str_starts_with((string) $v['category'], BOOK_CATEGORY . '/') && bookshelf_enabled()) {
        $v['kind'] = 'lend';
    }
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
    $_SESSION['measure_unit'] = ($_POST['meas_unit'] ?? '') === 'in' ? 'in' : 'cm'; // remembered for the next form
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
    // The same photo added twice (picked twice, or already on the listing): left out, and said so.
    [$uploads, $uploadHashes, $duplicatePhotos, $keptUploadIndexes] = without_duplicate_photos($uploads, array_column($kept, 'source_hash'));
    $newAlts = array_map(static fn (int $i): string => $newAlts[$i] ?? '', $keptUploadIndexes);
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

    // A book's cover from Open Library (chosen after "Look up" by ISBN): fetched now, as the last photo.
    $coverUrl = input($_POST, 'isbn_cover', 200);
    if (!$errors && !$asDraft && $coverUrl !== '' && !empty($_POST['use_isbn_cover']) && $data['category'] === BOOK_CATEGORY
        && count($kept) + count($newPhotos) < $maxPhotos && feature_on('isbn_lookup')) {
        $coverPhoto = store_book_cover($coverUrl);
        if ($coverPhoto !== null) {
            $newPhotos[] = $coverPhoto;
            $newAlts[count($newPhotos) - 1] = mb_substr('Cover of ' . $data['title'], 0, PHOTO_ALT_MAX);
        } else {
            flash('info', 'We couldn\'t fetch the cover from Open Library, so add a photo of the book if you\'d like one.');
        }
    }
    // A book with an ISBN and no photos gets its cover anyway, so it doesn't sit on the shelf bare. Not when
    // they looked it up and chose to leave the cover off (isbn_cover is set then).
    $bookIsbn = isbn_normalise((string) ($detailValues['isbn'] ?? ''));
    if (!$errors && !$asDraft && $coverUrl === '' && $data['category'] === BOOK_CATEGORY && !$kept && !$newPhotos
        && isbn_valid($bookIsbn) && feature_on('isbn_lookup') && ($autoCover = book_cover_url($bookIsbn)) !== ''
        && ($coverPhoto = store_book_cover($autoCover)) !== null) {
        $newPhotos[] = $coverPhoto;
        $newAlts[0] = mb_substr('Cover of ' . $data['title'], 0, PHOTO_ALT_MAX);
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
            // "Was £12, now £8" for a while after the price goes down (lib/listings/discovery_lib.php).
            [$row['was_price_pence'], $row['price_dropped_at']] = price_history_after($existing, $data);
            // Column names are the fixed keys built in code (validate_listing() and above), never form input.
            $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($row)));
            db()->prepare(
                "UPDATE listings SET {$set}, updated_at = CURRENT_TIMESTAMP,
                    availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL
                 WHERE id = ? AND user_id = ?"
            )->execute([...array_values($row), $existing['id'], $owner['id']]);
            $listingId = (int) $existing['id'];
            $notificationStatus = $publishingDraft ? $status : ($status === 'pending' ? 'pending' : null);
            // Cheaper and still live: tell the members who favourited it straight away.
            if ($status === 'active' && !(int) $existing['reserved'] && !listings_paused($owner) && is_price_drop($existing, $data)) {
                notify_price_drop($listingId, (int) $owner['id'], $data['title'], (int) $existing['price_pence'], (int) $data['price_pence']);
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
            $row = $data + ['photo' => null, 'user_id' => $owner['id'], 'status' => $asDraft ? 'draft' : ($review ? 'pending' : 'active')];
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
            ...array_map(static fn (array $p): array => ['file' => $p['file'], 'alt' => $p['alt_text'], 'hash' => $p['source_hash'] ?? null], $kept),
            ...array_map(static fn (string $file, int $i): array => ['file' => $file, 'alt' => $newAlts[$i] ?? '', 'hash' => $uploadHashes[$i] ?? null], $newPhotos, array_keys($newPhotos)),
        ]);
        if ($duplicatePhotos) {
            flash('info', (count($duplicatePhotos) === 1 ? 'One photo was the same as' : count($duplicatePhotos) . ' photos were the same as')
                . ' another on this listing, so we only kept one copy (' . implode(', ', $duplicatePhotos) . ').');
        }
        foreach ($removed as $p) {
            delete_photo($p['file']);
        }
        foreach ($rotatedOriginals as $original) {
            delete_photo($original);
        }
        set_listing_meetups($listingId, $chosenMeetups);
        if ($listingOrg) {
            // On the organisation's activity page: published or changed (saving a draft isn't noted).
            $loggedStatus = $existing ? ($publishingDraft ? 'published' : ($status === 'draft' ? '' : 'edited')) : ($asDraft ? '' : 'published');
            if ($loggedStatus !== '') {
                log_organisation((int) $listingOrg['id'], (int) $user['id'], $loggedStatus === 'published' ? 'listing_added' : 'listing_edited',
                    $data['title'] . ' (#' . $listingId . ')');
            }
        }
        chat_announce_listing($listingId); // to the community chat, if set up, once it's live
        // Listed in reply to a wanted post: offer it to that post straight away.
        $wantedId = (int) ($_POST['wanted_id'] ?? 0);
        if ((!$existing || $existing['status'] === 'draft') && !$asDraft && $wantedId && wanted_enabled()) { // a draft auto-saved from the wanted post counts too
            $problem = offer_for_wanted($wantedId, $listingId, $owner);
            flash($problem === '' ? 'success' : 'info', $problem === ''
                ? ($review ? 'It will be offered to the wanted post once it\'s approved.' : 'It\'s been offered to the wanted post, and they\'ve been told.')
                : $problem);
        }
        if ($notificationStatus !== null) {
            send_listing_submission_email($user, $data['title'], $listingId, $notificationStatus === 'pending');
        }
        if (!$listingOrg && listings_paused($user)) {
            flash('info', 'Your listings are paused, so other members won\'t see this one until you bring them back from My Listings.');
        }
        $_SESSION['clear_drafts'][] = $draftKey; // saved, so the browser can forget its unsaved copy
        if ($movePhoto !== '' && $existing) {
            redirect('listing-form?id=' . $listingId . '#photos-heading'); // keep arranging
        }
        if ($asDraft) {
            redirect('listing-form?id=' . $listingId); // carry on writing
        }
        if ($data['category'] === BOOK_CATEGORY && !$asDraft && !$review && (!$existing || $publishingDraft)) {
            $_SESSION['book_shelved'] = $listingId; // the cat greets it on its page (listing.php)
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

// Books (not films and games) get a form of their own: the ISBN first, then this copy, then sell or lend.
// "Use the full form" (?full=1) opts out, to move a listing to another category.
$bookForm = $selectedDetailCategory === BOOK_CATEGORY && $selectedDetailSubcategory !== 'films'
    && isset($cats[BOOK_CATEGORY]['subs'][$selectedDetailSubcategory]) && ($_GET['full'] ?? '') !== '1';
$fullFormUrl = 'listing-form?' . http_build_query(['full' => 1] + $_GET);

// One of a category's extra details (lib/listings/categories.php); app.js shows those for the chosen category.
$detailField = static function (string $detailCategory, string $key, array $field, bool $visible) use ($v, $errors): void {
    $subcategories = $field['subcategories'] ?? [];
    $fieldId = 'detail-' . $detailCategory . '-' . $key;
    $maxLength = (int) ($field['max'] ?? 160);
    $value = $v['details'][$key] ?? '';
    ?>
    <div class="detail-field form-row" data-category="<?= e($detailCategory) ?>"
         data-subcategories="<?= e(implode(',', $subcategories)) ?>" <?= $visible ? '' : 'hidden' ?>>
        <label for="<?= e($fieldId) ?>"><?= e($field['label']) ?> <span class="hint">optional</span></label>
        <?php if (($field['type'] ?? 'text') === 'textarea'): ?>
            <textarea id="<?= e($fieldId) ?>" name="details[<?= e($key) ?>]" rows="3" maxlength="<?= $maxLength ?>"
                      placeholder="<?= e($field['placeholder'] ?? '') ?>"><?= e($value) ?></textarea>
        <?php else: ?>
            <input id="<?= e($fieldId) ?>" name="details[<?= e($key) ?>]" maxlength="<?= $maxLength ?>"
                   value="<?= e($value) ?>" placeholder="<?= e($field['placeholder'] ?? '') ?>"<?= $key === 'isbn' ? ' inputmode="numeric" autocomplete="off"' : '' ?>>
        <?php endif; ?>
        <?= field_error($errors, 'details_' . $key) ?>
        <?php if ($key === 'isbn' && feature_on('isbn_lookup')): // filled in by app.js from isbn-lookup.php ?>
            <div class="isbn-lookup" hidden>
                <button type="button" class="button small ghost" id="isbn-lookup-button" data-lookup="isbn-lookup">Look up this ISBN</button>
                <span class="hint">Fills in the title and author from Open Library, if they're empty. Only the ISBN is sent.</span>
                <p class="isbn-lookup-status" role="status"></p>
                <div class="isbn-cover" hidden>
                    <img alt="" width="80">
                    <input type="hidden" name="isbn_cover" value="">
                    <label class="check"><input type="checkbox" name="use_isbn_cover" value="1" checked> Add this cover as a photo</label>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <?php
};
// "View drafts": the member's saved drafts, newest first, to go back to any of them.
$draftStmt = db()->prepare("SELECT id, title, updated_at FROM listings WHERE user_id = ? AND status = 'draft' ORDER BY updated_at DESC, id DESC");
$draftStmt->execute([(int) $owner['id']]);
$myDrafts = $draftStmt->fetchAll();
render_header($bookForm
    ? ($isDraft ? 'Book draft' : ($existing ? 'Edit book' : 'Add a book'))
    : ($isDraft ? 'Draft listing' : ($existing ? 'Edit listing' : 'New listing')));
?>
<section class="form-page listing-form-page<?= $bookForm ? ' book-form' : '' ?>">
    <div class="listing-form-head">
        <h1><?= $bookForm
            ? ($isDraft ? 'Finish your book' : ($existing ? 'Edit your book' : 'Add a book'))
            : ($isDraft ? 'Finish your draft' : ($existing ? 'Edit listing' : 'List something')) ?></h1>
        <details class="drafts-menu">
            <summary class="button small ghost">View drafts<?php if ($myDrafts): ?> <span class="badge"><?= count($myDrafts) ?></span><?php endif; ?></summary>
            <div class="drafts-menu-panel">
                <?php if ($myDrafts): ?>
                    <ul>
                        <?php foreach ($myDrafts as $d): $isThis = $existing && (int) $existing['id'] === (int) $d['id']; ?>
                            <li><a href="listing-form?id=<?= (int) $d['id'] ?>"<?= $isThis ? ' aria-current="page"' : '' ?>>
                                <span class="drafts-menu-title"><?= e($d['title'] !== '' ? $d['title'] : 'Untitled draft') ?></span>
                                <span class="hint"><?= $isThis ? 'Open now · ' : '' ?>saved <?= e(nice_date((string) $d['updated_at'])) ?></span></a></li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="drafts-menu-foot">
                        <?php if ($existing): ?><a href="<?= $listingOrg ? 'listing-form?org=' . (int) $listingOrg['id'] : 'listing-form' ?>">+ Start a new listing</a> · <?php endif; ?>
                        <a href="<?= $listingOrg ? 'organisation?id=' . (int) $listingOrg['id'] . '#org-listings' : 'my-listings?filter=drafts' ?>">Manage drafts</a>
                    </p>
                <?php else: ?>
                    <p class="hint">No drafts yet. Use <strong>Save as draft</strong> at the bottom of the form to keep a listing for later, and finish it on any device. You can keep as many drafts as you like.</p>
                <?php endif; ?>
            </div>
        </details>
    </div>
    <?php if ($bookForm): ?>
        <p class="lede book-form-lede"><?= feature_on('isbn_lookup')
            ? 'Start with the ISBN and we\'ll fill in the title, author and cover. Then say what your copy is like, and whether to sell it, lend it, or both.'
            : 'Say which book it is and what your copy is like, then whether to sell it, lend it, or both.' ?></p>
        <p class="book-form-links">
            <?php if (bookshelf_enabled()): ?><a href="bookshelf">&larr; Back to the Booknook</a> · <?php endif; ?>
            <a href="<?= e($fullFormUrl) ?>">Not a book? Use the full form</a>
        </p>
    <?php endif; ?>
    <?php if ($listingOrg): ?>
        <p class="flash flash-info">Listed for <a href="organisation?id=<?= (int) $listingOrg['id'] ?>"><strong><?= e($listingOrg['name']) ?></strong></a>: it shows the organisation as the lister, and messages about it go to the organisation's shared inbox, where anyone who helps run it can answer.</p>
    <?php endif; ?>
    <?php if ($isDraft): ?>
        <p class="flash flash-info">This is a draft, so only <?= $listingOrg ? 'the people running ' . e($listingOrg['name']) : 'you' ?> can see it. Publish it when it's ready.</p>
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
        <div class="flash flash-info">We've copied “<?= e($copyFrom['title']) ?>”: its category, size, details and wording. Add photos of this one, and change anything that's different.<?= subcategory_rules($copyFrom['category'], $copyFrom['subcategory'])['washed'] ? ' Please confirm it\'s been washed again.' : '' ?></div>
    <?php endif; ?>

    <?php if (!$listingOrg && listings_paused($user)): ?>
        <div class="flash flash-info">Your listings are paused, so anything you list or change stays hidden until you <a href="my-listings#pause">bring them back</a>.</div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" data-size-types="<?= e(json_encode(CATEGORY_SIZE_TYPES)) ?>" id="listing-form"
          data-rules="<?= e(json_encode($rulesMap, JSON_THROW_ON_ERROR)) ?>" novalidate
          data-draft="<?= e($draftKey) ?>" <?= is_post() || $copyFrom ? '' : 'data-draft-restore' ?>
          <?php // New listings and drafts save themselves as a draft about once a minute (listing-autosave.php); live listings never do. ?>
          <?= (!$existing || $isDraft) && !demo_active() ? 'data-autosave="listing-autosave' . ($listingOrg ? '?org=' . (int) $listingOrg['id'] : '') . '" data-draft-id="' . ($isDraft ? (int) $existing['id'] : 0) . '" data-draft-base="' . e((demo_active() ? 'demolisting' : 'listing') . ':' . (int) $owner['id'] . ':') . '"' : '' ?>>
        <?= csrf_field() ?>
        <?php // Pressing Enter in a field uses the first button in the form, so make that "save" rather than a photo arrow. ?>
        <button type="submit" class="sr-only" tabindex="-1" aria-hidden="true"><?= $existing && !$isDraft ? 'Save changes' : 'Publish listing' ?></button>
        <?php $forWanted = !$existing && wanted_enabled() ? find_wanted((int) ($_GET['wanted'] ?? $_POST['wanted_id'] ?? 0)) : null; ?>
        <?php if ($forWanted && $forWanted['status'] === 'open' && (int) $forWanted['user_id'] !== (int) $owner['id']): ?>
            <input type="hidden" name="wanted_id" value="<?= (int) $forWanted['id'] ?>">
            <p class="flash flash-info">You're listing this for <?= e($forWanted['display_name']) ?>'s wanted post:
                <a href="wanted?id=<?= (int) $forWanted['id'] ?>"><?= e($forWanted['title']) ?></a>. It'll be offered to them when you publish.</p>
        <?php endif; ?>

        <?php if ($bookForm): $bookFields = $detailFieldCatalog[BOOK_CATEGORY] ?? []; ?>
            <section class="form-group" aria-labelledby="form-book">
                <h2 class="form-group-title" id="form-book">The book</h2>
                <div class="form-card">
                    <?php if (isset($bookFields['isbn'])) $detailField(BOOK_CATEGORY, 'isbn', $bookFields['isbn'], true); ?>
                    <div class="form-row">
                        <label for="title">Title</label>
                        <input id="title" name="title" maxlength="120" value="<?= e($v['title']) ?>" required placeholder="As it's printed on the cover">
                        <?= field_error($errors, 'title') ?>
                    </div>
                    <?php if (isset($bookFields['author'])) $detailField(BOOK_CATEGORY, 'author', ['label' => 'Author'] + $bookFields['author'], true); ?>
                    <div class="form-row">
                        <label for="category">Shelf</label>
                        <select id="category" name="category" required>
                            <?php foreach (book_genre_groups($cats[BOOK_CATEGORY]['subs'], false) as $groupName => $groupSubs): ?>
                                <optgroup label="<?= e($groupName) ?>">
                                    <?php foreach ($groupSubs as $sslug => $s): $val = BOOK_CATEGORY . '/' . $sslug; ?>
                                        <option value="<?= e($val) ?>" <?= $v['category'] === $val ? 'selected' : '' ?>><?= e($s['name']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                        <?= field_error($errors, 'category') ?>
                        <?php // Kept for app.js, which shows the house-rule hints for the chosen category. ?>
                        <p class="rule-hint" id="hint-new-only" hidden>House rule: this category is for new, unworn or sealed items only.</p>
                        <p class="rule-hint" id="hint-washed" hidden></p>
                        <p class="rule-hint" id="hint-service" hidden></p>
                    </div>
                </div>
            </section>

            <section class="form-group" aria-labelledby="form-copy">
                <h2 class="form-group-title" id="form-copy">Your copy</h2>
                <div class="form-card">
                    <div class="form-row" id="condition-field">
                        <label for="item_condition">Condition</label>
                        <select id="item_condition" name="item_condition">
                            <option value="">Choose…</option>
                            <?php foreach (CONDITIONS as $c => $label): ?>
                                <option value="<?= e($c) ?>" <?= $v['item_condition'] === $c ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?= field_error($errors, 'item_condition') ?>
                    </div>
                    <div id="category-details">
                        <?php // Book wording here; the full form's books category also covers films and games.
                        $bookPlaceholders = ['format' => 'e.g. paperback, hardback, graphic novel, zine', 'edition' => 'e.g. first edition, 2022 reprint'];
                        foreach ($bookFields as $key => $field): if ($key === 'isbn' || $key === 'author') continue;
                            if (isset($bookPlaceholders[$key])) $field['placeholder'] = $bookPlaceholders[$key];
                            $detailField(BOOK_CATEGORY, $key, $field, !($field['subcategories'] ?? []) || in_array($selectedDetailSubcategory, $field['subcategories'], true));
                        endforeach; ?>
                    </div>
                    <div class="form-row">
                        <label for="description">About your copy</label>
                        <textarea id="description" name="description" rows="5" maxlength="5000" required
                                  placeholder="Any notes in the margins, a cracked spine, a signed page? Say what it's like, and why someone might love it."><?= e($v['description']) ?></textarea>
                        <?= field_error($errors, 'description') ?>
                    </div>
                </div>
            </section>
        <?php endif; ?>

        <?php $maxPhotos = site_limit('max_photos'); $currentPhotos = $existing ? listing_photos((int) $existing['id']) : []; ?>
        <section class="form-group" aria-labelledby="form-photos">
            <h2 class="form-group-title" id="form-photos">Photos</h2>
            <div class="form-card">
                <?php if ($bookForm): ?>
                    <p class="form-card-intro">A photo of the front cover and the spine helps it stand out on the shelf<?= feature_on('isbn_lookup') ? '. If you look up the ISBN, we can add the publisher\'s cover for you' : '' ?>.</p>
                <?php endif; ?>
                <p class="hint form-card-intro" id="photos-limits">Optional, up to <?= $maxPhotos ?> JPEG/PNG/WebP/GIF, <?= round(config('max_upload_bytes') / 1048576) ?> MB each. JPEG/PNG/WebP stills are resized to 1600px and compressed; GIFs and animations are preserved<?= $existing ? '' : '. The first is the cover photo' ?>.</p>
                <?php if ($currentPhotos): ?>
                    <p class="hint" id="photos-heading">The first photo is the cover. Use the arrows to change the order.</p>
                    <p class="sr-only" id="photo-order-status" aria-live="polite"></p>
                    <div class="photo-manager" id="photo-manager">
                        <?php foreach ($currentPhotos as $i => $p):
                            $altValue = is_post() && is_string($_POST['photo_alt'][$p['id']] ?? null) ? (string) $_POST['photo_alt'][$p['id']] : (string) $p['alt_text']; ?>
                            <div class="photo-tile"<?= !empty($p['source_hash']) ? ' data-hash="' . e($p['source_hash']) . '"' : '' ?>>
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
                <div class="photo-drop" id="photo-drop">
                    <svg class="photo-drop-icon" viewBox="0 0 24 24" width="40" height="40" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" d="M4 7.5A2.5 2.5 0 0 1 6.5 5h1.3l1.4-2h5.6l1.4 2h1.3A2.5 2.5 0 0 1 20 7.5v9a2.5 2.5 0 0 1-2.5 2.5h-11A2.5 2.5 0 0 1 4 16.5z"/><circle cx="12" cy="12" r="3.5" fill="none" stroke="currentColor" stroke-width="1.6"/></svg>
                    <label for="photos" class="button ghost photo-drop-button"><span aria-hidden="true">+</span> <?= $currentPhotos ? 'Add more photos' : 'Upload photos' ?></label>
                    <p class="hint photo-drop-hint">or drag and drop them here</p>
                    <input id="photos" name="photos[]" type="file" multiple accept="image/jpeg,image/png,image/webp,image/gif" data-max="<?= $maxPhotos - count($currentPhotos) ?>"
                           aria-describedby="photos-limits photo-alt-help">
                </div>
                <p class="hint" id="photos-note" aria-live="polite"></p>
                <p class="photo-dupe-note" id="photo-dupes" role="status" hidden></p>
                <div class="new-photo-alts" id="new-photo-alts" hidden></div>
                <p class="hint" id="photo-alt-help">Describing your photos helps members who use screen readers, for example “Navy jumper laid flat, small bobbling on the cuffs”. <?= $currentPhotos ? 'You can describe each photo above.' : 'You can describe each one after picking them, or by editing the listing later.' ?></p>
                <?= field_error($errors, 'photo') ?>
            </div>
        </section>

        <?php if (!$bookForm): ?>
        <section class="form-group" aria-labelledby="form-about">
            <h2 class="form-group-title" id="form-about">About your item</h2>
            <div class="form-card">
                <div class="form-row">
                    <label for="title">Title</label>
                    <input id="title" name="title" maxlength="120" value="<?= e($v['title']) ?>" required placeholder="e.g. Black ankle boots, UK 9">
                    <?= field_error($errors, 'title') ?>
                </div>
                <div class="form-row">
                    <label for="description">Description</label>
                    <textarea id="description" name="description" rows="6" maxlength="5000" required><?= e($v['description']) ?></textarea>
                    <?= field_error($errors, 'description') ?>
                </div>
            </div>
        </section>

        <section class="form-group" aria-labelledby="form-details">
            <h2 class="form-group-title" id="form-details">Item details</h2>
            <div class="form-card">
                <div class="form-row">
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
                    <div class="rule-hint" id="hint-lift" <?= subcategory_rules(...array_pad(explode('/', (string) $v['category'], 2), 2, ''))['lift'] ? '' : 'hidden' ?>>
                        <strong>Lifts must be free.</strong>
                        <ul><?php foreach (lift_rules() as $rule): ?><li><?= e($rule) ?></li><?php endforeach; ?></ul>
                    </div>
                </div>
                <div class="form-row" id="condition-field">
                    <label for="item_condition">Condition</label>
                    <select id="item_condition" name="item_condition">
                        <option value="">Choose…</option>
                        <?php foreach (CONDITIONS as $c => $label): ?>
                            <option value="<?= e($c) ?>" <?= $v['item_condition'] === $c ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= field_error($errors, 'item_condition') ?>
                </div>
                <div class="form-row" id="size-field">
                    <label for="size">Size <span class="hint">optional. Pick the sizing system printed on the label</span></label>
                    <?= size_picker('size', (string) $v['size']) ?>
                </div>
                <?php $measureFor = array_filter(MEASUREMENTS_FOR, static fn (string $catSub): bool => isset(enabled_categories()[explode('/', $catSub)[0]]), ARRAY_FILTER_USE_KEY); ?>
                <fieldset class="form-row measure-fieldset" id="measure-field" data-measure-for="<?= e(json_encode($measureFor)) ?>"
                          <?= isset($measureFor[(string) $v['category']]) || !$v['category'] ? '' : 'hidden' ?>>
                    <legend>Measurements <span class="hint">optional, laid flat. Sizes vary between brands, so these help people check the fit</span></legend>
                    <?= measurement_fields(array_keys(MEASUREMENTS), listing_measurements($v), (string) ($_SESSION['measure_unit'] ?? 'cm'), 'listing-meas') ?>
                    <?= field_error($errors, 'measurements') ?>
                </fieldset>
                <div id="washed-field">
                    <label class="check"><input type="checkbox" name="washed" value="1" <?= !empty($v['washed']) ? 'checked' : '' ?>> I confirm this has been washed and I've described its condition honestly</label>
                    <?= field_error($errors, 'washed') ?>
                </div>
                <fieldset id="category-details" <?= $selectedDetailFields ? '' : 'hidden' ?>>
                    <legend>Extra details <span class="hint">optional</span></legend>
                    <?php foreach ($detailFieldCatalog as $detailCategory => $fields): ?>
                        <?php foreach ($fields as $key => $field):
                            $subcategories = $field['subcategories'] ?? [];
                            $detailField($detailCategory, $key, $field, $detailCategory === $selectedDetailCategory
                                && (!$subcategories || in_array($selectedDetailSubcategory, $subcategories, true)));
                        endforeach; ?>
                    <?php endforeach; ?>
                </fieldset>
            </div>
        </section>
        <?php endif; ?>

        <section class="form-group" aria-labelledby="form-pricing">
            <h2 class="form-group-title" id="form-pricing"><?= $bookForm ? 'Sell, lend or swap' : 'Type and price' ?></h2>
            <div class="form-card">
                <fieldset id="kind-field">
                    <?php if ($bookForm): ?>
                        <legend>What would you like to do with it? <?= help_tip('Selling and lending books', 'Sell it for a price, lend it for a while and get it back, swap it for something, or give it away. A book for sale can be lent too, until someone buys it.', 'booknook') ?></legend>
                    <?php else: ?>
                        <legend>Type of listing <?= help_tip('Type of listing', 'For sale has a price. To swap says what you\'d like in return. Free is free to a good home. Time-swaps are for skills and help.', 'listing-an-item') ?></legend>
                    <?php endif; ?>
                    <div class="radio-row">
                        <?php $kindLabels = $bookForm ? ['sell' => 'Sell it', 'lend' => 'Lend it', 'swap' => 'Swap it', 'free' => 'Give it away'] : LISTING_KINDS; ?>
                        <?php foreach ($kindLabels as $k => $label): if ($k === 'time') continue; ?>
                            <?php // "To borrow" is for books only: app.js shows it when a book category is chosen. ?>
                            <label class="radio"<?= $k === 'lend' ? ' id="kind-lend-option"' . (str_starts_with((string) $v['category'], BOOK_CATEGORY . '/') && bookshelf_enabled() ? '' : ' hidden') : '' ?>><input type="radio" name="kind" value="<?= e($k) ?>" <?= $v['kind'] === $k ? 'checked' : '' ?>> <?= e($label) ?></label>
                        <?php endforeach; ?>
                    </div>
                    <?= field_error($errors, 'kind') ?>
                </fieldset>
                <div id="price-field">
                    <div class="form-row">
                        <label for="price">Price (<?= e(config('currency')) ?>)</label>
                        <input id="price" name="price" inputmode="decimal" value="<?= e($v['price']) ?>" placeholder="<?= $bookForm ? 'e.g. 4' : 'e.g. 8' ?>">
                        <?= field_error($errors, 'price') ?>
                    </div>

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
                <div id="lift-field" <?= subcategory_rules(...array_pad(explode('/', (string) $v['category'], 2), 2, ''))['lift'] ? '' : 'hidden' ?>>
                    <label class="check"><input type="checkbox" name="lift_terms" value="1" <?= !empty($_POST['lift_terms']) ? 'checked' : '' ?>>
                        <span>I understand lifts must be free (no money, petrol money or anything else in return), and I've checked my car insurance covers me giving lifts to people I meet through this site</span></label>
                    <?= field_error($errors, 'lift_terms') ?>
                </div>
                <?php if (bookshelf_enabled()): $isBookForm = str_starts_with((string) $v['category'], BOOK_CATEGORY . '/'); ?>
                    <div id="lend-field" class="lend-field"<?= $isBookForm && in_array($v['kind'], ['sell', 'lend'], true) ? '' : ' hidden' ?>>
                        <label class="check" id="lendable-option"<?= $v['kind'] === 'sell' ? '' : ' hidden' ?>><input type="checkbox" name="lendable" value="1" <?= !empty($v['lendable']) && $v['kind'] === 'sell' ? 'checked' : '' ?>>
                            <span>It can be borrowed too, until someone buys it</span></label>
                        <div class="form-row" id="loan-length-field">
                            <label for="loan_max_days">Lend it for up to <?= help_tip('Lending books', 'People ask to borrow it from the Booknook. You say yes or no to each request, and mark it returned when you have it back. While it\'s out on loan, nobody can buy it.', 'booknook') ?></label>
                            <select id="loan_max_days" name="loan_max_days">
                                <?php foreach (BOOK_LOAN_LENGTHS as $days => $label): ?>
                                    <option value="<?= $days ?>" <?= (int) ($v['loan_max_days'] ?? BOOK_LOAN_DEFAULT_DAYS) === $days ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?= field_error($errors, 'loan_max_days') ?>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="form-row" id="swap-field">
                    <label for="swap_for"><span id="swap-label">What would you like in return?</span> <span class="hint">optional</span></label>
                    <input id="swap_for" name="swap_for" maxlength="300" value="<?= e($v['swap_for']) ?>" placeholder="<?= $bookForm ? 'e.g. another book by the same author, or any zine' : 'e.g. size 12 jeans, or anything in Home and living' ?>">
                </div>
            </div>
        </section>

        <section class="form-group" aria-labelledby="form-meeting">
            <h2 class="form-group-title" id="form-meeting">Meeting up</h2>
            <div class="form-card">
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
                    <div class="form-row">
                        <div class="label-row"><label for="area">Roughly where can you meet? <span class="hint">a town or neighbourhood, never your address</span></label><?= places_info_tip() ?></div>
                        <input id="area" name="area" maxlength="100" value="<?= e($v['area']) ?>" list="area-suggestions" autocomplete="off"><?= area_datalist() ?>
                        <?= field_error($errors, 'area') ?>
                    </div>
                    <fieldset class="area-precision">
                        <legend>How much of it to show on your listing <?= help_tip('Area privacy', 'We can show just the town (“Gloucester”) instead of your neighbourhood, so your listing doesn\'t point too closely to where you live. What you type stays private.', 'where-to-meet') ?></legend>
                        <?php $precision = ($v['area_precision'] ?? 'town') === 'exact' ? 'exact' : 'town'; ?>
                        <label class="radio"><input type="radio" name="area_precision" value="town" <?= $precision === 'town' ? 'checked' : '' ?>>
                            <span class="option-text"><strong>Just the town or city</strong> <span class="tag option-badge">Recommended</span>
                                <span class="hint">“Kingsholm, Gloucester” shows as “Gloucester”, and a village as “near Stroud”</span></span></label>
                        <label class="radio"><input type="radio" name="area_precision" value="exact" <?= $precision === 'exact' ? 'checked' : '' ?>>
                            <span class="option-text"><strong>Exactly as I've written it</strong>
                                <span class="hint">Shows your area just as you typed it</span></span></label>
                        <?php if ($existing && !empty($existing['show_area']) && ($existing['area_shown'] ?? '') !== ''): ?>
                            <p class="hint">Shown on your listing now as: <strong><?= e($existing['area_shown']) ?></strong></p>
                        <?php endif; ?>
                        <p class="hint">What you type here is kept private either way; only the part above is shown.</p>
                    </fieldset>
                </div>
            </div>
        </section>

        <?php /* Filled in by app.js as the form changes; just advice, never required. */ ?>
        <section class="listing-tips" id="listing-tips" aria-labelledby="listing-tips-heading" hidden
                 data-brand-keys="<?= e(implode(',', BRAND_DETAIL_KEYS)) ?>" data-book-category="<?= e(BOOK_CATEGORY) ?>" data-colour-keys="<?= e(implode(',', COLOUR_DETAIL_KEYS)) ?>">
            <h2 id="listing-tips-heading">Help people find it</h2>
            <ul id="listing-tips-list"></ul>
        </section>

        <div class="form-actions">
            <button type="submit" class="button"><?= $existing && !$isDraft ? 'Save changes' : 'Publish listing' ?></button>
            <?php if (!$existing || $isDraft): ?>
                <button type="submit" class="button ghost" name="save_as" value="draft" formnovalidate>Save as draft</button>
            <?php endif; ?>
            <?php if ($existing): ?><a class="button ghost" href="<?= $isDraft ? 'my-listings?filter=drafts' : 'listing?id=' . (int) $existing['id'] ?>">Cancel</a><?php endif; ?>
            <p class="hint autosave-status" id="autosave-status" role="status" aria-live="polite"></p>
        </div>
    </form>
</section>
<?php render_footer();
