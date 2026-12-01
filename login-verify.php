<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * The second step of logging in, for members with two-factor sign-in:
 * an authenticator app code, a passkey, or a recovery code.
 */
$user = pending_two_factor_user();
if ($user === null) {
    flash('info', 'Please log in again.');
    redirect('login');
}

$error = '';
$mode = input($_GET, 'use', 20) === 'recovery' ? 'recovery' : 'code';
$hasTotp = !empty($user['totp_secret']);
$hasPasskeys = passkey_count((int) $user['id']) > 0 && passkeys_available();

if (is_post()) {
    verify_csrf();
    $mode = input($_POST, 'mode', 20) === 'recovery' ? 'recovery' : 'code';
    $ok = false;

    if (too_many_login_attempts((int) $user['id'])) {
        $error = 'Too many failed attempts. Please wait a few minutes and try again.';
    } elseif ($mode === 'recovery') {
        $ok = use_recovery_code((int) $user['id'], input($_POST, 'recovery_code', 40));
        if ($ok) {
            $left = recovery_codes_left((int) $user['id']);
            security_email($user, 'A recovery code was used to sign in to your account. You have ' . $left . ' left.');
            flash('info', 'You used a recovery code. You have ' . $left . ' left'
                . ($left <= 3 ? '. Make new ones from your Account page.' : '.'));
        }
    } elseif ($hasTotp) {
        $step = totp_match($user['totp_secret'], input($_POST, 'code', 20),
            $user['totp_last_step'] !== null ? (int) $user['totp_last_step'] : null);
        if ($step !== null) {
            db()->prepare('UPDATE users SET totp_last_step = ? WHERE id = ?')->execute([$step, $user['id']]);
            $ok = true;
        }
    }

    if ($ok) {
        finish_login($user, (string) $_SESSION['twofa']['next']);
    }
    if ($error === '') {
        record_failed_login((int) $user['id']);
        $_SESSION['twofa']['tries'] = (int) $_SESSION['twofa']['tries'] + 1;
        $left = TWOFA_MAX_TRIES - $_SESSION['twofa']['tries'];
        if ($left <= 0) {
            unset($_SESSION['twofa']);
            flash('error', 'Too many wrong codes. Please log in again.');
            redirect('login');
        }
        $error = ($mode === 'recovery' ? 'That recovery code didn\'t work.' : 'That code didn\'t work. Check the time on your phone is correct.')
            . ' ' . $left . ($left === 1 ? ' try' : ' tries') . ' left.';
    }
}

render_header('Confirm it\'s you');
?>
<section class="auth-box">
    <h1>Confirm it's you</h1>
    <p class="lede">Hi <?= e($user['display_name']) ?>. Your account uses two-factor sign-in.</p>
    <?php if ($error): ?>
        <div class="flash flash-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($hasPasskeys): ?>
        <div class="passkey-signin" id="passkey-signin" data-mode="second-step" data-csrf="<?= e(csrf_token()) ?>" hidden>
            <button type="button" class="button passkey-button" id="passkey-go"><?= passkey_icon() ?> Use your passkey</button>
            <p class="field-error" id="passkey-error" role="alert" hidden></p>
            <?php if ($hasTotp || $mode === 'recovery'): ?><p class="or"><span>or</span></p><?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($mode === 'recovery'): ?>
        <form method="post" action="login-verify?use=recovery" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="mode" value="recovery">
            <label for="recovery_code">Recovery code</label>
            <input id="recovery_code" name="recovery_code" maxlength="40" autocapitalize="none" spellcheck="false" placeholder="xxxxx-xxxxx" required autofocus>
            <p class="hint">Each recovery code works once.</p>
            <button type="submit" class="button">Continue</button>
        </form>
        <p class="switch"><a href="login-verify">Use <?= $hasTotp ? 'your authenticator app' : 'your passkey' ?> instead</a></p>
    <?php else: ?>
        <?php if ($hasTotp): ?>
            <form method="post" action="login-verify" autocomplete="off">
                <?= csrf_field() ?>
                <input type="hidden" name="mode" value="code">
                <label for="code">6-digit code from your authenticator app</label>
                <input id="code" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" class="code-input" required <?= $hasPasskeys ? '' : 'autofocus' ?>>
                <button type="submit" class="button">Continue</button>
            </form>
        <?php elseif (!$hasPasskeys): ?>
            <p>Passkeys only work when the site is on HTTPS. Use a recovery code instead, or ask an admin to reset your two-factor sign-in.</p>
        <?php endif; ?>
        <p class="switch">Lost your device? <a href="login-verify?use=recovery">Use a recovery code</a></p>
    <?php endif; ?>
    <p class="hint">Still stuck? An admin can reset two-factor sign-in on your account.</p>
</section>
<?php render_footer();
