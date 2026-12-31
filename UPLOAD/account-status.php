<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Shown to members who can't take part yet: their email isn't confirmed, or their
 * account is waiting for (or was refused) admin approval.
 * Deliberately doesn't use require_login(), which sends those members here.
 */
$user = current_user();
if ($user === null) {
    redirect('login');
}
if (is_approved($user)) {
    redirect('./');
}

$needsEmail = email_verification_required() && !is_email_verified($user);

// "Send the email again"
if (is_post() && $needsEmail && input($_POST, 'action', 20) === 'resend') {
    verify_csrf();
    $wait = verification_resend_wait((int) $user['id']);
    if ($wait > 0) {
        flash('error', 'We sent one very recently. Please wait ' . $wait . ' seconds and check your spam folder.');
    } elseif (send_verification_email($user)) {
        flash('success', 'Sent! Check your inbox (and spam folder) for an email from us.');
    } else {
        flash('error', 'Sorry, we couldn\'t send the email just now. Please try again later.');
    }
    redirect('account-status');
}

render_header('Your account');
?>
<section class="auth-box">
    <?php if ($user['approval'] === 'rejected'): ?>
        <h1>Your account wasn't approved</h1>
        <?php if ($user['approval_note'] !== ''): ?>
            <div class="flash flash-error">Reason: <?= e($user['approval_note']) ?></div>
        <?php endif; ?>
        <p>If you think this is a mistake, please contact the people who run this site.</p>
    <?php else: ?>
        <h1>Thanks for joining, <?= e($user['display_name']) ?>!</h1>
        <p class="lede">Just <?= $needsEmail && $user['approval'] === 'pending' ? 'two things' : 'one thing' ?> before you can take part:</p>

        <ol class="status-steps">
            <?php if ($needsEmail): ?>
                <li>
                    <strong>Confirm your email address.</strong>
                    We sent a link to <strong><?= e($user['email']) ?></strong>. Open it to confirm it's you. It works for <?= VERIFY_LINK_HOURS ?> hours.
                    <form method="post" class="resend-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="resend">
                        <button type="submit" class="button small ghost">Send the email again</button>
                    </form>
                    <p class="hint">Can't find it? Check your spam or junk folder.</p>
                </li>
            <?php endif; ?>
            <?php if ($user['approval'] === 'pending' && discord_verify_ready()): $discord = discord_settings(); ?>
                <li id="discord">
                    <strong>Verify with Discord, or wait for an admin to approve you.</strong>
                    If you're in our Discord server with the right role, you'll be approved straight away.
                    <?php if ($discord['hint'] !== ''): ?><?= e($discord['hint']) ?><?php endif; ?>
                    <?php if (!empty($user['discord_id'])): ?>
                        <p class="hint">Linked to Discord as <strong><?= e($user['discord_username']) ?></strong>, but it doesn't have the role yet<?= discord_recheck_ready() ? '. We check again each day, and approve you as soon as it does' : '' ?>.</p>
                    <?php endif; ?>
                    <p class="discord-actions">
                        <a class="button small" href="<?= e(discord_start_url()) ?>"><?= empty($user['discord_id']) ? 'Verify with Discord' : 'Check my Discord role again' ?></a>
                        <?php if ($discord['invite'] !== ''): ?><a class="button small ghost" href="<?= e($discord['invite']) ?>" target="_blank" rel="noopener noreferrer" data-direct>Join our Discord server</a><?php endif; ?>
                    </p>
                    <p class="hint">Discord asks you to share your username and your roles in our server. We keep only your Discord username and ID, never your Discord login, and only admins see them.</p>
                    <p class="hint">Otherwise, an admin will check your account by hand. <?= mail_enabled() ? 'We\'ll email you when you\'re approved.' : 'Log in again any time to check.' ?></p>
                </li>
            <?php elseif ($user['approval'] === 'pending'): ?>
                <li>
                    <strong>Wait for an admin to approve your account.</strong>
                    We check new accounts by hand to keep the community safe.
                    <?= mail_enabled() ? 'We\'ll email you when you\'re approved.' : 'Log in again any time to check.' ?>
                </li>
            <?php endif; ?>
        </ol>
        <?php if ($user['approval'] === 'pending'): ?>
            <?php
            $pushSetupError = '';
            try {
                $pushPublicKey = push_vapid_public_key();
            } catch (RuntimeException $ex) {
                error_log('Euphoria Exchange: browser push setup failed: ' . $ex->getMessage());
                $pushSetupError = $ex->getMessage();
            }
            ?>
            <section class="admin-panel" id="push-notifications">
                <h2>Browser and mobile notifications</h2>
                <p class="hint">Optionally get an alert when your account is approved. Push is sent only to devices you enable.</p>
                <p class="hint" id="push-status" role="status"><?= e($pushSetupError !== '' ? $pushSetupError : 'Push is not enabled on this device.') ?></p>
                <div id="push-settings" data-public-key="<?= e($pushPublicKey) ?>" data-can-deliver="<?= $pushSetupError === '' && push_delivery_ready() ? '1' : '0' ?>" data-csrf="<?= e(csrf_token()) ?>">
                    <button type="button" class="button" id="push-enable" <?= $pushSetupError !== '' || !push_delivery_ready() ? 'disabled' : '' ?>>Enable push on this device</button>
                    <button type="button" class="button ghost" id="push-disable" hidden>Turn off push on this device</button>
                </div>
                <?php if (!push_delivery_ready()): ?><p class="hint">Push delivery is unavailable until the site administrator enables PHP URL streams.</p><?php endif; ?>
                <p class="hint">On iPhone or iPad, add this site to your Home Screen and open it there first. On Android, use Chrome, Firefox or Samsung Internet (phones without Google Play services need Firefox; in Brave, turn on “Use Google services for push messaging” first).</p>
            </section>
        <?php endif; ?>
        <p>Once that's done, you'll be able to browse, list things and message other members<?= prelaunch_waiting() ? ' when we open on <strong>' . e(prelaunch_time_text()) . '</strong>' : '' ?>. In the meantime, have a read of the <a href="rules">house rules and safety tips</a>.</p>
    <?php endif; ?>
</section>
<?php render_footer();
