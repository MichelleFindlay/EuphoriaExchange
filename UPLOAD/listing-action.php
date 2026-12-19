<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
if (!is_post()) {
    redirect('my-listings');
}
verify_csrf();

$id = (int) ($_POST['id'] ?? 0);
$action = input($_POST, 'action', 24);
purge_removed_listings(); // finish removals that can no longer be undone

// "Undo" on the page after removing listings: brings them back as they were.
if ($action === 'undo_remove') {
    $ids = is_array($_POST['ids'] ?? null) ? array_slice($_POST['ids'], 0, BULK_LISTING_LIMIT) : [];
    $restored = undo_listing_removal((int) $user['id'], $ids);
    flash($restored ? 'success' : 'error', $restored
        ? ($restored === 1 ? 'Listing restored.' : $restored . ' listings restored.')
        : 'Too late to undo, sorry. It has been removed for good.');
    redirect($restored === 1 && count($ids) === 1 ? 'listing?id=' . (int) $ids[0] : 'my-listings');
}

// Several listings at once, from the tick boxes on My Listings.
if (str_starts_with($action, 'bulk_')) {
    $filter = input($_POST, 'filter', 20);
    $back = 'my-listings' . (preg_match('/^[a-z]+$/', $filter) && $filter !== 'all' ? '?filter=' . $filter : '');
    $ids = is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [];
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0))), 0, BULK_LISTING_LIMIT);
    if (!$ids) {
        flash('error', 'Tick at least one listing first.');
        redirect($back);
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $owned = [...$ids, (int) $user['id']];
    $plural = static fn (int $n, string $what): string => $n . ' ' . $what . ($n === 1 ? '' : 's');
    switch ($action) {
        case 'bulk_done':
            // Which of them are live now (their own): those are the ones about to be marked sold.
            $liveStmt = db()->prepare("SELECT id FROM listings WHERE id IN ($placeholders) AND user_id = ? AND status = 'active'");
            $liveStmt->execute($owned);
            $selling = array_map('intval', $liveStmt->fetchAll(PDO::FETCH_COLUMN));
            $stmt = db()->prepare("UPDATE listings SET status = 'done', reserved = 0, updated_at = CURRENT_TIMESTAMP
                WHERE id IN ($placeholders) AND user_id = ? AND status = 'active'");
            $stmt->execute($owned);
            $n = $stmt->rowCount();
            foreach ($selling as $soldId) {
                book_end_loans($soldId, 'sold'); // a book: any loan is over, and its waitlist is told
            }
            flash($n ? 'success' : 'error', $n ? 'Marked ' . $plural($n, 'listing') . ' as sold.' : 'None of those listings were live, so nothing was marked as sold.');
            break;
        case 'bulk_renew':
            // The same as "Confirm still available" on each one: hidden listings come back.
            $stmt = db()->prepare("UPDATE listings SET status = 'active', reserved = 0, updated_at = CURRENT_TIMESTAMP,
                availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL
                WHERE id IN ($placeholders) AND user_id = ? AND status = 'stale'");
            $stmt->execute($owned);
            $n = $stmt->rowCount();
            $stmt = db()->prepare("UPDATE listings SET updated_at = CURRENT_TIMESTAMP,
                availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL
                WHERE id IN ($placeholders) AND user_id = ? AND status = 'active'");
            $stmt->execute($owned);
            $n += $stmt->rowCount();
            flash($n ? 'success' : 'error', $n ? 'Renewed ' . $plural($n, 'listing') . '. They show as still available.' : 'Only live listings and ones waiting for confirmation can be renewed.');
            break;
        case 'bulk_delete':
            // Undoable for a few minutes (the "Undo" bar on the next page), then cleaned up for good.
            // Books out on loan are left (they stay until they're back).
            $stmt = db()->prepare("SELECT id FROM listings WHERE id IN ($placeholders) AND user_id = ? AND status <> 'removed'
                AND NOT EXISTS (SELECT 1 FROM book_loans ol WHERE ol.listing_id = listings.id AND ol.status = 'on_loan')");
            $stmt->execute($owned);
            $removedIds = array_values(array_filter(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), 'remove_listing_with_undo'));
            if ($removedIds) {
                foreach ($removedIds as $removedId) {
                    book_end_loans($removedId, 'removed');
                }
                offer_undo_removal($removedIds);
            } else {
                flash('error', 'Those listings could not be found.');
            }
            break;
        default:
            break;
    }
    redirect($back);
}

// Their own listing, or one listed for an organisation they help run: then the changes are made as
// the organisation (its account is the seller: see organisation_lib.php).
$owners = member_account_ids((int) $user['id']);
$stmt = db()->prepare('SELECT * FROM listings WHERE id = ? AND user_id IN (' . implode(',', array_fill(0, count($owners), '?')) . ')');
$stmt->execute([$id, ...$owners]);
$listing = $stmt->fetch();
if (!$listing) {
    flash('error', 'Listing not found.');
    redirect('my-listings');
}
$sellerId = (int) $listing['user_id'];
$seller = $user;
if ($sellerId !== (int) $user['id']) {
    $sellerStmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $sellerStmt->execute([$sellerId]);
    $seller = $sellerStmt->fetch() ?: $user;
}
$listingOrg = $sellerId !== (int) $user['id'] ? organisation_for_account($sellerId) : null;
// An organisation's listing: what was done to it goes on the organisation's activity page.
$logOrg = static function (string $what) use ($listingOrg, $listing, $id, $user): void {
    if ($listingOrg) {
        log_organisation((int) $listingOrg['id'], (int) $user['id'], 'listing_changed', $listing['title'] . ' (#' . $id . '): ' . $what);
    }
};

$returnTo = 'listing?id=' . $id;
$withId = (int) ($_POST['with'] ?? 0);
if ($withId > 0 && $withId !== $sellerId) {
    $threadStmt = db()->prepare(
        'SELECT 1 FROM messages WHERE listing_id = ?
         AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
         LIMIT 1'
    );
    $threadStmt->execute([$id, $sellerId, $withId, $withId, $sellerId]);
    if ($threadStmt->fetchColumn()) {
        $returnTo = $listingOrg ? 'organisation-messages?id=' . (int) $listingOrg['id'] . "&listing=$id&with=$withId" : "messages?listing=$id&with=$withId";
    }
}

switch ($action) {
    case 'reserve':
        if ($listing['status'] !== 'active') {
            redirect($returnTo);
        }
        // Always for someone and until a time: who (from the list, or any member by username) and when it ends.
        [$member, $problem] = reserve_member($sellerId, $id, (int) ($_POST['reserve_for'] ?? 0), input($_POST, 'reserve_for_username', 40));
        $until = null;
        if ($problem === '') {
            [$until, $problem] = reserve_until_input(input($_POST, 'reserve_until', 20));
        }
        if ($problem !== '' || $member === null || $until === null) {
            flash('error', 'Not reserved. ' . $problem);
            redirect($returnTo . (str_contains($returnTo, '?') ? '&' : '?') . 'reserve=1');
        }
        if (!reserve_listing($listing, $seller, (int) $member['id'], $until)) {
            redirect($returnTo);
        }
        $logOrg('reserved for ' . $member['display_name'] . ' until ' . reservation_until_text($until));
        flash('success', 'Reserved for ' . $member['display_name'] . ' until ' . reservation_until_text($until)
            . ". They've been told. After that it's live again, and you'll both be told.");
        redirect($returnTo);
    case 'unreserve':
        if ($listing['status'] !== 'active') {
            redirect($returnTo);
        }
        db()->prepare("UPDATE listings SET reserved = 0, reserved_for = NULL, reserved_until = NULL, updated_at = CURRENT_TIMESTAMP,
            availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL
            WHERE id = ? AND status = 'active'")->execute([$id]);
        $logOrg('marked as available');
        flash('success', 'Marked as available.');
        redirect($returnTo);
    case 'done':
        if ($listing['status'] !== 'active') {
            redirect($returnTo);
        }
        // Who it went to: one of the members who messaged about it (or nobody on the site).
        $buyerId = (int) ($_POST['sold_to'] ?? 0);
        $partners = array_column(listing_conversation_partners($id, $sellerId), 'display_name', 'id');
        $buyerId = isset($partners[$buyerId]) ? $buyerId : null;
        $stmt = db()->prepare("UPDATE listings SET status = 'done', reserved = 0, sold_to = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'active'");
        $stmt->execute([$buyerId, $id]);
        if (!$stmt->rowCount()) {
            redirect($returnTo);
        }
        $logOrg('marked as sold' . ($buyerId ? ' to ' . $partners[$buyerId] : ''));
        book_end_loans($id, 'sold'); // a book: any loan is over, and its waitlist is told
        $told = announce_listing_sold($listing, $seller, $buyerId, !empty($_POST['tell_others']));
        flash('success', 'Marked as sold' . ($buyerId ? ' to ' . $partners[$buyerId] : '') . '.'
            . ($told ? ' We\'ve let ' . $told . ($told === 1 ? ' other person' : ' other people') . ' who asked know it\'s gone.' : ''));
        redirect($returnTo);
    case 'reopen':
        if ($listing['status'] !== 'done') {
            redirect($returnTo);
        }
        $status = needs_review($user) ? 'pending' : 'active';
        db()->prepare("UPDATE listings SET status = ?, reserved = 0, sold_to = NULL, updated_at = CURRENT_TIMESTAMP,
            availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL WHERE id = ?")->execute([$status, $id]);
        $logOrg($status === 'pending' ? 'reopened (waiting for review)' : 'reopened');
        flash('success', $status === 'pending' ? 'Sent for review. It will go live once an admin approves it.' : 'Listing is live again.');
        redirect($returnTo);
    case 'confirm_available':
        if (!in_array($listing['status'], ['active', 'stale'], true)) {
            redirect($returnTo);
        }
        if ($listing['status'] === 'stale') {
            $stmt = db()->prepare("UPDATE listings SET status = 'active', reserved = 0, updated_at = CURRENT_TIMESTAMP,
                availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL
                WHERE id = ? AND user_id = ? AND status = 'stale'");
        } else {
            $stmt = db()->prepare("UPDATE listings SET updated_at = CURRENT_TIMESTAMP,
                availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL
                WHERE id = ? AND user_id = ? AND status = 'active'");
        }
        $stmt->execute([$id, $sellerId]);
        if (!$stmt->rowCount()) {
            flash('error', 'That listing changed before availability could be confirmed. Please try again.');
            redirect($returnTo);
        }
        flash('success', $listing['status'] === 'stale'
            ? 'Availability confirmed. Your listing is visible again.'
            : 'Availability confirmed. Your listing remains visible.');
        redirect($returnTo);
    case 'delete':
        // A book out on loan stays until it's back (or sold), so the loan isn't lost.
        if (book_current_loan($id)) {
            flash('error', 'This book is out on loan. Mark it returned (or sold) before removing it.');
            redirect($returnTo);
        }
        // Undoable for a few minutes (the "Undo" bar on the next page), then cleaned up for good.
        if (remove_listing_with_undo($id)) {
            book_end_loans($id, 'removed');
            offer_undo_removal([$id]);
            $logOrg('deleted');
        }
        redirect($listingOrg ? 'organisation?id=' . (int) $listingOrg['id'] : 'my-listings');
    default:
        redirect($returnTo);
}
