<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
$me = (int) $user['id'];
$type = input($_GET, 'type', 20);
$targetId = (int) ($_GET['id'] ?? 0);
$errors = [];
$details = '';
$reason = '';

$resolveTarget = static function (string $type, int $id, int $reporter) use ($user): ?array {
    if ($id < 1) {
        return null;
    }
    if ($type === 'member') {
        $stmt = db()->prepare('SELECT id, display_name FROM users WHERE id = ? AND id <> ?');
        $stmt->execute([$id, $reporter]);
        $member = $stmt->fetch();
        return $member ? ['label' => 'Member: ' . $member['display_name'], 'user_id' => (int) $member['id']] : null;
    }
    if ($type === 'listing') {
        $stmt = db()->prepare(
            'SELECT l.id, l.title, l.status, l.user_id, l.user_id AS owner_id, u.is_banned AS owner_banned, u.listings_paused_at AS owner_paused
             FROM listings l JOIN users u ON u.id = l.user_id WHERE l.id = ?'
        );
        $stmt->execute([$id]);
        $listing = $stmt->fetch() ?: null;
        // Only listings they can open: this page shows the title, so it mustn't give away drafts or ones in review.
        $blocked = $listing && !can_moderate($user) && member_blocked_between($reporter, (int) $listing['owner_id']);
        return $listing && (int) $listing['user_id'] !== $reporter && listing_visible_to($listing, $user, $blocked)
            ? ['label' => 'Listing: ' . $listing['title'], 'listing_id' => (int) $listing['id'], 'user_id' => (int) $listing['user_id']]
            : null;
    }
    if ($type === 'bundle') {
        $bundle = find_bundle($id);
        return $bundle && (int) $bundle['owner_id'] !== $reporter
            && bundle_visible_to($bundle, $user, count(bundle_items($id))) // the same rule as the bundle's own page
            ? ['label' => 'Bundle: ' . $bundle['title'], 'bundle_id' => (int) $bundle['id'], 'user_id' => (int) $bundle['owner_id']]
            : null;
    }
    if ($type === 'message') {
        $stmt = db()->prepare('SELECT id, listing_id, sender_id, recipient_id, body, IFNULL(deleted_at, hidden_at) AS deleted_at FROM messages WHERE id = ?');
        $stmt->execute([$id]);
        $message = $stmt->fetch();
        if (!$message || (int) $message['sender_id'] === $reporter || (int) $message['recipient_id'] !== $reporter) {
            return null;
        }
        return [
            // A deleted message can still be reported (moderators see what it said), but its text isn't shown here.
            'label' => 'Message: ' . ($message['deleted_at'] !== null ? '(deleted or hidden)' : mb_strimwidth(listing_link_preview(message_preview_text((string) $message['body'])), 0, 100, '…')),
            'message_id' => (int) $message['id'],
            'listing_id' => (int) $message['listing_id'],
            'user_id' => (int) $message['sender_id'],
        ];
    }
    return null;
};

$target = $resolveTarget($type, $targetId, $me);
if (!$target) {
    http_response_code(404);
    render_header('Report not found');
    echo '<div class="empty"><h1>Report not found</h1><p>This content can’t be reported from this account.</p></div>';
    render_footer();
    exit;
}

// "Report a problem" from a meet-up check-in: the meet-up's details are filled in.
$proposal = null;
$proposalId = (int) ($_GET['proposal'] ?? 0);
if ($proposalId && $type === 'member') {
    $stmt = db()->prepare(
        'SELECT p.*, l.title FROM meetup_proposals p JOIN listings l ON l.id = p.listing_id
         WHERE p.id = ? AND ((p.proposer_id = ? AND p.recipient_id = ?) OR (p.proposer_id = ? AND p.recipient_id = ?))'
    );
    $stmt->execute([$proposalId, $me, $target['user_id'], $target['user_id'], $me]);
    $proposal = $stmt->fetch() ?: null;
    if ($proposal) {
        $target['listing_id'] = (int) $proposal['listing_id'];
        $target['label'] .= ' (meet-up about “' . $proposal['title'] . '”)';
        if (!is_post()) {
            $details = 'About our meet-up for “' . $proposal['title'] . '” on ' . meetup_proposal_when($proposal['starts_at'])
                . ' at ' . $proposal['location'] . ".\n\nWhat happened: ";
        }
    }
}

if (is_post()) {
    verify_csrf();
    $reason = input($_POST, 'reason', 100);
    $details = input($_POST, 'details', 1000);
    if (!in_array($reason, MEMBER_REPORT_REASONS, true)) {
        $errors[] = 'Choose a reason for your report.';
    }
    $stmt = db()->prepare('SELECT COUNT(*) FROM member_reports WHERE reporter_id = ? AND created_at >= UTC_TIMESTAMP() - INTERVAL 1 HOUR');
    $stmt->execute([$me]);
    if ((int) $stmt->fetchColumn() >= 5) {
        $errors[] = 'You’ve reached the report limit for this hour. Please try again later.';
    }
    if (!$errors) {
        db()->prepare(
            'INSERT INTO member_reports (reporter_id, target_user_id, listing_id, message_id, bundle_id, reason, details)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $me,
            $target['user_id'] ?? null,
            $target['listing_id'] ?? null,
            $target['message_id'] ?? null,
            $target['bundle_id'] ?? null,
            $reason,
            $details,
        ]);
        flash('success', 'Thanks. Your report has been sent to the site admins for review.');
        if ($proposal) {
            record_checkin((int) $proposal['id'], $me, 'problem');
            flash('info', 'If you feel unsafe, stop messaging and block this member. If you\'re in danger, contact the emergency services.');
            redirect('messages?listing=' . (int) $proposal['listing_id'] . '&with=' . (int) $target['user_id']);
        }
        if ($type === 'bundle') {
            redirect('bundle?id=' . $targetId);
        }
        if ($type === 'message') {
            redirect('messages?listing=' . (int) $target['listing_id'] . '&with=' . (int) $target['user_id']);
        }
        redirect($type === 'listing' ? 'listing?id=' . $targetId : 'messages');
    }
}

render_header('Report content');
?>
<section class="form-page">
    <h1>Report content</h1>
    <p class="lede"><?= e($target['label']) ?></p>
    <p class="hint">Reports are private and reviewed by the site admins. If you feel unsafe, stop messaging and meet only in a public place.</p>
    <?php foreach ($errors as $error): ?><p class="field-error" role="alert"><?= e($error) ?></p><?php endforeach; ?>
    <form method="post" class="admin-panel">
        <?= csrf_field() ?>
        <label for="reason">Why are you reporting this?</label>
        <select id="reason" name="reason" required>
            <option value="">Choose a reason</option>
            <?php foreach (MEMBER_REPORT_REASONS as $option): ?>
                <option value="<?= e($option) ?>" <?= $reason === $option ? 'selected' : '' ?>><?= e(ucfirst($option)) ?></option>
            <?php endforeach; ?>
        </select>
        <label for="details">Anything else admins should know? <span class="hint">Optional</span></label>
        <textarea id="details" name="details" rows="5" maxlength="1000"><?= e($details) ?></textarea>
        <button type="submit" class="button">Send report</button>
    </form>
</section>
<?php render_footer(); ?>
