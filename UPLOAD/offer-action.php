<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Offer actions from a conversation: make, accept, decline, counter, withdraw.
 * Every step is posted into the conversation as a message (see lib/listings/offer_lib.php).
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
$back = 'messages?listing=' . $listingId . '&with=' . $withId . '#latest'; // the offer cards are in the conversation

$stmt = db()->prepare('SELECT * FROM listings WHERE id = ?');
$stmt->execute([$listingId]);
$listing = $stmt->fetch();
$sellerId = $listing ? (int) $listing['user_id'] : 0;
if (!$listing || $withId === $me || ($sellerId !== $me && $sellerId !== $withId)) {
    flash('error', 'Offers are unavailable for this conversation.');
    redirect('messages');
}
$buyerId = $sellerId === $me ? $withId : $me;
$myRole = $sellerId === $me ? 'seller' : 'buyer';

$stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
$stmt->execute([$withId]);
$other = $stmt->fetch();
if (!$other || member_blocked_between($me, $withId)) {
    flash('error', 'Offers are unavailable in this conversation.');
    redirect($back);
}

/** Posts a line into the conversation (with an offer, shown as a card) and notifies the other person. */
$tell = function (string $text, ?int $offerId = null) use ($listingId, $me, $withId, $other, $user, $listing): void {
    send_message($listingId, $me, $withId, $text, $offerId);
    send_message_notification($other, $user, $listing);
};
$title = '“' . $listing['title'] . '”';

if ($action === 'make') {
    if ($myRole !== 'buyer') {
        flash('error', 'Only buyers can make offers.');
        redirect($back);
    }
    $reason = offer_unavailable_reason($listing, $me);
    $pence = parse_money(input($_POST, 'amount', 12));
    $problem = $reason !== '' ? $reason : offer_amount_problem($pence, $listing);
    if ($problem !== '') {
        flash('error', $problem);
        redirect($back);
    }
    $newOffer = create_offer($listing, $me, 'buyer', $pence);
    $tell("Offer: {$user['display_name']} offered " . money($pence) . " for {$title} (asking " . money((int) $listing['price_pence']) . ').', $newOffer);
    flash('success', 'Offer sent. ' . $other['display_name'] . ' can accept, decline or suggest another price.');
    redirect($back);
}

// Everything else answers or withdraws an existing pending offer in this conversation.
$offerId = (int) ($_POST['offer_id'] ?? 0);
$offer = null;
foreach (thread_offers($listingId, $buyerId) as $o) {
    if ((int) $o['id'] === $offerId) {
        $offer = $o;
    }
}
if (!$offer || $offer['status'] !== 'pending') {
    flash('error', 'That offer has already been answered, withdrawn or has expired.');
    redirect($back);
}
$iMadeIt = $offer['made_by'] === $myRole;
$amount = money((int) $offer['amount_pence']);

switch ($action) {
    case 'withdraw':
        if (!$iMadeIt) {
            break;
        }
        db()->prepare("UPDATE listing_offers SET status = 'withdrawn', responded_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'")
            ->execute([$offerId]);
        $tell("Offer withdrawn: the offer of {$amount} for {$title} was withdrawn.");
        flash('success', 'Offer withdrawn.');
        break;

    case 'decline':
        if ($iMadeIt) {
            break;
        }
        db()->prepare("UPDATE listing_offers SET status = 'declined', responded_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'")
            ->execute([$offerId]);
        $tell("Offer declined: the offer of {$amount} for {$title} was declined.");
        flash('success', 'Offer declined.');
        break;

    case 'counter':
        if ($iMadeIt) {
            break;
        }
        $pence = parse_money(input($_POST, 'amount', 12));
        $problem = offer_amount_problem($pence, $listing);
        if ($problem === '' && $pence === (int) $offer['amount_pence']) {
            $problem = 'That\'s the same as the current offer. Accept it instead, or choose a different price.';
        }
        if ($problem !== '') {
            flash('error', $problem);
            break;
        }
        db()->prepare("UPDATE listing_offers SET status = 'countered', responded_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'")
            ->execute([$offerId]);
        $newOffer = create_offer($listing, $buyerId, $myRole, $pence, $offerId);
        $tell("Counter-offer: {$user['display_name']} suggested " . money($pence) . " for {$title} instead of {$amount}.", $newOffer);
        flash('success', 'Counter-offer sent.');
        break;

    case 'accept':
        if ($iMadeIt) {
            break;
        }
        $pdo = db();
        $pdo->beginTransaction();
        // Lock the listing so two offers can't both be accepted at once.
        $stmt = $pdo->prepare('SELECT status, reserved FROM listings WHERE id = ? FOR UPDATE');
        $stmt->execute([$listingId]);
        $fresh = $stmt->fetch();
        if (!$fresh || $fresh['status'] !== 'active' || $fresh['reserved']) {
            $pdo->rollBack();
            flash('error', 'This item is no longer available, so the offer can\'t be accepted.');
            break;
        }
        $acceptStmt = $pdo->prepare("UPDATE listing_offers SET status = 'accepted', responded_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'");
        $acceptStmt->execute([$offerId]);
        if ($acceptStmt->rowCount() !== 1) {
            // Withdrawn or answered in the moment since this page loaded: don't reserve the item.
            $pdo->rollBack();
            flash('error', 'That offer has already been answered or withdrawn.');
            break;
        }
        // Held for the buyer until the end of the day they've agreed to meet (or a few days ahead); the seller can change it from Reserve.
        $heldUntil = reserve_default_until(reserve_meetup_starts($listingId, $sellerId)[$buyerId] ?? null);
        $pdo->prepare('UPDATE listings SET reserved = 1, reserved_for = ?, reserved_until = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$buyerId, $heldUntil, $listingId]);
        $stmt = $pdo->prepare("SELECT * FROM listing_offers WHERE listing_id = ? AND status = 'pending' AND buyer_id <> ?");
        $stmt->execute([$listingId, $buyerId]);
        $others = $stmt->fetchAll();
        $pdo->prepare("UPDATE listing_offers SET status = 'declined', responded_at = UTC_TIMESTAMP() WHERE listing_id = ? AND status = 'pending' AND buyer_id <> ?")
            ->execute([$listingId, $buyerId]);
        $pdo->commit();

        $tell("Offer accepted: {$amount} for {$title}. The item is now reserved until " . reservation_until_text($heldUntil) . '. Arrange where and when to meet with Meet up at the top of the conversation.');
        // Let other buyers with pending offers know.
        foreach ($others as $o) {
            send_message($listingId, $sellerId, (int) $o['buyer_id'],
                "Sorry, {$title} has been reserved for someone else, so your offer of " . money((int) $o['amount_pence']) . ' was declined.');
        }
        flash('success', 'Offer accepted, and the item is reserved for ' . ($myRole === 'seller' ? $other['display_name'] : 'you') . '.');
        break;
}
redirect($back);
