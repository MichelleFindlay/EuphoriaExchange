<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * One-time admin setup. Works only while the site has no admins, and only
 * for someone who knows the setup_key from config.php.
 */

if (admin_count() > 0) {
    flash('info', 'Setup is already done. Admins can make other members admins from the admin panel.');
    redirect(is_admin() ? 'admin' : 'login');
}

$setupKey = (string) config('setup_key');
$keyReady = strlen($setupKey) >= 16 && $setupKey !== 'change-me-to-a-long-random-string';

$errors = [];
$v = ['username' => '', 'display_name' => '', 'email' => '', 'pronouns' => '', 'area' => ''];
$me = current_user();

if (is_post() && $keyReady) {
    verify_csrf();
    $sentKey = is_string($_POST['setup_key'] ?? null) ? $_POST['setup_key'] : '';
    if (!hash_equals($setupKey, $sentKey)) {
        $errors['setup_key'] = 'That setup key doesn\'t match the one in config.php.';
    }

    if ($me && input($_POST, 'mode', 10) === 'promote') {
        // Make the account you're logged in as an admin.
        if (!$errors) {
            db()->prepare("UPDATE users SET is_admin = 1, approval = 'approved', email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP()) WHERE id = ?")->execute([$me['id']]);
            flash('success', 'You\'re now an admin. Remove setup_key from config.php if you like; setup is locked from now on.');
            redirect('admin');
        }
    } else {
        [$v, $password, $accountErrors] = validate_account($_POST);
        $errors += $accountErrors;
        if (!$errors) {
            log_in(['id' => create_account($v, $password, true)]);
            flash('success', 'Admin account created. Setup is locked from now on.');
            redirect('admin');
        }
    }
}

render_header('Admin setup');
?>
<section class="auth-box">
    <h1>Create the admin account</h1>

    <?php if (!$keyReady): ?>
        <div class="flash flash-error" role="alert">
            Setup is switched off. To turn it on, open <strong>config.php</strong> and set
            <code>setup_key</code> to a long random string (16+ characters), then reload this page.
        </div>
    <?php else: ?>
        <p class="lede">Enter the <code>setup_key</code> from config.php to prove you run this site. This page stops working once an admin exists.</p>

        <?php if ($me): ?>
            <form method="post" class="rules-box">
                <?= csrf_field() ?>
                <input type="hidden" name="mode" value="promote">
                <p>You're logged in as <strong><?= e($me['username']) ?></strong>. Make this account the admin?</p>
                <label for="setup_key_promote">Setup key</label>
                <input id="setup_key_promote" name="setup_key" type="password" autocomplete="off" required>
                <?= field_error($errors, 'setup_key') ?>
                <button type="submit" class="button">Make me admin</button>
            </form>
        <?php else: ?>
            <form method="post" novalidate>
                <?= csrf_field() ?>
                <label for="setup_key">Setup key</label>
                <input id="setup_key" name="setup_key" type="password" autocomplete="off" required>
                <?= field_error($errors, 'setup_key') ?>

                <?php account_fields($v, $errors); ?>

                <button type="submit" class="button">Create admin account</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php render_footer();
