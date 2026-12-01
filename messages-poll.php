<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

function messages_poll_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!is_post()) {
    messages_poll_json(['error' => 'Method not allowed.'], 405);
}

$csrf = $_POST['csrf'] ?? '';
if (!is_string($csrf) || !hash_equals(csrf_token(), $csrf)) {
    messages_poll_json(['error' => 'Your session expired. Please reload the page.'], 400);
}

$user = current_user();
if (!$user) {
    messages_poll_json(['error' => 'Please sign in again to check for messages.'], 401);
}
$me = (int) $user['id'];
$integer = static fn (string $key): int => is_scalar($_POST[$key] ?? null) ? max(0, (int) $_POST[$key]) : 0;
$listingId = $integer('listing');
$withId = $integer('with');

if ($listingId || $withId) {
    if (!$listingId || !$withId || $withId === $me) {
        messages_poll_json(['error' => 'That conversation could not be found.'], 404);
    }

    $stmt = db()->prepare('SELECT user_id, status, reserved FROM listings WHERE id = ?');
    $stmt->execute([$listingId]);
    $listing = $stmt->fetch();
    $ownerId = (int) ($listing['user_id'] ?? 0);
    $stmt = db()->prepare('SELECT id FROM users WHERE id = ?');
    $stmt->execute([$withId]);
    if (!$ownerId || !$stmt->fetchColumn() || ($ownerId !== $me && $ownerId !== $withId)) {
        messages_poll_json(['error' => 'That conversation could not be found.'], 404);
    }

    $after = $integer('after');
    db()->prepare(
        'UPDATE messages SET read_at = CURRENT_TIMESTAMP
         WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND id > ? AND read_at IS NULL'
    )->execute([$listingId, $withId, $me, $after]);

    $stmt = db()->prepare(
        'SELECT id, sender_id, body, risk_flags, created_at FROM messages
         WHERE listing_id = ? AND id > ?
           AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
         ORDER BY id LIMIT 100'
    );
    $stmt->execute([$listingId, $after, $me, $withId, $withId, $me]);
    $messages = array_map(static fn (array $message): array => [
        'id' => (int) $message['id'],
        'sender_id' => (int) $message['sender_id'],
        'body' => $message['body'],
        'warning' => (int) $message['sender_id'] !== $me ? message_risk_warning((string) $message['risk_flags']) : '',
        'time' => nice_date($message['created_at']),
    ], $stmt->fetchAll());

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

    messages_poll_json([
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

$stmt = db()->prepare(
    "SELECT t.listing_id, t.other_id, t.unread, m.id AS last_id, m.body, m.created_at, m.sender_id,
            l.title, l.status, l.reserved, l.user_id, u.display_name
     FROM (
         SELECT listing_id,
                CASE WHEN sender_id = :me1 THEN recipient_id ELSE sender_id END AS other_id,
                MAX(id) AS last_id,
                SUM(CASE WHEN recipient_id = :me2 AND read_at IS NULL THEN 1 ELSE 0 END) AS unread
         FROM messages
         WHERE sender_id = :me3 OR recipient_id = :me4
         GROUP BY listing_id, other_id
     ) t
     JOIN messages m ON m.id = t.last_id
     JOIN listings l ON l.id = t.listing_id
     JOIN users u ON u.id = t.other_id
     ORDER BY t.last_id DESC"
);
$stmt->execute([':me1' => $me, ':me2' => $me, ':me3' => $me, ':me4' => $me]);
$threads = array_map(static fn (array $thread): array => [
    'listing_id' => (int) $thread['listing_id'],
    'other_id' => (int) $thread['other_id'],
    'unread' => (int) $thread['unread'],
    'last_id' => (int) $thread['last_id'],
    'preview' => ((int) $thread['sender_id'] === $me ? 'You: ' : '') . mb_strimwidth($thread['body'], 0, 90, '…'),
    'created_at' => nice_date($thread['created_at']),
    'sender_id' => (int) $thread['sender_id'],
    'title' => $thread['title'],
    'status' => $thread['status'],
    'reserved' => (bool) $thread['reserved'],
    'user_id' => (int) $thread['user_id'],
    'display_name' => $thread['display_name'],
], $stmt->fetchAll());

messages_poll_json([
    'mode' => 'inbox',
    'threads' => $threads,
    'unread_count' => unread_count($me),
]);
