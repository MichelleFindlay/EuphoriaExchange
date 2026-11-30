<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$next = safe_next(input($_GET, 'next', 500) ?: input($_POST, 'next', 500));

if ($me = current_user()) {
    redirect(is_approved($me) ? $next : 'account-status');
}

$error = '';
$login = '';
$magicError = '';
$magicMessage = '';
$magicEmail = '';

if (is_post()) {
    verify_csrf();
    if (input($_POST, 'action', 30) === 'magic-link') {
        $magicEmail = input($_POST, 'magic_email', 254);
        if (too_many_login_attempts()) {
            $magicError = 'Too many sign-in requests. Please wait ' . (int) config('login_window_minutes') . ' minutes and try again.';
        } else {
            record_failed_login();
            if (filter_var($magicEmail, FILTER_VALIDATE_EMAIL)) {
                $stmt = db()->prepare('SELECT * FROM users WHERE email = ?');
                $stmt->execute([$magicEmail]);
                $user = $stmt->fetch();
                if ($user && !$user['is_banned'] && magic_link_resend_wait((int) $user['id']) === 0) {
                    send_magic_link_email($user, $next);
                }
            }
            $magicMessage = 'If an account matches that email address, a sign-in link will be sent if email sign-in is available. Check your inbox and spam folder.';
        }
    } else {
        $login = input($_POST, 'login', 254);
        $password = (string) ($_POST['password'] ?? '');
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $window = (int) config('login_window_minutes');

        db()->prepare("DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL ? MINUTE")->execute([$window]);
        $stmt = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
        $stmt->execute([$ip]);

        if ((int) $stmt->fetchColumn() >= config('login_max_attempts')) {
            $error = 'Too many failed attempts. Please wait ' . (int) config('login_window_minutes') . ' minutes and try again.';
        } else {
            $stmt = db()->prepare('SELECT * FROM users WHERE username = ? OR email = ?');
            $stmt->execute([$login, $login]);
            $user = $stmt->fetch();

            if ($user && $user['is_banned'] && password_verify($password, $user['password_hash'])) {
                $error = 'This account has been suspended. If you think this is a mistake, contact the site admins.';
            } elseif ($user && password_verify($password, $user['password_hash'])) {
                if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                    db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                        ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
                }
                if (has_two_factor($user)) {
                    begin_two_factor($user, $next); // second step: code, passkey or recovery code
                }
                finish_login($user, $next);
            } else {
                db()->prepare('INSERT INTO login_attempts (ip) VALUES (?)')->execute([$ip]);
                $error = 'That username/email and password don\'t match.';
            }
        }
    }
}

$showMagicLink = mail_enabled();
$showPasskeySignIn = passkeys_available();
$magicFormOpen = $showMagicLink && input($_GET, 'magic', 1) === '1';

render_header('Log in');
?>
<section class="auth-box">
    <?php if ($magicFormOpen): ?>
        <h1>Email sign-in link</h1>
        <p>Enter the email address on your account and we'll send you a sign-in link.</p>
        <?php if ($magicError): ?>
            <div class="flash flash-error" role="alert"><?= e($magicError) ?></div>
        <?php endif; ?>
        <?php if ($magicMessage): ?>
            <div class="flash flash-success" role="status"><?= e($magicMessage) ?></div>
        <?php endif; ?>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="magic-link">
            <input type="hidden" name="next" value="<?= e($next) ?>">
            <label for="magic-email">Email address</label>
            <input id="magic-email" type="email" name="magic_email" value="<?= e($magicEmail) ?>" autocomplete="email" required>
            <button type="submit" class="button">Send sign-in link</button>
        </form>
        <p class="switch"><a href="login?next=<?= e(rawurlencode($next)) ?>">Back to sign in</a></p>
    <?php else: ?>
        <h1>Log in</h1>
        <?php if ($error): ?>
            <div class="flash flash-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="next" value="<?= e($next) ?>">

            <label for="login">Username or email</label>
            <input id="login" name="login" value="<?= e($login) ?>" autocomplete="username" required autofocus>

            <label for="password">Password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required>

            <button type="submit" class="button">Log in</button>
        </form>
        <?php if ($showMagicLink): ?>
            <p class="switch"><a href="forgot-password">Forgot your password?</a></p>
            <p class="or"><span>or</span></p>
        <?php endif; ?>

        <?php if ($showPasskeySignIn): ?>
            <div class="passkey-signin" id="passkey-signin" data-mode="sign-in" data-next="<?= e($next) ?>" data-csrf="<?= e(csrf_token()) ?>" hidden>
                <?php if (!$showMagicLink): ?><p class="or"><span>or</span></p><?php endif; ?>
                <button type="button" class="button ghost passkey-button" id="passkey-go"><?= passkey_icon() ?> Sign in with a passkey</button>
                <p class="field-error" id="passkey-error" role="alert" hidden></p>
                <?php if ($showMagicLink): ?><hr class="signin-divider" aria-hidden="true"><?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($showMagicLink): ?>
            <a class="button ghost passkey-button" href="login?magic=1&amp;next=<?= e(rawurlencode($next)) ?>"><?= email_icon() ?> Email me a sign-in link</a>
        <?php endif; ?>
    <?php endif; ?>

    <p class="switch">New here? <a href="register">Create an account</a><?php if (!current_user() && setting('demo_enabled') === '1'): ?> or <a href="demo">look around the demo</a> first<?php endif; ?>.</p>
</section>
<?php render_footer();
