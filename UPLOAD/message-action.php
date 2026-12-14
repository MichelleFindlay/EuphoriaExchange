<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Doing something with one message (lib/community/message_tools_lib.php):
 *   action=delete  delete a message you sent, within a few minutes (moderators can still see it)
 *   action=react   add, change or take away a reaction
 *   action=star    star or unstar a message, to find it again (private to the member)
 * app.js asks for JSON and updates the page; without JavaScript the form comes back to the conversation.
 */
$user = require_login();
if (!is_post()) {
    redirect('messages');
}
$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
if ($wantsJson) {
    verify_csrf_json();
} else {
    verify_csrf();
}
$me = (int) $user['id'];
$messageId = (int) ($_POST['message_id'] ?? 0);
$action = input($_POST, 'action', 10);
$message = message_for_member($me, $messageId);
$back = $message
    ? 'messages?listing=' . (int) $message['listing_id'] . '&with=' . ((int) $message['sender_id'] === $me ? (int) $message['recipient_id'] : (int) $message['sender_id'])
        . '#message-' . $messageId
    : 'messages';
$done = static function (bool $ok, string $problem) use ($wantsJson, $back, $me, $messageId): never {
    if ($wantsJson) {
        json_response($ok
            ? ['ok' => true, 'reactions' => message_reactions_json(message_reactions_for([$messageId]), $me)[$messageId] ?? []]
            : ['error' => $problem], $ok ? 200 : 400);
    }
    if (!$ok) {
        flash('error', $problem);
    }
    redirect($back);
};

if (!$message) {
    $done(false, 'That message could not be found.');
}
if ($action === 'delete') {
    $done(delete_own_message($me, $messageId),
        'Messages can only be deleted for ' . site_limit('message_delete_minutes') . ' minutes after sending them.');
}
if ($action === 'star') {
    $starred = toggle_message_star($me, $messageId);
    if ($wantsJson) {
        json_response(['ok' => true, 'starred' => $starred]);
    }
    redirect($back);
}
if ($action === 'react') {
    $done(toggle_message_reaction($me, $messageId, input($_POST, 'reaction', 10)), 'That reaction couldn\'t be added.');
}
$done(false, 'Unknown action.');
