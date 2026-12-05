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
            $stmt = db()->prepare("UPDATE listings SET status = 'done', reserved = 0, updated_at = CURRENT_TIMESTAMP
                WHERE id IN ($placeholders) AND user_id = ? AND status = 'active'");
            $stmt->execute($owned);
            $n = $stmt->rowCount();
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
            $stmt = db()->prepare("SELECT id FROM listings WHERE id IN ($placeholders) AND user_id = ? AND status <> 'removed'");
            $stmt->execute($owned);
            $n = 0;
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $listingId) {
                delete_listing((int) $listingId);
                $n++;
            }
            flash($n ? 'success' : 'error', $n ? 'Removed ' . $plural($n, 'listing') . '. Existing message history is preserved.' : 'Those listings could not be found.');
            break;
        default:
            break;
    }
    redirect($back);
}

$stmt = db()->prepare('SELECT * FROM listings WHERE id = ? AND user_id = ?');
$stmt->execute([$id, $user['id']]);
$listing = $stmt->fetch();
if (!$listing) {
    flash('error', 'Listing not found.');
    redirect('my-listings');
}

$returnTo = 'listing?id=' . $id;
$withId = (int) ($_POST['with'] ?? 0);
if ($withId > 0 && $withId !== (int) $user['id']) {
    $threadStmt = db()->prepare(
        'SELECT 1 FROM messages WHERE listing_id = ?
         AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
         LIMIT 1'
    );
    $threadStmt->execute([$id, $user['id'], $withId, $withId, $user['id']]);
    if ($threadStmt->fetchColumn()) {
        $returnTo = "messages?listing=$id&with=$withId";
    }
}

switch ($action) {
    case 'reserve':
        if ($listing['status'] !== 'active') {
            redirect($returnTo);
        }
        db()->prepare("UPDATE listings SET reserved = 1, updated_at = CURRENT_TIMESTAMP,
            availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL
            WHERE id = ? AND status = 'active'")->execute([$id]);
        flash('success', 'Marked as reserved.');
        redirect($returnTo);
    case 'unreserve':
        if ($listing['status'] !== 'active') {
            redirect($returnTo);
        }
        db()->prepare("UPDATE listings SET reserved = 0, updated_at = CURRENT_TIMESTAMP,
            availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL
            WHERE id = ? AND status = 'active'")->execute([$id]);
        flash('success', 'Marked as available.');
        redirect($returnTo);
    case 'done':
        if ($listing['status'] !== 'active') {
            redirect($returnTo);
        }
        // Who it went to: one of the members who messaged about it (or nobody on the site).
        $buyerId = (int) ($_POST['sold_to'] ?? 0);
        $partners = array_column(listing_conversation_partners($id, (int) $user['id']), 'display_name', 'id');
        $buyerId = isset($partners[$buyerId]) ? $buyerId : null;
        $stmt = db()->prepare("UPDATE listings SET status = 'done', reserved = 0, sold_to = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'active'");
        $stmt->execute([$buyerId, $id]);
        if (!$stmt->rowCount()) {
            redirect($returnTo);
        }
        $told = announce_listing_sold($listing, $user, $buyerId, !empty($_POST['tell_others']));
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
        $stmt->execute([$id, $user['id']]);
        if (!$stmt->rowCount()) {
            flash('error', 'That listing changed before availability could be confirmed. Please try again.');
            redirect($returnTo);
        }
        flash('success', $listing['status'] === 'stale'
            ? 'Availability confirmed. Your listing is visible again.'
            : 'Availability confirmed. Your listing remains visible.');
        redirect($returnTo);
    case 'delete':
        delete_listing($id);
        flash('success', 'Listing removed. Existing message history is preserved.');
        redirect('my-listings');
    default:
        redirect($returnTo);
}
