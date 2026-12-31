<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

if (current_user()) {
    redirect('./');
}

$approvalOn = member_approval_on();
$joinNote = '';
$errors = [];
$v = ['username' => '', 'display_name' => '', 'email' => '', 'pronouns' => '', 'area' => ''];

$signupMode = signup_mode();
if (is_post()) {
    verify_csrf();

    [$v, $password, $errors] = validate_account($_POST);
    // Paused, closed, or invite only (Settings): checked before anything is created.
    if (site_paused()) {
        $errors['invite_code'] = site_pause_message();
    } elseif ($signupMode === 'closed') {
        $errors['invite_code'] = 'Joining is closed at the moment.';
    } elseif ($signupMode === 'invite' && normalise_invite_code(input($_POST, 'invite_code', 30)) === '') {
        $errors['invite_code'] = 'Enter the invite code you were given.';
    }
    if (empty($_POST['age_ok'])) {
        $errors['age_ok'] = 'You need to be ' . (int) config('min_age') . ' or over to join, as people meet in person.';
    }
    if (empty($_POST['rules_ok'])) {
        $errors['rules_ok'] = 'Please read and agree to the house rules.';
    }
    if (empty($_POST['terms_ok'])) {
        $errors['terms_ok'] = 'Please read and agree to the terms and conditions and privacy policy.';
    }
    $joinNote = $approvalOn ? input($_POST, 'join_note', 1000) : '';

    // The invite code is only used up once everything else is right, so a missed box doesn't waste it.
    if (!$errors && $signupMode === 'invite' && !use_invite_code(input($_POST, 'invite_code', 30))) {
        $errors['invite_code'] = 'That invite code isn\'t right, has been used up or has expired. Check it with whoever gave it to you.';
    }
    if (!$errors) {
        $newId = create_account($v, $password, false, $approvalOn, $joinNote);
        if (prelaunch_waiting()) {
            prelaunch_mark_member($newId); // they wait at the countdown until the site opens
        }
        log_in(['id' => $newId]);
        $sent = send_verification_email(['id' => $newId] + $v);
        if ($approvalOn || email_verification_required()) {
            redirect('account-status');
        }
        flash('success', 'Welcome, ' . $v['display_name'] . '! ' . (prelaunch_waiting() ? 'You\'re pre-registered.' : 'Your account is ready.')
            . ($sent ? ' We\'ve also sent you an email to confirm your address.' : ''));
        redirect('./');
    }
}

$preRegister = prelaunch_waiting();
render_header($preRegister ? 'Pre-register' : 'Join');
?>
<section class="auth-box">
    <h1><?= $preRegister ? 'Pre-register for' : 'Join' ?> <?= e(site_name()) ?></h1>
    <p class="lede">A community space for selling and swapping clothes, gear and skills in person.</p>

    <?php if ($preRegister): ?><p>Create your account now, and it'll be ready when we open on <strong><?= e(prelaunch_time_text()) ?></strong>.</p><?php endif; ?>

    <?php if ($signupMode === 'closed' || site_paused()): ?>
        <p class="flash flash-info"><?= e(site_paused() ? site_pause_message() : 'Joining is closed at the moment. Please check back later.') ?></p>
    <?php endif; ?>
    <form method="post" novalidate>
        <?= csrf_field() ?>

        <?php if ($signupMode === 'invite'): ?>
            <label for="invite_code">Invite code <span class="hint">joining is by invitation; ask a member of the site team</span></label>
            <input id="invite_code" name="invite_code" maxlength="30" autocomplete="off" autocapitalize="characters" value="<?= e(input($_POST, 'invite_code', 30)) ?>" required>
        <?php endif; ?>
        <?= field_error($errors, 'invite_code') ?>

        <?php account_fields($v, $errors); ?>

        <?php if ($approvalOn): ?>
            <label for="join_note"><?= e(join_question()) ?> <span class="hint">optional, only admins see this</span></label>
            <textarea id="join_note" name="join_note" rows="3" maxlength="1000"><?= e($joinNote) ?></textarea>
            <p class="hint">New accounts are checked by an admin before they can take part. You can log in to see how it's going.</p>
        <?php endif; ?>

        <div class="rules-box">
            <h2>House rules</h2>
            <ul>
                <?php foreach (house_rules() as $rule): ?>
                    <li><?= e($rule) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>

        <label class="check"><input type="checkbox" name="rules_ok" value="1" <?= !empty($_POST['rules_ok']) ? 'checked' : '' ?>> I agree to the house rules</label>
        <?= field_error($errors, 'rules_ok') ?>

        <label class="check"><input type="checkbox" name="terms_ok" value="1" <?= !empty($_POST['terms_ok']) ? 'checked' : '' ?>>
            <span>I agree to the <a href="terms" target="_blank">terms and conditions</a> and have read the <a href="privacy" target="_blank">privacy policy</a></span></label>
        <?= field_error($errors, 'terms_ok') ?>

        <label class="check"><input type="checkbox" name="age_ok" value="1" <?= !empty($_POST['age_ok']) ? 'checked' : '' ?>> I'm <?= (int) config('min_age') ?> or over</label>
        <?= field_error($errors, 'age_ok') ?>

        <button type="submit" class="button">Create account</button>
    </form>
    <p class="switch">Already a member? <a href="login">Log in</a></p>
</section>
<?php render_footer();
