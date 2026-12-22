<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Noting time shared in a time-swap conversation, or removing a note (see lib/community/timeswap_lib.php).
 */
$user = require_login();
if (!is_post()) {
    redirect('time-swaps');
}
verify_csrf();
$me = (int) $user['id'];
$action = input($_POST, 'action', 20);
$listingId = (int) ($_POST['listing_id'] ?? 0);
$withId = (int) ($_POST['with_id'] ?? 0);
$back = input($_POST, 'return', 20) === 'time-swaps' || !$listingId
    ? 'time-swaps'
    : 'messages?listing=' . $listingId . '&with=' . $withId . '#time-hours';

if ($action === 'remove') {
    $removed = remove_time_hours((int) ($_POST['entry_id'] ?? 0), $me);
    flash($removed ? 'success' : 'error', $removed
        ? 'Removed. It no longer counts towards either of your hours.'
        : 'That note was already removed, or isn\'t one of yours.');
    redirect($back);
}

if ($action === 'log') {
    $stmt = db()->prepare('SELECT id, user_id, kind, title FROM listings WHERE id = ?');
    $stmt->execute([$listingId]);
    $listing = $stmt->fetch();
    if (!$listing) {
        flash('error', 'That listing no longer exists.');
        redirect('messages');
    }
    $problem = log_time_hours($listing, $user, $withId, (int) ($_POST['giver_id'] ?? 0), input($_POST, 'hours', 10), input($_POST, 'session_on', 10));
    flash($problem === '' ? 'success' : 'error', $problem === '' ? 'Noted. Only the two of you can see it.' : $problem);
    redirect($back);
}
redirect($back);
