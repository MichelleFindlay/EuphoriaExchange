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

/** Ready-made admin notes for closing a report (Reports tab), until an admin writes their own. */
const REPORT_NOTE_TEMPLATES = [
    'Warned the member about the house rules.',
    'Removed the listing.',
    'Hid the message.',
    'Suspended the member.',
    'No rule was broken.',
    'Sorted out between the members.',
    'Duplicate of an earlier report.',
    'Not enough to go on. Asked the reporter for more details.',
];
const REPORT_NOTE_TEMPLATES_MAX = 12;

/** Notes typed one per line: trimmed, no blanks or repeats, at most REPORT_NOTE_TEMPLATES_MAX of up to 200 characters. */
function parse_report_note_templates(string $raw): array
{
    $notes = [];
    foreach (preg_split('/\R/u', $raw) ?: [] as $line) {
        $line = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $line)), 0, 200);
        if ($line !== '' && !in_array($line, $notes, true)) {
            $notes[] = $line;
        }
    }
    return array_slice($notes, 0, REPORT_NOTE_TEMPLATES_MAX);
}

/** The quick notes offered when closing a report: the admins' own (Settings → Moderation), or the built-in ones. */
function report_note_templates(): array
{
    $saved = function_exists('setting') ? setting('report_note_templates') : null;
    return $saved === null ? REPORT_NOTE_TEMPLATES : parse_report_note_templates($saved);
}

/* ---------- One member's history with the team (admin → Members → History) ---------- */

const MEMBER_TIMELINE_LIMIT = 300;

/**
 * Everything the team has recorded about a member, newest first: warnings, team notes, actions
 * on them or on their listings, bundles and messages (restrictions, hidden messages, removed
 * listings…) and reports about them or anything of theirs.
 * Each entry: ['at' (UTC), 'kind' (warning|note|action|report|joined), 'title', 'text', 'by', 'link'].
 */
function member_timeline(int $userId): array
{
    $events = [];
    $stmt = db()->prepare('SELECT created_at FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    if ($joined = $stmt->fetchColumn()) {
        $events[] = ['at' => (string) $joined, 'kind' => 'joined', 'title' => 'Joined', 'text' => '', 'by' => '', 'link' => ''];
    }
    foreach (member_warnings($userId) as $w) {
        $events[] = ['at' => (string) $w['created_at'], 'kind' => 'warning', 'title' => 'Warning (they saw this)', 'text' => (string) $w['reason'],
            'by' => (string) ($w['admin_username'] ?? ''), 'link' => ''];
    }
    foreach (member_notes_for([$userId])[$userId] ?? [] as $n) {
        $events[] = ['at' => (string) $n['created_at'], 'kind' => 'note', 'title' => 'Team note', 'text' => (string) $n['note'],
            'by' => (string) ($n['author_name'] ?? ''), 'link' => ''];
    }
    // What's theirs, so actions and reports about any of it count.
    $mine = "(SELECT id FROM listings WHERE user_id = ?)";
    $myBundles = "(SELECT id FROM bundles WHERE user_id = ?)";
    $myMessages = "(SELECT id FROM messages WHERE sender_id = ?)";
    $reportsAbout = "(r.target_user_id = ? OR r.listing_id IN {$mine} OR r.bundle_id IN {$myBundles} OR r.message_id IN {$myMessages})";
    $stmt = db()->prepare(
        "SELECT a.action, a.target_type, a.target_id, a.target_label, a.note, a.created_at, u.username AS admin_username
         FROM admin_audit_log a LEFT JOIN users u ON u.id = a.admin_id
         WHERE a.action <> 'warn_member' AND (
               (a.target_type IN ('user', 'member') AND a.target_id = ?)
            OR (a.target_type = 'listing' AND a.target_id IN {$mine})
            OR (a.target_type = 'bundle' AND a.target_id IN {$myBundles})
            OR (a.target_type = 'message' AND a.target_id IN {$myMessages})
            OR (a.target_type = 'report' AND a.target_id IN (SELECT r.id FROM member_reports r WHERE {$reportsAbout})))
         ORDER BY a.created_at DESC, a.id DESC LIMIT " . MEMBER_TIMELINE_LIMIT
    );
    $stmt->execute([$userId, $userId, $userId, $userId, $userId, $userId, $userId, $userId]);
    foreach ($stmt->fetchAll() as $a) {
        $link = match ($a['target_type']) {
            'listing' => $a['target_id'] !== null ? 'listing?id=' . (int) $a['target_id'] . '&show=1' : '',
            'bundle' => $a['target_id'] !== null ? 'bundle?id=' . (int) $a['target_id'] : '',
            'report' => $a['target_id'] !== null ? 'admin?tab=reports&show=all#report-' . (int) $a['target_id'] : '',
            default => '',
        };
        $events[] = ['at' => (string) $a['created_at'], 'kind' => 'action', 'title' => admin_action_label((string) $a['action']),
            'text' => trim(($a['target_type'] !== 'user' && $a['target_type'] !== 'member' ? $a['target_label'] . '. ' : '') . $a['note']),
            'by' => (string) ($a['admin_username'] ?? ''), 'link' => $link];
    }
    $stmt = db()->prepare(
        "SELECT r.id, r.reason, r.details, r.status, r.admin_note, r.created_at, r.listing_id, r.message_id, r.bundle_id
         FROM member_reports r WHERE {$reportsAbout} ORDER BY r.created_at DESC, r.id DESC LIMIT " . MEMBER_TIMELINE_LIMIT
    );
    $stmt->execute([$userId, $userId, $userId, $userId]);
    foreach ($stmt->fetchAll() as $r) {
        $about = $r['message_id'] !== null ? 'a message' : ($r['listing_id'] !== null ? 'a listing' : ($r['bundle_id'] !== null ? 'a bundle' : 'them'));
        $events[] = ['at' => (string) $r['created_at'], 'kind' => 'report',
            'title' => 'Reported (' . $about . '): ' . $r['reason'] . ' · ' . match ($r['status']) { 'open' => 'open', 'reviewed' => 'reviewed', default => 'dismissed' },
            'text' => trim((string) $r['details'] . ($r['admin_note'] !== '' ? "\nTeam: " . $r['admin_note'] : '')),
            'by' => '', 'link' => 'admin?tab=reports&show=all#report-' . (int) $r['id']];
    }
    usort($events, static fn (array $x, array $y): int => strcmp($y['at'], $x['at']));
    return array_slice($events, 0, MEMBER_TIMELINE_LIMIT);
}

/** How many reports the member has made (shown as context, not as a mark against them). */
function member_reports_made(int $userId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM member_reports WHERE reporter_id = ?');
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}
