<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_member_if_locked();

$id = (int) ($_GET['id'] ?? 0);
$stmt = db()->prepare(
    'SELECT l.*, u.display_name, u.pronouns, u.profile_photo, u.created_at AS member_since, u.id AS owner_id, u.is_system AS owner_system, u.is_banned AS owner_banned, u.listings_paused_at AS owner_paused, u.show_last_seen AS owner_shows_seen,
            (SELECT d.amount_pence FROM charity_donations d WHERE d.listing_id = l.id LIMIT 1) AS charity_donated_amount_pence
     FROM listings l JOIN users u ON u.id = l.user_id WHERE l.id = ?'
);
$stmt->execute([$id]);
$l = $stmt->fetch();

// Listings waiting for review (or not approved) are only visible to their owner and moderators.
$viewer = current_user();
$blocked = $l && $viewer && !can_moderate($viewer)
    && (int) $viewer['id'] !== (int) $l['owner_id']
    && member_blocked_between((int) $viewer['id'], (int) $l['owner_id']);
if (!listing_visible_to($l ?: null, $viewer, (bool) $blocked)) {
    http_response_code(404);
    render_header('Not found');
    echo '<div class="empty">' . site_cat('page', '{Cat} may have knocked it off the table.', ['peek']) . '<h1>Listing not found</h1><p>It may have been removed. <a href="./">Back to browsing</a>.</p></div>';
    render_footer();
    exit;
}

$user = $viewer;
$waiting = $user !== null && !is_approved($user); // signed up, waiting for approval or email confirmation
if ($waiting) {
    $user = null;
}
// The lister, or (for an organisation's listing) anyone running the organisation.
$isOwner = $user && acts_for($user, (int) $l['owner_id']);
$listingOrg = (int) $l['owner_system'] === ORGANISATION_ACCOUNT_SYSTEM ? organisation_for_account((int) $l['owner_id']) : null;
$isSaved = false;
if ($user && !$isOwner) {
    $savedStmt = db()->prepare('SELECT 1 FROM saved_listings WHERE user_id = ? AND listing_id = ?');
    $savedStmt->execute([(int) $user['id'], (int) $l['id']]);
    $isSaved = (bool) $savedStmt->fetchColumn();
}
$photoRows = listing_photos((int) $l['id']);
if (!$photoRows && $l['photo']) {
    $photoRows = [['file' => $l['photo'], 'alt_text' => '']];
}
$photos = array_column($photoRows, 'file');
$photoAlts = array_map(
    static fn (array $p, int $i): string => listing_photo_alt($p, $i, count($photoRows), (string) $l['title']),
    $photoRows, array_keys($photoRows)
);
$detailValues = listing_detail_values($l);
$detailFields = listing_detail_fields($l['category'], $l['subcategory']);

// Something the viewer has muted: ask before showing it (see lib/members/mute_lib.php).
if ($user && !$isOwner && ($_GET['show'] ?? '') !== '1' && listing_is_muted($l, $user)) {
    render_header('Hidden listing');
    ?>
    <div class="empty muted-listing">
        <h1>This listing is hidden</h1>
        <p>It matches one of your muted words or categories, so we've hidden it.</p>
        <p><a class="button ghost" href="./">Back to browsing</a>
            <a class="button ghost" href="listing?id=<?= (int) $l['id'] ?>&amp;show=1">Show it anyway</a></p>
        <p class="hint"><a href="account?section=muted">Change what you've muted</a></p>
    </div>
    <?php
    render_footer();
    exit;
}
$bundles = $l['status'] === 'active' ? listing_bundles((int) $l['id'], $user) : [];
record_listing_view($l, $viewer); // a total for the seller's stats; not who looked
$similar = $l['status'] === 'active' ? similar_listings($l, $viewer) : [];
$soldPartners = $isOwner && $l['status'] === 'active' && $l['kind'] !== 'lend' ? listing_conversation_partners((int) $l['id'], (int) $l['owner_id']) : [];
favourite_counts(array_column($similar, 'id'));

// A book just put on the shelf: the cat greets it, once.
$shelvedCat = $isOwner && (int) ($_SESSION['book_shelved'] ?? 0) === (int) $l['id'];
if ($shelvedCat) {
    unset($_SESSION['book_shelved']);
}

render_header($l['title']);
?>
<?= $shelvedCat ? site_cat('', '{Cat} found your book a spot on the shelf!', [], true) : '' ?>
<p class="breadcrumbs">
    <a href="./">Browse</a>
    <?php if ($l['category'] !== ''): // a draft may not have a category yet ?>
        › <a href="./?cat=<?= e(urlencode($l['category'])) ?>"><?= e(category_name($l['category'])) ?></a>
        <?php if ($l['subcategory'] !== ''): ?>
            › <a href="./?cat=<?= e(urlencode($l['category'])) ?>&amp;sub=<?= e(urlencode($l['subcategory'])) ?>"><?= e(subcategory_name($l['category'], $l['subcategory'])) ?></a>
        <?php endif; ?>
    <?php endif; ?>
</p>

<?php $backToResults = browse_return_url((string) ($_SERVER['HTTP_REFERER'] ?? '')); ?>
<?php /* app.js also shows this after hopping between listings ("More like this"), and puts the page back where it was. */ ?>
<p class="back-to-results"<?= $backToResults === '' ? ' hidden' : '' ?>><a href="<?= e($backToResults !== '' ? $backToResults : './') ?>" id="back-to-results">&larr; Back to results</a></p>
<article class="listing"<?= $l['status'] === 'active' && !$isOwner ? ' data-recently-viewed="' . (int) $l['id'] . '"' : '' ?>>
    <div class="gallery">
        <div class="listing-photo<?= $photos ? '' : ' no-photo' ?>">
            <?php if ($photos): ?>
                <a href="<?= e(photo_url($photos[0])) ?>" data-lightbox="listing" id="gallery-link">
                    <img src="<?= e(photo_medium_url($photos[0])) ?>"<?php if (($srcset = photo_srcset($photos[0])) !== ''): ?> srcset="<?= e($srcset) ?>" sizes="(max-width: 760px) 100vw, 560px"<?php endif; ?>
                         alt="<?= e($photoAlts[0]) ?>" id="gallery-main">
                </a>
            <?php else: ?>
                <span aria-hidden="true"><?= e(mb_substr(category_name($l['category']), 0, 1)) ?></span>
            <?php endif; ?>
            <?php if ($l['status'] === 'active'): ?><?= favourite_heart((int) $l['id'], (int) $l['owner_id']) ?><?php endif; ?>
        </div>
        <?php if (count($photos) > 1): ?>
            <div class="thumbs" role="list" aria-label="All photos">
                <?php foreach ($photos as $i => $file): ?>
                    <a role="listitem" href="<?= e(photo_url($file)) ?>" class="thumb<?= $i === 0 ? ' is-current' : '' ?>"
                       data-alt="<?= e($photoAlts[$i]) ?>" data-lightbox="listing"
                       data-medium="<?= e(photo_medium_url($file)) ?>" data-srcset="<?= e(photo_srcset($file)) ?>">
                        <img src="<?= e(photo_thumb_url($file)) ?>" alt="Show photo <?= $i + 1 ?><?= trim((string) ($photoRows[$i]['alt_text'] ?? '')) !== '' ? ': ' . e($photoAlts[$i]) : '' ?>" loading="lazy">
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="listing-info">
        <?php if ($isOwner && $listingOrg && $listingOrg['status'] !== 'approved'): ?>
            <p class="flash flash-info"><?= e($listingOrg['name']) ?>'s profile isn't on show, so only the people running it can see this listing.</p>
        <?php elseif ($isOwner && !$listingOrg && listings_paused($user)): ?>
            <p class="flash flash-info">Your listings are paused, so only you can see this one. <a href="my-listings#pause">Bring them back</a></p>
        <?php endif; ?>
        <?php if ($l['status'] === 'done'): ?>
            <p class="flash flash-info">This listing has been marked as sold.</p>
        <?php elseif ($l['reserved']): ?>
            <?php $reservedUntilText = $l['reserved_until'] ? reservation_until_text((string) $l['reserved_until']) : '';
            if ($isOwner): // who it's held for, and until when
                $forStmt = db()->prepare('SELECT display_name FROM users WHERE id = ?');
                $forStmt->execute([(int) $l['reserved_for']]);
                $reservedForName = (string) $forStmt->fetchColumn(); ?>
                <p class="flash flash-info">Reserved<?= $reservedForName !== '' ? ' for ' . e($reservedForName) : '' ?><?= $reservedUntilText !== '' ? ' until ' . e($reservedUntilText) . '. Then it\'s live again and you\'re both told.' : ', with no end date. <a href="listing?id=' . (int) $l['id'] . '&amp;reserve=1#reserve">Choose who it\'s for and when it ends</a>.' ?></p>
            <?php elseif ($user && (int) $l['reserved_for'] === (int) $user['id']): ?>
                <p class="flash flash-success">Reserved for you<?= $reservedUntilText !== '' ? ' until ' . e($reservedUntilText) . '. Arrange to collect it before then.' : '.' ?></p>
            <?php else: ?>
                <p class="flash flash-info">This item is reserved right now<?= ($reservedUntil = reservation_until_label($l)) !== '' ? ' ' . e($reservedUntil) : '' ?>.</p>
            <?php endif; ?>
        <?php elseif ($isOwner && $l['status'] === 'active' && $l['availability_reminder_at']): ?>
            <p class="flash flash-info">Confirm availability within 7 days to keep this listing visible.</p>
        <?php elseif ($l['status'] === 'pending'): ?>
            <p class="flash flash-info">Waiting for review. Only you and the admins can see this listing until it's approved.</p>
        <?php elseif ($l['status'] === 'rejected'): ?>
            <div class="flash flash-error">
                <strong>This listing wasn't approved.</strong>
                <?php if ($l['review_note'] !== ''): ?><br>Reason: <?= e($l['review_note']) ?><?php endif; ?>
                <br>You can edit it and send it for review again.
            </div>
        <?php elseif ($l['status'] === 'stale'): ?>
            <p class="flash flash-info">This listing is hidden until you confirm it’s still available.</p>
        <?php endif; ?>
        <span class="kind kind-<?= e($l['kind']) ?>"><?= e(LISTING_KINDS[$l['kind']]) ?></span>
        <h1><?= e($l['title']) ?></h1>
        <p class="price big"><?= listing_price_label($l) ?><?= listing_was_price_html($l) ?></p>
        <?php if ($l['status'] === 'active'): // Shown by app.js: the phone's share sheet, or copy the link. ?>
            <p class="share-row" hidden>
                <button type="button" class="button small ghost share-button" data-share-url="<?= e(site_url('listing?id=' . (int) $l['id'])) ?>"
                        data-share-title="<?= e($l['title']) ?>"><svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.6 13.5 6.8 4M15.4 6.5l-6.8 4"/></svg>Share</button>
                <span class="share-status" role="status"></span>
            </p>
        <?php endif; ?>

        <?php if (is_book($l) && bookshelf_enabled()): // Buying and borrowing (book_lib.php) ?>
            <?php
            $bookLoan = book_current_loan((int) $l['id']);
            $bookStatus = book_status($l, $bookLoan ? (string) $bookLoan['due_on'] : null);
            $myBookLoan = $user && !$isOwner ? book_member_loan((int) $l['id'], (int) $user['id']) : null;
            $bookRequests = $isOwner ? book_waiting_requests((int) $l['id']) : [];
            $loanLength = $l['loan_max_days'] ? book_loan_length_label((int) $l['loan_max_days']) : '';
            $canBuy = $l['kind'] === 'sell' && $l['status'] === 'active' && !$bookLoan && !$l['paused_at'] && !$l['reserved'];
            ?>
            <section class="book-panel" id="book-loan" aria-labelledby="book-panel-heading">
                <h2 id="book-panel-heading">Buying and borrowing</h2>
                <p><span class="book-badge book-badge-<?= e($bookStatus) ?>"><?= e(BOOK_STATUSES[$bookStatus][0]) ?></span>
                    <?php if ($bookStatus === 'on_loan'): ?>
                        Out on loan<?= $isOwner ? ' to ' . e($bookLoan['borrower_name']) : '' ?>, due back <?= e(book_due_label((string) $bookLoan['due_on'])) ?><?= $bookLoan['due_on'] < gmdate('Y-m-d') ? ' <strong>(overdue)</strong>' : '' ?>.
                        <?= $l['kind'] === 'sell' ? 'It can\'t be bought until it\'s back.' : '' ?>
                    <?php elseif ($bookStatus === 'away'): ?>
                        Not available right now<?= $l['paused_at'] ? ': its owner has put it away for now' : '' ?>.
                    <?php elseif ($bookStatus === 'sold'): ?>
                        This book has gone to a new home.
                    <?php elseif ($l['lendable']): ?>
                        <?= $l['kind'] === 'sell' ? 'Buy it, or borrow it' : 'Borrow it' ?> for up to <?= e($loanLength) ?>.
                    <?php endif; ?>
                </p>

                <?php if ($isOwner): ?>
                    <?php if ($bookLoan): ?>
                        <div class="book-loan-now">
                            <p>Lent to <a href="member?id=<?= (int) $bookLoan['borrower_id'] ?>"><?= e($bookLoan['borrower_name']) ?></a> on <?= e(nice_date((string) $bookLoan['decided_at'])) ?>.</p>
                            <form method="post" action="book-action" class="inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="loan_id" value="<?= (int) $bookLoan['id'] ?>">
                                <button class="button" name="action" value="returned">Mark as returned</button>
                                <button class="button ghost" name="action" value="extend">Give them another week</button>
                            </form>
                            <a class="button ghost" href="messages?listing=<?= (int) $l['id'] ?>&amp;with=<?= (int) $bookLoan['borrower_id'] ?>">Message <?= e($bookLoan['borrower_name']) ?></a>
                        </div>
                    <?php endif; ?>
                    <?php if ($bookRequests): ?>
                        <h3 id="book-requests">Asking to borrow it</h3>
                        <ul class="book-requests">
                            <?php foreach ($bookRequests as $request): $rid = (int) $request['id']; ?>
                                <li>
                                    <p><a href="member?id=<?= (int) $request['borrower_id'] ?>"><strong><?= e($request['display_name']) ?></strong></a>
                                        <?php if ($request['pronouns'] !== ''): ?><span class="pronouns">(<?= e($request['pronouns']) ?>)</span><?php endif; ?>
                                        <?= good_swaps_badge((int) $request['borrower_id']) ?>
                                        would like it for <?= e(book_loan_length_label((int) $request['days'])) ?> <span class="meta">· asked <?= e(nice_date((string) $request['created_at'])) ?></span></p>
                                    <p class="meta"><?= e(borrower_record_text(borrower_record((int) $request['borrower_id']))) ?></p>
                                    <?php if ($request['note'] !== ''): ?><blockquote class="book-request-note"><?= nl2br(e($request['note'])) ?></blockquote><?php endif; ?>
                                    <form method="post" action="book-action" class="book-request-actions">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="loan_id" value="<?= $rid ?>">
                                        <?php if (!$bookLoan && $l['status'] === 'active' && !$l['paused_at']): ?>
                                            <button class="button" name="action" value="lend">Lend it to <?= e($request['display_name']) ?></button>
                                        <?php endif; ?>
                                        <label class="sr-only" for="decline-reason-<?= $rid ?>">Reason for saying no (optional; they'll see it)</label>
                                        <input id="decline-reason-<?= $rid ?>" name="reason" maxlength="500" placeholder="Reason (optional; they'll see it)">
                                        <button class="button ghost" name="action" value="decline">Say no</button>
                                    </form>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php elseif ($l['lendable'] && !$bookLoan && $l['status'] === 'active'): ?>
                        <p class="meta">Nobody has asked to borrow it yet. Requests show here, and you'll get a notification.</p>
                    <?php endif; ?>
                    <?php if (in_array($l['status'], ['active', 'stale'], true)): ?>
                        <form method="post" action="book-action" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="listing_id" value="<?= (int) $l['id'] ?>">
                            <?php if ($l['paused_at']): ?>
                                <button class="button ghost" name="action" value="put_back">Put it back on the shelf</button>
                            <?php else: ?>
                                <button class="button small ghost" name="action" value="put_away">Put away for now</button>
                                <span class="hint">Takes it off the shelf without deleting it.</span>
                            <?php endif; ?>
                        </form>
                    <?php endif; ?>
                <?php elseif ($myBookLoan && $myBookLoan['status'] === 'on_loan'): ?>
                    <p class="flash flash-success">You're borrowing this until <?= e(book_due_label((string) $myBookLoan['due_on'])) ?>.
                        <a href="messages?listing=<?= (int) $l['id'] ?>&amp;with=<?= (int) $l['owner_id'] ?>">Message <?= e($l['display_name']) ?></a> to arrange giving it back, or to ask for longer.</p>
                <?php elseif ($myBookLoan): ?>
                    <form method="post" action="book-action" class="book-my-request">
                        <?= csrf_field() ?>
                        <input type="hidden" name="loan_id" value="<?= (int) $myBookLoan['id'] ?>">
                        <p>You asked to borrow this for <?= e(book_loan_length_label((int) $myBookLoan['days'])) ?> on <?= e(nice_date((string) $myBookLoan['created_at'])) ?>. Waiting for <?= e($l['display_name']) ?> to say yes or no.</p>
                        <button class="button small ghost" name="action" value="cancel">Cancel my request</button>
                    </form>
                <?php elseif ($l['lendable'] && $l['status'] === 'active'): ?>
                    <?php $borrowProblem = book_request_problem($l, $user); ?>
                    <?php if ($borrowProblem === ''): ?>
                        <form method="post" action="book-action" class="book-borrow-form" id="borrow">
                            <?= csrf_field() ?>
                            <input type="hidden" name="listing_id" value="<?= (int) $l['id'] ?>">
                            <h3>Request to borrow</h3>
                            <div class="form-row">
                                <label for="borrow-days">For how long?</label>
                                <select id="borrow-days" name="days">
                                    <?php foreach (book_loan_choices((int) $l['loan_max_days']) as $days => $label): ?>
                                        <option value="<?= $days ?>" <?= $days === (int) $l['loan_max_days'] ? 'selected' : '' ?>><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-row">
                                <label for="borrow-note">A note for <?= e($l['display_name']) ?> <span class="hint">optional</span></label>
                                <textarea id="borrow-note" name="note" rows="2" maxlength="500" placeholder="e.g. I could collect it at Saturday's swap"></textarea>
                            </div>
                            <button class="button" name="action" value="request">Request to borrow</button>
                            <p class="hint">They'll say yes or no. If it's yes, it's due back after the time you chose, and you'll get a reminder.</p>
                        </form>
                    <?php elseif ($borrowProblem === 'on_loan'): $onWaitlist = book_on_waitlist((int) $l['id'], (int) $user['id']); ?>
                        <form method="post" action="book-action" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="listing_id" value="<?= (int) $l['id'] ?>">
                            <?php if ($onWaitlist): ?>
                                <p>You're on the waitlist, and we'll tell you when it's back.</p>
                                <button class="button small ghost" name="action" value="waitlist_leave">Leave the waitlist</button>
                            <?php else: ?>
                                <button class="button ghost" name="action" value="waitlist_join">Tell me when it's back</button>
                                <?php if ($waitingCount = book_waitlist_count((int) $l['id'])): ?><span class="hint"><?= $waitingCount ?> waiting</span><?php endif; ?>
                            <?php endif; ?>
                        </form>
                    <?php elseif (!$user): ?>
                        <p><a class="button ghost" href="login?next=<?= e(urlencode('listing?id=' . $l['id'])) ?>">Log in to borrow it</a></p>
                    <?php else: ?>
                        <p class="meta"><?= e($borrowProblem) ?></p>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if (!$isOwner && $canBuy && $user && !$waiting): ?>
                    <p><a class="button" href="listing?id=<?= (int) $l['id'] ?>&amp;ask=buy#body">Buy</a> <span class="hint">Message <?= e($l['display_name']) ?> to arrange paying and collecting it.</span></p>
                <?php endif; ?>
                <p class="meta"><a href="bookshelf">See the whole Booknook</a></p>
            </section>
        <?php endif; ?>

        <?php if ($donation = listing_donation($l)): $charity = $donation['charity']; ?>
            <div class="donation">
                <p><strong><?= (int) $donation['percent'] ?>% of the sale price</strong>
                    <?php if ($l['price_pence']): ?>(<?= e(money((int) round($l['price_pence'] * $donation['percent'] / 100))) ?>)<?php endif; ?>
                    goes to <strong><?= e($charity['name']) ?></strong><?php if ($charity['number'] !== ''): ?>, registered charity <?= e($charity['number']) ?><?php endif; ?>.</p>
                <?php if ($charity['description'] !== ''): ?><p class="meta"><?= e($charity['description']) ?></p><?php endif; ?>
                <?php if ($charity['website'] !== ''): ?>
                    <p class="meta"><a href="<?= e($charity['website']) ?>" rel="noopener noreferrer" target="_blank">About this charity</a></p>
                <?php endif; ?>
                <?php if ($l['charity_donated_amount_pence'] !== null): ?>
                    <p class="meta">The seller confirmed <?= e(money((int) $l['charity_donated_amount_pence'])) ?> donated to this charity.</p>
                <?php else: ?>
                    <p class="meta">The seller has pledged this donation and is responsible for making it.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <dl class="facts">
            <?php if ($l['item_condition']): ?>
                <dt>Condition</dt><dd><?= e(CONDITIONS[$l['item_condition']] ?? $l['item_condition']) ?></dd>
            <?php endif; ?>
            <?php if ($l['washed']): ?>
                <dt>Washed</dt><dd>Yes, confirmed by the lister</dd>
            <?php endif; ?>
            <?php if ($l['size'] !== ''): ?>
                <dt>Size</dt><dd><?= e($l['size']) ?></dd>
            <?php endif; ?>
            <?php foreach (listing_measurements($l) as $measureKey => $measureMm): ?>
                <dt><?= e(MEASUREMENTS[$measureKey][0]) ?></dt><dd><?= e(measurement_label($measureMm)) ?> <span class="meta"><?= e(lcfirst(MEASUREMENTS[$measureKey][1])) ?></span></dd>
            <?php endforeach; ?>
            <?php if ($viewer && (int) $viewer['id'] !== (int) $l['owner_id'] && listing_fits_measurements($l, $viewer)): ?>
                <dt>Fit</dt><dd><?= tip_label('Close to your measurements', 'Every measurement it shares with the ones on Account → Sizes is within about an inch. Only you see this.', 'fit-tag', true) ?></dd>
            <?php endif; ?>
            <?php foreach ($detailFields as $key => $field): ?>
                <?php if (($value = $detailValues[$key] ?? '') !== ''): ?>
                    <dt><?= e($field['label']) ?></dt><dd><?= nl2br(e($value)) ?></dd>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php $meetups = can_view_meetups() ? listing_meetups((int) $l['id']) : []; ?>
            <?php if ($meetups): ?>
                <dt>Can bring to</dt>
                <dd>
                    <ul class="plain">
                        <?php foreach ($meetups as $m): ?>
                            <li><a href="./?meetup=<?= (int) $m['id'] ?>"><?= e($m['name']) ?></a>
                                <span class="meta"><?= e($m['kind'] === 'event' ? meetup_when($m) . ' · ' . $m['location'] : $m['location']) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                </dd>
            <?php endif; ?>
            <?php if (!empty($l['show_area']) && $l['area_shown'] !== ''): ?>
                <dt><?= $meetups ? 'Or meet around' : 'Meet around' ?></dt><dd><?= e($l['area_shown']) ?></dd>
            <?php endif; ?>
            <dt>Listed</dt><dd><?= e(nice_date($l['created_at'])) ?></dd>
        </dl>

        <div class="description"><?= nl2br(e($l['description'])) ?></div>
        <?= lift_notice((string) $l['category'], (string) $l['subcategory']) ?>

        <?php if ($bundles): ?>
            <div class="bundle-strip">
                <p><strong>Part of <?= count($bundles) === 1 ? 'a bundle' : 'these bundles' ?></strong></p>
                <ul class="bundle-list">
                    <?php foreach ($bundles as $bundle): ?><li><?= bundle_summary_link($bundle) ?></li><?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($listingOrg): // listed for an organisation: its page, not a member's ?>
        <a class="lister" href="organisation?id=<?= (int) $listingOrg['id'] ?>" aria-label="View <?= e($listingOrg['name']) ?>'s profile">
            <?php if ($listingOrg['photo'] !== null): ?>
                <img class="lister-avatar organisation-picture" src="<?= e((string) photo_thumb_url($listingOrg['photo'])) ?>" alt="">
            <?php endif; ?>
            <span>
                <strong><?= e($listingOrg['name']) ?></strong>
                <span class="meta">Organisation · <?= e(organisation_kind_name($listingOrg['kind'])) ?></span>
            </span>
            <span class="tag">View profile</span>
        </a>
        <?php else: ?>
        <a class="lister" href="member?id=<?= (int) $l['owner_id'] ?>" aria-label="View <?= e($l['display_name']) ?>'s profile">
            <?php if ($user && $l['profile_photo']): ?>
                <img class="lister-avatar" src="<?= e(profile_photo_url((int) $l['owner_id'], $l['profile_photo'])) ?>" alt="">
            <?php endif; ?>
            <span>
                <strong><?= e($l['display_name']) ?></strong>
                <?php if ($l['pronouns'] !== ''): ?><span class="pronouns">(<?= e($l['pronouns']) ?>)</span><?php endif; ?>
                <?= good_swaps_badge((int) $l['owner_id']) ?>
                <span class="meta">Member since <?= e(date('M Y', strtotime($l['member_since'] . ' UTC'))) ?></span>
                <?php // "Usually replies within…", as on their profile (only if they show when they're around). ?>
                <?php if (!empty($l['owner_shows_seen']) && function_exists('reply_time_label') && ($ownerReplyTime = reply_time_label((int) $l['owner_id'])) !== ''): ?>
                    <span class="meta reply-time"><?= e($ownerReplyTime) ?></span>
                <?php endif; ?>
            </span>
            <span class="tag">View profile</span>
        </a>
        <?php endif; ?>

        <?php if ($isOwner): ?>
            <div class="owner-actions">
                <?php if ($l['status'] === 'done'): // sold: the next one is the likely step ?>
                    <a class="button" href="listing-form?copy=<?= (int) $l['id'] ?>">List a similar item</a>
                    <a class="button ghost" href="listing-form?id=<?= (int) $l['id'] ?>">Edit</a>
                <?php else: ?>
                    <a class="button" href="listing-form?id=<?= (int) $l['id'] ?>">Edit</a>
                    <a class="button ghost" href="listing-form?copy=<?= (int) $l['id'] ?>">List another like this</a>
                <?php endif; ?>
                <form method="post" action="listing-action" class="inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                    <?php if ($l['status'] === 'stale'): ?>
                        <button class="button" name="action" value="confirm_available">Confirm still available</button>
                    <?php elseif ($l['status'] === 'active'): ?>
                        <?php if ($l['availability_reminder_at']): ?>
                            <button class="button ghost" name="action" value="confirm_available">Confirm still available</button>
                        <?php endif; ?>
                        <?php if ($l['reserved']): ?>
                            <button class="button ghost" name="action" value="unreserve">Mark as available</button>
                        <?php endif; ?>
                        <?php if (!$soldPartners && $l['kind'] !== 'lend'): // a book to borrow isn't sold ?><button class="button" name="action" value="done">Mark as sold</button><?php endif; ?>
                    <?php elseif ($l['status'] === 'done'): ?>
                        <button class="button ghost" name="action" value="reopen">Relist</button>
                    <?php endif; ?>
                </form>
                <?php // No "are you sure?": the next page offers Undo instead. ?>
                <form method="post" action="listing-action" class="inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                    <button class="button danger" name="action" value="delete">Remove listing</button>
                </form>
            </div>
            <?php if ($l['status'] === 'active'): // Reserve: for whom and until when. Opens in place, and works without JavaScript. ?>
                <details class="reserve-picker" id="reserve"<?= isset($_GET['reserve']) ? ' open' : '' ?>>
                    <summary class="button ghost"><?= $l['reserved'] ? 'Change reservation&hellip;' : 'Reserve&hellip;' ?></summary>
                    <?= render_reserve_form($l, (int) $l['owner_id'], 0, 'reserve-form', 'reserve') ?>
                </details>
            <?php endif; ?>
            <?php if ($soldPartners): // Who did it go to? Opens in place, and works without JavaScript. ?>
                <details class="sold-picker">
                    <summary class="button">Mark as sold&hellip;</summary>
                    <form method="post" action="listing-action">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                        <label for="sold_to">Who did it go to?</label>
                        <select id="sold_to" name="sold_to">
                            <?php foreach ($soldPartners as $partner): ?>
                                <option value="<?= $partner['id'] ?>"><?= e($partner['display_name']) ?></option>
                            <?php endforeach; ?>
                            <option value="0">Someone else, not through the site</option>
                        </select>
                        <label class="check"><input type="checkbox" name="tell_others" value="1" checked> Send the others who asked a short “Sorry, it's gone” message</label>
                        <p class="hint">The person you pick is told, with a link to your conversation, where you can both confirm the meet-up and say it went well.</p>
                        <button class="button" name="action" value="done">Mark as sold</button>
                    </form>
                </details>
            <?php endif; ?>
            <?php if (listing_insights_enabled() && in_array($l['status'], ['active', 'stale', 'done'], true)): // only the lister sees these (insights_lib.php) ?>
                <?php $insights = listing_insights($l);
                $insightTips = $l['status'] === 'done' ? [] : listing_insight_tips($l, $insights, insights_photo_benchmark(), isset(CATEGORY_SIZE_TYPES[$l['category']])); ?>
                <section class="listing-insights" aria-labelledby="insights-title">
                    <h2 id="insights-title">Insights <span class="hint">only you can see these</span></h2>
                    <dl class="stat-tiles">
                        <div class="stat-tile"><dt>Views this week</dt><dd><?= e(insights_number($insights['views_week'])) ?></dd><dd class="stat-tile-note"><?= e(insights_number($insights['views'])) ?> in all</dd></div>
                        <div class="stat-tile"><dt>Saved by</dt><dd><?= e(insights_number($insights['saves'])) ?></dd><dd class="stat-tile-note"><?= $insights['saves'] === 1 ? 'member' : 'members' ?></dd></div>
                        <div class="stat-tile"><dt>Messaged you</dt><dd><?= e(insights_number($insights['enquirers'])) ?></dd><dd class="stat-tile-note"><?= $insights['enquirers'] === 1 ? 'person' : 'people' ?></dd></div>
                        <?php if ($l['kind'] === 'sell'): ?>
                            <div class="stat-tile"><dt>Made an offer</dt><dd><?= e(insights_number($insights['offers'])) ?></dd><dd class="stat-tile-note"><?= $insights['offers'] === 1 ? 'person' : 'people' ?></dd></div>
                        <?php endif; ?>
                    </dl>
                    <p class="hint">Views are counted once per visit, never your own, and nobody is told you looked at theirs. Listed <?= $insights['days_live'] === 0 ? 'today' : $insights['days_live'] . ($insights['days_live'] === 1 ? ' day' : ' days') . ' ago' ?>.</p>
                    <?php if ($insightTips): ?>
                        <h3>Tips</h3>
                        <ul class="insight-tips">
                            <?php foreach ($insightTips as $tip): ?><li><?= e($tip) ?></li><?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($l['kind'] === 'swap' && $l['status'] === 'active' && swap_matches_enabled()): ?>
                        <p><a href="swap-matches">See who might swap with you</a>: members who have something you're looking for and want something you have.</p>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        <?php elseif ($user && $l['status'] === 'active' && (!$l['reserved'] || (int) $l['reserved_for'] === (int) $user['id'])): ?>
            <form class="contact" method="post" action="messages?listing=<?= (int) $l['id'] ?>&amp;with=<?= (int) $l['owner_id'] ?>">
                <?= csrf_field() ?>
                <label for="body">Message <?= e($l['display_name']) ?> to arrange a meet-up</label>
                <textarea id="body" name="body" rows="4" required maxlength="2000" placeholder="Hi! Is this still available? I could meet at…"><?= ($_GET['ask'] ?? '') === 'buy' && $l['kind'] === 'sell' ? e('Hi! I\'d like to buy “' . $l['title'] . '”. Could we meet at ') : '' ?></textarea>
                <?= render_quick_replies(false, true) ?>
                <?= render_also_ask_picker(also_ask_candidates((int) $l['owner_id'], (int) $l['id'], $user), (string) $l['display_name'], 'listing') ?>
                <button type="submit" class="button">Send message</button>
                <?php if ($l['kind'] === 'sell' && $l['price_pence'] && !$listingOrg): // organisations answer in messages, not offer cards ?>
                    <a class="button ghost" href="messages?listing=<?= (int) $l['id'] ?>&amp;with=<?= (int) $l['owner_id'] ?>#make-offer">Make an offer</a>
                <?php endif; ?>
            </form>
            <p class="safety-note">Meet somewhere public and tell a friend where you're going. Never pay in advance or with gift cards. <a href="rules#safety">Safety tips</a></p>
        <?php elseif ($l['status'] === 'active' && $l['reserved']): ?>
            <p class="safety-note">This item is reserved and isn't accepting new conversations right now.</p>
        <?php elseif ($waiting): ?>
            <p class="safety-note">You'll be able to message members once your account is ready. <a href="account-status">Check your account</a></p>
        <?php elseif (!$user): ?>
            <p><a class="button" href="login?next=<?= e(urlencode('listing?id=' . $l['id'])) ?>">Log in to message</a></p>
        <?php endif; ?>

        <?php if ($user && !$isOwner): ?>
            <div class="member-safety-actions">
                <form method="post" action="saved-action" class="inline heart-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="listing_id" value="<?= (int) $l['id'] ?>">
                    <input type="hidden" name="return" value="listing?id=<?= (int) $l['id'] ?>">
                    <button class="button small ghost favourite-text<?= $isSaved ? ' is-on' : '' ?>" name="action"
                            value="<?= $isSaved ? 'remove_listing' : 'save_listing' ?>"
                            data-favourite-listing="<?= (int) $l['id'] ?>" aria-pressed="<?= $isSaved ? 'true' : 'false' ?>"
                            data-label-on="&#9829; Favourited" data-label-off="&#9825; Favourite"><?= $isSaved ? '&#9829; Favourited' : '&#9825; Favourite' ?></button>
                </form>
                <a class="button small ghost" href="report?type=listing&amp;id=<?= (int) $l['id'] ?>">Report listing</a>
                <?php if (!$listingOrg): // an organisation's account isn't a member to report or block ?>
                <a class="button small ghost" href="report?type=member&amp;id=<?= (int) $l['owner_id'] ?>">Report member</a>
                <form method="post" action="member-action" class="inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="user_id" value="<?= (int) $l['owner_id'] ?>">
                    <input type="hidden" name="return" value="listing?id=<?= (int) $l['id'] ?>">
                    <?php if (member_is_blocking((int) $user['id'], (int) $l['owner_id'])): ?>
                        <button class="button small ghost" name="action" value="unblock">Unblock member</button>
                    <?php else: ?>
                        <button class="button small danger" name="action" value="block">Block member</button>
                    <?php endif; ?>
                </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!$isOwner && moderator_can($user, 'remove_listings')): ?>
            <div class="admin-panel">
                <strong><?= is_admin($user) ? 'Admin' : 'Moderation' ?></strong>
                <?php if ($l['owner_banned']): ?><p class="meta">The lister is suspended, so only admins can see this.</p><?php endif; ?>
                <form method="post" action="admin?tab=listings" class="inline" data-confirm="Remove this listing from the site? Existing conversations and messages will be kept.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete_listing">
                    <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                    <button class="button small danger">Remove listing</button>
                </form>
            </div>
        <?php endif; ?>
    </div>
</article>
<?php if ($similar): ?>
    <section class="similar-listings" aria-labelledby="similar-heading">
        <div class="section-head">
            <h2 id="similar-heading">More like this</h2>
            <a href="./?<?= e(http_build_query(['cat' => $l['category'], 'sub' => $l['subcategory']])) ?>">See all in <?= e(subcategory_name($l['category'], $l['subcategory'])) ?></a>
        </div>
        <div class="grid grid-row">
            <?php foreach ($similar as $s): ?>
                <?= listing_card($s) ?>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
<?php render_footer();
