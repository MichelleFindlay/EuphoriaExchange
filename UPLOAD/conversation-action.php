<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Archives a conversation, or moves it back to the inbox, or pins it to the top of the inbox
 * (lib/community/conversation_lib.php).
 * Only changes this member's own view.
 */
$user = require_login();
if (!is_post()) {
    redirect('messages');
}
verify_csrf();
$me = (int) $user['id'];
$listingId = (int) ($_POST['listing_id'] ?? 0);
$withId = (int) ($_POST['with_id'] ?? 0);
$action = input($_POST, 'action', 20);

$stmt = db()->prepare(
    'SELECT 1 FROM messages WHERE listing_id = ?
     AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?)) LIMIT 1'
);
$stmt->execute([$listingId, $me, $withId, $withId, $me]);
if ($withId === $me || !$stmt->fetchColumn() || !in_array($action, ['archive', 'unarchive', 'pin', 'unpin', 'unread', 'mute', 'unmute'], true)) {
    flash('error', 'That conversation doesn\'t exist.');
    redirect('messages');
}

if ($action === 'mute' || $action === 'unmute') {
    set_conversation_muted($me, $listingId, $withId, $action === 'mute');
    flash('success', $action === 'mute'
        ? 'Muted. You won\'t get notifications for this conversation, but new messages still show as unread.'
        : 'Unmuted. You\'ll get notifications for this conversation again.');
    redirect("messages?listing={$listingId}&with={$withId}");
}
if ($action === 'unread') {
    if (!mark_conversation_unread($me, $listingId, $withId)) {
        flash('info', 'There\'s nothing from them yet to mark as unread.');
        redirect("messages?listing={$listingId}&with={$withId}");
    }
    flash('success', 'Marked as unread. It\'s waiting in your inbox.');
    redirect('messages'); // not back to the conversation, which would mark it read again
}
if ($action === 'pin' || $action === 'unpin') {
    set_conversation_pinned($me, $listingId, $withId, $action === 'pin');
    flash('success', $action === 'pin' ? 'Pinned. It stays at the top of your inbox.' : 'Unpinned.');
    redirect("messages?listing={$listingId}&with={$withId}");
}
set_conversation_archived($me, $listingId, $withId, $action === 'archive');
if ($action === 'archive') {
    flash('success', 'Conversation archived. It will come back to your inbox if either of you sends a new message.');
    redirect('messages');
}
flash('success', 'Moved back to your inbox.');
redirect("messages?listing={$listingId}&with={$withId}");
