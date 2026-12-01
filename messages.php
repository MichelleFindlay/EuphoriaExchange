<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
$me = (int) $user['id'];

$listingId = (int) ($_GET['listing'] ?? 0);
$withId = (int) ($_GET['with'] ?? 0);

/* ---------- A single conversation ---------- */
if ($listingId && $withId) {
    $stmt = db()->prepare('SELECT * FROM listings WHERE id = ?');
    $stmt->execute([$listingId]);
    $listing = $stmt->fetch();

    $stmt = db()->prepare('SELECT id, email, display_name, pronouns, email_notify_new_message, is_banned, approval, email_verified_at FROM users WHERE id = ?');
    $stmt->execute([$withId]);
    $other = $stmt->fetch();

    // A conversation is always between the lister and one other member.
    $ownerId = $listing ? (int) $listing['user_id'] : 0;
    $allowed = $listing && $other && $withId !== $me && ($ownerId === $me || $ownerId === $withId);
    if (!$allowed) {
        flash('error', 'That conversation doesn\'t exist.');
        redirect('messages');
    }
    $blocked = member_blocked_between($me, $withId);
    $blockingOther = member_is_blocking($me, $withId);

    $error = '';
    $body = '';
    if (is_post()) {
        verify_csrf();
        $body = input($_POST, 'body', 2000);
        if ($blocked) {
            $error = 'Messaging is unavailable because one of you has blocked the other.';
        } elseif ($body === '') {
            $error = 'Write a message first.';
        } elseif (($listing['status'] !== 'active' || $listing['reserved']) && $ownerId !== $me && !thread_exists($listingId, $me, $withId)) {
            $error = 'This listing is no longer available.';
        } elseif (($other['is_banned'] || !is_approved($other)) && !thread_exists($listingId, $me, $withId)) {
            // A lister can't use a listing to cold-message suspended or not-yet-approved accounts.
            $error = 'This member can\'t receive new messages right now.';
        } elseif (($problem = message_send_problem($user, $listingId, $withId, $body, !thread_exists($listingId, $me, $withId))) !== '') {
            $error = $problem; // brand-new account limits (see lib/scam_lib.php)
        } else {
            // Flag scam and safety risks, so the recipient sees a gentle warning under this message.
            $riskFlags = implode(',', message_risks($body, !thread_exists($listingId, $me, $withId)));
            db()->prepare('INSERT INTO messages (listing_id, sender_id, recipient_id, body, risk_flags) VALUES (?, ?, ?, ?, ?)')
                ->execute([$listingId, $me, $withId, $body, $riskFlags]);
            send_message_notification($other, $user, $listing);
            redirect("messages?listing=$listingId&with=$withId#latest");
        }
    }

    db()->prepare('UPDATE messages SET read_at = CURRENT_TIMESTAMP
                   WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND read_at IS NULL')
        ->execute([$listingId, $withId, $me]);

    $stmt = db()->prepare(
        'SELECT * FROM messages
         WHERE listing_id = ? AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
         ORDER BY id'
    );
    $stmt->execute([$listingId, $me, $withId, $withId, $me]);
    $thread = $stmt->fetchAll();
    $meetupProposals = thread_meetup_proposals($listingId, $me, $withId);
    $feedbackGiven = feedback_given_for($me, array_column($meetupProposals, 'id'));
    $proposalMeetups = proposal_meetup_options();
    $proposalSnapshot = implode('|', array_map(
        static fn (array $proposal): string => (int) $proposal['id'] . ':' . $proposal['status'] . ':'
            . (int) ($proposal['proposer_completed_at'] !== null) . ':' . (int) ($proposal['recipient_completed_at'] !== null)
            . ':' . (int) in_array((int) $proposal['id'], $feedbackGiven, true) . ':' . (int) can_give_feedback($proposal, $me, $feedbackGiven),
        $meetupProposals
    ));
    $itemStatusNotice = match ($listing['status']) {
        'removed' => 'This item was removed. Your conversation and messages are still available.',
        'done' => 'This item is no longer available because it was marked as sold. Your conversation remains available.',
        'stale' => 'This item is hidden until its availability is confirmed. Your conversation remains available.',
        'pending' => 'This item is waiting for review and is not currently available. Your conversation remains available.',
        'rejected' => 'This item is no longer available. Your conversation remains available.',
        default => $listing['reserved'] ? 'This item is reserved right now. Your conversation remains available.' : '',
    };

    $inboxThreads = message_threads_for_user($me);
    $inboxSnapshot = message_threads_snapshot($inboxThreads);
    render_header('Messages with ' . $other['display_name']);
    ?>
    <div class="message-workspace conversation-workspace">
        <aside class="message-sidebar" aria-label="Conversations">
            <h2 class="message-sidebar-title">Messages</h2>
            <div class="message-list-scroll">
                <div class="empty message-inbox-empty" id="messages-empty" <?= $inboxThreads ? 'hidden' : '' ?>>
                    <p>No conversations yet. Find something you like and message the lister to arrange a meet-up.</p>
                </div>
                <?php render_message_inbox($inboxThreads, $me, $inboxSnapshot, $listingId, $withId); ?>
            </div>
        </aside>
        <section class="message-conversation" aria-label="Conversation">
    <a class="message-mobile-back" href="messages">&larr; All messages</a>
    <div class="thread-head">
        <h1><a href="member?id=<?= (int) $other['id'] ?>"><?= e($other['display_name']) ?></a> <?php if ($other['pronouns'] !== ''): ?><span class="pronouns">(<?= e($other['pronouns']) ?>)</span><?php endif; ?></h1>
        <p>About:
            <?php if ($listing['status'] === 'removed' || ($listing['status'] !== 'active' && $ownerId !== $me)): ?>
                <?= e($listing['title']) ?>
            <?php else: ?>
                <a href="listing?id=<?= (int) $listing['id'] ?>"><?= e($listing['title']) ?></a>
            <?php endif; ?>
            <span class="tag" id="thread-item-status-tag" <?= $listing['status'] === 'active' && !$listing['reserved'] ? 'hidden' : '' ?>>
                <?= e(match ($listing['status']) {
                    'removed' => 'removed',
                    'done' => 'sold',
                    'stale' => 'needs confirmation',
                    'pending' => 'under review',
                    'rejected' => 'unavailable',
                    default => $listing['reserved'] ? 'reserved' : '',
                }) ?>
            </span>
        </p>
        <div class="member-safety-actions">
            <a class="button small ghost" href="report?type=member&amp;id=<?= (int) $withId ?>">Report member</a>
            <form method="post" action="member-action" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="user_id" value="<?= (int) $withId ?>">
                <input type="hidden" name="return" value="messages?listing=<?= (int) $listingId ?>&amp;with=<?= (int) $withId ?>">
                <?php if ($blockingOther): ?>
                    <button class="button small ghost" name="action" value="unblock">Unblock member</button>
                <?php else: ?>
                    <button class="button small danger" name="action" value="block">Block member</button>
                <?php endif; ?>
            </form>
        </div>
    </div>
    <p class="flash flash-info thread-item-status" id="thread-item-status" role="status" <?= $itemStatusNotice === '' ? 'hidden' : '' ?>><?= e($itemStatusNotice) ?></p>
    <?php if ($ownerId === $me && in_array($listing['status'], ['active', 'stale'], true)): ?>
        <form method="post" action="listing-action" class="owner-actions thread-listing-actions">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int) $listing['id'] ?>">
            <input type="hidden" name="with" value="<?= (int) $withId ?>">
            <?php if ($listing['status'] === 'stale'): ?>
                <button class="button" name="action" value="confirm_available">Confirm still available</button>
            <?php elseif ($listing['reserved']): ?>
                <button class="button ghost" name="action" value="unreserve">Mark as available</button>
            <?php else: ?>
                <button class="button ghost" name="action" value="reserve">Mark as reserved</button>
            <?php endif; ?>
            <button class="button" name="action" value="done">Mark as sold</button>
        </form>
    <?php endif; ?>

    <p class="hint message-poll-status" id="message-poll-status" role="status" hidden></p>
    <ol class="thread" id="message-thread" aria-live="polite" aria-relevant="additions"
        data-listing-id="<?= (int) $listingId ?>" data-with-id="<?= (int) $withId ?>"
        data-csrf="<?= e(csrf_token()) ?>" data-last-id="<?= $thread ? (int) $thread[count($thread) - 1]['id'] : 0 ?>"
        data-user-id="<?= $me ?>" data-other-name="<?= e($other['display_name']) ?>">
        <?php foreach ($thread as $i => $m): $mine = (int) $m['sender_id'] === $me; ?>
            <li class="bubble <?= $mine ? 'mine' : 'theirs' ?>" data-message-id="<?= (int) $m['id'] ?>" <?= $i === count($thread) - 1 ? 'id="latest"' : '' ?>>
                <div class="bubble-body"><?= e($m['body']) ?></div>
                <div class="bubble-meta"><?= $mine ? 'You' : e($other['display_name']) ?> · <?= e(nice_date($m['created_at'])) ?></div>
                <?php if (!$mine && ($warning = message_risk_warning((string) ($m['risk_flags'] ?? ''))) !== ''): ?>
                    <p class="message-warning" role="note"><span aria-hidden="true">&#9888;</span> <?= e($warning) ?></p>
                <?php endif; ?>
                <?php if (!$mine): ?><a class="message-report-link" href="report?type=message&amp;id=<?= (int) $m['id'] ?>">Report message</a><?php endif; ?>
            </li>
        <?php endforeach; ?>
        <?php if (!$thread): ?>
            <li class="empty">No messages yet. Say hello!</li>
        <?php endif; ?>
    </ol>

    <?php if ($blocked): ?>
        <p class="flash flash-info">Messaging is unavailable because one of you has blocked the other.</p>
    <?php else: ?>
        <form class="reply" method="post">
            <?= csrf_field() ?>
            <?php if ($error): ?><p class="field-error"><?= e($error) ?></p><?php endif; ?>
            <label for="body" class="sr-only">Reply</label>
            <textarea id="body" name="body" rows="3" maxlength="2000" required placeholder="Write a message…"><?= e($body) ?></textarea>
            <button type="submit" class="button">Send</button>
        </form>
    <?php endif; ?>
    <p class="safety-note">Meeting up? Pick somewhere public and tell a friend. <a href="rules#safety">Safety tips</a></p>
    <details class="meetup-disclosure">
        <summary class="button small ghost">Set meet-up plans</summary>
    <section class="meetup-proposal-panel" id="meetup-proposals"
             data-listing-id="<?= (int) $listingId ?>" data-with-id="<?= (int) $withId ?>"
             data-user-id="<?= $me ?>" data-csrf="<?= e(csrf_token()) ?>" data-blocked="<?= $blocked ? '1' : '0' ?>"
             data-proposal-snapshot="<?= e($proposalSnapshot) ?>">
        <h2>Meet-up plans</h2>
        <p class="safety-note">Whenever possible, arrange to meet at an official event listed on the site. These public, organised meet-ups are a safer option.</p>
        <div class="meetup-proposal-list" id="meetup-proposal-list" aria-live="polite">
            <?php foreach ($meetupProposals as $proposal): ?>
                <article class="meetup-proposal">
                    <p><strong><?= e($proposal['proposer_name']) ?></strong> proposed
                        <?= e(meetup_proposal_when($proposal['starts_at'])) ?> at <strong><?= e($proposal['location']) ?></strong>
                        <span class="tag"><?= e(ucfirst($proposal['status'])) ?></span></p>
                    <?php if ($proposal['meetup_name'] !== ''): ?><p class="meta">Official site event: <strong><?= e($proposal['meetup_name']) ?></strong></p><?php endif; ?>
                    <?php if ($proposal['note'] !== ''): ?><p><?= nl2br(e($proposal['note'])) ?></p><?php endif; ?>
                    <?php if ($proposal['status'] === 'pending'): ?>
                        <?php if (!$blocked && (int) $proposal['recipient_id'] === $me): ?>
                            <?php foreach (['accept' => 'Accept', 'decline' => 'Decline'] as $proposalAction => $label): ?>
                                <form method="post" action="meetup-proposal" class="inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                                    <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                                    <input type="hidden" name="proposal_id" value="<?= (int) $proposal['id'] ?>">
                                    <button class="button small <?= $proposalAction === 'decline' ? 'ghost' : '' ?>" name="action" value="<?= e($proposalAction) ?>"><?= e($label) ?></button>
                                </form>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <form method="post" action="meetup-proposal" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                            <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                            <input type="hidden" name="proposal_id" value="<?= (int) $proposal['id'] ?>">
                            <button class="button small ghost" name="action" value="cancel">Cancel plan</button>
                        </form>
                    <?php elseif ($proposal['status'] === 'accepted'): ?>
                        <?php $myCompletionColumn = (int) $proposal['proposer_id'] === $me ? 'proposer_completed_at' : 'recipient_completed_at'; ?>
                        <?php if (!$blocked && $proposal[$myCompletionColumn] === null): ?>
                            <form method="post" action="meetup-proposal" class="inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                                <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                                <input type="hidden" name="proposal_id" value="<?= (int) $proposal['id'] ?>">
                                <button class="button small" name="action" value="complete">Confirm exchange complete</button>
                            </form>
                        <?php elseif ($proposal[$myCompletionColumn] !== null): ?>
                            <p class="meta">You confirmed this exchange complete.</p>
                        <?php endif; ?>
                        <?php if ($proposal['proposer_completed_at'] === null || $proposal['recipient_completed_at'] === null): ?>
                            <form method="post" action="meetup-proposal" class="inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                                <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                                <input type="hidden" name="proposal_id" value="<?= (int) $proposal['id'] ?>">
                                <button class="button small ghost" name="action" value="cancel">Cancel plan</button>
                            </form>
                            <?php if (!$blocked && $proposal[$myCompletionColumn] === null): ?><p class="meta">Both members must confirm before the exchange is marked complete.</p><?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if (!$blocked && can_give_feedback($proposal, $me, $feedbackGiven)): ?>
                        <form method="post" action="meetup-proposal" class="inline went-well">
                            <?= csrf_field() ?>
                            <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                            <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                            <input type="hidden" name="proposal_id" value="<?= (int) $proposal['id'] ?>">
                            <button class="button small ghost" name="action" value="went_well">&#10003; This swap went well</button>
                        </form>
                        <p class="meta">Optional. Their profile only shows a count of good swaps. There are no ratings or reviews.</p>
                    <?php elseif (in_array((int) $proposal['id'], $feedbackGiven, true)): ?>
                        <p class="meta">&#10003; You said this swap went well.</p>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
        <?php if ($blocked): ?>
            <p class="safety-note">Meet-up proposals are unavailable because one of you has blocked the other.</p>
        <?php else: ?>
            <?php
            // A custom date, time and place is only offered if the seller said they're happy to meet
            // somewhere other than an organised event (the listing's "meet around" option).
            // The seller can always suggest one themselves.
            $customAllowed = (int) $listing['user_id'] === $me || !empty($listing['show_area']);
            ?>
            <?php if (!$customAllowed && !$proposalMeetups): ?>
                <p class="flash flash-info">The seller meets at organised events and places only, and there are none coming up just now.
                    Ask them by message, or check <a href="meetups">events &amp; places</a>.</p>
            <?php else: ?>
            <form method="post" action="meetup-proposal" class="meetup-proposal-form">
                <?= csrf_field() ?>
                <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                <?php if (!$customAllowed): ?>
                    <p class="hint">The seller meets at organised events and places only, so choose one of the site's events.</p>
                <?php endif; ?>
                <?php if ($proposalMeetups): ?>
                    <label for="proposal-event">Choose an official site event <span class="hint"><?= $customAllowed ? 'Recommended' : 'Required' ?></span></label>
                    <select id="proposal-event" name="meetup_id" <?= $customAllowed ? '' : 'required' ?>>
                        <?php if ($customAllowed): ?><option value="0">Or suggest a different public place</option><?php endif; ?>
                        <?php foreach ($proposalMeetups as $meetup): ?>
                            <option value="<?= (int) $meetup['id'] ?>">
                                <?= e($meetup['name'] . ' · ' . $meetup['proposal_starts_at']->format('D j M Y, H:i') . ' · ' . $meetup['location']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="hint">Selecting an event uses its listed date, time and venue.<?= $customAllowed ? ' Leave it unselected to suggest your own public place and time, or' : ' You can also' ?> <a href="meetups">browse all site events</a>.</p>
                <?php endif; ?>
                <?php if ($customAllowed): ?>
                <label for="proposal-time">Propose a date and time <span class="hint">Site local time<?= $proposalMeetups ? ' · custom place only' : '' ?></span></label>
                <input id="proposal-time" name="starts_at" type="datetime-local" <?= $proposalMeetups ? '' : 'required' ?>>
                <label for="proposal-location">Public meeting place<?= $proposalMeetups ? ' · custom place only' : '' ?></label>
                <input id="proposal-location" name="location" maxlength="200" <?= $proposalMeetups ? '' : 'required' ?> placeholder="e.g. an official event or busy public venue">
                <?php endif; ?>
                <label for="proposal-note">Note <span class="hint">Optional</span></label>
                <textarea id="proposal-note" name="note" rows="2" maxlength="500"></textarea>
                <button class="button" name="action" value="propose">Propose meet-up</button>
            </form>
            <?php endif; ?>
        <?php endif; ?>
        <p class="safety-note">Keep plans public, don’t share your home address, and tell someone you trust where you’re going. <a href="rules#safety">Safety tips</a></p>
    </section>
    </details>
        </section>
    </div>
    <?php
    // ---------- Offers (items for sale) ----------
    $buyerId = $ownerId === $me ? $withId : $me;
    $offers = thread_offers($listingId, $buyerId);
    $agreed = accepted_offer($listingId, $buyerId);
    $iAmBuyer = $buyerId === $me;
    $offerReason = $iAmBuyer ? offer_unavailable_reason($listing, $me) : 'seller';
    ?>
    <?php if ($listing['kind'] === 'sell' || $offers): ?>
    <section class="offer-panel" id="offers" data-offers-snapshot="<?= e(offers_snapshot($listingId, $buyerId)) ?>">
        <h2>Offers</h2>
        <?php if ($agreed): ?>
            <p class="agreed-price"><strong>Agreed price: <?= e(money((int) $agreed['amount_pence'])) ?></strong>
                <span class="meta">(asking <?= e(money((int) $listing['price_pence'])) ?>)</span></p>
        <?php endif; ?>
        <?php if ($offers): ?>
            <ol class="offer-list">
                <?php foreach ($offers as $o):
                    $byMe = $o['made_by'] === ($iAmBuyer ? 'buyer' : 'seller');
                    $who = $byMe ? 'You' : $other['display_name']; ?>
                    <li class="offer offer-<?= e($o['status']) ?>">
                        <p><strong><?= e($who) ?></strong> <?= $o['parent_id'] ? 'suggested' : 'offered' ?>
                            <strong class="offer-amount"><?= e(money((int) $o['amount_pence'])) ?></strong>
                            <span class="tag"><?= e(OFFER_STATUSES[$o['status']]) ?></span>
                            <span class="meta"><?= e(nice_date($o['created_at'])) ?></span></p>
                        <?php if ($o['status'] === 'pending' && !$blocked): ?>
                            <?php if ($byMe): ?>
                                <form method="post" action="offer-action" class="inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                                    <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                                    <input type="hidden" name="offer_id" value="<?= (int) $o['id'] ?>">
                                    <button class="button small ghost" name="action" value="withdraw">Withdraw</button>
                                </form>
                                <p class="meta">Waiting for <?= e($other['display_name']) ?> to reply. Offers expire after <?= OFFER_EXPIRY_HOURS ?> hours.</p>
                            <?php else: ?>
                                <div class="offer-actions">
                                    <form method="post" action="offer-action" class="inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                                        <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                                        <input type="hidden" name="offer_id" value="<?= (int) $o['id'] ?>">
                                        <button class="button small" name="action" value="accept">Accept <?= e(money((int) $o['amount_pence'])) ?></button>
                                        <button class="button small ghost" name="action" value="decline">Decline</button>
                                    </form>
                                    <form method="post" action="offer-action" class="offer-counter">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                                        <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                                        <input type="hidden" name="offer_id" value="<?= (int) $o['id'] ?>">
                                        <label class="sr-only" for="counter-<?= (int) $o['id'] ?>">Your price</label>
                                        <span class="money-input"><span><?= e(config('currency')) ?></span>
                                            <input id="counter-<?= (int) $o['id'] ?>" name="amount" inputmode="decimal" placeholder="Your price" required></span>
                                        <button class="button small ghost" name="action" value="counter">Suggest this price</button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
        <?php if ($iAmBuyer && $offerReason === '' && !$blocked): ?>
            <form method="post" action="offer-action" class="make-offer">
                <?= csrf_field() ?>
                <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                <label for="offer-amount">Make an offer <span class="hint">asking price <?= e(money((int) $listing['price_pence'])) ?></span></label>
                <div class="code-form">
                    <span class="money-input"><span><?= e(config('currency')) ?></span>
                        <input id="offer-amount" name="amount" inputmode="decimal" placeholder="e.g. 6" required></span>
                    <button class="button" name="action" value="make">Send offer</button>
                </div>
                <p class="hint">The seller can accept, decline or suggest another price. If they accept, the item is reserved for you and you pay when you meet.</p>
            </form>
        <?php elseif (!$offers && !$iAmBuyer): ?>
            <p class="meta">If <?= e($other['display_name']) ?> makes an offer, you can accept, decline or suggest another price here.</p>
        <?php endif; ?>
        <p class="hint offer-updated" id="offer-updated" role="status" hidden>The offers have changed. <a href="#offers" id="offer-refresh">Refresh to see them</a></p>
    </section>
    <?php endif; ?>

    <?php
    render_footer();
    exit;
}

/* ---------- Inbox ---------- */
$threads = message_threads_for_user($me);
$threadSnapshot = message_threads_snapshot($threads);
render_header('Messages');
?>
<h1>Messages</h1>
<p class="hint message-poll-status" id="message-poll-status" role="status" hidden></p>
<div class="message-workspace inbox-workspace">
    <aside class="message-sidebar" aria-label="Conversations">
        <h2 class="message-sidebar-title">Conversations</h2>
        <div class="message-list-scroll">
            <div class="empty message-inbox-empty" id="messages-empty" <?= $threads ? 'hidden' : '' ?>>
                <p>No conversations yet. Find something you like and message the lister to arrange a meet-up.</p>
                <p><a class="button" href="./">Browse listings</a></p>
            </div>
            <?php render_message_inbox($threads, $me, $threadSnapshot); ?>
        </div>
    </aside>
    <section class="message-placeholder" aria-label="No conversation selected">
        <h2>Choose a conversation</h2>
        <p>Your messages will appear here. Select a conversation to view or reply.</p>
    </section>
</div>
<?php
render_footer();

function message_threads_for_user(int $me): array
{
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
    return $stmt->fetchAll();
}

function message_threads_snapshot(array $threads): string
{
    return implode('|', array_map(
        static fn (array $thread): string => implode(':', [
            (int) $thread['listing_id'], (int) $thread['other_id'], (int) $thread['last_id'],
            (int) $thread['unread'], $thread['status'], (int) $thread['reserved'],
        ]),
        $threads
    ));
}

function render_message_inbox(
    array $threads,
    int $me,
    string $snapshot,
    int $activeListing = 0,
    int $activeOther = 0
): void {
    ?>
    <ul class="inbox" id="message-inbox" data-csrf="<?= e(csrf_token()) ?>"
        data-active-listing-id="<?= $activeListing ?>" data-active-other-id="<?= $activeOther ?>"
        data-snapshot="<?= e($snapshot) ?>" <?= !$threads ? 'hidden' : '' ?>>
        <?php foreach ($threads as $t):
            $active = (int) $t['listing_id'] === $activeListing && (int) $t['other_id'] === $activeOther; ?>
            <li class="<?= $t['unread'] ? 'unread ' : '' ?><?= $active ? 'active' : '' ?>">
                <a href="messages?listing=<?= (int) $t['listing_id'] ?>&amp;with=<?= (int) $t['other_id'] ?>"<?= $active ? ' aria-current="page"' : '' ?>>
                    <span class="message-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($t['display_name'], 0, 1))) ?></span>
                    <span class="message-details">
                        <span class="who"><?= e($t['display_name']) ?>
                            <?php if ($t['unread']): ?><span class="badge"><?= (int) $t['unread'] ?></span><?php endif; ?>
                        </span>
                        <span class="about"><?= e($t['title']) ?><?= match ($t['status']) {
                            'removed' => ' (removed)',
                            'done' => ' (sold)',
                            'stale' => ' (needs confirmation)',
                            'pending', 'rejected' => ' (unavailable)',
                            default => $t['reserved'] ? ' (reserved)' : '',
                        } ?></span>
                        <span class="preview"><?= (int) $t['sender_id'] === $me ? 'You: ' : '' ?><?= e(mb_strimwidth($t['body'], 0, 90, '…')) ?></span>
                    </span>
                    <span class="when"><?= e(nice_date($t['created_at'])) ?></span>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php
}

function thread_exists(int $listingId, int $a, int $b): bool
{
    $stmt = db()->prepare(
        'SELECT 1 FROM messages WHERE listing_id = ?
         AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?)) LIMIT 1'
    );
    $stmt->execute([$listingId, $a, $b, $b, $a]);
    return (bool) $stmt->fetchColumn();
}
