<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$token = input($_GET, 'token', 100);
$next = safe_next(input($_GET, 'next', 500));
$valid = magic_link_token_valid($token);

if (is_post()) {
    verify_csrf();
    $token = input($_POST, 'token', 100);
    $next = safe_next(input($_POST, 'next', 500));
    $user = use_magic_link_token($token);
    if ($user === null) {
        $valid = false;
    } elseif ($user['is_banned']) {
        flash('error', 'This account has been suspended. If you think this is a mistake, contact the site admins.');
        redirect('login');
    } elseif (has_two_factor($user)) {
        begin_two_factor($user, $next);
    } else {
        finish_login($user, $next);
    }
}

render_header('Sign in with email');
?>
<section class="auth-box">
    <?php if (!$valid): ?>
        <h1>That link didn't work</h1>
        <p>It may have expired, already been used, or been copied incompletely.</p>
        <p><a class="button" href="login">Request another sign-in link</a></p>
    <?php else: ?>
        <h1>Confirm sign-in</h1>
        <p>Continue to sign in to your account. This link can only be used once.</p>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <input type="hidden" name="next" value="<?= e($next) ?>">
            <button type="submit" class="button">Sign in</button>
        </form>
    <?php endif; ?>
</section>
<?php render_footer();
