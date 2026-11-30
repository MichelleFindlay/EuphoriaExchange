<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * The "confirm your email" link from the verification email lands here.
 */
$verified = use_verification_token(input($_GET, 'token', 100));

if ($verified === null) {
    render_header('Link not valid');
    ?>
    <section class="auth-box">
        <h1>That link didn't work</h1>
        <p>It may have expired, already been used, or been copied incompletely.</p>
        <p><a class="button" href="<?= current_user() ? 'account-status' : 'login' ?>">
            <?= current_user() ? 'Send a new link' : 'Log in to get a new link' ?></a></p>
    </section>
    <?php
    render_footer();
    exit;
}

flash('success', 'Thanks, your email address is confirmed.');
$me = current_user();
if ($me && (int) $me['id'] === (int) $verified['id']) {
    redirect(is_approved($me) ? './' : 'account-status');
}
redirect('login');
