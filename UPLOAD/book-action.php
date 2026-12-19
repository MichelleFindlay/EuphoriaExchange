<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Borrowing books (book_lib.php). From a book's page and loans.php:
 *   request, cancel, waitlist_join, waitlist_leave    the member who'd like to borrow it
 *   lend, decline, returned, extend                     its owner (or anyone running its organisation)
 *   put_away, put_back                                  its owner: off the shelf for now, without deleting it
 */
$user = require_login();
if (!is_post() || !is_approved($user)) {
    redirect('bookshelf');
}
verify_csrf();
$action = input($_POST, 'action', 20);
$back = input($_POST, 'return', 20) === 'loans' ? 'loans' : null;

/* ---------- On a request or loan ---------- */
if (in_array($action, ['cancel', 'lend', 'decline', 'returned', 'extend'], true)) {
    $loan = book_find_loan((int) ($_POST['loan_id'] ?? 0));
    $isOwner = $loan && acts_for($user, (int) $loan['listing_owner']);
    $isBorrower = $loan && (int) $loan['borrower_id'] === (int) $user['id'];
    if (!$loan || ($action === 'cancel' ? !$isBorrower : !$isOwner)) {
        flash('error', 'That request isn\'t yours to change.');
        redirect($back ?? 'loans');
    }
    $problem = match ($action) {
        'cancel' => book_cancel_request($loan),
        'lend' => book_lend($loan, $user),
        'decline' => book_decline($loan, $user, input($_POST, 'reason', 500)),
        'returned' => book_mark_returned($loan, $user),
        'extend' => book_extend_loan($loan, $user),
    };
    if ($problem !== '') {
        flash('error', $problem);
    } else {
        flash('success', match ($action) {
            'cancel' => 'Your request was cancelled.',
            'lend' => 'Lent. It shows as on loan until it\'s due back, and they\'ve been told. Message them to arrange handing it over.',
            'decline' => 'You said no, and they\'ve been told.',
            'returned' => 'Marked as returned. It\'s back on the shelf, and anyone on its waitlist has been told.',
            'extend' => 'They have another week. They\'ve been told the new date.',
        });
    }
    redirect($back ?? 'listing?id=' . (int) $loan['listing_id'] . ($action === 'cancel' ? '' : '#book-loan'));
}

/* ---------- On a book ---------- */
$stmt = db()->prepare('SELECT l.*, u.id AS owner_id, u.is_banned AS owner_banned, u.listings_paused_at AS owner_paused
                       FROM listings l JOIN users u ON u.id = l.user_id WHERE l.id = ? AND l.category = ?');
$stmt->execute([(int) ($_POST['listing_id'] ?? 0), BOOK_CATEGORY]);
$book = $stmt->fetch();
if (!$book || !listing_visible_to($book, $user, member_blocked_between((int) $user['id'], (int) $book['user_id']))) {
    flash('error', 'That book isn\'t available.');
    redirect('bookshelf');
}
$bookId = (int) $book['id'];
$here = 'listing?id=' . $bookId;
$isOwner = acts_for($user, (int) $book['user_id']);

switch ($action) {
    case 'request':
        $problem = book_request_loan($book, $user, (int) ($_POST['days'] ?? 0), input($_POST, 'note', 500));
        if ($problem !== '') {
            flash('error', $problem);
            redirect($here . '#borrow');
        }
        flash('success', 'Asked! The owner will say yes or no, and you\'ll get a notification. You can message them about it too.');
        redirect($here);

    case 'waitlist_join':
    case 'waitlist_leave':
        if ($isOwner || !$book['lendable'] || $book['status'] !== 'active') {
            redirect($here);
        }
        book_set_waitlist($bookId, (int) $user['id'], $action === 'waitlist_join');
        flash('success', $action === 'waitlist_join' ? 'You\'re on the waitlist. We\'ll tell you when it\'s back on the shelf.' : 'You\'ve left the waitlist.');
        redirect($here);

    case 'put_away':
    case 'put_back':
        if (!$isOwner || !in_array($book['status'], ['active', 'stale'], true)) {
            redirect($here);
        }
        $away = $action === 'put_away';
        db()->prepare('UPDATE listings SET paused_at = ' . ($away ? 'UTC_TIMESTAMP()' : 'NULL') . ', updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$bookId]);
        if (!$away && $book['paused_at'] !== null) {
            book_tell_waitlist($bookId, (string) $book['title'], 'It\'s back on the shelf. Ask to borrow it before someone else does.');
        }
        book_log_for_organisation((int) $book['user_id'], (int) $user['id'], (string) $book['title'], $bookId, $away ? 'put away for now' : 'put back on the shelf');
        flash('success', $away
            ? 'Put away for now. It\'s off the shelf and browse until you put it back; nothing is deleted.'
            : 'It\'s back on the shelf.');
        redirect($here);
}
redirect($here);
