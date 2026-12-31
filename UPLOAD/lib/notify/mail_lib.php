<?php
declare(strict_types=1);

/*
 * Sending email through an SMTP server (set up in admin → Email), and
 * email verification, sign-in and password-reset links.
 *
 * Two ways to send, chosen in admin → Email:
 *   - SMTP: the built-in client (no extra libraries). It supports STARTTLS (usually
 *     port 587), SSL/TLS (usually port 465) or no encryption, with AUTH LOGIN.
 *   - PHP mail(): hands messages to the server's own mail system (sendmail). Simplest
 *     on shared hosting where the host has set that up; no server details needed.
 * Messages are plain text, UTF-8, and built the same way for both.
 */

const MAIL_TRANSPORTS = [
    'smtp'    => 'SMTP server (recommended)',
    'phpmail' => 'PHP mail(): the web server\'s own mail system',
];

const SMTP_SECURITY = [
    'tls'  => 'STARTTLS (usually port 587)',
    'ssl'  => 'SSL/TLS (usually port 465)',
    'none' => 'None (not recommended)',
];

const VERIFY_LINK_HOURS = 48;
const MAGIC_LINK_MINUTES = 15;
const PASSWORD_RESET_MINUTES = 30;

const EMAIL_NOTIFICATION_TYPES = [
    'new_message'       => 'Email a member when they receive a new message',
    'account_approved'  => 'Email a member when an admin approves their account',
    'listing_submitted' => 'Email a lister when a listing is submitted',
    'listing_approved'  => 'Email a lister when an admin approves their listing',
    'search_digest'     => 'Send members a weekly digest of new listings matching saved searches',
    'listing_availability' => 'Email listers to confirm or renew their listings',
    'wanted'            => 'Email members about offers and new matching listings for their wanted posts',
];

function smtp_settings(): array
{
    return [
        'enabled'    => setting('smtp_enabled') === '1',
        'transport'  => setting('mail_transport') === 'phpmail' ? 'phpmail' : 'smtp',
        'host'       => setting('smtp_host') ?? '',
        'port'       => (int) (setting('smtp_port') ?: 587),
        'security'   => setting('smtp_security') ?: 'tls',
        'username'   => setting('smtp_username') ?? '',
        'password'   => setting('smtp_password') ?? '',
        'from_email' => setting('smtp_from_email') ?? '',
        'from_name'  => setting('smtp_from_name') ?: site_name(),
    ];
}

/** True when email is switched on and has the minimum settings to send. */
function mail_enabled(): bool
{
    $s = smtp_settings();
    if (!$s['enabled'] || $s['from_email'] === '') {
        return false;
    }
    // With PHP mail(), there's no server to fill in, but the host must not have disabled mail().
    return $s['transport'] === 'phpmail' ? function_exists('mail') : $s['host'] !== '';
}

/** New members must confirm their email before taking part (only when email works). */
function email_verification_required(): bool
{
    return mail_enabled() && setting('require_email_verification') !== '0';
}

/** Notification switches default on until an admin explicitly turns one off. */
function email_notification_enabled(string $type, ?array $user = null): bool
{
    if (!array_key_exists($type, EMAIL_NOTIFICATION_TYPES)) {
        throw new InvalidArgumentException('Unknown email notification type.');
    }
    $key = 'email_notify_' . $type;
    return setting($key) !== '0' && ($user === null || !empty($user[$key]));
}

function is_email_verified(array $user): bool
{
    return !empty($user['email_verified_at']);
}

/** Returns a validated canonical base URL, never one derived from request headers. */
function site_url_base(?string $savedBase, ?string $configuredBase): string
{
    foreach ([$savedBase, $configuredBase] as $base) {
        $base = trim((string) $base);
        $parts = $base !== '' ? parse_url($base) : false;
        if ($parts !== false && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment'])) {
            return rtrim($base, '/') . '/';
        }
    }
    return 'https://localhost/';
}

/**
 * The site's canonical web address with a trailing slash, for links in emails.
 * Configure this in admin → Email or in config.php; request headers are not trusted.
 */
function site_url(string $path = ''): string
{
    $base = site_url_base(setting('site_url'), (string) config('site_url'));
    return $base . ltrim($path, '/');
}

/**
 * Sends a plain-text email. Returns true on success; failures are written to
 * error.log (never shown to visitors) and return false.
 */
function send_email(string $to, string $subject, string $body): bool
{
    if (!mail_enabled()) {
        return false;
    }
    // While cron is running, notifications go to the outbox and are sent in the background.
    if (function_exists('should_queue') && should_queue()) {
        return queue_job('email', ['to' => $to, 'subject' => $subject, 'body' => $body]);
    }
    return deliver_email_now($to, $subject, $body);
}

/**
 * Sends an email immediately, even when cron is running. Used for sign-in links
 * (verification, magic links, password resets) that someone is waiting for.
 */
function deliver_email_now(string $to, string $subject, string $body): bool
{
    if (!mail_enabled()) {
        return false;
    }
    try {
        // Discreet mode (neutral sender, subject and body) is applied here, at sending time.
        [$cfg, $subject, $body] = function_exists('prepare_email') ? prepare_email($to, $subject, $body) : [smtp_settings(), $subject, $body];
        send_with_transport($cfg, $to, $subject, $body);
        return true;
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: email to ' . mask_email($to) . ' failed: ' . $ex->getMessage());
        return false;
    }
}

/** Sends with the chosen method (SMTP or PHP mail()). Throws RuntimeException with a readable message if it fails. */
function send_with_transport(array $cfg, string $to, string $subject, string $body): void
{
    if (($cfg['transport'] ?? 'smtp') === 'phpmail') {
        php_mail_send($cfg, $to, $subject, $body);
    } else {
        smtp_send($cfg, $to, $subject, $body);
    }
}

/**
 * The headers and encoded body shared by both sending methods. Names and subjects are
 * UTF-8 encoded words with line breaks removed, so nothing typed can add a header.
 * Returns ['subject' => encoded subject, 'headers' => [...], 'body' => base64 body].
 * The SMTP client adds Date, To and Subject itself; PHP mail() adds To and Subject.
 */
function email_message_parts(array $cfg, string $subject, string $body): array
{
    $encode = static fn (string $s): string => '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], ' ', $s)) . '?=';
    $domain = substr(strrchr($cfg['from_email'], '@') ?: '@localhost', 1);
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    return [
        'subject' => $encode($subject),
        'headers' => [
            'From: ' . $encode($cfg['from_name']) . ' <' . $cfg['from_email'] . '>',
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Auto-Submitted: auto-generated',
        ],
        'body' => rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", $body)), 76, "\r\n")),
    ];
}

/** Sends through PHP's mail(). Throws RuntimeException with a readable message if it fails. */
function php_mail_send(array $cfg, string $to, string $subject, string $body): void
{
    if (!function_exists('mail')) {
        throw new RuntimeException('PHP\'s mail() function is switched off on this server. Use an SMTP server instead.');
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Invalid recipient address.');
    }
    if (!filter_var($cfg['from_email'], FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('The "from" email address isn\'t valid.');
    }
    $message = email_message_parts($cfg, $subject, $body);
    $headers = implode("\r\n", $message['headers']);
    // Set the envelope sender (-f) so bounces go to the "from" address. It's passed to the
    // sendmail command line, so only plain addresses are used; anything unusual is left out.
    $sent = preg_match('/^[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+$/', $cfg['from_email'])
        ? @mail($to, $message['subject'], $message['body'], $headers, '-f' . $cfg['from_email'])
        : @mail($to, $message['subject'], $message['body'], $headers);
    if (!$sent) {
        $error = error_get_last()['message'] ?? '';
        throw new RuntimeException('PHP\'s mail() couldn\'t hand the message to the server\'s mail system'
            . ($error !== '' ? ' (' . $error . ')' : '') . '. Check with your host that sending mail from PHP is allowed, or use an SMTP server.');
    }
}

/** Sends through an SMTP server. Throws RuntimeException with a readable message if sending fails. */
function smtp_send(array $cfg, string $to, string $subject, string $body): void
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Invalid recipient address.');
    }
    if (!filter_var($cfg['from_email'], FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('The "from" email address isn\'t valid.');
    }
    $host = $cfg['host'];
    $port = (int) $cfg['port'];
    $security = $cfg['security'];

    $context = stream_context_create(['ssl' => [
        'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true,
    ]]);
    $remote = ($security === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
    if ($fp === false) {
        throw new RuntimeException("Couldn't connect to {$host}:{$port} ({$errstr}). Check the server name, port and security setting.");
    }
    stream_set_timeout($fp, 20);

    // Reads one (possibly multi-line) SMTP reply.
    $read = function () use ($fp): array {
        $data = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        if ($data === '') {
            throw new RuntimeException('The mail server stopped responding.');
        }
        return [(int) substr($data, 0, 3), trim($data)];
    };
    // Sends a command and checks the reply code. $label hides secrets in error messages.
    $cmd = function (string $command, array $expect, ?string $label = null) use ($fp, $read): string {
        if ($command !== '') {
            fwrite($fp, $command . "\r\n");
        }
        [$code, $reply] = $read();
        if (!in_array($code, $expect, true)) {
            $what = $label ?? ($command === '' ? 'connecting' : strtok($command, ' '));
            throw new RuntimeException("The mail server refused {$what}: {$reply}");
        }
        return $reply;
    };

    try {
        $helo = parse_url(site_url(), PHP_URL_HOST) ?: 'localhost';
        $cmd('', [220]);
        $cmd("EHLO {$helo}", [250]);
        if ($security === 'tls') {
            $cmd('STARTTLS', [220]);
            $crypto = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
                | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0);
            if (!@stream_socket_enable_crypto($fp, true, $crypto)) {
                throw new RuntimeException('Couldn\'t start a secure connection (STARTTLS). Try the SSL/TLS option on port 465.');
            }
            $cmd("EHLO {$helo}", [250]);
        }
        if ($cfg['username'] !== '') {
            $cmd('AUTH LOGIN', [334], 'login');
            $cmd(base64_encode($cfg['username']), [334], 'the username');
            $cmd(base64_encode($cfg['password']), [235], 'the username or password');
        }
        $cmd('MAIL FROM:<' . $cfg['from_email'] . '>', [250], 'the "from" address');
        $cmd('RCPT TO:<' . $to . '>', [250, 251], 'the recipient address');
        $cmd('DATA', [354]);

        $parts = email_message_parts($cfg, $subject, $body);
        $headers = ['Date: ' . date(DATE_RFC2822), 'To: <' . $to . '>', 'Subject: ' . $parts['subject'], ...$parts['headers']];
        $message = implode("\r\n", $headers) . "\r\n\r\n" . $parts['body'];
        fwrite($fp, $message . "\r\n.\r\n");
        [$code, $reply] = $read();
        if ($code !== 250) {
            throw new RuntimeException("The mail server didn't accept the message: {$reply}");
        }
        try {
            $cmd('QUIT', [221]);
        } catch (RuntimeException) {
            // The message was accepted; a messy goodbye doesn't matter.
        }
    } finally {
        fclose($fp);
    }
}

/* ---------- Email verification ---------- */

/** Creates a new "confirm your email" link for a member and emails it. Returns true if sent. */
function send_verification_email(array $user): bool
{
    if (!mail_enabled()) {
        return false;
    }
    $token = bin2hex(random_bytes(32));
    db()->prepare("DELETE FROM email_tokens WHERE user_id = ? AND purpose = 'verify'")->execute([$user['id']]);
    db()->prepare(
        "INSERT INTO email_tokens (user_id, purpose, token_hash, expires_at)
         VALUES (?, 'verify', ?, UTC_TIMESTAMP() + INTERVAL " . VERIFY_LINK_HOURS . ' HOUR)'
    )->execute([$user['id'], hash('sha256', $token)]);

    $site = site_name();
    $link = site_url('verify?token=' . $token);
    $body = "Hi {$user['display_name']},\n\n"
        . "Thanks for joining {$site}! Please confirm your email address by opening this link:\n\n"
        . "{$link}\n\n"
        . 'The link works for ' . VERIFY_LINK_HOURS . " hours. If it runs out, log in and ask for a new one.\n\n"
        . "If you didn't sign up, you can ignore this email.\n\n"
        . "{$site}\n";
    return deliver_email_now($user['email'], "Confirm your email for {$site}", $body);
}

/** Seconds until this member may ask for another verification email (0 = now). */
function verification_resend_wait(int $userId): int
{
    $stmt = db()->prepare(
        "SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), MAX(created_at) + INTERVAL 2 MINUTE)
         FROM email_tokens WHERE user_id = ? AND purpose = 'verify'"
    );
    $stmt->execute([$userId]);
    return max(0, (int) $stmt->fetchColumn());
}

/** Marks the member with this token as verified. Returns the member, or null if the link is invalid or expired. */
function use_verification_token(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $stmt = db()->prepare(
        "SELECT u.* FROM email_tokens t JOIN users u ON u.id = t.user_id
         WHERE t.token_hash = ? AND t.purpose = 'verify' AND t.expires_at > UTC_TIMESTAMP()"
    );
    $stmt->execute([hash('sha256', $token)]);
    $user = $stmt->fetch();
    if (!$user) {
        return null;
    }
    db()->prepare('UPDATE users SET email_verified_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$user['id']]);
    db()->prepare("DELETE FROM email_tokens WHERE user_id = ? AND purpose = 'verify'")->execute([$user['id']]);
    return $user;
}

/** Creates and emails a short-lived sign-in link. */
function send_magic_link_email(array $user, string $next): bool
{
    if (!mail_enabled()) {
        return false;
    }
    $token = bin2hex(random_bytes(32));
    db()->prepare("DELETE FROM email_tokens WHERE user_id = ? AND purpose = 'magic'")->execute([$user['id']]);
    db()->prepare(
        "INSERT INTO email_tokens (user_id, purpose, token_hash, expires_at)
         VALUES (?, 'magic', ?, UTC_TIMESTAMP() + INTERVAL " . MAGIC_LINK_MINUTES . ' MINUTE)'
    )->execute([$user['id'], hash('sha256', $token)]);

    $site = site_name();
    $next = safe_next($next);
    $link = site_url('magic-link?token=' . rawurlencode($token) . '&next=' . rawurlencode($next));
    $body = "Hi {$user['display_name']},\n\n"
        . "Use this link to sign in to {$site}:\n\n{$link}\n\n"
        . 'The link expires in ' . MAGIC_LINK_MINUTES . " minutes and can only be used once. "
        . "If you didn't request it, you can ignore this email.\n\n{$site}\n";
    $sent = deliver_email_now($user['email'], "Your sign-in link for {$site}", $body);
    if (!$sent) {
        db()->prepare("DELETE FROM email_tokens WHERE user_id = ? AND purpose = 'magic' AND token_hash = ?")
            ->execute([$user['id'], hash('sha256', $token)]);
    }
    return $sent;
}

/** Seconds until this member may request another sign-in link (0 = now). */
function magic_link_resend_wait(int $userId): int
{
    $stmt = db()->prepare(
        "SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), MAX(created_at) + INTERVAL 1 MINUTE)
         FROM email_tokens WHERE user_id = ? AND purpose = 'magic'"
    );
    $stmt->execute([$userId]);
    return max(0, (int) $stmt->fetchColumn());
}

/** Checks a sign-in link without consuming it (email scanners may visit GET links). */
function magic_link_token_valid(string $token): bool
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return false;
    }
    $stmt = db()->prepare(
        "SELECT 1 FROM email_tokens
         WHERE token_hash = ? AND purpose = 'magic' AND expires_at > UTC_TIMESTAMP()"
    );
    $stmt->execute([hash('sha256', $token)]);
    return (bool) $stmt->fetchColumn();
}

/** Consumes a sign-in token once, verifies the email, and returns the member. */
function use_magic_link_token(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "SELECT u.*, t.id AS token_id FROM email_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = ? AND t.purpose = 'magic' AND t.expires_at > UTC_TIMESTAMP()
             FOR UPDATE"
        );
        $stmt->execute([hash('sha256', $token)]);
        $user = $stmt->fetch();
        if (!$user) {
            $pdo->rollBack();
            return null;
        }

        $delete = $pdo->prepare("DELETE FROM email_tokens WHERE id = ? AND purpose = 'magic'");
        $delete->execute([$user['token_id']]);
        if ($delete->rowCount() !== 1) {
            $pdo->rollBack();
            return null;
        }
        $pdo->prepare('UPDATE users SET email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP()) WHERE id = ?')
            ->execute([$user['id']]);
        $user['email_verified_at'] ??= gmdate('Y-m-d H:i:s');
        unset($user['token_id']);
        $pdo->commit();
        return $user;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
}

/** Cancels any password-reset and sign-in links already emailed to this member. */
function delete_sign_in_tokens(int $userId): void
{
    db()->prepare("DELETE FROM email_tokens WHERE user_id = ? AND purpose IN ('reset', 'magic')")->execute([$userId]);
}

/** Creates and emails a one-time password reset link. */
function send_password_reset_email(array $user): bool
{
    if (!mail_enabled()) {
        return false;
    }
    $token = bin2hex(random_bytes(32));
    db()->prepare("DELETE FROM email_tokens WHERE user_id = ? AND purpose = 'reset'")->execute([$user['id']]);
    db()->prepare(
        "INSERT INTO email_tokens (user_id, purpose, token_hash, expires_at)
         VALUES (?, 'reset', ?, UTC_TIMESTAMP() + INTERVAL " . PASSWORD_RESET_MINUTES . ' MINUTE)'
    )->execute([$user['id'], hash('sha256', $token)]);

    $site = site_name();
    $link = site_url('reset-password?token=' . rawurlencode($token));
    $body = "Hi {$user['display_name']},\n\n"
        . "Use this link to choose a new password for your {$site} account:\n\n{$link}\n\n"
        . 'The link expires in ' . PASSWORD_RESET_MINUTES . " minutes and can only be used once. "
        . "If you didn't request a password reset, you can ignore this email.\n\n{$site}\n";
    $sent = deliver_email_now($user['email'], "Reset your {$site} password", $body);
    if (!$sent) {
        db()->prepare("DELETE FROM email_tokens WHERE user_id = ? AND purpose = 'reset' AND token_hash = ?")
            ->execute([$user['id'], hash('sha256', $token)]);
    }
    return $sent;
}

/** Seconds until this member may request another reset link (0 = now). */
function password_reset_resend_wait(int $userId): int
{
    $stmt = db()->prepare(
        "SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), MAX(created_at) + INTERVAL 1 MINUTE)
         FROM email_tokens WHERE user_id = ? AND purpose = 'reset'"
    );
    $stmt->execute([$userId]);
    return max(0, (int) $stmt->fetchColumn());
}

/** Checks a reset link without consuming it (email scanners may visit GET links). */
function password_reset_token_valid(string $token): bool
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return false;
    }
    $stmt = db()->prepare(
        "SELECT 1 FROM email_tokens t JOIN users u ON u.id = t.user_id
         WHERE t.token_hash = ? AND t.purpose = 'reset' AND t.expires_at > UTC_TIMESTAMP()
           AND u.is_banned = 0"
    );
    $stmt->execute([hash('sha256', $token)]);
    return (bool) $stmt->fetchColumn();
}

/** Changes the password and consumes the reset link once; returns the member or null. */
function use_password_reset_token(string $token, string $newPassword): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "SELECT u.*, t.id AS token_id FROM email_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = ? AND t.purpose = 'reset' AND t.expires_at > UTC_TIMESTAMP()
               AND u.is_banned = 0
             FOR UPDATE"
        );
        $stmt->execute([hash('sha256', $token)]);
        $user = $stmt->fetch();
        if (!$user) {
            $pdo->rollBack();
            return null;
        }

        $delete = $pdo->prepare("DELETE FROM email_tokens WHERE id = ? AND purpose = 'reset'");
        $delete->execute([$user['token_id']]);
        if ($delete->rowCount() !== 1) {
            $pdo->rollBack();
            return null;
        }
        // A reset also signs out every existing session.
        $pdo->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?')
            ->execute([$passwordHash, $user['id']]);
        delete_sign_in_tokens((int) $user['id']);
        $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$user['id']]);
        unset($user['token_id']);
        $pdo->commit();
        return $user;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
}

/** Lets a newly approved member know by email (if enabled in email settings). */
function send_approved_email(array $user): bool
{
    // Someone who pre-registered still has to wait for the launch (prelaunch_lib.php).
    $opens = function_exists('prelaunch_waiting') && prelaunch_waiting() ? prelaunch_time_text() : '';
    $approved = 'Your account is approved. ' . ($opens !== '' ? "You can browse and message members when we open on {$opens}." : 'You can now browse and message members.');
    create_notification((int) $user['id'], 'account_approved', 'Account approved', $approved, './');
    send_push_to_user((int) $user['id'], 'Account approved', $approved, site_url('./'), 'account-approved');
    if (!email_notification_enabled('account_approved', $user)) {
        return false;
    }
    $site = site_name();
    return send_email($user['email'], "You're in! Welcome to {$site}",
        "Hi {$user['display_name']},\n\n"
        . "Good news: your {$site} account is approved. " . ($opens !== '' ? "You can browse, list things and message other members when we open on {$opens}. Until then, you can log in and set up your profile:\n\n" : "You can now browse, list things and message other members:\n\n")
        . site_url('login') . "\n\n"
        . "Please have a read of the house rules and safety tips before you meet anyone:\n\n"
        . site_url('rules') . "\n\n{$site}\n");
}

/** Notifies a member that a new private message is waiting, without copying its contents. */
function send_message_notification(array $recipient, array $sender, array $listing): bool
{
    // To an organisation: everyone who runs it is told, with a link to its shared inbox.
    if (function_exists('is_organisation_account') && is_organisation_account($recipient)) {
        return notify_organisation_inbox($recipient, $sender, $listing);
    }
    // Muted by the recipient: the message still arrives and shows as unread, but nothing else.
    if (function_exists('conversation_is_muted') && conversation_is_muted((int) $recipient['id'], (int) $listing['id'], (int) $sender['id'])) {
        return false;
    }
    $link = 'messages?listing=' . (int) $listing['id'] . '&with=' . (int) $sender['id'];
    create_notification((int) $recipient['id'], 'new_message', 'New message',
        'You have a new private message. Sign in to read it.', $link);
    send_push_to_user((int) $recipient['id'], 'New message', 'You have a new private message. Sign in to read it.', site_url($link),
        'message-' . (int) $listing['id'] . '-' . (int) $sender['id']);
    if (!email_notification_enabled('new_message', $recipient)) {
        return false;
    }
    $site = site_name();
    return send_email($recipient['email'], "You have a new message on {$site}",
        "Hi {$recipient['display_name']},\n\n"
        . "{$sender['display_name']} sent you a message about \"{$listing['title']}\" on {$site}.\n\n"
        . "Sign in to read and reply:\n" . site_url($link) . "\n\n{$site}\n");
}

/** Confirms a new listing is live, or clearly says when it is waiting for admin review. */
function send_listing_submission_email(array $user, string $title, int $listingId, bool $pending): bool
{
    create_notification((int) $user['id'], 'listing_submitted', 'Listing submitted',
        $pending ? 'Your listing is waiting for admin review.' : 'Your new listing is now live.',
        $pending ? 'my-listings' : 'listing?id=' . $listingId);
    send_push_to_user((int) $user['id'], $pending ? 'Listing submitted' : 'Listing is live',
        $pending ? 'Your listing is waiting for admin review.' : 'Your new listing is now live.',
        site_url('listing?id=' . $listingId), 'listing-' . $listingId);
    if (!email_notification_enabled('listing_submitted', $user)) {
        return false;
    }
    $site = site_name();
    if ($pending) {
        $subject = "Your listing is waiting for review on {$site}";
        $status = "We've received your listing \"{$title}\". It is waiting for an admin to review it and is not visible to other members yet. We'll let you know when it's approved.\n\n";
    } else {
        $subject = "Your listing is live on {$site}";
        $status = "Your listing \"{$title}\" has been added and is now live.\n\n";
    }
    return send_email($user['email'], $subject,
        "Hi {$user['display_name']},\n\n"
        . $status
        . "View your listing:\n" . site_url('listing?id=' . $listingId) . "\n\n"
        . "{$site}\n");
}

/** Lets a lister know when their listing has been approved and is live. */
function send_listing_approved_email(array $user, array $listing): bool
{
    create_notification((int) $user['id'], 'listing_approved', 'Listing approved',
        'Your listing is approved and now live.', 'listing?id=' . (int) $listing['id']);
    send_push_to_user((int) $user['id'], 'Listing approved', 'Your listing is approved and now live.',
        site_url('listing?id=' . (int) $listing['id']), 'listing-' . (int) $listing['id']);
    if (!email_notification_enabled('listing_approved', $user)) {
        return false;
    }
    $site = site_name();
    return send_email($user['email'], "Your listing is approved on {$site}",
        "Hi {$user['display_name']},\n\n"
        . "An admin approved your listing \"{$listing['title']}\". It's now live:\n\n"
        . site_url('listing?id=' . (int) $listing['id']) . "\n\n{$site}\n");
}
