<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * JSON endpoint used by js/app.js for passkeys:
 *   register-options / register        add a passkey to your account (logged in, needs the password)
 *   second-step-options / second-step  use a passkey after your password
 *   sign-in-options / sign-in          sign in with a passkey alone
 *   reauth-options / reauth            an admin confirming it's them before a sensitive change
 * Every request is a POST with the CSRF token.
 */

if (!is_post()) {
    json_response(['error' => 'Method not allowed'], 405);
}
verify_csrf_json();
if (!passkeys_available()) {
    json_response(['error' => 'Passkeys need the site to be on HTTPS. Check the site address in admin → Email.'], 400);
}

$action = input($_POST, 'action', 30);
$credential = json_decode((string) ($_POST['credential'] ?? ''), true);
$credential = is_array($credential) ? $credential : [];

try {
    switch ($action) {
        /* --- Adding a passkey (account page) --- */
        case 'register-options':
            $user = current_user();
            if (!$user || !is_approved($user)) {
                json_response(['error' => 'Please log in first.'], 403);
            }
            // Adding a passkey gives a way in without the password, so it needs the password.
            // The challenge made here is single-use and tied to this account, so 'register'
            // below only works after this check.
            $problem = current_password_problem($user, is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '');
            if ($problem !== '') {
                json_response(['error' => $problem], 403);
            }
            json_response(passkey_registration_options($user));

        case 'register':
            $user = current_user();
            if (!$user || !is_approved($user)) {
                json_response(['error' => 'Please log in first.'], 403);
            }
            $hadTwoFactor = has_two_factor($user);
            passkey_register($user, $credential, input($_POST, 'name', 60));
            if (!$hadTwoFactor && recovery_codes_left((int) $user['id']) === 0) {
                $_SESSION['show_recovery_codes'] = new_recovery_codes((int) $user['id']);
            }
            security_email($user, 'A passkey was added to your account.');
            flash('success', 'Passkey added. You can now use it to sign in.');
            json_response(['ok' => true, 'redirect' => 'account?section=security#two-factor']);

        /* --- Second step after a password --- */
        case 'second-step-options':
            $user = pending_two_factor_user();
            if (!$user) {
                json_response(['error' => 'Please start again by entering your password.', 'redirect' => 'login'], 403);
            }
            json_response(passkey_login_options($user));

        case 'second-step':
            $user = pending_two_factor_user();
            if (!$user) {
                json_response(['error' => 'Please start again by entering your password.', 'redirect' => 'login'], 403);
            }
            if (too_many_login_attempts((int) $user['id'])) {
                json_response(['error' => 'Too many failed attempts. Please wait a few minutes and try again.'], 429);
            }
            try {
                $verified = passkey_verify_login($credential, 'second-step');
            } catch (RuntimeException $ex) {
                record_failed_login((int) $user['id']);
                $_SESSION['twofa']['tries'] = (int) ($_SESSION['twofa']['tries'] ?? 0) + 1;
                throw $ex;
            }
            json_response(['ok' => true, 'redirect' => complete_login($verified, (string) $_SESSION['twofa']['next'])]);

        /* --- An admin confirming it's them (instead of retyping the password) --- */
        case 'reauth-options':
            $user = current_user();
            if (!$user || !is_approved($user) || empty($user['is_admin'])) {
                json_response(['error' => 'Only admins confirm changes this way.'], 403);
            }
            if (too_many_login_attempts((int) $user['id'])) {
                json_response(['error' => 'Too many failed attempts. Please wait a few minutes and try again.'], 429);
            }
            json_response(passkey_login_options($user, 'reauth'));

        case 'reauth':
            $user = current_user();
            if (!$user || !is_approved($user) || empty($user['is_admin'])) {
                json_response(['error' => 'Only admins confirm changes this way.'], 403);
            }
            if (too_many_login_attempts((int) $user['id'])) {
                json_response(['error' => 'Too many failed attempts. Please wait a few minutes and try again.'], 429);
            }
            try {
                $verified = passkey_verify_login($credential, 'reauth');
            } catch (RuntimeException $ex) {
                record_failed_login((int) $user['id']);
                throw $ex;
            }
            if ((int) $verified['id'] !== (int) $user['id']) {
                json_response(['error' => 'That passkey belongs to a different account.'], 403);
            }
            admin_mark_confirmed($user);
            json_response(['ok' => true, 'minutes' => ADMIN_REAUTH_MINUTES]);

        /* --- Signing in with a passkey alone --- */
        case 'sign-in-options':
            if (too_many_login_attempts()) {
                json_response(['error' => 'Too many failed attempts. Please wait a few minutes and try again.'], 429);
            }
            json_response(passkey_login_options(null));

        case 'sign-in':
            if (too_many_login_attempts()) {
                json_response(['error' => 'Too many failed attempts. Please wait a few minutes and try again.'], 429);
            }
            try {
                $user = passkey_verify_login($credential, 'sign-in');
            } catch (RuntimeException $ex) {
                record_failed_login();
                throw $ex;
            }
            if ($user['is_banned']) {
                json_response(['error' => 'This account has been suspended. If you think this is a mistake, contact the site admins.'], 403);
            }
            json_response(['ok' => true, 'redirect' => complete_login($user, input($_POST, 'next', 500))]);
    }
    json_response(['error' => 'Unknown action'], 400);
} catch (RuntimeException $ex) {
    json_response(['error' => $ex->getMessage()], 400);
}
