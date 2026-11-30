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

if (is_post()) {
    verify_csrf();

    [$v, $password, $errors] = validate_account($_POST);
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

    if (!$errors) {
        $newId = create_account($v, $password, false, $approvalOn, $joinNote);
        log_in(['id' => $newId]);
        $sent = send_verification_email(['id' => $newId] + $v);
        if ($approvalOn || email_verification_required()) {
            redirect('account-status');
        }
        flash('success', 'Welcome, ' . $v['display_name'] . '! Your account is ready.'
            . ($sent ? ' We\'ve also sent you an email to confirm your address.' : ''));
        redirect('./');
    }
}

render_header('Join');
?>
<section class="auth-box">
    <h1>Join <?= e(config('site_name')) ?></h1>
    <p class="lede">A community space for selling and swapping clothes, gear and skills in person.</p>

    <form method="post" novalidate>
        <?= csrf_field() ?>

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
