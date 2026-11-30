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
        db()->prepare("UPDATE listings SET status = 'done', reserved = 0, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'active'")->execute([$id]);
        flash('success', 'Marked as sold.');
        redirect($returnTo);
    case 'reopen':
        if ($listing['status'] !== 'done') {
            redirect($returnTo);
        }
        $status = needs_review($user) ? 'pending' : 'active';
        db()->prepare("UPDATE listings SET status = ?, reserved = 0, updated_at = CURRENT_TIMESTAMP,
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
