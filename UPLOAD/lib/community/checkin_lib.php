<?php
declare(strict_types=1);

/*
 * The check-in after a meet-up. About an hour after an agreed meet-up time, both members
 * are asked privately "Did it go OK?": Yes, It didn't happen, or Report a problem.
 * Answers are stored on the meet-up plan (proposer_checkin / recipient_checkin) and never
 * shown to the other member. "Yes" also confirms the exchange complete and offers
 * "This swap went well"; "Report a problem" opens a report with the details filled in.
 * Drop-offs (dropoff_lib.php) aren't meetings, so they get no reminders or check-in.
 */

const CHECKIN_DELAY_MINUTES = 60;   // how long after the meet-up time to ask
const CHECKIN_WINDOW_DAYS = 14;     // after this, the question is no longer shown
const CHECKIN_SCAN_MINUTES = 5;     // fallback scan interval when cron isn't running
const CHECKIN_ANSWERS = ['ok', 'missed', 'problem'];

/** The check-in column for this member on a meet-up plan, or null if they aren't part of it. */
function checkin_column(array $proposal, int $userId): ?string
{
    return match ($userId) {
        (int) $proposal['proposer_id'] => 'proposer_checkin',
        (int) $proposal['recipient_id'] => 'recipient_checkin',
        default => null,
    };
}

/** True when this member should be asked how the meet-up went. */
function checkin_due(array $proposal, int $userId, ?int $now = null): bool
{
    $column = checkin_column($proposal, $userId);
    if ($column === null || ($proposal[$column] ?? null) !== null || ($proposal['handover'] ?? 'meet') !== 'meet'
        || !in_array($proposal['status'], ['accepted', 'completed'], true)) {
        return false;
    }
    $startsAt = strtotime($proposal['starts_at'] . ' UTC');
    $now ??= time();
    return $startsAt <= $now - CHECKIN_DELAY_MINUTES * 60 && $startsAt >= $now - CHECKIN_WINDOW_DAYS * 86400;
}

/** Saves a member's answer (only the first one counts). */
function record_checkin(int $proposalId, int $userId, string $answer): void
{
    if (!in_array($answer, CHECKIN_ANSWERS, true)) {
        return;
    }
    $stmt = db()->prepare('SELECT proposer_id, recipient_id FROM meetup_proposals WHERE id = ?');
    $stmt->execute([$proposalId]);
    $proposal = $stmt->fetch();
    $column = $proposal ? checkin_column($proposal, $userId) : null;
    if ($column !== null) {
        // The column name comes from checkin_column(), never from the request.
        db()->prepare("UPDATE meetup_proposals SET {$column} = ? WHERE id = ? AND {$column} IS NULL")->execute([$answer, $proposalId]);
    }
}

/**
 * Sends the check-in question (an in-app notification and a push alert) for meet-ups that
 * happened about an hour ago. Each plan is only asked about once. Returns how many plans.
 */
function meetup_checkin_scan(): int
{
    $rows = db()->query(
        "SELECT p.id, p.listing_id, p.proposer_id, p.recipient_id, l.title
         FROM meetup_proposals p JOIN listings l ON l.id = p.listing_id
         WHERE p.status IN ('accepted', 'completed') AND p.checkin_sent_at IS NULL AND p.handover = 'meet'
           AND p.starts_at <= UTC_TIMESTAMP() - INTERVAL " . CHECKIN_DELAY_MINUTES . " MINUTE
           AND p.starts_at >= UTC_TIMESTAMP() - INTERVAL 2 DAY
         ORDER BY p.starts_at LIMIT 100"
    )->fetchAll();
    $mark = db()->prepare('UPDATE meetup_proposals SET checkin_sent_at = UTC_TIMESTAMP() WHERE id = ? AND checkin_sent_at IS NULL');
    $sent = 0;
    foreach ($rows as $p) {
        $mark->execute([(int) $p['id']]);
        if (!$mark->rowCount()) {
            continue; // another run got there first
        }
        $sent++;
        $people = [(int) $p['proposer_id'] => (int) $p['recipient_id'], (int) $p['recipient_id'] => (int) $p['proposer_id']];
        if (member_blocked_between((int) $p['proposer_id'], (int) $p['recipient_id'])) {
            continue;
        }
        foreach ($people as $userId => $otherId) {
            $url = 'messages?listing=' . (int) $p['listing_id'] . '&with=' . $otherId . '#checkin';
            $body = "Did your meet-up about “{$p['title']}” go OK? Let us know privately.";
            try {
                create_notification($userId, 'meetup_checkin', 'How did your meet-up go?', $body, $url);
                send_push_to_user($userId, 'How did your meet-up go?', 'Let us know privately how your meet-up went.', $url, 'checkin-' . (int) $p['id']);
            } catch (Throwable $ex) {
                error_log('Euphoria Exchange: meet-up check-in could not be sent for plan ' . (int) $p['id'] . ': ' . $ex->getMessage());
            }
        }
    }
    set_setting('checkin_scan_last', gmdate('Y-m-d H:i:s'));
    return $sent;
}

/** How long before an agreed meet-up both people get a reminder. */
const MEETUP_REMINDER_MINUTES = 120;

/**
 * Reminds both people about an agreed (accepted) meet-up coming up in the next couple of hours,
 * with the time, the place and a safety tip. Each plan is reminded about once. Returns how many plans.
 */
function meetup_reminder_scan(): int
{
    $rows = db()->query(
        "SELECT p.id, p.listing_id, p.proposer_id, p.recipient_id, p.starts_at, p.location, l.title
         FROM meetup_proposals p JOIN listings l ON l.id = p.listing_id
         WHERE p.status = 'accepted' AND p.reminder_sent_at IS NULL AND p.handover = 'meet'
           AND p.starts_at > UTC_TIMESTAMP() AND p.starts_at <= UTC_TIMESTAMP() + INTERVAL " . MEETUP_REMINDER_MINUTES . " MINUTE
         ORDER BY p.starts_at LIMIT 100"
    )->fetchAll();
    $mark = db()->prepare('UPDATE meetup_proposals SET reminder_sent_at = UTC_TIMESTAMP() WHERE id = ? AND reminder_sent_at IS NULL');
    $sent = 0;
    foreach ($rows as $p) {
        $mark->execute([(int) $p['id']]);
        if (!$mark->rowCount() || member_blocked_between((int) $p['proposer_id'], (int) $p['recipient_id'])) {
            continue; // another run got there first, or one of them has since blocked the other
        }
        $sent++;
        $when = meetup_proposal_when((string) $p['starts_at']);
        $people = [(int) $p['proposer_id'] => (int) $p['recipient_id'], (int) $p['recipient_id'] => (int) $p['proposer_id']];
        foreach ($people as $userId => $otherId) {
            $url = 'messages?listing=' . (int) $p['listing_id'] . '&with=' . $otherId . '#meetup-proposals';
            $body = "Your meet-up about “{$p['title']}” is on {$when} at {$p['location']}. "
                . 'Meet somewhere public, tell a friend where you\'re going, and trust your instincts: it\'s fine to leave.';
            try {
                create_notification($userId, 'meetup_reminder', 'Meet-up coming up', $body, $url);
                send_push_to_user($userId, 'Meet-up coming up', "{$when} at {$p['location']}. Meet somewhere public and tell a friend.", $url, 'reminder-' . (int) $p['id']);
            } catch (Throwable $ex) {
                error_log('Euphoria Exchange: meet-up reminder could not be sent for plan ' . (int) $p['id'] . ': ' . $ex->getMessage());
            }
        }
    }
    return $sent;
}

/** From what time (site time) the evening-before reminder goes. */
const MEETUP_EVE_REMINDER_HOUR = 18;

/**
 * When the "Meet-up tomorrow" reminder for a plan starting at $startsAt (UTC) is due, in UTC:
 * 6pm site time the day before. Plans agreed after then don't get one (they were just made).
 */
function meetup_eve_reminder_at(string $startsAt): DateTimeImmutable
{
    $start = (new DateTimeImmutable($startsAt, new DateTimeZone('UTC')))->setTimezone(site_tz());
    return $start->modify('-1 day')->setTime(MEETUP_EVE_REMINDER_HOUR, 0)->setTimezone(new DateTimeZone('UTC'));
}

/**
 * The evening before an agreed meet-up, both people get "Meet-up tomorrow" with the time, the
 * place and a link to add it to their calendar. Once per plan; plans made that evening or
 * later are left to the reminder shortly before. Returns how many plans.
 */
function meetup_eve_reminder_scan(?int $now = null): int
{
    $now = $now ?? time();
    $stmt = db()->prepare(
        "SELECT p.id, p.listing_id, p.proposer_id, p.recipient_id, p.starts_at, p.location, p.created_at, p.updated_at, l.title
         FROM meetup_proposals p JOIN listings l ON l.id = p.listing_id
         WHERE p.status = 'accepted' AND p.eve_reminder_sent_at IS NULL AND p.reminder_sent_at IS NULL AND p.handover = 'meet'
           AND p.starts_at > ? AND p.starts_at <= ?
         ORDER BY p.starts_at LIMIT 200"
    );
    $stmt->execute([gmdate('Y-m-d H:i:s', $now + MEETUP_REMINDER_MINUTES * 60), gmdate('Y-m-d H:i:s', $now + 36 * 3600)]);
    $mark = db()->prepare('UPDATE meetup_proposals SET eve_reminder_sent_at = UTC_TIMESTAMP() WHERE id = ? AND eve_reminder_sent_at IS NULL');
    $sent = 0;
    foreach ($stmt->fetchAll() as $p) {
        $due = meetup_eve_reminder_at((string) $p['starts_at'])->getTimestamp();
        if ($now < $due) {
            continue; // not this evening yet
        }
        $mark->execute([(int) $p['id']]);
        // Agreed after the reminder time (the latest change to the plan is when it was accepted): no need.
        if (!$mark->rowCount() || strtotime($p['updated_at'] . ' UTC') >= $due
            || member_blocked_between((int) $p['proposer_id'], (int) $p['recipient_id'])) {
            continue;
        }
        $sent++;
        $when = meetup_proposal_when((string) $p['starts_at']);
        $people = [(int) $p['proposer_id'] => (int) $p['recipient_id'], (int) $p['recipient_id'] => (int) $p['proposer_id']];
        foreach ($people as $userId => $otherId) {
            $url = 'messages?listing=' . (int) $p['listing_id'] . '&with=' . $otherId . '#meetup-proposals';
            $body = "Your meet-up about “{$p['title']}” is tomorrow: {$when} at {$p['location']}. "
                . 'Open the conversation to add it to your calendar, or let them know if plans change.';
            try {
                create_notification($userId, 'meetup_reminder', 'Meet-up tomorrow', $body, $url);
                send_push_to_user($userId, 'Meet-up tomorrow', "{$when} at {$p['location']}.", $url, 'eve-reminder-' . (int) $p['id']);
            } catch (Throwable $ex) {
                error_log('Euphoria Exchange: evening meet-up reminder could not be sent for plan ' . (int) $p['id'] . ': ' . $ex->getMessage());
            }
        }
    }
    return $sent;
}

/** When cron isn't running, check every few minutes during normal browsing instead. */
function maybe_run_checkin_scan(): void
{
    if ((function_exists('demo_active') && demo_active()) || (function_exists('cron_running') && cron_running())) {
        return;
    }
    $last = setting('checkin_scan_last') ?? '';
    if ($last !== '' && strtotime($last . ' UTC') > time() - CHECKIN_SCAN_MINUTES * 60) {
        return;
    }
    try {
        set_setting('checkin_scan_last', gmdate('Y-m-d H:i:s')); // first, so parallel page views don't all scan
        meetup_checkin_scan();
        meetup_reminder_scan();
        meetup_eve_reminder_scan();
        reservation_expiry_scan(); // reservations whose time is up: live again
        offer_reminder_scan(); // offers about to run out
        purge_removed_listings(); // removals that can no longer be undone
    } catch (Throwable $ex) {
        error_log('Euphoria Exchange: meet-up check-in scan failed: ' . $ex->getMessage());
    }
}
