<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * The launch page: a countdown, pre-registering, and "tell me when you open" by email or Discord message
 * (see lib/core/prelaunch_lib.php).
 *
 * GET  ?confirm=…   the link in the confirmation email
 * GET  ?leave=…     asks before taking someone off the list (so an email scanner opening the link doesn't)
 * GET  ?discord=1   goes to Discord's sign-in (a link, not a form: see discord-verify.php)
 * POST              action=email or action=leave
 */
$errors = [];
$email = '';

/* Leaving the list works at any time, including after launch. */
$leaveCode = input(is_post() ? $_POST : $_GET, 'leave', 100);
if ($leaveCode !== '') {
    $leaving = prelaunch_from_link('leave', $leaveCode);
    if ($leaving && is_post()) {
        verify_csrf();
        prelaunch_remove((int) $leaving['id']);
        unset($_SESSION['launch_discord_name']);
        flash('success', 'You\'re off the launch list, and your details have been deleted from it.');
        redirect(prelaunch_waiting() ? 'launch' : './');
    }
    render_header('Leave the launch list');
    ?>
    <section class="auth-box">
        <?php if ($leaving): ?>
            <h1>Leave the launch list?</h1>
            <p>We'll delete <strong><?= e($leaving['channel'] === 'email' ? mask_email((string) $leaving['address']) : '@' . $leaving['name']) ?></strong> from the list, and won't tell you when we open.</p>
            <form method="post" action="launch">
                <?= csrf_field() ?>
                <input type="hidden" name="leave" value="<?= e($leaveCode) ?>">
                <button type="submit" class="button">Take me off the list</button>
            </form>
        <?php else: ?>
            <h1>You're not on the list</h1>
            <p>You may have left already, or the link wasn't copied completely.</p>
        <?php endif; ?>
        <p class="switch"><a href="./">Back to <?= e(site_name()) ?></a></p>
    </section>
    <?php
    render_footer();
    exit;
}

if (!prelaunch_waiting()) {
    redirect('./');
}

if (($confirmCode = input($_GET, 'confirm', 100)) !== '') {
    if ($confirming = prelaunch_from_link('confirm', $confirmCode)) {
        prelaunch_confirm((int) $confirming['id']);
        flash('success', 'You\'re on the list. We\'ll email you when we open.');
    } else {
        flash('error', 'That link didn\'t work. It may be old, or not copied completely. Enter your email address again for a new one.');
    }
    redirect('launch');
}

if (isset($_GET['discord'])) {
    if (!hash_equals(csrf_token(), is_string($_GET['csrf'] ?? null) ? $_GET['csrf'] : '')) {
        flash('error', 'That link had expired. Please try again.');
        redirect('launch');
    }
    redirect(prelaunch_discord_ready() ? prelaunch_discord_start() : 'launch');
}

if (is_post()) {
    verify_csrf();
    $email = input($_POST, 'email', 254);
    if (!mail_enabled()) {
        $errors['email'] = 'Email isn\'t available at the moment.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter an email address, like name@example.com.';
    } elseif (too_many_email_requests()) {
        $errors['email'] = 'Too many tries. Please wait ' . (int) config('login_window_minutes') . ' minutes and try again.';
    } else {
        record_email_request();
        if (prelaunch_sign_up_email($email)) {
            flash('success', 'Nearly there: check your inbox (and spam folder) for a link to confirm. If you\'ve confirmed already, you\'re on the list and there\'s nothing more to do.');
            redirect('launch');
        }
        $errors['email'] = 'We couldn\'t send you an email just now. Please check the address, or try again later.';
    }
}

$left = max(1, prelaunch_time() - time());
$parts = prelaunch_countdown($left);
$me = current_user();
$held = $me !== null && prelaunch_holds($me); // they've pre-registered
$byEmail = mail_enabled() && !$held; // they're emailed anyway, once their address is confirmed
$byDiscord = prelaunch_discord_ready();
$discordName = (string) ($_SESSION['launch_discord_name'] ?? '');
$invite = discord_settings()['invite'];

render_header('Opening soon');
?>
<section class="auth-box launch-page">
    <h1><?= e(site_name()) ?> is opening soon</h1>
    <p class="lede">A community space for selling and swapping clothes, gear and skills in person.</p>

    <?php // Without JavaScript the numbers are right when the page opens, and the seconds aren't shown. ?>
    <div class="countdown" role="timer" aria-label="Time until we open" data-countdown="<?= $left ?>">
        <?php foreach ($parts as $unit => $number): ?>
            <div class="countdown-unit" data-countdown-unit="<?= e($unit) ?>"<?= $unit === 'seconds' ? ' hidden' : '' ?>>
                <span class="countdown-number"><?= $number ?></span>
                <span class="countdown-label"><?= e($number === 1 ? substr($unit, 0, -1) : $unit) ?></span>
            </div>
        <?php endforeach; ?>
    </div>
    <p class="launch-date">We open on <strong><time datetime="<?= e(date('c', prelaunch_time())) ?>"><?= e(prelaunch_time_text()) ?></time></strong>.</p>

    <?php if ($held): ?>
        <h2>You're pre-registered, <?= e($me['display_name']) ?></h2>
        <?php if (!is_approved($me)): ?>
            <p>There's still something to do before your account is ready.</p>
            <p><a class="button" href="account-status">See what's left</a></p>
        <?php else: ?>
            <p>Your username, <strong>@<?= e($me['username']) ?></strong>, is yours, and your account will be ready when we open.<?= mail_enabled() && is_email_verified($me) ? ' We\'ll email you then.' : '' ?></p>
            <p><a class="button" href="account">Set up your profile</a></p>
        <?php endif; ?>
    <?php elseif (prelaunch_register_open()): ?>
        <h2>Pre-register</h2>
        <p>Create your account now to choose your username and set up your profile. You'll be ready to go when we open.<?= signup_mode() === 'invite' ? ' You\'ll need an invite code.' : '' ?></p>
        <p><a class="button" href="register">Pre-register</a></p>
    <?php endif; ?>

    <?php if ($byEmail || $byDiscord): ?>
        <h2><?= $held ? 'Get a Discord message too' : (prelaunch_register_open() ? 'Or just tell me when you open' : 'Tell me when you open') ?></h2>
        <?php if ($byEmail && $byDiscord): ?><p>Choose email, a Discord message, or both.</p><?php endif; ?>
    <?php endif; ?>
    <?php if ($byEmail): ?>
        <form method="post" action="launch" novalidate>
            <?= csrf_field() ?>
            <label for="email">Email address</label>
            <input id="email" name="email" type="email" maxlength="254" autocomplete="email" value="<?= e($email) ?>" required>
            <?= field_error($errors, 'email') ?>
            <button type="submit" class="button ghost">Email me</button>
        </form>
    <?php endif; ?>
    <?php if ($byDiscord): ?>
        <div class="launch-discord">
            <?php if ($discordName !== ''): ?>
                <p>We'll message <strong>@<?= e($discordName) ?></strong> on Discord when we open.</p>
            <?php else: ?>
                <p><a class="button ghost" href="launch?discord=1&amp;csrf=<?= e(rawurlencode(csrf_token())) ?>">Message me on Discord</a></p>
                <p class="hint">You'll sign in on Discord, which tells us your username and nothing else about you. You need to be in our Discord server<?php if ($invite !== ''): ?> (<a href="<?= e($invite) ?>" target="_blank" rel="noopener noreferrer">join it here</a>)<?php endif; ?> for our bot to reach you.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($byEmail || $byDiscord): ?>
        <p class="hint">We'll only use this to tell you we're open, then delete it. See our <a href="privacy">privacy policy</a>.</p>
    <?php endif; ?>
    <?php if ($me === null): ?><p class="switch">Already have an account? <a href="login">Log in</a></p><?php endif; ?>
</section>
<?php render_footer();
