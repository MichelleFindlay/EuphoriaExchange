<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Actions on a wanted post: offer a listing, or (for the poster) mark found,
 * close, reopen or delete. Admins can remove posts.
 */
$user = require_login();
if (!wanted_enabled()) {
    wanted_unavailable();
}
if (!is_post()) {
    redirect('wanted');
}
verify_csrf();

$uid = (int) $user['id'];
$id = (int) ($_POST['id'] ?? 0);
$action = input($_POST, 'action', 20);
$w = find_wanted($id);
if (!$w) {
    flash('error', 'That wanted post no longer exists.');
    redirect('wanted');
}
$back = 'wanted?id=' . $id;
$isOwner = (int) $w['user_id'] === $uid;

if ($action === 'offer') {
    $problem = offer_for_wanted($id, (int) ($_POST['listing_id'] ?? 0), $user);
    flash($problem === '' ? 'success' : 'error', $problem === ''
        ? 'Offered. ' . $w['display_name'] . ' has been told and can message you about your listing.'
        : $problem);
    redirect($back);
}

if ($action === 'remove' && is_admin($user)) {
    db()->prepare("UPDATE wanted_posts SET status = 'removed', updated_at = UTC_TIMESTAMP() WHERE id = ?")->execute([$id]);
    flash('success', 'Wanted post removed.');
    redirect('wanted');
}

if (!$isOwner) {
    flash('error', 'Only the person who posted it can change this wanted post.');
    redirect($back);
}

switch ($action) {
    case 'found':
    case 'close':
        db()->prepare('UPDATE wanted_posts SET status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND user_id = ?')
            ->execute([$action === 'found' ? 'found' : 'closed', $id, $uid]);
        flash('success', $action === 'found' ? 'Marked as found. Great news!' : 'Wanted post closed.');
        break;
    case 'reopen':
        if ($w['status'] === 'removed') {
            break;
        }
        $stmt = db()->prepare("SELECT COUNT(*) FROM wanted_posts WHERE user_id = ? AND status = 'open'");
        $stmt->execute([$uid]);
        if ((int) $stmt->fetchColumn() >= WANTED_MAX_OPEN) {
            flash('error', 'You already have ' . WANTED_MAX_OPEN . ' open wanted posts.');
            break;
        }
        // Reopening starts the clock again, and clears a "needed by" date that has passed.
        db()->prepare("UPDATE wanted_posts SET status = 'open', created_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP(),
                       needed_by = IF(needed_by < CURDATE(), NULL, needed_by) WHERE id = ? AND user_id = ?")
            ->execute([$id, $uid]);
        flash('success', 'Wanted post reopened.');
        break;
    case 'delete':
        db()->prepare('DELETE FROM wanted_posts WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        flash('success', 'Wanted post deleted.');
        redirect('wanted');
}
redirect($back);
