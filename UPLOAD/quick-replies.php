<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * A member's own quick replies (lib/community/conversation_lib.php): a few messages they send
 * often, shown first among the quick replies under every message box. Private to them.
 */
$user = require_login();
if (!is_approved($user)) {
    redirect('account-status');
}
$me = (int) $user['id'];
$back = is_string($_GET['back'] ?? null) && preg_match('/^messages\?listing=\d+&with=\d+$/', $_GET['back']) ? $_GET['back'] : '';

if (is_post()) {
    verify_csrf();
    $action = input($_POST, 'action', 10);
    $mine = my_quick_replies($me);
    if ($action === 'add') {
        $text = trim((string) preg_replace('/\s+/u', ' ', input($_POST, 'body', MY_QUICK_REPLY_LENGTH)));
        if ($text === '') {
            flash('error', 'Write the reply first.');
        } elseif (count($mine) >= MY_QUICK_REPLIES_MAX) {
            flash('error', 'You can keep up to ' . MY_QUICK_REPLIES_MAX . ' of your own. Remove one to add another.');
        } elseif (in_array($text, $mine, true)) {
            flash('info', 'You already have that one.');
        } else {
            db()->prepare('INSERT INTO member_quick_replies (user_id, body) VALUES (?, ?)')->execute([$me, $text]);
            flash('success', 'Added. It\'s first in your quick replies.');
        }
    } elseif ($action === 'remove') {
        db()->prepare('DELETE FROM member_quick_replies WHERE id = ? AND user_id = ?')->execute([(int) ($_POST['id'] ?? 0), $me]);
        flash('success', 'Removed.');
    }
    redirect('quick-replies' . ($back !== '' ? '?back=' . rawurlencode($back) : ''));
}

$mine = my_quick_replies($me);
render_header('Your quick replies');
?>
<section class="form-page quick-replies-page">
    <h1>Your quick replies</h1>
    <p class="hint">Messages you send often, such as “Still available, I can meet at the swap shop on Saturday”.
        They're shown first under the message box: tap one to put it in the box, check it, then send. Only you see them.</p>
    <?php if ($mine): ?>
        <ul class="my-quick-replies">
            <?php foreach ($mine as $id => $text): ?>
                <li>
                    <span class="my-quick-reply-text"><?= e($text) ?></span>
                    <form method="post" class="inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $id ?>">
                        <button class="button small ghost" name="action" value="remove">Remove<span class="sr-only"> “<?= e($text) ?>”</span></button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php else: ?>
        <p>You haven't added any yet.</p>
    <?php endif; ?>
    <?php if (count($mine) < MY_QUICK_REPLIES_MAX): ?>
        <form method="post" class="my-quick-reply-add">
            <?= csrf_field() ?>
            <label for="quick-reply-body">New quick reply <span class="hint">up to <?= MY_QUICK_REPLY_LENGTH ?> characters</span></label>
            <textarea id="quick-reply-body" name="body" rows="2" maxlength="<?= MY_QUICK_REPLY_LENGTH ?>" required
                      placeholder="e.g. Still available, I can meet at the swap shop on Saturday"></textarea>
            <button class="button" name="action" value="add">Add</button>
        </form>
    <?php else: ?>
        <p class="hint">That's the most you can keep (<?= MY_QUICK_REPLIES_MAX ?>). Remove one to add another.</p>
    <?php endif; ?>
    <p><a href="<?= e($back !== '' ? $back . '#reply-box' : 'messages') ?>">&larr; Back to <?= $back !== '' ? 'the conversation' : 'your messages' ?></a></p>
</section>
<?php
render_footer();
