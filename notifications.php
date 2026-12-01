<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
$uid = (int) $user['id'];

if (is_post()) {
    verify_csrf();
    $action = input($_POST, 'action', 30);
    if ($action === 'mark_all_read') {
        db()->prepare('UPDATE notifications SET read_at = UTC_TIMESTAMP() WHERE user_id = ? AND read_at IS NULL')
            ->execute([$uid]);
        redirect('notifications');
    }
    if ($action === 'open') {
        $id = max(0, (int) ($_POST['id'] ?? 0));
        $stmt = db()->prepare('SELECT target_url FROM notifications WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $uid]);
        $target = $stmt->fetchColumn();
        if (!is_string($target) || !notification_target_is_safe($target)) {
            error_log('Euphoria Exchange: invalid notification target for notification ' . $id);
            flash('error', 'That notification is no longer available.');
            redirect('notifications');
        }
        db()->prepare('UPDATE notifications SET read_at = COALESCE(read_at, UTC_TIMESTAMP()) WHERE id = ? AND user_id = ?')
            ->execute([$id, $uid]);
        redirect($target);
    }
    http_response_code(400);
    exit('Unknown notification action.');
}

$stmt = db()->prepare(
    'SELECT id, type, title, body, created_at, read_at
     FROM notifications
     WHERE user_id = ?
     ORDER BY created_at DESC, id DESC
     LIMIT 50'
);
$stmt->execute([$uid]);
$notifications = $stmt->fetchAll();
$unread = unread_notification_count($uid);

render_header('Notifications');
?>
<section class="form-page">
    <div class="notification-header">
        <div>
            <h1>Notifications</h1>
            <p class="lede">Your recent messages, listing updates and account alerts.</p>
        </div>
        <?php if ($unread): ?>
            <form method="post" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="mark_all_read">
                <button type="submit" class="button small ghost">Mark all as read</button>
            </form>
        <?php endif; ?>
    </div>
    <?php if (!$notifications): ?>
        <p class="empty">No recent notifications.</p>
    <?php else: ?>
        <ol class="notification-list">
            <?php foreach ($notifications as $notification): $isUnread = $notification['read_at'] === null; ?>
                <li class="notification-item<?= $isUnread ? ' is-unread' : '' ?>">
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="open">
                        <input type="hidden" name="id" value="<?= (int) $notification['id'] ?>">
                        <button type="submit" class="notification-open">
                            <span class="notification-heading">
                                <strong><?= e($notification['title']) ?></strong>
                                <?php if ($isUnread): ?><span class="tag">New</span><?php endif; ?>
                            </span>
                            <span><?= e($notification['body']) ?></span>
                            <span class="meta"><?= e(nice_date($notification['created_at'])) ?></span>
                        </button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>
</section>
<?php render_footer();
