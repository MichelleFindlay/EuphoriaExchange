<?php
declare(strict_types=1);

/*
 * Discord account verification (Admin → Settings → Discord verification).
 *
 * A member waiting for approval signs in with Discord once (OAuth2, scopes "identify" and
 * "guilds.members.read"). If they hold one of the required roles in the community's Discord
 * server, they're approved straight away; otherwise they wait for an admin as before.
 *
 * Only their Discord user ID and username are kept. Discord's access token is used for that one
 * check and then revoked, so the site never holds a working Discord login. Re-checks use a bot
 * token from the same Discord application instead: once a day (by cron) each linked member's
 * roles are looked up, and anyone approved because of their role who no longer has it goes back
 * to waiting for approval. Members approved by an admin, admins and moderators are never sent
 * back by this.
 *
 * Each Discord account can verify only one account here, so a suspended member can't use theirs
 * to get a new account approved.
 */

const DISCORD_API = 'https://discord.com/api/v10';
const DISCORD_RECHECK_HOURS = 24;   // how often each linked member's roles are looked up
const DISCORD_RECHECK_BATCH = 50;   // most members looked up per cron run
const DISCORD_STATE_MINUTES = 10;   // how long a "Verify with Discord" click stays valid

/** Discord IDs ("snowflakes") in a pasted list, e.g. role IDs separated by commas or lines. */
function discord_parse_ids(string $text): array
{
    preg_match_all('/\b\d{15,25}\b/', $text, $m);
    return array_values(array_unique($m[0]));
}

/**
 * What in a pasted list of role IDs isn't one: role names ("Verified", "@Verified") and other
 * text. Role mentions copied from Discord (<@&123…>) count as IDs. Empty when it's all fine.
 */
function discord_non_ids(string $text): array
{
    $bad = [];
    foreach (preg_split('/[\s,;]+/u', trim($text)) ?: [] as $part) {
        if ($part !== '' && !preg_match('/^(<@&)?\d{15,25}>?$/', $part)) {
            $bad[] = mb_substr($part, 0, 40);
        }
    }
    return $bad;
}

/**
 * A Discord invite as https://discord.gg/CODE, from however it was pasted: with or without
 * https:// or www., discord.gg/… or discord.com/invite/…, a trailing slash or ?… on the end,
 * or just the code. '' for an empty box; null if it isn't a Discord invite.
 */
function discord_invite_url(string $text): ?string
{
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    if (preg_match('~^(?:https?://)?(?:www\.)?(?:discord\.gg|discord(?:app)?\.com/invite)/([A-Za-z0-9-]{2,40})/?(?:[?#].*)?$~i', $text, $m)
        || preg_match('~^([A-Za-z0-9-]{2,40})$~', $text, $m)) {
        return 'https://discord.gg/' . $m[1];
    }
    return null;
}

function discord_id_valid(string $id): bool
{
    return (bool) preg_match('/^\d{15,25}$/', $id);
}

/** The settings, read once. */
function discord_settings(): array
{
    return [
        'enabled' => setting('discord_verify_enabled') === '1',
        'client_id' => trim(setting('discord_client_id') ?? ''),
        'client_secret' => setting('discord_client_secret') ?? '',
        'bot_token' => setting('discord_bot_token') ?? '',
        'guild_id' => trim(setting('discord_guild_id') ?? ''),
        'role_ids' => discord_parse_ids(setting('discord_role_ids') ?? ''),
        'hint' => trim(setting('discord_role_hint') ?? ''),
        'invite' => trim(setting('discord_invite_url') ?? ''),
    ];
}

/** True when members can verify: switched on, with an application, a server and at least one role. */
function discord_verify_ready(): bool
{
    $s = discord_settings();
    return $s['enabled'] && discord_id_valid($s['client_id']) && $s['client_secret'] !== ''
        && discord_id_valid($s['guild_id']) && $s['role_ids'] !== [];
}

/** True when roles are also re-checked daily (a bot token is saved). */
function discord_recheck_ready(): bool
{
    return discord_verify_ready() && discord_settings()['bot_token'] !== '';
}

/** Whether these roles include one of the required ones. */
function discord_roles_match(array $memberRoles, array $requiredRoles): bool
{
    return array_intersect(array_map('strval', $memberRoles), array_map('strval', $requiredRoles)) !== [];
}

/** The address Discord sends members back to. It must be added to the application's Redirects. */
function discord_redirect_uri(): string
{
    return site_url('discord-verify');
}

/** Discord's sign-in page for this member, with a one-time state value to check on the way back. */
function discord_authorize_url(string $state): string
{
    return 'https://discord.com/oauth2/authorize?' . http_build_query([
        'client_id' => discord_settings()['client_id'],
        'response_type' => 'code',
        'redirect_uri' => discord_redirect_uri(),
        'scope' => 'identify guilds.members.read',
        'state' => $state,
    ], '', '&', PHP_QUERY_RFC3986);
}

/**
 * A request to Discord's API. Returns [HTTP status (0 if none), decoded JSON (or []), retry-after seconds].
 * $auth is a full Authorization value ("Bearer …", "Bot …" or "Basic …").
 */
function discord_http(string $method, string $path, string $auth, ?array $form = null, ?array $json = null): array
{
    $headers = [
        'Authorization: ' . $auth,
        'Accept: application/json',
        // Discord asks API clients to identify themselves this way.
        'User-Agent: DiscordBot (' . site_url() . ', ' . (function_exists('app_version') ? app_version() : '1') . ')',
        'Connection: close',
    ];
    $content = '';
    if ($form !== null) {
        $content = http_build_query($form, '', '&');
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    } elseif ($json !== null) { // the bot's endpoints (direct messages) take JSON
        $content = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $headers[] = 'Content-Type: application/json';
    }
    $headers[] = 'Content-Length: ' . strlen($content);
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $content,
            'ignore_errors' => true,
            'timeout' => 10,
            'max_redirects' => 0,
            'protocol_version' => 1.1,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $url = str_starts_with($path, 'https://') ? $path : DISCORD_API . $path;
    $response = @file_get_contents($url, false, $context, 0, 65536);
    $status = 0;
    $retryAfter = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match)) {
            $status = (int) $match[1];
        } elseif (preg_match('/^Retry-After:\s*([\d.]+)/i', $header, $match)) {
            $retryAfter = (int) ceil((float) $match[1]);
        }
    }
    $data = is_string($response) && $response !== '' ? json_decode($response, true) : null;
    return [$status, is_array($data) ? $data : [], $retryAfter];
}

/**
 * Finishes a "Verify with Discord" sign-in: swaps the code for a token, reads who they are on
 * Discord and their roles in the server, then revokes the token.
 * Returns ['id' => …, 'username' => …, 'roles' => [...] or null when not in the server].
 * Throws RuntimeException with a message for the member if Discord couldn't be asked.
 */
function discord_fetch_identity(string $code): array
{
    $s = discord_settings();
    $basic = 'Basic ' . base64_encode($s['client_id'] . ':' . $s['client_secret']);
    [$status, $token] = discord_http('POST', '/oauth2/token', $basic, [
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => discord_redirect_uri(),
    ]);
    $accessToken = is_string($token['access_token'] ?? null) ? $token['access_token'] : '';
    if ($status !== 200 || $accessToken === '') {
        error_log('Euphoria Exchange: Discord sign-in failed at the token step (HTTP ' . $status . ', '
            . (is_string($token['error'] ?? null) ? $token['error'] : 'no error code') . ')');
        throw new RuntimeException('Discord didn\'t accept the sign-in. Please try again, and tell the site team if it keeps happening.');
    }
    try {
        [$status, $me] = discord_http('GET', '/users/@me', 'Bearer ' . $accessToken);
        if ($status !== 200 || !discord_id_valid((string) ($me['id'] ?? ''))) {
            throw new RuntimeException('Discord didn\'t say who you are. Please try again.');
        }
        [$status, $member] = discord_http('GET', '/users/@me/guilds/' . $s['guild_id'] . '/member', 'Bearer ' . $accessToken);
        if ($status === 200) {
            $roles = is_array($member['roles'] ?? null) ? array_values(array_filter($member['roles'], 'is_string')) : [];
        } elseif ($status === 404) {
            $roles = null; // not in the server
        } else {
            error_log('Euphoria Exchange: Discord role lookup during sign-in failed (HTTP ' . $status . ')');
            throw new RuntimeException('Discord didn\'t tell us your roles just now. Please try again in a few minutes.');
        }
        return [
            'id' => (string) $me['id'],
            'username' => mb_substr((string) ($me['username'] ?? ''), 0, 40),
            'roles' => $roles,
        ];
    } finally {
        // The site never keeps a working Discord login: the token is cancelled straight away.
        discord_http('POST', '/oauth2/token/revoke', $basic, ['token' => $accessToken, 'token_type_hint' => 'access_token']);
    }
}

/** Records an automatic decision in the admin Activity log (no admin made it). */
function discord_record_action(string $action, int $userId, string $label, string $note = ''): void
{
    db()->prepare(
        "INSERT INTO admin_audit_log (admin_id, action, target_type, target_id, target_label, note)
         VALUES (NULL, ?, 'member', ?, ?, ?)"
    )->execute([$action, $userId, mb_substr($label, 0, 200), mb_substr($note, 0, 500)]);
}

/** Tells every admin something about a member (bell notification). */
function discord_tell_admins(string $title, string $body, string $url): void
{
    foreach (db()->query('SELECT id FROM users WHERE is_admin = 1 AND is_banned = 0')->fetchAll(PDO::FETCH_COLUMN) as $adminId) {
        try {
            create_notification((int) $adminId, 'account_status', $title, $body, $url);
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: could not notify an admin: ' . $ex->getMessage());
        }
    }
}

/**
 * Links a Discord account to a member after "Verify with Discord". Returns a message for them.
 * Refuses a Discord account already linked to another account here.
 */
function discord_link_member(array $user, array $identity): array
{
    $uid = (int) $user['id'];
    $stmt = db()->prepare('SELECT id, username, is_banned FROM users WHERE discord_id = ? AND id <> ?');
    $stmt->execute([$identity['id'], $uid]);
    if ($other = $stmt->fetch()) {
        discord_record_action('discord_link_refused', $uid, (string) $user['username'],
            'That Discord account (' . $identity['username'] . ') is already linked to @' . $other['username']
            . ($other['is_banned'] ? ', a suspended member' : ''));
        return ['error', 'That Discord account is already linked to another account here. If that\'s yours, sign in to it instead, or ask the site team for help.'];
    }
    db()->prepare('UPDATE users SET discord_id = ?, discord_username = ?, discord_dm_channel = NULL WHERE id = ?') // a new link, a new DM channel
        ->execute([$identity['id'], $identity['username'], $uid]);
    $roleOk = $identity['roles'] !== null && discord_roles_match($identity['roles'], discord_settings()['role_ids']);
    $outcome = discord_apply_role_check($user, $roleOk);
    if ($outcome === 'approved') {
        return ['success', 'Thanks! Your Discord role checks out, so your account is approved. Welcome!'];
    }
    if ($roleOk) {
        return ['success', 'Your Discord account is linked and your role checks out.'];
    }
    $hint = discord_settings()['hint'];
    return ['info', ($identity['roles'] === null
            ? 'Your Discord account is linked, but it isn\'t in our Discord server yet.'
            : 'Your Discord account is linked, but it doesn\'t have the role we need yet.')
        . ($hint !== '' ? ' ' . $hint : '')
        . ($user['approval'] === 'pending' ? ' Once you have it, verify again, or wait for an admin to approve you.' : '')];
}

/**
 * Applies a role check to a member. Returns 'approved' (a waiting member was approved),
 * 'sent_back' (approved because of their role, and it's gone), or '' (nothing changed).
 * Rejected members, members approved by an admin, admins and moderators are left as they are.
 */
function discord_apply_role_check(array $user, bool $roleOk): string
{
    $uid = (int) $user['id'];
    db()->prepare('UPDATE users SET discord_role_ok = ?, discord_checked_at = UTC_TIMESTAMP() WHERE id = ?')
        ->execute([$roleOk ? 1 : 0, $uid]);
    if ($roleOk && $user['approval'] === 'pending' && !$user['is_banned']) {
        $stmt = db()->prepare("UPDATE users SET approval = 'approved', approval_note = '', approved_by_discord = 1 WHERE id = ? AND approval = 'pending'");
        $stmt->execute([$uid]);
        if ($stmt->rowCount() === 1) {
            discord_record_action('discord_approve_member', $uid, (string) $user['username'], 'Has the required Discord role');
            send_approved_email($user);
            return 'approved';
        }
        return '';
    }
    if (!$roleOk && !empty($user['approved_by_discord']) && $user['approval'] === 'approved'
        && !$user['is_admin'] && !$user['is_moderator']) {
        db()->prepare("UPDATE users SET approval = 'pending', approved_by_discord = 0 WHERE id = ? AND approval = 'approved'")
            ->execute([$uid]);
        discord_record_action('discord_unapprove_member', $uid, (string) $user['username'], 'No longer has the required Discord role');
        $body = 'Your account is waiting for approval again, because it no longer has the role we need in our Discord server. '
            . 'Verify with Discord again once you have it, or an admin can approve you.';
        try {
            create_notification($uid, 'account_status', 'Waiting for approval again', $body, 'account-status');
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: could not notify a member: ' . $ex->getMessage());
        }
        send_push_to_user($uid, 'Account update', 'Your account is waiting for approval again.', site_url('account-status'), 'account-status');
        if (mail_enabled()) {
            $site = site_name();
            send_email((string) $user['email'], "Your {$site} account is waiting for approval again",
                "Hi {$user['display_name']},\n\n{$body}\n\n" . site_url('account-status') . "\n\n{$site}\n");
        }
        discord_tell_admins('Member waiting for approval again',
            '@' . $user['username'] . ' no longer has the required Discord role, so they\'re waiting for approval again.',
            'admin?tab=review');
        return 'sent_back';
    }
    return '';
}

/** Unlinks a member's Discord account. If that's what approved them, they wait for approval again. */
function discord_unlink_member(array $user): void
{
    db()->prepare("UPDATE users SET discord_id = NULL, discord_username = '', discord_role_ok = 0, discord_checked_at = NULL, discord_dm_channel = NULL WHERE id = ?")
        ->execute([(int) $user['id']]);
    if (!empty($user['approved_by_discord']) && $user['approval'] === 'approved' && !$user['is_admin'] && !$user['is_moderator']) {
        db()->prepare("UPDATE users SET approval = 'pending', approved_by_discord = 0 WHERE id = ?")->execute([(int) $user['id']]);
        discord_record_action('discord_unapprove_member', (int) $user['id'], (string) $user['username'], 'Unlinked their Discord account');
    }
}

/**
 * The daily re-check (run by cron): looks up the roles of linked members not checked in the last
 * DISCORD_RECHECK_HOURS, a batch at a time. Only a definite answer changes anything: Discord
 * saying they're not in the server, or listing roles without a required one. Errors and rate
 * limits just wait for the next run. Returns [checked, approved, sent back].
 */
function discord_recheck_scan(float $deadline): array
{
    if (!discord_recheck_ready()) {
        return [0, 0, 0];
    }
    $s = discord_settings();
    $stmt = db()->prepare(
        'SELECT * FROM users WHERE discord_id IS NOT NULL AND is_banned = 0
           AND (discord_checked_at IS NULL OR discord_checked_at < UTC_TIMESTAMP() - INTERVAL ? HOUR)
         ORDER BY discord_checked_at IS NOT NULL, discord_checked_at LIMIT ' . DISCORD_RECHECK_BATCH
    );
    $stmt->execute([DISCORD_RECHECK_HOURS]);
    $checked = $approved = $sentBack = 0;
    $failed = false;
    foreach ($stmt->fetchAll() as $member) {
        if (microtime(true) > $deadline) {
            break;
        }
        [$status, $data] = discord_http('GET', '/guilds/' . $s['guild_id'] . '/members/' . $member['discord_id'], 'Bot ' . $s['bot_token']);
        if ($status === 429) {
            break; // rate limited: carry on next run
        }
        if ($status === 200) {
            $roleOk = discord_roles_match(is_array($data['roles'] ?? null) ? $data['roles'] : [], $s['role_ids']);
        } elseif ($status === 404 && in_array((int) ($data['code'] ?? 0), [10007, 10013], true)) {
            $roleOk = false; // Unknown Member (left the server) or Unknown User (account deleted)
        } else {
            // e.g. 401/403: the bot token is wrong or the bot isn't in the server. Don't punish members for that.
            set_setting('discord_last_error', gmdate('Y-m-d H:i:s') . '|HTTP ' . $status
                . (is_string($data['message'] ?? null) ? ': ' . mb_substr($data['message'], 0, 150) : ''));
            $failed = true;
            break;
        }
        $checked++;
        $outcome = discord_apply_role_check($member, $roleOk);
        $approved += $outcome === 'approved' ? 1 : 0;
        $sentBack += $outcome === 'sent_back' ? 1 : 0;
    }
    if ($checked && !$failed) {
        set_setting('discord_last_error', '');
    }
    return [$checked, $approved, $sentBack];
}

/** Numbers for the admin panel. */
function discord_stats(): array
{
    $row = db()->query(
        "SELECT SUM(discord_id IS NOT NULL) AS linked, SUM(discord_id IS NOT NULL AND discord_role_ok = 1) AS with_role,
                SUM(approved_by_discord = 1 AND approval = 'approved') AS approved_by_discord
         FROM users"
    )->fetch();
    return array_map('intval', $row ?: ['linked' => 0, 'with_role' => 0, 'approved_by_discord' => 0]);
}

/** The "Verify with Discord" link for the signed-in member (see discord-verify.php). */
function discord_start_url(): string
{
    return 'discord-verify?start=1&csrf=' . rawurlencode(csrf_token());
}

/* ---------- Direct messages to verified members ---------- */

/** How long a direct message can be (Discord allows 2000 characters). */
const DISCORD_DM_MAX = 1900;

/** Discord error code for "this person doesn't accept direct messages from the server". */
const DISCORD_CANNOT_DM = 50007;

/** Whether the site can send Discord direct messages: verification is set up with a bot, and an admin hasn't switched DMs off. */
function discord_dm_ready(): bool
{
    return (!function_exists('feature_on') || feature_on('discord_dm')) && discord_verify_ready() && discord_settings()['bot_token'] !== '';
}

/** A member who gets notifications by Discord DM (linked, has the role, hasn't switched it off, not suspended), or null. */
function discord_dm_member(int $userId): ?array
{
    try {
        $stmt = db()->prepare('SELECT id, discord_id, discord_role_ok, discord_dm, discord_dm_channel, is_banned FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if ($row) {
            try {
                $muted = db()->prepare('SELECT discord_muted FROM users WHERE id = ?');
                $muted->execute([$userId]);
                $row['discord_muted'] = (string) $muted->fetchColumn();
            } catch (PDOException) {
                $row['discord_muted'] = ''; // before the database upgrade
            }
        }
    } catch (PDOException) {
        return null; // before the database upgrade
    }
    return $row && discord_id_valid((string) $row['discord_id']) && $row['discord_role_ok'] && $row['discord_dm'] && !$row['is_banned'] ? $row : null;
}

/**
 * The text of a notification as a Discord message: the title in bold, the text, then the link.
 * Discord's formatting characters are escaped, so listing titles and names show as typed.
 */
function discord_dm_text(string $title, string $body, string $url): string
{
    // A backslash before Discord's formatting characters shows them as typed (mentions are switched off separately).
    $escape = static fn (string $text): string => (string) preg_replace('/([\\\\*_~`|>#\[\]()])/u', '\\\\$1', trim($text));
    $text = '**' . $escape($title) . '**' . ($body !== '' ? "\n" . $escape($body) : '');
    $text = mb_strimwidth($text, 0, DISCORD_DM_MAX - mb_strlen($url) - 2, '…');
    return $url !== '' ? $text . "\n" . $url : $text;
}

/**
 * Sends a notification to a member's Discord DMs, if they get them. With cron running it goes to
 * the outbox and is sent in the background, like push alerts. Returns true if it was sent or queued.
 */
function send_discord_dm(int $userId, string $title, string $body, string $url, ?string $category = null): bool
{
    if (!discord_dm_ready() || !($member = discord_dm_member($userId))) {
        return false;
    }
    // The member may have turned this kind off for Discord. Account and safety notices have no category, so always come through.
    if ($category !== null && in_array($category, push_muted_categories((string) ($member['discord_muted'] ?? '')), true)) {
        return false;
    }
    $url = $url === '' || preg_match('#^https?://#i', $url) ? $url : site_url($url);
    if (function_exists('should_queue') && should_queue()) {
        return queue_job('discord', ['user_id' => $userId, 'title' => $title, 'body' => $body, 'url' => $url]);
    }
    try {
        return deliver_discord_dm($userId, $title, $body, $url);
    } catch (DomainException) {
        return false; // their Discord settings refuse DMs from the server: not an error on our side
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: Discord direct message failed: ' . $ex->getMessage());
        return false;
    }
}

/**
 * Sends one Discord DM now. Returns true when sent, false when it never can be (not linked any more,
 * or their Discord settings refuse DMs from the server). Throws RuntimeException when it's worth
 * trying again later (Discord busy, rate limited or unreachable).
 */
function deliver_discord_dm(int $userId, string $title, string $body, string $url, bool $retried = false): bool
{
    $member = discord_dm_member($userId);
    if (!$member || !discord_dm_ready()) {
        return false;
    }
    $auth = 'Bot ' . discord_settings()['bot_token'];
    $channel = (string) ($member['discord_dm_channel'] ?? '');
    if (!discord_id_valid($channel)) {
        [$status, $data, $retryAfter] = discord_http('POST', '/users/@me/channels', $auth, null, ['recipient_id' => (string) $member['discord_id']]);
        if ($status === 429 || $status >= 500 || $status === 0) {
            throw new RuntimeException('Discord is busy (HTTP ' . $status . ($retryAfter ? ', retry in ' . $retryAfter . 's' : '') . ')');
        }
        $channel = (string) ($data['id'] ?? '');
        if ($status !== 200 || !discord_id_valid($channel)) {
            return false;
        }
        db()->prepare('UPDATE users SET discord_dm_channel = ? WHERE id = ?')->execute([$channel, $userId]);
    }
    [$status, $data, $retryAfter] = discord_http('POST', '/channels/' . $channel . '/messages', $auth, null, [
        'content' => discord_dm_text($title, $body, $url),
        'allowed_mentions' => ['parse' => []], // never pings anyone
    ]);
    if ($status === 200) {
        return true;
    }
    if ($status === 429 || $status >= 500 || $status === 0) {
        throw new RuntimeException('Discord is busy (HTTP ' . $status . ($retryAfter ? ', retry in ' . $retryAfter . 's' : '') . ')');
    }
    if ($status === 404 && !$retried) { // the remembered channel has gone: open a new one, once
        db()->prepare('UPDATE users SET discord_dm_channel = NULL WHERE id = ?')->execute([$userId]);
        return deliver_discord_dm($userId, $title, $body, $url, true);
    }
    if ((int) ($data['code'] ?? 0) === DISCORD_CANNOT_DM) {
        throw new DomainException('cannot_dm'); // their Discord privacy settings; only the test button reports it
    }
    return false;
}

