<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * A member's own account, as separate pages (account?section=…, see ACCOUNT_SECTIONS):
 * profile, sizes, Away Mode (taking a break),
 * muted words and blocked members, notifications, password, and security (two-factor
 * sign-in, signed-in devices and Discord), and Privacy & Data (what other members see, downloading
 * your data and deleting the account). The email address is on the profile page.
 */

/** Which page each form belongs to, so errors re-show there and saving returns there. */
const ACCOUNT_ACTION_SECTIONS = [
    'profile' => 'profile', 'email' => 'profile',
    'privacy' => 'privacy', 'delete' => 'privacy',
    'sizes' => 'sizes', 'measurements' => 'sizes',
    'pause' => 'away', 'unpause' => 'away', 'away_message' => 'away',
    'muted' => 'muted',
    'push_preferences' => 'notifications', 'email_preferences' => 'notifications', 'discreet' => 'notifications', 'help_alerts' => 'notifications', 'swap_match_alerts' => 'notifications', 'quiet_hours' => 'notifications',
    'discord_dm' => 'notifications', 'discord_dm_test' => 'notifications',
    'password' => 'password',
    'signout_device' => 'security', 'signout_others' => 'security',
    'remove_totp' => 'security', 'remove_passkey' => 'security', 'new_codes' => 'security',
];
$user = require_login();
$uid = (int) $user['id'];
$stmt = db()->prepare(
    'SELECT u.id, u.display_name, u.username
     FROM member_blocks b JOIN users u ON u.id = b.blocked_id
     WHERE b.blocker_id = ? ORDER BY u.display_name'
);
$stmt->execute([$uid]);
$blockedMembers = $stmt->fetchAll();
$pushCountStmt = db()->prepare('SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?');
$pushCountStmt->execute([$uid]);
$pushSubscriptionCount = (int) $pushCountStmt->fetchColumn();
$pushPublicKey = '';
$pushSetupError = '';
try {
    $pushPublicKey = push_vapid_public_key();
} catch (RuntimeException $ex) {
    error_log('Euphoria Exchange: browser push setup failed: ' . $ex->getMessage());
    $pushSetupError = $ex->getMessage();
}
$errors = ['profile' => [], 'email' => [], 'password' => [], 'delete' => [], 'twofa' => []];
$profile = [
    'display_name' => $user['display_name'],
    'pronouns' => $user['pronouns'],
    'area' => $user['area'],
    'profile_text' => $user['profile_text'],
    'profile_area_visible' => (int) $user['profile_area_visible'],
    'show_last_seen' => (int) $user['show_last_seen'],
    'read_receipts' => (int) ($user['read_receipts'] ?? 0),
    'swap_match_searches' => (int) ($user['swap_match_searches'] ?? 0),
    'size_clothing' => $user['size_clothing'] ?? '',
    'size_shoes' => $user['size_shoes'] ?? '',
    'size_gear' => $user['size_gear'] ?? '',
    'cat_skin' => bookshelf_cat_skin($user),
    'cat_name' => (string) ($user['cat_name'] ?? ''),
    'cat_where' => isset(BOOKSHELF_CAT_WHERE[(string) ($user['cat_where'] ?? '')]) ? (string) $user['cat_where'] : '',
];
$newEmail = $user['email'];
$isLastAdmin = is_admin($user) && admin_count() <= 1;
$removeProfilePhoto = false;
$section = input($_GET, 'section', 20);
$section = isset(ACCOUNT_SECTIONS[$section]) ? $section : 'profile';

if (is_post()) {
    verify_csrf();
    $action = input($_POST, 'action', 20);
    $section = ACCOUNT_ACTION_SECTIONS[$action] ?? $section;
    $password = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
    // Wrong guesses count towards the sign-in limits (see current_password_problem()).
    $passwordProblem = fn (): string => current_password_problem($user, $password);

    switch ($action) {
        case 'profile':
            $profile = [
                'display_name' => input($_POST, 'display_name', 50),
                'pronouns'     => input($_POST, 'pronouns', 30),
                'area'         => input($_POST, 'area', 100),
                'profile_text' => input($_POST, 'profile_text', 500),
            ] + $profile;
            if (feature_on('bookshelf') || feature_on('site_cat')) { // the cat; kept as it was while it's switched off
                $profile['cat_skin'] = bookshelf_cat_skin(['cat_skin' => input($_POST, 'cat_skin', 20)]);
                $profile['cat_name'] = input($_POST, 'cat_name', BOOKSHELF_CAT_NAME_MAX);
                $where = array_key_exists('cat_where', $_POST) ? input($_POST, 'cat_where', 10) : $profile['cat_where']; // none ticked: as it was
                $profile['cat_where'] = isset(BOOKSHELF_CAT_WHERE[$where]) ? $where : '';
            } // what's shown (area, last seen, "Seen", badges) is saved on Privacy & Data, sizes on their own page
            $removeProfilePhoto = !empty($_POST['remove_profile_photo']);
            if ($profile['display_name'] === '') {
                $errors['profile']['display_name'] = 'Tell people what to call you.';
            }
            $newProfilePhoto = null;
            if (!$errors['profile']) {
                try {
                    $newProfilePhoto = store_photo(is_array($_FILES['profile_photo'] ?? null) ? $_FILES['profile_photo'] : null);
                } catch (RuntimeException $ex) {
                    $errors['profile']['profile_photo'] = $ex->getMessage();
                }
            }
            if (!$errors['profile']) {
                $oldProfilePhoto = $user['profile_photo'];
                $profilePhoto = $newProfilePhoto ?? ($removeProfilePhoto ? null : $oldProfilePhoto);
                try {
                    db()->prepare(
                        'UPDATE users SET display_name = ?, pronouns = ?, area = ?, profile_text = ?, profile_photo = ?, cat_skin = ?, cat_name = ?, cat_where = ? WHERE id = ?'
                    )->execute([
                        $profile['display_name'], $profile['pronouns'], $profile['area'], $profile['profile_text'], $profilePhoto,
                        $profile['cat_skin'], $profile['cat_name'], $profile['cat_where'], $uid,
                    ]);
                } catch (PDOException $ex) {
                    if ($newProfilePhoto !== null) {
                        delete_photo($newProfilePhoto);
                    }
                    throw $ex;
                }
                if ($oldProfilePhoto && $oldProfilePhoto !== $profilePhoto) {
                    delete_photo($oldProfilePhoto);
                }
                if ($newProfilePhoto !== null) {
                    photo_thumbnail_path($newProfilePhoto, 'small', true); // the small copy used for avatars
                }
                flash('success', 'Your profile is updated.');
                redirect('account');
            }
            break;

        case 'privacy':
            // What other members see: your area, last seen (and typing), "Seen", and badges.
            $profile = [
                'profile_area_visible' => !empty($_POST['profile_area_visible']) ? 1 : 0,
                'show_last_seen' => !empty($_POST['show_last_seen']) ? 1 : 0,
                'read_receipts' => feature_on('read_receipts') ? (!empty($_POST['read_receipts']) ? 1 : 0) : (int) ($user['read_receipts'] ?? 0),
                'swap_match_searches' => swap_matches_enabled() ? (!empty($_POST['swap_match_searches']) ? 1 : 0) : (int) ($user['swap_match_searches'] ?? 0),
            ] + $profile;
            // Badges: the ones on the form that aren't ticked are hidden; ones not on the form keep
            // their setting (they weren't earned then). "Hide all" hides every badge, now and later.
            $onForm = array_intersect(explode(',', input($_POST, 'badge_keys', 255)), array_keys(PROFILE_BADGES));
            $shown = is_array($_POST['show_badges'] ?? null) ? array_intersect($_POST['show_badges'], $onForm) : [];
            $keepHidden = array_diff(hidden_badges($user), $onForm, ['all']);
            $hiddenBadges = !empty($_POST['hide_all_badges'])
                ? 'all'
                : implode(',', array_values(array_unique([...$keepHidden, ...array_diff($onForm, $shown)])));
            if (!feature_on('badges')) {
                $hiddenBadges = (string) ($user['hidden_badges'] ?? ''); // not on the form: keep what they chose
            }
            db()->prepare(
                'UPDATE users SET profile_area_visible = ?, show_last_seen = ?, read_receipts = ?, hidden_badges = ?, swap_match_searches = ?,
                    last_seen_at = CASE WHEN ? = 1 THEN UTC_TIMESTAMP() ELSE NULL END WHERE id = ?'
            )->execute([
                $profile['profile_area_visible'], $profile['show_last_seen'], $profile['read_receipts'], mb_substr($hiddenBadges, 0, 255),
                $profile['swap_match_searches'], $profile['show_last_seen'], $uid,
            ]);
            flash('success', 'Your privacy choices are saved.');
            redirect(account_url('privacy', 'privacy-choices'));

        case 'sizes':
            $sizes = [
                'size_clothing' => submitted_size_profile($_POST, 'size_clothing'),
                'size_shoes' => submitted_size_profile($_POST, 'size_shoes'),
                'size_gear' => submitted_size_profile($_POST, 'size_gear'),
            ];
            db()->prepare('UPDATE users SET size_clothing = ?, size_shoes = ?, size_gear = ? WHERE id = ?')
                ->execute([...array_values($sizes), $uid]);
            flash('success', array_filter($sizes) ? 'Your sizes are saved. “Fits me” on the browse page uses them.' : 'Saved. You haven\'t chosen any sizes.');
            redirect(account_url('sizes'));

        case 'measurements':
            // A well-fitting garment's measurements, for "Fits me" (measure_lib.php).
            [$measured, $measureErrors] = submitted_measurements($_POST, ['chest', 'waist', 'inside_leg']);
            if ($measureErrors) {
                flash('error', implode(' ', $measureErrors));
                redirect(account_url('sizes', 'measurements'));
            }
            $_SESSION['measure_unit'] = ($_POST['meas_unit'] ?? '') === 'in' ? 'in' : 'cm';
            $measuredJson = encode_member_measurements($measured);
            db()->prepare('UPDATE users SET measurements = ? WHERE id = ?')->execute([$measuredJson, $uid]);
            flash('success', $measuredJson !== '' ? 'Your measurements are saved. “Fits me” also shows clothing with measurements close to these.' : 'Your measurements are cleared.');
            redirect(account_url('sizes', 'measurements'));

        case 'email':
            $newEmail = input($_POST, 'email', 254);
            if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                $errors['email']['email'] = 'Enter a valid email address.';
            } elseif (strcasecmp($newEmail, $user['email']) === 0) {
                $errors['email']['email'] = 'That\'s already your email address.';
            } else {
                $stmt = db()->prepare('SELECT 1 FROM users WHERE email = ? AND id <> ?');
                $stmt->execute([$newEmail, $uid]);
                if ($stmt->fetchColumn()) {
                    $errors['email']['email'] = 'Another account already uses that email address.';
                }
            }
            if (($problem = $passwordProblem()) !== '') {
                $errors['email']['current_password'] = $problem;
            }
            if (!$errors['email']) {
                // A new address needs confirming again when email is set up.
                $verifyAgain = mail_enabled() && !is_admin($user);
                db()->prepare('UPDATE users SET email = ?, email_verified_at = ' . ($verifyAgain ? 'NULL' : 'COALESCE(email_verified_at, UTC_TIMESTAMP())') . ' WHERE id = ?')
                    ->execute([$newEmail, $uid]);
                // Links already sent to the old address stop working.
                delete_sign_in_tokens($uid);
                // Tell the old address, in case this wasn't them.
                security_email($user, 'The email address on your account was changed to ' . $newEmail . '. Emails now go to the new address.');
                if ($verifyAgain) {
                    send_verification_email(['email' => $newEmail] + $user);
                    flash('success', 'Your email address is changed. We\'ve sent a confirmation link to ' . $newEmail . '.');
                } else {
                    flash('success', 'Your email address is changed.');
                }
                redirect(email_verification_required() && $verifyAgain ? 'account-status' : account_url('profile', 'email'));
            }
            break;

        case 'help_alerts':
            // "Someone needs help with a skill you offer" (help requests, wanted_lib.php).
            $on = !empty($_POST['help_alerts']);
            db()->prepare('UPDATE users SET help_alerts = ? WHERE id = ?')->execute([$on ? 1 : 0, $uid]);
            flash('success', $on ? 'You\'ll be told when someone asks for help with a skill you offer.' : 'You won\'t be told about new help requests.');
            redirect(account_url('notifications', 'help-alerts'));

        case 'swap_match_alerts':
            // "You and someone could swap" (swap_match_lib.php), at most weekly.
            $on = !empty($_POST['swap_match_alerts']);
            db()->prepare('UPDATE users SET swap_match_alerts = ? WHERE id = ?')->execute([$on ? 1 : 0, $uid]);
            flash('success', $on ? 'You\'ll be told about new swap matches, at most once a week.' : 'You won\'t be told about new swap matches. They\'re still on the Swap matches page.');
            redirect(account_url('notifications', 'swap-alerts'));

        case 'quiet_hours':
            // No push alerts or Discord messages between two times (quiet_lib.php).
            $quietOn = !empty($_POST['quiet_on']);
            $quietFrom = input($_POST, 'quiet_from', 5);
            $quietUntil = input($_POST, 'quiet_until', 5);
            $validTime = static fn (string $t): bool => (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
            if ($quietOn && (!$validTime($quietFrom) || !$validTime($quietUntil) || $quietFrom === $quietUntil)) {
                flash('error', 'Choose when quiet hours start and end (two different times).');
                redirect(account_url('notifications', 'quiet-hours'));
            }
            db()->prepare('UPDATE users SET quiet_from = ?, quiet_until = ?, quiet_held = 0 WHERE id = ?')
                ->execute([$quietOn ? $quietFrom : null, $quietOn ? $quietUntil : null, $uid]);
            flash('success', $quietOn
                ? 'Quiet hours are on, from ' . quiet_hours_label($quietFrom, $quietUntil) . '. You\'ll get one alert afterwards summing up what arrived.'
                : 'Quiet hours are off.');
            redirect(account_url('notifications', 'quiet-hours'));

        case 'discreet':
            $on = !empty($_POST['discreet_mode']);
            db()->prepare('UPDATE users SET discreet_mode = ? WHERE id = ?')->execute([$on ? 1 : 0, $uid]);
            flash('success', $on
                ? 'Discreet mode is on. Emails and alerts from now on will be plain and neutral.'
                : 'Discreet mode is off.');
            redirect(account_url('notifications', 'discreet'));

        case 'pause':
        case 'unpause':
            $wasAway = $action === 'unpause' && listings_paused($user)
                ? ['away_message' => (string) ($user['away_message'] ?? ''), 'away_autoreply' => !empty($user['away_autoreply']) ? '1' : '',
                   'away_until' => (string) ($user['away_until'] ?? '')]
                : null;
            set_listings_paused($uid, $action === 'pause');
            if ($action === 'pause' && array_key_exists('away_message', $_POST)) {
                set_away_message($uid, input($_POST, 'away_message', AWAY_MESSAGE_MAX));
                set_away_autoreply($uid, !empty($_POST['away_autoreply'])); // answer new messages with it
            }
            $backOn = $action === 'pause' ? parse_away_until(input($_POST, 'away_until', 10), site_today()) : null;
            if ($action === 'pause') {
                set_away_until($uid, $backOn);
            }
            flash('success', $action === 'pause'
                ? 'Your listings are paused. Other members can\'t see them or start new conversations about them. '
                    . ($backOn ? 'They\'ll come back by themselves on ' . date('l j F', strtotime($backOn)) . '.' : 'Take all the time you need.')
                : 'Welcome back. Your listings are visible again.');
            $return = input($_POST, 'return', 200);
            if ($wasAway !== null) {
                // Undo starts the break again, with the same away message and return date.
                take_flashes();
                flash_undo('Welcome back. Your listings are visible again.', 'account',
                    ['action' => 'pause', 'return' => $return] + array_filter($wasAway, static fn (string $v): bool => $v !== '') + ['away_message' => '']);
            }
            redirect($return !== '' ? safe_next($return) : account_url('away', 'pause'));

        case 'away_message':
            $away = input($_POST, 'away_message', AWAY_MESSAGE_MAX);
            set_away_message($uid, $away);
            set_away_autoreply($uid, !empty($_POST['away_autoreply']));
            $typedDate = input($_POST, 'away_until', 10);
            $backOn = parse_away_until($typedDate, site_today());
            if (array_key_exists('away_until', $_POST) && listings_paused($user)) {
                set_away_until($uid, $backOn);
            }
            flash($typedDate !== '' && !$backOn ? 'error' : 'success', $typedDate !== '' && !$backOn
                ? 'Away message saved, but the return date needs to be between tomorrow and a year from now.'
                : ($away !== '' || $backOn
                    ? 'Saved. People you\'re already talking to will see it in your conversations.'
                    : 'Away message removed.'));
            redirect(account_url('away', 'pause'));

        case 'signout_device':
            $label = device_session_revoke($uid, (int) ($_POST['session_id'] ?? 0));
            if ($label !== null) {
                security_email($user, 'You signed out of a device (' . $label . ') on your account. If that wasn\'t you, change your password straight away.');
                flash('success', 'Signed out of ' . $label . '. It will need to log in again.');
            }
            redirect(account_url('security', 'devices'));

        case 'discord_dm':
            $discordWanted = is_array($_POST['discord_on'] ?? null) ? array_filter($_POST['discord_on'], 'is_string') : [];
            $discordOff = array_values(array_diff(array_keys(PUSH_CATEGORIES), $discordWanted));
            db()->prepare('UPDATE users SET discord_dm = ?, discord_muted = ? WHERE id = ?')
                ->execute([!empty($_POST['discord_dm']) ? 1 : 0, implode(',', $discordOff), $uid]);
            flash('success', !empty($_POST['discord_dm'])
                ? 'Discord choices saved. You\'ll get the notifications you ticked as Discord direct messages.'
                : 'Discord direct messages are off. You\'ll still get notifications here, and by push or email if they\'re on.');
            redirect(account_url('notifications', 'discord-messages'));

        case 'discord_dm_test':
            // Sent straight away (not queued), so the member finds out now if Discord refuses it.
            try {
                $sentTest = deliver_discord_dm($uid, 'Test from ' . site_name(), 'Discord direct messages are working. You\'ll get your notifications here too.', site_url('account?section=notifications'));
                flash($sentTest ? 'success' : 'error', $sentTest
                    ? 'Test sent. Check your Discord direct messages.'
                    : 'That couldn\'t be sent. Check your Discord account is still linked and has the role.');
            } catch (DomainException) {
                flash('error', 'Discord wouldn\'t deliver it because of your Discord privacy settings. In Discord, open our server\'s Privacy Settings and turn on “Direct Messages”, then try again.');
            } catch (Throwable) {
                flash('error', 'Discord didn\'t answer just now. Please try again in a minute.');
            }
            redirect(account_url('notifications', 'discord-messages'));

        case 'push_preferences':
            $wanted = is_array($_POST['push_on'] ?? null) ? array_filter($_POST['push_on'], 'is_string') : [];
            $off = array_values(array_diff(array_keys(PUSH_CATEGORIES), $wanted));
            db()->prepare('UPDATE users SET push_muted = ? WHERE id = ?')->execute([implode(',', $off), $uid]);
            flash('success', 'Push alert choices saved. They apply to every device you\'ve turned push on for.');
            redirect(account_url('notifications', 'push-notifications'));

        case 'signout_others':
            session_regenerate_id(true);
            // Every other device signs out on its next page; this one stays signed in.
            $_SESSION['session_version'] = bump_session_version($uid);
            delete_sign_in_tokens($uid); // sign-in and reset links already emailed stop working too
            security_email($user, 'You signed out of all your other devices. If that wasn\'t you, change your password straight away.');
            flash('success', 'You\'ve been signed out everywhere else. If you think someone knows your password, change it below too.');
            redirect(account_url('security', 'devices'));

        case 'muted':
            $words = parse_muted_words(input($_POST, 'muted_words', 5000));
            $categories = normalize_muted_categories(
                is_array($_POST['muted_categories'] ?? null) ? $_POST['muted_categories'] : [], categories()
            );
            // Both columns hold up to 2000 characters; the limits on words keep well within that.
            db()->prepare('UPDATE users SET muted_words = ?, muted_categories = ? WHERE id = ?')
                ->execute([mb_substr(implode("\n", $words), 0, 2000), mb_substr(implode(',', $categories), 0, 2000), $uid]);
            flash('success', $words || $categories ? 'Saved. Listings with these words and categories are hidden from you.' : 'Saved. Nothing is muted.');
            redirect(account_url('muted'));

        case 'email_preferences':
            // Column names come from the fixed EMAIL_NOTIFICATION_TYPES list, never from the form.
            $keys = array_map(static fn (string $type): string => 'email_notify_' . $type, array_keys(EMAIL_NOTIFICATION_TYPES));
            db()->prepare('UPDATE users SET ' . implode(' = ?, ', $keys) . ' = ? WHERE id = ?')
                ->execute([...array_map(static fn (string $key): int => !empty($_POST[$key]) ? 1 : 0, $keys), $uid]);
            flash('success', 'Email preferences saved.');
            redirect(account_url('notifications', 'email-notifications'));

        case 'password':
            $new = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
            $confirm = is_string($_POST['new_password_confirm'] ?? null) ? $_POST['new_password_confirm'] : '';
            if (($problem = $passwordProblem()) !== '') {
                $errors['password']['current_password'] = $problem;
            }
            if (strlen($new) < 10) {
                $errors['password']['new_password'] = 'Use at least 10 characters for your new password.';
            } elseif (strlen($new) > 1000) {
                $errors['password']['new_password'] = 'That password is too long.';
            } elseif ($new !== $confirm) {
                $errors['password']['new_password_confirm'] = 'The new passwords don\'t match.';
            }
            if (!$errors['password']) {
                db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($new, PASSWORD_DEFAULT), $uid]);
                session_regenerate_id(true);
                // Sign out every other device; this one stays signed in.
                $_SESSION['session_version'] = bump_session_version($uid);
                // Reset and sign-in links already emailed stop working too.
                delete_sign_in_tokens($uid);
                security_email($user, 'The password for your account was just changed.');
                flash('success', 'Your password is changed, and you\'ve been signed out on other devices.');
                redirect(account_url('password'));
            }
            break;

        /* --- Two-factor sign-in --- */
        case 'remove_totp':
        case 'remove_passkey':
        case 'new_codes':
            if (($problem = $passwordProblem()) !== '') {
                $errors['twofa']['current_password'] = $problem;
                $errors['twofa']['for'] = $action . ($action === 'remove_passkey' ? (int) ($_POST['passkey_id'] ?? 0) : '');
                break;
            }
            if ($action === 'remove_totp') {
                db()->prepare('UPDATE users SET totp_secret = NULL, totp_last_step = NULL WHERE id = ?')->execute([$uid]);
                security_email($user, 'The authenticator app was removed from your account.');
                flash('success', 'Your authenticator app is removed.');
            } elseif ($action === 'remove_passkey') {
                $stmt = db()->prepare('DELETE FROM passkeys WHERE id = ? AND user_id = ?');
                $stmt->execute([(int) ($_POST['passkey_id'] ?? 0), $uid]);
                if ($stmt->rowCount()) {
                    security_email($user, 'A passkey was removed from your account.');
                    flash('success', 'Passkey removed.');
                }
            } else {
                $_SESSION['show_recovery_codes'] = new_recovery_codes($uid);
                security_email($user, 'New recovery codes were made for your account. The old ones no longer work.');
                flash('success', 'New recovery codes are ready. The old ones no longer work.');
            }
            // With nothing left, two-factor sign-in is off, so the recovery codes go too.
            $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
            $stmt->execute([$uid]);
            if (!has_two_factor($stmt->fetch())) {
                db()->prepare('DELETE FROM recovery_codes WHERE user_id = ?')->execute([$uid]);
                unset($_SESSION['show_recovery_codes']);
                flash('info', 'Two-factor sign-in is now off.');
            }
            redirect(account_url('security', 'two-factor'));

        case 'delete':
            if ($isLastAdmin) {
                $errors['delete']['confirm_username'] = 'You\'re the only admin. Make someone else an admin before deleting your account.';
            } elseif (strcasecmp(input($_POST, 'confirm_username', 30), $user['username']) !== 0) {
                $errors['delete']['confirm_username'] = 'Type your username exactly to confirm.';
            }
            if (($problem = $passwordProblem()) !== '') {
                $errors['delete']['current_password'] = $problem;
            }
            if (!$errors['delete']) {
                delete_account($uid);
                $_SESSION = [];
                session_regenerate_id(true);
                flash('info', 'Your account, listings, photos and messages have been deleted. Take care.');
                redirect('./');
            }
            break;
    }
}

$stats = db()->prepare(
    "SELECT (SELECT COUNT(*) FROM listings WHERE user_id = ? AND status = 'active') AS live,
            (SELECT COUNT(*) FROM listings WHERE user_id = ?) AS total"
);
$stats->execute([$uid, $uid]);
$stats = $stats->fetch();

render_header($section === 'profile' ? 'Your account' : ACCOUNT_SECTIONS[$section] . ' · Your account');
?>
<section class="form-page account-page">
    <h1>Your account</h1>
    <p class="lede">
        <a href="my-listings" title="My listings">@<?= e($user['username']) ?></a> · member since <?= e(date('F Y', strtotime($user['created_at'] . ' UTC'))) ?>
        · <a href="my-listings"><?= (int) $stats['live'] ?> live <?= (int) $stats['live'] === 1 ? 'listing' : 'listings' ?></a>
        <?php if (is_admin($user)): ?> · <span class="tag">admin</span><?php endif; ?>
    </p>

    <nav aria-label="Account pages">
        <ul class="account-tabs">
            <?php foreach (ACCOUNT_SECTIONS as $key => $label): ?>
                <li><a href="<?= e(account_url($key)) ?>"<?= $key === $section ? ' aria-current="page"' : '' ?>><?= e($label) ?></a></li>
            <?php endforeach; ?>
        </ul>
    </nav>

    <?php if ($section === 'profile'): ?>
    <?php if ($myWarnings = member_warnings($uid)): ?>
        <section class="admin-panel warning-panel" id="warnings" aria-labelledby="warnings-title">
            <h2 id="warnings-title">Messages from the site team</h2>
            <p>You've been sent <?= count($myWarnings) === 1 ? 'a formal warning' : count($myWarnings) . ' formal warnings' ?>. Please read the <a href="rules">house rules</a>; if it happens again, your account may be suspended.</p>
            <ul class="saved-list">
                <?php foreach ($myWarnings as $w): ?>
                    <li><span><?= nl2br(e($w['reason'])) ?></span> <span class="meta"><?= e(date('j F Y', strtotime($w['created_at'] . ' UTC'))) ?></span></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <form method="post" class="admin-panel" id="profile" enctype="multipart/form-data" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="profile">
        <h2>Profile <?= help_tip('Profile', 'What other signed-in members see on your profile. Only your display name is required; everything else is optional.', 'profile') ?></h2>
        <p class="hint">This is what other members see. Your username (@<?= e($user['username']) ?>) can't be changed.</p>

        <label for="profile_photo">Profile photo <span class="hint">JPEG, PNG, WebP or GIF; JPEG/PNG/WebP stills are resized to 1600px and compressed, GIFs and animations are preserved</span></label>
        <?php if ($user['profile_photo']): ?>
            <div class="profile-photo-preview">
                <img src="<?= e(profile_photo_url($uid, $user['profile_photo'])) ?>" alt="Your current profile photo">
                <label class="check"><input type="checkbox" name="remove_profile_photo" value="1" <?= $removeProfilePhoto ? 'checked' : '' ?>> Remove this photo</label>
            </div>
        <?php endif; ?>
        <input id="profile_photo" name="profile_photo" type="file" accept="image/jpeg,image/png,image/webp,image/gif">
        <?= field_error($errors['profile'], 'profile_photo') ?>
        <p class="hint">For privacy, avoid photos that reveal your address or contain embedded location data.</p>

        <label for="display_name">Display name</label>
        <input id="display_name" name="display_name" maxlength="50" value="<?= e($profile['display_name']) ?>" autocomplete="nickname" required>
        <?= field_error($errors['profile'], 'display_name') ?>

        <label for="pronouns">Pronouns <span class="hint">optional</span></label>
        <input id="pronouns" name="pronouns" maxlength="30" value="<?= e($profile['pronouns']) ?>" placeholder="e.g. she/her, they/them" list="pronoun-suggestions" autocomplete="off"><?= pronoun_datalist() ?>

        <div class="label-row"><label for="area">Your general area <span class="hint">optional, e.g. a town or neighbourhood, never your address</span></label><?= places_info_tip() ?></div>
        <input id="area" name="area" maxlength="100" value="<?= e($profile['area']) ?>" list="area-suggestions" autocomplete="off"><?= area_datalist() ?>

        <label for="profile_text">About you <span class="hint">optional, up to 500 characters; don't add private contact details or an exact address</span></label>
        <textarea id="profile_text" name="profile_text" rows="4" maxlength="500"><?= e($profile['profile_text']) ?></textarea>

        <?php if (feature_on('bookshelf') || feature_on('site_cat')): ?>
            <fieldset class="cat-skin-picker">
                <legend>Your cat</legend>
                <p class="hint">The cat asleep at the end of the <?= feature_on('bookshelf') ? '<a href="bookshelf">Booknook</a>\'s shelf' : 'site\'s empty pages' ?><?= feature_on('bookshelf') && feature_on('site_cat') ? ', who also curls up on empty pages around the site' : '' ?>. Choose the one you'd like to see, and give it a name if you like; only you see them.</p>
                <fieldset class="cat-where">
                    <legend>Where it shows</legend>
                    <?php foreach (BOOKSHELF_CAT_WHERE as $where => $whereLabel): ?>
                        <?php if ($where === 'booknook' && (!feature_on('bookshelf') || !feature_on('site_cat'))) continue; // only a choice when there's both ?>
                        <label class="check"><input type="radio" name="cat_where" value="<?= e($where) ?>" <?= $profile['cat_where'] === $where ? 'checked' : '' ?>> <?= e($where === '' && !feature_on('site_cat') ? 'In the Booknook' : ($where === '' && !feature_on('bookshelf') ? 'On empty pages around the site' : $whereLabel)) ?></label>
                    <?php endforeach; ?>
                </fieldset>
                <label for="cat_name">Its name <span class="hint">optional, up to <?= BOOKSHELF_CAT_NAME_MAX ?> characters; it shows when the cat wakes up</span></label>
                <input id="cat_name" name="cat_name" maxlength="<?= BOOKSHELF_CAT_NAME_MAX ?>" value="<?= e($profile['cat_name']) ?>" placeholder="e.g. Biscuit, Mx Whiskers, Pages" autocomplete="off">
                <div class="cat-skin-options">
                    <?php foreach (BOOKSHELF_CAT_SKINS as $skin => $breed): ?>
                        <label class="cat-skin-option">
                            <input type="radio" name="cat_skin" value="<?= e($skin) ?>" <?= $profile['cat_skin'] === $skin ? 'checked' : '' ?>>
                            <?= bookshelf_cat_face($skin) ?>
                            <span><?= e($breed) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
        <?php endif; ?>

        <p class="hint">Your profile is visible to signed-in members only. What else it shows (your area, last seen, badges) is on <a href="<?= e(account_url('privacy')) ?>">Privacy &amp; Data</a>.</p>

        <div class="form-actions">
            <button type="submit" class="button">Save profile</button>
            <a class="button ghost" href="member?id=<?= $uid ?>">View profile</a>
        </div>
    </form>

    <form method="post" class="admin-panel" id="email" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="email">
        <h2>Email address <?= help_tip('Email address', 'Where we send sign-in links and the notifications you choose. It\'s never shown to other members.', 'profile') ?></h2>
        <p class="hint">
            Currently <strong><?= e($user['email']) ?></strong>
            <?= is_email_verified($user) ? '<span class="tag">confirmed</span>' : '<span class="tag">not confirmed</span>' ?>.
            It's never shown to other members.
        </p>

        <label for="new_email">New email address</label>
        <input id="new_email" name="email" type="email" maxlength="254" value="<?= e($newEmail) ?>" autocomplete="email">
        <?= field_error($errors['email'], 'email') ?>

        <label for="email_password">Current password</label>
        <input id="email_password" name="current_password" type="password" autocomplete="current-password">
        <?= field_error($errors['email'], 'current_password') ?>
        <?php if (mail_enabled() && !is_admin($user)): ?>
            <p class="hint">We'll send a link to the new address to confirm it.</p>
        <?php endif; ?>

        <button type="submit" class="button">Change email</button>
    </form>
    <?php endif; ?>

    <?php if ($section === 'sizes'): ?>
    <form method="post" class="admin-panel" id="sizes" data-size-steps>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="sizes">
        <h2>My sizes <?= help_tip('My sizes', 'Private to you. Used for “Fits me” on Browse and for size alerts. Choose your UK sizes: listings in US sizes match them too. Press a size to choose it, press again to take it off.', 'sizes') ?></h2>
        <p class="hint">Private to you. “Fits me” on the browse page uses these to show listings in your sizes.</p>
        <div class="size-page-tools" data-size-tools><?= size_measure_guide_all() ?></div>
        <?= size_profile_picker('size_clothing', (string) $profile['size_clothing'], CATEGORY_SIZE_TYPES['clothing'], 'Clothing sizes') ?>
        <?= size_profile_picker('size_shoes', (string) $profile['size_shoes'], CATEGORY_SIZE_TYPES['shoes'], 'Footwear sizes') ?>
        <?= size_profile_picker('size_gear', (string) $profile['size_gear'], CATEGORY_SIZE_TYPES['gear'], 'Gender-affirming gear sizes') ?>
        <?php // With JavaScript the sections become steps, ending with this check-and-save step (js/app.js "Sizes, step by step"). ?>
        <div class="size-review" data-size-review hidden>
            <h3 tabindex="-1">Check and save</h3>
            <p class="hint">Here's what you've chosen. Change any of it, then save.</p>
            <dl class="size-review-list" data-size-review-list></dl>
        </div>
        <button type="submit" class="button" data-size-save>Save my sizes</button>
    </form>

    <form method="post" class="admin-panel" id="measurements">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="measurements">
        <h2>My measurements <?= help_tip('My measurements', 'Optional and private. Measure something that fits you well, laid flat. “Fits me” then also shows clothing whose measurements are within about 2.5 cm of these, whatever size is on the label.', 'sizes') ?></h2>
        <p class="hint">Sizes vary between brands. Lay a top and a pair of trousers that fit you well on a flat surface and measure them. Listings with measurements within about 2.5 cm (an inch) of yours count as fitting you. Leave any blank.</p>
        <?= measurement_fields(['chest', 'waist', 'inside_leg'], member_measurements($user), (string) ($_SESSION['measure_unit'] ?? 'cm'), 'my-meas') ?>
        <button type="submit" class="button">Save my measurements</button>
    </form>

    <?php
    // Saved searches that use these sizes ("In my sizes").
    $sizeAlerts = [];
    $stmt = db()->prepare('SELECT * FROM saved_searches WHERE user_id = ? ORDER BY created_at DESC');
    $stmt->execute([$uid]);
    foreach ($stmt->fetchAll() as $search) {
        $criteria = decode_saved_search((string) $search['criteria']);
        if ($criteria !== null && !empty($criteria['my_sizes'])) {
            $sizeAlerts[] = $search + ['url' => saved_search_url($criteria)];
        }
    }
    $sizedCategories = array_intersect_key(enabled_categories(), CATEGORY_SIZE_TYPES);
    $hasSizes = size_profile_filter($user)[0] !== '';
    ?>
    <section class="admin-panel" id="size-alerts" aria-labelledby="size-alerts-title">
        <h2 id="size-alerts-title">Tell me when something in my sizes is listed <?= help_tip('Size alerts', 'Get a notification as soon as something new in your sizes is listed in the category you choose. It always uses your current sizes.', 'saved-searches-and-alerts') ?></h2>
        <?php if (!$hasSizes): ?>
            <p class="hint">Press the sizes that fit you above and save them first.</p>
        <?php else: ?>
            <form method="post" action="saved-action" class="size-alert-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_search">
                <input type="hidden" name="my_sizes" value="1">
                <input type="hidden" name="alert_now" value="1">
                <input type="hidden" name="return" value="<?= e(account_url('sizes', 'size-alerts')) ?>">
                <label for="size-alert-where">Where to look</label>
                <select id="size-alert-where" name="where">
                    <option value="">Anything in my sizes</option>
                    <?php foreach ($sizedCategories as $cslug => $c): ?>
                        <optgroup label="<?= e($c['name']) ?>">
                            <option value="<?= e($cslug) ?>">All <?= e($c['name']) ?></option>
                            <?php foreach ($c['subs'] as $sslug => $s): ?>
                                <option value="<?= e($cslug . '/' . $sslug) ?>"><?= e($s['name']) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="button small">Tell me</button>
            </form>
            <p class="hint">You'll get a notification (and a push alert, if push is on) as soon as something new in your sizes is listed there. It uses your sizes at the time, so changing them above changes what you hear about.</p>
        <?php endif; ?>
        <?php if ($sizeAlerts): ?>
            <ul class="saved-list">
                <?php foreach ($sizeAlerts as $alert): ?>
                    <li>
                        <a href="<?= e($alert['url']) ?>"><?= e($alert['name']) ?></a>
                        <span class="meta"><?= $alert['alert_now'] ? 'Instant alerts on' : 'Weekly email only' ?></span>
                        <form method="post" action="saved-action" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete_search">
                            <input type="hidden" name="search_id" value="<?= (int) $alert['id'] ?>">
                            <input type="hidden" name="return" value="<?= e(account_url('sizes', 'size-alerts')) ?>">
                            <button class="button small ghost">Remove<span class="sr-only"> <?= e($alert['name']) ?></span></button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($section === 'away'): // Away Mode: take a break, with an away message and automatic reply ?>
    <form method="post" class="admin-panel" id="pause">
        <?= csrf_field() ?>
        <?php if (listings_paused($user)): ?>
            <input type="hidden" name="action" value="unpause">
            <h2>Take a break <span class="tag">Paused</span> <?= help_tip('Take a break', 'Hides all your listings and stops new conversations until you come back. Conversations you\'ve already started carry on.', 'taking-a-break') ?></h2>
            <?= site_cat('keyboard', '{Cat} is keeping your keyboard warm until you\'re back.') ?>
            <p>Your listings have been paused since <?= e(date('j F Y', strtotime($user['listings_paused_at'] . ' UTC'))) ?>. Other members can't see them or start new conversations about them, and you won't get “still available?” reminders.<?php if (($backLabel = away_until_label($user)) !== ''): ?> <strong><?= e($backLabel) ?></strong>: they'll come back by themselves that morning.<?php endif; ?></p>
            <button type="submit" class="button">Bring my listings back</button>
        <?php else: ?>
            <input type="hidden" name="action" value="pause">
            <h2>Take a break <?= help_tip('Take a break', 'Hides all your listings and stops new conversations until you come back. Conversations you\'ve already started carry on.', 'taking-a-break') ?></h2>
            <p>Away for a while, or not up to dealing with messages? Pause all your listings in one go. They're hidden from everyone else and nobody can start a new conversation about them. Everything stays exactly as it is, ready for when you come back.</p>
            <p class="hint">Conversations you've already started carry on as normal.</p>
            <label for="away_message">Away message <span class="hint">optional, e.g. “Back on the 20th”; up to <?= AWAY_MESSAGE_MAX ?> characters</span></label>
            <input id="away_message" name="away_message" maxlength="<?= AWAY_MESSAGE_MAX ?>" value="<?= e($user['away_message'] ?? '') ?>" aria-describedby="away-message-help">
            <p class="hint" id="away-message-help">Shown to people you're already talking to, at the top of your conversations, while you're taking a break.</p>
            <label class="check"><input type="checkbox" name="away_autoreply" value="1" <?= !empty($user['away_autoreply']) || !listings_paused($user) ? 'checked' : '' ?>>
                Also reply automatically: anyone who messages you gets it back as an “Automatic reply” (once per conversation)</label>
            <label for="away_until">Back on <span class="hint">optional; your listings come back by themselves that morning</span></label>
            <input id="away_until" name="away_until" type="date" value="<?= e((string) ($user['away_until'] ?? '')) ?>"
                   min="<?= e((new DateTimeImmutable(site_today()))->modify('+1 day')->format('Y-m-d')) ?>" max="<?= e((new DateTimeImmutable(site_today()))->modify('+' . AWAY_UNTIL_MAX_DAYS . ' days')->format('Y-m-d')) ?>">
            <button type="submit" class="button ghost">Pause all my listings</button>
        <?php endif; ?>
    </form>
    <?php if (listings_paused($user)): ?>
        <form method="post" class="admin-panel" id="away-message-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="away_message">
            <label for="away_message">Away message <span class="hint">optional, e.g. “Back on the 20th”; up to <?= AWAY_MESSAGE_MAX ?> characters</span></label>
            <input id="away_message" name="away_message" maxlength="<?= AWAY_MESSAGE_MAX ?>" value="<?= e($user['away_message'] ?? '') ?>" aria-describedby="away-message-help">
            <p class="hint" id="away-message-help">Shown to people you're already talking to, at the top of your conversations, while you're taking a break. Leave it empty to show none.</p>
            <label class="check"><input type="checkbox" name="away_autoreply" value="1" <?= !empty($user['away_autoreply']) ? 'checked' : '' ?>>
                Also reply automatically: anyone who messages you gets it back as an “Automatic reply” (once per conversation)</label>
            <label for="away_until">Back on <span class="hint">optional; your listings come back by themselves that morning</span></label>
            <input id="away_until" name="away_until" type="date" value="<?= e((string) ($user['away_until'] ?? '')) ?>"
                   min="<?= e((new DateTimeImmutable(site_today()))->modify('+1 day')->format('Y-m-d')) ?>" max="<?= e((new DateTimeImmutable(site_today()))->modify('+' . AWAY_UNTIL_MAX_DAYS . ' days')->format('Y-m-d')) ?>">
            <button type="submit" class="button small">Save</button>
        </form>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($section === 'muted'): ?>
    <?php $mutedCategories = muted_categories($user); ?>
    <form method="post" class="admin-panel" id="muted">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="muted">
        <h2>Muted words and categories <?= help_tip('Muted words and categories', 'Listings with these words, or in these categories, are hidden from you everywhere. Nobody else can see what you\'ve muted.', 'content-control') ?></h2>
        <p class="hint">Hide listings you'd rather not see. They're left out of browsing, search, profiles, bundles and your alerts. This is private: nobody else can see what you've muted, and listers aren't told.</p>

        <label for="muted_words">Words to hide <span class="hint">one per line, or separated by commas. Up to <?= MUTED_WORDS_MAX ?></span></label>
        <textarea id="muted_words" name="muted_words" rows="4" aria-describedby="muted-words-help"><?= e(implode("\n", muted_words($user))) ?></textarea>
        <p class="hint" id="muted-words-help">A word also hides longer words that start with it, so “binder” hides “binders” too. Capital letters don't matter.</p>

        <fieldset class="muted-categories">
            <legend>Categories to hide</legend>
            <?php foreach (enabled_categories() as $cslug => $c): $wholeMuted = in_array($cslug, $mutedCategories, true); ?>
                <details <?= $wholeMuted || array_filter($mutedCategories, static fn (string $m): bool => str_starts_with($m, $cslug . '/')) ? 'open' : '' ?>>
                    <summary><?= e($c['name']) ?></summary>
                    <label class="check"><input type="checkbox" name="muted_categories[]" value="<?= e($cslug) ?>" <?= $wholeMuted ? 'checked' : '' ?>> <strong>All of <?= e($c['name']) ?></strong></label>
                    <?php foreach ($c['subs'] as $sslug => $s): $val = $cslug . '/' . $sslug; ?>
                        <label class="check"><input type="checkbox" name="muted_categories[]" value="<?= e($val) ?>" <?= in_array($val, $mutedCategories, true) ? 'checked' : '' ?>> <?= e($s['name']) ?></label>
                    <?php endforeach; ?>
                </details>
            <?php endforeach; ?>
        </fieldset>
        <p class="hint">If you open a hidden listing from a link, you'll be asked before it's shown.</p>
        <button type="submit" class="button">Save muted words and categories</button>
    </form>

    <section class="admin-panel" id="blocked-members">
        <h2>Blocked members <?= help_tip('Blocked members', 'You won\'t see each other\'s listings and can\'t message each other. They aren\'t told.', 'content-control') ?></h2>
        <?php if (!$blockedMembers): ?>
            <p class="hint">You haven’t blocked anyone.</p>
        <?php else: ?>
            <ul class="saved-list">
                <?php foreach ($blockedMembers as $blocked): ?>
                    <li>
                        <span><strong><?= e($blocked['display_name']) ?></strong> <span class="meta">@<?= e($blocked['username']) ?></span></span>
                        <form method="post" action="member-action" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="user_id" value="<?= (int) $blocked['id'] ?>">
                            <input type="hidden" name="return" value="<?= e(account_url('muted', 'blocked-members')) ?>">
                            <button class="button small ghost" name="action" value="unblock">Unblock</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($section === 'notifications'): ?>
    <section class="admin-panel" id="push-notifications">
        <h2>Browser and mobile notifications <?= help_tip('Push notifications', 'Alerts on this phone or computer, even when the site isn\'t open. Turn it on separately for each device you use.', 'notifications') ?></h2>
        <p class="hint">Push is managed separately from email preferences and sent only to devices you enable. It can appear on your lock screen; private message text is never included.</p>
        <p class="hint" id="push-status" role="status">
            <?php if ($pushSetupError !== ''): ?>
                <?= e($pushSetupError) ?>
            <?php else: ?>
                <?= $pushSubscriptionCount ?> <?= $pushSubscriptionCount === 1 ? 'device is' : 'devices are' ?> currently subscribed.
            <?php endif; ?>
        </p>
        <div id="push-settings" data-public-key="<?= e($pushPublicKey) ?>" data-can-deliver="<?= $pushSetupError === '' && push_delivery_ready() ? '1' : '0' ?>" data-csrf="<?= e(csrf_token()) ?>">
            <?php if (!push_delivery_ready()): ?><p class="hint">Push delivery is unavailable until the site administrator enables PHP URL streams.</p><?php endif; ?>
            <button type="button" class="button" id="push-enable" <?= $pushSetupError !== '' || !push_delivery_ready() ? 'disabled' : '' ?>>Enable push on this device</button>
            <button type="button" class="button ghost" id="push-disable" hidden>Turn off push on this device</button>
        </div>
            <p class="hint">On iPhone or iPad, add this site to your Home Screen and open it from there before enabling push. On Android, use Chrome, Firefox or Samsung Internet; in Brave, first turn on “Use Google services for push messaging” (Settings → Privacy and security). Phones without Google Play services need Firefox. You can turn push off here or in your browser settings.</p>
        <form method="post" class="push-choices">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="push_preferences">
            <fieldset>
                <legend>Which alerts do you want?</legend>
                <p class="hint">For every device you've turned push on for. Notices about your account and safety, such as approval or a message from the site team, always come through.</p>
                <?php $pushOff = push_muted_categories($user['push_muted'] ?? ''); ?>
                <?php foreach (PUSH_CATEGORIES as $key => $label): ?>
                    <?php if (($key === 'wanted' && !wanted_enabled())): ?>
                        <?php if (!in_array($key, $pushOff, true)): ?><input type="hidden" name="push_on[]" value="<?= e($key) ?>"><?php endif; ?>
                        <?php continue; ?>
                    <?php endif; ?>
                    <label class="check"><input type="checkbox" name="push_on[]" value="<?= e($key) ?>" <?= in_array($key, $pushOff, true) ? '' : 'checked' ?>> <?= e($label) ?></label>
                <?php endforeach; ?>
            </fieldset>
            <button type="submit" class="button small">Save push choices</button>
        </form>
    </section>

    <form method="post" class="admin-panel" id="email-notifications">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="email_preferences">
        <h2>Email notifications <?= help_tip('Email notifications', 'Choose which emails you get. Sign-in and security emails always come through.', 'notifications') ?></h2>
        <p class="hint">Choose which notification emails you want. They'll only be sent when email is set up and the site admin has enabled that notification.</p>
        <?php foreach ([
            'new_message' => 'Email me when I receive a new message',
            'account_approved' => 'Email me when an admin approves my account',
            'listing_submitted' => 'Email me when I submit a listing',
            'listing_approved' => 'Email me when an admin approves my listing',
            'search_digest' => 'Email me a weekly digest of saved-search matches and changes to my favourites',
            'listing_availability' => 'Email me availability reminders for my listings',
            'wanted' => 'Email me when someone offers something for my wanted posts, or a matching item is listed',
        ] as $type => $label): $key = 'email_notify_' . $type; ?>
            <?php if ($type === 'wanted' && !wanted_enabled()): ?>
                <?php if (!empty($user[$key])): ?><input type="hidden" name="<?= e($key) ?>" value="1"><?php endif; ?>
                <?php continue; ?>
            <?php endif; ?>
            <label class="check">
                <input type="checkbox" name="<?= e($key) ?>" value="1" <?= !empty($user[$key]) ? 'checked' : '' ?>>
                <span><?= e($label) ?><?= $type === 'listing_submitted' ? '<br><span class="hint">If your listing needs review, the email will say it is pending.</span>' : '' ?></span>
            </label>
        <?php endforeach; ?>
        <button type="submit" class="button">Save email preferences</button>
    </form>

    <?php if (quiet_hours_enabled()): $quietSet = !empty($user['quiet_from']) && !empty($user['quiet_until']); ?>
        <form method="post" class="admin-panel" id="quiet-hours">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="quiet_hours">
            <h2>Quiet hours <?= $quietSet ? '<span class="tag">' . e(quiet_hours_label((string) $user['quiet_from'], (string) $user['quiet_until'])) . '</span>' : '' ?></h2>
            <p class="hint">No push alerts or Discord messages between these times. Notifications still arrive here as usual, and when quiet hours end you get one alert saying how many came in. Emails aren't affected.</p>
            <label class="check"><input type="checkbox" name="quiet_on" value="1" <?= $quietSet ? 'checked' : '' ?>> Use quiet hours</label>
            <div class="quiet-times">
                <div>
                    <label for="quiet-from">From</label>
                    <select id="quiet-from" name="quiet_from"><?= quiet_time_options($quietSet ? (string) $user['quiet_from'] : '22:00') ?></select>
                </div>
                <div>
                    <label for="quiet-until">Until</label>
                    <select id="quiet-until" name="quiet_until"><?= quiet_time_options($quietSet ? (string) $user['quiet_until'] : '07:00') ?></select>
                </div>
            </div>
            <button type="submit" class="button small">Save</button>
        </form>
    <?php endif; ?>

    <?php if (wanted_enabled()): ?>
        <form method="post" class="admin-panel" id="help-alerts">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="help_alerts">
            <h2>Help requests</h2>
            <p class="hint">When someone asks for help with a skill, such as alterations or makeup, members who list that skill as a time-swap get a notification here, at most one a day.</p>
            <label class="check"><input type="checkbox" name="help_alerts" value="1" <?= !empty($user['help_alerts']) ? 'checked' : '' ?>> Tell me when someone asks for help with a skill I offer</label>
            <button type="submit" class="button small">Save</button>
        </form>
    <?php endif; ?>

    <?php if (function_exists('swap_matches_enabled') && swap_matches_enabled()): ?>
        <form method="post" class="admin-panel" id="swap-alerts">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="swap_match_alerts">
            <h2>Swap matches</h2>
            <p class="hint">When you have something to swap, we check about once a week for members who have something you're looking for and want something you have, and tell you about new ones. See them any time on <a href="swap-matches">Swap matches</a>.</p>
            <label class="check"><input type="checkbox" name="swap_match_alerts" value="1" <?= !isset($user['swap_match_alerts']) || !empty($user['swap_match_alerts']) ? 'checked' : '' ?>> Tell me about new swap matches</label>
            <button type="submit" class="button small">Save</button>
        </form>
    <?php endif; ?>

    <?php if (discord_dm_ready() && !empty($user['discord_id']) && !empty($user['discord_role_ok'])): ?>
        <section class="admin-panel" id="discord-messages">
            <h2>Discord notifications <span class="tag"><?= !empty($user['discord_dm']) ? 'On' : 'Off' ?></span> <?= help_tip('Discord notifications', 'Because your account is linked with Discord, our bot can send you your notifications as direct messages, such as new messages and offers.') ?></h2>
            <p class="hint">Sent as a direct message from our bot to <strong><?= e($user['discord_username']) ?></strong>, with a link back here. These choices are separate from push and email. Discreet mode applies here too.</p>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="discord_dm">
                <label class="check">
                    <input type="checkbox" name="discord_dm" value="1" <?= !empty($user['discord_dm']) ? 'checked' : '' ?>>
                    <span><strong>Send my notifications to Discord</strong></span>
                </label>
                <fieldset>
                    <legend>Which notifications?</legend>
                    <p class="hint">Notices about your account and safety, such as approval or a message from the site team, always come through while Discord is on.</p>
                    <?php $discordOff = push_muted_categories($user['discord_muted'] ?? ''); ?>
                    <?php foreach (PUSH_CATEGORIES as $key => $label): ?>
                        <?php if ($key === 'wanted' && !wanted_enabled()): ?>
                            <?php if (!in_array($key, $discordOff, true)): ?><input type="hidden" name="discord_on[]" value="<?= e($key) ?>"><?php endif; ?>
                            <?php continue; ?>
                        <?php endif; ?>
                        <label class="check"><input type="checkbox" name="discord_on[]" value="<?= e($key) ?>" <?= in_array($key, $discordOff, true) ? '' : 'checked' ?>> <?= e($label) ?></label>
                    <?php endforeach; ?>
                </fieldset>
                <button type="submit" class="button">Save Discord choices</button>
            </form>
            <?php if (!empty($user['discord_dm'])): ?>
                <form method="post" class="inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="discord_dm_test">
                    <button type="submit" class="button small ghost">Send me a test</button>
                </form>
                <p class="hint">Nothing arriving? In Discord, open our server's Privacy Settings and make sure “Direct Messages” is on.</p>
            <?php endif; ?>
        </section>
    <?php elseif (discord_dm_ready()): ?>
        <section class="admin-panel" id="discord-messages">
            <h2>Discord notifications</h2>
            <p class="hint"><?= empty($user['discord_id'])
                ? 'You can get your notifications as Discord direct messages once your account is linked with our Discord server.'
                : 'Your Discord account is linked, but it doesn\'t have the role we need in our Discord server, so we can\'t send you direct messages yet.' ?></p>
            <p><a class="button small ghost" href="<?= e(account_url('security', 'discord')) ?>"><?= empty($user['discord_id']) ? 'Link Discord' : 'See your Discord link' ?></a></p>
        </section>
    <?php endif; ?>

    <form method="post" class="admin-panel" id="discreet">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="discreet">
        <h2>Discreet mode <span class="tag"><?= !empty($user['discreet_mode']) ? 'On' : 'Off' ?></span> <?= help_tip('Discreet mode', 'Makes emails and alerts plain and neutral, with no site name or details, for if someone else might see your inbox or lock screen.', 'notifications') ?></h2>
        <p class="hint">For if someone else might see your inbox or phone's lock screen.</p>
        <label class="check">
            <input type="checkbox" name="discreet_mode" value="1" <?= !empty($user['discreet_mode']) ? 'checked' : '' ?>>
            <span><strong>Make emails and alerts plain and neutral</strong><br>
            <span class="hint">Emails come from "<?= e(discreet_sender_name()) ?>" with a subject like "You have a new update" and just a link, with no site name, item details or names. Phone and browser alerts just say "<?= e(DISCREET_PUSH_TITLE) ?>".</span></span>
        </label>
        <div class="flash flash-info">
            <strong>Good to know:</strong> links in emails still contain this site's web address, and your browser history will show pages you visit here.
            Using a private or incognito window helps, as does the <a href="rules#safety">quick exit</a>.
        </div>
        <button type="submit" class="button">Save</button>
    </form>
    <?php endif; ?>

    <?php if ($section === 'password'): ?>
    <form method="post" class="admin-panel" id="password" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="password">
        <h2>Password <?= help_tip('Password', 'Use at least 10 characters. Changing it signs you out on every other device.', 'password') ?></h2>

        <label for="pw_current">Current password</label>
        <input id="pw_current" name="current_password" type="password" autocomplete="current-password">
        <?= field_error($errors['password'], 'current_password') ?>

        <label for="new_password">New password <span class="hint">at least 10 characters</span></label>
        <input id="new_password" name="new_password" type="password" autocomplete="new-password">
        <?= field_error($errors['password'], 'new_password') ?>

        <label for="new_password_confirm">Confirm new password</label>
        <input id="new_password_confirm" name="new_password_confirm" type="password" autocomplete="new-password">
        <?= field_error($errors['password'], 'new_password_confirm') ?>

        <button type="submit" class="button">Change password</button>
    </form>
    <?php endif; ?>

    <?php if ($section === 'security'): ?>

    <?php
    $twofaOn = has_two_factor($user);
    $passkeys = user_passkeys($uid);
    $codesLeft = recovery_codes_left($uid);
    $showCodes = $_SESSION['show_recovery_codes'] ?? null;
    unset($_SESSION['show_recovery_codes']);
    /** A password box for confirming a two-factor change, with its error if this was the form that failed. */
    $confirmPassword = function (string $for) use ($errors): string {
        $err = ($errors['twofa']['for'] ?? '') === $for ? field_error($errors['twofa'], 'current_password') : '';
        return '<label class="sr-only" for="pw-' . e($for) . '">Current password</label>'
            . '<input id="pw-' . e($for) . '" name="current_password" type="password" autocomplete="current-password" placeholder="Current password" required>' . $err;
    };
    ?>
    <section class="admin-panel" id="two-factor">
        <h2>Two-factor sign-in <span class="tag"><?= $twofaOn ? 'On' : 'Off' ?></span> <?= help_tip('Two-factor sign-in', 'A second step after your password, from an authenticator app or a passkey, so your password alone isn\'t enough to get in.', 'security') ?></h2>
        <p class="hint">Add a second step after your password, so nobody can get in with your password alone. Use an authenticator app, a passkey, or both.</p>

        <?php if ($showCodes): ?>
            <div class="recovery-codes" role="alert">
                <h3>Save your recovery codes</h3>
                <p>If you lose your phone or passkey, each of these lets you sign in <strong>once</strong>. Keep them somewhere safe, such as a password manager or printed out. <strong>They won't be shown again.</strong></p>
                <ul class="code-list">
                    <?php foreach ($showCodes as $c): ?><li><code><?= e($c) ?></code></li><?php endforeach; ?>
                </ul>
                <?php // A text file of the codes, built into the link itself (nothing more is kept on the server). ?>
                <p class="recovery-codes-actions">
                    <a class="button small" href="<?= e(recovery_codes_download_url($user, $showCodes)) ?>" download="<?= e(recovery_codes_filename()) ?>">
                        <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg>Download backup codes</a>
                    <span class="hint">A text file to keep somewhere safe, such as a password manager or a USB stick. Don't leave it in your Downloads folder.</span>
                </p>
            </div>
        <?php endif; ?>

        <h3>Authenticator app</h3>
        <?php if (!empty($user['totp_secret'])): ?>
            <p>Set up. You'll be asked for a 6-digit code when you log in.</p>
            <form method="post" class="inline-confirm" action="<?= e(account_url('security', 'two-factor')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="remove_totp">
                <?= $confirmPassword('remove_totp') ?>
                <button type="submit" class="button small danger">Remove app</button>
            </form>
        <?php else: ?>
            <p>Use an app such as Google Authenticator or Microsoft Authenticator to get a code each time you log in.</p>
            <p><a class="button small" href="two-factor-setup">Set up an authenticator app</a></p>
        <?php endif; ?>

        <h3>Passkeys</h3>
        <p class="hint">Sign in with your fingerprint, face or device PIN, using Face ID, Touch ID, Windows Hello, Android or a security key. A passkey also lets you sign in without your password.</p>
        <?php if ($passkeys): ?>
            <ul class="passkey-list">
                <?php foreach ($passkeys as $pk): ?>
                    <li>
                        <div><?= passkey_icon() ?> <strong><?= e($pk['name']) ?></strong>
                            <span class="meta">added <?= e(nice_date($pk['created_at'])) ?><?= $pk['last_used_at'] ? ', last used ' . e(nice_date($pk['last_used_at'])) : ', not used yet' ?></span></div>
                        <form method="post" class="inline-confirm" action="<?= e(account_url('security', 'two-factor')) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="remove_passkey">
                            <input type="hidden" name="passkey_id" value="<?= (int) $pk['id'] ?>">
                            <?= $confirmPassword('remove_passkey' . (int) $pk['id']) ?>
                            <button type="submit" class="button small danger">Remove</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if (passkeys_available()): ?>
            <div class="passkey-add" id="passkey-add" data-csrf="<?= e(csrf_token()) ?>" hidden>
                <label for="passkey-name">Name this passkey <span class="hint">so you can tell them apart, e.g. "My phone"</span></label>
                <input id="passkey-name" maxlength="60" placeholder="My phone">
                <div class="code-form">
                    <label class="sr-only" for="passkey-password">Current password</label>
                    <input id="passkey-password" type="password" autocomplete="current-password" placeholder="Current password" required>
                    <button type="button" class="button small" id="passkey-add-go"><?= passkey_icon() ?> Add a passkey</button>
                </div>
                <p class="field-error" id="passkey-add-error" role="alert" hidden></p>
            </div>
            <p class="hint" id="passkey-unsupported" hidden>This browser doesn't support passkeys.</p>
        <?php else: ?>
            <p class="hint">Passkeys need the site to be on HTTPS.</p>
        <?php endif; ?>

        <?php if ($twofaOn): ?>
            <h3>Recovery codes</h3>
            <p><?= $codesLeft ?> of <?= RECOVERY_CODE_COUNT ?> unused.<?= $codesLeft <= 3 ? ' <strong>Make new ones soon.</strong>' : '' ?></p>
            <form method="post" class="inline-confirm" action="<?= e(account_url('security', 'two-factor')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="new_codes">
                <?= $confirmPassword('new_codes') ?>
                <button type="submit" class="button small ghost">Make new recovery codes</button>
            </form>
        <?php endif; ?>
    </section>

    <?php $devices = device_sessions_for($uid); ?>
    <section class="admin-panel" id="devices" aria-labelledby="devices-title">
        <h2 id="devices-title">Signed-in devices <?= help_tip('Signed-in devices', 'Where your account is signed in now. Sign out any device you don\'t recognise or have finished using.', 'security') ?></h2>
        <p>Where your account is signed in right now. Don't recognise one, or left it signed in on a shared device? Sign it out here.</p>
        <?php if ($devices): ?>
            <ul class="saved-list device-list">
                <?php foreach ($devices as $device): ?>
                    <li>
                        <span>
                            <strong><?= e($device['label']) ?></strong>
                            <?php if ($device['current']): ?><span class="tag">This device</span><?php endif; ?>
                            <br><span class="meta">Signed in <?= e(nice_date($device['created_at'])) ?> · last used <?= $device['current'] ? 'now' : e(nice_date($device['last_seen_at'])) ?></span>
                        </span>
                        <?php if (!$device['current']): ?>
                            <form method="post" class="inline" data-confirm="Sign out of <?= e($device['label']) ?>?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="signout_device">
                                <input type="hidden" name="session_id" value="<?= (int) $device['id'] ?>">
                                <button type="submit" class="button small ghost">Sign out<span class="sr-only"> of <?= e($device['label']) ?></span></button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <p class="hint">Names like “Firefox on Android” are a rough guess from the browser. We don't keep your IP address or location. Devices drop off the list once their sign-in ends on its own.</p>

        <form method="post" id="signout-others" data-confirm="Sign out on every other phone, tablet and computer?">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="signout_others">
            <h3>Sign out everywhere else</h3>
            <p>Think someone else has been using your account? This signs you out on every other phone, tablet and computer straight away, including any not shown above. You'll stay signed in here.</p>
            <p class="hint">Links we've already emailed you to sign in or reset your password will stop working too. If someone might know your password, <a href="<?= e(account_url('password')) ?>">change it</a> as well.</p>
            <button type="submit" class="button ghost">Sign out everywhere else</button>
        </form>
    </section>

    <?php if (discord_verify_ready() || !empty($user['discord_id'])): ?>
        <section class="admin-panel" id="discord" aria-labelledby="discord-title">
            <h2 id="discord-title">Discord <?php if (!empty($user['discord_id'])): ?><span class="tag"><?= $user['discord_role_ok'] ? 'Verified' : 'Linked' ?></span><?php endif; ?> <?= help_tip('Discord', 'Links your account to our Discord server. We keep only your Discord username and ID, never your Discord login.', 'discord-verification') ?></h2>
            <?php if (!empty($user['discord_id'])): ?>
                <p>Linked to Discord as <strong><?= e($user['discord_username']) ?></strong>.
                    <?= $user['discord_role_ok'] ? 'It has the role we need in our Discord server.' : 'It doesn\'t have the role we need in our Discord server right now.' ?></p>
                <?php if (!empty($user['approved_by_discord'])): ?>
                    <p class="hint">Your account was approved because of your Discord role<?= discord_recheck_ready() ? ', which we check each day. If it goes, your account waits for approval again' : '' ?>.</p>
                <?php endif; ?>
                <?php if (discord_verify_ready()): ?><p><a class="button small ghost" href="<?= e(discord_start_url()) ?>">Check again</a></p><?php endif; ?>
                <form method="post" action="discord-verify" class="inline"
                      data-confirm="<?= !empty($user['approved_by_discord']) ? 'Unlink Discord? Your account was approved because of it, so it will wait for approval again.' : 'Unlink your Discord account?' ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="unlink">
                    <button type="submit" class="button small ghost">Unlink Discord</button>
                </form>
            <?php else: ?>
                <p>Link your account to our Discord server to show you're part of the community.</p>
                <p><a class="button small ghost" href="<?= e(discord_start_url()) ?>">Verify with Discord</a></p>
            <?php endif; ?>
            <p class="hint">We keep only your Discord username and ID, never your Discord login, and only admins see them.</p>
        </section>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($section === 'privacy'): // Privacy & Data: what others see, a copy of everything, or deleting the account ?>
    <form method="post" class="admin-panel" id="privacy-choices">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="privacy">
        <h2>What other members see <?= help_tip('What other members see', 'Choose what is shown on your profile and in conversations. Your area, last seen and “Seen” are off unless you switch them on; badges can be hidden.', 'profile') ?></h2>
        <label class="check">
            <input type="checkbox" name="profile_area_visible" value="1" <?= $profile['profile_area_visible'] ? 'checked' : '' ?>>
            Show my general area on my profile
        </label>
        <p class="hint">This uses the general area on your <a href="account">Profile</a>, never your precise location. It is hidden unless you opt in.</p>
        <label class="check">
            <input type="checkbox" name="show_last_seen" value="1" <?= $profile['show_last_seen'] ? 'checked' : '' ?>>
            Show my last seen time to signed-in members
        </label>
        <p class="hint">This also shows roughly how quickly you usually reply, such as “Usually replies within a few hours”, once you've replied to a few messages (no exact times are shown), and lets people you're talking to see when you're typing.</p>
        <?php if (feature_on('read_receipts')): ?>
        <label class="check">
            <input type="checkbox" name="read_receipts" value="1" <?= $profile['read_receipts'] ? 'checked' : '' ?>>
            Show “Seen” on messages
        </label>
        <p class="hint">Off unless you switch it on. When both you and the person you're talking to have it on, you each see “Seen” under your latest message once the other has read it. If either of you has it off, neither sees it.</p>
        <?php else: ?><input type="hidden" name="read_receipts" value="<?= $profile['read_receipts'] ? '1' : '' ?>"><?php endif; ?>
        <?php if (swap_matches_enabled()): ?>
        <label class="check">
            <input type="checkbox" name="swap_match_searches" value="1" <?= $profile['swap_match_searches'] ? 'checked' : '' ?>>
            Let my saved searches suggest swaps
        </label>
        <p class="hint">Off unless you switch it on. When it's on, a member whose swap listing matches one of your saved searches may see you as a <a href="swap-matches">swap match</a>, if you also have something they're looking for. They're told you're “looking for something like this”, never what your search is. Your wanted posts are public, so they always count.</p>
        <?php endif; ?>

        <?php if (feature_on('badges')): $earnedBadges = array_diff_key(badge_rules(badge_facts($user)), array_flip(site_disabled_badges())); $hiddenNow = hidden_badges($user); ?>
        <fieldset class="badge-settings">
            <legend>Badges on your profile <?= help_tip('Badges', 'Small icons by your name, earned from things like good swaps, keeping meet-ups and giving things away. They\'re never taken away publicly, and you can hide any of them.') ?></legend>
            <?php if (!$earnedBadges): ?>
                <p class="hint">You haven't earned any yet. They come from things like good swaps, keeping your meet-ups, giving things away and describing your photos.</p>
            <?php else: ?>
                <input type="hidden" name="badge_keys" value="<?= e(implode(',', array_keys($earnedBadges))) ?>">
                <?php foreach ($earnedBadges as $key => [$name, $text]): ?>
                    <label class="check badge-choice">
                        <input type="checkbox" name="show_badges[]" value="<?= e($key) ?>" <?= in_array($key, $hiddenNow, true) ? '' : 'checked' ?>>
                        <span class="pbadge pbadge-<?= e(PROFILE_BADGES[$key][1]) ?>" aria-hidden="true"><span class="pbadge-icon"><?= PROFILE_BADGES[$key][0] ?></span></span>
                        <span><strong><?= e($name) ?></strong> <span class="hint"><?= e($text) ?></span></span>
                    </label>
                <?php endforeach; ?>
            <?php endif; ?>
            <label class="check"><input type="checkbox" name="hide_all_badges" value="1" <?= in_array('all', $hiddenNow, true) ? 'checked' : '' ?>> Hide all my badges, including ones I earn later</label>
        </fieldset>
        <?php endif; ?>

        <button type="submit" class="button">Save privacy choices</button>
    </form>

    <form method="post" action="download-data" class="admin-panel" id="download">
        <?= csrf_field() ?>
        <h2>Download my data <?= help_tip('Download my data', 'A ZIP file of everything we hold about you, readable on any computer. Other members appear by display name only.', 'your-data') ?></h2>
        <p>Get a copy of everything we hold about you: your account and preferences, listings and photos, wanted posts, messages, meet-up plans, saved searches and more. It comes as a ZIP file you can open on any computer.</p>
        <p class="hint">Other members appear by display name only. Security details like your password are never included.</p>
        <div class="inline-confirm">
            <label class="sr-only" for="download_password">Current password</label>
            <input id="download_password" name="current_password" type="password" autocomplete="current-password" placeholder="Current password" required>
            <button type="submit" class="button small">Download my data</button>
        </div>
    </form>

    <form method="post" class="admin-panel danger-zone" id="delete" novalidate
          data-confirm="Delete your account for good? This can't be undone.">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <h2>Delete your account <?= help_tip('Delete your account', 'Removes your account, listings, photos and messages for good. It can\'t be undone.', 'your-data') ?></h2>
        <p>This permanently deletes your account, <strong>all your listings and photos</strong>, and <strong>all your messages</strong>. It can't be undone.</p>
        <?php if ($isLastAdmin): ?>
            <p class="field-error">You're the only admin. Make someone else an admin in the Members tab before deleting your account.</p>
        <?php else: ?>
            <label for="confirm_username">Type your username (<?= e($user['username']) ?>) to confirm</label>
            <input id="confirm_username" name="confirm_username" maxlength="30" autocomplete="off">
            <?= field_error($errors['delete'], 'confirm_username') ?>

            <label for="delete_password">Current password</label>
            <input id="delete_password" name="current_password" type="password" autocomplete="current-password">
            <?= field_error($errors['delete'], 'current_password') ?>

            <button type="submit" class="button danger">Delete my account</button>
        <?php endif; ?>
    </form>
    <?php endif; ?>
</section>
<?php render_footer();
