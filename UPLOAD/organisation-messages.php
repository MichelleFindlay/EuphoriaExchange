<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * An organisation's shared inbox: every conversation about its listings, which anyone who helps
 * run it (owners and managers, once they've accepted) can read and answer. Replies are sent as the
 * organisation; who wrote each one is kept (messages.sent_by) and shown to the people running it,
 * not to the member they're talking to. The organisation only answers here: it can't start a
 * conversation, and offer and meet-up cards aren't used with it (see organisation_lib.php).
 */
$user = require_login();
$uid = (int) $user['id'];
$orgId = (int) ($_GET['id'] ?? 0);
$org = find_organisation($orgId);
// Only the people running it: not the team, and not admins who don't run it (these are private messages).
if (!$org || organisation_role(organisation_membership($orgId, $uid)) === '') {
    flash('error', $org ? 'Only the people running ' . $org['name'] . ' can read its messages.' : 'That organisation isn\'t available.');
    redirect($org ? 'organisation?id=' . $orgId : 'organisations');
}
// No account yet means nothing has been listed for it, so there's nothing to show: an empty inbox.
$accountId = $org['account_id'] !== null ? (int) $org['account_id'] : 0;
$base = 'organisation-messages?id=' . $orgId;

$listingId = (int) ($_GET['listing'] ?? 0);
$withId = (int) ($_GET['with'] ?? 0);

/* ---------- One conversation ---------- */
if ($accountId && $listingId && $withId) {
    $stmt = db()->prepare('SELECT * FROM listings WHERE id = ? AND user_id = ?');
    $stmt->execute([$listingId, $accountId]);
    $listing = $stmt->fetch();
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$withId]);
    $other = $stmt->fetch();
    $threadStmt = db()->prepare('SELECT 1 FROM messages WHERE listing_id = ?
        AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?)) LIMIT 1');
    $threadStmt->execute([$listingId, $accountId, $withId, $withId, $accountId]);
    if (!$listing || !$other || $withId === $accountId || !$threadStmt->fetchColumn()) {
        flash('error', 'That conversation doesn\'t exist.');
        redirect($base);
    }
    $isSite = is_site_account($other);
    $threadUrl = $base . '&listing=' . $listingId . '&with=' . $withId;
    $blocked = member_blocked_between($uid, $withId);

    $error = '';
    $body = '';
    if (is_post()) {
        verify_csrf();
        $body = input($_POST, 'body', 2000);
        if (paused_for($user)) {
            $error = site_pause_message();
        } elseif (messaging_paused($user)) {
            $error = 'A moderator has paused your messages until ' . date('j F, H:i', strtotime($user['messages_paused_until'] . ' UTC')) . '.';
        } elseif ($blocked) {
            $error = 'You can\'t reply to this member, because one of you has blocked the other. Someone else who runs ' . $org['name'] . ' can.';
        } elseif ($other['is_banned']) {
            $error = 'This member can\'t receive messages right now.';
        } elseif ($body === '') {
            $error = 'Write a message first.';
        } elseif (($problem = message_send_problem($user, $listingId, $withId, $body, false)) !== '') {
            $error = $problem; // brand-new account limits apply to the person writing (lib/community/scam_lib.php)
        } else {
            db()->prepare('INSERT INTO messages (listing_id, sender_id, recipient_id, body, risk_flags, sent_by) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$listingId, $accountId, $withId, $body, implode(',', message_risks($body, false)), $uid]);
            $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
            $stmt->execute([$accountId]);
            if ($account = $stmt->fetch()) {
                send_message_notification($other, $account, $listing);
            }
            redirect($threadUrl . '#latest');
        }
    }

    // Read by one of the team counts as read for the organisation.
    db()->prepare('UPDATE messages SET read_at = CURRENT_TIMESTAMP, seen_at = COALESCE(seen_at, CURRENT_TIMESTAMP)
                   WHERE listing_id = ? AND sender_id = ? AND recipient_id = ? AND read_at IS NULL')
        ->execute([$listingId, $withId, $accountId]);
    $stmt = db()->prepare(
        'SELECT * FROM (SELECT m.*, writer.display_name AS writer_name FROM messages m LEFT JOIN users writer ON writer.id = m.sent_by
            WHERE m.listing_id = ? AND ((m.sender_id = ? AND m.recipient_id = ?) OR (m.sender_id = ? AND m.recipient_id = ?))
            ORDER BY m.id DESC LIMIT 200) t ORDER BY id'
    );
    $stmt->execute([$listingId, $accountId, $withId, $withId, $accountId]);
    $thread = $stmt->fetchAll();
    $messagePhotos = message_photos_for(array_column($thread, 'id'));

    render_header('Messages for ' . $org['name']);
    ?>
    <section class="organisation-inbox">
        <p><a href="<?= e($base) ?>">&larr; All of <?= e($org['name']) ?>'s messages</a></p>
        <div class="thread-head">
            <?php if ($isSite): ?>
                <h1><?= e($other['display_name']) ?> <span class="tag">Site team</span></h1>
            <?php else: ?>
                <h1><a href="member?id=<?= $withId ?>"><?= e($other['display_name']) ?></a><?php if ($other['pronouns'] !== ''): ?> <span class="pronouns">(<?= e($other['pronouns']) ?>)</span><?php endif; ?></h1>
            <?php endif; ?>
            <p>About: <a href="listing?id=<?= $listingId ?>"><?= e($listing['title']) ?></a>
                <?php if ($listing['status'] !== 'active'): ?><span class="tag"><?= e(LISTING_STATUSES[$listing['status']] ?? $listing['status']) ?></span><?php endif; ?></p>
            <p class="hint">You're answering as <strong><?= e($org['name']) ?></strong>. Everyone who runs it can see this conversation and who wrote each reply; <?= e($other['display_name']) ?> only sees <?= e($org['name']) ?>.
                To mark it sold or reserve it, use the buttons on <a href="listing?id=<?= $listingId ?>">the listing</a>.</p>
        </div>
        <ol class="thread">
            <?php foreach ($thread as $i => $m):
                $fromOrg = (int) $m['sender_id'] === $accountId;
                $hiddenByTeam = !empty($m['hidden_at']);
                $deleted = !empty($m['deleted_at']) || $hiddenByTeam;
                $who = $fromOrg ? $org['name'] . ($m['writer_name'] !== null ? ' (' . $m['writer_name'] . ')' : '') : (string) $other['display_name']; ?>
                <li class="bubble <?= $fromOrg ? 'mine' : 'theirs' ?><?= $deleted ? ' is-deleted' : '' ?>" data-message-id="<?= (int) $m['id'] ?>"<?= $i === count($thread) - 1 ? ' id="latest"' : '' ?>>
                    <?php if ($deleted): ?>
                        <div class="bubble-body bubble-deleted"><?= $hiddenByTeam ? 'Hidden by a moderator' : 'Message deleted' ?></div>
                    <?php else: ?>
                        <?php if ($m['body'] !== ''): ?><div class="bubble-body"><?= message_text_html((string) $m['body']) ?></div><?php endif; ?>
                        <?= render_message_photos($messagePhotos[(int) $m['id']] ?? [], $who) ?>
                        <?php if (!$fromOrg && ($warning = message_risk_warning((string) $m['risk_flags'])) !== ''): ?>
                            <p class="message-warning" role="note"><span aria-hidden="true">&#9888;</span> <?= e($warning) ?></p>
                        <?php endif; ?>
                    <?php endif; ?>
                    <div class="bubble-foot"><div class="bubble-meta"><?= e($who) ?> · <?= e(nice_date((string) $m['created_at'])) ?></div></div>
                </li>
            <?php endforeach; ?>
        </ol>
        <?php if ($isSite): ?>
            <p class="hint">Messages from the site team about this listing. Replies here go to the site team.</p>
        <?php endif; ?>
        <form method="post" action="<?= e($threadUrl) ?>" class="organisation-reply">
            <?= csrf_field() ?>
            <?php if ($error !== ''): ?><p class="flash flash-error" role="alert"><?= e($error) ?></p><?php endif; ?>
            <label for="org-reply">Reply as <?= e($org['name']) ?></label>
            <textarea id="org-reply" name="body" rows="4" maxlength="2000" required><?= e($body) ?></textarea>
            <button type="submit" class="button">Send</button>
        </form>
        <p class="safety-note">Meeting up? Pick somewhere public and tell a friend. <a href="rules#safety">Safety tips</a></p>
    </section>
    <?php
    render_footer();
    exit;
}

/* ---------- The inbox ---------- */
$conversations = $accountId ? organisation_conversations($accountId) : [];
render_header('Messages for ' . $org['name']);
?>
<div class="page-head">
    <h1>Messages for <?= e($org['name']) ?></h1>
    <a class="button ghost" href="organisation?id=<?= $orgId ?>">View profile</a>
</div>
<p class="lede">Conversations about <?= e($org['name']) ?>'s listings. Everyone who runs it sees them here and can reply as the organisation.</p>
<?php if (!$conversations): ?>
    <div class="empty"><p>No messages yet. When members message about the organisation's listings, they show here.</p></div>
<?php else: ?>
    <ul class="wanted-list organisation-conversations">
        <?php foreach ($conversations as $c): ?>
            <li>
                <a class="wanted-item" href="<?= e($base . '&listing=' . (int) $c['listing_id'] . '&with=' . (int) $c['other_id']) ?>">
                    <span class="wanted-title"><?= e($c['display_name']) ?>
                        <?php if ((int) $c['unread']): ?><span class="badge"><?= (int) $c['unread'] ?><span class="sr-only"> unread</span></span><?php endif; ?></span>
                    <span class="meta">About <?= e($c['title']) ?> · <?= e(nice_date((string) $c['last_at'])) ?></span>
                    <?php if ($c['last_body'] !== null && $c['last_body'] !== ''): ?><span class="organisation-summary"><?= e(mb_strimwidth((string) $c['last_body'], 0, 120, '…')) ?></span><?php endif; ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php render_footer();
