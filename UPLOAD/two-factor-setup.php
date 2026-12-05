<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Setting up an authenticator app. The new secret is kept in the session and
 * only saved once the member proves their app works by entering a code.
 */
$user = require_login();
if (!empty($user['totp_secret'])) {
    flash('info', 'Your authenticator app is already set up.');
    redirect('account?section=security#two-factor');
}

$_SESSION['totp_setup'] ??= new_totp_secret();
$secret = $_SESSION['totp_setup'];
$error = '';

if (is_post()) {
    verify_csrf();
    // Turning this on can lock the real owner out, so it needs the password, not just a session.
    $passwordProblem = current_password_problem($user, is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '');
    $step = $passwordProblem === '' ? totp_match($secret, input($_POST, 'code', 20)) : null;
    if ($passwordProblem !== '') {
        $error = $passwordProblem;
    } elseif ($step === null) {
        $error = 'That code didn\'t match. Check you scanned the right code, and that the time on your phone is set automatically.';
    } else {
        $hadTwoFactor = has_two_factor($user);
        db()->prepare('UPDATE users SET totp_secret = ?, totp_last_step = ? WHERE id = ?')->execute([$secret, $step, $user['id']]);
        unset($_SESSION['totp_setup']);
        if (!$hadTwoFactor && recovery_codes_left((int) $user['id']) === 0) {
            $_SESSION['show_recovery_codes'] = new_recovery_codes((int) $user['id']);
        }
        security_email($user, 'An authenticator app was set up for two-factor sign-in on your account.');
        flash('success', 'Two-factor sign-in is on. You\'ll be asked for a code from your app when you log in.');
        redirect('account?section=security#two-factor');
    }
}

$uri = totp_uri($user, $secret);
render_header('Set up an authenticator app');
?>
<section class="form-page">
    <h1>Set up an authenticator app</h1>
    <p class="lede">After your password, you'll also enter a 6-digit code from an app on your phone. Someone who only knows your password won't be able to get in.</p>

    <ol class="setup-steps">
        <li>
            <strong>Install an authenticator app</strong> if you don't have one, such as Google Authenticator,
            Microsoft Authenticator, 2FAS, Aegis, or the one built into your password manager.
        </li>
        <li>
            <strong>Add this account to the app.</strong> Scan the QR code:
            <div class="qr-box"><?= qr_svg($uri, 220, 'QR code to add ' . site_name() . ' to an authenticator app') ?></div>
            <p>On this phone? <a href="<?= e($uri) ?>">Open in your authenticator app</a>.</p>
            <p>Or type this key into the app:</p>
            <p class="secret-key"><code><?= e(implode(' ', str_split($secret, 4))) ?></code></p>
            <p class="hint">Account: <?= e($user['username']) ?> · type: time-based</p>
        </li>
        <li>
            <strong>Enter the 6-digit code the app shows and your current password</strong> to finish:
            <?php if ($error): ?><div class="flash flash-error" role="alert"><?= e($error) ?></div><?php endif; ?>
            <form method="post" autocomplete="off" class="code-form">
                <?= csrf_field() ?>
                <label for="code" class="sr-only">6-digit code</label>
                <input id="code" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" class="code-input" required>
                <label for="current_password" class="sr-only">Current password</label>
                <input id="current_password" name="current_password" type="password" autocomplete="current-password" placeholder="Current password" required>
                <button type="submit" class="button">Turn on</button>
            </form>
        </li>
    </ol>
    <p><a href="account?section=security#two-factor">Cancel</a></p>
</section>
<?php render_footer();
