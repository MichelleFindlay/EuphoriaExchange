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
function discord_authorize_url(string $state, string $scope = 'identify guilds.members.read'): string
{
    return 'https://discord.com/oauth2/authorize?' . http_build_query([
        'client_id' => discord_settings()['client_id'],
        'response_type' => 'code',
        'redirect_uri' => discord_redirect_uri(),
        'scope' => $scope,
        'state' => $state,
    ], '', '&', PHP_QUERY_RFC3986);
}

/** The biggest picture sent to Discord or Matrix (Discord takes up to 10 MB without Nitro). */
const DISCORD_ATTACHMENT_MAX = 8 * 1024 * 1024;

/**
 * A stored photo ready to attach to a Discord or Matrix message, or null if it can't be.
 * $size is 'small' (640px, for DM thumbnails) or 'medium' (1024px, for channel posts); until
 * that copy is made, the full photo is sent. Every stored photo was recompressed, or had its
 * metadata removed, when it was uploaded, so no location or camera details go with it.
 * Callers decide who may see it first.
 */
function discord_image_file(string $name, string $size, string $alt): ?array
{
    if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|gif)$/', $name) || !is_file(config('upload_dir') . '/' . $name)) {
        return null;
    }
    $path = photo_thumbnail_path($name, $size);
    $info = @getimagesize($path);
    $types = [IMAGETYPE_JPEG => ['image/jpeg', 'jpg'], IMAGETYPE_PNG => ['image/png', 'png'], IMAGETYPE_WEBP => ['image/webp', 'webp'], IMAGETYPE_GIF => ['image/gif', 'gif']];
    $bytes = (int) @filesize($path);
    if ($info === false || !isset($types[$info[2]]) || $bytes <= 0 || $bytes > DISCORD_ATTACHMENT_MAX) {
        return null;
    }
    $data = @file_get_contents($path);
    if (!is_string($data) || $data === '') {
        return null;
    }
    [$type, $extension] = $types[$info[2]];
    return [
        'filename' => 'photo.' . $extension, // never the stored name
        'type' => $type,
        'data' => $data,
        'width' => (int) $info[0],
        'height' => (int) $info[1],
        'alt' => mb_substr(trim($alt), 0, 1000),
    ];
}

/** A message with one picture, as Discord takes it: [Content-Type, body] (payload_json and files[0]). */
function discord_multipart(array $json, array $file): array
{
    $boundary = 'ee-' . bin2hex(random_bytes(16));
    $body = "--{$boundary}\r\n"
        . "Content-Disposition: form-data; name=\"payload_json\"\r\n"
        . "Content-Type: application/json\r\n\r\n"
        . json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\r\n"
        . "--{$boundary}\r\n"
        . 'Content-Disposition: form-data; name="files[0]"; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '', $file['filename']) . "\"\r\n"
        . 'Content-Type: ' . $file['type'] . "\r\n\r\n"
        . $file['data'] . "\r\n"
        . "--{$boundary}--\r\n";
    return ['multipart/form-data; boundary=' . $boundary, $body];
}

/**
 * Text with a backslash before Discord's formatting characters, so it shows as typed
 * (mentions are switched off separately, with allowed_mentions).
 */
function discord_escape(string $text): string
{
    return (string) preg_replace('/([\\\\*_~`|>#\[\]()])/u', '\\\\$1', trim($text));
}

/**
 * A request to Discord's API. Returns [HTTP status (0 if none), decoded JSON (or []), retry-after seconds].
 * $auth is a full Authorization value ("Bearer …", "Bot …" or "Basic …").
 */
function discord_http(string $method, string $path, string $auth, ?array $form = null, ?array $json = null, ?array $file = null): array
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
    } elseif ($json !== null && $file !== null) { // a message with a picture (discord_image_file())
        [$type, $content] = discord_multipart($json, $file);
        $headers[] = 'Content-Type: ' . $type;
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
 * Without $withRoles only who they are is read ('roles' is null), which needs just the "identify" scope.
 */
function discord_fetch_identity(string $code, bool $withRoles = true): array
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
        if (!$withRoles) {
            return ['id' => (string) $me['id'], 'username' => mb_substr((string) ($me['username'] ?? ''), 0, 40), 'roles' => null];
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
    $text = '**' . discord_escape($title) . '**' . ($body !== '' ? "\n" . discord_escape($body) : '');
    $text = mb_strimwidth($text, 0, DISCORD_DM_MAX - mb_strlen($url) - 2, '…');
    return $url !== '' ? $text . "\n" . $url : $text;
}

/** DM card colours, by the kind of notification (account and safety notices have none, so amber). */
const DISCORD_DM_COLOURS = [
    'messages' => 0xD6336C, 'checkins' => 0x2B8A3E, 'reminders' => 0x7048E8, 'listings' => 0x1C7ED6, 'wanted' => 0x0C8599,
    'searches' => 0x1C7ED6, 'favourites' => 0xD6336C, 'digest' => 0x868E96, 'announcements' => 0x7048E8, '' => 0xF08C00,
];

/** A neutral grey for discreet mode, so not even the colour says what it's about. */
const DISCORD_DM_DISCREET_COLOUR = 0x868E96;

/** The listing a notification link is about (listing?id=12, messages?listing=12&with=3), or 0. */
function discord_link_listing_id(string $url): int
{
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return 0;
    }
    $page = preg_replace('/\.php$/', '', basename((string) ($parts['path'] ?? '')));
    parse_str((string) ($parts['query'] ?? ''), $query);
    $id = match ($page) {
        'listing' => $query['id'] ?? '',
        'messages', 'organisation-messages' => $query['listing'] ?? '',
        default => '',
    };
    return is_string($id) && ctype_digit($id) && strlen($id) < 10 ? (int) $id : 0;
}

/**
 * What a DM's card shows about the listing its link is about: title, price or status, and a small
 * photo. Null in discreet mode, for links elsewhere, and for listings the member couldn't open
 * on the site (the same rules as photo.php).
 */
function discord_dm_listing_preview(int $userId, string $url): ?array
{
    if ($url === '' || !str_starts_with($url, site_url()) || (function_exists('discreet_by_user_id') && discreet_by_user_id($userId))) {
        return null;
    }
    $listingId = discord_link_listing_id($url);
    if ($listingId === 0) {
        return null;
    }
    try {
        $viewer = db()->prepare('SELECT * FROM users WHERE id = ?');
        $viewer->execute([$userId]);
        $viewer = $viewer->fetch() ?: null;
        $stmt = db()->prepare(
            'SELECT l.*, l.user_id AS owner_id, u.is_banned AS owner_banned, u.listings_paused_at AS owner_paused
             FROM listings l JOIN users u ON u.id = l.user_id WHERE l.id = ?'
        );
        $stmt->execute([$listingId]);
        $listing = $stmt->fetch() ?: null;
        if ($viewer === null || $listing === null || (members_only() && !is_approved($viewer))) {
            return null;
        }
        $blocked = !can_moderate($viewer) && (int) $viewer['id'] !== (int) $listing['owner_id']
            && member_blocked_between((int) $viewer['id'], (int) $listing['owner_id']);
        if (!listing_visible_to($listing, $viewer, $blocked)) {
            return null;
        }
        $status = match (true) {
            $listing['status'] === 'done' => 'Sold',
            !empty($listing['reserved']) => 'Reserved',
            default => '',
        };
        $photo = null;
        if (!empty($listing['photo'])) {
            $alt = db()->prepare('SELECT alt_text FROM listing_photos WHERE listing_id = ? AND file = ? LIMIT 1');
            $alt->execute([$listingId, $listing['photo']]);
            $description = trim((string) $alt->fetchColumn());
            $photo = discord_image_file((string) $listing['photo'], 'small', $description !== '' ? $description : 'Photo of ' . $listing['title']);
        }
        return [
            'title' => (string) $listing['title'],
            'detail' => implode(' · ', array_filter([chat_listing_price($listing), $status], static fn (string $part): bool => $part !== '')),
            'photo' => $photo,
        ];
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: the listing for a Discord direct message could not be read: ' . $ex->getMessage());
        return null;
    }
}

/**
 * A notification as a Discord message: the title in bold and the text (what Discord shows in its
 * own alerts), then a card linking to the page. When the notification is about a listing
 * ($preview, from discord_dm_listing_preview()) the card shows it with a small photo; otherwise
 * it says "Open on <site>". In discreet mode it's just "Open", grey, with no site name.
 */
function discord_dm_message(string $title, string $body, string $url, ?array $preview, bool $discreet, string $siteName, ?string $category = null): array
{
    $message = ['content' => discord_dm_text($title, $body, ''), 'allowed_mentions' => ['parse' => []]]; // never pings anyone
    if ($url === '') {
        return $message;
    }
    $embed = [
        'url' => $url,
        'color' => $discreet ? DISCORD_DM_DISCREET_COLOUR : (DISCORD_DM_COLOURS[$category ?? ''] ?? DISCORD_DM_COLOURS['']),
    ];
    if ($preview !== null && !$discreet) {
        $embed['title'] = mb_strimwidth(discord_escape($preview['title']), 0, 256, '…');
        if ($preview['detail'] !== '') {
            $embed['description'] = mb_strimwidth(discord_escape($preview['detail']), 0, 500, '…');
        }
        if ($preview['photo'] !== null) {
            $embed['thumbnail'] = ['url' => 'attachment://' . $preview['photo']['filename']];
            $message['attachments'] = [['id' => 0, 'filename' => $preview['photo']['filename'], 'description' => $preview['photo']['alt']]];
        }
    } else {
        $embed['title'] = $discreet ? 'Open' : mb_strimwidth('Open on ' . discord_escape($siteName), 0, 256, '…');
    }
    if (!$discreet) {
        $embed['footer'] = ['text' => mb_strimwidth($siteName, 0, 100, '…')];
    }
    $message['embeds'] = [$embed];
    return $message;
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
        return queue_job('discord', ['user_id' => $userId, 'title' => $title, 'body' => $body, 'url' => $url, 'category' => $category]);
    }
    try {
        return deliver_discord_dm($userId, $title, $body, $url, $category);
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
function deliver_discord_dm(int $userId, string $title, string $body, string $url, ?string $category = null, bool $retried = false): bool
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
    // Checked as it's sent, so a queued DM follows the member's discreet mode and what they can see now.
    $discreet = function_exists('discreet_by_user_id') && discreet_by_user_id($userId);
    $preview = $discreet ? null : discord_dm_listing_preview($userId, $url);
    $message = discord_dm_message($title, $body, $url, $preview, $discreet, site_name(), $category);
    $photo = isset($message['attachments']) ? $preview['photo'] : null;
    [$status, $data, $retryAfter] = discord_http('POST', '/channels/' . $channel . '/messages', $auth, null, $message, $photo);
    if (($status === 400 || $status === 413) && $photo !== null) { // Discord refused the picture: send the DM without it
        unset($message['attachments'], $message['embeds'][0]['thumbnail']);
        [$status, $data, $retryAfter] = discord_http('POST', '/channels/' . $channel . '/messages', $auth, null, $message);
    }
    if ($status === 200) {
        return true;
    }
    if ($status === 429 || $status >= 500 || $status === 0) {
        throw new RuntimeException('Discord is busy (HTTP ' . $status . ($retryAfter ? ', retry in ' . $retryAfter . 's' : '') . ')');
    }
    if ($status === 404 && !$retried) { // the remembered channel has gone: open a new one, once
        db()->prepare('UPDATE users SET discord_dm_channel = NULL WHERE id = ?')->execute([$userId]);
        return deliver_discord_dm($userId, $title, $body, $url, $category, true);
    }
    if ((int) ($data['code'] ?? 0) === DISCORD_CANNOT_DM) {
        throw new DomainException('cannot_dm'); // their Discord privacy settings; only the test button reports it
    }
    return false;
}

