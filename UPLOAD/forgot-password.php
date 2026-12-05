<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

if ($me = current_user()) {
    redirect(is_approved($me) ? 'account' : 'account-status');
}

$email = '';
$message = '';
$error = '';

if (is_post()) {
    verify_csrf();
    $email = input($_POST, 'email', 254);
    if (too_many_email_requests()) {
        $error = 'Too many password reset requests. Please wait ' . (int) config('login_window_minutes') . ' minutes and try again.';
    } else {
        record_email_request();
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $stmt = db()->prepare('SELECT * FROM users WHERE email = ?');
            $stmt->execute([$email]);
            $user = $stmt->fetch();
            if ($user && !$user['is_banned'] && password_reset_resend_wait((int) $user['id']) === 0) {
                send_password_reset_email($user);
            }
        }
        $message = 'If an account matches that email address, a password reset link will be sent if email is available. Check your inbox and spam folder.';
    }
}

render_header('Forgot password');
?>
<section class="auth-box">
    <h1>Forgot your password?</h1>
    <?php if (!mail_enabled()): ?>
        <p>Email isn't configured for this site yet. Please contact an admin to reset your password.</p>
    <?php else: ?>
        <p>Enter the email address on your account and we'll send you a link to set a new password.</p>
        <?php if ($error): ?>
            <div class="flash flash-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>
        <?php if ($message): ?>
            <div class="flash flash-success" role="status"><?= e($message) ?></div>
        <?php endif; ?>
        <form method="post">
            <?= csrf_field() ?>
            <label for="email">Email address</label>
            <input id="email" name="email" type="email" value="<?= e($email) ?>" autocomplete="email" required autofocus>
            <button type="submit" class="button">Send password reset link</button>
        </form>
    <?php endif; ?>
    <p class="switch"><a href="login">Back to sign in</a></p>
</section>
<?php render_footer();
