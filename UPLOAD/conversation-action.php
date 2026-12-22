<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Archives a conversation, or moves it back to the inbox, pins it to the top of the inbox, or
 * snoozes it until later (lib/community/conversation_lib.php).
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

// From the conversation list (pin, read/unread, bulk): back to the page it was on (only ever a Messages address).
$return = input($_POST, 'return', 120);
$return = preg_match('/^messages(\?[A-Za-z0-9=&_-]*)?$/', $return) ? $return : '';

// "Mark all as read": every unread message to this member, in every folder.
if ($action === 'read_all') {
    $stmt = db()->prepare('UPDATE messages SET read_at = UTC_TIMESTAMP() WHERE recipient_id = ? AND read_at IS NULL');
    $stmt->execute([$me]);
    flash('success', $stmt->rowCount() ? 'All caught up: everything is marked as read.' : 'Nothing was unread.');
    redirect($return !== '' ? $return : 'messages');
}

// Several conversations ticked in the list at once: mark them read, archive them, or move them back.
if (in_array($action, ['bulk_read', 'bulk_archive', 'bulk_unarchive'], true)) {
    $picked = selected_conversations($me, is_array($_POST['conv'] ?? null) ? $_POST['conv'] : []);
    if (!$picked) {
        flash('info', 'Tick the conversations first.');
        redirect($return !== '' ? $return : 'messages');
    }
    foreach ($picked as [$pickedListing, $pickedWith]) {
        match ($action) {
            'bulk_read' => mark_conversation_read($me, $pickedListing, $pickedWith),
            'bulk_archive' => set_conversation_archived($me, $pickedListing, $pickedWith, true),
            'bulk_unarchive' => set_conversation_archived($me, $pickedListing, $pickedWith, false),
        };
    }
    $n = count($picked);
    $them = $n === 1 ? '1 conversation' : "{$n} conversations";
    if ($action === 'bulk_archive') {
        flash_undo("Archived {$them}. A new message from either of you brings one back.", 'conversation-action',
            ['action' => 'bulk_unarchive', 'conv' => array_map(static fn (array $c): string => $c[0] . '-' . $c[1], $picked), 'return' => $return !== '' ? $return : 'messages']);
    } else {
        flash('success', $action === 'bulk_read' ? "Marked {$them} as read." : "Moved {$them} back to your inbox.");
    }
    redirect($return !== '' ? $return : 'messages');
}

$stmt = db()->prepare(
    'SELECT 1 FROM messages WHERE listing_id = ?
     AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?)) LIMIT 1'
);
$stmt->execute([$listingId, $me, $withId, $withId, $me]);
if ($withId === $me || !$stmt->fetchColumn() || !in_array($action, ['archive', 'unarchive', 'pin', 'unpin', 'unread', 'mute', 'unmute', 'snooze', 'unsnooze', 'read', 'note', 'note_clear'], true)) {
    flash('error', 'That conversation doesn\'t exist.');
    redirect('messages');
}

if ($action === 'read') {
    mark_conversation_read($me, $listingId, $withId);
    redirect($return !== '' ? $return : 'messages');
}
if ($action === 'note' || $action === 'note_clear') {
    // A private note: only this member ever sees it.
    $note = $action === 'note' ? input($_POST, 'note', CONVERSATION_NOTE_MAX) : '';
    set_conversation_note($me, $listingId, $withId, $note);
    flash('success', $note !== '' ? 'Note saved. Only you can see it.' : 'Note deleted.');
    redirect("messages?listing={$listingId}&with={$withId}");
}
if ($action === 'snooze') {
    $until = snooze_until(input($_POST, 'until', 20));
    if ($until === null) {
        flash('error', 'Choose when to bring it back.');
        redirect("messages?listing={$listingId}&with={$withId}");
    }
    set_conversation_snoozed($me, $listingId, $withId, $until);
    $when = (new DateTimeImmutable($until, new DateTimeZone('UTC')))->setTimezone(site_tz())->format('D j M, H:i');
    flash('success', "Snoozed until {$when}. It'll be back in your inbox as unread then, or sooner if a new message arrives.");
    redirect('messages');
}
if ($action === 'unsnooze') {
    set_conversation_snoozed($me, $listingId, $withId, null);
    flash('success', 'Back in your inbox.');
    redirect("messages?listing={$listingId}&with={$withId}");
}
if ($action === 'mute' || $action === 'unmute') {
    set_conversation_muted($me, $listingId, $withId, $action === 'mute');
    flash('success', $action === 'mute'
        ? 'Muted. New messages still arrive and show in the list, but there are no notifications and they don\'t add to your unread count.'
        : 'Unmuted. You\'ll get notifications for this conversation again.');
    redirect("messages?listing={$listingId}&with={$withId}");
}
if ($action === 'unread') {
    if (!mark_conversation_unread($me, $listingId, $withId)) {
        flash('info', 'There\'s nothing from them yet to mark as unread.');
        redirect($return !== '' ? $return : "messages?listing={$listingId}&with={$withId}");
    }
    if ($return !== '' && !str_contains($return, "listing={$listingId}&with={$withId}")) {
        redirect($return); // from the list: stay where you were
    }
    flash('success', 'Marked as unread. It\'s waiting in your inbox.');
    redirect('messages'); // not back to the conversation, which would mark it read again
}
if ($action === 'pin' || $action === 'unpin') {
    set_conversation_pinned($me, $listingId, $withId, $action === 'pin');
    flash('success', $action === 'pin' ? 'Pinned. It stays at the top of your inbox.' : 'Unpinned.');
    redirect($return !== '' ? $return : "messages?listing={$listingId}&with={$withId}");
}
set_conversation_archived($me, $listingId, $withId, $action === 'archive');
if ($action === 'archive') {
    flash_undo('Conversation archived. A new message from either of you brings it back.', 'conversation-action',
        ['action' => 'unarchive', 'listing_id' => $listingId, 'with_id' => $withId, 'return' => 'messages']);
    redirect('messages');
}
flash('success', 'Moved back to your inbox.');
redirect($return !== '' ? $return : "messages?listing={$listingId}&with={$withId}");
