<?php
declare(strict_types=1);

/*
 * Before launch (Admin → Settings → Joining & privacy → Launch countdown).
 *
 * While it's on and the launch time hasn't come, visitors see launch.php: a countdown, a way to
 * pre-register (create their account now), and a way to just be told when the site opens, by
 * email, by Discord message, or both. People who pre-register (users.prelaunch = 1) can set up
 * their Account pages, but wait at the countdown like everyone else. Members from before the
 * countdown, and the team, can use the site. The site opens by itself at the launch time
 * (it's only a comparison with the clock, so it doesn't need cron); cron then sends everyone who
 * pre-registered or is on the list one message, through the outbox, so failures are retried.
 *
 * An email address only counts once its owner has opened the link sent to it, so nobody can sign
 * someone else up. A Discord account counts once the bot's first message to it has got through,
 * which also shows that the launch message will. The list is only for this: unconfirmed addresses
 * are deleted after a week, and everyone else PRELAUNCH_KEEP_DAYS after their message.
 */

const PRELAUNCH_DEFAULT_TIME = '2027-01-04T09:00'; // site time, until an admin saves another
const PRELAUNCH_EMAILS_PER_RUN = 60;  // per cron run, so other emails aren't stuck behind the list
const PRELAUNCH_DMS_PER_RUN = 20;     // Discord limits bots that message many people at once
const PRELAUNCH_UNCONFIRMED_DAYS = 7;
const PRELAUNCH_KEEP_DAYS = 30;
const PRELAUNCH_RESEND_MINUTES = 2;

/** Pages visitors can still open before launch: signing in, the demo, and the site's information pages. */
const PRELAUNCH_OPEN_PAGES = [
    'launch', 'login', 'login-verify', 'magic-link', 'passkey', 'forgot-password', 'reset-password', 'verify',
    'account-status', 'logout', 'discord-verify', 'cron', 'setup', 'demo', 'help', 'easy-read', 'accessibility',
    'rules', 'terms', 'privacy', 'leaving', 'photo', 'preference', 'announcement-dismiss', 'session-ping',
];

/** Pages people who've pre-registered can open as well: their own account, and what those pages use. */
const PRELAUNCH_ACCOUNT_PAGES = [
    'account', 'profile-photo', 'download-data', 'two-factor-setup', 'push-subscription', 'place-search', 'unread-count',
];

/* ---------- When ---------- */

/** A date and time as a datetime-local box sends it ("2027-01-04T09:00"), as a timestamp. Null if it isn't one. */
function prelaunch_parse_time(string $text, DateTimeZone $tz): ?int
{
    $at = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', substr(trim($text), 0, 16), $tz);
    // Checked against what was typed, as PHP would turn 31 February into 3 March.
    return $at !== false && $at->format('Y-m-d\TH:i') === substr(trim($text), 0, 16) ? $at->getTimestamp() : null;
}

/** When the site opens. */
function prelaunch_time(): int
{
    $saved = (string) option_setting('launch_at'); // UTC
    $at = $saved !== '' ? strtotime($saved . ' UTC') : false;
    return $at !== false ? $at : (int) prelaunch_parse_time(PRELAUNCH_DEFAULT_TIME, site_tz());
}

/** The launch time in words: "Monday 4 January 2027 at 9am GMT". */
function prelaunch_time_text(): string
{
    $at = prelaunch_time();
    return date('l j F Y', $at) . ' at ' . str_replace(':00', '', date('g:ia', $at)) . ' ' . date('T', $at);
}

/** Seconds as [days, hours, minutes, seconds] left (all 0 once it's passed). */
function prelaunch_countdown(int $seconds): array
{
    $seconds = max(0, $seconds);
    return [
        'days' => intdiv($seconds, 86400),
        'hours' => intdiv($seconds % 86400, 3600),
        'minutes' => intdiv($seconds % 3600, 60),
        'seconds' => $seconds % 60,
    ];
}

function prelaunch_on(): bool
{
    return !demo_active() && option_setting('prelaunch_enabled') === '1';
}

/** True while the site is waiting to open. */
function prelaunch_waiting(): bool
{
    return prelaunch_on() && time() < prelaunch_time();
}

/** Whether this person is being kept to the launch page for now: visitors, members not approved yet, and anyone who pre-registered. */
function prelaunch_holds(?array $user): bool
{
    return prelaunch_waiting() && !($user !== null && can_moderate($user)) && (!is_approved($user) || (int) ($user['prelaunch'] ?? 0) === 1);
}

/** Whether people can create their account before launch: not switched off, and joining isn't closed or paused. */
function prelaunch_register_open(): bool
{
    return option_setting('prelaunch_register') !== '0' && signup_mode() !== 'closed' && !site_paused();
}

/** Whether a page opens before launch, for a visitor or for someone who's pre-registered. */
function prelaunch_page_open(string $page, bool $signedIn = false): bool
{
    return in_array($page, PRELAUNCH_OPEN_PAGES, true) || ($signedIn && in_array($page, PRELAUNCH_ACCOUNT_PAGES, true));
}

/** Marks a new account as pre-registered: it waits for the launch, and is told when it comes. */
function prelaunch_mark_member(int $userId): void
{
    db()->prepare('UPDATE users SET prelaunch = 1 WHERE id = ?')->execute([$userId]);
}

/** Run at the end of bootstrap.php: before launch, sends visitors to the launch page. */
function prelaunch_gate(): void
{
    $page = basename($_SERVER['SCRIPT_NAME'] ?? '', '.php');
    if (PHP_SAPI === 'cli' || prelaunch_page_open($page) || !prelaunch_waiting()
        || ($page === 'register' && prelaunch_register_open())) {
        return;
    }
    $user = current_user();
    if (!prelaunch_holds($user) || prelaunch_page_open($page, $user !== null)) {
        return;
    }
    redirect('launch');
}

/* ---------- The list ---------- */

/** The code in a confirm or leave link. Worked out from the site's secret, so it isn't stored. */
function prelaunch_code(string $purpose, int $id, string $address, string $secret): string
{
    return hash_hmac('sha256', $purpose . '|' . $id . '|' . $address, $secret);
}

function prelaunch_secret(): string
{
    $secret = setting('prelaunch_secret') ?? '';
    if ($secret === '') {
        $secret = bin2hex(random_bytes(32));
        set_setting('prelaunch_secret', $secret);
    }
    return $secret;
}

/** A link for someone on the list: 'confirm' or 'leave'. */
function prelaunch_link(string $purpose, array $signup): string
{
    return site_url('launch?' . $purpose . '=' . (int) $signup['id'] . '-'
        . prelaunch_code($purpose, (int) $signup['id'], (string) $signup['address'], prelaunch_secret()));
}

/** The sign-up a confirm or leave link belongs to, or null if the link isn't right. */
function prelaunch_from_link(string $purpose, string $value): ?array
{
    if (!preg_match('/^(\d{1,10})-([a-f0-9]{64})$/', $value, $m)) {
        return null;
    }
    $signup = prelaunch_find((int) $m[1]);
    return $signup && hash_equals(prelaunch_code($purpose, (int) $signup['id'], (string) $signup['address'], prelaunch_secret()), $m[2])
        ? $signup : null;
}

function prelaunch_find(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM launch_signups WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Adds an address or Discord ID (or finds it, if it's already there). Returns its row. */
function prelaunch_add(string $channel, string $address, string $name = ''): array
{
    db()->prepare('INSERT INTO launch_signups (channel, address, name) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name)')
        ->execute([$channel, $address, mb_substr($name, 0, 40)]);
    $stmt = db()->prepare('SELECT * FROM launch_signups WHERE channel = ? AND address = ?');
    $stmt->execute([$channel, $address]);
    return $stmt->fetch();
}

function prelaunch_confirm(int $id): void
{
    db()->prepare('UPDATE launch_signups SET confirmed_at = COALESCE(confirmed_at, UTC_TIMESTAMP()) WHERE id = ?')->execute([$id]);
}

function prelaunch_remove(int $id): void
{
    db()->prepare('DELETE FROM launch_signups WHERE id = ?')->execute([$id]);
}

/** Numbers for the admin panel. */
function prelaunch_stats(): array
{
    $row = db()->query(
        "SELECT SUM(channel = 'email' AND confirmed_at IS NOT NULL) AS email, SUM(channel = 'discord' AND confirmed_at IS NOT NULL) AS discord,
                SUM(confirmed_at IS NULL) AS unconfirmed, SUM(notified_at IS NOT NULL) AS told,
                SUM(confirmed_at IS NOT NULL AND notified_at IS NULL) AS to_tell
         FROM launch_signups"
    )->fetch();
    $stats = array_map('intval', $row ?: ['email' => 0, 'discord' => 0, 'unconfirmed' => 0, 'told' => 0, 'to_tell' => 0]);
    $members = db()->query('SELECT SUM(prelaunch > 0) AS members, SUM(prelaunch = 2) AS told, SUM(prelaunch = 1) AS to_tell FROM users')->fetch();
    $stats['members'] = (int) $members['members'];
    $stats['told'] += (int) $members['told'];
    $stats['to_tell'] += (int) $members['to_tell'];
    return $stats;
}

/* ---------- Signing up by email ---------- */

/**
 * Emails someone a link to confirm they want to be told. Returns false only when an email should
 * have gone and couldn't. An address already confirmed, or emailed a moment ago, gets nothing
 * (the page says the same either way, so it can't be used to find out who's on the list).
 */
function prelaunch_sign_up_email(string $email): bool
{
    $signup = prelaunch_add('email', $email);
    if ($signup['confirmed_at'] !== null) {
        return true;
    }
    // Claimed in one step, so pressing the button twice sends one email.
    $claim = db()->prepare('UPDATE launch_signups SET confirm_sent_at = UTC_TIMESTAMP()
        WHERE id = ? AND (confirm_sent_at IS NULL OR confirm_sent_at < UTC_TIMESTAMP() - INTERVAL ' . PRELAUNCH_RESEND_MINUTES . ' MINUTE)');
    $claim->execute([(int) $signup['id']]);
    if ($claim->rowCount() === 0) {
        return true;
    }
    $site = site_name();
    $sent = deliver_email_now($email, "Confirm your place on the {$site} launch list",
        "Hello,\n\nPlease open this link to confirm you'd like an email when {$site} opens on " . prelaunch_time_text() . ":\n\n"
        . prelaunch_link('confirm', $signup) . "\n\n"
        . "If you didn't ask for this, you can ignore it: you won't hear from us again, and your address will be deleted within " . (PRELAUNCH_UNCONFIRMED_DAYS + 1) . " days.\n\n"
        . "Changed your mind later? This link takes you off the list:\n" . prelaunch_link('leave', $signup) . "\n\n{$site}\n");
    if (!$sent) {
        db()->prepare('UPDATE launch_signups SET confirm_sent_at = NULL WHERE id = ?')->execute([(int) $signup['id']]); // so they can try again straight away
    }
    return $sent;
}

/* ---------- Signing up with Discord ---------- */

/** Whether people can ask for a Discord message: the Discord application and its bot are filled in. */
function prelaunch_discord_ready(): bool
{
    $s = discord_settings(); // verification itself doesn't have to be switched on
    return discord_id_valid($s['client_id']) && $s['client_secret'] !== '' && $s['bot_token'] !== '';
}

/** Starts "Tell me on Discord": remembers this browser, and returns Discord's sign-in address. */
function prelaunch_discord_start(): string
{
    $state = bin2hex(random_bytes(24));
    $_SESSION['launch_discord'] = ['state' => $state, 'at' => time()];
    return discord_authorize_url($state, 'identify');
}

/**
 * True when Discord has sent this browser back from "Tell me on Discord". It returns to the same
 * address as member verification (discord-verify), so there's no second one to add to the application.
 */
function prelaunch_discord_returning(): bool
{
    $saved = $_SESSION['launch_discord'] ?? null;
    $state = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
    return is_array($saved) && $state !== '' && hash_equals((string) $saved['state'], $state);
}

/** Finishes "Tell me on Discord". Returns [message type, message] for the launch page. */
function prelaunch_discord_finish(): array
{
    $fresh = (int) ($_SESSION['launch_discord']['at'] ?? 0) > time() - DISCORD_STATE_MINUTES * 60;
    unset($_SESSION['launch_discord']); // one use only
    if (isset($_GET['error'])) {
        return ['info', 'You cancelled the Discord sign-in, so nothing was saved. You can try again any time.'];
    }
    $code = is_string($_GET['code'] ?? null) ? $_GET['code'] : '';
    if (!$fresh || $code === '' || strlen($code) > 200 || !prelaunch_discord_ready() || !prelaunch_waiting()) {
        return ['error', 'That Discord sign-in had expired. Please try again.'];
    }
    try {
        $identity = discord_fetch_identity($code, false);
    } catch (RuntimeException $ex) {
        return ['error', $ex->getMessage()];
    }
    $signup = prelaunch_add('discord', $identity['id'], $identity['username']);
    if ($signup['confirmed_at'] === null) {
        $site = site_name();
        try {
            prelaunch_send_dm($signup, 'You\'re on the list for ' . $site,
                'We\'ll message you here when we open on ' . prelaunch_time_text() . '. Changed your mind? Use the link below to come off the list.',
                prelaunch_link('leave', $signup), false);
        } catch (DomainException) {
            prelaunch_remove((int) $signup['id']);
            return ['error', 'Our bot isn\'t able to message you on Discord, so you\'re not on the list yet. Check you\'ve joined our Discord server and allow direct messages from its members (in Discord: the server\'s menu → Privacy Settings), then try again. Or use email instead.'];
        } catch (RuntimeException $ex) {
            error_log('Euphoria Exchange: launch list Discord message failed: ' . $ex->getMessage());
            prelaunch_remove((int) $signup['id']);
            return ['error', 'Discord isn\'t answering just now, so you\'re not on the list yet. Please try again in a few minutes, or use email instead.'];
        }
        prelaunch_confirm((int) $signup['id']);
    }
    $_SESSION['launch_discord_name'] = $identity['username'];
    return ['success', 'You\'re on the list. We\'ve just sent you a Discord message, and you\'ll get another when we open.'];
}

/**
 * Sends a Discord message to someone on the list. Throws DomainException when they can't be
 * messaged (not in the server, or their settings refuse it), and RuntimeException for anything
 * worth trying again. With $card the link is a button-like card ("Open on <site>"); without, it's written out.
 */
function prelaunch_send_dm(array $signup, string $title, string $body, string $url, bool $card = true): void
{
    $auth = 'Bot ' . discord_settings()['bot_token'];
    // $what is for the error log and the admin's list of failed messages.
    $check = static function (array $reply, string $what): array {
        [$status, $data, $retryAfter] = $reply;
        if ($status === 200) {
            return $data;
        }
        $code = (int) ($data['code'] ?? 0);
        if (in_array($code, [DISCORD_CANNOT_DM, 10013, 50033], true)) { // refused, unknown user, invalid recipient
            throw new DomainException('cannot_dm');
        }
        throw new RuntimeException("Discord {$what} failed (HTTP {$status}" . ($code ? ", code {$code}" : '') . ($retryAfter ? ", retry in {$retryAfter}s" : '') . ')');
    };
    // The conversation opened for the first message is used again, as Discord limits opening new ones.
    $channel = (string) ($signup['dm_channel'] ?? '');
    if (!discord_id_valid($channel)) {
        $opened = $check(discord_http('POST', '/users/@me/channels', $auth, null, ['recipient_id' => (string) $signup['address']]), 'conversation');
        $channel = (string) ($opened['id'] ?? '');
        if (!discord_id_valid($channel)) {
            throw new RuntimeException('Discord didn\'t open a conversation');
        }
        db()->prepare('UPDATE launch_signups SET dm_channel = ? WHERE id = ?')->execute([$channel, (int) $signup['id']]);
    }
    $message = $card ? discord_dm_message($title, $body, $url, null, false, site_name(), 'announcements')
        : ['content' => discord_dm_text($title, $body, $url), 'allowed_mentions' => ['parse' => []], 'flags' => 4]; // 4: no preview of the link
    $check(discord_http('POST', '/channels/' . $channel . '/messages', $auth, null, $message), 'message');
}

/* ---------- Launch day ---------- */

/**
 * Once the site has opened, puts a message to everyone on the list in the outbox, some on each
 * cron run. Each person is marked as told in the same step, so nobody is told twice. People wait
 * while their way of being told isn't set up. Returns how many were added.
 */
function prelaunch_announce_scan(): int
{
    if (!prelaunch_on() || prelaunch_waiting()) {
        return 0;
    }
    $queued = prelaunch_announce_members();
    $limits = ['email' => mail_enabled() ? PRELAUNCH_EMAILS_PER_RUN - min($queued, PRELAUNCH_EMAILS_PER_RUN) : 0, 'discord' => prelaunch_discord_ready() ? PRELAUNCH_DMS_PER_RUN : 0];
    $mark = db()->prepare('UPDATE launch_signups SET notified_at = UTC_TIMESTAMP() WHERE id = ? AND notified_at IS NULL');
    foreach (array_filter($limits) as $channel => $limit) {
        $stmt = db()->prepare('SELECT id FROM launch_signups WHERE channel = ? AND confirmed_at IS NOT NULL AND notified_at IS NULL ORDER BY id LIMIT ' . $limit);
        $stmt->execute([$channel]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            db()->beginTransaction();
            $mark->execute([(int) $id]);
            // Only the number goes in the outbox, so leaving the list still stops the message.
            if ($mark->rowCount() === 1 && queue_job('launch', ['signup_id' => (int) $id, 'title' => 'We\'re open'])) {
                db()->commit();
                $queued++;
            } else {
                db()->rollBack();
            }
        }
    }
    return $queued;
}

/**
 * The same for people who pre-registered: an email, and a Discord message if they've linked
 * Discord to their account. Skipped where the launch list is already telling them the same way,
 * and for email addresses nobody confirmed. Returns how many people were done.
 */
function prelaunch_announce_members(): int
{
    if (!mail_enabled()) {
        return 0;
    }
    $members = db()->query('SELECT id, email, email_verified_at, discord_id FROM users
        WHERE prelaunch = 1 AND is_banned = 0 AND approval <> \'rejected\' ORDER BY id LIMIT ' . PRELAUNCH_EMAILS_PER_RUN)->fetchAll();
    $listed = db()->prepare('SELECT 1 FROM launch_signups WHERE channel = ? AND address = ? AND confirmed_at IS NOT NULL');
    $onList = static function (string $channel, string $address) use ($listed): bool {
        $listed->execute([$channel, $address]);
        return (bool) $listed->fetchColumn();
    };
    $mark = db()->prepare('UPDATE users SET prelaunch = 2 WHERE id = ? AND prelaunch = 1');
    $done = 0;
    foreach ($members as $member) {
        $id = (int) $member['id'];
        db()->beginTransaction();
        $mark->execute([$id]);
        $ok = $mark->rowCount() === 1;
        if ($ok && is_email_verified($member) && !$onList('email', (string) $member['email'])) {
            $ok = queue_job('launch', ['user_id' => $id, 'title' => 'We\'re open']);
        }
        if ($ok && discord_dm_ready() && discord_dm_member($id) && !$onList('discord', (string) $member['discord_id'])) {
            $ok = queue_job('discord', ['user_id' => $id, 'title' => site_name() . ' is open!', 'body' => 'You can log in and look around now.', 'url' => site_url(), 'category' => 'announcements']);
        }
        if ($ok) {
            db()->commit();
            $done++;
        } else {
            db()->rollBack();
        }
    }
    return $done;
}

/** The launch email to someone with an account. */
function prelaunch_member_email(array $user): void
{
    $site = site_name();
    prelaunch_send_email((string) $user['email'], "Hi {$user['display_name']},\n\n{$site} is open! Log in here:\n\n" . site_url('login') . "\n\n"
        . ($user['approval'] === 'pending' ? "Your account is still waiting for the team to approve it. We'll let you know as soon as they have.\n\n" : '')
        . "Please have a read of the house rules and safety tips before you meet anyone:\n\n" . site_url('rules') . "\n\n{$site}\n");
}

function prelaunch_send_email(string $to, string $body): void
{
    if (!mail_enabled()) {
        throw new RuntimeException('Email is switched off in admin → E-mail');
    }
    [$cfg, $subject, $body] = prepare_email($to, site_name() . ' is open', $body);
    send_with_transport($cfg, $to, $subject, $body);
}

/** Sends the launch email to someone who pre-registered (from the outbox). */
function prelaunch_deliver_member(int $userId): void
{
    $stmt = db()->prepare("SELECT * FROM users WHERE id = ? AND is_banned = 0 AND approval <> 'rejected'");
    $stmt->execute([$userId]);
    if ($user = $stmt->fetch()) {
        prelaunch_member_email($user);
    }
}

/** Sends one launch message (from the outbox). Throws like prelaunch_send_dm(). */
function prelaunch_deliver(int $signupId): void
{
    $signup = prelaunch_find($signupId);
    if ($signup === null) {
        return; // they left the list
    }
    $site = site_name();
    $join = site_url('register');
    if ($signup['channel'] === 'discord') {
        prelaunch_send_dm($signup, $site . ' is open!',
            'You asked us to tell you. Come and log in, or create your account if you haven\'t yet. This is the last message from the launch list, and your details will be deleted from it within ' . (PRELAUNCH_KEEP_DAYS + 1) . ' days.', site_url());
        return;
    }
    $stmt = db()->prepare("SELECT * FROM users WHERE email = ? AND is_banned = 0 AND approval <> 'rejected'");
    $stmt->execute([(string) $signup['address']]);
    if ($user = $stmt->fetch()) { // they've made their account since
        prelaunch_member_email($user);
        return;
    }
    prelaunch_send_email((string) $signup['address'],
        "Hello,\n\nYou asked us to tell you when {$site} opens. It's open now!\n\nCreate your account here:\n\n{$join}\n\n"
        . 'This is the last email from the launch list, and your address will be deleted from it within ' . (PRELAUNCH_KEEP_DAYS + 1) . " days.\n\n{$site}\n");
}
