<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
if (!is_post()) {
    redirect('messages');
}
verify_csrf();

$me = (int) $user['id'];
$targetId = (int) ($_POST['user_id'] ?? 0);
$action = input($_POST, 'action', 20);
$back = safe_next(input($_POST, 'return', 500));

if ($targetId < 1 || $targetId === $me) {
    flash('error', 'That member could not be found.');
    redirect($back);
}
$stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
$stmt->execute([$targetId]);
$target = $stmt->fetch();
if (!$target) {
    flash('error', 'That member could not be found.');
    redirect($back);
}

if ($action === 'block') {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT IGNORE INTO member_blocks (blocker_id, blocked_id) VALUES (?, ?)')
            ->execute([$me, $targetId]);
        $pdo->prepare(
            'DELETE FROM member_follows
             WHERE (follower_id = ? AND followed_id = ?) OR (follower_id = ? AND followed_id = ?)'
        )->execute([$me, $targetId, $targetId, $me]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
    flash('success', 'Member blocked. You will no longer see each other’s listings or send messages, and any follow between you has been removed.');
} elseif ($action === 'unblock') {
    db()->prepare('DELETE FROM member_blocks WHERE blocker_id = ? AND blocked_id = ?')
        ->execute([$me, $targetId]);
    flash('success', 'Member unblocked.');
} elseif ($action === 'follow') {
    if ($target['is_banned'] || !is_approved($target) || member_blocked_between($me, $targetId)) {
        flash('error', 'You can’t follow that member.');
        redirect($back);
    }
    db()->prepare('INSERT IGNORE INTO member_follows (follower_id, followed_id) VALUES (?, ?)')
        ->execute([$me, $targetId]);
    flash('success', 'You are now following ' . $target['display_name'] . '.');
} elseif ($action === 'unfollow') {
    db()->prepare('DELETE FROM member_follows WHERE follower_id = ? AND followed_id = ?')
        ->execute([$me, $targetId]);
    flash('success', 'You are no longer following ' . $target['display_name'] . '.');
} else {
    flash('error', 'That action is not available.');
}
redirect($back);
