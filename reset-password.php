<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$token = input($_GET, 'token', 100);
$valid = password_reset_token_valid($token);
$errors = [];
$password = '';

if (is_post()) {
    verify_csrf();
    $token = input($_POST, 'token', 100);
    $valid = password_reset_token_valid($token);
    $password = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
    $confirm = is_string($_POST['new_password_confirm'] ?? null) ? $_POST['new_password_confirm'] : '';

    if (strlen($password) < 10) {
        $errors['new_password'] = 'Use at least 10 characters for your new password.';
    } elseif (strlen($password) > 1000) {
        $errors['new_password'] = 'That password is too long.';
    } elseif ($password !== $confirm) {
        $errors['new_password_confirm'] = 'The new passwords don\'t match.';
    }

    if ($valid && !$errors) {
        $user = use_password_reset_token($token, $password);
        if ($user !== null) {
            if (mail_enabled()) {
                $site = (string) config('site_name');
                send_email($user['email'], "Your {$site} password was changed",
                    "Hi {$user['display_name']},\n\nThe password for your {$site} account was just changed.\n\n"
                    . "If this wasn't you, please contact the site admins straight away.\n\n{$site}\n");
            }
            flash('success', 'Your password has been reset. You can now sign in with your new password.');
            redirect('login');
        }
        $valid = false;
    }
}

render_header('Set a new password');
?>
<section class="auth-box">
    <?php if (!$valid): ?>
        <h1>That link didn't work</h1>
        <p>It may have expired, already been used, or been copied incompletely.</p>
        <p><a class="button" href="forgot-password">Request another reset link</a></p>
    <?php else: ?>
        <h1>Set a new password</h1>
        <p>Choose a password with at least 10 characters.</p>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <label for="new-password">New password</label>
            <input id="new-password" name="new_password" type="password" autocomplete="new-password" required>
            <?php if (isset($errors['new_password'])): ?>
                <p class="field-error" role="alert"><?= e($errors['new_password']) ?></p>
            <?php endif; ?>

            <label for="new-password-confirm">Confirm new password</label>
            <input id="new-password-confirm" name="new_password_confirm" type="password" autocomplete="new-password" required>
            <?php if (isset($errors['new_password_confirm'])): ?>
                <p class="field-error" role="alert"><?= e($errors['new_password_confirm']) ?></p>
            <?php endif; ?>

            <button type="submit" class="button">Set new password</button>
        </form>
    <?php endif; ?>
</section>
<?php render_footer();
