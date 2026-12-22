<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
$me = (int) $user['id'];
// The service worker only keeps an offline copy of pages marked like this (admins can switch it off).
if (feature_on('offline_messages')) {
    header('X-EE-Offline-Save: 1');
}

$listingId = (int) ($_GET['listing'] ?? 0);
$withId = (int) ($_GET['with'] ?? 0);

/* ---------- A single conversation ---------- */
if ($listingId && $withId) {
    $stmt = db()->prepare('SELECT * FROM listings WHERE id = ?');
    $stmt->execute([$listingId]);
    $listing = $stmt->fetch();

    $stmt = db()->prepare('SELECT id, email, display_name, pronouns, email_notify_new_message, is_banned, approval, email_verified_at, listings_paused_at, away_message, away_until, away_autoreply, read_receipts, is_system FROM users WHERE id = ?');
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
    // Talking to an organisation (its shared inbox, answered by the people running it): no offer or meet-up cards.
    $otherOrg = is_organisation_account($other) ? organisation_for_account($withId) : null;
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
        $quick = input($_POST, 'quick', 20);
        if (isset(MEETUP_NOW_REPLIES[$quick])) {
            $body = MEETUP_NOW_REPLIES[$quick]; // "On my way" etc. send just that, straight away
        } elseif ($body === '' && $quick !== '') {
            $body = quick_reply_text($quick, $ownerId === $me, $me);
        }
        // Photos ("here's the label"), stored like listing photos, with their metadata removed.
        $photoUploads = message_photo_uploads(); // each with its description for screen readers
        // A GIF from the picker (GIPHY): stored like a photo, so it follows the same rules.
        $gifId = gifs_ready() ? input($_POST, 'gif_id', 40) : '';
        $gifId = gif_id_valid($gifId) ? $gifId : '';
        $gifTitle = input($_POST, 'gif_title', 100);
        // An event or place shared as a card (one of the site's current ones), with or without words.
        $meetupCard = null;
        if (($cardId = (int) ($_POST['meetup_card'] ?? 0)) > 0) {
            $meetupCard = current(array_filter(current_meetups(), static fn (array $m): bool => (int) $m['id'] === $cardId)) ?: null;
        }
        if ($body === '' && $meetupCard) {
            $body = meetup_card_text($meetupCard);
        }
        if (paused_for($user)) {
            $error = site_pause_message();
        } elseif (messaging_paused($user)) {
            $error = 'A moderator has paused your messages until ' . date('j F, H:i', strtotime($user['messages_paused_until'] . ' UTC'))
                . '. If you think this is a mistake, you can reply to the notice in your notifications or contact the site team.';
        } elseif ($blocked) {
            $error = 'Messaging is unavailable because one of you has blocked the other.';
        } elseif ($body === '' && !$photoUploads && $gifId === '') { // (a card on its own has its own text: meetup_card_text())
            $error = 'Write a message or add a photo first.';
        } elseif (($listing['status'] !== 'active' || $listing['reserved']) && $ownerId !== $me && !thread_exists($listingId, $me, $withId)) {
            $error = 'This listing is no longer available.';
        } elseif ($ownerPaused && !thread_exists($listingId, $me, $withId)) {
            $error = $other['display_name'] . ' is taking a break and isn\'t starting new conversations right now.';
        } elseif (($other['is_banned'] || !is_approved($other)) && !thread_exists($listingId, $me, $withId)) {
            // A lister can't use a listing to cold-message suspended or not-yet-approved accounts.
            $error = 'This member can\'t receive new messages right now.';
        } elseif (($problem = message_photo_problem($user, count($photoUploads) + ($gifId !== '' ? 1 : 0))) !== '') {
            $error = $problem; // no photos from brand-new accounts, and only a few at a time
        } elseif (($problem = message_send_problem($user, $listingId, $withId, $body, !thread_exists($listingId, $me, $withId))) !== '') {
            $error = $problem; // brand-new account limits (see lib/community/scam_lib.php)
        } else {
            $photoFiles = [];
            try {
                $photoFiles = store_photos(array_column($photoUploads, 'file'));
                if ($gifId !== '') {
                    $photoFiles[] = store_gif_photo($gifId);
                    $photoUploads[] = ['file' => null, 'alt' => 'GIF' . ($gifTitle !== '' ? ': ' . $gifTitle : '')];
                }
            } catch (RuntimeException $ex) {
                foreach ($photoFiles as $stored) {
                    delete_photo($stored); // the GIF failed after the photos were stored
                }
                $photoFiles = [];
                $error = $ex->getMessage();
            }
        }
        if ($error === '') {
            // Flag scam and safety risks, so the recipient sees a gentle warning under this message.
            $riskFlags = implode(',', message_risks($body, !thread_exists($listingId, $me, $withId)));
            // A buyer can ask about other items from the same seller, or a whole bundle, in this one conversation.
            $listingRefs = $ownerId !== $me ? valid_listing_refs($_POST['also'] ?? null, $ownerId, $listingId) : [];
            $bundleRef = $ownerId !== $me ? valid_message_bundle($_POST['bundle_id'] ?? null, $ownerId, $listingId) : null;
            // Replying to a particular message in this conversation ("Re: …").
            $replyTo = reply_target($listingId, $me, $withId, (int) ($_POST['reply_to'] ?? 0));
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $pdo->prepare('INSERT INTO messages (listing_id, sender_id, recipient_id, body, risk_flags, listing_refs, bundle_id, meetup_id, reply_to_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$listingId, $me, $withId, $body, $riskFlags, implode(',', $listingRefs), $bundleRef, $meetupCard ? (int) $meetupCard['id'] : null, $replyTo ? (int) $replyTo['id'] : null]);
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
            clear_typing($me, $listingId, $withId); // sent: no longer "typing…" for them
            send_message_notification($other, $user, $listing);
            if (listings_paused($other)) {
                maybe_send_away_autoreply($other, $listingId, $me); // "Automatic reply: Back on the 20th", once per break
            }
            $_SESSION['clear_drafts'][] = $draftKey; // sent, so the browser can forget its copy
            // Back to the conversation, keeping the folder/filter picked for the list beside it.
            redirect("messages?listing=$listingId&with=$withId" . message_list_keep(in_array($_GET['view'] ?? '', ['archived', 'snoozed'], true) ? (string) $_GET['view'] : '', inbox_filter()) . '#latest');
        }
    }

    // Where the unread messages start, for the "New messages" line (found before they're marked read).
    $unreadStmt = db()->prepare('SELECT MIN(id) FROM messages WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND read_at IS NULL');
    $unreadStmt->execute([$listingId, $withId, $me]);
    $firstUnreadId = (int) $unreadStmt->fetchColumn();
    // seen_at is set once and never cleared (read receipts), unlike read_at ("Mark as unread").
    db()->prepare('UPDATE messages SET read_at = CURRENT_TIMESTAMP, seen_at = COALESCE(seen_at, CURRENT_TIMESTAMP)
                   WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND read_at IS NULL')
        ->execute([$listingId, $withId, $me]);

    // "Starred": just the messages this member has starred here (?starred=1).
    $starredOnly = !empty($_GET['starred']);
    $stmt = db()->prepare(
        'SELECT m.* FROM messages m' . ($starredOnly ? ' JOIN message_stars st ON st.message_id = m.id AND st.user_id = ' . $me : '') . '
         WHERE m.listing_id = ? AND ((m.sender_id = ? AND m.recipient_id = ?) OR (m.sender_id = ? AND m.recipient_id = ?))
         ORDER BY m.id DESC LIMIT ' . ($showCount + 1)
    );
    $stmt->execute([$listingId, $me, $withId, $withId, $me]);
    // Long conversations load the latest messages first; "Show earlier messages" adds more.
    $thread = $stmt->fetchAll();
    $hasEarlier = count($thread) > $showCount;
    $thread = array_reverse(array_slice($thread, 0, $showCount));
    $isArchived = $thread && thread_is_archived($me, $listingId, $withId, (string) $thread[count($thread) - 1]['created_at'], (string) $listing['status']);
    $isPinned = $thread && !$isArchived && thread_is_pinned($me, $listingId, $withId);
    $messageRefs = message_refs_for($thread, $me);
    $messagePhotos = message_photos_for(array_column($thread, 'id'));
    $linkCards = message_link_cards_for($thread, $me, $listingId); // other listings linked in a message, as cards
    $reactions = message_reactions_for(array_column($thread, 'id'));
    $stars = message_stars_for($me, array_column($thread, 'id'));
    $starCount = conversation_star_count($me, $listingId, $withId);
    $meetupCards = meetup_cards_for($thread);
    // Offers are shown as cards on their messages, where they can be answered.
    $offerBuyerId = $ownerId === $me ? $withId : $me;
    $offersById = thread_offers_by_id($listingId, $offerBuyerId);
    $offerView = ['listing' => $listing, 'role' => $offerBuyerId === $me ? 'buyer' : 'seller', 'with_id' => $withId,
                  'other_name' => (string) $other['display_name'], 'blocked' => $blocked, 'csrf' => csrf_field()];
    $replyTargets = reply_targets_for($thread);
    $isMuted = $thread && conversation_is_muted($me, $listingId, $withId);
    $privateNote = $thread ? conversation_note($me, $listingId, $withId) : ''; // only this member sees it
    $editingNote = $thread && ($_GET['note'] ?? '') === '1';
    $snoozedUntil = $thread && !$isArchived ? conversation_snoozed_until($me, $listingId, $withId) : null;
    $receiptsShared = read_receipts_shared($user, $other);
    $seenId = $receiptsShared ? newest_seen_message($listingId, $me, $withId) : 0;
    $threadReturn = "messages?listing={$listingId}&with={$withId}";
    // "Reply" without JavaScript: ?reply=<message id> opens the box with that message quoted.
    $replyingTo = reply_target($listingId, $me, $withId, (int) ($_GET['reply'] ?? 0));
    $threadHasBundle = (bool) array_filter(array_column($thread, 'bundle_id'));
    $meetupProposals = thread_meetup_proposals($listingId, $me, $withId);
    $feedbackGiven = feedback_given_for($me, array_column($meetupProposals, 'id'));
    // Meet-up suggestions are cards on their messages, answered there (render_proposal_card()).
    $proposalView = ['me' => $me, 'listing_id' => $listingId, 'with_id' => $withId, 'other_name' => (string) $other['display_name'],
                     'blocked' => $blocked, 'csrf' => csrf_field()];
    $proposalsById = array_column($meetupProposals, null, 'id');
    $proposalMeetups = proposal_meetup_options();
    $dropoffPoints = $blocked ? [] : dropoff_points(); // handing it over without meeting (dropoff_lib.php)
    $proposalSnapshot = implode('|', array_map(
        static fn (array $proposal): string => (int) $proposal['id'] . ':' . $proposal['status'] . ':'
            . (int) ($proposal['proposer_completed_at'] !== null) . ':' . (int) ($proposal['recipient_completed_at'] !== null)
            . ':' . (int) in_array((int) $proposal['id'], $feedbackGiven, true) . ':' . (int) can_give_feedback($proposal, $me, $feedbackGiven)
            . ':' . (int) !empty($proposal['has_card']),
        $meetupProposals
    ));
    $itemStatusNotice = match ($listing['status']) {
        'removed' => 'This item was removed. Your conversation and messages are still available.',
        'done' => 'This item is no longer available because it was marked as sold. Your conversation remains available.',
        'stale' => 'This item is hidden until its availability is confirmed. Your conversation remains available.',
        'pending' => 'This item is waiting for review and is not currently available. Your conversation remains available.',
        'rejected' => 'This item is no longer available. Your conversation remains available.',
        default => reservation_notice($listing, $me), // "reserved for you until Sat 19 Dec" when it has an end
    };

    // The list beside the conversation: the folder and filter picked (kept on its links), or the
    // folder this conversation is in. The folder/filter bar stays the same as on the inbox page.
    $sideFolder = in_array($_GET['view'] ?? '', ['archived', 'snoozed'], true) ? (string) $_GET['view'] : ($isArchived ? 'archived' : ($snoozedUntil ? 'snoozed' : ''));
    $sideFilter = inbox_filter();
    $selecting = ($_GET['select'] ?? '') === '1'; // ticking conversations, without JavaScript
    $sideAll = sort_inbox_threads($sideFolder === 'snoozed' ? snoozed_threads_for_user($me) : message_threads_for_user($me, $sideFolder === 'archived'), inbox_sort());
    $sideCounts = [];
    foreach (INBOX_FILTERS as $filterKey => $filterLabel) {
        $sideCounts[$filterKey] = count(filter_inbox_threads($sideAll, $filterKey, $me));
    }
    $inboxThreads = filter_inbox_threads($sideAll, $sideFilter, $me);
    $inboxSnapshot = message_threads_snapshot($inboxThreads);
    $sideSnoozedCount = $sideFolder === 'snoozed' ? count($sideAll) : count(snoozed_threads_for_user($me));
    $sideArchivedCount = $sideFolder === 'archived' ? count($sideAll) : archived_thread_count($me);
    // Meet-ups to check in about ("Did it go OK?"), and ones where "This swap went well" can follow a "Yes".
    $checkinsDue = $blocked ? [] : array_values(array_filter($meetupProposals, static fn (array $p): bool => checkin_due($p, $me)));
    $wentWellNext = $blocked ? [] : array_values(array_filter($meetupProposals, static fn (array $p): bool =>
        ($p[checkin_column($p, $me) ?? 'proposer_checkin'] ?? null) === 'ok' && can_give_feedback($p, $me, $feedbackGiven)));
    render_header('Messages with ' . $other['display_name']);
    ?>
    <div class="conversation-nav">
        <?php render_message_nav($sideFolder, $sideFilter, $sideCounts, $sideSnoozedCount, $sideArchivedCount,
            static fn (string $f, string $filter): string => "messages?listing={$listingId}&with={$withId}" . message_list_keep($f, $filter), '', $selecting); ?>
    </div>
    <div class="message-workspace conversation-workspace">
        <aside class="message-sidebar" aria-label="Conversations">
            <h2 class="message-sidebar-title"><?= $sideFolder === 'archived' ? 'Archived' : ($sideFolder === 'snoozed' ? 'Snoozed' : 'Messages') ?></h2>
            <div class="message-list-scroll">
                <div class="empty message-inbox-empty" id="messages-empty" <?= $inboxThreads ? 'hidden' : '' ?>>
                    <?php if ($sideFilter !== '' && $sideAll): ?>
                        <p>No <?= e(mb_strtolower(INBOX_FILTERS[$sideFilter])) ?> conversations here. <a href="messages?listing=<?= (int) $listingId ?>&amp;with=<?= (int) $withId ?><?= e(message_list_keep($sideFolder, '')) ?>">Show all</a></p>
                    <?php else: ?>
                        <p><?= match ($sideFolder) {
                            'archived' => 'No archived conversations.',
                            'snoozed' => 'Nothing snoozed.',
                            default => 'No conversations yet. Find something you like and message the lister to arrange a meet-up.',
                        } ?></p>
                    <?php endif; ?>
                </div>
                <?php render_message_inbox($inboxThreads, $me, $inboxSnapshot, $listingId, $withId, $sideFolder === 'archived', $sideFolder, $sideFilter, $selecting); ?>
            </div>
        </aside>
        <section class="message-conversation" aria-label="Conversation">
    <a class="message-mobile-back" href="messages<?= e(preg_replace('/^&/', '?', message_list_keep($sideFolder, $sideFilter))) ?>">&larr; <?= match ($sideFolder) { 'archived' => 'Archived conversations', 'snoozed' => 'Snoozed conversations', default => 'All messages' } ?></a>
    <div class="thread-head">
        <?php if ($otherOrg): // an organisation: answered by whoever runs it, from its shared inbox ?>
            <h1><a href="organisation?id=<?= (int) $otherOrg['id'] ?>"><?= e($otherOrg['name']) ?></a> <span class="tag">Organisation</span></h1>
            <p class="hint">Your messages go to everyone who runs <?= e($otherOrg['name']) ?>'s profile, and any of them may reply. Ask about the price or arrange a meet-up in your messages. <a href="organisation?id=<?= (int) $otherOrg['id'] ?>">View profile</a></p>
        <?php elseif (!empty($other['is_system'])): // the site's own account: messages from the team ?>
            <h1><?= e($other['display_name']) ?> <span class="tag">Site team</span></h1>
            <p class="hint">Messages from the site, such as whether your listing was approved. Replies here go to the site team.</p>
        <?php else: ?>
        <h1><a href="member?id=<?= (int) $other['id'] ?>"><?= e($other['display_name']) ?></a> <?php if ($other['pronouns'] !== ''): ?><span class="pronouns">(<?= e($other['pronouns']) ?>)</span><?php endif; ?></h1>
        <?php endif; ?>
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
        <?php
        // One toolbar across the top, like an email app: the conversation, then the item (for the
        // seller), then a "More" menu. The buttons belong to the forms below it (form="…"), and the
        // menus are <details>, so everything works without JavaScript.
        $tbIcon = static fn (string $d): string => '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="18" height="18"><path d="' . $d . '"/></svg>';
        $sellerTools = $ownerId === $me && in_array($listing['status'], ['active', 'stale'], true);
        ?>
        <div class="thread-toolbar" role="group" aria-label="Conversation actions">
            <?php if ($isArchived || $thread): // nothing to pin or archive until there's a message ?>
            <div class="tb-group">
                <?php if ($isArchived): ?>
                    <button type="submit" class="tb-button" form="conversation-form" name="action" value="unarchive">
                        <?= $tbIcon('M4 7h16v13H4zM2 3h20v4H2zM12 11v6M9 14l3-3 3 3') ?><span class="tb-label">Move to inbox</span></button>
                <?php elseif ($thread): ?>
                    <button type="submit" class="tb-button tb-wide-only" form="conversation-form" name="action" value="unread" title="Keep it in your inbox as unread, to come back to later">
                        <?= $tbIcon('M3 6h18v12H3zM3 6l9 7 9-7') ?><span class="tb-label">Mark unread</span></button>
                    <button type="submit" class="tb-button<?= $isMuted ? ' is-on' : '' ?>" form="conversation-form" name="action" value="<?= $isMuted ? 'unmute' : 'mute' ?>"
                            aria-pressed="<?= $isMuted ? 'true' : 'false' ?>" title="<?= $isMuted ? 'Get notifications for this conversation again' : 'No notifications or unread badge for this conversation; messages still arrive' ?>">
                        <?= $tbIcon($isMuted ? 'M11 5 6 9H2v6h4l5 4zM23 9l-6 6M17 9l6 6' : 'M11 5 6 9H2v6h4l5 4zM15.5 8.5a5 5 0 0 1 0 7M19 5a10 10 0 0 1 0 14') ?><span class="tb-label"><?= $isMuted ? 'Muted' : 'Mute' ?></span></button>
                    <button type="submit" class="tb-button" form="conversation-form" name="action" value="archive" title="Hide it from your inbox (a new message brings it back)">
                        <?= $tbIcon('M4 7h16v13H4zM2 3h20v4H2zM10 12h4') ?><span class="tb-label">Archive</span></button>
                    <?php if ($snoozedUntil !== null): // "Snooze": hidden until later, then back as unread ?>
                        <button type="submit" class="tb-button is-on" form="conversation-form" name="action" value="unsnooze" aria-pressed="true"
                                title="Snoozed until <?= e((new DateTimeImmutable($snoozedUntil, new DateTimeZone('UTC')))->setTimezone(site_tz())->format('D j M, H:i')) ?>. Press to bring it back now">
                            <?= $tbIcon('M12 7v5l3 2M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z') ?><span class="tb-label">Snoozed</span></button>
                    <?php else: ?>
                        <details class="tb-menu tb-snooze">
                            <summary class="tb-button" title="Hide it until later, then bring it back as unread">
                                <?= $tbIcon('M12 7v5l3 2M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z') ?><span class="tb-label">Snooze</span></summary>
                            <form method="post" action="conversation-action" class="tb-panel tb-list">
                                <?= csrf_field() ?>
                                <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                                <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                                <input type="hidden" name="action" value="snooze">
                                <p class="tb-panel-note">Hide it until…</p>
                                <?php foreach (SNOOZE_OPTIONS as $snoozeKey => $snoozeLabel): ?>
                                    <button type="submit" name="until" value="<?= e($snoozeKey) ?>"><?= e($snoozeLabel) ?>
                                        <span class="meta"><?= e((new DateTimeImmutable((string) snooze_until($snoozeKey), new DateTimeZone('UTC')))->setTimezone(site_tz())->format('D H:i')) ?></span></button>
                                <?php endforeach; ?>
                                <p class="tb-panel-note">It comes back as unread then, or sooner if a new message arrives.</p>
                            </form>
                        </details>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($starCount || $starredOnly): // just the messages you've starred here, or back to all of them ?>
                    <a class="tb-button tb-wide-only<?= $starredOnly ? ' is-on' : '' ?>" href="<?= e($threadReturn) . ($starredOnly ? '#latest' : '&amp;starred=1') ?>"
                       aria-pressed="<?= $starredOnly ? 'true' : 'false' ?>" role="button" title="<?= $starredOnly ? 'Show all messages' : 'Show only the messages you\'ve starred' ?>">
                        <?= $tbIcon(MESSAGE_TOOL_ICONS['star']) ?><span class="tb-label">Starred<?= $starCount ? ' (' . $starCount . ')' : '' ?></span></a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php // Meet up: opens the meet-up plans (below the message box). Suggestions are answered in the chat, on their cards;
            // only older ones without a card are counted here.
            $meetupWaiting = count(array_filter($meetupProposals, static fn (array $p): bool => $p['status'] === 'pending' && (int) $p['recipient_id'] === $me && empty($p['has_card']))); ?>
            <div class="tb-group">
                <?php if (!$otherOrg): ?>
                <a class="tb-button tb-meetup" id="meetup-open" href="#meetup-plans" aria-controls="meetup-plans" title="Plan where and when to meet">
                    <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="18" height="18"><path class="spark-big" d="M10 2.5l1.9 5.1 5.1 1.9-5.1 1.9L10 16.5l-1.9-5.1L3 9.5l5.1-1.9z"/><path class="spark-small" d="M18.5 13.5l1 2.5 2.5 1-2.5 1-1 2.5-1-2.5-2.5-1 2.5-1z"/></svg>
                    <span class="tb-label">Meet up</span>
                    <?php if ($meetupWaiting): ?><span class="tb-count"><?= $meetupWaiting ?><span class="sr-only"> waiting for your answer</span></span><?php endif; ?>
                </a>
                <?php endif; ?>
                <?php // Make an offer (buyers, on items for sale): a small price box; the offer appears in the chat as a card.
                if ($ownerId !== $me && $listing['kind'] === 'sell' && !$blocked && !$otherOrg && offer_unavailable_reason($listing, $me) === ''): ?>
                    <details class="tb-menu tb-offer" id="make-offer">
                        <summary class="tb-button tb-offer-button" title="Offer a price for this item">
                            <?= $tbIcon('M3 12V4h8l10 10-8 8zM7.5 8h.01') ?><span class="tb-label">Make an offer</span></summary>
                        <form method="post" action="offer-action" class="tb-panel tb-offer-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                            <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                            <label for="tb-offer-amount">Your offer <span class="hint">asking <?= e(money((int) $listing['price_pence'])) ?></span></label>
                            <div class="tb-offer-row">
                                <span class="money-input"><span><?= e(config('currency')) ?></span>
                                    <input id="tb-offer-amount" name="amount" inputmode="decimal" placeholder="e.g. <?= max(1, (int) floor(((int) $listing['price_pence']) * 0.8 / 100)) ?>" required></span>
                                <button class="button small" name="action" value="make">Send offer</button>
                            </div>
                            <p class="hint">It appears in the chat as a card for <?= e($other['display_name']) ?> to accept, decline or suggest another price. If they accept, it's reserved for you and you pay when you meet.</p>
                        </form>
                    </details>
                <?php endif; ?>
            </div>
            <?php if ($sellerTools): ?>
                <div class="tb-group">
                    <?php if ($listing['status'] === 'stale'): ?>
                        <button type="submit" class="tb-button" form="item-form" name="action" value="confirm_available">
                            <?= $tbIcon('M20 6 9 17l-5-5') ?><span class="tb-label">Still available</span></button>
                    <?php else:
                        // Reserve: for this member (or someone else) until a time; then it's live again and you're both told.
                        $reservedOn = (bool) $listing['reserved'];
                        $reservedForName = '';
                        if ($reservedOn && !empty($listing['reserved_for'])) {
                            if ((int) $listing['reserved_for'] === $withId) {
                                $reservedForName = (string) $other['display_name'];
                            } else {
                                $forStmt = db()->prepare('SELECT display_name FROM users WHERE id = ?');
                                $forStmt->execute([(int) $listing['reserved_for']]);
                                $reservedForName = (string) $forStmt->fetchColumn();
                            }
                        }
                        $reservedUntil = reservation_until_label($listing); ?>
                        <details class="tb-menu tb-reserve-menu"<?= isset($_GET['reserve']) ? ' open' : '' ?>>
                            <summary class="tb-button tb-reserve<?= $reservedOn ? ' is-on' : '' ?>" title="<?= $reservedOn ? 'Reserved' . ($reservedForName !== '' ? ' for ' . e($reservedForName) : '') . ($reservedUntil !== '' ? ' ' . e($reservedUntil) : '') : 'Hold it for ' . e($other['display_name']) . ': it stays listed, marked reserved' ?>">
                                <?= $tbIcon('M6 3h12v18l-6-4-6 4z') ?><span class="tb-label"><?= $reservedOn ? 'Reserved' : 'Reserve' ?></span></summary>
                            <div class="tb-panel tb-reserve-panel">
                                <?= render_reserve_form($listing, (int) $user['id'], $withId, 'reserve-form', 'tb-reserve') ?>
                                <?php if ($reservedOn): ?>
                                    <button type="submit" class="button small ghost" form="item-form" name="action" value="unreserve">Make available again</button>
                                <?php endif; ?>
                            </div>
                        </details>
                    <?php endif; ?>
                    <?php if ($listing['status'] === 'active'): $givenAway = $listing['kind'] === 'free'; // free items are given, not sold ?>
                        <details class="tb-menu tb-sold">
                            <summary class="tb-button tb-primary">
                                <?= $tbIcon('M20 6 9 17l-5-5') ?><span class="tb-label"><?= $givenAway ? 'Given' : 'Sold' ?><span class="tb-long"> to</span></span></summary>
                            <div class="tb-panel">
                                <p><strong>Mark “<?= e($listing['title']) ?>” as <?= $givenAway ? 'given' : 'sold' ?> to <?= e($other['display_name']) ?>?</strong></p>
                                <label class="check"><input type="checkbox" name="tell_others" value="1" form="item-form" checked> Send the others who asked a short “Sorry, it's gone” message</label>
                                <button type="submit" class="button small" form="item-form" name="action" value="done"><?= $givenAway ? 'Mark as given' : 'Mark as sold' ?></button>
                            </div>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="tb-group tb-end">
                <details class="tb-menu tb-more">
                    <summary class="tb-button" title="More actions">
                        <?= $tbIcon('M5 12h.01M12 12h.01M19 12h.01') ?><span class="tb-label">More</span></summary>
                    <div class="tb-panel tb-list">
                        <?php // On phones, the toolbar is one row: these two move in here from it.
                        if ($thread && !$isArchived): ?>
                            <button type="submit" class="tb-phone-only" form="conversation-form" name="action" value="unread"><?= $tbIcon('M3 6h18v12H3zM3 6l9 7 9-7') ?>Mark unread</button>
                        <?php endif; ?>
                        <?php if ($starCount || $starredOnly): ?>
                            <a class="tb-phone-only" href="<?= e($threadReturn) . ($starredOnly ? '#latest' : '&amp;starred=1') ?>"><?= $tbIcon(MESSAGE_TOOL_ICONS['star']) ?><?= $starredOnly ? 'Show all messages' : 'Show starred messages (' . $starCount . ')' ?></a>
                        <?php endif; ?>
                        <?php if ($thread): ?>
                            <a href="messages?listing=<?= (int) $listingId ?>&amp;with=<?= (int) $withId ?>&amp;note=1#private-note" data-open-note><?= $tbIcon('M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h5') ?><?= $privateNote !== '' ? 'Edit your private note' : 'Add a private note' ?></a>
                        <?php endif; ?>
                        <a href="report?type=member&amp;id=<?= (int) $withId ?>"><?= $tbIcon('M5 21V4h11l-1 4 4 0-2 6H5') ?>Report <?= e($other['display_name']) ?></a>
                        <?php if ($blockingOther): ?>
                            <button type="submit" form="block-form" name="action" value="unblock"><?= $tbIcon('M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18z') ?>Unblock <?= e($other['display_name']) ?></button>
                        <?php else: ?>
                            <button type="submit" form="block-form" name="action" value="block" class="tb-danger"><?= $tbIcon('M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM5.6 5.6l12.8 12.8') ?>Block <?= e($other['display_name']) ?></button>
                        <?php endif; ?>
                    </div>
                </details>
            </div>
        </div>
        <form method="post" action="conversation-action" id="conversation-form" hidden>
            <?= csrf_field() ?>
            <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
            <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
        </form>
        <form method="post" action="member-action" id="block-form" hidden>
            <?= csrf_field() ?>
            <input type="hidden" name="user_id" value="<?= (int) $withId ?>">
            <input type="hidden" name="return" value="messages?listing=<?= (int) $listingId ?>&amp;with=<?= (int) $withId ?>">
        </form>
        <?php if ($sellerTools): ?>
            <form method="post" action="listing-action" id="item-form" hidden>
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int) $listing['id'] ?>">
                <input type="hidden" name="with" value="<?= (int) $withId ?>">
                <input type="hidden" name="sold_to" value="<?= (int) $withId ?>">
            </form>
        <?php endif; ?>
    </div>
    <?php if ($thread): // a private note, e.g. "said they'd bring a bag": only this member ever sees it ?>
        <details class="private-note" id="private-note" <?= $privateNote === '' && !$editingNote ? 'hidden' : '' ?> <?= $editingNote ? 'open' : '' ?>>
            <summary>
                <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="18" height="18"><path d="M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h5"/></svg>
                <span class="private-note-body"><strong>Your note</strong>
                    <span class="private-note-text"><?= $privateNote !== '' ? e($privateNote) : 'Only you can see this.' ?></span></span>
                <span class="private-note-edit"><?= $privateNote !== '' ? 'Edit' : 'Add' ?></span>
            </summary>
            <form method="post" action="conversation-action" class="private-note-form">
                <?= csrf_field() ?>
                <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                <label for="private-note-input">Private note <span class="hint">only you can see this; <?= e($other['display_name']) ?> never does</span></label>
                <textarea id="private-note-input" name="note" rows="3" maxlength="<?= CONVERSATION_NOTE_MAX ?>" placeholder="e.g. Said they'd bring a bag"><?= e($privateNote) ?></textarea>
                <div class="private-note-actions">
                    <button type="submit" class="button small" name="action" value="note">Save note</button>
                    <?php if ($privateNote !== ''): ?><button type="submit" class="button small ghost" name="action" value="note_clear">Delete note</button><?php endif; ?>
                </div>
            </form>
        </details>
    <?php endif; ?>
    <p class="flash flash-info thread-item-status" id="thread-item-status" role="status" <?= $itemStatusNotice === '' ? 'hidden' : '' ?>><?= e($itemStatusNotice) ?></p>
    <?= lift_notice((string) $listing['category'], (string) $listing['subcategory'], true) ?>
    <?php if (listings_paused($other)): $otherAway = away_message($other); $otherBack = away_until_label($other); ?>
        <p class="flash flash-info away-notice"><?= e($other['display_name']) ?> is taking a break, so they may be slow to reply.<?php if ($otherBack !== ''): ?>
            <strong class="away-until"><?= e($otherBack) ?>.</strong><?php endif; ?><?php if ($otherAway !== ''): ?>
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

    <p class="hint message-poll-status" id="message-poll-status" role="status" hidden></p>
    <?php if ($hasEarlier): ?>
        <p class="earlier-messages"><a class="button small ghost" href="messages?listing=<?= (int) $listingId ?>&amp;with=<?= (int) $withId ?>&amp;pages=<?= intdiv($showCount, MESSAGES_PER_PAGE) + 1 ?><?= $starredOnly ? '&amp;starred=1' : '' ?>#message-thread">Show earlier messages</a></p>
    <?php endif; ?>
    <?php if ($starredOnly): ?>
        <p class="flash flash-info starred-banner">Showing the <?= count($thread) === 1 ? 'message' : count($thread) . ' messages' ?> you've starred in this conversation. Stars are only seen by you.
            <a href="<?= e($threadReturn) ?>#latest">Show all messages</a></p>
    <?php endif; ?>
    <ol class="thread<?= $starredOnly ? ' thread-starred' : '' ?>" id="message-thread" aria-live="polite" aria-relevant="additions" data-starred-only="<?= $starredOnly ? '1' : '0' ?>"
        data-listing-id="<?= (int) $listingId ?>" data-with-id="<?= (int) $withId ?>"
        data-csrf="<?= e(csrf_token()) ?>" data-last-id="<?= $thread ? (int) $thread[count($thread) - 1]['id'] : 0 ?>"
        data-user-id="<?= $me ?>" data-other-name="<?= e($other['display_name']) ?>" data-blocked="<?= $blocked ? '1' : '0' ?>" data-reactions="<?= feature_on('reactions') ? '1' : '0' ?>">
        <?php foreach ($thread as $i => $m):
            $mine = (int) $m['sender_id'] === $me;
            $mid = (int) $m['id'];
            $hiddenByTeam = !empty($m['hidden_at']); // hidden by a moderator: shown like a deleted message
            $deleted = !empty($m['deleted_at']) || $hiddenByTeam;
            $target = $replyTargets[(int) ($m['reply_to_id'] ?? 0)] ?? null; ?>
            <?php if ($mid === $firstUnreadId): ?>
                <li class="unread-divider" id="new-messages"><span>New messages</span></li>
            <?php endif; ?>
            <li class="bubble <?= $mine ? 'mine' : 'theirs' ?><?= $deleted ? ' is-deleted' : '' ?><?= !$deleted && isset($stars[$mid]) ? ' is-starred' : '' ?>" data-message-id="<?= $mid ?>" <?= $i === count($thread) - 1 ? 'id="latest"' : '' ?>>
                <span class="message-anchor" id="message-<?= $mid ?>"></span>
                <?php if ($deleted): // the text is kept for moderators if the conversation is reported ?>
                    <div class="bubble-body bubble-deleted"><?= $hiddenByTeam ? 'Hidden by a moderator' : ($mine ? 'You deleted this message' : 'Message deleted') ?></div>
                <?php else: ?>
                    <?= $target ? render_reply_quote(reply_quote($target, $me, (string) $other['display_name'])) : '' ?>
                    <?php $card = array_key_exists($mid, $meetupCards) ? $meetupCards[$mid] : false; // false: no card ?>
                    <?php $offerCard = isset($offersById[(int) ($m['offer_id'] ?? 0)]) ? $offersById[(int) $m['offer_id']] : null; ?>
                    <?php $proposalCard = isset($proposalsById[(int) ($m['proposal_id'] ?? 0)]) ? $proposalsById[(int) $m['proposal_id']] : null; ?>
                    <?php // Listing links shown as cards below aren't repeated as text ("listing?id=13").
                    $shownBody = isset($linkCards[$mid]) ? strip_listing_links((string) $m['body'], message_site_host(), array_map('intval', array_column($linkCards[$mid], 'id'))) : (string) $m['body']; ?>
                    <?php if ($shownBody !== '' && !$offerCard && !$proposalCard && !($card && $m['body'] === meetup_card_text($card))): // a card sent on its own shows just the card ?><div class="bubble-body"><?= message_text_html($shownBody) ?></div><?php endif; ?>
                    <?= $offerCard ? render_offer_card($offerCard, $offerView) : '' ?>
                    <?= $proposalCard ? render_proposal_card($proposalCard, $proposalView) : '' ?>
                    <?= render_message_link_cards($linkCards[$mid] ?? []) ?>
                    <?= $card !== false ? render_meetup_card($card) : '' ?>
                    <?= render_message_photos($messagePhotos[$mid] ?? [], $mine ? 'you' : (string) $other['display_name']) ?>
                    <?= render_message_refs($messageRefs[$mid] ?? null) ?>
                <?php endif; ?>
                <?php if (!$deleted && feature_on('reactions')): ?>
                    <?= render_message_reactions($mid, $reactions[$mid] ?? [], $me) ?>
                <?php endif; ?>
                <?php // One line under the message: who sent it and when, then the icons (names for screen readers). ?>
                <div class="bubble-foot">
                <div class="bubble-meta"><?= $mine ? 'You' : e($other['display_name']) ?> · <?= e(nice_date($m['created_at'])) ?></div>
                <div class="bubble-tools">
                    <?php if (!$deleted && !$blocked && !$mine): // you reply and react to their messages, not your own ?>
                        <a class="bubble-tool" href="<?= e($threadReturn) ?>&amp;reply=<?= $mid ?>#reply-box" data-reply-to="<?= $mid ?>" title="Reply"
                           data-reply-who="<?= $mine ? 'You' : e($other['display_name']) ?>" data-reply-text="<?= e(mb_strimwidth(listing_link_preview(message_preview_text((string) $m['body'])), 0, 80, '…')) ?>"><?= message_tool_icon('reply') ?><span class="sr-only">Reply</span></a>
                        <?= feature_on('reactions') ? render_react_menu($mid, $reactions[$mid] ?? [], $me, $threadReturn . '#message-' . $mid) : '' ?>
                    <?php endif; ?>
                    <?= !$deleted ? render_star_tool($mid, isset($stars[$mid])) : '' ?>
                    <?php if (can_delete_message($m, $me)): ?>
                        <form method="post" action="message-action" class="inline" data-delete-message>
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="message_id" value="<?= $mid ?>">
                            <button type="submit" class="bubble-tool" title="Delete (for <?= site_limit('message_delete_minutes') ?> minutes after sending)"><?= message_tool_icon('delete') ?><span class="sr-only">Delete this message</span></button>
                        </form>
                    <?php endif; ?>
                    <?php if (!$mine): ?><a class="bubble-tool message-report-link" href="report?type=message&amp;id=<?= $mid ?>" title="Report"><?= message_tool_icon('report') ?><span class="sr-only">Report this message</span></a><?php endif; ?>
                </div>
                </div>
                <?php if (!$deleted && !$mine && ($warning = message_risk_warning((string) ($m['risk_flags'] ?? ''))) !== ''): ?>
                    <p class="message-warning" role="note"><span aria-hidden="true">&#9888;</span> <?= e($warning) ?></p>
                <?php endif; ?>
                <?php if ($mine && $mid === $seenId): ?><div class="bubble-seen" data-seen>Seen</div><?php endif; ?>
            </li>
        <?php endforeach; ?>
        <?php if (!$thread): ?>
            <li class="empty"><?= $starredOnly ? 'No starred messages here yet. Use the star beside a message, such as an address or an agreed time, to find it again.' : 'No messages yet. Say hello!' ?></li>
        <?php endif; ?>
    </ol>
    <?php // Shown by app.js while the other person is typing (only if they share it; see typing.php). ?>
    <?php if (feature_on('typing')): ?>
    <p class="typing-indicator" id="typing-indicator" aria-live="polite" hidden>
        <span class="typing-dots" aria-hidden="true"><span></span><span></span><span></span></span>
        <?= e($other['display_name']) ?> is typing…
    </p>
    <?php endif; ?>

    <?php if ($blocked): ?>
        <p class="flash flash-info">Messaging is unavailable because one of you has blocked the other.</p>
    <?php else: ?>
        <form class="reply" method="post" enctype="multipart/form-data" data-draft="<?= e($draftKey) ?>" <?= is_post() ? '' : 'data-draft-restore' ?>>
            <?= csrf_field() ?>
            <?php // Enter in a one-line box uses the form's first button, so make that "Send" (not an event or place card). ?>
            <button type="submit" class="sr-only" tabindex="-1" aria-hidden="true">Send</button>
            <?php if ($error): ?><p class="field-error"><?= e($error) ?></p><?php endif; ?>
            <?php if ($meetupNow = meetup_due_now($meetupProposals)): // around an agreed meet-up's time: one tap, no typing while out ?>
                <div class="meetup-now" role="group" aria-labelledby="meetup-now-label">
                    <p class="meetup-now-label" id="meetup-now-label"><strong>Meeting <?= e((new DateTimeImmutable($meetupNow['starts_at'], new DateTimeZone('UTC')))->setTimezone(site_tz())->format('H:i')) ?></strong>
                        <span class="meta"><?= e($meetupNow['location']) ?></span></p>
                    <div class="meetup-now-buttons">
                        <?php foreach (MEETUP_NOW_REPLIES as $nowKey => $nowText): ?>
                            <button type="submit" class="meetup-now-button" name="quick" value="<?= e($nowKey) ?>" formnovalidate><?= e($nowText) ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
            <?php // "Replying to …": filled from ?reply= without JavaScript, or by app.js when Reply is pressed. ?>
            <div class="reply-to-bar" id="reply-box" <?= $replyingTo ? '' : 'hidden' ?>>
                <input type="hidden" name="reply_to" id="reply-to-input" value="<?= $replyingTo ? (int) $replyingTo['id'] : '' ?>">
                <?php $replyQuote = $replyingTo ? reply_quote($replyingTo, $me, (string) $other['display_name']) : null; ?>
                <span class="reply-to-text">Replying to <strong id="reply-to-who"><?= e($replyQuote['who'] ?? '') ?></strong>: <span id="reply-to-snippet"><?= e($replyQuote['text'] ?? '') ?></span></span>
                <a class="bubble-tool" id="reply-to-cancel" href="<?= e($threadReturn) ?>#reply-box">Cancel<span class="sr-only"> reply</span></a>
            </div>
            <?php $canSendPhotos = message_photo_problem($user, 1) === ''; $canSendGifs = $canSendPhotos && gifs_ready(); ?>
            <?php // Panels that open above the message box: photos, GIFs and emoji (app.js turns the icons on). ?>
            <div class="composer-panels">
                <?php if ($canSendPhotos): ?>
                    <details class="message-photo-picker" id="photo-panel"<?= $error !== '' && !empty($photoUploads) ? ' open' : '' ?>>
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
                <?php $placeOptions = current_meetups(); ?>
                <?php if ($placeOptions): // share one of the site's events or places as a card ?>
                    <details class="message-place-picker" id="place-panel">
                        <summary>Share an event or place</summary>
                        <p class="hint">Sends it as a card with the date, where it is and a map link. Anything you've typed goes with it.</p>
                        <div class="place-options">
                            <?php foreach ($placeOptions as $place): ?>
                                <button type="submit" class="place-option" name="meetup_card" value="<?= (int) $place['id'] ?>" formnovalidate>
                                    <span class="place-option-name"><?= e($place['name']) ?> <span class="tag"><?= $place['kind'] === 'event' ? 'Event' : 'Place' ?></span></span>
                                    <span class="hint"><?= e(implode(' · ', array_filter([meetup_when($place), (string) $place['location']]))) ?></span>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endif; ?>
                <?php if ($canSendGifs): // GIFs from GIPHY, through this site ?>
                    <div class="gif-picker" data-gif-picker hidden>
                        <input type="hidden" name="gif_id" id="gif-id" value="">
                        <input type="hidden" name="gif_title" id="gif-title" value="">
                        <div class="gif-chosen" id="gif-chosen" hidden>
                            <img alt="" id="gif-chosen-img" data-no-lightbox>
                            <span id="gif-chosen-title"></span>
                            <button type="button" class="link-button" id="gif-remove">Remove GIF</button>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
            <?php if ($ownerId !== $me && !$ownerPaused): ?>
                <?= render_also_ask_picker(also_ask_candidates($ownerId, $listingId, $user), (string) $other['display_name'], 'reply') ?>
            <?php endif; ?>
            <?php // One row, like other messaging apps: photo and GIF, the message box with emoji, then send. ?>
            <div class="composer-row">
                <?php // The emoji and GIF pickers float above the message box, over whatever is behind them. ?>
                <div class="emoji-panel composer-panel" id="emoji-panel" role="dialog" aria-label="Emoji" hidden></div>
                <?php if ($canSendGifs): ?>
                    <div class="gif-panel composer-panel" id="gif-panel" hidden>
                        <label class="sr-only" for="gif-q">Search GIFs</label>
                        <input type="search" id="gif-q" placeholder="Search GIFs" autocomplete="off" enterkeyhint="search">
                        <div class="gif-results" id="gif-results" aria-live="polite"></div>
                        <p class="gif-credit">Powered by GIPHY</p>
                    </div>
                <?php endif; ?>
                <?php if ($canSendPhotos): ?>
                    <button type="button" class="composer-icon" id="photo-toggle" aria-controls="photo-panel" aria-expanded="false" title="Add photos" hidden>
                        <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="26" height="26"><rect x="3" y="5" width="18" height="14" rx="3"/><circle cx="9" cy="10" r="1.6"/><path d="m21 15-4.5-4.5L8 19"/></svg>
                        <span class="sr-only">Add photos</span><span class="composer-count" id="photo-count" hidden></span>
                    </button>
                <?php endif; ?>
                <?php if ($placeOptions): ?>
                    <button type="button" class="composer-icon" id="place-toggle" aria-controls="place-panel" aria-expanded="false" title="Share an event or place" hidden>
                        <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="26" height="26"><path d="M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0c0 5.4-6.5 11-6.5 11z"/><circle cx="12" cy="10" r="2.3"/></svg>
                        <span class="sr-only">Share an event or place</span>
                    </button>
                <?php endif; ?>
                <?php if ($canSendGifs): ?>
                    <button type="button" class="composer-icon" id="gif-toggle" aria-controls="gif-panel" aria-expanded="false" title="GIF" hidden>
                        <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="26" height="26"><rect x="2.5" y="5" width="19" height="14" rx="3"/><path d="M9.5 10H8a1.5 1.5 0 0 0-1.5 1.5v1A1.5 1.5 0 0 0 8 14h1.5v-1.6H8.6M12.2 10v4M15 14v-4h2.5M15 12h2"/></svg>
                        <span class="sr-only">Add a GIF</span>
                    </button>
                <?php endif; ?>
                <div class="composer-pill">
                    <label for="body" class="sr-only">Message</label>
                    <textarea id="body" name="body" rows="1" maxlength="2000" placeholder="Write a message…" aria-describedby="composer-hint"><?= e($body) ?></textarea>
                    <button type="button" class="composer-icon composer-emoji" id="emoji-toggle" aria-controls="emoji-panel" aria-expanded="false" title="Emoji" hidden>
                        <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="22" height="22"><circle cx="12" cy="12" r="9"/><path d="M8.5 14.5a4.5 4.5 0 0 0 7 0M9 9.5h.01M15 9.5h.01"/></svg>
                        <span class="sr-only">Add an emoji</span>
                    </button>
                </div>
                <button type="submit" class="composer-send" title="Send (Ctrl+Enter)">
                    <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="22" height="22"><path class="send-plane" d="M4.6 3.9 20.4 11a1.1 1.1 0 0 1 0 2L4.6 20.1a1.1 1.1 0 0 1-1.4-1.5L6.9 12 3.2 5.4a1.1 1.1 0 0 1 1.4-1.5z"/><path class="send-line" d="M7.6 12h4.4"/></svg>
                    <span class="sr-only">Send</span>
                </button>
            </div>
            <p class="composer-hint" id="composer-hint">Enter for a new line, <kbd>Ctrl</kbd>+<kbd>Enter</kbd> to send.</p>
            <?php // Quick replies under the message box: a tap puts the text in the box to check first. ?>
            <?= render_quick_replies($ownerId === $me, false, $threadReturn) ?>
        </form>
    <?php endif; ?>
    <p class="safety-note">Meeting up? Pick somewhere public and tell a friend. <a href="rules#safety">Safety tips</a></p>
    <?php if (!$otherOrg): ?>
    <details class="meetup-disclosure" id="meetup-plans">
        <summary class="button small ghost">Set meet-up plans</summary>
    <section class="meetup-proposal-panel" id="meetup-proposals"
             data-listing-id="<?= (int) $listingId ?>" data-with-id="<?= (int) $withId ?>"
             data-user-id="<?= $me ?>" data-csrf="<?= e(csrf_token()) ?>" data-blocked="<?= $blocked ? '1' : '0' ?>"
             data-proposal-snapshot="<?= e($proposalSnapshot) ?>">
        <h2 id="meetup-plans-title" tabindex="-1">Meet-up plans <?= help_tip('Meet-up plans', 'Propose a date, time and public place, or one of the site\'s events. Both of you confirm when the exchange is done, and we\'ll check in privately afterwards.', 'meet-up-plans') ?></h2>
        <p class="safety-note">Whenever possible, arrange to meet at an official event listed on the site. These public, organised meet-ups are a safer option.</p>
        <div class="meetup-proposal-list" id="meetup-proposal-list" aria-live="polite">
            <?php foreach ($meetupProposals as $proposal): ?>
                <article class="meetup-proposal">
                    <?php if (is_dropoff($proposal)): // a drop-off: answered and followed on its card in the chat ?>
                    <p><strong><?= e($proposal['proposer_name']) ?></strong> offered to leave it by
                        <?= e(dropoff_by_label((string) $proposal['starts_at'])) ?> at <strong><?= e($proposal['meetup_name'] . ', ' . $proposal['location']) ?></strong>
                        <span class="tag"><?= e(ucfirst($proposal['status'])) ?></span></p>
                    <?php else: ?>
                    <p><strong><?= e($proposal['proposer_name']) ?></strong> proposed
                        <?= e(meetup_proposal_when($proposal['starts_at'])) ?> at <strong><?= e($proposal['location']) ?></strong>
                        <span class="tag"><?= e(ucfirst($proposal['status'])) ?></span></p>
                    <?php if ($proposal['meetup_name'] !== ''): ?><p class="meta">Official site event: <strong><?= e($proposal['meetup_name']) ?></strong></p><?php endif; ?>
                    <?php endif; ?>
                    <?php if ($proposal['note'] !== ''): ?><p><?= nl2br(e($proposal['note'])) ?></p><?php endif; ?>
                    <?php if (!empty($proposal['has_card']) && ($proposal['status'] === 'pending' || (is_dropoff($proposal) && $proposal['status'] === 'accepted'))): // answered on its card in the chat ?>
                        <p class="meta"><a href="#proposal-<?= (int) $proposal['id'] ?>"><?= $proposal['status'] === 'pending' && (int) $proposal['recipient_id'] === $me ? 'Accept or decline it in the conversation' : 'See it in the conversation' ?></a></p>
                    <?php elseif ($proposal['status'] === 'pending'): ?>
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
                        <a class="button small ghost" href="meetup-plan-calendar?id=<?= (int) $proposal['id'] ?>">Add to calendar</a>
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
            <?php if ($meetupProposals): // with JavaScript, the plans are shown first and this starts the steps ?>
                <p class="meetup-start-wrap" hidden><button type="button" class="button" id="meetup-start">Suggest a meet-up</button></p>
            <?php endif; ?>
            <?php // Step by step in the Meet up popup (js/app.js); without JavaScript, all the steps show at once. ?>
            <form method="post" action="meetup-proposal" class="meetup-proposal-form" id="meetup-proposal-form">
                <?= csrf_field() ?>
                <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                <?php if ($proposalMeetups): ?>
                    <fieldset class="meetup-step" data-step="where">
                        <legend>Where would you like to meet?</legend>
                        <p class="hint"><?= $customAllowed
                            ? 'The site\'s own events and places are public and organised, so they\'re the safest choice.'
                            : 'The seller meets at organised events and places only, so choose one of the site\'s.' ?></p>
                        <div class="meetup-choices">
                            <?php foreach ($proposalMeetups as $i => $meetup): ?>
                                <label class="meetup-choice">
                                    <input type="radio" name="meetup_id" value="<?= (int) $meetup['id'] ?>" required
                                           data-summary="<?= e($meetup['name'] . ', ' . $meetup['proposal_starts_at']->format('D j M, H:i') . ', ' . $meetup['location']) ?>">
                                    <span class="meetup-choice-text">
                                        <strong><?= e($meetup['name']) ?></strong>
                                        <span><?= e($meetup['proposal_starts_at']->format('D j M Y, H:i')) ?></span>
                                        <span class="meta"><?= e($meetup['location']) ?></span>
                                    </span>
                                    <span class="tag option-badge">Site event</span>
                                </label>
                            <?php endforeach; ?>
                            <?php if ($customAllowed): ?>
                                <label class="meetup-choice">
                                    <input type="radio" name="meetup_id" value="0" required>
                                    <span class="meetup-choice-text">
                                        <strong>Somewhere else</strong>
                                        <span class="meta">Suggest a busy public place and a time</span>
                                    </span>
                                </label>
                            <?php endif; ?>
                        </div>
                        <p class="hint"><a href="meetups">See all events and places</a></p>
                    </fieldset>
                <?php endif; ?>
                <?php if ($customAllowed): ?>
                    <fieldset class="meetup-step" data-step="when"<?= $proposalMeetups ? ' data-custom-only="1"' : '' ?>>
                        <legend><?= $proposalMeetups ? 'If somewhere else: when and where?' : 'When and where?' ?></legend>
                        <label for="proposal-time">Date and time <span class="hint">Site local time</span></label>
                        <input id="proposal-time" name="starts_at" type="datetime-local" <?= $proposalMeetups ? '' : 'required' ?>>
                        <label for="proposal-location">Public meeting place</label>
                        <input id="proposal-location" name="location" maxlength="200" <?= $proposalMeetups ? '' : 'required' ?> placeholder="e.g. a busy café or the library entrance">
                        <p class="hint">Somewhere busy and public. Never a home address.</p>
                    </fieldset>
                <?php endif; ?>
                <fieldset class="meetup-step" data-step="note">
                    <legend>Anything to add?</legend>
                    <p class="meetup-summary" id="meetup-summary" hidden></p>
                    <label for="proposal-note">Note <span class="hint">Optional, e.g. “I’ll be by the door in a green coat”</span></label>
                    <textarea id="proposal-note" name="note" rows="3" maxlength="500"></textarea>
                    <button class="button" name="action" value="propose">Send meet-up suggestion</button>
                </fieldset>
            </form>
            <?php endif; ?>
            <?php if ($dropoffPoints && (int) $listing['user_id'] === $me): // the lister can offer to leave it somewhere instead (dropoff_lib.php) ?>
                <details class="dropoff-offer" id="dropoff-offer">
                    <summary class="button small ghost">Can't meet? Leave it at a drop-off point</summary>
                    <form method="post" action="meetup-proposal" class="dropoff-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                        <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                        <p class="hint">You leave it there, and <?= e($other['display_name']) ?> collects it with a code, so you don't need to meet.</p>
                        <fieldset>
                            <legend>Where will you leave it?</legend>
                            <div class="meetup-choices">
                                <?php foreach ($dropoffPoints as $point): ?>
                                    <?php $pointHours = dropoff_hours_label($point); $pointClosed = dropoff_closure_label($point); ?>
                                    <label class="meetup-choice">
                                        <input type="radio" name="dropoff_point" value="<?= e($point['key']) ?>" required
                                               data-open-days="<?= (int) $point['days'] ?>" data-hours="<?= e($pointHours) ?>" data-name="<?= e($point['name']) ?>"
                                               data-closed-from="<?= e((string) ($point['closed_from'] ?? '')) ?>" data-closed-until="<?= e((string) ($point['closed_until'] ?? '')) ?>" data-closed="<?= e($pointClosed) ?>">
                                        <span class="meetup-choice-text">
                                            <strong><?= e($point['name']) ?></strong>
                                            <span class="meta"><?= e($point['location']) ?></span>
                                            <?php if ($pointHours !== ''): ?><span class="meta"><?= e($pointHours) ?></span><?php endif; ?>
                                            <?php if ($pointClosed !== ''): ?><span class="tag tag-warning"><?= e($pointClosed) ?></span><?php endif; ?>
                                            <?php if (trim($point['notes']) !== ''): ?><span class="hint"><?= e($point['notes']) ?></span><?php endif; ?>
                                        </span>
                                        <span class="tag option-badge"><?= $point['kind'] === 'organisation' ? 'Organisation' : 'Site place' ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                        <label for="dropoff-by">Leave it by</label>
                        <input id="dropoff-by" name="leave_by" type="date" required
                               min="<?= e((new DateTimeImmutable('now', site_tz()))->format('Y-m-d')) ?>"
                               max="<?= e((new DateTimeImmutable('+' . DROPOFF_MAX_DAYS . ' days', site_tz()))->format('Y-m-d')) ?>"
                               aria-describedby="dropoff-closed">
                        <p class="dropoff-closed flash flash-error" id="dropoff-closed" role="status" hidden></p>
                        <label for="dropoff-note">Note <span class="hint">optional, e.g. "In a green bag with your name on"</span></label>
                        <textarea id="dropoff-note" name="note" rows="2" maxlength="500"></textarea>
                        <button class="button" name="action" value="propose_dropoff">Send drop-off suggestion</button>
                    </form>
                </details>
            <?php endif; ?>
        <?php endif; ?>
        <p class="safety-note">Keep plans public, don’t share your home address, and tell someone you trust where you’re going. <a href="rules#safety">Safety tips</a></p>
    </section>
    </details>
    <?php if ($listing['kind'] === 'time' && time_hours_enabled() && $thread): // a private note of time shared (timeswap_lib.php) ?>
        <?php $timeEntries = thread_time_hours($listingId, $me, $withId); $timeTotal = array_sum(array_map('intval', array_column($timeEntries, 'minutes'))); ?>
        <details class="time-hours" id="time-hours">
            <summary class="button small ghost">Time shared<?= $timeEntries ? ': ' . e(time_hours_label($timeTotal)) : '' ?></summary>
            <section class="time-hours-panel" aria-labelledby="time-hours-title">
                <h2 id="time-hours-title">Time shared <?= help_tip('Time shared', 'An optional note of how long each session took. Only the two of you see it, and each of you sees your own total on Time-swap hours. Nobody is ranked.', 'time-swap-hours') ?></h2>
                <?php if ($timeEntries): ?>
                    <ul class="time-hours-list">
                        <?php foreach ($timeEntries as $t): ?>
                            <li>
                                <span><strong><?= e(time_hours_label((int) $t['minutes'])) ?></strong>
                                    on <?= e((new DateTimeImmutable((string) $t['session_on']))->format('D j M Y')) ?>:
                                    <?= (int) $t['giver_id'] === $me ? 'you helped ' . e($t['receiver_name']) : e($t['giver_name']) . ' helped you' ?></span>
                                <?php if (!$blocked): ?>
                                    <form method="post" action="time-hours-action" class="inline" data-confirm="Remove this note? It stops counting for both of you.">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                                        <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                                        <input type="hidden" name="entry_id" value="<?= (int) $t['id'] ?>">
                                        <button class="button small ghost" name="action" value="remove">Remove<span class="sr-only"> this note</span></button>
                                    </form>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if (!$blocked): ?>
                    <form method="post" action="time-hours-action" class="time-hours-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="listing_id" value="<?= (int) $listingId ?>">
                        <input type="hidden" name="with_id" value="<?= (int) $withId ?>">
                        <fieldset>
                            <legend>Who shared their time?</legend>
                            <label class="radio"><input type="radio" name="giver_id" value="<?= $ownerId ?>" checked> <?= $ownerId === $me ? 'You helped ' . e($other['display_name']) : e($other['display_name']) . ' helped you' ?></label>
                            <label class="radio"><input type="radio" name="giver_id" value="<?= $ownerId === $me ? $withId : $me ?>"> <?= $ownerId === $me ? e($other['display_name']) . ' helped you' : 'You helped ' . e($other['display_name']) ?></label>
                        </fieldset>
                        <div class="charity-row">
                            <div>
                                <label for="time-hours-amount">How long <span class="hint">in hours, e.g. 1.5</span></label>
                                <input id="time-hours-amount" name="hours" inputmode="decimal" maxlength="5" required placeholder="1.5">
                            </div>
                            <div>
                                <label for="time-hours-date">When</label>
                                <input id="time-hours-date" name="session_on" type="date" required
                                       value="<?= e((new DateTimeImmutable('now', site_tz()))->format('Y-m-d')) ?>"
                                       max="<?= e((new DateTimeImmutable('now', site_tz()))->format('Y-m-d')) ?>">
                            </div>
                        </div>
                        <button class="button small" name="action" value="log">Note it</button>
                        <p class="hint"><?= e($other['display_name']) ?> is told, and either of you can remove it. <a href="time-swaps">Your time-swap hours</a></p>
                    </form>
                <?php endif; ?>
            </section>
        </details>
    <?php endif; ?>
    <?php endif; ?>
        </section>
    </div>
    <?php
    // ---------- Offers (items for sale) ----------
    $buyerId = $ownerId === $me ? $withId : $me;
    // Offers with a card in the conversation are answered there; only older ones are listed here.
    $withCards = offers_with_cards($listingId, $buyerId);
    $offers = array_values(array_filter(thread_offers($listingId, $buyerId), static fn (array $o): bool => !in_array((int) $o['id'], $withCards, true)));
    $agreed = accepted_offer($listingId, $buyerId);
    $iAmBuyer = $buyerId === $me;
    $offerReason = $iAmBuyer ? offer_unavailable_reason($listing, $me) : 'seller';
    ?>
    <?php if ($agreed || $offers): // offers are made from the toolbar and answered on their cards in the chat ?>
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

        <p class="hint offer-updated" id="offer-updated" role="status" hidden>The offers have changed. <a href="#offers" id="offer-refresh">Refresh to see them</a></p>
    </section>
    <?php endif; ?>

    <?php
    render_footer();
    exit;
}

/* ---------- Inbox (or the archive) ---------- */
$showArchived = ($_GET['view'] ?? '') === 'archived';
$showSnoozed = !$showArchived && ($_GET['view'] ?? '') === 'snoozed';
// Searching your messages is sent as a POST, so what people search for (sizes, places) never ends
// up in the address bar, browser history or the server's access logs.
$searchQuery = '';
$searchResults = null;
if (is_post() && isset($_POST['search'])) {
    verify_csrf();
    $searchQuery = input($_POST, 'search', MESSAGE_SEARCH_MAX);
    $searchResults = search_member_messages($me, $searchQuery);
}
$inboxSort = inbox_sort();
$inboxFilter = inbox_filter();
$selecting = ($_GET['select'] ?? '') === '1'; // ticking conversations, without JavaScript
$allThreads = sort_inbox_threads($showSnoozed ? snoozed_threads_for_user($me) : message_threads_for_user($me, $showArchived), $inboxSort);
// Buying / Selling / Unread: one tap to narrow the list (counts from the whole folder).
$filterCounts = [];
foreach (INBOX_FILTERS as $filterKey => $filterLabel) {
    $filterCounts[$filterKey] = count(filter_inbox_threads($allThreads, $filterKey, $me));
}
$threads = filter_inbox_threads($allThreads, $inboxFilter, $me);
$threadSnapshot = message_threads_snapshot($threads);
$archivedCount = $showArchived ? count($allThreads) : archived_thread_count($me);
$snoozedCount = $showSnoozed ? count($allThreads) : count(snoozed_threads_for_user($me));
$folder = $showArchived ? 'archived' : ($showSnoozed ? 'snoozed' : '');
$folderLink = static fn (string $filter): string => 'messages' . (($q = http_build_query(array_filter(['view' => $folder, 'filter' => $filter]))) !== '' ? '?' . $q : '');
render_header($showArchived ? 'Archived messages' : ($showSnoozed ? 'Snoozed messages' : 'Messages'));
?>
<div class="messages-head">
    <h1><?= $showArchived ? 'Archived messages' : ($showSnoozed ? 'Snoozed messages' : 'Messages') ?></h1>
    <?php // The order of conversations, remembered on this device (it changes as soon as it's picked, with JavaScript). ?>
    <form method="get" action="messages" class="inbox-sort">
        <?php if ($folder !== ''): ?><input type="hidden" name="view" value="<?= e($folder) ?>"><?php endif; ?>
        <?php if ($inboxFilter !== ''): ?><input type="hidden" name="filter" value="<?= e($inboxFilter) ?>"><?php endif; ?>
        <label for="inbox-sort">Sort</label>
        <select id="inbox-sort" name="sort">
            <?php foreach (INBOX_SORTS as $sortKey => $sortLabel): ?>
                <option value="<?= e($sortKey) ?>" <?= $inboxSort === $sortKey ? 'selected' : '' ?>><?= e($sortLabel) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="button small ghost inbox-sort-go">Sort</button>
    </form>
</div>
<?php render_message_nav($folder, $inboxFilter, $filterCounts, $snoozedCount, $archivedCount,
    static fn (string $f, string $filter): string => 'messages' . (($q = http_build_query(array_filter(['view' => $f, 'filter' => $filter]))) !== '' ? '?' . $q : ''),
    $searchQuery, $selecting); ?>
<?php if ($searchResults !== null): ?>
    <section class="message-search-results" aria-labelledby="message-search-heading">
        <h2 id="message-search-heading">
            <?php if (mb_strlen(trim($searchQuery)) < MESSAGE_SEARCH_MIN): ?>
                Type at least <?= MESSAGE_SEARCH_MIN ?> characters to search
            <?php elseif (!$searchResults): ?>
                No messages mention “<?= e($searchQuery) ?>”
            <?php else: ?>
                <?= count($searchResults) ?> conversation<?= count($searchResults) === 1 ? '' : 's' ?> mention “<?= e($searchQuery) ?>”
            <?php endif; ?>
        </h2>
        <?php if ($searchResults): ?>
            <ul class="search-result-list">
                <?php foreach ($searchResults as $r): ?>
                    <li>
                        <a href="messages?listing=<?= (int) $r['listing_id'] ?>&amp;with=<?= (int) $r['other_id'] ?>">
                            <span class="who"><?= e($r['display_name']) ?> <span class="meta">· <?= e($r['title']) ?></span></span>
                            <span class="preview"><?= (int) $r['sender_id'] === $me ? 'You: ' : '' ?><?= message_search_snippet((string) $r['body'], trim($searchQuery)) ?></span>
                            <span class="meta"><?= e(nice_date($r['created_at'])) ?><?= (int) $r['matches'] > 1 ? ' · ' . (int) $r['matches'] . ' matching messages' : '' ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if (count($searchResults) === MESSAGE_SEARCH_LIMIT): ?><p class="hint">Showing the <?= MESSAGE_SEARCH_LIMIT ?> most recent conversations that match.</p><?php endif; ?>
        <?php endif; ?>
        <p><a href="messages">&larr; Back to your inbox</a></p>
    </section>
    <?php render_footer();
    exit; ?>
<?php endif; ?>
<?php if ($showSnoozed): ?>
    <p class="hint">Snoozed conversations come back to your inbox as unread at the time you chose, or sooner if a new message arrives. To bring one back now, open it and press <strong>Snoozed</strong>.</p>
<?php endif; ?>
<?php if ($showArchived): ?>
    <p class="hint">Archived conversations are hidden from your inbox but nothing is deleted, and the other member isn't told. A new message from either of you brings a conversation back.<?php if (auto_archive_days()): ?> Conversations about sold or removed items are archived automatically after <?= auto_archive_days() ?> days without new messages.<?php endif; ?></p>
<?php endif; ?>
<p class="hint message-poll-status" id="message-poll-status" role="status" hidden></p>
<div class="message-workspace inbox-workspace">
    <aside class="message-sidebar" aria-label="Conversations">
        <h2 class="message-sidebar-title"><?= $showArchived ? 'Archived' : 'Conversations' ?></h2>
        <div class="message-list-scroll">
            <div class="empty message-inbox-empty" id="messages-empty" <?= $threads ? 'hidden' : '' ?>>
                <?php if ($inboxFilter !== '' && $allThreads): ?>
                    <p>No <?= e(mb_strtolower(INBOX_FILTERS[$inboxFilter])) ?> conversations here. <a href="<?= e($folderLink('')) ?>">Show all</a></p>
                <?php elseif ($showSnoozed): ?>
                    <p>Nothing snoozed. Open a conversation and choose <strong>Snooze</strong> to come back to it later.</p>
                <?php elseif ($showArchived): ?>
                    <p>No archived conversations. Open a conversation and choose “Archive conversation” to tidy it away.</p>
                <?php else: ?>
                    <?= site_cat('', '{Cat} is keeping the sofa warm.') ?>
                    <p>No conversations yet. Find something you like and message the lister to arrange a meet-up.</p>
                    <p><a class="button" href="./">Browse listings</a></p>
                <?php endif; ?>
            </div>
            <?php render_message_inbox($threads, $me, $threadSnapshot, 0, 0, $showArchived, $folder, $inboxFilter, $selecting); ?>
        </div>
    </aside>
    <section class="message-placeholder" aria-label="No conversation selected">
        <h2>Choose a conversation</h2>
        <p>Your messages will appear here. Select a conversation to view or reply.</p>
    </section>
</div>
<?php
render_footer();

/** The list's read/unread icon: an open envelope ("mark as read") or a closed one with a dot ("mark as unread"). Same paths in app.js. */
function inbox_read_svg(bool $markRead): string
{
    return '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="14" height="14"><path d="'
        . ($markRead ? 'M3 10l9-6 9 6v10H3zM3 10l9 6 9-6' : 'M3 6h13M3 6v12h18v-7M3 6l9 7 4-3M19 7.5a2.5 2.5 0 1 0 0-.01') . '"/></svg>';
}

/** The small "muted" mark in the list (a speaker with a cross). Same path in app.js. */
function mute_svg(): string
{
    return '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="14" height="14"><path d="M11 5 6 9H2v6h4l5 4zM23 9l-6 6M17 9l6 6"/></svg>';
}

function message_threads_snapshot(array $threads): string
{
    return implode('|', array_map(
        static fn (array $thread): string => implode(':', [
            (int) $thread['listing_id'], (int) $thread['other_id'], (int) $thread['last_id'],
            (int) $thread['unread'], $thread['status'], (int) $thread['reserved'], empty($thread['pinned_at']) ? 0 : 1,
            empty($thread['muted']) ? 0 : 1,
        ]),
        $threads
    ));
}

/**
 * The folders (Inbox / Snoozed / Archived), the Buying / Selling / Unread chips and a Search button
 * at the end of the chip row. Shown on the inbox page and beside an open conversation, so they
 * stay put when a conversation is opened. $link(folder, filter) gives each link's address.
 */
function render_message_nav(string $folder, string $filter, array $filterCounts, int $snoozedCount, int $archivedCount, callable $link, string $searchQuery = '', bool $selecting = false): void
{
    $here = $link($folder, $filter);
    ?>
    <nav class="message-views" aria-label="Message folders">
        <a href="<?= e($link('', '')) ?>" <?= $folder === '' ? 'aria-current="page"' : '' ?>>Inbox</a>
        <?php if ($snoozedCount || $folder === 'snoozed'): ?>
            <a href="<?= e($link('snoozed', '')) ?>" <?= $folder === 'snoozed' ? 'aria-current="page"' : '' ?>>Snoozed <span class="count"><?= $snoozedCount ?></span></a>
        <?php endif; ?>
        <a href="<?= e($link('archived', '')) ?>" <?= $folder === 'archived' ? 'aria-current="page"' : '' ?>>Archived <span class="count"><?= $archivedCount ?></span></a>
    </nav>
    <div class="inbox-filter-row">
        <nav class="inbox-filters" aria-label="Show">
            <?php foreach (INBOX_FILTERS as $filterKey => $filterLabel): ?>
                <a class="inbox-filter" href="<?= e($link($folder, $filterKey)) ?>" <?= $filter === $filterKey ? 'aria-current="page"' : '' ?>><?= e($filterLabel) ?>
                    <span class="count"><?= (int) ($filterCounts[$filterKey] ?? 0) ?></span></a>
            <?php endforeach; ?>
        </nav>
        <div class="inbox-tools">
        <?php if (($filterCounts['unread'] ?? 0) > 0): // one tap to clear every unread message ?>
            <form method="post" action="conversation-action" class="inbox-read-all">
                <?= csrf_field() ?>
                <input type="hidden" name="return" value="<?= e($here) ?>">
                <button type="submit" class="inbox-filter" name="action" value="read_all"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="M2 12.5l4.5 4.5L15 8.5M10 16l1 1 8.5-8.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>Mark all read</button>
            </form>
        <?php endif; ?>
        <?php // Tick several conversations to mark read or archive (?select=1 without JavaScript). ?>
        <a class="inbox-filter inbox-select-toggle" href="<?= e($selecting ? $here : $here . (str_contains($here, '?') ? '&' : '?') . 'select=1') ?>"
           <?= $selecting ? 'aria-pressed="true"' : 'aria-pressed="false"' ?> data-off="<?= e($here) ?>"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><rect x="3" y="3" width="18" height="18" rx="4" fill="none" stroke="currentColor" stroke-width="2"/><path d="M8 12l3 3 5-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="inbox-select-label"><?= $selecting ? 'Done' : 'Select' ?></span></a>
        <?php // Search: a button that opens the box (sent as a POST, so searches stay out of the address bar). ?>
        <details class="message-search-toggle" <?= $searchQuery !== '' ? 'open' : '' ?>>
            <summary class="inbox-filter"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"/><path d="M16.5 16.5L21 21" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Search</summary>
            <form method="post" action="messages" class="message-search" role="search">
                <?= csrf_field() ?>
                <label class="sr-only" for="message-search">Search your messages</label>
                <input id="message-search" name="search" type="search" maxlength="<?= MESSAGE_SEARCH_MAX ?>" value="<?= e($searchQuery) ?>"
                       placeholder="e.g. size 12 or library" autocomplete="off" enterkeyhint="search">
                <button type="submit" class="button small">Search</button>
            </form>
        </details>
        </div>
    </div>
    <?php
}

/** The view/filter to carry on conversation links, so the list beside them stays the same. */
function message_list_keep(string $folder, string $filter): string
{
    $q = http_build_query(array_filter(['view' => $folder, 'filter' => $filter]));
    return $q !== '' ? '&' . $q : '';
}

function render_message_inbox(
    array $threads,
    int $me,
    string $snapshot,
    int $activeListing = 0,
    int $activeOther = 0,
    bool $archived = false,
    string $folder = '',
    string $filter = '',
    bool $selecting = false
): void {
    // Where pinning from the list comes back to: this conversation, or this folder and filter.
    $returnTo = $activeListing ? "messages?listing={$activeListing}&with={$activeOther}" . message_list_keep($folder, $filter)
        : 'messages' . (($q = http_build_query(array_filter(['view' => $folder, 'filter' => $filter]))) !== '' ? '?' . $q : '');
    ?>
    <?php // Shown while ticking conversations: act on all the ticked ones at once (conversation-action.php). ?>
    <form method="post" action="conversation-action" class="inbox-bulk bulk-dock" id="inbox-bulk" <?= $selecting ? '' : 'hidden' ?>>
        <?= csrf_field() ?>
        <input type="hidden" name="return" value="<?= e($returnTo) ?>">
        <span class="inbox-bulk-count" id="inbox-bulk-count" aria-live="polite">Tick conversations</span>
        <span class="inbox-bulk-actions">
            <button type="submit" class="button small ghost" name="action" value="bulk_read">Mark read</button>
            <?php if ($folder === 'archived' || ($folder === '' && $archived)): ?>
                <button type="submit" class="button small ghost" name="action" value="bulk_unarchive">Move to inbox</button>
            <?php else: ?>
                <button type="submit" class="button small ghost" name="action" value="bulk_archive">Archive</button>
            <?php endif; ?>
        </span>
    </form>
    <ul class="inbox<?= $selecting ? ' is-selecting' : '' ?>" id="message-inbox" data-csrf="<?= e(csrf_token()) ?>" data-view="<?= e($folder !== '' ? $folder : ($archived ? 'archived' : 'inbox')) ?>" data-sort="<?= e(inbox_sort()) ?>" data-filter="<?= e($filter) ?>" data-return="<?= e($returnTo) ?>" data-me="<?= $me ?>"
        data-active-listing-id="<?= $activeListing ?>" data-active-other-id="<?= $activeOther ?>"
        data-snapshot="<?= e($snapshot) ?>" <?= !$threads ? 'hidden' : '' ?>>
        <?php foreach ($threads as $t):
            $active = (int) $t['listing_id'] === $activeListing && (int) $t['other_id'] === $activeOther; ?>
            <li class="<?= $t['unread'] ? 'unread ' : '' ?><?= $active ? 'active ' : '' ?><?= !empty($t['pinned_at']) ? 'pinned ' : '' ?><?= !empty($t['muted']) ? 'muted' : '' ?>"
                data-listing="<?= (int) $t['listing_id'] ?>" data-with="<?= (int) $t['other_id'] ?>">
                <label class="inbox-check"><input type="checkbox" name="conv[]" form="inbox-bulk" value="<?= (int) $t['listing_id'] ?>-<?= (int) $t['other_id'] ?>"><span class="sr-only">Select the conversation with <?= e($t['display_name']) ?></span></label>
                <a href="messages?listing=<?= (int) $t['listing_id'] ?>&amp;with=<?= (int) $t['other_id'] ?><?= e(message_list_keep($folder, $filter)) ?>"<?= $active ? ' aria-current="page"' : '' ?>>
                    <?php if (($thumb = (string) photo_thumb_url($t['photo'] ?? null)) !== ''): // the item it's about, at a glance ?>
                        <span class="message-avatar message-thumb" aria-hidden="true"><img src="<?= e($thumb) ?>" alt="" loading="lazy"></span>
                    <?php else: ?>
                        <span class="message-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($t['display_name'], 0, 1))) ?></span>
                    <?php endif; ?>
                    <span class="message-details">
                        <span class="who"><?php if (!empty($t['pinned_at'])): ?><span class="pin-mark" title="Pinned"><?= pin_svg() ?><span class="sr-only">Pinned: </span></span><?php endif; ?><?= e($t['display_name']) ?>
                            <?php if (!empty($t['muted'])): ?><span class="mute-mark" title="Muted"><?= mute_svg() ?><span class="sr-only">(muted)</span></span><?php endif; ?>
                            <?php if ($t['unread']): ?><span class="badge<?= !empty($t['muted']) ? ' is-muted' : '' ?>"><?= (int) $t['unread'] ?></span><?php endif; ?>
                        </span>
                        <span class="about"><?= e($t['title']) ?><?= match ($t['status']) {
                            'removed' => ' (removed)',
                            'done' => ' (sold)',
                            'stale' => ' (needs confirmation)',
                            'pending', 'rejected' => ' (unavailable)',
                            default => $t['reserved'] ? ' (reserved)' : '',
                        } ?></span>
                        <span class="preview"><?= e(inbox_preview($t, $me)) ?></span>
                    </span>
                    <span class="when"><?= e(nice_date($t['created_at'])) ?></span>
                </a>
                <?php if (!$archived): // pin to the top of the inbox (or unpin), right from the list ?>
                    <?php $pinned = !empty($t['pinned_at']); ?>
                    <form method="post" action="conversation-action" class="inbox-pin">
                        <?= csrf_field() ?>
                        <input type="hidden" name="listing_id" value="<?= (int) $t['listing_id'] ?>">
                        <input type="hidden" name="with_id" value="<?= (int) $t['other_id'] ?>">
                        <input type="hidden" name="return" value="<?= e($returnTo) ?>">
                        <button class="inbox-pin-button<?= $pinned ? ' is-on' : '' ?>" name="action" value="<?= $pinned ? 'unpin' : 'pin' ?>" aria-pressed="<?= $pinned ? 'true' : 'false' ?>"
                                title="<?= $pinned ? 'Unpin' : 'Pin to the top' ?>"><?= pin_svg() ?><span class="sr-only"><?= $pinned ? 'Unpin' : 'Pin' ?> the conversation with <?= e($t['display_name']) ?></span></button>
                        <?php if ($t['unread']): ?>
                            <button class="inbox-pin-button inbox-read-button" name="action" value="read" title="Mark as read"><?= inbox_read_svg(true) ?><span class="sr-only">Mark the conversation with <?= e($t['display_name']) ?> as read</span></button>
                        <?php elseif ((int) $t['sender_id'] !== $me): // only something they sent can be unread ?>
                            <button class="inbox-pin-button inbox-read-button" name="action" value="unread" title="Mark as unread"><?= inbox_read_svg(false) ?><span class="sr-only">Mark the conversation with <?= e($t['display_name']) ?> as unread</span></button>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>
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
