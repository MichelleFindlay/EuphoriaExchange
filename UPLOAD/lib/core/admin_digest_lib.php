<?php
declare(strict_types=1);

/*
 * The weekly admin digest: one email to each site admin on Monday morning (with the daily job,
 * from DAILY_JOB_HOUR site time), summing up the week: new members and listings, what's waiting
 * for the team (members, listings, organisations, open reports), messages that failed to send,
 * Site health problems and whether an update is available. Each admin can switch it off for
 * themselves on Admin → Overview (users.admin_digest). It needs email and cron; without cron it
 * waits, like the other daily jobs.
 */

const ADMIN_DIGEST_WEEKDAY = 1; // Monday (ISO-8601: 1 = Monday … 7 = Sunday)

/** True when this week's digest is due: on or after Monday's daily-job hour, and not yet sent this week. */
function admin_digest_due(?int $now = null, ?string $lastWeek = null): bool
{
    $at = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(site_tz());
    $lastWeek ??= (string) (setting('admin_digest_week') ?? '');
    $daysIn = (int) $at->format('N') - ADMIN_DIGEST_WEEKDAY;
    $pastSendTime = $daysIn > 0 || ($daysIn === 0 && (int) $at->format('G') >= DAILY_JOB_HOUR);
    return $pastSendTime && $lastWeek !== $at->format('o-W');
}

/** What the digest reports, counted now. Every key is a number, except 'health' and 'update'. */
function admin_digest_summary(): array
{
    $count = static function (string $sql): int {
        try {
            return (int) db()->query($sql)->fetchColumn();
        } catch (PDOException) {
            return 0;
        }
    };
    $oldestReport = '';
    try {
        $oldestReport = (string) (db()->query("SELECT MIN(created_at) FROM member_reports WHERE status = 'open'")->fetchColumn() ?: '');
    } catch (PDOException) {
    }
    $health = [];
    foreach (site_health_checks() as $check) {
        if ($check['status'] !== 'ok') {
            $health[] = ($check['status'] === 'fail' ? 'Not working: ' : 'Worth a look: ') . $check['label'];
        }
    }
    $release = app_update_cached_release();
    return [
        'new_members' => $count("SELECT COUNT(*) FROM users WHERE is_system = 0 AND created_at > UTC_TIMESTAMP() - INTERVAL 7 DAY"),
        'new_listings' => $count("SELECT COUNT(*) FROM listings WHERE status <> 'draft' AND created_at > UTC_TIMESTAMP() - INTERVAL 7 DAY"),
        'exchanges' => $count("SELECT COUNT(*) FROM meetup_proposals WHERE status = 'completed' AND updated_at > UTC_TIMESTAMP() - INTERVAL 7 DAY"),
        'members_waiting' => pending_member_count(),
        'listings_waiting' => pending_count(),
        'organisations_waiting' => function_exists('pending_organisation_count') ? pending_organisation_count() : 0,
        'open_reports' => $count("SELECT COUNT(*) FROM member_reports WHERE status = 'open'"),
        'unclaimed_reports' => $count("SELECT COUNT(*) FROM member_reports WHERE status = 'open' AND claimed_by IS NULL"),
        'oldest_report_days' => $oldestReport !== '' ? max(0, (int) floor((time() - strtotime($oldestReport . ' UTC')) / 86400)) : 0,
        'failed_messages' => outbox_stats()['failed'],
        'cron_running' => cron_running() ? 1 : 0,
        'health' => $health,
        'update' => $release && app_update_is_newer($release) ? (string) $release['tag_name'] : '',
    ];
}

/** The email's text from a summary (admin_digest_summary()), for $name (the admin). */
function admin_digest_text(array $s, string $name, string $siteName, string $adminUrl): string
{
    $plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
    $waiting = array_filter([
        $s['members_waiting'] ? $plural($s['members_waiting'], 'member to approve', 'members to approve') : '',
        $s['listings_waiting'] ? $plural($s['listings_waiting'], 'listing to review', 'listings to review') : '',
        $s['organisations_waiting'] ? $plural($s['organisations_waiting'], 'organisation to approve', 'organisations to approve') : '',
        $s['open_reports'] ? $plural($s['open_reports'], 'open report', 'open reports')
            . ($s['unclaimed_reports'] ? ' (' . $s['unclaimed_reports'] . ' not claimed by anyone)' : '')
            . ($s['oldest_report_days'] >= 2 ? ', the oldest from ' . $s['oldest_report_days'] . ' days ago' : '') : '',
    ]);
    $site = array_filter([
        $s['failed_messages'] ? $plural($s['failed_messages'], 'email or alert', 'emails or alerts') . ' failed to send.' : '',
        $s['cron_running'] ? '' : 'Cron isn\'t running, so reminders and digests are waiting.',
        $s['update'] !== '' ? 'An update is available: ' . $s['update'] . '.' : '',
        ...$s['health'],
    ]);
    $lines = ["Hi {$name},", '', "Here's your weekly summary of {$siteName}.", '', 'The last 7 days:',
        '- ' . $plural($s['new_members'], 'new member', 'new members'),
        '- ' . $plural($s['new_listings'], 'new listing', 'new listings'),
        '- ' . $plural($s['exchanges'], 'hand-over confirmed', 'hand-overs confirmed'), ''];
    $lines[] = $waiting ? 'Waiting for the team:' : 'Nothing is waiting for the team.';
    foreach ($waiting as $line) {
        $lines[] = '- ' . $line;
    }
    $lines[] = '';
    $lines[] = $site ? 'The site:' : 'The site: all clear.';
    foreach ($site as $line) {
        $lines[] = '- ' . $line;
    }
    array_push($lines, '', 'Admin: ' . $adminUrl, '',
        'You get this because you\'re an admin. To stop it, switch off "Weekly summary email" on Admin → Overview.', '', $siteName);
    return implode("\n", $lines) . "\n";
}

/** Sends the digest to every admin who wants it. Returns how many emails were sent (or queued). */
function send_admin_digest(?int $onlyUserId = null): int
{
    if (!mail_enabled()) {
        return 0;
    }
    $summary = admin_digest_summary();
    $sql = 'SELECT id, email, display_name FROM users WHERE is_admin = 1 AND is_banned = 0 AND is_system = 0';
    $params = [];
    if ($onlyUserId !== null) {
        $sql .= ' AND id = ?';
        $params[] = $onlyUserId;
    } else {
        $sql .= ' AND admin_digest = 1';
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $sent = 0;
    $siteName = site_name();
    foreach ($stmt->fetchAll() as $admin) {
        $body = admin_digest_text($summary, (string) $admin['display_name'], $siteName, site_url('admin'));
        if (send_email((string) $admin['email'], "Your weekly summary | {$siteName}", $body)) {
            $sent++;
        }
    }
    return $sent;
}

/** Cron: sends this week's digest once it's due. Returns a line for the cron report, or ''. */
function admin_digest_run_if_due(): string
{
    if (!admin_digest_due()) {
        return '';
    }
    // Marked first, so a failure can't make it send again every minute.
    set_setting('admin_digest_week', (new DateTimeImmutable('now', site_tz()))->format('o-W'));
    try {
        $sent = send_admin_digest();
        return $sent ? "Weekly admin summary: sent to {$sent}." : '';
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: weekly admin summary failed: ' . $ex->getMessage());
        return 'Weekly admin summary failed: ' . $ex->getMessage();
    }
}
