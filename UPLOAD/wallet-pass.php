<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Your profile card for a phone wallet: ?wallet=apple downloads a signed .pkpass for Apple
 * Wallet; ?wallet=google goes to Google's "Save to Google Wallet" page. Only your own card,
 * and only once an admin has set up that wallet (Settings → Wallet passes).
 */
$user = require_login();
$wallet = (string) ($_GET['wallet'] ?? '');
$back = 'member?id=' . (int) $user['id'];
$pass = wallet_profile_pass($user);

if (!is_approved($user)) { // the card opens a profile, which only shows once you're approved
    flash('error', 'Your wallet card will be ready once your account is approved.');
    redirect($back);
}

try {
    if ($wallet === 'apple' && wallet_apple_ready()) {
        $pkpass = wallet_apple_pkpass($pass, wallet_apple_settings());
        header('Content-Type: application/vnd.apple.pkpass');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9-]+/', '-', site_name()) . '-profile.pkpass"');
        header('Content-Length: ' . strlen($pkpass));
        header('Cache-Control: no-store');
        echo $pkpass;
        exit;
    }
    if ($wallet === 'google' && wallet_google_ready()) {
        $parts = parse_url(site_url());
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        header('Cache-Control: no-store');
        redirect(wallet_google_save_url($pass, wallet_google_settings(), $origin));
    }
} catch (Throwable $ex) {
    error_log('Euphoria Exchange: wallet pass failed: ' . $ex->getMessage());
    flash('error', 'Sorry, your wallet card couldn\'t be made right now. Please try again later.');
    redirect($back);
}
flash('error', 'Wallet cards aren\'t available on this site.');
redirect($back);
