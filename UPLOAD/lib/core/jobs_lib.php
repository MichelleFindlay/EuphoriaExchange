<?php
declare(strict_types=1);

/*
 * Background tasks run by cron.php: sending queued emails, push alerts and community chat posts,
 * the daily notifications job, and tidying up old records.
 *
 * While cron is running (it has checked in during the last few minutes), emails and
 * push alerts are added to the outbox and sent in the background, so pages stay fast
 * and a slow mail server can't hold anyone up. If cron isn't set up, or stops, they're
 * sent straight away as before, so nothing silently stops arriving.
 */

const CRON_ALIVE_MINUTES = 10;   // cron counts as running if it checked in this recently
const OUTBOX_MAX_ATTEMPTS = 5;
const OUTBOX_BATCH = 100;        // most messages sent per cron run
const CRON_TIME_BUDGET = 50;     // seconds per run, so runs don't overlap a 1-minute schedule
const DAILY_JOB_HOUR = 8;        // the daily job runs on the first cron run from 08:00 (site time)

/** True while code is running inside cron.php (or "Run now" in admin). */
function in_cron(): bool
{
    return defined('EUPHORIA_CRON');
}

/** True when cron has checked in recently, so queued messages will be sent soon. */
function cron_running(): bool
{
    $last = setting('cron_last_run') ?? '';
    return $last !== '' && strtotime($last . ' UTC') > time() - CRON_ALIVE_MINUTES * 60;
}

/** Whether a message should go to the outbox (true) or be sent right now (false). */
function should_queue(): bool
{
    return !in_cron() && cron_running();
}

/** The secret for the cron web address (created the first time it's needed). */
function cron_key(): string
{
    $key = setting('cron_key') ?? '';
    if ($key === '') {
        $key = bin2hex(random_bytes(24));
        set_setting('cron_key', $key);
    }
    return $key;
}

/** Adds an email or push alert to the outbox. */
function queue_job(string $kind, array $payload): bool
{
    try {
        db()->prepare('INSERT INTO outbox (kind, payload) VALUES (?, ?)')
            ->execute([$kind, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        return true;
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: could not queue ' . $kind . ': ' . $ex->getMessage());
        return false;
    }
}

/** Sends one outbox item. Throws RuntimeException with the reason if it should be retried. */
function deliver_job(array $job): void
{
    $p = json_decode((string) $job['payload'], true);
    if (!is_array($p)) {
        throw new RuntimeException('Unreadable outbox item');
    }
    if ($job['kind'] === 'chat') {
        deliver_chat($p);
        return;
    }
    if ($job['kind'] === 'launch') { // "we're open", to someone who pre-registered or is on the launch list (prelaunch_lib.php)
        try {
            isset($p['user_id']) ? prelaunch_deliver_member((int) $p['user_id']) : prelaunch_deliver((int) ($p['signup_id'] ?? 0));
        } catch (DomainException) {
            // their Discord settings refuse messages now; nothing to retry
        }
        return;
    }
    if ($job['kind'] === 'discord') {
        // A member whose Discord settings refuse DMs counts as done, not as something to retry.
        try {
            deliver_discord_dm((int) $p['user_id'], (string) $p['title'], (string) $p['body'], (string) $p['url'],
                is_string($p['category'] ?? null) ? $p['category'] : null);
        } catch (DomainException) {
            // can't be sent to them; nothing to retry
        }
        return;
    }
    if ($job['kind'] === 'email') {
        if (!mail_enabled()) {
            throw new RuntimeException('Email is switched off in admin → E-mail');
        }
        [$cfg, $subject, $body] = prepare_email((string) $p['to'], (string) $p['subject'], (string) $p['body']);
        send_with_transport($cfg, (string) $p['to'], $subject, $body);
        return;
    }
    // Push: "nothing to send to" (the member turned push off) counts as done, not a failure.
    if (push_user_has_subscriptions((int) $p['user_id'])
        && !deliver_push_now((int) $p['user_id'], (string) $p['title'], (string) $p['body'], (string) $p['url'], (string) $p['tag'])
        && push_user_has_subscriptions((int) $p['user_id'])) {
        throw new RuntimeException('No device accepted the push alert');
    }
}

/** Sends due outbox items until the batch or time budget runs out. Returns [sent, retrying, failed]. */
function process_outbox(float $deadline): array
{
    $sent = $retry = $failed = 0;
    $markSent = db()->prepare("UPDATE outbox SET status = 'sent', sent_at = UTC_TIMESTAMP(), attempts = attempts + 1, last_error = '' WHERE id = ?");
    $markRetry = db()->prepare('UPDATE outbox SET attempts = attempts + 1, last_error = ?, run_after = UTC_TIMESTAMP() + INTERVAL ? MINUTE WHERE id = ?');
    $markFailed = db()->prepare("UPDATE outbox SET status = 'failed', attempts = attempts + 1, last_error = ? WHERE id = ?");

    $jobs = db()->query(
        "SELECT * FROM outbox WHERE status = 'queued' AND run_after <= UTC_TIMESTAMP() ORDER BY id LIMIT " . OUTBOX_BATCH
    )->fetchAll();
    foreach ($jobs as $job) {
        if (microtime(true) > $deadline) {
            break;
        }
        try {
            deliver_job($job);
            $markSent->execute([$job['id']]);
            $sent++;
        } catch (Throwable $ex) {
            $error = mb_substr($ex->getMessage(), 0, 500);
            if ((int) $job['attempts'] + 1 >= OUTBOX_MAX_ATTEMPTS) {
                $markFailed->execute([$error, $job['id']]);
                error_log('Euphoria Exchange: gave up sending outbox item ' . $job['id'] . ': ' . $error);
                $failed++;
            } else {
                // Wait longer each time: 2, 4, 8, 16 minutes.
                $markRetry->execute([$error, 2 ** ((int) $job['attempts'] + 1), $job['id']]);
                $retry++;
            }
        }
    }
    return [$sent, $retry, $failed];
}

/** Deletes records that are no longer needed. Returns how many rows went. */
function cron_cleanup(): int
{
    $n = 0;
    $steps = [
        "DELETE FROM outbox WHERE status = 'sent' AND sent_at < UTC_TIMESTAMP() - INTERVAL 30 DAY",
        "DELETE FROM outbox WHERE status = 'failed' AND created_at < UTC_TIMESTAMP() - INTERVAL 90 DAY",
        'DELETE FROM email_tokens WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 1 DAY',
        // The launch list (prelaunch_lib.php): addresses nobody confirmed, and people who've been told.
        'DELETE FROM launch_signups WHERE confirmed_at IS NULL AND created_at < UTC_TIMESTAMP() - INTERVAL ' . (defined('PRELAUNCH_UNCONFIRMED_DAYS') ? PRELAUNCH_UNCONFIRMED_DAYS : 7) . ' DAY',
        'DELETE FROM launch_signups WHERE notified_at < UTC_TIMESTAMP() - INTERVAL ' . (defined('PRELAUNCH_KEEP_DAYS') ? PRELAUNCH_KEEP_DAYS : 30) . ' DAY',
        'DELETE FROM login_attempts WHERE attempted_at < UTC_TIMESTAMP() - INTERVAL 1 DAY',
        'DELETE FROM typing_states WHERE typed_at < UTC_TIMESTAMP() - INTERVAL 1 DAY',
        // Daily view counts for listers' insights (insights_lib.php) only cover recent weeks.
        'DELETE FROM listing_view_days WHERE day < UTC_DATE() - INTERVAL ' . (defined('INSIGHTS_VIEW_DAYS_KEPT') ? INSIGHTS_VIEW_DAYS_KEPT : 90) . ' DAY',
        // Signed-in devices whose session has long since ended on its own.
        'DELETE FROM user_sessions WHERE last_seen_at < UTC_TIMESTAMP() - INTERVAL ' . (function_exists('device_idle_seconds') ? device_idle_seconds() : 90000) . ' SECOND',
    ];
    foreach ($steps as $sql) {
        try {
            $n += (int) db()->exec($sql);
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: cron cleanup step failed: ' . $ex->getMessage());
        }
    }
    return $n;
}

/** Runs the daily notifications job (send-search-digests.php) once a day. Returns its report, or ''. */
function run_daily_job_if_due(bool $force = false): string
{
    $today = (new DateTimeImmutable('now', site_tz()))->format('Y-m-d');
    $hour = (int) (new DateTimeImmutable('now', site_tz()))->format('G');
    if (!$force && ((setting('daily_job_last_date') ?? '') === $today || $hour < DAILY_JOB_HOUR)) {
        return '';
    }
    // Marked before running, so a crash can't make it repeat (and re-send) every minute.
    set_setting('daily_job_last_date', $today);
    ob_start();
    try {
        include dirname(__DIR__, 2) . '/tools/send-search-digests.php';
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: daily job failed: ' . $ex->getMessage());
        echo 'Daily job failed: ' . $ex->getMessage();
    }
    return trim((string) ob_get_clean());
}

/**
 * One cron run. Returns a short report. Only one run happens at a time;
 * a second one started meanwhile just exits.
 */
function run_cron(bool $forceDaily = false): string
{
    if (!defined('EUPHORIA_CRON')) {
        define('EUPHORIA_CRON', true);
    }
    @set_time_limit(CRON_TIME_BUDGET + 30);
    $deadline = microtime(true) + CRON_TIME_BUDGET;
    if ((int) db()->query("SELECT GET_LOCK('euphoria-cron', 0)")->fetchColumn() !== 1) {
        return 'Another cron run is still going, so this one stopped.';
    }
    try {
        set_setting('cron_last_run', gmdate('Y-m-d H:i:s'));
        $launchQueued = 0;
        try {
            $launchQueued = prelaunch_announce_scan(); // before the outbox, so they go out in this run
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: launch messages failed: ' . $ex->getMessage());
        }
        [$sent, $retry, $failed] = process_outbox($deadline);
        $report = "Outbox: {$sent} sent, {$retry} will retry, {$failed} gave up.";
        if ($launchQueued) {
            $report .= " Launch messages: {$launchQueued} people told.";
        }
        try {
            if (wanted_enabled() && ($matches = wanted_match_scan())) {
                $report .= " Wanted posts: {$matches} new match(es).";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: wanted match scan failed: ' . $ex->getMessage());
        }
        try {
            if ($checkins = meetup_checkin_scan()) {
                $report .= " Meet-up check-ins: {$checkins} sent.";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: meet-up check-in scan failed: ' . $ex->getMessage());
        }
        try {
            if ($searchAlerts = saved_search_alert_scan()) {
                $report .= " Saved-search alerts: {$searchAlerts} sent.";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: saved search alerts failed: ' . $ex->getMessage());
        }
        try {
            // Daily Discord role re-checks, a batch at a time.
            [$discordChecked, $discordApproved, $discordSentBack] = discord_recheck_scan($deadline - 10);
            if ($discordChecked) {
                $report .= " Discord roles: {$discordChecked} checked, {$discordApproved} approved, {$discordSentBack} sent back for approval.";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: Discord role re-check failed: ' . $ex->getMessage());
        }
        try {
            if ($reminders = meetup_reminder_scan()) {
                $report .= " Meet-up reminders: {$reminders} sent.";
            }
            if ($eveReminders = meetup_eve_reminder_scan()) {
                $report .= " Evening-before meet-up reminders: {$eveReminders} sent.";
            }
            if ($endedReservations = reservation_expiry_scan()) {
                $report .= " Reservations ended: {$endedReservations}.";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: meet-up reminders failed: ' . $ex->getMessage());
        }
        try {
            if ($purged = purge_removed_listings()) {
                $report .= " Removed listings: {$purged} cleaned up.";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: cleaning up removed listings failed: ' . $ex->getMessage());
        }
        try {
            if ($breaksEnded = end_finished_breaks()) {
                $report .= " Take a break: {$breaksEnded} ended on their return date.";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: ending breaks failed: ' . $ex->getMessage());
        }
        try {
            if ($remindedOffers = offer_reminder_scan()) {
                $report .= " Offers: {$remindedOffers} reminded about before they run out.";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: offer reminders failed: ' . $ex->getMessage());
        }
        try {
            if ($bookReminders = book_reminder_scan()) { // loans already running carry on if the Booknook is switched off
                $report .= " Books: {$bookReminders} due-back reminders sent.";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: book reminders failed: ' . $ex->getMessage());
        }
        try {
            if ($expiredOffers = expire_old_offers()) {
                $report .= " Offers: {$expiredOffers} expired.";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: expiring offers failed: ' . $ex->getMessage());
        }
        try {
            // Smaller photo copies, a few per run so cron stays quick.
            if (microtime(true) < $deadline - 10 && ($copies = make_missing_photo_copies($deadline - 5, 25))) {
                $report .= " Photo copies: {$copies} made.";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: making photo copies failed: ' . $ex->getMessage());
        }
        try {
            // After the scans above, so reservations and breaks that just ended show in Discord too.
            if (microtime(true) < $deadline - 10 && ($chatPosts = chat_posts_sync($deadline - 5))) {
                $report .= " Discord posts: {$chatPosts} updated.";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: updating Discord posts failed: ' . $ex->getMessage());
        }
        $cleaned = cron_cleanup();
        if ($cleaned) {
            $report .= " Tidied {$cleaned} old record(s).";
        }
        $daily = run_daily_job_if_due($forceDaily);
        if ($daily !== '') {
            $report .= ' Daily job: ' . $daily;
        }
        try {
            if ($quietSummaries = quiet_summaries_run()) {
                $report .= " Quiet hours: {$quietSummaries} summed up.";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: quiet hours summaries failed: ' . $ex->getMessage());
        }
        try {
            if (function_exists('swap_match_alerts_run') && microtime(true) < $deadline - 10 && ($swapAlerts = swap_match_alerts_run($deadline - 5))) {
                $report .= " Swap matches: {$swapAlerts} told.";
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: swap match alerts failed: ' . $ex->getMessage());
        }
        $digest = admin_digest_run_if_due();
        if ($digest !== '') {
            $report .= ' ' . $digest;
        }
        $updateReport = app_update_run_automatic();
        if ($updateReport !== '') {
            $report .= ' ' . $updateReport;
        }
        set_setting('cron_last_report', mb_substr($report, 0, 1000));
        return $report;
    } finally {
        db()->query("SELECT RELEASE_LOCK('euphoria-cron')");
    }
}

/** Numbers for the admin panel. */
function outbox_stats(): array
{
    $row = db()->query(
        "SELECT SUM(status = 'queued') AS queued, SUM(status = 'failed') AS failed,
                SUM(status = 'sent' AND sent_at > UTC_TIMESTAMP() - INTERVAL 1 DAY) AS sent_today
         FROM outbox"
    )->fetch();
    return array_map('intval', $row ?: ['queued' => 0, 'failed' => 0, 'sent_today' => 0]);
}
