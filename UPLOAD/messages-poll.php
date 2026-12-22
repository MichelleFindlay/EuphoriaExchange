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

    $stmt = db()->prepare('SELECT id, user_id, title, photo, price_pence, status, reserved, reserved_for, reserved_until FROM listings WHERE id = ?');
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
        'UPDATE messages SET read_at = CURRENT_TIMESTAMP, seen_at = COALESCE(seen_at, CURRENT_TIMESTAMP)
         WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND id > ? AND read_at IS NULL'
    )->execute([$listingId, $withId, $me, $after]);

    $stmt = db()->prepare(
        'SELECT id, sender_id, body, risk_flags, listing_refs, bundle_id, meetup_id, offer_id, proposal_id, created_at, deleted_at, hidden_at, reply_to_id FROM messages
         WHERE listing_id = ? AND id > ?
           AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
         ORDER BY id LIMIT 100'
    );
    $stmt->execute([$listingId, $after, $me, $withId, $withId, $me]);
    $rows = $stmt->fetchAll();
    $refs = message_refs_for($rows, $me);
    $photos = message_photos_for(array_column($rows, 'id'));
    $replyTargets = reply_targets_for($rows);
    $cards = meetup_cards_for($rows);
    $linkCards = message_link_cards_for($rows, $me, $listingId);
    // Offers, shown as cards (lib/listings/offer_lib.php): on new messages, and every card's latest
    // state, so one answered elsewhere updates on the page.
    $offerBuyerId = $ownerId === $me ? $withId : $me;
    $offersById = thread_offers_by_id($listingId, $offerBuyerId);
    $otherNameStmt = db()->prepare('SELECT display_name FROM users WHERE id = ?');
    $otherNameStmt->execute([$withId]);
    $offerView = ['listing' => $listing, 'role' => $offerBuyerId === $me ? 'buyer' : 'seller', 'with_id' => $withId,
                  'other_name' => (string) $otherNameStmt->fetchColumn(), 'blocked' => member_blocked_between($me, $withId), 'csrf' => csrf_field()];
    $offerCards = [];
    foreach ($offersById as $offerId => $offer) {
        $offerCards[(string) $offerId] = ['status' => (string) $offer['status'], 'html' => render_offer_card($offer, $offerView)];
    }
    // Meet-up suggestions, as cards too (render_proposal_card() in meetup_lib.php), answered in the chat.
    $threadProposals = thread_meetup_proposals($listingId, $me, $withId);
    $proposalCards = proposal_cards($threadProposals, ['me' => $me, 'listing_id' => $listingId, 'with_id' => $withId,
        'other_name' => $offerView['other_name'], 'blocked' => $offerView['blocked'], 'csrf' => $offerView['csrf']]);
    // A deleted message's text and photos never go to the two members (moderators still see them).
    $messages = array_map(static function (array $message) use ($me, $refs, $photos, $replyTargets, $cards, $offerCards, $proposalCards, $linkCards): array {
        $deleted = !empty($message['deleted_at']) || !empty($message['hidden_at']);
        $hasCard = !$deleted && array_key_exists((int) $message['id'], $cards);
        $card = $hasCard ? $cards[(int) $message['id']] : null;
        $target = $replyTargets[(int) ($message['reply_to_id'] ?? 0)] ?? null;
        return [
            'id' => (int) $message['id'],
            'sender_id' => (int) $message['sender_id'],
            // Listing links shown as cards aren't repeated in the text.
            'body' => $deleted ? '' : (isset($linkCards[(int) $message['id']])
                ? strip_listing_links((string) $message['body'], message_site_host(), array_map('intval', array_column($linkCards[(int) $message['id']], 'id')))
                : $message['body']),
            'deleted' => $deleted,
            'hidden' => !empty($message['hidden_at']),
            'warning' => !$deleted && (int) $message['sender_id'] !== $me ? message_risk_warning((string) $message['risk_flags']) : '',
            'time' => nice_date($message['created_at']),
            'refs' => $deleted ? ['bundle' => null, 'listings' => []] : ($refs[(int) $message['id']] ?? ['bundle' => null, 'listings' => []]),
            'photos' => $deleted ? [] : message_photos_json($photos[(int) $message['id']] ?? []),
            'reply' => $target && !$deleted ? ['id' => (int) $target['id'], 'mine' => (int) $target['sender_id'] === $me,
                'text' => !empty($target['deleted_at']) ? 'Message deleted' : mb_strimwidth(listing_link_preview(message_preview_text((string) $target['body'])), 0, 80, '…')] : null,
            'can_delete' => can_delete_message($message, $me),
            // An event or place shared as a card; sent on its own, only the card is shown.
            'meetup' => $hasCard ? meetup_card_json($card) : null,
            'card_only' => $hasCard && $card && $message['body'] === meetup_card_text($card),
            'link_cards_html' => $deleted ? '' : render_message_link_cards($linkCards[(int) $message['id']] ?? []),
            'offer_html' => !$deleted && isset($offerCards[(string) (int) ($message['offer_id'] ?? 0)]) ? $offerCards[(string) (int) $message['offer_id']]['html'] : '',
            'proposal_html' => !$deleted && isset($proposalCards[(string) (int) ($message['proposal_id'] ?? 0)]) ? $proposalCards[(string) (int) $message['proposal_id']]['html'] : '',
        ];
    }, $rows);

    // Changes to messages already on the page: reactions, deletions and "Seen" (read receipts are
    // only shown when both members have them switched on).
    $recentStmt = db()->prepare(
        'SELECT id, IFNULL(deleted_at, hidden_at) AS deleted_at, hidden_at FROM messages WHERE listing_id = ?
           AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
         ORDER BY id DESC LIMIT 100'
    );
    $recentStmt->execute([$listingId, $me, $withId, $withId, $me]);
    $recent = $recentStmt->fetchAll();
    $otherStmt = db()->prepare('SELECT read_receipts FROM users WHERE id = ?');
    $otherStmt->execute([$withId]);
    $changes = [
        'reactions' => feature_on('reactions') ? message_reactions_json(message_reactions_for(array_column($recent, 'id')), $me) : [],
        'reactions_on' => feature_on('reactions'),
        'deleted' => array_values(array_map('intval', array_column(array_filter($recent, static fn (array $r): bool => $r['deleted_at'] !== null), 'id'))),
        'hidden' => array_values(array_map('intval', array_column(array_filter($recent, static fn (array $r): bool => $r['hidden_at'] !== null), 'id'))),
        'seen_id' => read_receipts_shared($user, ['read_receipts' => (int) $otherStmt->fetchColumn()]) ? newest_seen_message($listingId, $me, $withId) : 0,
    ];

    $feedbackGiven = feedback_given_for($me, array_column($threadProposals, 'id'));
    $proposals = array_map(static fn (array $proposal): array => [
        'id' => (int) $proposal['id'],
        'proposer_id' => (int) $proposal['proposer_id'],
        'proposer_name' => $proposal['proposer_name'],
        'recipient_id' => (int) $proposal['recipient_id'],
        'starts_at' => is_dropoff($proposal) ? dropoff_by_label((string) $proposal['starts_at']) : meetup_proposal_when($proposal['starts_at']),
        'location' => is_dropoff($proposal) ? $proposal['meetup_name'] . ', ' . $proposal['location'] : $proposal['location'],
        'dropoff' => is_dropoff($proposal),
        'meetup_name' => $proposal['meetup_name'],
        'note' => $proposal['note'],
        'status' => $proposal['status'],
        'proposer_completed' => $proposal['proposer_completed_at'] !== null,
        'recipient_completed' => $proposal['recipient_completed_at'] !== null,
        'can_give_feedback' => can_give_feedback($proposal, $me, $feedbackGiven),
        'feedback_given' => in_array((int) $proposal['id'], $feedbackGiven, true),
        'has_card' => !empty($proposal['has_card']), // answered on its card in the chat
    ], $threadProposals);

    json_response([
        'mode' => 'thread',
        'item_status' => [
            'status' => $listing['status'],
            'reserved' => (bool) $listing['reserved'],
            'reserved_text' => reservation_notice($listing, $me),
        ],
        'messages' => $messages,
        'changes' => $changes,
        'proposals' => $proposals,
        'offers_snapshot' => offers_snapshot($listingId, (int) $listing['user_id'] === $me ? $withId : $me),
        'offer_cards' => (object) $offerCards,
        'proposal_cards' => (object) $proposalCards,
        'unread_count' => unread_count($me),
    ]);
}

// The inbox, or the archive when the page is showing it (see lib/community/conversation_lib.php).
$view = is_string($_POST['view'] ?? null) ? $_POST['view'] : '';
$archivedView = $view === 'archived';
$threads = array_map(static fn (array $thread): array => [
    'listing_id' => (int) $thread['listing_id'],
    'other_id' => (int) $thread['other_id'],
    'unread' => (int) $thread['unread'],
    'last_id' => (int) $thread['last_id'],
    'preview' => inbox_preview($thread, $me),
    'created_at' => nice_date($thread['created_at']),
    'sender_id' => (int) $thread['sender_id'],
    'title' => $thread['title'],
    'status' => $thread['status'],
    'reserved' => (bool) $thread['reserved'],
    'user_id' => (int) $thread['user_id'],
    'display_name' => $thread['display_name'],
    'pinned' => !empty($thread['pinned_at']),
    'muted' => !empty($thread['muted']),
    'photo' => (string) photo_thumb_url($thread['photo'] ?? null), // '' when it can't be shown to this member
], filter_inbox_threads(sort_inbox_threads($view === 'snoozed' ? snoozed_threads_for_user($me) : message_threads_for_user($me, $archivedView), inbox_sort()),
    inbox_filter(), $me)); // the order and filter the page shows

json_response([
    'mode' => 'inbox',
    'threads' => $threads,
    'unread_count' => unread_count($me),
]);
