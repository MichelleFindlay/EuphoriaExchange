<?php
declare(strict_types=1);

/*
 * The Booknook (bookshelf.php): books (listings in the Books category) shown as a shelf, which can be sold,
 * lent, or both, with a simple borrowing flow:
 *
 *   ask to borrow (book-action.php) → the owner lends it or says no → on loan, due back on a date
 *   (reminders before then, and when it's late) → the owner marks it returned → back on the shelf,
 *   and anyone on its waitlist is told.
 *
 * A book is lendable when it's listed "To borrow" (kind 'lend') or for sale with "can also be
 * borrowed" ticked. Nothing is paid through the site and there are no deposits: owners decide each
 * request, seeing the asker's borrowing record. A book on loan can't be bought or offered for until
 * it's back; its owner can still mark it sold (to the borrower, say), which ends the loan.
 * Sold books stay on the shelf, marked Sold, for BOOK_SOLD_SHOWN_DAYS. Pages: bookshelf.php,
 * loans.php, book-action.php, isbn-lookup.php, and the book panel on listing.php.
 */

const BOOK_CATEGORY = 'books';
/** How long a book can be lent for: days => label. */
const BOOK_LOAN_LENGTHS = [7 => '1 week', 14 => '2 weeks', 21 => '3 weeks', 28 => '4 weeks', 42 => '6 weeks', 56 => '8 weeks'];
const BOOK_LOAN_DEFAULT_DAYS = 21;
/** "Add a week" to a loan. */
const BOOK_LOAN_EXTEND_DAYS = 7;
/** A sold book stays on the shelf, marked Sold, for this long. */
const BOOK_SOLD_SHOWN_DAYS = 7;
/** The "due back soon" reminder, this many days before. */
const BOOK_DUE_REMINDER_DAYS = 2;
/** The most books one shelf page shows (search or filter for the rest). */
const BOOK_SHELF_LIMIT = 240;
const BOOK_SHELF_GROUPS = ['genre' => 'Genre', 'owner' => 'Owner', 'recent' => 'Recently added'];
const BOOK_SHELF_VIEWS = ['shelf' => 'Shelf', 'grid' => 'Grid', 'list' => 'List'];
const BOOK_AVAILABILITY = ['buy' => 'To buy', 'borrow' => 'To borrow', 'now' => 'Available now'];
/** Status badges: key => [label, short label for the spine]. */
const BOOK_STATUSES = [
    'sale' => ['For sale', 'Buy'],
    'borrow' => ['To borrow', 'Borrow'],
    'both' => ['Buy or borrow', 'Both'],
    'on_loan' => ['On loan', 'On loan'],
    'sold' => ['Sold', 'Sold'],
    'swap' => ['To swap', 'Swap'],
    'free' => ['Free', 'Free'],
    'away' => ['Not available', 'Away'],
];
const OPEN_LIBRARY_ISBN_API = 'https://openlibrary.org/isbn/';

/* ---------- Books and ISBNs ---------- */

function bookshelf_enabled(): bool
{
    return !function_exists('feature_on') || feature_on('bookshelf');
}

function is_book(array $listing): bool
{
    return ($listing['category'] ?? '') === BOOK_CATEGORY;
}

/** An ISBN as typed ("978-1-23 456789-7") as its digits (and a final X). */
function isbn_normalise(string $isbn): string
{
    return (string) preg_replace('/[^0-9X]/', '', strtoupper($isbn));
}

/** Whether a normalised ISBN-10 or ISBN-13 has the right check digit. */
function isbn_valid(string $isbn): bool
{
    if (preg_match('/^\d{9}[\dX]$/', $isbn)) {
        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $digit = $isbn[$i] === 'X' ? 10 : (int) $isbn[$i];
            $sum += $digit * (10 - $i);
        }
        return $sum % 11 === 0;
    }
    if (preg_match('/^97[89]\d{10}$/', $isbn)) {
        $sum = 0;
        for ($i = 0; $i < 13; $i++) {
            $sum += (int) $isbn[$i] * ($i % 2 === 0 ? 1 : 3);
        }
        return $sum % 10 === 0;
    }
    return false;
}

/**
 * A book's status for its badge: sold, on loan, put away, or how it can be had.
 * $loanDue is the current loan's due date (or null when it isn't on loan).
 */
function book_status(array $listing, ?string $loanDue = null): string
{
    if (($listing['status'] ?? '') === 'done') {
        return 'sold';
    }
    if ($loanDue !== null) {
        return 'on_loan';
    }
    if (!empty($listing['paused_at']) || !empty($listing['reserved'])) {
        return 'away';
    }
    $lendable = !empty($listing['lendable']);
    return match ($listing['kind'] ?? '') {
        'sell' => $lendable ? 'both' : 'sale',
        'lend' => 'borrow',
        'swap' => 'swap',
        'free' => 'free',
        default => 'away',
    };
}

/** "Due back 12 Jan" style. */
function book_due_label(string $dueOn): string
{
    $time = strtotime($dueOn . ' 00:00:00 UTC');
    return date('j M' . (gmdate('Y', $time) !== gmdate('Y') ? ' Y' : ''), $time);
}

function book_loan_length_label(int $days): string
{
    return BOOK_LOAN_LENGTHS[$days] ?? ($days . ' days');
}

/** The loan lengths a borrower can ask for: up to the owner's longest. */
function book_loan_choices(int $maxDays): array
{
    return array_filter(BOOK_LOAN_LENGTHS, static fn (int $days): bool => $days <= $maxDays, ARRAY_FILTER_USE_KEY);
}

/* ---------- Loans ---------- */

/** The loan a book is out on now, with the borrower's name, or null. */
function book_current_loan(int $listingId): ?array
{
    $stmt = db()->prepare("SELECT bl.*, u.display_name AS borrower_name FROM book_loans bl JOIN users u ON u.id = bl.borrower_id
                           WHERE bl.listing_id = ? AND bl.status = 'on_loan' ORDER BY bl.id DESC LIMIT 1");
    $stmt->execute([$listingId]);
    return $stmt->fetch() ?: null;
}

/** A member's open request or loan for a book (waiting for an answer, or on loan to them), or null. */
function book_member_loan(int $listingId, int $userId): ?array
{
    $stmt = db()->prepare("SELECT * FROM book_loans WHERE listing_id = ? AND borrower_id = ? AND status IN ('requested','on_loan')
                           ORDER BY id DESC LIMIT 1");
    $stmt->execute([$listingId, $userId]);
    return $stmt->fetch() ?: null;
}

/** Requests waiting for the owner's answer, oldest first, with who's asking. */
function book_waiting_requests(int $listingId): array
{
    $stmt = db()->prepare("SELECT bl.*, u.display_name, u.username, u.pronouns FROM book_loans bl JOIN users u ON u.id = bl.borrower_id
                           WHERE bl.listing_id = ? AND bl.status = 'requested' AND u.is_banned = 0 ORDER BY bl.id");
    $stmt->execute([$listingId]);
    return $stmt->fetchAll();
}

function book_find_loan(int $loanId): ?array
{
    $stmt = db()->prepare('SELECT bl.*, l.title, l.user_id AS listing_owner, l.status AS listing_status, l.lendable, l.loan_max_days, l.paused_at, l.reserved
                           FROM book_loans bl JOIN listings l ON l.id = bl.listing_id WHERE bl.id = ?');
    $stmt->execute([$loanId]);
    return $stmt->fetch() ?: null;
}

/**
 * A member's borrowing record, for owners deciding a request: books returned (and how many of
 * those late), and on loan to them now. Counted across the whole site.
 */
function borrower_record(int $userId): array
{
    $stmt = db()->prepare("SELECT SUM(status = 'returned') AS returned,
                                  SUM(status = 'returned' AND due_on IS NOT NULL AND DATE(returned_at) > due_on) AS late,
                                  SUM(status = 'on_loan') AS on_loan,
                                  SUM(status = 'on_loan' AND due_on < UTC_DATE()) AS overdue
                           FROM book_loans WHERE borrower_id = ?");
    $stmt->execute([$userId]);
    $row = $stmt->fetch() ?: [];
    return array_map('intval', ['returned' => $row['returned'] ?? 0, 'late' => $row['late'] ?? 0,
        'on_loan' => $row['on_loan'] ?? 0, 'overdue' => $row['overdue'] ?? 0]);
}

/** The record in words, e.g. "Has borrowed 3 books and returned them all on time." */
function borrower_record_text(array $record): string
{
    $parts = [];
    if ($record['returned'] === 0) {
        $parts[] = 'Hasn\'t borrowed a book here before.';
    } else {
        $books = $record['returned'] . ($record['returned'] === 1 ? ' book' : ' books');
        $parts[] = $record['late'] === 0
            ? 'Has borrowed ' . $books . ' and returned ' . ($record['returned'] === 1 ? 'it' : 'them all') . ' on time.'
            : 'Has borrowed ' . $books . '; ' . $record['late'] . ' came back late.';
    }
    if ($record['on_loan'] > 0) {
        $parts[] = 'Borrowing ' . $record['on_loan'] . ' now' . ($record['overdue'] > 0 ? ' (' . $record['overdue'] . ' overdue)' : '') . '.';
    }
    return implode(' ', $parts);
}

/**
 * Why a member can't ask to borrow a book right now, or '' if they can. A book that's out on loan
 * gives 'on_loan' (offer the waitlist instead).
 */
function book_request_problem(array $listing, ?array $user): string
{
    if (!bookshelf_enabled() || !is_book($listing) || empty($listing['lendable'])) {
        return 'This book isn\'t available to borrow.';
    }
    if (!$user || !is_approved($user)) {
        return 'Log in to ask to borrow it.';
    }
    $uid = (int) $user['id'];
    if (acts_for($user, (int) $listing['user_id'])) {
        return 'This is your book.';
    }
    if ($listing['status'] !== 'active' || !empty($listing['paused_at'])) {
        return 'This book isn\'t available to borrow right now.';
    }
    if (member_blocked_between($uid, (int) $listing['user_id'])) {
        return 'This book isn\'t available to you.';
    }
    if (paused_for($user)) {
        return site_pause_message();
    }
    if (book_member_loan((int) $listing['id'], $uid)) {
        return 'You\'ve already asked to borrow this book.';
    }
    if (book_current_loan((int) $listing['id'])) {
        return 'on_loan';
    }
    if (!empty($listing['reserved']) && (int) $listing['reserved_for'] !== $uid) {
        return 'This book is reserved for someone right now.';
    }
    return '';
}

/**
 * Tells a member something about a book (a notification and a push alert). For a book owned by an
 * organisation, the notification goes to everyone running it (create_notification does that).
 */
function book_notify(int $userId, string $type, string $title, string $body, string $url, string $tag): void
{
    try {
        create_notification($userId, $type, $title, $body, $url);
        $people = function_exists('organisation_account_people') ? organisation_account_people($userId) : null;
        foreach ($people ? $people['people'] : [$userId] as $personId) {
            send_push_to_user($personId, $title, $body, site_url($url), $tag);
        }
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: book notification failed: ' . $ex->getMessage());
    }
}

/** Asks to borrow a book. Returns '' or why not. */
function book_request_loan(array $listing, array $user, int $days, string $note): string
{
    $problem = book_request_problem($listing, $user);
    if ($problem !== '') {
        return $problem === 'on_loan' ? 'It\'s out on loan right now. Join the waitlist to hear when it\'s back.' : $problem;
    }
    if (!isset(book_loan_choices((int) $listing['loan_max_days'])[$days])) {
        return 'Choose how long you\'d like it for, up to ' . book_loan_length_label((int) $listing['loan_max_days']) . '.';
    }
    $note = mb_substr(trim($note), 0, 500);
    if ($note !== '' && ($banned = find_banned_terms($note))) {
        return 'Your note can\'t mention hormones, prescription medication, needles or sharps (flagged: ' . implode(', ', $banned) . ').';
    }
    db()->prepare('INSERT INTO book_loans (listing_id, owner_id, borrower_id, days, note) VALUES (?, ?, ?, ?, ?)')
        ->execute([(int) $listing['id'], (int) $listing['user_id'], (int) $user['id'], $days, $note]);
    book_notify((int) $listing['user_id'], 'book_loan', 'Someone would like to borrow a book',
        $user['display_name'] . ' asked to borrow “' . $listing['title'] . '” for ' . book_loan_length_label($days) . '. Say yes or no on its page.',
        'listing?id=' . (int) $listing['id'] . '#book-requests', 'listing-book-request-' . (int) $listing['id']);
    return '';
}

/**
 * Lends a book to the member who asked: on loan until a due date. Anyone else still waiting is
 * told it's been lent, and put on the waitlist so they hear when it's back. Returns '' or why not.
 */
function book_lend(array $loan, array $actor): string
{
    if ($loan['status'] !== 'requested') {
        return 'That request has already been answered.';
    }
    if ($loan['listing_status'] !== 'active' || !empty($loan['paused_at'])) {
        return 'The book isn\'t on the shelf right now, so it can\'t be lent.';
    }
    if (book_current_loan((int) $loan['listing_id'])) {
        return 'It\'s already out on loan. Mark it returned first.';
    }
    $listingId = (int) $loan['listing_id'];
    $due = gmdate('Y-m-d', time() + (int) $loan['days'] * 86400);
    $stmt = db()->prepare("UPDATE book_loans SET status = 'on_loan', due_on = ?, decided_by = ?, decided_at = UTC_TIMESTAMP()
                           WHERE id = ? AND status = 'requested'");
    $stmt->execute([$due, (int) $actor['id'], (int) $loan['id']]);
    if (!$stmt->rowCount()) {
        return 'That request has already been answered.';
    }
    $title = (string) $loan['title'];
    $owner = (int) $loan['listing_owner'];
    book_notify((int) $loan['borrower_id'], 'book_loan', 'You can borrow “' . $title . '”',
        'Yes! It\'s yours to borrow until ' . book_due_label($due) . '. Message to arrange collecting it.',
        'messages?listing=' . $listingId . '&with=' . $owner, 'listing-book-lent-' . (int) $loan['id']);
    db()->prepare('DELETE FROM book_waitlist WHERE listing_id = ? AND user_id = ?')->execute([$listingId, (int) $loan['borrower_id']]);
    // Everyone else who asked: lent to someone else for now, and on the waitlist.
    foreach (book_waiting_requests($listingId) as $other) {
        db()->prepare("UPDATE book_loans SET status = 'declined', owner_note = 'Lent to someone else for now.', decided_by = ?, decided_at = UTC_TIMESTAMP()
                       WHERE id = ? AND status = 'requested'")->execute([(int) $actor['id'], (int) $other['id']]);
        db()->prepare('INSERT IGNORE INTO book_waitlist (listing_id, user_id) VALUES (?, ?)')->execute([$listingId, (int) $other['borrower_id']]);
        book_notify((int) $other['borrower_id'], 'book_loan', '“' . $title . '” was lent to someone else',
            'It\'s been lent to someone else for now. You\'re on its waitlist, so we\'ll tell you when it\'s back.',
            'listing?id=' . $listingId, 'listing-book-request-' . (int) $other['id']);
    }
    book_log_for_organisation($owner, (int) $actor['id'], $title, $listingId, 'lent until ' . book_due_label($due));
    return '';
}

/** Says no to a request, with an optional reason the asker sees. */
function book_decline(array $loan, array $actor, string $reason): string
{
    $reason = mb_substr(trim($reason), 0, 500);
    $stmt = db()->prepare("UPDATE book_loans SET status = 'declined', owner_note = ?, decided_by = ?, decided_at = UTC_TIMESTAMP()
                           WHERE id = ? AND status = 'requested'");
    $stmt->execute([$reason, (int) $actor['id'], (int) $loan['id']]);
    if (!$stmt->rowCount()) {
        return 'That request has already been answered.';
    }
    book_notify((int) $loan['borrower_id'], 'book_loan', 'Not this time: “' . $loan['title'] . '”',
        'The owner can\'t lend it to you right now.' . ($reason !== '' ? ' They said: ' . $reason : ''),
        'listing?id=' . (int) $loan['listing_id'], 'listing-book-request-' . (int) $loan['id']);
    return '';
}

/** The borrower takes back a request nobody has answered yet. */
function book_cancel_request(array $loan): string
{
    $stmt = db()->prepare("UPDATE book_loans SET status = 'cancelled', decided_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'requested'");
    $stmt->execute([(int) $loan['id']]);
    return $stmt->rowCount() ? '' : 'That request has already been answered.';
}

/** The owner has the book back: it's back on the shelf, and its waitlist is told. */
function book_mark_returned(array $loan, array $actor): string
{
    $stmt = db()->prepare("UPDATE book_loans SET status = 'returned', returned_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'on_loan'");
    $stmt->execute([(int) $loan['id']]);
    if (!$stmt->rowCount()) {
        return 'That book isn\'t out on loan.';
    }
    $listingId = (int) $loan['listing_id'];
    book_notify((int) $loan['borrower_id'], 'book_loan', 'Returned: “' . $loan['title'] . '”',
        'The owner has marked it as returned. Thank you for looking after it!', 'listing?id=' . $listingId, 'listing-book-lent-' . (int) $loan['id']);
    book_tell_waitlist($listingId, (string) $loan['title'], 'It\'s back on the shelf. Ask to borrow it before someone else does.');
    book_log_for_organisation((int) $loan['listing_owner'], (int) $actor['id'], (string) $loan['title'], $listingId, 'returned');
    return '';
}

/** A week more: the due date moves on, and the reminders start again. */
function book_extend_loan(array $loan, array $actor): string
{
    if ($loan['status'] !== 'on_loan') {
        return 'That book isn\'t out on loan.';
    }
    $base = max(strtotime((string) $loan['due_on'] . ' 00:00:00 UTC'), strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC'));
    $due = gmdate('Y-m-d', $base + BOOK_LOAN_EXTEND_DAYS * 86400);
    db()->prepare("UPDATE book_loans SET due_on = ?, reminded_at = NULL, overdue_at = NULL WHERE id = ? AND status = 'on_loan'")
        ->execute([$due, (int) $loan['id']]);
    book_notify((int) $loan['borrower_id'], 'book_due', 'More time with “' . $loan['title'] . '”',
        'The owner gave you longer: it\'s now due back ' . book_due_label($due) . '.', 'loans', 'reminder-book-due-' . (int) $loan['id']);
    book_log_for_organisation((int) $loan['listing_owner'], (int) $actor['id'], (string) $loan['title'], (int) $loan['listing_id'], 'loan extended to ' . book_due_label($due));
    return '';
}

/** Tells everyone waiting for a book, and empties its waitlist. */
function book_tell_waitlist(int $listingId, string $title, string $body): int
{
    $stmt = db()->prepare('SELECT user_id FROM book_waitlist WHERE listing_id = ?');
    $stmt->execute([$listingId]);
    $waiting = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    db()->prepare('DELETE FROM book_waitlist WHERE listing_id = ?')->execute([$listingId]);
    foreach ($waiting as $userId) {
        book_notify($userId, 'book_waitlist', '“' . $title . '”', $body, 'listing?id=' . $listingId, 'listing-book-waitlist-' . $listingId);
    }
    return count($waiting);
}

/**
 * A book was sold, given away or removed: any loan is over (marked returned), requests waiting
 * are closed, and its waitlist is told it's gone. Safe to call for any listing.
 */
function book_end_loans(int $listingId, string $why = 'sold'): void
{
    if (!function_exists('db')) {
        return;
    }
    try {
        $stmt = db()->prepare("SELECT title FROM listings WHERE id = ? AND category = ?");
        $stmt->execute([$listingId, BOOK_CATEGORY]);
        $title = $stmt->fetchColumn();
        if ($title === false) {
            return;
        }
        db()->prepare("UPDATE book_loans SET status = 'returned', returned_at = UTC_TIMESTAMP() WHERE listing_id = ? AND status = 'on_loan'")->execute([$listingId]);
        $waiting = db()->prepare("SELECT id, borrower_id FROM book_loans WHERE listing_id = ? AND status = 'requested'");
        $waiting->execute([$listingId]);
        foreach ($waiting->fetchAll() as $request) {
            db()->prepare("UPDATE book_loans SET status = 'declined', owner_note = ?, decided_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'requested'")
                ->execute([$why === 'sold' ? 'The book was sold.' : 'The book isn\'t on the shelf any more.', (int) $request['id']]);
            book_notify((int) $request['borrower_id'], 'book_loan', '“' . $title . '” isn\'t available',
                $why === 'sold' ? 'It was sold, so it can\'t be lent.' : 'It\'s been taken off the shelf.', 'bookshelf', 'listing-book-request-' . (int) $request['id']);
        }
        book_tell_waitlist($listingId, (string) $title, $why === 'sold' ? 'It was sold, so it won\'t be back on the shelf.' : 'It\'s been taken off the shelf.');
    } catch (PDOException) {
        // before the database upgrade
    }
}

/** Joins or leaves a book's waitlist. */
function book_set_waitlist(int $listingId, int $userId, bool $on): void
{
    if ($on) {
        db()->prepare('INSERT IGNORE INTO book_waitlist (listing_id, user_id) VALUES (?, ?)')->execute([$listingId, $userId]);
    } else {
        db()->prepare('DELETE FROM book_waitlist WHERE listing_id = ? AND user_id = ?')->execute([$listingId, $userId]);
    }
}

function book_on_waitlist(int $listingId, int $userId): bool
{
    $stmt = db()->prepare('SELECT 1 FROM book_waitlist WHERE listing_id = ? AND user_id = ?');
    $stmt->execute([$listingId, $userId]);
    return (bool) $stmt->fetchColumn();
}

function book_waitlist_count(int $listingId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM book_waitlist WHERE listing_id = ?');
    $stmt->execute([$listingId]);
    return (int) $stmt->fetchColumn();
}

/** For a book an organisation owns: its activity page notes the loan (organisation_lib.php). */
function book_log_for_organisation(int $ownerId, int $actorId, string $title, int $listingId, string $what): void
{
    if (function_exists('organisation_id_for_account') && ($orgId = organisation_id_for_account($ownerId))) {
        log_organisation($orgId, $actorId, 'listing_changed', $title . ' (#' . $listingId . '): ' . $what);
    }
}

/**
 * Cron: "due back soon" to borrowers BOOK_DUE_REMINDER_DAYS before, and "overdue" to borrower and
 * owner the day after it was due. Each is sent once (extending a loan starts them again).
 */
function book_reminder_scan(): int
{
    $sent = 0;
    $soon = db()->prepare("SELECT bl.*, l.title FROM book_loans bl JOIN listings l ON l.id = bl.listing_id
                           WHERE bl.status = 'on_loan' AND bl.reminded_at IS NULL AND bl.due_on >= UTC_DATE()
                             AND bl.due_on <= UTC_DATE() + INTERVAL " . BOOK_DUE_REMINDER_DAYS . ' DAY LIMIT 200');
    $soon->execute();
    $markSoon = db()->prepare('UPDATE book_loans SET reminded_at = UTC_TIMESTAMP() WHERE id = ? AND reminded_at IS NULL');
    foreach ($soon->fetchAll() as $loan) {
        $markSoon->execute([(int) $loan['id']]);
        if ($markSoon->rowCount()) {
            book_notify((int) $loan['borrower_id'], 'book_due', 'Due back soon: “' . $loan['title'] . '”',
                'Please give it back by ' . book_due_label((string) $loan['due_on']) . '. Message the owner to arrange it, or to ask for longer.',
                'messages?listing=' . (int) $loan['listing_id'] . '&with=' . (int) $loan['owner_id'], 'reminder-book-due-' . (int) $loan['id']);
            $sent++;
        }
    }
    $late = db()->prepare("SELECT bl.*, l.title, u.display_name AS borrower_name FROM book_loans bl JOIN listings l ON l.id = bl.listing_id
                           JOIN users u ON u.id = bl.borrower_id
                           WHERE bl.status = 'on_loan' AND bl.overdue_at IS NULL AND bl.due_on < UTC_DATE() LIMIT 200");
    $late->execute();
    $markLate = db()->prepare('UPDATE book_loans SET overdue_at = UTC_TIMESTAMP() WHERE id = ? AND overdue_at IS NULL');
    foreach ($late->fetchAll() as $loan) {
        $markLate->execute([(int) $loan['id']]);
        if (!$markLate->rowCount()) {
            continue;
        }
        $due = book_due_label((string) $loan['due_on']);
        book_notify((int) $loan['borrower_id'], 'book_due', 'Overdue: “' . $loan['title'] . '”',
            'It was due back ' . $due . '. Please message the owner to arrange giving it back.',
            'messages?listing=' . (int) $loan['listing_id'] . '&with=' . (int) $loan['owner_id'], 'reminder-book-due-' . (int) $loan['id']);
        book_notify((int) $loan['owner_id'], 'book_due', 'Overdue: “' . $loan['title'] . '”',
            $loan['borrower_name'] . ' was due to give it back ' . $due . '. You could message them, or add a week if that\'s fine.',
            'listing?id=' . (int) $loan['listing_id'] . '#book-loan', 'reminder-book-due-' . (int) $loan['id']);
        $sent += 2;
    }
    return $sent;
}

/* ---------- The shelf ---------- */

/**
 * The books on the shelf for a visitor: live ones (and ones sold in the last BOOK_SOLD_SHOWN_DAYS),
 * minus anything they couldn't see when browsing. $f: q, avail, genre, condition, price_min,
 * price_max, group. Each row has owner_name and loan_due_on (when it's out on loan).
 */
function bookshelf_books(?array $viewer, array $f): array
{
    [$where, $params] = browse_visible_where($viewer);
    // Sold books stay a while, marked Sold (the rest of the "what may this visitor see" rules still apply).
    $where = array_map(static fn (string $w): string => $w === "l.status = 'active'"
        ? "(l.status = 'active' OR (l.status = 'done' AND l.updated_at > CURRENT_TIMESTAMP - INTERVAL " . BOOK_SOLD_SHOWN_DAYS . ' DAY))'
        : $w, $where);
    $where[] = 'l.category = ?';
    $params[] = BOOK_CATEGORY;
    $onLoan = "EXISTS (SELECT 1 FROM book_loans ol WHERE ol.listing_id = l.id AND ol.status = 'on_loan')";
    switch ($f['avail'] ?? '') {
        case 'buy':
            $where[] = "l.kind = 'sell' AND l.status = 'active' AND NOT $onLoan";
            break;
        case 'borrow':
            $where[] = "l.lendable = 1 AND l.status = 'active'";
            break;
        case 'now':
            $where[] = "l.status = 'active' AND l.reserved = 0 AND NOT $onLoan";
            break;
    }
    if (($f['genre'] ?? '') !== '') {
        $where[] = 'l.subcategory = ?';
        $params[] = $f['genre'];
    }
    if (($f['condition'] ?? '') !== '') {
        $where[] = 'l.item_condition = ?';
        $params[] = $f['condition'];
    }
    if (($f['owner'] ?? 0) > 0) { // one member's or organisation's books ("Its books in the Booknook")
        $where[] = 'l.user_id = ?';
        $params[] = (int) $f['owner'];
    }
    if (($f['q'] ?? '') !== '') {
        // An ISBN typed with dashes or spaces still finds the book (they're kept as digits).
        $q = isbn_valid(isbn_normalise($f['q'])) ? isbn_normalise($f['q']) : $f['q'];
        [$searchSql, $searchParams] = listing_search_clause($q);
        $where[] = $searchSql;
        array_push($params, ...$searchParams);
    }
    [$priceWhere, $priceParams] = browse_extra_filters(['price_min' => $f['price_min'] ?? null, 'price_max' => $f['price_max'] ?? null]);
    array_push($where, ...$priceWhere);
    array_push($params, ...$priceParams);
    $order = match ($f['group'] ?? 'genre') {
        'owner' => 'u.display_name, l.title',
        'recent' => 'l.created_at DESC',
        default => 'l.subcategory, l.title',
    };
    $stmt = db()->prepare("SELECT l.*, u.display_name AS owner_name, u.is_system AS owner_system,
            (SELECT ol.due_on FROM book_loans ol WHERE ol.listing_id = l.id AND ol.status = 'on_loan' LIMIT 1) AS loan_due_on
         FROM listings l JOIN users u ON u.id = l.user_id
         WHERE " . implode(' AND ', $where) . " ORDER BY $order, l.id DESC LIMIT " . (BOOK_SHELF_LIMIT + 1));
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Books on the shelf split into shelves by the chosen grouping: [heading => books]. */
function bookshelf_shelves(array $books, string $group): array
{
    $shelves = [];
    foreach ($books as $book) {
        $heading = match ($group) {
            'owner' => (string) $book['owner_name'],
            'recent' => book_recent_heading((string) $book['created_at']),
            default => subcategory_name(BOOK_CATEGORY, (string) $book['subcategory']),
        };
        $shelves[$heading][] = $book;
    }
    if ($group === 'genre') { // in the order the genres are listed (categories.php), not alphabetically
        $order = array_flip(array_map(static fn (array $sub): string => (string) $sub['name'], array_values(categories()[BOOK_CATEGORY]['subs'] ?? [])));
        uksort($shelves, static fn ($a, $b): int => ($order[(string) $a] ?? PHP_INT_MAX) <=> ($order[(string) $b] ?? PHP_INT_MAX));
    }
    return $shelves;
}

function book_recent_heading(string $createdAt): string
{
    $age = time() - strtotime($createdAt . ' UTC');
    return match (true) {
        $age < 7 * 86400 => 'This week',
        $age < 31 * 86400 => 'This month',
        default => 'Earlier',
    };
}

/**
 * A spine's look, the same each time for the same book: CSS classes for its colour (8), height (5)
 * and width (4, wider for longer titles). Classes, not inline styles: the site's Content Security
 * Policy doesn't allow style attributes.
 */
function book_spine_classes(array $book): string
{
    $hash = crc32((string) $book['id'] . '|' . $book['title']);
    $width = min(3, intdiv(mb_strlen((string) $book['title']), 22));
    return 'spine-c' . ($hash % 8) . ' spine-h' . (($hash >> 4) % 5) . ' spine-w' . $width;
}

/** What it costs or how it can be had, in a few words: "£5", "£5 or borrow", "Borrow up to 3 weeks". */
function book_offer_text(array $book): string
{
    $loan = !empty($book['loan_max_days']) ? book_loan_length_label((int) $book['loan_max_days']) : '';
    return match ($book['kind']) {
        'sell' => money($book['price_pence'] !== null ? (int) $book['price_pence'] : null) . (!empty($book['lendable']) ? ' or borrow' : ''),
        'lend' => $loan !== '' ? 'Borrow for up to ' . $loan : 'To borrow',
        'free' => 'Free',
        'swap' => 'To swap',
        default => '',
    };
}

/**
 * Book genres (the Books category's enabled subcategories) in their sections, for the book menus:
 * [section name => [slug => subcategory]]. Ones without a section go under "Other".
 */
function book_genre_groups(array $subs, bool $withFilms = true): array
{
    $groups = [];
    foreach ($subs as $slug => $sub) {
        if (!$withFilms && $slug === 'films') {
            continue;
        }
        $groups[(string) ($sub['group'] ?? 'Other')][(string) $slug] = $sub;
    }
    return $groups;
}

/* ---------- The bookcase's decorations (bookshelf.php) ---------- */

/*
 * Plants, candles and curios between the books, drawn as SVG here so there are no images to load
 * (and no style attributes, which the Content Security Policy doesn't allow). One stands at the
 * start of the bookcase and another after every nine books, in this order. All hidden from screen readers.
 */
const BOOKSHELF_DECOR = [
    ['plant', 'candle'], ['stack', 'trailing'], ['crystal', 'succulent'], ['trailing', 'candle'], ['succulent', 'stack'], ['candle', 'plant'],
];

/** A trailing vine of ivy leaves, $length long, hanging down from (x, 0). */
function bookshelf_vine(int $length, int $seed = 0, int $x = 10): string
{
    $path = "M{$x} 0";
    for ($y = 20, $n = 0; $y <= $length; $y += 20, $n++) {
        $path .= ' Q' . ($x + ($n % 2 ? 6 : -6)) . ' ' . ($y - 10) . ' ' . $x . ' ' . $y;
    }
    $greens = ['#4f9d5a', '#3d7f47', '#6bb36f'];
    $leaves = '';
    for ($y = 6, $i = $seed; $y < $length; $y += 11, $i++) {
        $angle = $i % 2 ? 15 + ($i * 17) % 40 : 165 - ($i * 17) % 40;
        $leaves .= '<path d="M0 0c3-5 10-5 12 0-2 5-9 5-12 0z" fill="' . $greens[$i % 3] . '" transform="translate(' . $x . ' ' . $y . ') rotate(' . $angle . ')"/>';
    }
    return '<path d="' . $path . '" fill="none" stroke="#2f5e33" stroke-width="1.6"/>' . $leaves;
}

/** One decoration, as a hidden list item for a shelf row. */
function bookshelf_decor(string $kind, int $seed = 0): string
{
    $pot = static fn (int $x, int $y, int $w, int $h, string $body, string $rim): string =>
        '<path d="M' . ($x + 3) . ' ' . ($y + 6) . 'h' . ($w - 6) . 'l-' . intdiv($w, 7) . ' ' . $h . 'H' . ($x + 3 + intdiv($w, 7)) . 'z" fill="' . $body . '"/>'
        . '<rect x="' . $x . '" y="' . $y . '" width="' . $w . '" height="7" rx="2" fill="' . $rim . '"/>';
    $svg = match ($kind) {
        'plant' => '<svg viewBox="0 0 64 96" width="64" height="96"><g class="decor-sway">'
            . '<path d="M32 64V26M32 60 17 34M32 58 47 32M32 62 9 48M32 62 55 46" stroke="#2f5e33" stroke-width="2" fill="none"/>'
            . '<ellipse cx="32" cy="20" rx="9" ry="17" fill="#4f9d5a"/>'
            . '<ellipse cx="16" cy="30" rx="8" ry="14" fill="#3d7f47" transform="rotate(-35 16 30)"/>'
            . '<ellipse cx="48" cy="28" rx="8" ry="14" fill="#6bb36f" transform="rotate(35 48 28)"/>'
            . '<ellipse cx="9" cy="47" rx="6" ry="11" fill="#4f9d5a" transform="rotate(-65 9 47)"/>'
            . '<ellipse cx="55" cy="45" rx="6" ry="11" fill="#3d7f47" transform="rotate(65 55 45)"/>'
            . '<path d="M32 6v28M16 18l1 22M48 16l-1 22" stroke="#2f5e33" stroke-width="1" opacity=".45"/></g>'
            . $pot(11, 61, 42, 29, '#b5603a', '#cf7a4c') . '<path d="M18 75h28" stroke="#9a4d2c" stroke-width="2"/></svg>',
        'trailing' => '<svg viewBox="0 0 64 90" width="64" height="90">'
            . '<g transform="translate(4 38)">' . bookshelf_vine(44, $seed, 6) . '</g>'
            . '<g transform="translate(40 38)">' . bookshelf_vine(34, $seed + 3, 10) . '</g>'
            . '<g transform="translate(22 36)">' . bookshelf_vine(24, $seed + 1, 8) . '</g>'
            . '<ellipse cx="22" cy="14" rx="9" ry="6" fill="#4f9d5a" transform="rotate(-20 22 14)"/>'
            . '<ellipse cx="40" cy="12" rx="9" ry="6" fill="#6bb36f" transform="rotate(25 40 12)"/>'
            . '<ellipse cx="31" cy="8" rx="7" ry="5" fill="#3d7f47"/>'
            . $pot(10, 18, 44, 22, '#3f6f8f', '#5888a8') . '</svg>',
        'candle' => '<svg viewBox="0 0 34 76" width="34" height="76">'
            . '<circle class="decor-glow" cx="17" cy="14" r="16" fill="#ffc56b" opacity=".22"/>'
            . '<rect x="11" y="30" width="12" height="40" rx="2" fill="#efe3c8"/><path d="M11 33c3 0 3 7 5 7s1-7 7-7v-3H11z" fill="#fff6e2"/>'
            . '<path d="M17 30v-5" stroke="#3a2a1a" stroke-width="1.4"/>'
            . '<path class="decor-flame" d="M17 7c4 6 6 10 6 13a6 6 0 0 1-12 0c0-3 2-7 6-13z" fill="#ffb547"/>'
            . '<path class="decor-flame" d="M17 14c2 3 3 5 3 7a3 3 0 0 1-6 0c0-2 1-4 3-7z" fill="#fff3c4"/>'
            . '<ellipse cx="17" cy="71" rx="15" ry="4" fill="#b8913d"/><ellipse cx="17" cy="70" rx="11" ry="2.5" fill="#e8c779"/></svg>',
        'stack' => '<svg viewBox="0 0 72 44" width="72" height="44">'
            . '<rect x="1" y="31" width="68" height="13" rx="2" fill="#8f2c45"/><rect x="63" y="33" width="5" height="9" fill="#efe6d2"/>'
            . '<rect x="6" y="19" width="58" height="12" rx="2" fill="#2b5585"/><rect x="58" y="21" width="5" height="8" fill="#efe6d2"/>'
            . '<rect x="3" y="8" width="62" height="11" rx="2" fill="#6e5310"/><rect x="59" y="10" width="5" height="7" fill="#efe6d2"/>'
            . '<path d="M8 37h40M12 25h30M9 13h34" stroke="#e8c779" stroke-width="1.2" opacity=".8"/>'
            . '<ellipse cx="34" cy="6" rx="8" ry="3" fill="#b8913d"/><path d="M28 6c0-5 12-5 12 0" fill="#7b5cd6"/></svg>',
        'crystal' => '<svg viewBox="0 0 48 62" width="48" height="62">'
            . '<circle class="decor-glow" cx="24" cy="24" r="23" fill="#b49cff" opacity=".2"/>'
            . '<circle cx="24" cy="24" r="17" fill="#6a4bc4" opacity=".9"/><circle cx="26" cy="27" r="10" fill="#c9b8ff" opacity=".45"/>'
            . '<ellipse cx="18" cy="17" rx="5" ry="3" fill="#fff" opacity=".55" transform="rotate(-30 18 17)"/>'
            . '<path d="M12 40h24l4 10H8z" fill="#b8913d"/><rect x="5" y="50" width="38" height="8" rx="2" fill="#7a5a1e"/></svg>',
        'succulent' => '<svg viewBox="0 0 46 50" width="46" height="50">'
            . '<ellipse cx="23" cy="20" rx="5" ry="13" fill="#7fb59a"/>'
            . '<ellipse cx="14" cy="23" rx="5" ry="12" fill="#6aa58a" transform="rotate(-40 14 23)"/>'
            . '<ellipse cx="32" cy="23" rx="5" ry="12" fill="#6aa58a" transform="rotate(40 32 23)"/>'
            . '<ellipse cx="9" cy="28" rx="4" ry="9" fill="#8fc4a8" transform="rotate(-70 9 28)"/>'
            . '<ellipse cx="37" cy="28" rx="4" ry="9" fill="#8fc4a8" transform="rotate(70 37 28)"/>'
            . $pot(7, 29, 32, 15, '#e9dcc4', '#f6ecd8') . '<path d="M12 40h22" stroke="#c4466a" stroke-width="2"/></svg>',
        default => '', // 'bookend': drawn by the stylesheet
    };
    $svg = str_replace('<svg ', '<svg focusable="false" ', $svg);
    return '<li class="shelf-decor shelf-decor-' . $kind . '" aria-hidden="true">' . $svg . '</li>';
}

/**
 * The breeds a member can choose for the Booknook's cat (Account → Profile, users.cat_skin).
 * Each is a set of colours in style.css (.cat-skin-…), with extra markings for some: calico and
 * tortie patches, Siamese points, a tuxedo's white blaze and a Maine Coon's ear tufts.
 */
const BOOKSHELF_CAT_SKINS = [
    'tabby'    => 'Grey tabby',
    'ginger'   => 'Ginger tabby',
    'maine'    => 'Maine Coon',
    'black'    => 'Black cat',
    'tuxedo'   => 'Tuxedo',
    'siamese'  => 'Siamese',
    'calico'   => 'Calico',
    'tortie'   => 'Tortoiseshell',
    'british'  => 'British Blue',
    'white'    => 'White cat',
];
const BOOKSHELF_CAT_DEFAULT = 'tabby';
const BOOKSHELF_CAT_NAME_MAX = 20; // users.cat_name

/** The breed someone chose, or the grey tabby (for visitors, and anything unknown). */
function bookshelf_cat_skin(?array $user): string
{
    $skin = (string) ($user['cat_skin'] ?? '');
    return isset(BOOKSHELF_CAT_SKINS[$skin]) ? $skin : BOOKSHELF_CAT_DEFAULT;
}

/** A small picture of a breed's face, for choosing one on the profile page. Decoration only. */
function bookshelf_cat_face(string $skin): string
{
    $skin = isset(BOOKSHELF_CAT_SKINS[$skin]) ? $skin : BOOKSHELF_CAT_DEFAULT;
    return '<svg class="cat-face cat-skin-' . $skin . '" focusable="false" aria-hidden="true" viewBox="0 0 60 52" width="60" height="52">'
        . '<path class="cf-ear" d="M8 30Q3 13 7 3q12 5 18 17zM35 20q6-12 18-17 3 12-2 27z"/>'
        . '<path class="cf-ear-inner" d="M11 24q-2-9-1-15 7 4 10 11zM39 20q5-8 11-11 1 7-1 14z"/>'
        . '<path class="cat-lynx cf-lynx" d="M7 3l-2-7M53 3l2-7" stroke-width="2" stroke-linecap="round"/>'
        . '<ellipse class="cf-head" cx="30" cy="31" rx="24" ry="20"/>'
        . '<g class="cat-patches"><ellipse class="cf-patch-a" cx="17" cy="22" rx="10" ry="8"/><ellipse class="cf-patch-b" cx="44" cy="24" rx="8" ry="7"/></g>'
        . '<ellipse class="cat-mask cf-points" cx="30" cy="37" rx="15" ry="12"/>'
        . '<path class="cat-blaze cf-chest" d="M27 15q3-2 6 0l3 18h-12z"/>'
        . '<path class="cf-stripe" d="M21 15q2 5 0 8M30 12v9M39 15q-2 5 0 8M7 32h7M7 37h6M53 32h-7M53 37h-6" stroke-width="2.2" stroke-linecap="round" fill="none"/>'
        . '<ellipse class="cf-muzzle" cx="25" cy="40" rx="7" ry="5.4"/><ellipse class="cf-muzzle" cx="35" cy="40" rx="7" ry="5.4"/>'
        . '<path class="cf-iris" d="M15 29q6-7 12 0-6 6-12 0zM33 29q6-7 12 0-6 6-12 0z"/>'
        . '<path class="cf-pupil" d="M21 25.5v7M39 25.5v7" stroke-width="2.2" stroke-linecap="round"/>'
        . '<path class="cf-nose" d="M27 35h6l-3 3.4z"/>'
        . '</svg>';
}

/**
 * Where the member wants the cat (Account → Profile, users.cat_where): '' everywhere (the Booknook,
 * and curled up on empty pages around the site), 'booknook' only on the shelf, 'off' nowhere.
 */
const BOOKSHELF_CAT_WHERE = [
    ''         => 'Everywhere: the Booknook, and curled up on empty pages around the site',
    'booknook' => 'Only in the Booknook',
    'off'      => 'Nowhere: no cat, thanks',
];

/**
 * Whether to show the cat to $user (null for a visitor) in the Booknook ($where 'booknook') or on
 * the site's other pages ('site', which admins can also switch off: $siteCatOn).
 */
function cat_shown_to(?array $user, string $where, bool $siteCatOn = true): bool
{
    $choice = (string) ($user['cat_where'] ?? '');
    if ($choice === 'off') {
        return false;
    }
    return $where === 'booknook' || ($siteCatOn && $choice !== 'booknook');
}

/**
 * The cat's outfits through the year, in order: the first that matches today (and that admins
 * haven't switched off in Settings → Features, cat_season_<key>) is worn, so a day beats the week
 * or month around it. key => [name, when, outfit, [[month, first day, last day], ...]]. An outfit
 * is a hat ('santa', 'witch'), a red ribbon ('ribbon'), or a bandana in one of BOOKSHELF_CAT_FLAGS.
 * Nothing is worn on the Trans Day of Remembrance (20 November), whatever is switched on.
 */
const BOOKSHELF_CAT_SEASONS = [
    'aids_day'     => ['World AIDS Day', '1 December', 'ribbon', [[12, 1, 1]]],
    'intersex'     => ['Intersex Awareness Day', '26 October', 'intersex', [[10, 26, 26]]],
    'coming_out'   => ['Coming Out Day', '11 October', 'rainbow', [[10, 11, 11]]],
    'idahobit'     => ['IDAHOBIT (against homophobia, biphobia and transphobia)', '17 May', 'rainbow', [[5, 17, 17]]],
    'agender'      => ['Agender Pride Day', '19 May', 'agender', [[5, 19, 19]]],
    'pan'          => ['Pansexual and Panromantic Visibility Day', '24 May', 'pan', [[5, 24, 24]]],
    'lesbian'      => ['Lesbian Visibility Day', '26 April', 'lesbian', [[4, 26, 26]]],
    'ace'          => ['International Asexuality Day', '6 April', 'ace', [[4, 6, 6]]],
    'nonbinary'    => ['Non-binary Awareness Week', '11 to 17 July (International Non-Binary People\'s Day is 14 July)', 'nonbinary', [[7, 11, 17]]],
    'bi'           => ['Bi Awareness Week and Bi Visibility Day', '16 to 23 September', 'bi', [[9, 16, 23]]],
    'trans'        => ['Trans Day of Visibility week and Trans Awareness Week', '25 to 31 March, and 13 to 19 November', 'trans', [[3, 25, 31], [11, 13, 19]]],
    'halloween'    => ['Halloween', '25 to 31 October', 'witch', [[10, 25, 31]]],
    'christmas'    => ['December', 'all of December', 'santa', [[12, 1, 31]]],
    'pride'        => ['Pride Month', 'all of June', 'rainbow', [[6, 1, 30]]],
    'lgbt_history' => ['LGBT+ History Month (UK)', 'all of February', 'rainbow', [[2, 1, 29]]],
];

/** Bandana flags: name => [label, stripes top to bottom] (a stripe given twice is twice as wide). */
const BOOKSHELF_CAT_FLAGS = [
    'rainbow'   => ['Rainbow', ['#e40303', '#ff8c00', '#ffed00', '#008026', '#004dff', '#750787']],
    'trans'     => ['Trans flag', ['#5bcefa', '#f5a9b8', '#ffffff', '#f5a9b8', '#5bcefa']],
    'bi'        => ['Bi flag', ['#d60270', '#d60270', '#9b4f96', '#0038a8', '#0038a8']],
    'nonbinary' => ['Non-binary flag', ['#fcf434', '#ffffff', '#9c59d1', '#2c2c2c']],
    'lesbian'   => ['Lesbian flag', ['#d52d00', '#ff9a56', '#ffffff', '#d362a4', '#a30262']],
    'pan'       => ['Pan flag', ['#ff218c', '#ffd800', '#21b1ff']],
    'ace'       => ['Ace flag', ['#000000', '#a3a3a3', '#ffffff', '#800080']],
    'agender'   => ['Agender flag', ['#000000', '#b9b9b9', '#ffffff', '#b8f483', '#ffffff', '#b9b9b9', '#000000']],
    'intersex'  => ['Intersex flag', ['#ffd800']], // with its purple ring (cat-flag-ring)
];

/** What an outfit is, for admins choosing them. */
function bookshelf_cat_outfit_label(string $outfit): string
{
    return match ($outfit) {
        'santa' => 'Santa hat',
        'witch' => 'Witch\'s hat',
        'ribbon' => 'Red ribbon',
        default => (BOOKSHELF_CAT_FLAGS[$outfit][0] ?? 'Rainbow') . ' bandana',
    };
}

/**
 * The key of the outfit (BOOKSHELF_CAT_SEASONS) for $time, or '' for none. $enabled says whether
 * an outfit is switched on (by default, the admins' setting).
 */
function bookshelf_cat_season(?int $time = null, ?callable $enabled = null): string
{
    $time ??= time();
    $enabled ??= static fn (string $key): bool => option_setting('cat_season_' . $key) !== '0';
    $month = (int) date('n', $time);
    $day = (int) date('j', $time);
    if ($month === 11 && $day === 20) {
        return ''; // the Trans Day of Remembrance
    }
    foreach (BOOKSHELF_CAT_SEASONS as $key => [, , , $ranges]) {
        foreach ($ranges as [$m, $from, $to]) {
            if ($month === $m && $day >= $from && $day <= $to && $enabled($key)) {
                return $key;
            }
        }
    }
    return '';
}

/** The bandana's stripes as an SVG gradient with hard edges (its id ends in {ID}). */
function bookshelf_cat_flag_gradient(string $flag): string
{
    $stripes = BOOKSHELF_CAT_FLAGS[$flag][1] ?? BOOKSHELF_CAT_FLAGS['rainbow'][1];
    $n = count($stripes);
    $stops = '';
    foreach ($stripes as $k => $colour) {
        $stops .= '<stop offset="' . round($k / $n, 4) . '" stop-color="' . $colour . '"/><stop offset="' . round(($k + 1) / $n, 4) . '" stop-color="' . $colour . '"/>';
    }
    return '<linearGradient id="cat-flag{ID}" x1="0" y1="0" x2="0" y2="1">' . $stops . '</linearGradient>';
}

/**
 * The Booknook's cat, as the breed $skin (see BOOKSHELF_CAT_SKINS). Drawn in parts so app.js can
 * wake it: point at it and it half opens its eyes; point at its mouth and it licks; tap its tail and it swishes it; rub its ears and it leans into it, eyes shut, purring; stroke its fur
 * (press and drag) and it purrs; tap its face and it wakes up and chomps. Each ear turns about its own base, tucked under the
 * head, so the ears move without coming away. Its colours come from style.css (cf-… classes), so
 * one drawing makes every breed. If the member named it ($name), the name shows where the z's were
 * once it wakes, and as the tooltip.
 *   $prop: something with it ('box' to sit in, 'keyboard' to sleep on, 'card' (a library card) to
 *          hold, 'page' knocked off the table), or '' for none.
 *   $moods: 'peek' (eyes half open) or 'stare' (wide awake, ears back) until someone wakes it.
 *   $greet: wakes up and chomps once, soon after the page opens.
 *   $season: the outfit to wear (a BOOKSHELF_CAT_SEASONS key, or '' for none); null for today's.
 * Wears the season's outfit (bookshelf_cat_season()), if admins left it switched on. Ids are numbered, so two cats can share a
 * page. Decoration only, so hidden from screen readers.
 */
function bookshelf_cat(string $skin = BOOKSHELF_CAT_DEFAULT, string $name = '', string $prop = '', array $moods = [], bool $greet = false, ?string $season = null): string
{
    static $count = 0;
    $count++;
    $skin = isset(BOOKSHELF_CAT_SKINS[$skin]) ? $skin : BOOKSHELF_CAT_DEFAULT;
    $name = trim($name);
    $nameText = $name !== '' ? '<title>' . e($name) . '</title><text class="cat-name" x="100" y="28" text-anchor="middle">' . e($name) . '</text>' : '';
    $classes = '';
    if (in_array($prop, ['box', 'keyboard', 'card', 'page'], true)) {
        $classes .= ' prop-' . $prop;
    }
    foreach (array_intersect($moods, ['peek', 'stare']) as $mood) {
        $classes .= ' mood-' . $mood;
    }
    $flag = '';
    $season ??= bookshelf_cat_season();
    if (isset(BOOKSHELF_CAT_SEASONS[$season])) {
        $outfit = BOOKSHELF_CAT_SEASONS[$season][2];
        if (isset(BOOKSHELF_CAT_FLAGS[$outfit])) {
            $flag = bookshelf_cat_flag_gradient($outfit);
            $classes .= ' season-flag flag-' . $outfit;
        } else {
            $classes .= ' season-' . $outfit;
        }
    }
    return str_replace(['{SKIN}', '{CLASSES}', '{GREET}', '{FLAG}', '{ID}', '{NAME}'], [$skin, $classes, $greet ? ' data-cat-greet' : '', $flag, $count > 1 ? '-' . $count : '', $nameText], <<<'SVG'
<svg class="shelf-cat cat-skin-{SKIN}{CLASSES}" data-cat{GREET} focusable="false" aria-hidden="true" viewBox="0 0 200 125" width="200" height="125">
{NAME}
<defs>
<radialGradient id="cat-fur{ID}" cx="45%" cy="20%" r="85%"><stop class="cs-1" offset="0"/><stop class="cs-2" offset=".55"/><stop class="cs-3" offset="1"/></radialGradient>
<radialGradient id="cat-head-fur{ID}" cx="45%" cy="28%" r="75%"><stop class="cs-1" offset="0"/><stop class="cs-2" offset=".6"/><stop class="cs-3" offset="1"/></radialGradient>
<radialGradient id="cat-iris{ID}" cx="50%" cy="35%" r="65%"><stop class="ci-1" offset="0"/><stop class="ci-2" offset=".7"/><stop class="ci-3" offset="1"/></radialGradient>
{FLAG}
<clipPath id="cat-body-clip{ID}"><path d="M58 117C49 86 78 55 121 53c40-2 70 23 68 51-1 9-8 13-18 13z"/></clipPath>
<clipPath id="cat-head-clip{ID}"><ellipse cx="50" cy="84" rx="27" ry="23"/></clipPath>
</defs>
<g class="cat-zs"><text class="cat-z" x="80" y="34">z</text><text class="cat-z" x="92" y="22">z</text><text class="cat-z" x="106" y="10">Z</text></g>
<text class="cat-purr" x="118" y="40">purr ♥</text>
<text class="cat-chomp-word" x="0" y="40">chomp!</text>
<g class="cat-prop cat-prop-keyboard">
<rect x="-6" y="101" width="212" height="22" rx="4" fill="#2c2f38"/><rect x="-6" y="119" width="212" height="5" rx="2" fill="#1b1d23"/>
<path d="M0 106h200M3 111.5h194M0 117h200" stroke="#4d5361" stroke-width="4" stroke-dasharray="9 2.4"/>
</g>
<g class="cat-all">
<ellipse cx="110" cy="120" rx="86" ry="4.5" fill="#000" opacity=".35"/>
<g class="cat-fur" data-cat-fur>
<g class="cat-breathe">
<path d="M58 117C49 86 78 55 121 53c40-2 70 23 68 51-1 9-8 13-18 13z" fill="url(#cat-fur{ID})"/>
<g class="cat-patches" clip-path="url(#cat-body-clip{ID})">
<path class="cf-patch-a" d="M88 60c14-9 34-8 42 2 5 9-6 20-20 19-15-1-29-10-22-21z"/>
<path class="cf-patch-b" d="M138 58c16-2 30 6 34 16 2 9-12 12-22 7-11-5-19-17-12-23z"/>
<path class="cf-patch-a" d="M160 92c10-4 24 0 28 8 1 10-10 16-22 14-10-2-14-17-6-22z"/>
<path class="cf-patch-b" d="M100 88c8-4 18 0 18 7s-12 10-18 6-6-10 0-13z"/>
</g>
<path class="cf-stripe" d="M97 58q7 10 2 21M113 54q8 11 3 23M129 54q8 11 3 23M145 58q7 10 2 21M160 66q6 9 1 18M173 78q5 8 0 15" stroke-width="3.4" stroke-linecap="round" fill="none"/>
<ellipse class="cf-haunch" cx="153" cy="96" rx="30" ry="20"/>
<path class="cf-stripe" d="M125 102q9-27 48-19" stroke-width="1.6" fill="none"/>
<path class="cf-stripe" d="M140 90q4 6 0 12M152 86q4 7 0 14M164 88q4 6 0 12" stroke-width="2.6" stroke-linecap="round" fill="none"/>
<path class="cf-sheen" d="M86 66l3-3M104 60l3-2M136 60l3 1M118 70l3-2" stroke-width="1" stroke-linecap="round"/>
</g>
<g class="cat-tail" data-cat-tail>
<path class="cf-tail" d="M183 104c14 10-10 19-42 17-24-2-39-3-52-7" stroke-width="11" stroke-linecap="round" fill="none"/>
<path class="cf-stripe cf-tail-rings" d="M183 104c14 10-10 19-42 17-24-2-39-3-52-7" stroke-width="11" stroke-dasharray="5 9" fill="none"/>
<circle class="cf-tail-tip" cx="89" cy="114" r="5.4"/>
</g>
<ellipse class="cf-chest" cx="52" cy="109" rx="19" ry="8"/>
<g class="cat-prop cat-prop-card">
<g transform="rotate(-7 50 105)"><rect x="27" y="96" width="47" height="17" rx="2" fill="#f6eedb" stroke="#b9a889" stroke-width=".8"/>
<rect x="27" y="96" width="47" height="4" rx="1" fill="#b8423a"/><text x="50.5" y="99.3" text-anchor="middle" font-size="3.2" font-weight="700" fill="#fff" font-family="Georgia, serif">LIBRARY</text>
<path d="M31 104h25M31 107.5h30M31 111h18" stroke="#b9a889" stroke-width=".8"/></g>
</g>
<ellipse class="cf-paw" cx="38" cy="114" rx="11" ry="6"/><ellipse class="cf-paw" cx="63" cy="115" rx="11" ry="6"/>
<path class="cf-toe" d="M32 117v-3M36 118v-3.6M40 117.6v-3.2M57 118v-3M61 119v-3.6M65 118.6v-3.2" stroke-width="1" stroke-linecap="round"/>
</g>
<g class="cat-head" data-cat-face>
<g class="cat-ear cat-ear-left" data-cat-ear="left">
<path class="cf-ear" d="M27 75Q21 54 25 41q14 6 21 22z"/>
<path class="cf-ear-inner" d="M30 68q-3-12-2-20 9 5 13 15z"/>
<path class="cf-tuft" d="M31 63l5 3M30 59l5 4M31 55l4 4" stroke-width=".9" stroke-linecap="round"/>
<path class="cat-lynx cf-lynx" d="M25 42l-3-9" stroke-width="2.2" stroke-linecap="round"/>
</g>
<g class="cat-ear cat-ear-right" data-cat-ear="right">
<path class="cf-ear" d="M54 63q9-15 23-22 3 14-3 33z"/>
<path class="cf-ear-inner" d="M59 62q7-10 14-14 1 9-2 19z"/>
<path class="cf-tuft" d="M69 66l-5 2M70 62l-5 3M70 58l-4 3" stroke-width=".9" stroke-linecap="round"/>
<path class="cat-lynx cf-lynx" d="M77 42l3-9" stroke-width="2.2" stroke-linecap="round"/>
</g>
<ellipse cx="50" cy="84" rx="27" ry="23" fill="url(#cat-head-fur{ID})"/>
<g class="cat-patches" clip-path="url(#cat-head-clip{ID})">
<path class="cf-patch-a" d="M22 70c4-10 16-12 22-6 4 7-2 15-10 16-8 1-14-3-12-10z"/>
<path class="cf-patch-b" d="M56 64c8-4 18-1 20 6 1 8-8 11-14 9-7-2-11-11-6-15z"/>
</g>
<ellipse class="cat-mask cf-points" cx="50" cy="92" rx="18" ry="14.5" clip-path="url(#cat-head-clip{ID})"/>
<path class="cf-stripe" d="M40 66q2 6 0 10M50 63v11M60 66q-2 6 0 10" stroke-width="2.2" stroke-linecap="round" fill="none"/>
<path class="cf-stripe" d="M24 85h8M24 90h7M76 85h-8M76 90h-7" stroke-width="1.7" stroke-linecap="round"/>
<path class="cat-blaze cf-chest" d="M46.5 64q3.5-2 7 0l4 27h-15z"/>
<ellipse class="cf-muzzle" cx="44" cy="95" rx="8" ry="6"/><ellipse class="cf-muzzle" cx="56" cy="95" rx="8" ry="6"/>
<ellipse class="cf-chin" cx="50" cy="101" rx="6" ry="4"/>
<path class="cf-toe" d="M44 93.5h.01M42 96h.01M46 97h.01M56 93.5h.01M58 96h.01M54 97h.01" stroke-width="1.3" stroke-linecap="round"/>
<g class="cat-eyes-shut cf-line" fill="none" stroke-width="1.8" stroke-linecap="round">
<path d="M33 81q6 5 12 0M55 81q6 5 12 0"/><path d="M34 82.5l-1.5 1.5M44 82.5l1.5 1.5M56 82.5l-1.5 1.5M66 82.5l1.5 1.5" stroke-width="1"/>
</g>
<g class="cat-eyes-half">
<path d="M33 82q6-3.4 12 0q-6 2.6-12 0z" fill="url(#cat-iris{ID})"/><ellipse cx="39" cy="81.9" rx=".9" ry="1.1" fill="#120d18"/>
<path d="M55 82q6-3.4 12 0q-6 2.6-12 0z" fill="url(#cat-iris{ID})"/><ellipse cx="61" cy="81.9" rx=".9" ry="1.1" fill="#120d18"/>
<path class="cf-line" d="M32.5 81.6q6.5-4.4 13 0M54.5 81.6q6.5-4.4 13 0" stroke-width="1.6" fill="none" stroke-linecap="round"/>
</g>
<g class="cat-eyes-open">
<path class="cf-line" d="M32 82q7-9 14 0-7 7.5-14 0z" fill="url(#cat-iris{ID})" stroke-width="1.1"/>
<ellipse cx="39" cy="81.6" rx="1.5" ry="4.3" fill="#120d18"/><circle cx="40.8" cy="79.2" r="1.1" fill="#fff"/>
<path class="cf-line" d="M54 82q7-9 14 0-7 7.5-14 0z" fill="url(#cat-iris{ID})" stroke-width="1.1"/>
<ellipse cx="61" cy="81.6" rx="1.5" ry="4.3" fill="#120d18"/><circle cx="62.8" cy="79.2" r="1.1" fill="#fff"/>
</g>
<path class="cf-nose" d="M47 89.5h6l-3 3.6z"/><path d="M48.4 89.9h2" stroke="#fff" stroke-width=".7" stroke-linecap="round" opacity=".45"/>
<path class="cat-mouth-shut cf-mouth" d="M50 93v1.8m0 0q-2.6 2.6-5.2 0m5.2 0q2.6 2.6 5.2 0" stroke-width="1" fill="none" stroke-linecap="round"/>
<g class="cat-mouth-open">
<ellipse cx="50" cy="98" rx="5.6" ry="4.6" fill="#3a1020"/><ellipse cx="50" cy="100.6" rx="3.3" ry="1.9" fill="#f5a9b8"/>
<path d="M46.3 94.2l1.1 2.8 1.1-2.8zM51.5 94.2l1.1 2.8 1.1-2.8z" fill="#fff"/>
</g>
<g class="cat-lick"><path d="M46.6 95.2q3.4-1.2 6.8 0 1.2 6.4-3.4 8.6-4.6-2.2-3.4-8.6z" fill="#f08aa0"/><path d="M50 96.6v4.4" stroke="#d0607a" stroke-width=".7" stroke-linecap="round"/></g>
<ellipse class="cat-mouth-zone" data-cat-mouth cx="50" cy="97" rx="11" ry="8" fill="transparent"/>
<path class="cf-whisker" d="M40 94L13 88M40 96.5L12 97M41 99L15 105M60 94l27-6M60 96.5l28 .5M59 99l26 6" stroke-width=".75" stroke-linecap="round"/>
<g class="cat-season cat-season-santa">
<path d="M28 66Q34 41 58 33q23-6 35 12-14-5-21 3-4 8-1 18z" fill="#c8283a"/><path d="M58 36q16-4 27 6" stroke="#e8606e" stroke-width="2" fill="none" opacity=".6"/>
<ellipse cx="50" cy="66" rx="24" ry="5.6" fill="#f7f3ef"/><path d="M30 65.5q20 3.5 40 0" stroke="#ddd5cc" stroke-width="1" fill="none"/><circle cx="93" cy="46" r="5.6" fill="#f7f3ef"/>
</g>
<g class="cat-season cat-season-witch">
<ellipse cx="50" cy="65" rx="32" ry="5.2" fill="#3b2450"/><path d="M35 64L50 25q4-7 9 0l12 39z" fill="#4a2d66"/>
<path d="M36.6 59.5h33l1.4 4.5h-35.8z" fill="#f0a23a"/><path d="M52 24q-5-4-10-2" stroke="#4a2d66" stroke-width="3" stroke-linecap="round" fill="none"/>
</g>
<g class="cat-season cat-season-flag"><path d="M27 102q23 10 46 0l-21 19z" fill="url(#cat-flag{ID})"/><circle class="cat-flag-ring" cx="50" cy="109" r="3.6" fill="none" stroke="#7902aa" stroke-width="1.6"/><path d="M27 102q23 10 46 0" stroke="#000" stroke-width=".6" fill="none" opacity=".25"/></g>
<g class="cat-season cat-season-ribbon"><path d="M64 113l7-13q2.6-5.2-1.6-6.2-4.2 1-1.6 6.2l7 13" stroke="#c8102e" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" fill="none"/></g>
</g>
</g>
<g class="cat-prop cat-prop-box">
<path d="M10 95L-5 82h47l12 13z" fill="#b17d45"/><path d="M196 95l13-13h-46l-11 13z" fill="#b17d45"/>
<rect x="10" y="95" width="186" height="30" fill="#c99659"/><path d="M10 95h186" stroke="#9c6a36" stroke-width="2"/>
<rect x="96" y="95" width="15" height="30" fill="#e4c38c" opacity=".75"/>
<text x="150" y="116" text-anchor="middle" font-size="10" font-weight="700" fill="#8a5a2a" font-family="Georgia, serif" opacity=".8">BOOKS</text>
</g>
<g class="cat-prop cat-prop-page">
<g class="cat-page-falling"><path d="M4 22l24-7 5 18-24 7z" fill="#fbf8f1" stroke="#cfc6b4" stroke-width=".8"/><path d="M9 24l14-4M10 28l15-4M11 32l10-3" stroke="#cfc6b4" stroke-width=".8"/></g>
<path d="M-4 110l30-9 7 18-30 8z" fill="#fbf8f1" stroke="#cfc6b4" stroke-width=".8"/>
<text x="13" y="117" text-anchor="middle" font-size="9" font-weight="700" fill="#c0504d" font-family="Georgia, serif" transform="rotate(-16 13 114)">404</text>
</g>
</svg>
SVG);
}

/**
 * The whole cat, small, wearing one outfit (a BOOKSHELF_CAT_SEASONS key), as $skin, for
 * admins choosing outfits (Settings → Features). It can still be stroked and woken.
 */
function bookshelf_cat_outfit_preview(string $season, string $skin = BOOKSHELF_CAT_DEFAULT): string
{
    return str_replace('class="shelf-cat ', 'class="shelf-cat cat-outfit-preview ', bookshelf_cat($skin, '', '', [], false, $season));
}

/** A caption for the cat: {Cat} (starting a sentence) and {cat} become its name, or "The cat" and "the cat". Made safe for HTML. */
function site_cat_caption(string $caption, string $name): string
{
    $name = trim($name);
    return e(str_replace(['{Cat}', '{cat}'], [$name !== '' ? $name : 'The cat', $name !== '' ? $name : 'the cat'], $caption));
}

/**
 * The member's cat (their breed and name) curled up on one of the site's pages, with a caption
 * (see site_cat_caption()), or nothing if they turned it off or admins did (Settings → Features).
 * Arguments as bookshelf_cat().
 */
function site_cat(string $prop = '', string $caption = '', array $moods = [], bool $greet = false): string
{
    $user = current_user();
    if (!cat_shown_to($user, 'site', feature_on('site_cat'))) {
        return '';
    }
    $name = (string) ($user['cat_name'] ?? '');
    return '<figure class="site-cat" aria-hidden="true">'
        . bookshelf_cat(bookshelf_cat_skin($user), $name, $prop, $moods, $greet)
        . ($caption !== '' ? '<figcaption>' . site_cat_caption($caption, $name) . '</figcaption>' : '')
        . '</figure>';
}

/* ---------- Looking up a book by ISBN (Open Library) ---------- */

/**
 * Title, author, year, page count and a cover address for an ISBN, from Open Library. Only the
 * ISBN is sent (from the server, so nothing about the member goes with it). Null when it isn't
 * found, or the lookup is switched off.
 */
function isbn_lookup(string $isbn): ?array
{
    $isbn = isbn_normalise($isbn);
    if (!isbn_valid($isbn) || !feature_on('isbn_lookup')) {
        return null;
    }
    $json = book_http_get(OPEN_LIBRARY_ISBN_API . $isbn . '.json', 256 * 1024);
    $edition = $json !== null ? json_decode($json, true) : null;
    if (!is_array($edition) || !is_string($edition['title'] ?? null)) {
        return null;
    }
    $authors = [];
    foreach (array_slice(is_array($edition['authors'] ?? null) ? $edition['authors'] : [], 0, 3) as $author) {
        $key = is_array($author) ? (string) ($author['key'] ?? '') : '';
        if (preg_match('~^/authors/OL\d+A$~', $key)) {
            $data = json_decode((string) book_http_get('https://openlibrary.org' . $key . '.json', 64 * 1024), true);
            if (is_array($data) && is_string($data['name'] ?? null)) {
                $authors[] = $data['name'];
            }
        }
    }
    $title = trim((string) $edition['title'] . (is_string($edition['subtitle'] ?? null) ? ': ' . $edition['subtitle'] : ''));
    $hasCover = is_array($edition['covers'] ?? null) && $edition['covers'] && (int) $edition['covers'][0] > 0;
    return [
        'isbn' => $isbn,
        'title' => mb_substr($title, 0, 120),
        'author' => mb_substr(implode(', ', $authors), 0, 160),
        'year' => is_string($edition['publish_date'] ?? null) && preg_match('/\b(1[5-9]|20)\d{2}\b/', $edition['publish_date'], $m) ? $m[0] : '',
        'pages' => (int) ($edition['number_of_pages'] ?? 0),
        'publisher' => is_array($edition['publishers'] ?? null) && is_string($edition['publishers'][0] ?? null) ? mb_substr($edition['publishers'][0], 0, 100) : '',
        'cover' => $hasCover ? 'https://covers.openlibrary.org/b/id/' . (int) $edition['covers'][0] . '-L.jpg' : '',
    ];
}

/**
 * Several Open Library requests at once (curl), all done within $seconds: [url => body or null].
 * Without curl, one at a time until the time is up. Only Open Library addresses.
 */
function book_http_get_many(array $urls, int $maxBytes, float $seconds): array
{
    $urls = array_values(array_unique(array_filter($urls, static fn ($u): bool =>
        is_string($u) && (bool) preg_match('~^https://(openlibrary\.org|covers\.openlibrary\.org)/~', $u))));
    $results = array_fill_keys($urls, null);
    if (!$urls) {
        return $results;
    }
    if (!function_exists('curl_multi_init')) {
        $until = microtime(true) + $seconds;
        foreach ($urls as $url) {
            if (microtime(true) > $until) {
                break;
            }
            $results[$url] = book_http_get($url, $maxBytes);
        }
        return $results;
    }
    $multi = curl_multi_init();
    $handles = [];
    foreach ($urls as $url) {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => (int) ceil($seconds),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'EuphoriaExchange (bookshelf)', CURLOPT_HTTPHEADER => ['Accept: application/json, image/*'],
        ]);
        curl_multi_add_handle($multi, $handle);
        $handles[$url] = $handle;
    }
    $until = microtime(true) + $seconds;
    do {
        $status = curl_multi_exec($multi, $running);
        if ($running && curl_multi_select($multi, 0.5) === -1) {
            usleep(50000); // select isn't available on some systems: don't spin
        }
    } while ($running && $status === CURLM_OK && microtime(true) < $until);
    foreach ($handles as $url => $handle) {
        $body = curl_multi_getcontent($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $results[$url] = is_string($body) && $code === 200 && strlen($body) <= $maxBytes ? $body : null;
        curl_multi_remove_handle($multi, $handle);
        curl_close($handle);
    }
    curl_multi_close($multi);
    return $results;
}

/** The address of an ISBN's cover on Open Library, or '' (no cover, or not found). Just the edition: no author lookups. */
function book_cover_url(string $isbn): string
{
    $isbn = isbn_normalise($isbn);
    if (!isbn_valid($isbn)) {
        return '';
    }
    $edition = json_decode((string) book_http_get(OPEN_LIBRARY_ISBN_API . $isbn . '.json', 256 * 1024), true);
    $coverId = is_array($edition) && is_array($edition['covers'] ?? null) ? (int) ($edition['covers'][0] ?? 0) : 0;
    return $coverId > 0 ? 'https://covers.openlibrary.org/b/id/' . $coverId . '-L.jpg' : '';
}

/** A GET request to Open Library. Returns the body, or null. */
function book_http_get(string $url, int $maxBytes): ?string
{
    if (!preg_match('~^https://(openlibrary\.org|covers\.openlibrary\.org)/~', $url)) {
        return null;
    }
    $context = stream_context_create([
        'http' => ['method' => 'GET', 'timeout' => 8, 'ignore_errors' => true, 'max_redirects' => 3,
                   'header' => "Accept: application/json, image/*\r\nUser-Agent: EuphoriaExchange (bookshelf)\r\nConnection: close"],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $body = @file_get_contents($url, false, $context, 0, $maxBytes + 1);
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $m)) {
            $status = (int) $m[1];
        }
    }
    return is_string($body) && $status === 200 && strlen($body) <= $maxBytes ? $body : null;
}

/**
 * Fetches a book's cover from Open Library and stores it like an uploaded photo. Returns the
 * stored name, or null (not found, too big, or not an image). Only Open Library cover addresses.
 */
function store_book_cover(string $coverUrl): ?string
{
    if (!preg_match('~^https://covers\.openlibrary\.org/b/id/\d+-L\.jpg$~', $coverUrl)) {
        return null;
    }
    return book_store_cover_bytes(book_http_get($coverUrl, 4 * 1024 * 1024));
}

/** Stores a downloaded cover like an uploaded photo. Returns the stored name, or null. */
function book_store_cover_bytes(?string $bytes): ?string
{
    if ($bytes === null || strlen($bytes) < 1000) {
        return null; // Open Library's "no cover" image is a tiny placeholder
    }
    $temp = tempnam(sys_get_temp_dir(), 'cover');
    if ($temp === false || file_put_contents($temp, $bytes) === false) {
        return null;
    }
    try {
        return store_photo(['tmp_name' => $temp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes), 'name' => 'cover.jpg']);
    } catch (RuntimeException) {
        return null;
    } finally {
        @unlink($temp);
    }
}
