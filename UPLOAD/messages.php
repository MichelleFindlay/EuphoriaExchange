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

    $stmt = db()->prepare('SELECT id, email, display_name, pronouns, email_notify_new_message, is_banned, approval, email_verified_at, listings_paused_at, away_message FROM users WHERE id = ?');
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
    // How many of the latest messages to show (50 at a time; see "Show earlier messages").
    $showCount = MESSAGES_PER_PAGE * max(1, min(40, (int) ($_GET['pages'] ?? 1)));
    // The lister is taking a break: existing conversations carry on, but no new ones start.
    $ownerPaused = $ownerId !== $me && listings_paused($other);

    $error = '';
    $body = '';
    // What's typed in the reply box is kept in this browser until it's sent, so being signed out
    // or losing the connection doesn't lose a long message (see "drafts" in js/app.js).
    $draftKey = 'message:' . $me . ':l' . $listingId . 'w' . $withId;
    if (is_post()) {
        verify_csrf();
        $body = input($_POST, 'body', 2000);
        // A quick reply button pressed without JavaScript (with it, the text goes into the box to check first).
        if ($body === '' && ($quick = input($_POST, 'quick', 20)) !== '') {
            $body = quick_reply_text($quick, $ownerId === $me);
        }
        // Photos ("here's the label"), stored like listing photos, with their metadata removed.
        $photoUploads = message_photo_uploads(); // each with its description for screen readers
        if ($blocked) {
            $error = 'Messaging is unavailable because one of you has blocked the other.';
        } elseif ($body === '' && !$photoUploads) {
            $error = 'Write a message or add a photo first.';
        } elseif (($listing['status'] !== 'active' || $listing['reserved']) && $ownerId !== $me && !thread_exists($listingId, $me, $withId)) {
            $error = 'This listing is no longer available.';
        } elseif ($ownerPaused && !thread_exists($listingId, $me, $withId)) {
            $error = $other['display_name'] . ' is taking a break and isn\'t starting new conversations right now.';
        } elseif (($other['is_banned'] || !is_approved($other)) && !thread_exists($listingId, $me, $withId)) {
            // A lister can't use a listing to cold-message suspended or not-yet-approved accounts.
            $error = 'This member can\'t receive new messages right now.';
        } elseif (($problem = message_photo_problem($user, count($photoUploads))) !== '') {
            $error = $problem; // no photos from brand-new accounts, and only a few at a time
        } elseif (($problem = message_send_problem($user, $listingId, $withId, $body, !thread_exists($listingId, $me, $withId))) !== '') {
            $error = $problem; // brand-new account limits (see lib/community/scam_lib.php)
        } else {
            $photoFiles = [];
            try {
                $photoFiles = store_photos(array_column($photoUploads, 'file'));
            } catch (RuntimeException $ex) {
                $error = $ex->getMessage();
            }
        }
        if ($error === '') {
            // Flag scam and safety risks, so the recipient sees a gentle warning under this message.
            $riskFlags = implode(',', message_risks($body, !thread_exists($listingId, $me, $withId)));
            // A buyer can ask about other items from the same seller, or a whole bundle, in this one conversation.
            $listingRefs = $ownerId !== $me ? valid_listing_refs($_POST['also'] ?? null, $ownerId, $listingId) : [];
            $bundleRef = $ownerId !== $me ? valid_message_bundle($_POST['bundle_id'] ?? null, $ownerId, $listingId) : null;
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $pdo->prepare('INSERT INTO messages (listing_id, sender_id, recipient_id, body, risk_flags, listing_refs, bundle_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$listingId, $me, $withId, $body, $riskFlags, implode(',', $listingRefs), $bundleRef]);
                save_message_photos((int) $pdo->lastInsertId(), array_map(
                    static fn (string $file, int $i): array => ['file' => $file, 'alt' => $photoUploads[$i]['alt'] ?? ''],
                    $photoFiles, array_keys($photoFiles)
                ));
                $pdo->commit();
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                foreach ($photoFiles as $file) {
                    delete_photo($file);
                }
                throw $ex;
            }
            foreach ($photoFiles as $file) {
                photo_thumbnail_path($file, 'small', true); // the small copy shown in the conversation
            }
            send_message_notification($other, $user, $listing);
            $_SESSION['clear_drafts'][] = $draftKey; // sent, so the browser can forget its copy
            redirect("messages?listing=$listingId&with=$withId#latest");
        }
    }

    db()->prepare('UPDATE messages SET read_at = CURRENT_TIMESTAMP
                   WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND read_at IS NULL')
        ->execute([$listingId, $withId, $me]);

    $stmt = db()->prepare(
        'SELECT * FROM messages
         WHERE listing_id = ? AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
         ORDER BY id DESC LIMIT ' . ($showCount + 1)
    );
    $stmt->execute([$listingId, $me, $withId, $withId, $me]);
    // Long conversations load the latest messages first; "Show earlier messages" adds more.
    $thread = $stmt->fetchAll();
    $hasEarlier = count($thread) > $showCount;
    $thread = array_reverse(array_slice($thread, 0, $showCount));
    $isArchived = $thread && thread_is_archived($me, $listingId, $withId, (string) $thread[count($thread) - 1]['created_at'], (string) $listing['status']);
    $messageRefs = message_refs_for($thread, $me);
    $messagePhotos = message_photos_for(array_column($thread, 'id'));
    $threadHasBundle = (bool) array_filter(array_column($thread, 'bundle_id'));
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

    $inboxThreads = message_threads_for_user($me, $isArchived);
    $inboxSnapshot = message_threads_snapshot($inboxThreads);
    // Meet-ups to check in about ("Did it go OK?"), and ones where "This swap went well" can follow a "Yes".
    $checkinsDue = $blocked ? [] : array_values(array_filter($meetupProposals, static fn (array $p): bool => checkin_due($p, $me)));
    $wentWellNext = $blocked ? [] : array_values(array_filter($meetupProposals, static fn (array $p): bool =>
        ($p[checkin_column($p, $me) ?? 'proposer_checkin'] ?? null) === 'ok' && can_give_feedback($p, $me, $feedbackGiven)));
    render_header('Messages with ' . $other['display_name']);
    ?>
    <div class="message-workspace conversation-workspace">
        <aside class="message-sidebar" aria-label="Conversations">
            <h2 class="message-sidebar-title"><?= $isArchived ? 'Archived' : 'Messages' ?></h2>
            <div class="message-list-scroll">
                <div class="empty message-inbox-empty" id="messages-empty" <?= $inboxThreads ? 'hidden' : '' ?>>
                    <p><?= $isArchived ? 'No archived conversations.' : 'No conversations yet. Find something you like and message the lister to arrange a meet-up.' ?></p>
                </div>
                <?php render_message_inbox($inboxThreads, $me, $inboxSnapshot, $listingId, $withId, $isArchived); ?>
            </div>
        </aside>
        <section class="message-conversation" aria-label="Conversation">
    <a class="message-mobile-back" href="messages<?= $isArchived ? '?view=archived' : '' ?>">&larr; <?= $isArchived ? 'Archived conversations' : 'All messages' ?></a>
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
            <form method="post" action="conversation-action" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                <?php if ($isArchived): ?>
                    <button class="button small ghost" name="action" value="unarchive">Move back to inbox</button>
                <?php elseif ($thread): ?>
                    <button class="button small ghost" name="action" value="archive">Archive conversation</button>
                <?php endif; ?>
            </form>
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
    <?php if (listings_paused($other)): $otherAway = away_message($other); ?>
        <p class="flash flash-info away-notice"><?= e($other['display_name']) ?> is taking a break, so they may be slow to reply.<?php if ($otherAway !== ''): ?>
            <span class="away-message">Their away message: “<?= e($otherAway) ?>”</span><?php endif; ?></p>
    <?php endif; ?>
    <?php if ($isArchived): ?>
        <p class="flash flash-info">This conversation is archived. It comes back to your inbox if either of you sends a new message.</p>
    <?php endif; ?>
    <?php foreach ($checkinsDue as $i => $proposal): ?>
        <section class="checkin-box"<?= $i === 0 ? ' id="checkin"' : '' ?> aria-labelledby="checkin-title-<?= (int) $proposal['id'] ?>">
            <h2 id="checkin-title-<?= (int) $proposal['id'] ?>">How did your meet-up go?</h2>
            <p>You planned to meet <?= e($other['display_name']) ?> on <?= e(meetup_proposal_when($proposal['starts_at'])) ?> at <?= e($proposal['location']) ?>.
                Your answer is private: <?= e($other['display_name']) ?> won't see it.</p>
            <div class="checkin-actions">
                <form method="post" action="meetup-proposal" class="inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                    <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                    <input type="hidden" name="proposal_id" value="<?= (int) $proposal['id'] ?>">
                    <button class="button small" name="action" value="checkin_ok">Yes, it went OK</button>
                    <button class="button small ghost" name="action" value="checkin_missed">It didn't happen</button>
                </form>
                <a class="button small danger" href="report?type=member&amp;id=<?= (int) $withId ?>&amp;proposal=<?= (int) $proposal['id'] ?>">Report a problem</a>
            </div>
            <?php if ($proposal['status'] === 'accepted' && $proposal[(int) $proposal['proposer_id'] === $me ? 'proposer_completed_at' : 'recipient_completed_at'] === null): ?>
                <p class="hint">“Yes” also confirms the exchange is complete.</p>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <?php foreach ($wentWellNext as $proposal): ?>
        <section class="checkin-box is-done">
            <p><strong>Glad it went well.</strong> Would you like to say so? Their profile only shows a count of good swaps, with no ratings or reviews.</p>
            <form method="post" action="meetup-proposal" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                <input type="hidden" name="proposal_id" value="<?= (int) $proposal['id'] ?>">
                <button class="button small" name="action" value="went_well">&#10003; This swap went well</button>
            </form>
        </section>
    <?php endforeach; ?>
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
            <input type="hidden" name="sold_to" value="<?= (int) $withId ?>">
            <button class="button" name="action" value="done">Mark as sold to <?= e($other['display_name']) ?></button>
            <label class="check thread-tell-others"><input type="checkbox" name="tell_others" value="1" checked> If I mark it sold, send the others who asked a short “Sorry, it's gone” message</label>
        </form>
    <?php endif; ?>

    <p class="hint message-poll-status" id="message-poll-status" role="status" hidden></p>
    <?php if ($hasEarlier): ?>
        <p class="earlier-messages"><a class="button small ghost" href="messages?listing=<?= (int) $listingId ?>&amp;with=<?= (int) $withId ?>&amp;pages=<?= intdiv($showCount, MESSAGES_PER_PAGE) + 1 ?>#message-thread">Show earlier messages</a></p>
    <?php endif; ?>
    <ol class="thread" id="message-thread" aria-live="polite" aria-relevant="additions"
        data-listing-id="<?= (int) $listingId ?>" data-with-id="<?= (int) $withId ?>"
        data-csrf="<?= e(csrf_token()) ?>" data-last-id="<?= $thread ? (int) $thread[count($thread) - 1]['id'] : 0 ?>"
        data-user-id="<?= $me ?>" data-other-name="<?= e($other['display_name']) ?>">
        <?php foreach ($thread as $i => $m): $mine = (int) $m['sender_id'] === $me; ?>
            <li class="bubble <?= $mine ? 'mine' : 'theirs' ?>" data-message-id="<?= (int) $m['id'] ?>" <?= $i === count($thread) - 1 ? 'id="latest"' : '' ?>>
                <?php if ($m['body'] !== ''): ?><div class="bubble-body"><?= e($m['body']) ?></div><?php endif; ?>
                <?= render_message_photos($messagePhotos[(int) $m['id']] ?? [], $mine ? 'you' : (string) $other['display_name']) ?>
                <?= render_message_refs($messageRefs[(int) $m['id']] ?? null) ?>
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
        <form class="reply" method="post" enctype="multipart/form-data" data-draft="<?= e($draftKey) ?>" <?= is_post() ? '' : 'data-draft-restore' ?>>
            <?= csrf_field() ?>
            <?php if ($error): ?><p class="field-error"><?= e($error) ?></p><?php endif; ?>
            <?= render_quick_replies($ownerId === $me) ?>
            <label for="body" class="sr-only">Reply</label>
            <textarea id="body" name="body" rows="3" maxlength="2000" placeholder="Write a message…"><?= e($body) ?></textarea>
            <?php if (message_photo_problem($user, 1) === ''): ?>
                <details class="message-photo-picker"<?= $error !== '' && !empty($photoUploads) ? ' open' : '' ?>>
                    <summary>Add photos</summary>
                    <p class="hint">Up to <?= MESSAGE_PHOTOS_MAX ?>, e.g. the label or a mark. Only <?= e($other['display_name']) ?> can see them. Location and other hidden details are removed before they're sent.</p>
                    <?php for ($p = 1; $p <= MESSAGE_PHOTOS_MAX; $p++): ?>
                        <fieldset class="message-photo-row">
                            <legend>Photo <?= $p ?></legend>
                            <label for="message_photo_<?= $p ?>" class="sr-only">Choose photo <?= $p ?></label>
                            <input id="message_photo_<?= $p ?>" name="message_photos[]" type="file" accept="image/jpeg,image/png,image/webp,image/gif">
                            <label for="message_photo_alt_<?= $p ?>">Describe this photo <span class="hint">optional, for people who use screen readers</span></label>
                            <input id="message_photo_alt_<?= $p ?>" name="message_photo_alt[]" maxlength="<?= MESSAGE_PHOTO_ALT_MAX ?>" placeholder="e.g. The care label, size 14" autocomplete="off">
                        </fieldset>
                    <?php endfor; ?>
                </details>
            <?php endif; ?>
            <?php if ($ownerId !== $me && !$ownerPaused): ?>
                <?= render_also_ask_picker(also_ask_candidates($ownerId, $listingId, $user), (string) $other['display_name'], 'reply') ?>
            <?php endif; ?>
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
        <h2>Meet-up plans <?= help_tip('Meet-up plans', 'Propose a date, time and public place, or one of the site\'s events. Both of you confirm when the exchange is done, and we\'ll check in privately afterwards.', 'meet-up-plans') ?></h2>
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
        <?php if ($threadHasBundle): ?>
            <p class="hint">Offers here are for “<?= e($listing['title']) ?>” on its own. For the bundle, agree a price by message.</p>
        <?php endif; ?>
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

/* ---------- Inbox (or the archive) ---------- */
$showArchived = ($_GET['view'] ?? '') === 'archived';
$threads = message_threads_for_user($me, $showArchived);
$threadSnapshot = message_threads_snapshot($threads);
$archivedCount = $showArchived ? count($threads) : archived_thread_count($me);
render_header($showArchived ? 'Archived messages' : 'Messages');
?>
<h1><?= $showArchived ? 'Archived messages' : 'Messages' ?></h1>
<nav class="message-views" aria-label="Message folders">
    <a href="messages" <?= $showArchived ? '' : 'aria-current="page"' ?>>Inbox</a>
    <a href="messages?view=archived" <?= $showArchived ? 'aria-current="page"' : '' ?>>Archived <span class="count"><?= $archivedCount ?></span></a>
</nav>
<?php if ($showArchived): ?>
    <p class="hint">Archived conversations are hidden from your inbox but nothing is deleted, and the other member isn't told. A new message from either of you brings a conversation back.<?php if (auto_archive_days()): ?> Conversations about sold or removed items are archived automatically after <?= auto_archive_days() ?> days without new messages.<?php endif; ?></p>
<?php endif; ?>
<p class="hint message-poll-status" id="message-poll-status" role="status" hidden></p>
<div class="message-workspace inbox-workspace">
    <aside class="message-sidebar" aria-label="Conversations">
        <h2 class="message-sidebar-title"><?= $showArchived ? 'Archived' : 'Conversations' ?></h2>
        <div class="message-list-scroll">
            <div class="empty message-inbox-empty" id="messages-empty" <?= $threads ? 'hidden' : '' ?>>
                <?php if ($showArchived): ?>
                    <p>No archived conversations. Open a conversation and choose “Archive conversation” to tidy it away.</p>
                <?php else: ?>
                    <p>No conversations yet. Find something you like and message the lister to arrange a meet-up.</p>
                    <p><a class="button" href="./">Browse listings</a></p>
                <?php endif; ?>
            </div>
            <?php render_message_inbox($threads, $me, $threadSnapshot, 0, 0, $showArchived); ?>
        </div>
    </aside>
    <section class="message-placeholder" aria-label="No conversation selected">
        <h2>Choose a conversation</h2>
        <p>Your messages will appear here. Select a conversation to view or reply.</p>
    </section>
</div>
<?php
render_footer();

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
    int $activeOther = 0,
    bool $archived = false
): void {
    ?>
    <ul class="inbox" id="message-inbox" data-csrf="<?= e(csrf_token()) ?>" data-view="<?= $archived ? 'archived' : 'inbox' ?>"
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
                        <span class="preview"><?= (int) $t['sender_id'] === $me ? 'You: ' : '' ?><?= e(mb_strimwidth(message_preview_text((string) $t['body']), 0, 90, '…')) ?></span>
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
