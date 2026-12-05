<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

if (!is_post()) {
    json_response(['error' => 'Method not allowed.'], 405);
}
verify_csrf_json();

$user = current_user();
if (!$user) {
    json_response(['error' => 'Please sign in again to check for messages.'], 401);
}
// Same rule as messages.php: accounts waiting for approval (or refused) can't use messages.
if (!is_approved($user)) {
    json_response(['error' => 'Messages are available once your account is ready.', 'redirect' => 'account-status'], 403);
}
$me = (int) $user['id'];
// Read-only from here: release the session lock so this background check (every 30 seconds)
// never makes a page the member opens at the same moment wait.
session_write_close();
$integer = static fn (string $key): int => is_scalar($_POST[$key] ?? null) ? max(0, (int) $_POST[$key]) : 0;
$listingId = $integer('listing');
$withId = $integer('with');

if ($listingId || $withId) {
    if (!$listingId || !$withId || $withId === $me) {
        json_response(['error' => 'That conversation could not be found.'], 404);
    }

    $stmt = db()->prepare('SELECT user_id, status, reserved FROM listings WHERE id = ?');
    $stmt->execute([$listingId]);
    $listing = $stmt->fetch();
    $ownerId = (int) ($listing['user_id'] ?? 0);
    $stmt = db()->prepare('SELECT id FROM users WHERE id = ?');
    $stmt->execute([$withId]);
    if (!$ownerId || !$stmt->fetchColumn() || ($ownerId !== $me && $ownerId !== $withId)) {
        json_response(['error' => 'That conversation could not be found.'], 404);
    }

    $after = $integer('after');
    db()->prepare(
        'UPDATE messages SET read_at = CURRENT_TIMESTAMP
         WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND id > ? AND read_at IS NULL'
    )->execute([$listingId, $withId, $me, $after]);

    $stmt = db()->prepare(
        'SELECT id, sender_id, body, risk_flags, listing_refs, bundle_id, created_at FROM messages
         WHERE listing_id = ? AND id > ?
           AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
         ORDER BY id LIMIT 100'
    );
    $stmt->execute([$listingId, $after, $me, $withId, $withId, $me]);
    $rows = $stmt->fetchAll();
    $refs = message_refs_for($rows, $me);
    $photos = message_photos_for(array_column($rows, 'id'));
    $messages = array_map(static fn (array $message): array => [
        'id' => (int) $message['id'],
        'sender_id' => (int) $message['sender_id'],
        'body' => $message['body'],
        'warning' => (int) $message['sender_id'] !== $me ? message_risk_warning((string) $message['risk_flags']) : '',
        'time' => nice_date($message['created_at']),
        'refs' => $refs[(int) $message['id']] ?? ['bundle' => null, 'listings' => []],
        'photos' => message_photos_json($photos[(int) $message['id']] ?? []),
    ], $rows);

    $threadProposals = thread_meetup_proposals($listingId, $me, $withId);
    $feedbackGiven = feedback_given_for($me, array_column($threadProposals, 'id'));
    $proposals = array_map(static fn (array $proposal): array => [
        'id' => (int) $proposal['id'],
        'proposer_id' => (int) $proposal['proposer_id'],
        'proposer_name' => $proposal['proposer_name'],
        'recipient_id' => (int) $proposal['recipient_id'],
        'starts_at' => meetup_proposal_when($proposal['starts_at']),
        'location' => $proposal['location'],
        'meetup_name' => $proposal['meetup_name'],
        'note' => $proposal['note'],
        'status' => $proposal['status'],
        'proposer_completed' => $proposal['proposer_completed_at'] !== null,
        'recipient_completed' => $proposal['recipient_completed_at'] !== null,
        'can_give_feedback' => can_give_feedback($proposal, $me, $feedbackGiven),
        'feedback_given' => in_array((int) $proposal['id'], $feedbackGiven, true),
    ], $threadProposals);

    json_response([
        'mode' => 'thread',
        'item_status' => [
            'status' => $listing['status'],
            'reserved' => (bool) $listing['reserved'],
        ],
        'messages' => $messages,
        'proposals' => $proposals,
        'offers_snapshot' => offers_snapshot($listingId, (int) $listing['user_id'] === $me ? $withId : $me),
        'unread_count' => unread_count($me),
    ]);
}

// The inbox, or the archive when the page is showing it (see lib/community/conversation_lib.php).
$archivedView = is_string($_POST['view'] ?? null) && $_POST['view'] === 'archived';
$threads = array_map(static fn (array $thread): array => [
    'listing_id' => (int) $thread['listing_id'],
    'other_id' => (int) $thread['other_id'],
    'unread' => (int) $thread['unread'],
    'last_id' => (int) $thread['last_id'],
    'preview' => ((int) $thread['sender_id'] === $me ? 'You: ' : '') . mb_strimwidth(message_preview_text((string) $thread['body']), 0, 90, '…'),
    'created_at' => nice_date($thread['created_at']),
    'sender_id' => (int) $thread['sender_id'],
    'title' => $thread['title'],
    'status' => $thread['status'],
    'reserved' => (bool) $thread['reserved'],
    'user_id' => (int) $thread['user_id'],
    'display_name' => $thread['display_name'],
], message_threads_for_user($me, $archivedView));

json_response([
    'mode' => 'inbox',
    'threads' => $threads,
    'unread_count' => unread_count($me),
]);
