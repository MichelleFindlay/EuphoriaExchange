<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * "Verify with Discord" (see lib/members/discord_lib.php).
 *
 * GET  ?start=1&csrf= sends the member to Discord's sign-in page (a link, not a form: the
 *                     Content-Security-Policy's form-action 'self' would block a form
 *                     redirecting to discord.com)
 * POST action=unlink  removes the link
 * GET  ?code=&state=  Discord sending them back: check the state, read their roles, link
 *
 * Deliberately doesn't use require_login(), so members waiting for approval can verify.
 */
// Back from "Message me on Discord" on the launch page, which has no account (prelaunch_lib.php).
if (prelaunch_discord_returning()) {
    flash(...prelaunch_discord_finish());
    redirect('launch');
}

$user = current_user();
if ($user === null) {
    flash('info', 'Please log in first.');
    redirect('login');
}
$uid = (int) $user['id'];
$back = is_approved($user) ? 'account?section=security#discord' : 'account-status';

if (demo_active()) {
    flash('info', 'This is a demo, so Discord can\'t be linked. Join for real to do this.');
    redirect($back);
}

if (is_post()) {
    verify_csrf();
    $action = input($_POST, 'action', 20);
    if ($action === 'unlink') {
        $wasApprovedByDiscord = !empty($user['approved_by_discord']) && $user['approval'] === 'approved'
            && !$user['is_admin'] && !$user['is_moderator'];
        discord_unlink_member($user);
        flash('success', $wasApprovedByDiscord
            ? 'Your Discord account is unlinked. As that\'s what approved you, your account is waiting for approval again.'
            : 'Your Discord account is unlinked.');
        redirect($wasApprovedByDiscord ? 'account-status' : 'account?section=security#discord');
    }
    redirect($back);
}

if (isset($_GET['start'])) {
    $sent = is_string($_GET['csrf'] ?? null) ? $_GET['csrf'] : '';
    if (!hash_equals(csrf_token(), $sent)) {
        flash('error', 'That link had expired. Please try again.');
        redirect($back);
    }
    if (!discord_verify_ready()) {
        flash('error', 'Discord verification isn\'t switched on right now.');
        redirect($back);
    }
    if ($user['approval'] === 'rejected') {
        redirect('account-status');
    }
    $state = bin2hex(random_bytes(24));
    $_SESSION['discord_state'] = ['state' => $state, 'user_id' => $uid, 'at' => time()];
    redirect(discord_authorize_url($state));
}

/* ---------- Back from Discord ---------- */
$saved = $_SESSION['discord_state'] ?? null;
unset($_SESSION['discord_state']); // one use only
$state = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
$valid = is_array($saved) && $state !== '' && hash_equals((string) $saved['state'], $state)
    && (int) $saved['user_id'] === $uid && (int) $saved['at'] > time() - DISCORD_STATE_MINUTES * 60;
if (!$valid) {
    flash('error', 'That Discord sign-in had expired or didn\'t come from this browser. Please try again.');
    redirect($back);
}
if (isset($_GET['error'])) {
    flash('info', 'Discord verification was cancelled. You can try again any time.');
    redirect($back);
}
$code = is_string($_GET['code'] ?? null) ? $_GET['code'] : '';
if ($code === '' || strlen($code) > 200 || !discord_verify_ready()) {
    flash('error', 'Discord didn\'t send back what we needed. Please try again.');
    redirect($back);
}

try {
    $identity = discord_fetch_identity($code);
} catch (RuntimeException $ex) {
    flash('error', $ex->getMessage());
    redirect($back);
}
[$type, $message] = discord_link_member($user, $identity);
flash($type, $message);

// Read them again: they may have just been approved.
$stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
$stmt->execute([$uid]);
$fresh = $stmt->fetch();
redirect($fresh && is_approved($fresh) ? ($user['approval'] === 'pending' ? './' : 'account?section=security#discord') : 'account-status');
