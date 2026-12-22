<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Notifications. The bell in the header opens a dropdown that asks this page for the latest
 * ones (?format=json) when it's opened. This page is the full list, and works without
 * JavaScript.
 */
$wantsJson = ($_GET['format'] ?? '') === 'json' || ($_POST['ajax'] ?? '') === '1';
$user = current_user();
if ($wantsJson && ($user === null || !is_approved($user))) {
    json_response(['error' => 'Please sign in again to see notifications.'], 401);
}
$user = require_login();
$uid = (int) $user['id'];
if ((int) ($user['quiet_held'] ?? 0) > 0) {
    quiet_held_seen($uid); // they're looking: no need to sum up what was held in quiet hours
}
if ($wantsJson) {
    session_write_close(); // the dropdown's requests don't change the session, so don't hold it up
}

if (is_post()) {
    $wantsJson ? verify_csrf_json() : verify_csrf();
    $action = input($_POST, 'action', 30);
    if ($action === 'mark_all_read') {
        db()->prepare('UPDATE notifications SET read_at = UTC_TIMESTAMP() WHERE user_id = ? AND read_at IS NULL')
            ->execute([$uid]);
        if ($wantsJson) {
            json_response(['ok' => true, 'unread' => 0]);
        }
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
     LIMIT ' . ($wantsJson ? NOTIFICATION_DROPDOWN_LIMIT : 50)
);
$stmt->execute([$uid]);
$notifications = $stmt->fetchAll();
$unread = unread_notification_count($uid);

// The header dropdown: the latest few, opened through the same "open" action as this page.
if ($wantsJson) {
    json_response([
        'unread' => $unread,
        'notifications' => array_map(static fn (array $n): array => [
            'id' => (int) $n['id'],
            'title' => $n['title'],
            'body' => $n['body'],
            'time' => nice_date($n['created_at']),
            'unread' => $n['read_at'] === null,
            'icon' => notification_icon_parts((string) $n['type']), // [colour group, SVG path]
        ], $notifications),
    ]);
}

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
        <div class="empty"><?= site_cat('', '{Cat} hasn\'t heard a thing.') ?><p>No recent notifications.</p></div>
    <?php else: ?>
        <ol class="notification-list">
            <?php foreach ($notifications as $notification): $isUnread = $notification['read_at'] === null; ?>
                <li class="notification-item<?= $isUnread ? ' is-unread' : '' ?>">
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="open">
                        <input type="hidden" name="id" value="<?= (int) $notification['id'] ?>">
                        <button type="submit" class="notification-open">
                            <?= notification_icon((string) $notification['type']) ?>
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
