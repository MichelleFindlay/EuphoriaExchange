<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * "Kit is typing…" in an open conversation (see lib/community/conversation_lib.php and app.js).
 *   action=start  this member is typing (sent every few seconds while they type; needs CSRF)
 *   action=check  is the other person typing, and what's the newest message in the conversation?
 *                 (asked every few seconds while the conversation is open and on screen; read-only).
 *                 When there's a message the page hasn't got, app.js fetches it from messages-poll.php
 *                 straight away, so new messages show within seconds rather than at the next 30-second check.
 * Typing is only shared by members who show their last seen time, and never between members
 * who've blocked each other.
 */
if (!is_post()) {
    json_response(['error' => 'Method not allowed.'], 405);
}
$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
if ($action === 'start') {
    verify_csrf_json();
}
$user = current_user();
if (!$user || !is_approved($user)) {
    json_response(['error' => 'Please sign in again.'], 401);
}
session_write_close(); // asked every few seconds: never make other pages wait for the session
$me = (int) $user['id'];
$listingId = is_scalar($_POST['listing'] ?? null) ? max(0, (int) $_POST['listing']) : 0;
$withId = is_scalar($_POST['with'] ?? null) ? max(0, (int) $_POST['with']) : 0;

// The same check as messages-poll.php: a real conversation between these two about this listing.
$stmt = db()->prepare('SELECT l.user_id FROM listings l JOIN users u ON u.id = ? WHERE l.id = ?');
$stmt->execute([$withId, $listingId]);
$ownerId = (int) $stmt->fetchColumn();
if (!$ownerId || $withId === $me || ($ownerId !== $me && $ownerId !== $withId) || !in_array($action, ['start', 'check'], true)) {
    json_response(['error' => 'That conversation could not be found.'], 404);
}

// The newest message either way (one sent from another device counts too). Cheap: messages_thread index.
$latest = db()->prepare(
    'SELECT COALESCE(MAX(id), 0) FROM messages
     WHERE listing_id = ? AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))'
);
$latest->execute([$listingId, $me, $withId, $withId, $me]);
$latestId = (int) $latest->fetchColumn();

if ($action === 'start') {
    // Only in a conversation that's already started: otherwise anyone could show as typing to any lister.
    // (Writing a first message is normal, so that isn't an error; there's just nobody to tell yet.)
    if ($latestId > 0 && !member_blocked_between($me, $withId)) {
        note_typing($user, $listingId, $withId);
    }
    json_response(['ok' => true]);
}
json_response(['typing' => other_is_typing($me, $listingId, $withId), 'latest' => $latestId]);
