<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Borrowing and lending (book_lib.php): the books a member is borrowing and has asked for, the
 * requests for their books (and those of organisations they help run) and their books out on
 * loan, the waitlists they're on, and what's happened recently. Changes go to book-action.php.
 */
$user = require_login();
if (!is_approved($user)) {
    redirect('account-status');
}
$uid = (int) $user['id'];
$accounts = member_account_ids($uid);
$in = implode(',', array_fill(0, count($accounts), '?'));

$select = 'SELECT bl.*, l.title, l.photo, l.user_id AS listing_owner, o.display_name AS owner_name, b.display_name AS borrower_name
           FROM book_loans bl JOIN listings l ON l.id = bl.listing_id JOIN users o ON o.id = l.user_id JOIN users b ON b.id = bl.borrower_id';
$fetch = static function (string $where, array $params) use ($select): array {
    $stmt = db()->prepare($select . ' WHERE ' . $where);
    $stmt->execute($params);
    return $stmt->fetchAll();
};
$borrowing = $fetch("bl.borrower_id = ? AND bl.status = 'on_loan' ORDER BY bl.due_on", [$uid]);
$asked = $fetch("bl.borrower_id = ? AND bl.status = 'requested' ORDER BY bl.id DESC", [$uid]);
$requests = $fetch("l.user_id IN ($in) AND bl.status = 'requested' AND b.is_banned = 0 ORDER BY bl.id", $accounts);
$lentOut = $fetch("l.user_id IN ($in) AND bl.status = 'on_loan' ORDER BY bl.due_on", $accounts);
$history = $fetch("(bl.borrower_id = ? OR l.user_id IN ($in)) AND bl.status IN ('returned','declined','cancelled')
                   AND COALESCE(bl.returned_at, bl.decided_at, bl.created_at) > UTC_TIMESTAMP() - INTERVAL 90 DAY
                   ORDER BY COALESCE(bl.returned_at, bl.decided_at, bl.created_at) DESC LIMIT 30", [$uid, ...$accounts]);
$waitStmt = db()->prepare("SELECT w.created_at, l.id, l.title, l.photo FROM book_waitlist w JOIN listings l ON l.id = w.listing_id
                           WHERE w.user_id = ? AND l.status = 'active' ORDER BY w.created_at");
$waitStmt->execute([$uid]);
$waiting = $waitStmt->fetchAll();
$today = gmdate('Y-m-d');

/** A book's small cover and title, linked. */
$bookLink = static function (array $row): string {
    $thumb = photo_thumb_url($row['photo'] ?? null);
    return '<a class="loan-book" href="listing?id=' . (int) $row['listing_id'] . '">'
        . ($thumb ? '<img src="' . e($thumb) . '" alt="" loading="lazy">' : '<span class="loan-book-cover" aria-hidden="true">' . e(mb_substr((string) $row['title'], 0, 1)) . '</span>')
        . '<strong>' . e($row['title']) . '</strong></a>';
};
/** A form button acting on one loan, coming back here. */
$loanButton = static function (array $row, string $action, string $label, string $class = 'button small ghost'): string {
    return '<form method="post" action="book-action" class="inline">' . csrf_field()
        . '<input type="hidden" name="loan_id" value="' . (int) $row['id'] . '"><input type="hidden" name="return" value="loans">'
        . '<button class="' . e($class) . '" name="action" value="' . e($action) . '">' . e($label) . '</button></form>';
};

$overdue = count(array_filter($borrowing, static fn (array $row): bool => $row['due_on'] < $today));

render_header('Borrowing and lending');
?>
<div class="page-head">
    <h1>Borrowing and lending</h1>
    <a class="button ghost" href="bookshelf">The Booknook</a>
</div>
<?= $overdue
    ? site_cat('card', $overdue === 1 ? '{Cat} has noticed a book is overdue.' : '{Cat} has noticed some books are overdue.', ['stare'])
    : site_cat('card', '{Cat} has a library card and isn\'t afraid to use it.') ?>

<?php if ($requests): ?>
    <section class="admin-panel wide-panel" aria-labelledby="loans-requests">
        <h2 id="loans-requests">Asking to borrow your books</h2>
        <ul class="loan-list">
            <?php foreach ($requests as $row): ?>
                <li>
                    <?= $bookLink($row) ?>
                    <p><a href="member?id=<?= (int) $row['borrower_id'] ?>"><?= e($row['borrower_name']) ?></a> would like it for <?= e(book_loan_length_label((int) $row['days'])) ?>.
                        <?php if (count($accounts) > 1 && (int) $row['listing_owner'] !== $uid): ?><span class="tag"><?= e($row['owner_name']) ?></span><?php endif; ?></p>
                    <p class="meta"><?= e(borrower_record_text(borrower_record((int) $row['borrower_id']))) ?></p>
                    <?php if ($row['note'] !== ''): ?><blockquote class="book-request-note"><?= nl2br(e($row['note'])) ?></blockquote><?php endif; ?>
                    <div class="loan-actions">
                        <?= $loanButton($row, 'lend', 'Lend it', 'button small') ?>
                        <a class="button small ghost" href="listing?id=<?= (int) $row['listing_id'] ?>#book-requests">Say no, with a reason</a>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<section class="admin-panel wide-panel" aria-labelledby="loans-borrowing">
    <h2 id="loans-borrowing">Books you're borrowing</h2>
    <?php if (!$borrowing && !$asked): ?>
        <p class="meta">None right now. <a href="bookshelf?avail=borrow">Find a book to borrow</a>.</p>
    <?php endif; ?>
    <?php if ($borrowing): ?>
        <ul class="loan-list">
            <?php foreach ($borrowing as $row): $late = $row['due_on'] < $today; ?>
                <li>
                    <?= $bookLink($row) ?>
                    <p>From <?= e($row['owner_name']) ?>. <?= $late ? '<strong>Overdue:</strong> it was due back' : 'Due back' ?> <?= e(book_due_label((string) $row['due_on'])) ?>.</p>
                    <div class="loan-actions"><a class="button small ghost" href="messages?listing=<?= (int) $row['listing_id'] ?>&amp;with=<?= (int) $row['listing_owner'] ?>">Message <?= e($row['owner_name']) ?></a></div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($asked): ?>
        <h3>Waiting for an answer</h3>
        <ul class="loan-list">
            <?php foreach ($asked as $row): ?>
                <li>
                    <?= $bookLink($row) ?>
                    <p>You asked <?= e($row['owner_name']) ?> for <?= e(book_loan_length_label((int) $row['days'])) ?>, <?= e(nice_date((string) $row['created_at'])) ?>.</p>
                    <div class="loan-actions"><?= $loanButton($row, 'cancel', 'Cancel my request') ?></div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<section class="admin-panel wide-panel" aria-labelledby="loans-lent">
    <h2 id="loans-lent">Your books out on loan</h2>
    <?php if (!$lentOut): ?>
        <p class="meta">None right now. To lend a book, list it in Books and choose <em>To borrow</em>, or tick <em>It can be borrowed too</em>.</p>
    <?php else: ?>
        <ul class="loan-list">
            <?php foreach ($lentOut as $row): $late = $row['due_on'] < $today; ?>
                <li>
                    <?= $bookLink($row) ?>
                    <p>With <a href="member?id=<?= (int) $row['borrower_id'] ?>"><?= e($row['borrower_name']) ?></a>. <?= $late ? '<strong>Overdue:</strong> it was due back' : 'Due back' ?> <?= e(book_due_label((string) $row['due_on'])) ?>.
                        <?php if (count($accounts) > 1 && (int) $row['listing_owner'] !== $uid): ?><span class="tag"><?= e($row['owner_name']) ?></span><?php endif; ?></p>
                    <div class="loan-actions">
                        <?= $loanButton($row, 'returned', 'Mark as returned', 'button small') ?>
                        <?= $loanButton($row, 'extend', 'Give them another week') ?>
                        <a class="button small ghost" href="messages?listing=<?= (int) $row['listing_id'] ?>&amp;with=<?= (int) $row['borrower_id'] ?>">Message <?= e($row['borrower_name']) ?></a>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<?php if ($waiting): ?>
    <section class="admin-panel wide-panel" aria-labelledby="loans-waiting">
        <h2 id="loans-waiting">Waitlists you're on</h2>
        <ul class="loan-list">
            <?php foreach ($waiting as $row): ?>
                <li>
                    <?= $bookLink(['listing_id' => $row['id'], 'title' => $row['title'], 'photo' => $row['photo']]) ?>
                    <p class="meta">Since <?= e(nice_date((string) $row['created_at'])) ?>. We'll tell you when it's back on the shelf.</p>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<?php if ($history): ?>
    <section class="admin-panel wide-panel" aria-labelledby="loans-history">
        <h2 id="loans-history">Recently</h2>
        <div class="table-wrap">
            <table class="list-table">
                <thead><tr><th>Book</th><th>Borrower</th><th>What happened</th><th>When</th></tr></thead>
                <tbody>
                <?php foreach ($history as $row): $mine = (int) $row['borrower_id'] === $uid; ?>
                    <tr>
                        <td data-label="Book"><a href="listing?id=<?= (int) $row['listing_id'] ?>"><?= e($row['title']) ?></a></td>
                        <td data-label="Borrower"><?= $mine ? 'You' : e($row['borrower_name']) ?></td>
                        <td data-label="What happened"><?= e(match ($row['status']) {
                            'returned' => 'Returned' . ($row['due_on'] !== null && substr((string) $row['returned_at'], 0, 10) > $row['due_on'] ? ' (late)' : ''),
                            'declined' => 'Not lent' . ($row['owner_note'] !== '' ? ': ' . $row['owner_note'] : ''),
                            default => 'Request cancelled',
                        }) ?></td>
                        <td data-label="When"><?= e(nice_date((string) ($row['returned_at'] ?? $row['decided_at'] ?? $row['created_at']))) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
<?php render_footer();
