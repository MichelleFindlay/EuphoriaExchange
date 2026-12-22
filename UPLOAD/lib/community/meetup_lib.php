<?php
declare(strict_types=1);

/*
 * Swap events and regular meeting places.
 *
 * Events are either one-off (optional start/end, stored in UTC) or repeating
 * (weekly, fortnightly or monthly on a weekday, with optional local times and
 * optional from/until dates). Places have no schedule.
 */

const MEETUP_KINDS = ['event' => 'Swap event', 'place' => 'Regular place'];

const REPEAT_RULES = [
    'none'        => "Doesn't repeat",
    'weekly'      => 'Every week',
    'fortnightly' => 'Every two weeks',
    'monthly'     => 'Every month',
];

const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

const MONTH_WEEKS = [1 => 'First', 2 => 'Second', 3 => 'Third', 4 => 'Fourth', 5 => 'Last'];

/** Meetups are public by default; when hidden, only approved members can see them. */
function can_view_meetups(): bool
{
    $user = current_user();
    return public_meetups_enabled() || ($user !== null && is_approved($user));
}

/** SQL condition for meetups people can still go to. */
const MEETUP_CURRENT_SQL = "(m.active = 1 AND (
    m.kind = 'place'
    OR (m.repeat_rule <> 'none' AND (m.repeat_until IS NULL OR m.repeat_until >= CURDATE()))
    OR (m.repeat_rule = 'none' AND (m.starts_at IS NULL OR COALESCE(m.ends_at, m.starts_at + INTERVAL 1 DAY) > UTC_TIMESTAMP()))
))";

/** Counts live listings from members in good standing. */
const MEETUP_LISTING_COUNT_SQL = "(SELECT COUNT(*) FROM listing_meetups lm
    JOIN listings l ON l.id = lm.listing_id JOIN users u ON u.id = l.user_id
    WHERE lm.meetup_id = m.id AND l.status = 'active' AND u.is_banned = 0 AND u.listings_paused_at IS NULL)";

/** Upcoming events (next date first, undated last), then places (A–Z). */
function current_meetups(): array
{
    $rows = db()->query(
        'SELECT m.*, ' . MEETUP_LISTING_COUNT_SQL . ' AS listing_count
         FROM meetups m WHERE ' . MEETUP_CURRENT_SQL . ' ORDER BY m.name'
    )->fetchAll();
    return sort_meetups($rows);
}

/** Every meetup, for the admin panel: current first, in date order. */
function all_meetups(): array
{
    $rows = db()->query(
        'SELECT m.*, ' . MEETUP_LISTING_COUNT_SQL . ' AS listing_count, ' . MEETUP_CURRENT_SQL . ' AS is_current
         FROM meetups m ORDER BY m.name'
    )->fetchAll();
    usort($rows, fn ($a, $b) => (int) $b['is_current'] <=> (int) $a['is_current']);
    $current = sort_meetups(array_filter($rows, fn ($m) => $m['is_current']));
    $past = array_filter($rows, fn ($m) => !$m['is_current']);
    return [...$current, ...$past];
}

function sort_meetups(array $rows): array
{
    $key = function (array $m): array {
        if ($m['kind'] === 'place') {
            return [2, 0, $m['name']];
        }
        $next = meetup_next($m);
        return $next ? [0, $next->getTimestamp(), $m['name']] : [1, 0, $m['name']];
    };
    usort($rows, fn ($a, $b) => $key($a) <=> $key($b));
    return array_values($rows);
}

function find_meetup(int $id): ?array
{
    $stmt = db()->prepare('SELECT m.*, ' . MEETUP_CURRENT_SQL . ' AS is_current FROM meetups m WHERE m.id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Meetups a listing is offered at. By default only ones people can still go to. */
function listing_meetups(int $listingId, bool $currentOnly = true): array
{
    $stmt = db()->prepare(
        'SELECT m.* FROM meetups m JOIN listing_meetups lm ON lm.meetup_id = m.id
         WHERE lm.listing_id = ?' . ($currentOnly ? ' AND ' . MEETUP_CURRENT_SQL : '')
    );
    $stmt->execute([$listingId]);
    return sort_meetups($stmt->fetchAll());
}

/** Upcoming site events with a definite start time, suitable for a chat proposal. */
function proposal_meetup_options(): array
{
    if (!can_view_meetups()) {
        return [];
    }
    $now = new DateTimeImmutable('now', site_tz());
    $limit = $now->modify('+1 year');
    $options = [];
    foreach (current_meetups() as $meetup) {
        if ($meetup['kind'] !== 'event' || ($meetup['repeat_rule'] !== 'none' && !$meetup['start_time'])) {
            continue;
        }
        $next = meetup_next($meetup);
        if (!$next || $next <= $now || $next > $limit || $meetup['location'] === '') {
            continue;
        }
        $meetup['proposal_starts_at'] = $next;
        $options[] = $meetup;
    }
    return $options;
}

function thread_meetup_proposals(int $listingId, int $firstUser, int $secondUser): array
{
    $stmt = db()->prepare(
        'SELECT p.*, proposer.display_name AS proposer_name, recipient.display_name AS recipient_name,
                EXISTS (SELECT 1 FROM messages pm WHERE pm.proposal_id = p.id) AS has_card
         FROM meetup_proposals p
         JOIN users proposer ON proposer.id = p.proposer_id
         JOIN users recipient ON recipient.id = p.recipient_id
         WHERE p.listing_id = ?
           AND ((p.proposer_id = ? AND p.recipient_id = ?) OR (p.proposer_id = ? AND p.recipient_id = ?))
         ORDER BY p.id DESC LIMIT 50'
    );
    $stmt->execute([$listingId, $firstUser, $secondUser, $secondUser, $firstUser]);
    return $stmt->fetchAll();
}

/**
 * A meet-up suggestion as a card in the conversation: when, where, any note and where it's got
 * to, with Accept and Decline for the person it was sent to (or Cancel for the one who sent it)
 * while it's waiting, and Add to calendar once agreed. Plain forms to meetup-proposal.php, so it
 * all works without JavaScript; js/app.js swaps in the new card when it's answered.
 *
 * $view: me, listing_id, with_id, other_name, blocked, csrf (the hidden CSRF field).
 */
function render_proposal_card(array $proposal, array $view): string
{
    if (is_dropoff($proposal)) {
        return render_dropoff_card($proposal, $view);
    }
    $id = (int) $proposal['id'];
    $status = (string) $proposal['status'];
    $byMe = (int) $proposal['proposer_id'] === (int) $view['me'];
    $statusLabels = ['pending' => 'Waiting for an answer', 'accepted' => 'Accepted', 'declined' => 'Declined', 'cancelled' => 'Cancelled', 'completed' => 'Done'];
    $html = '<div class="offer-card proposal-card proposal-card-' . e($status) . '" id="proposal-' . $id . '" data-proposal-id="' . $id . '" data-proposal-status="' . e($status) . '">'
        . '<div class="offer-card-head"><span class="proposal-card-icon" aria-hidden="true">📅</span><div class="offer-card-text">'
        . '<p class="offer-card-who"><strong>' . e($byMe ? 'You' : (string) $view['other_name']) . '</strong> suggested meeting</p>'
        . '<p class="proposal-card-when"><strong>' . e(meetup_proposal_when((string) $proposal['starts_at'])) . '</strong></p>'
        . '<p class="offer-card-item">' . e((string) $proposal['location']) . '</p>'
        . ((string) ($proposal['meetup_name'] ?? '') !== '' ? '<p class="meta">Official site event: ' . e((string) $proposal['meetup_name']) . '</p>' : '')
        . ((string) ($proposal['note'] ?? '') !== '' ? '<p class="proposal-card-note">' . nl2br(e((string) $proposal['note'])) . '</p>' : '')
        . '<p class="offer-card-status"><span class="tag offer-status-tag">' . e($statusLabels[$status] ?? ucfirst($status)) . '</span></p>'
        . '</div></div>';
    $hidden = $view['csrf']
        . '<input type="hidden" name="listing_id" value="' . (int) $view['listing_id'] . '">'
        . '<input type="hidden" name="with_id" value="' . (int) $view['with_id'] . '">'
        . '<input type="hidden" name="proposal_id" value="' . $id . '">'
        . '<input type="hidden" name="from_card" value="1">';
    if ($status === 'pending' && empty($view['blocked'])) {
        if ($byMe) {
            $html .= '<form method="post" action="meetup-proposal" class="offer-card-actions">' . $hidden
                . '<button class="button small ghost" name="action" value="cancel">Cancel</button></form>'
                . '<p class="offer-card-note">Waiting for ' . e((string) $view['other_name']) . ' to answer.</p>';
        } else {
            $html .= '<form method="post" action="meetup-proposal" class="offer-card-actions">' . $hidden
                . '<button class="button small ghost" name="action" value="decline">Decline<span class="sr-only"> the meet-up</span></button>'
                . '<button class="button small" name="action" value="accept">Accept<span class="sr-only"> the meet-up</span></button></form>';
        }
    } elseif ($status === 'accepted') {
        $html .= '<p class="offer-card-actions"><a class="button small ghost" href="meetup-plan-calendar?id=' . $id . '">Add to calendar</a></p>';
    }
    return $html . '</div>';
}

/**
 * A drop-off as a card in the conversation (see lib/community/dropoff_lib.php): where and by when,
 * then "I've left it" for the lister, and the collection code with "I've collected it" for the
 * other member once it's been left. $view as for render_proposal_card().
 */
function render_dropoff_card(array $proposal, array $view): string
{
    $id = (int) $proposal['id'];
    $status = (string) $proposal['status'];
    $byMe = (int) $proposal['proposer_id'] === (int) $view['me'];
    $left = $proposal['proposer_completed_at'] !== null;
    $other = (string) $view['other_name'];
    $statusLabel = match (true) {
        $status === 'pending' => 'Waiting for an answer',
        $status === 'accepted' && $left => 'Left, waiting to be collected',
        $status === 'accepted' => 'Agreed',
        $status === 'completed' => 'Collected',
        $status === 'declined' => 'Declined',
        default => 'Cancelled',
    };
    $point = $status === 'accepted' || $status === 'pending' ? dropoff_point_for($proposal) : null;
    $hours = $point ? dropoff_hours_label($point) : '';
    $html = '<div class="offer-card proposal-card dropoff-card proposal-card-' . e($status) . '" id="proposal-' . $id . '" data-proposal-id="' . $id . '" data-proposal-status="' . e($status) . '">'
        . '<div class="offer-card-head"><span class="proposal-card-icon" aria-hidden="true">📦</span><div class="offer-card-text">'
        . '<p class="offer-card-who"><strong>' . e($byMe ? 'You' : $other) . '</strong> offered to leave it for ' . ($byMe ? e($other) : 'you') . ' to collect</p>'
        . '<p class="proposal-card-when"><strong>By ' . e(dropoff_by_label((string) $proposal['starts_at'])) . '</strong></p>'
        . '<p class="offer-card-item">' . e((string) $proposal['meetup_name']) . ', ' . e((string) $proposal['location']) . '</p>'
        . ($hours !== '' ? '<p class="meta dropoff-card-hours">' . e($hours) . '</p>' : '')
        . ($point && trim($point['notes']) !== '' ? '<p class="meta">' . e(trim($point['notes'])) . '</p>' : '')
        . ((string) ($proposal['note'] ?? '') !== '' ? '<p class="proposal-card-note">' . nl2br(e((string) $proposal['note'])) . '</p>' : '')
        . '<p class="offer-card-status"><span class="tag offer-status-tag">' . e($statusLabel) . '</span></p>';
    // The code: the collector needs it once it's there; the lister can see it to pass on if asked.
    if ($status === 'accepted' && ($left || $byMe)) {
        $html .= '<p class="dropoff-code">Collection code <strong>' . e(dropoff_code_display((string) $proposal['dropoff_code'])) . '</strong></p>';
    }
    $html .= '</div></div>';
    $hidden = $view['csrf']
        . '<input type="hidden" name="listing_id" value="' . (int) $view['listing_id'] . '">'
        . '<input type="hidden" name="with_id" value="' . (int) $view['with_id'] . '">'
        . '<input type="hidden" name="proposal_id" value="' . $id . '">'
        . '<input type="hidden" name="from_card" value="1">';
    if (!empty($view['blocked'])) {
        return $html . '</div>';
    }
    if ($status === 'pending') {
        $html .= $byMe
            ? '<form method="post" action="meetup-proposal" class="offer-card-actions">' . $hidden
                . '<button class="button small ghost" name="action" value="cancel">Cancel</button></form>'
                . '<p class="offer-card-note">Waiting for ' . e($other) . ' to answer.</p>'
            : '<form method="post" action="meetup-proposal" class="offer-card-actions">' . $hidden
                . '<button class="button small ghost" name="action" value="decline">Decline<span class="sr-only"> the drop-off</span></button>'
                . '<button class="button small" name="action" value="accept">Accept<span class="sr-only"> the drop-off</span></button></form>';
    } elseif ($status === 'accepted') {
        if ($byMe && !$left) {
            $html .= '<form method="post" action="meetup-proposal" class="offer-card-actions">' . $hidden
                . '<button class="button small ghost" name="action" value="cancel">Cancel</button>'
                . '<button class="button small" name="action" value="complete">I\'ve left it</button></form>'
                . '<p class="offer-card-note">' . e($other) . ' gets the collection code once you\'ve left it.</p>';
        } elseif ($byMe) {
            $html .= '<p class="offer-card-note">Waiting for ' . e($other) . ' to collect it.</p>';
        } elseif ($left) {
            $html .= '<form method="post" action="meetup-proposal" class="offer-card-actions">' . $hidden
                . '<button class="button small" name="action" value="complete">I\'ve collected it</button></form>';
        } else {
            $html .= '<p class="offer-card-note">Waiting for ' . e($other) . ' to leave it. You\'ll get the collection code then.</p>';
        }
    }
    return $html . '</div>';
}

/** Each meet-up suggestion's card, by id, for a conversation's suggestions (see render_proposal_card()). */
function proposal_cards(array $proposals, array $view): array
{
    $cards = [];
    foreach ($proposals as $proposal) {
        $cards[(string) (int) $proposal['id']] = ['status' => (string) $proposal['status'], 'html' => render_proposal_card($proposal, $view)];
    }
    return $cards;
}

function meetup_proposal_when(string $utcDate): string
{
    return (new DateTimeImmutable($utcDate, new DateTimeZone('UTC')))
        ->setTimezone(site_tz())
        ->format('D j M Y, H:i');
}

/**
 * A calendar file (.ics) with one event, for "Add to calendar". Times are written in UTC;
 * all-day events use dates. Text is escaped and long lines folded as the format requires.
 */
function ics_calendar(string $uid, string $summary, string $location, string $description,
                      DateTimeImmutable $start, DateTimeImmutable $end, bool $allDay = false, string $product = 'Swap Events'): string
{
    $escape = static function (string $text): string {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\,', '\\n'], $text);
    };
    $fold = static function (string $line): string {
        $result = '';
        $continuation = false;
        while (strlen($line) > ($continuation ? 74 : 75)) {
            $chunk = mb_strcut($line, 0, $continuation ? 74 : 75, 'UTF-8');
            $result .= ($continuation ? "\r\n " : '') . $chunk;
            $line = substr($line, strlen($chunk));
            $continuation = true;
        }
        return $result . ($continuation ? "\r\n " : '') . $line . "\r\n";
    };
    $utc = static fn (DateTimeImmutable $value): string => $value->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    $lines = [
        'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Euphoria Exchange//' . $product . '//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
        'BEGIN:VEVENT',
        'UID:' . $uid,
        'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        'SUMMARY:' . $escape($summary),
        'LOCATION:' . $escape($location),
        'DESCRIPTION:' . $escape($description),
        ...($allDay
            ? ['DTSTART;VALUE=DATE:' . $start->format('Ymd'), 'DTEND;VALUE=DATE:' . $end->format('Ymd')]
            : ['DTSTART:' . $utc($start), 'DTEND:' . $utc($end)]),
        'END:VEVENT', 'END:VCALENDAR',
    ];
    return implode('', array_map($fold, $lines));
}

/** Replaces a listing's meetups. Ids that aren't current meetups are ignored. */
function set_listing_meetups(int $listingId, array $ids): void
{
    $valid = array_map('intval', array_column(current_meetups(), 'id'));
    $ids = array_values(array_intersect($valid, array_map('intval', $ids)));

    db()->prepare('DELETE FROM listing_meetups WHERE listing_id = ?')->execute([$listingId]);
    $insert = db()->prepare('INSERT INTO listing_meetups (listing_id, meetup_id) VALUES (?, ?)');
    foreach ($ids as $id) {
        $insert->execute([$listingId, $id]);
    }
}

/* ---------- Schedules ---------- */

function site_tz(): DateTimeZone
{
    return new DateTimeZone(date_default_timezone_get());
}

/** Does a repeating event happen on this (local) date? */
function meetup_occurs_on(array $m, DateTimeImmutable $day): bool
{
    if ((int) $day->format('N') !== (int) $m['repeat_weekday']) {
        return false;
    }
    switch ($m['repeat_rule']) {
        case 'weekly':
            return true;
        case 'fortnightly':
            // Count fortnights from the first matching day on/after the anchor date.
            $anchor = new DateTimeImmutable($m['repeat_from'] ?: substr((string) $m['created_at'], 0, 10), site_tz());
            while ((int) $anchor->format('N') !== (int) $m['repeat_weekday']) {
                $anchor = $anchor->modify('+1 day');
            }
            $days = (int) round(($day->setTime(12, 0)->getTimestamp() - $anchor->setTime(12, 0)->getTimestamp()) / 86400);
            return $days >= 0 && intdiv($days, 7) % 2 === 0;
        case 'monthly':
            $dom = (int) $day->format('j');
            $week = (int) $m['repeat_week'];
            return $week === 5 ? $dom + 7 > (int) $day->format('t') : (int) ceil($dom / 7) === $week;
    }
    return false;
}

/** Next (or current) occurrence start, in site time, or null if there's no date. */
function meetup_next(array $m): ?DateTimeImmutable
{
    if ($m['kind'] !== 'event') {
        return null;
    }
    if ($m['repeat_rule'] === 'none') {
        return $m['starts_at'] ? utc_to_local($m['starts_at']) : null;
    }

    $tz = site_tz();
    $now = new DateTimeImmutable('now', $tz);
    $day = $now->setTime(0, 0);
    if ($m['repeat_from'] && $m['repeat_from'] > $day->format('Y-m-d')) {
        $day = new DateTimeImmutable($m['repeat_from'], $tz);
    }
    for ($i = 0; $i < 800; $i++, $day = $day->modify('+1 day')) {
        if ($m['repeat_until'] && $day->format('Y-m-d') > $m['repeat_until']) {
            return null;
        }
        if (!meetup_occurs_on($m, $day)) {
            continue;
        }
        // Skip today's session if it has already finished.
        if ($day->format('Y-m-d') === $now->format('Y-m-d') && $m['end_time']
            && $now->format('H:i:s') > $m['end_time']) {
            continue;
        }
        if ($m['start_time']) {
            [$h, $min] = array_map('intval', explode(':', $m['start_time']));
            return $day->setTime($h, $min);
        }
        return $day;
    }
    return null;
}

/** A valid upcoming occurrence, with local start/end times for RSVP and calendar use. */
function meetup_occurrence(array $m, string $date): ?array
{
    if ($m['kind'] !== 'event') {
        return null;
    }
    $tz = site_tz();
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
    if (!$day || $day->format('Y-m-d') !== $date) {
        return null;
    }

    $allDay = false;
    if ($m['repeat_rule'] === 'none') {
        if (!$m['starts_at']) {
            return null;
        }
        $start = utc_to_local($m['starts_at']);
        if ($start->format('Y-m-d') !== $date) {
            return null;
        }
        $end = $m['ends_at'] ? utc_to_local($m['ends_at']) : $start->modify('+1 hour');
    } else {
        if (!isset(REPEAT_RULES[$m['repeat_rule']])) {
            return null;
        }
        $anchor = $m['repeat_from'] ?: substr((string) $m['created_at'], 0, 10);
        if ($date < $anchor || ($m['repeat_until'] && $date > $m['repeat_until'])
            || !meetup_occurs_on($m, $day)) {
            return null;
        }
        if ($m['start_time']) {
            [$hour, $minute] = array_map('intval', explode(':', $m['start_time']));
            $start = $day->setTime($hour, $minute);
            if ($m['end_time']) {
                [$endHour, $endMinute] = array_map('intval', explode(':', $m['end_time']));
                $end = $day->setTime($endHour, $endMinute);
                if ($end <= $start) {
                    $end = $end->modify('+1 day');
                }
            } else {
                $end = $start->modify('+1 hour');
            }
        } else {
            $allDay = true;
            $start = $day;
            $end = $day->modify('+1 day');
        }
    }

    if ($end <= new DateTimeImmutable('now', $tz)) {
        return null;
    }
    return ['start' => $start, 'end' => $end, 'all_day' => $allDay];
}

function meetup_rsvp_is_going(int $meetupId, string $date, int $userId): bool
{
    $stmt = db()->prepare('SELECT 1 FROM meetup_rsvps WHERE meetup_id = ? AND event_date = ? AND user_id = ?');
    $stmt->execute([$meetupId, $date, $userId]);
    return (bool) $stmt->fetchColumn();
}

/** RSVP details are only used by admin-only event management views. */
function meetup_rsvp_attendees(int $meetupId, string $date): array
{
    $eligibility = email_verification_required() ? ' AND u.email_verified_at IS NOT NULL' : '';
    $stmt = db()->prepare(
        'SELECT u.display_name, u.username FROM meetup_rsvps r JOIN users u ON u.id = r.user_id
         WHERE r.meetup_id = ? AND r.event_date = ? AND u.is_banned = 0 AND u.approval = \'approved\''
        . $eligibility . ' ORDER BY r.created_at, u.username'
    );
    $stmt->execute([$meetupId, $date]);
    return $stmt->fetchAll();
}

function meetup_latest_rsvp_date(int $meetupId): ?string
{
    $stmt = db()->prepare('SELECT MAX(event_date) FROM meetup_rsvps WHERE meetup_id = ?');
    $stmt->execute([$meetupId]);
    $date = $stmt->fetchColumn();
    return is_string($date) && $date !== '' ? $date : null;
}

function hm(?string $time): string
{
    return $time ? substr($time, 0, 5) : '';
}

/** Human description, e.g. "First Saturday of the month, 11:00–15:00 · next Sat 5 Dec". */
function meetup_when(array $m): string
{
    if ($m['kind'] !== 'event') {
        return $m['schedule_note'] ?? '';
    }
    $parts = [];

    if ($m['repeat_rule'] === 'none') {
        if (!$m['starts_at']) {
            $parts[] = $m['schedule_note'] !== '' ? '' : 'Date to be confirmed';
        } else {
            $start = utc_to_local($m['starts_at']);
            $end = $m['ends_at'] ? utc_to_local($m['ends_at']) : null;
            if ($end === null) {
                $parts[] = $start->format('D j M Y, H:i');
            } elseif ($start->format('Y-m-d') === $end->format('Y-m-d')) {
                $parts[] = $start->format('D j M Y, H:i') . '–' . $end->format('H:i');
            } else {
                $parts[] = $start->format('D j M, H:i') . ' – ' . $end->format('D j M Y, H:i');
            }
        }
    } else {
        $day = WEEKDAYS[(int) $m['repeat_weekday']] ?? '';
        $rule = match ($m['repeat_rule']) {
            'weekly'      => "Every {$day}",
            'fortnightly' => "Every other {$day}",
            'monthly'     => (MONTH_WEEKS[(int) $m['repeat_week']] ?? '') . " {$day} of the month",
            default       => '',
        };
        if ($m['start_time']) {
            $rule .= ', ' . hm($m['start_time']) . ($m['end_time'] ? '–' . hm($m['end_time']) : '');
        }
        $parts[] = $rule;
        if ($m['repeat_until']) {
            $parts[] = 'until ' . (new DateTimeImmutable($m['repeat_until']))->format('j M Y');
        }
        if ($next = meetup_next($m)) {
            $parts[] = 'next ' . $next->format('D j M');
        }
    }

    if (($m['schedule_note'] ?? '') !== '') {
        $parts[] = $m['schedule_note'];
    }
    return implode(' · ', array_filter($parts, fn ($p) => $p !== ''));
}

/* ---------- Event and place cards in conversations ---------- */

/** The text saved with a card sent on its own (shown in previews, notifications and searches). */
function meetup_card_text(array $m): string
{
    return '📍 ' . $m['name'];
}

/** A map search for a place, on OpenStreetMap (no account or tracking needed). '' with no location. */
function meetup_map_url(string $location): string
{
    $location = trim($location);
    return $location === '' ? '' : 'https://www.openstreetmap.org/search?query=' . rawurlencode($location);
}

/** The events and places shared as cards in these messages: [message id => meetup row, or null if it's gone]. */
function meetup_cards_for(array $messages): array
{
    $ids = array_values(array_unique(array_filter(array_map(static fn (array $m): int => (int) ($m['meetup_id'] ?? 0), $messages))));
    $found = [];
    if ($ids) {
        $stmt = db()->prepare('SELECT * FROM meetups WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        foreach ($stmt->fetchAll() as $row) {
            $found[(int) $row['id']] = $row;
        }
    }
    $cards = [];
    foreach ($messages as $m) {
        if ((int) ($m['meetup_id'] ?? 0) > 0) {
            $cards[(int) $m['id']] = $found[(int) $m['meetup_id']] ?? null;
        }
    }
    return $cards;
}

/** A card's details for app.js (the same as render_meetup_card() shows), or ['gone' => true]. */
function meetup_card_json(?array $m): array
{
    if (!$m) {
        return ['gone' => true];
    }
    return [
        'gone' => false,
        'id' => (int) $m['id'],
        'name' => (string) $m['name'],
        'kind' => $m['kind'] === 'event' ? 'Event' : 'Place',
        'when' => meetup_when($m),
        'location' => (string) $m['location'],
        'map' => meetup_map_url((string) $m['location']),
        'link' => 'meetups#event-' . (int) $m['id'],
    ];
}

/** An event or place shared in a conversation: name, when, where, and links to a map and the details. */
function render_meetup_card(?array $m): string
{
    $c = meetup_card_json($m);
    if ($c['gone']) {
        return '<div class="meetup-card is-gone">📍 This event or place is no longer listed.</div>';
    }
    return '<div class="meetup-card"><span class="meetup-card-pin" aria-hidden="true">📍</span><div class="meetup-card-text">'
        . '<p class="meetup-card-name"><strong>' . e($c['name']) . '</strong> <span class="tag">' . e($c['kind']) . '</span></p>'
        . ($c['when'] !== '' ? '<p class="meetup-card-when">' . e($c['when']) . '</p>' : '')
        . ($c['location'] !== '' ? '<p class="meetup-card-where">' . e($c['location']) . '</p>' : '')
        . '<p class="meetup-card-links">'
        . ($c['map'] !== '' ? '<a href="' . e($c['map']) . '" target="_blank" rel="noopener noreferrer" data-direct>Open map<span class="sr-only"> (opens OpenStreetMap in a new tab)</span></a> · ' : '')
        . '<a href="' . e($c['link']) . '">Details</a></p></div></div>';
}

/** Short label used in lists: "Pride Swap Shop (Sat 5 Dec)" */
function meetup_label(array $m): string
{
    $next = meetup_next($m);
    return $next ? $m['name'] . ' (' . $next->format('D j M') . ')' : $m['name'];
}

/* ---------- Time helpers ---------- */

/** "2026-12-05T11:00" in site time -> "2026-12-05 11:00:00" UTC, or null if invalid. */
function local_input_to_utc(string $local): ?string
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $local);
    if ($dt === false || $dt->format('Y-m-d\TH:i') !== $local) {
        return null;
    }
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/** UTC database time -> value for an <input type="datetime-local">. */
function utc_to_local_input(?string $utc): string
{
    return $utc ? utc_to_local($utc)->format('Y-m-d\TH:i') : '';
}

function utc_to_local(string $utc): DateTimeImmutable
{
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(site_tz());
}

function valid_date(string $s): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return $d !== false && $d->format('Y-m-d') === $s;
}

function valid_time(string $s): bool
{
    return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s);
}

/**
 * Validates the admin add/edit form.
 * Returns [array $data (column => value), array $errors].
 */
function validate_meetup(array $in): array
{
    $errors = [];
    $kind = input($in, 'kind', 10);
    $rule = input($in, 'repeat_rule', 20);
    $data = [
        'kind'           => isset(MEETUP_KINDS[$kind]) ? $kind : 'event',
        'name'           => input($in, 'name', 120),
        'location'       => input($in, 'location', 200),
        'description'    => input($in, 'description', 3000),
        'schedule_note'  => input($in, 'schedule_note', 200),
        'repeat_rule'    => 'none',
        'starts_at'      => null,
        'ends_at'        => null,
        'repeat_weekday' => null,
        'repeat_week'    => null,
        'start_time'     => null,
        'end_time'       => null,
        'repeat_from'    => null,
        'repeat_until'   => null,
        // Only a place can take drop-offs (dropoff_lib.php).
        'dropoff'        => $kind === 'place' && !empty($in['dropoff']) ? 1 : 0,
        'dropoff_notes'  => $kind === 'place' ? input($in, 'dropoff_notes', 500) : '',
        'dropoff_days'   => DROPOFF_EVERY_DAY,
        'dropoff_opens'  => null,
        'dropoff_closes' => null,
        'dropoff_closed_from' => null,
        'dropoff_closed_until' => null,
    ];
    if ($kind === 'place' && $data['dropoff']) {
        [$data['dropoff_days'], $data['dropoff_opens'], $data['dropoff_closes'], $hoursError, $data['dropoff_closed_from'], $data['dropoff_closed_until']] = dropoff_hours_from_input($in);
        if ($hoursError !== '') {
            $errors['dropoff_hours'] = $hoursError;
        }
    }
    if (!isset(MEETUP_KINDS[$kind])) {
        $errors['kind'] = 'Choose an event or a place.';
    }
    if (mb_strlen($data['name']) < 3) {
        $errors['name'] = 'Give it a name.';
    }
    if ($data['location'] === '') {
        $errors['location'] = 'Say where it is, e.g. a venue name and town.';
    }
    if ($data['kind'] !== 'event') {
        return [$data, $errors];
    }

    $data['repeat_rule'] = isset(REPEAT_RULES[$rule]) ? $rule : 'none';

    if ($data['repeat_rule'] === 'none') {
        // One-off: both times are optional ("date to be confirmed").
        $startIn = input($in, 'starts_at', 20);
        $endIn = input($in, 'ends_at', 20);
        if ($startIn !== '') {
            $data['starts_at'] = local_input_to_utc($startIn);
            if ($data['starts_at'] === null) {
                $errors['starts_at'] = 'That start date doesn\'t look right.';
            }
        }
        if ($endIn !== '') {
            $data['ends_at'] = local_input_to_utc($endIn);
            if ($data['ends_at'] === null) {
                $errors['ends_at'] = 'That end date doesn\'t look right.';
            } elseif ($startIn === '') {
                $errors['starts_at'] = 'Add a start as well, or leave both empty.';
            } elseif ($data['starts_at'] !== null && $data['ends_at'] <= $data['starts_at']) {
                $errors['ends_at'] = 'The end must be after the start.';
            }
        }
        return [$data, $errors];
    }

    // Repeating.
    $weekday = (int) input($in, 'repeat_weekday', 2);
    if (!isset(WEEKDAYS[$weekday])) {
        $errors['repeat_weekday'] = 'Choose which day it happens on.';
    } else {
        $data['repeat_weekday'] = $weekday;
    }
    if ($data['repeat_rule'] === 'monthly') {
        $week = (int) input($in, 'repeat_week', 2);
        if (!isset(MONTH_WEEKS[$week])) {
            $errors['repeat_week'] = 'Choose which week of the month.';
        } else {
            $data['repeat_week'] = $week;
        }
    }
    foreach (['start_time', 'end_time'] as $f) {
        $t = input($in, $f, 5);
        if ($t !== '') {
            if (valid_time($t)) {
                $data[$f] = $t . ':00';
            } else {
                $errors[$f] = 'Use a time like 14:30.';
            }
        }
    }
    if ($data['end_time'] && !$data['start_time']) {
        $errors['start_time'] = 'Add a start time as well, or leave both empty.';
    } elseif ($data['start_time'] && $data['end_time'] && $data['end_time'] <= $data['start_time']) {
        $errors['end_time'] = 'The end time must be after the start time.';
    }
    foreach (['repeat_from', 'repeat_until'] as $f) {
        $d = input($in, $f, 10);
        if ($d !== '') {
            if (valid_date($d)) {
                $data[$f] = $d;
            } else {
                $errors[$f] = 'That date doesn\'t look right.';
            }
        }
    }
    if ($data['repeat_from'] && $data['repeat_until'] && $data['repeat_until'] < $data['repeat_from']) {
        $errors['repeat_until'] = 'This must be after the "from" date.';
    }
    return [$data, $errors];
}

/** Values for the admin form from a saved meetup (or blanks for a new one). */
function meetup_form_values(?array $m): array
{
    if ($m === null) {
        return [
            'id' => 0, 'kind' => 'event', 'name' => '', 'location' => '', 'description' => '', 'schedule_note' => '',
            'repeat_rule' => 'none', 'starts_at' => '', 'ends_at' => '', 'repeat_weekday' => '', 'repeat_week' => '',
            'start_time' => '', 'end_time' => '', 'repeat_from' => '', 'repeat_until' => '', 'dropoff' => '', 'dropoff_notes' => '',
            'dropoff_days' => DROPOFF_EVERY_DAY, 'dropoff_opens' => null, 'dropoff_closes' => null,
            'dropoff_closed_from' => null, 'dropoff_closed_until' => null,
        ];
    }
    return [
        'id' => (int) $m['id'], 'kind' => $m['kind'], 'name' => $m['name'], 'location' => $m['location'],
        'description' => $m['description'], 'schedule_note' => $m['schedule_note'], 'repeat_rule' => $m['repeat_rule'],
        'starts_at' => utc_to_local_input($m['starts_at']), 'ends_at' => utc_to_local_input($m['ends_at']),
        'repeat_weekday' => (string) ($m['repeat_weekday'] ?? ''), 'repeat_week' => (string) ($m['repeat_week'] ?? ''),
        'start_time' => hm($m['start_time']), 'end_time' => hm($m['end_time']),
        'repeat_from' => (string) ($m['repeat_from'] ?? ''), 'repeat_until' => (string) ($m['repeat_until'] ?? ''),
        'dropoff' => !empty($m['dropoff']) ? '1' : '', 'dropoff_notes' => (string) ($m['dropoff_notes'] ?? ''),
        'dropoff_days' => (int) ($m['dropoff_days'] ?? DROPOFF_EVERY_DAY), 'dropoff_opens' => $m['dropoff_opens'] ?? null,
        'dropoff_closes' => $m['dropoff_closes'] ?? null,
        'dropoff_closed_from' => $m['dropoff_closed_from'] ?? null, 'dropoff_closed_until' => $m['dropoff_closed_until'] ?? null,
    ];
}
