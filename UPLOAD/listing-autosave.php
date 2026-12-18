<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Auto-save for the listing form (js/app.js): while a new listing or a draft is being written,
 * the words and choices are saved quietly as a draft about once a minute, so nothing is lost
 * when switching devices or if the browser is cleared. Photos aren't sent: they're uploaded
 * when the form itself is saved. Live listings are never auto-saved (changes there are only
 * made when the member presses Save).
 */
if (!is_post()) {
    json_response(['error' => 'Method not allowed.'], 405);
}
verify_csrf_json();
$user = current_user();
if (!$user) {
    json_response(['error' => 'Please sign in again.'], 401);
}

// Drafts can be the member's own or an organisation's they help run (listing-autosave?org=N for a new one).
$ownerIds = member_account_ids((int) $user['id']);
$ownerId = (int) $user['id'];
if (($orgParam = (int) ($_GET['org'] ?? 0)) > 0) {
    $org = find_organisation($orgParam);
    if (!$org || $org['status'] !== 'approved' || !organisation_can(organisation_membership($orgParam, (int) $user['id']), 'edit')) {
        json_response(['saved' => false, 'stop' => true]);
    }
    $ownerId = organisation_account_id($org);
}

$draftId = (int) ($_POST['draft_id'] ?? 0);
$existing = null;
if ($draftId > 0) {
    $stmt = db()->prepare("SELECT * FROM listings WHERE id = ? AND user_id IN (" . implode(',', array_fill(0, count($ownerIds), '?')) . ") AND status = 'draft'");
    $stmt->execute([$draftId, ...$ownerIds]);
    $existing = $stmt->fetch() ?: null;
    if (!$existing) {
        // Published, deleted or not theirs: stop auto-saving rather than starting a new draft.
        json_response(['saved' => false, 'stop' => true]);
    }
}

[$data] = validate_listing($_POST);
$data = draft_listing_data($data);
if (mb_strlen($data['title']) < 3) {
    json_response(['saved' => false, 'reason' => 'title']); // a draft needs a title, like "Save as draft"
}
$data['details'] = json_encode($data['details'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
$charity = $data['charity_id'] ? find_charity((int) $data['charity_id']) : null;
$data['charity_name'] = $charity ? (string) $charity['name'] : '';
$chosenMeetups = array_map('intval', is_array($_POST['meetups'] ?? null) ? $_POST['meetups'] : []);

if ($existing) {
    // Column names are the fixed keys built in code (validate_listing()), never form input.
    $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($data)));
    db()->prepare("UPDATE listings SET {$set}, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ? AND status = 'draft'")
        ->execute([...array_values($data), $existing['id'], $existing['user_id']]);
    $listingId = (int) $existing['id'];
} else {
    $row = $data + ['photo' => null, 'user_id' => $ownerId, 'status' => 'draft'];
    db()->prepare('INSERT INTO listings (' . implode(', ', array_keys($row)) . ')
        VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    $listingId = (int) db()->lastInsertId();
}
set_listing_meetups($listingId, $chosenMeetups);

json_response(['saved' => true, 'id' => $listingId]);
