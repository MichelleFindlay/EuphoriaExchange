<?php
declare(strict_types=1);

/*
 * Discreet mode: for members who aren't out to everyone who might see their inbox
 * or lock screen. When it's on, their emails come from a neutral sender name with a
 * plain subject and a short body containing only the link they need, with no site
 * name, item details or anything about trans topics. Push alerts say "New update".
 *
 * It's applied when each email or alert is actually sent, so it covers every
 * notification without each one needing to know about it.
 */

const DISCREET_SENDER_NAME = 'Account notifications';
const DISCREET_PUSH_TITLE = 'New update';
const DISCREET_PUSH_BODY = 'You have a new update. Open to see it.';

function discreet_by_email(string $email): bool
{
    try {
        $stmt = db()->prepare('SELECT discreet_mode FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        return (bool) $stmt->fetchColumn();
    } catch (Throwable) {
        return false; // e.g. before the database upgrade has run
    }
}

function discreet_by_user_id(int $userId): bool
{
    try {
        $stmt = db()->prepare('SELECT discreet_mode FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        return (bool) $stmt->fetchColumn();
    } catch (Throwable) {
        return false;
    }
}

/** The sender name to use: neutral if the admin chose one, otherwise the default. */
function discreet_sender_name(): string
{
    $name = function_exists('setting') ? (setting('discreet_sender_name') ?? '') : '';
    return $name !== '' ? $name : DISCREET_SENDER_NAME;
}

/**
 * Rewrites an email for discreet mode: keeps the first link to this site (so sign-in,
 * verification and reset links still work) and replaces everything else.
 * Returns [subject, body].
 */
function discreet_email(string $subject, string $body): array
{
    $base = rtrim(site_url(), '/');
    $link = preg_match('~' . preg_quote($base, '~') . '[^\s<>"]*~', $body, $m) ? $m[0] : site_url();
    $path = (string) parse_url($link, PHP_URL_PATH);
    $page = basename($path);

    [$newSubject, $note] = match ($page) {
        'verify'         => ['Confirm your email address', "This link works once, for a limited time. If you didn't ask for it, you can ignore this email."],
        'magic-link'     => ['Your sign-in link', "This link works once, for a limited time. If you didn't ask for it, you can ignore this email."],
        'reset-password' => ['Reset your password', "This link works once, for a limited time. If you didn't ask for it, you can ignore this email."],
        default          => ['You have a new update', 'You can change how these emails look in your account settings.'],
    };
    $newBody = "Hello,\n\nYou have a new update waiting. Open this link to see it:\n\n{$link}\n\n{$note}\n";
    return [$newSubject, $newBody];
}

/**
 * Everything needed to send an email: [SMTP settings, subject, body], with discreet
 * mode applied if the recipient has it on.
 */
function prepare_email(string $to, string $subject, string $body): array
{
    $cfg = smtp_settings();
    if (discreet_by_email($to)) {
        [$subject, $body] = discreet_email($subject, $body);
        $cfg['from_name'] = discreet_sender_name();
    }
    return [$cfg, $subject, $body];
}

/** Push alert wording: [title, body], neutral if the member has discreet mode on. */
function prepare_push(int $userId, string $title, string $body): array
{
    return discreet_by_user_id($userId) ? [DISCREET_PUSH_TITLE, DISCREET_PUSH_BODY] : [$title, $body];
}
