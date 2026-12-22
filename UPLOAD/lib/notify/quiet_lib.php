<?php
declare(strict_types=1);

/*
 * Quiet hours: a member chooses times (site time, such as 22:00 to 07:00) with no push alerts and
 * no Discord direct messages. Notifications still arrive on the site as usual; the alerts are
 * only held back, counted in users.quiet_held, and once quiet hours end, cron sends one alert
 * summing them up ("5 notifications while it was quiet"). Opening the notifications page clears
 * the count, since they've been seen. Emails aren't affected: they're never instant pings.
 */

const QUIET_SUMMARY_TAG = 'quiet-summary';

function quiet_hours_enabled(): bool
{
    return feature_on('quiet_hours');
}

/** True when 'H:i' (or 'H:i:s') $time is inside quiet hours from $from to $until, which may cross midnight. */
function quiet_time_inside(string $time, string $from, string $until): bool
{
    [$time, $from, $until] = [substr($time, 0, 5), substr($from, 0, 5), substr($until, 0, 5)];
    if ($from === $until) {
        return false; // no length at all
    }
    return $from < $until ? ($time >= $from && $time < $until) : ($time >= $from || $time < $until);
}

/** True when the member is in their quiet hours at $now (default: now). */
function in_quiet_hours(?array $member, ?int $now = null): bool
{
    $from = (string) ($member['quiet_from'] ?? '');
    $until = (string) ($member['quiet_until'] ?? '');
    if ($from === '' || $until === '' || !quiet_hours_enabled()) {
        return false;
    }
    $local = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(site_tz())->format('H:i');
    return quiet_time_inside($local, $from, $until);
}

/** "10pm to 7am", "9:30pm to 6:45am". */
function quiet_hours_label(string $from, string $until): string
{
    $twelve = static function (string $hm): string {
        [$h, $m] = array_map('intval', explode(':', substr($hm, 0, 5)));
        return ($h % 12 === 0 ? 12 : $h % 12) . ($m ? ':' . sprintf('%02d', $m) : '') . ($h < 12 ? 'am' : 'pm');
    };
    return $twelve($from) . ' to ' . $twelve($until);
}

/**
 * Called before a push alert (and Discord message) goes out: during the member's quiet hours it's
 * held back and counted instead, and this returns true. The summary itself always goes.
 */
function quiet_hold_push(int $userId, string $tag): bool
{
    if ($tag === QUIET_SUMMARY_TAG || !quiet_hours_enabled()) {
        return false;
    }
    try {
        $stmt = db()->prepare('SELECT quiet_from, quiet_until FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $member = $stmt->fetch();
        if (!$member || !in_quiet_hours($member)) {
            return false;
        }
        db()->prepare('UPDATE users SET quiet_held = LEAST(quiet_held + 1, 65000) WHERE id = ?')->execute([$userId]);
        return true;
    } catch (PDOException) {
        return false; // before the database upgrade: send as before
    }
}

/** The summary alert's wording for $held alerts. */
function quiet_summary_text(int $held): array
{
    return [
        $held === 1 ? '1 notification while it was quiet' : $held . ' notifications while it was quiet',
        'Your quiet hours have ended. Tap to see what arrived.',
    ];
}

/** Cron: sends one summary to each member whose quiet hours have ended with alerts held. Returns how many. */
function quiet_summaries_run(): int
{
    if (!quiet_hours_enabled()) {
        return 0;
    }
    try {
        $members = db()->query('SELECT id, quiet_from, quiet_until, quiet_held FROM users
                                WHERE quiet_held > 0 AND is_banned = 0 LIMIT 500')->fetchAll();
    } catch (PDOException) {
        return 0;
    }
    $sent = 0;
    $clear = db()->prepare('UPDATE users SET quiet_held = 0 WHERE id = ? AND quiet_held = ?');
    foreach ($members as $m) {
        if (in_quiet_hours($m)) {
            continue; // still quiet
        }
        $clear->execute([(int) $m['id'], (int) $m['quiet_held']]);
        if (!$clear->rowCount()) {
            continue; // cleared (or added to) meanwhile; picked up next run
        }
        [$title, $body] = quiet_summary_text((int) $m['quiet_held']);
        send_push_to_user((int) $m['id'], $title, $body, 'notifications', QUIET_SUMMARY_TAG);
        $sent++;
    }
    return $sent;
}

/** They've opened their notifications: nothing to sum up any more. */
function quiet_held_seen(int $userId): void
{
    try {
        db()->prepare('UPDATE users SET quiet_held = 0 WHERE id = ? AND quiet_held > 0')->execute([$userId]);
    } catch (PDOException) {
    }
}

/** Times offered in the quiet hours form: every half hour. */
function quiet_time_options(string $selected): string
{
    $html = '';
    for ($minutes = 0; $minutes < 24 * 60; $minutes += 30) {
        $hm = sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
        $html .= '<option value="' . $hm . '"' . (substr($selected, 0, 5) === $hm ? ' selected' : '') . '>'
            . e(explode(' to ', quiet_hours_label($hm, '00:00'))[0]) . '</option>';
    }
    return $html;
}
