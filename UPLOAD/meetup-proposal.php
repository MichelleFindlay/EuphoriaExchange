<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
if (!is_post()) {
    redirect('messages');
}
verify_csrf();

$me = (int) $user['id'];
$listingId = (int) ($_POST['listing_id'] ?? 0);
$withId = (int) ($_POST['with_id'] ?? 0);
$action = input($_POST, 'action', 20);
$back = 'messages?listing=' . $listingId . '&with=' . $withId . '#meetup-proposals';
// Answered from its card in the conversation: back to that card, not the meet-up plans.
if (!empty($_POST['from_card']) && ($cardProposal = (int) ($_POST['proposal_id'] ?? 0)) > 0) {
    $back = 'messages?listing=' . $listingId . '&with=' . $withId . '#proposal-' . $cardProposal;
}

$stmt = db()->prepare('SELECT id, user_id, title, show_area FROM listings WHERE id = ?');
$stmt->execute([$listingId]);
$listing = $stmt->fetch();
$stmt = db()->prepare('SELECT id FROM users WHERE id = ? AND is_system <> ?'); // not with an organisation's account (no one there to answer a card)
$stmt->execute([$withId, ORGANISATION_ACCOUNT_SYSTEM]);
if (!$listing || !$stmt->fetchColumn() || $withId === $me
    || ((int) $listing['user_id'] !== $me && (int) $listing['user_id'] !== $withId)) {
    flash('error', 'Meet-up coordination is unavailable for this conversation.');
    redirect('messages');
}

$threadStmt = db()->prepare(
    'SELECT 1 FROM messages WHERE listing_id = ?
     AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?)) LIMIT 1'
);
$threadStmt->execute([$listingId, $me, $withId, $withId, $me]);
if (!$threadStmt->fetchColumn()) {
    flash('error', 'Send a message before proposing a meet-up.');
    redirect($back);
}

$proposalId = (int) ($_POST['proposal_id'] ?? 0);
if ($action === 'propose') {
    if (member_blocked_between($me, $withId)) {
        flash('error', 'Meet-up coordination is unavailable for this conversation.');
        redirect($back);
    }
    $note = input($_POST, 'note', 500);
    $meetupId = max(0, (int) ($_POST['meetup_id'] ?? 0));
    $meetupName = '';
    $date = null;
    $location = '';
    if ($meetupId) {
        foreach (proposal_meetup_options() as $meetup) {
            if ((int) $meetup['id'] === $meetupId) {
                $date = $meetup['proposal_starts_at'];
                $location = $meetup['location'];
                $meetupName = $meetup['name'];
                break;
            }
        }
        if (!$date) {
            flash('error', 'That event is no longer available to propose. Choose another event or suggest a public place.');
            redirect($back);
        }
    } else {
        // Only if the seller is happy to meet somewhere other than an organised event (or is the one proposing).
        if ((int) $listing['user_id'] !== $me && empty($listing['show_area'])) {
            flash('error', 'The seller meets at organised events and places only. Please choose one of the site\'s events.');
            redirect($back);
        }
        $rawWhen = input($_POST, 'starts_at', 16);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $rawWhen, site_tz());
        $dateErrors = DateTimeImmutable::getLastErrors();
        if (!$date || ($dateErrors && ($dateErrors['warning_count'] || $dateErrors['error_count']))
            || $date <= new DateTimeImmutable('now', site_tz())
            || $date > new DateTimeImmutable('+1 year', site_tz())) {
            flash('error', 'Choose a future date and time within the next year.');
            redirect($back);
        }
        $location = input($_POST, 'location', 200);
    }
    if ($location === '') {
        flash('error', 'Add a public meeting place.');
        redirect($back);
    }
    $recipientId = $withId;
    db()->prepare(
        "INSERT INTO meetup_proposals (listing_id, proposer_id, recipient_id, meetup_id, meetup_name, starts_at, location, note)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    )->execute([
        $listingId,
        $me,
        $recipientId,
        $meetupId ?: null,
        $meetupName,
        $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        $location,
        $note,
    ]);
    $newProposalId = (int) db()->lastInsertId();
    $placeDescription = $meetupName !== ''
        ? "at the official site event \"{$meetupName}\" ({$location})"
        : "at {$location}";
    $body = "{$user['display_name']} proposed meeting for " . $date->format('D j M Y, H:i')
        . " {$placeDescription} about \"{$listing['title']}\". Accept or decline it in this conversation.";
    if ($note !== '') {
        $body .= "\n\nNote: {$note}";
    }
    // Shown in the conversation as a card with Accept and Decline (render_proposal_card()).
    send_message($listingId, $me, $recipientId, $body, null, $newProposalId);
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$recipientId]);
    if ($recipient = $stmt->fetch()) {
        send_message_notification($recipient, $user, $listing);
    }
    flash('success', 'Meet-up proposal sent.');
    redirect($back);
}

// "This swap went well": positive-only feedback, no text (see lib/members/trust_lib.php).
if ($action === 'went_well') {
    $stmt = db()->prepare('SELECT * FROM meetup_proposals WHERE id = ? AND listing_id = ?');
    $stmt->execute([$proposalId, $listingId]);
    $proposal = $stmt->fetch();
    if (!$proposal || member_blocked_between($me, $withId)
        || !can_give_feedback($proposal, $me, feedback_given_for($me, [$proposalId]))) {
        flash('error', 'You can say a swap went well after you\'ve confirmed the meet-up complete.');
        redirect($back);
    }
    $otherId = (int) $proposal['proposer_id'] === $me ? (int) $proposal['recipient_id'] : (int) $proposal['proposer_id'];
    db()->prepare('INSERT IGNORE INTO swap_feedback (proposal_id, from_user_id, to_user_id) VALUES (?, ?, ?)')
        ->execute([$proposalId, $me, $otherId]);
    flash('success', $proposal['status'] === 'completed'
        ? 'Thank you! It\'s been added to their good swaps.'
        : 'Thank you! It will count towards their good swaps once you\'ve both confirmed the meet-up.');
    redirect($back);
}

$pdo = db();
$pdo->beginTransaction();
$stmt = $pdo->prepare('SELECT * FROM meetup_proposals WHERE id = ? AND listing_id = ? FOR UPDATE');
$stmt->execute([$proposalId, $listingId]);
$proposal = $stmt->fetch();
if (!$proposal || !in_array($me, [(int) $proposal['proposer_id'], (int) $proposal['recipient_id']], true)) {
    $pdo->rollBack();
    flash('error', 'That meet-up proposal is no longer available.');
    redirect($back);
}
if (member_blocked_between($me, $withId) && $action !== 'cancel') {
    $pdo->rollBack();
    flash('error', 'Meet-up coordination is unavailable for this conversation.');
    redirect($back);
}

$status = $proposal['status'];
if ($action === 'accept' || $action === 'decline') {
    if ($proposal['status'] !== 'pending' || (int) $proposal['recipient_id'] !== $me) {
        $pdo->rollBack();
        flash('error', 'Only the recipient can accept or decline a pending proposal.');
        redirect($back);
    }
    $status = $action === 'accept' ? 'accepted' : 'declined';
    $pdo->prepare('UPDATE meetup_proposals SET status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')
        ->execute([$status, $proposalId]);
    if ($status === 'accepted') {
        // Held for one of them? Then it stays held until the end of the day they're meeting.
        reservation_stretch_to_meetup((int) $proposal['listing_id'], (int) $proposal['proposer_id'], (int) $proposal['recipient_id'], (string) $proposal['starts_at']);
    }
} elseif ($action === 'cancel') {
    if (!in_array($proposal['status'], ['pending', 'accepted'], true)) {
        $pdo->rollBack();
        flash('error', 'That plan can no longer be cancelled.');
        redirect($back);
    }
    $status = 'cancelled';
    $pdo->prepare('UPDATE meetup_proposals SET status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')
        ->execute([$status, $proposalId]);
} elseif ($action === 'checkin_missed' || ($action === 'checkin_ok' && $proposal['status'] === 'completed')) {
    // The private "did it go OK?" check-in (lib/community/checkin_lib.php). The other member isn't told.
    $pdo->commit();
    if (!checkin_due($proposal, $me)) {
        flash('info', 'Thanks, we already have your answer for this meet-up.');
        redirect($back);
    }
    record_checkin($proposalId, $me, $action === 'checkin_ok' ? 'ok' : 'missed');
    flash('success', $action === 'checkin_ok'
        ? 'Thanks for letting us know. Glad it went well.'
        : 'Thanks for letting us know. You can suggest another time below, or cancel the plan. If something felt wrong, please report it.');
    redirect($action === 'checkin_ok' ? 'messages?listing=' . $listingId . '&with=' . $withId : $back);
} elseif ($action === 'complete' || $action === 'checkin_ok') {
    if ($action === 'checkin_ok') {
        if (!checkin_due($proposal, $me)) {
            $pdo->rollBack();
            flash('info', 'Thanks, we already have your answer for this meet-up.');
            redirect($back);
        }
        // Column name from checkin_column(), never from the request.
        $pdo->prepare('UPDATE meetup_proposals SET ' . checkin_column($proposal, $me) . " = 'ok' WHERE id = ?")->execute([$proposalId]);
        $back = 'messages?listing=' . $listingId . '&with=' . $withId;
    }
    if ($proposal['status'] !== 'accepted') {
        $pdo->rollBack();
        flash('error', 'Only an accepted meet-up can be marked complete.');
        redirect($back);
    }
    $completionColumn = (int) $proposal['proposer_id'] === $me
        ? 'proposer_completed_at'
        : 'recipient_completed_at';
    if ($proposal[$completionColumn] !== null) {
        if ($action === 'checkin_ok') {
            $pdo->commit(); // keep the check-in answer
            flash('success', 'Thanks for letting us know. Glad it went well.');
            redirect($back);
        }
        $pdo->rollBack();
        flash('info', 'You have already confirmed this exchange.');
        redirect($back);
    }
    $pdo->prepare('UPDATE meetup_proposals SET ' . $completionColumn . ' = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?')
        ->execute([$proposalId]);
    $stmt = $pdo->prepare('SELECT proposer_completed_at, recipient_completed_at FROM meetup_proposals WHERE id = ?');
    $stmt->execute([$proposalId]);
    $completion = $stmt->fetch();
    if ($completion['proposer_completed_at'] !== null && $completion['recipient_completed_at'] !== null) {
        $status = 'completed';
        $pdo->prepare('UPDATE meetup_proposals SET status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')
            ->execute([$status, $proposalId]);
    }
} else {
    $pdo->rollBack();
    redirect($back);
}
$pdo->commit();

$otherId = $me === (int) $proposal['proposer_id'] ? (int) $proposal['recipient_id'] : (int) $proposal['proposer_id'];
$message = match ($status) {
    'accepted' => "Meet-up confirmed for " . meetup_proposal_when($proposal['starts_at']) . " at {$proposal['location']}.",
    'declined' => 'The meet-up proposal was declined.',
    'cancelled' => 'The meet-up plan was cancelled.',
    'completed' => 'Both members confirmed that the exchange is complete.',
    default => 'One member marked the exchange complete. It will be completed when the other member confirms.',
};
if (!member_blocked_between($me, $otherId)) {
    send_message($listingId, $me, $otherId, $message);
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$otherId]);
    if ($recipient = $stmt->fetch()) {
        send_message_notification($recipient, $user, $listing);
    }
}
flash('success', match ($status) {
    'accepted' => 'Meet-up confirmed.',
    'declined' => 'Proposal declined.',
    'cancelled' => 'Meet-up plan cancelled.',
    'completed' => 'Exchange marked complete by both members.',
    default => 'You marked the exchange complete. Waiting for the other member.',
});
redirect($back);
