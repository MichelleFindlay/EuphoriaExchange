<?php
declare(strict_types=1);

/*
 * Tools for the site team: what reporters are told, formal warnings, and hints that a new
 * sign-up might be a suspended member coming back.
 */

/** What the person who made a report is told. Never says anything about anyone else. */
function report_outcome_text(string $status): string
{
    return $status === 'reviewed'
        ? 'Thanks for your report. The site team has looked into it and dealt with it. For privacy, we can\'t share what happened.'
        : 'Thanks for your report. The site team has looked into it and didn\'t need to take action this time. Please report again if anything else happens.';
}

/* ---------- Formal warnings ---------- */

/** A member's warnings, newest first, with who gave them. */
function member_warnings(int $userId): array
{
    $stmt = db()->prepare(
        'SELECT w.id, w.reason, w.created_at, a.username AS admin_username
         FROM member_warnings w LEFT JOIN users a ON a.id = w.admin_id
         WHERE w.user_id = ? ORDER BY w.created_at DESC, w.id DESC'
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

/**
 * Records a formal warning and tells the member: an in-app notification, a push alert
 * (always sent, whatever their push choices) and an email when email is set up.
 * Discreet mode is applied to the email and push as usual.
 */
function give_member_warning(array $member, int $adminId, string $reason): void
{
    db()->prepare('INSERT INTO member_warnings (user_id, admin_id, reason) VALUES (?, ?, ?)')
        ->execute([(int) $member['id'], $adminId, mb_substr($reason, 0, 1000)]);
    $site = site_name();
    create_notification((int) $member['id'], 'account_warning', 'A message from the site team',
        'You\'ve been sent a formal warning: ' . mb_strimwidth($reason, 0, 300, '…'), 'account#warnings');
    send_push_to_user((int) $member['id'], 'A message from the site team', 'You have a message about your account.',
        'account#warnings', 'account-warning');
    if (mail_enabled() && is_email_verified($member)) {
        send_email((string) $member['email'], "A message about your account on {$site}",
            "Hi {$member['display_name']},\n\n"
            . "The site team has sent you a formal warning:\n\n{$reason}\n\n"
            . "Please read the house rules. If this happens again your account may be suspended.\n"
            . "If you think this is a mistake, you can reply through the site's contact details.\n\n"
            . site_url('rules') . "\n\n{$site}\n");
    }
}

/* ---------- Spotting returning suspended members ---------- */

/**
 * A one-way, keyed hash of the visitor's network address, so admins can see when two
 * accounts came from the same place without the site storing anyone's IP address.
 */
function network_hash(?string $ip = null): ?string
{
    $ip ??= function_exists('client_ip') ? client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return null;
    }
    // IPv6 addresses change within a home's /64, so compare that part only.
    if (str_contains($ip, ':')) {
        $packed = inet_pton($ip);
        $ip = $packed !== false ? bin2hex(substr($packed, 0, 8)) : $ip;
    }
    $key = setting('network_hash_key') ?? '';
    if ($key === '') {
        $key = bin2hex(random_bytes(32));
        set_setting('network_hash_key', $key);
    }
    return hash_hmac('sha256', $ip, $key);
}

/** Big email providers, where sharing a domain means nothing. */
const COMMON_EMAIL_DOMAINS = [
    'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'hotmail.co.uk', 'live.com', 'live.co.uk', 'msn.com',
    'yahoo.com', 'yahoo.co.uk', 'ymail.com', 'icloud.com', 'me.com', 'mac.com', 'aol.com', 'proton.me', 'protonmail.com',
    'pm.me', 'gmx.com', 'gmx.co.uk', 'mail.com', 'zoho.com', 'btinternet.com', 'sky.com', 'virginmedia.com', 'talktalk.net',
    'tutanota.com', 'tuta.io', 'fastmail.com', 'hey.com', 'example.test', 'example.invalid',
];

/** The part of an email address after @, lower-cased, or '' for a common provider. */
function distinctive_email_domain(string $email): string
{
    $at = strrpos($email, '@');
    $domain = $at === false ? '' : strtolower(substr($email, $at + 1));
    return in_array($domain, COMMON_EMAIL_DOMAINS, true) ? '' : $domain;
}

/**
 * Hints for admins that a member may be a suspended member coming back: they signed up or
 * last signed in from the same network as a suspended account, or share an unusual email
 * domain with one. Hints only: nothing is blocked automatically.
 */
function returning_member_hints(array $member): array
{
    if (!empty($member['is_banned'])) {
        return [];
    }
    // Suspended accounts are loaded once per page (the Members tab checks up to 100 rows).
    static $suspended = null;
    $suspended ??= db()->query('SELECT id, username, email, signup_ip_hash, last_ip_hash FROM users WHERE is_banned = 1')->fetchAll();
    $hashes = array_values(array_filter([$member['signup_ip_hash'] ?? null, $member['last_ip_hash'] ?? null]));
    $domain = distinctive_email_domain((string) ($member['email'] ?? ''));
    $network = [];
    $sameDomain = [];
    foreach ($suspended as $s) {
        if ((int) $s['id'] === (int) $member['id']) {
            continue;
        }
        if ($hashes && array_intersect($hashes, array_filter([$s['signup_ip_hash'], $s['last_ip_hash']]))) {
            $network[] = 'Same network as suspended @' . $s['username'];
        }
        if ($domain !== '' && distinctive_email_domain((string) $s['email']) === $domain) {
            $sameDomain[] = 'Same email domain (' . $domain . ') as suspended @' . $s['username'];
        }
    }
    return [...array_slice($network, 0, 3), ...array_slice($sameDomain, 0, 3)];
}

/* ---------- Quick reasons in the Review tab ---------- */

/** Ready-made reasons for not approving a listing or bundle (moderators can still edit them). */
const REVIEW_REASONS_LISTING = [
    'The photos don\'t clearly show the item. Please add a clear photo of the item itself.',
    'This category is for new, unworn or sealed items only.',
    'Please describe the condition honestly, including any wear, marks or stretching.',
    'This isn\'t allowed under the house rules.',
    'Please don\'t include phone numbers, emails or links. Members message each other through the site.',
    'This looks like a duplicate of another of your listings.',
    'Please choose the category that fits this item best.',
];

/** Ready-made reasons for not approving a new member. */
const REVIEW_REASONS_MEMBER = [
    'We couldn\'t tell how you\'re connected to our community. You\'re welcome to get in touch and tell us more.',
    'This site is for people in our local area.',
    'You need to meet the minimum age to join.',
    'It looks like you already have an account.',
];

/**
 * The quick reasons for a reject form: buttons that fill the box (shown by app.js), plus a
 * suggestion list ($listId) the box offers by itself without JavaScript.
 */
function render_reason_chips(string $inputId, array $reasons): string
{
    $html = '<div class="quick-reasons" data-for="' . e($inputId) . '" role="group" aria-label="Quick reasons" hidden>';
    foreach ($reasons as $reason) {
        $html .= '<button type="button" class="quick-reply" data-text="' . e($reason) . '">' . e(mb_strimwidth($reason, 0, 48, '…')) . '</button>';
    }
    return $html . '</div>';
}

/** A <datalist> of reasons, rendered once per page. */
function render_reason_list(string $listId, array $reasons): string
{
    $html = '<datalist id="' . e($listId) . '">';
    foreach ($reasons as $reason) {
        $html .= '<option value="' . e($reason) . '"></option>';
    }
    return $html . '</datalist>';
}
