<?php
declare(strict_types=1);

/*
 * Drop-offs: handing something over without meeting, for members who can't safely meet in person.
 *
 * The lister offers, in the conversation, to leave the item at a drop-off point by a date: one of
 * the site's regular places that takes drop-offs (admin → Events & places), or an organisation that
 * has said it does (on its own page). The other member accepts or declines, as with a meet-up.
 * When the lister has left it they say so, and the collector gets a short collection code to quote
 * when they pick it up. Collecting it completes the exchange, like confirming a meet-up, so it
 * counts towards "good swaps" and the community stats.
 *
 * A drop-off is a meet-up plan (meetup_proposals) with handover = 'dropoff'. The lister is always
 * the proposer: proposer_completed_at is "I've left it" and recipient_completed_at is "collected"
 * (marked by the collector, or by someone running the organisation it was left at). Meet-up
 * reminders and the "Did it go OK?" check-in are for meeting in person, so they skip drop-offs.
 */

/** Letters and digits that can't be mistaken for each other (no 0/O, 1/I/L). */
const DROPOFF_CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
const DROPOFF_CODE_LENGTH = 6;
/** The latest "leave it by" date that can be offered. */
const DROPOFF_MAX_DAYS = 60;
/** Collected drop-offs stay on an organisation's list this long. */
const DROPOFF_COLLECTED_SHOWN_DAYS = 14;

/** Drop-offs can be switched off in admin → Settings → Features. */
function dropoffs_enabled(): bool
{
    return feature_on('dropoffs');
}

/** A new collection code, e.g. "K7QM4T". */
function dropoff_new_code(): string
{
    $code = '';
    for ($i = 0; $i < DROPOFF_CODE_LENGTH; $i++) {
        $code .= DROPOFF_CODE_ALPHABET[random_int(0, strlen(DROPOFF_CODE_ALPHABET) - 1)];
    }
    return $code;
}

/** True when $code could be a collection code (as typed: spaces and lower case are fine). */
function dropoff_code_valid(string $code): bool
{
    $code = strtoupper(str_replace([' ', '-'], '', $code));
    return strlen($code) === DROPOFF_CODE_LENGTH && strspn($code, DROPOFF_CODE_ALPHABET) === DROPOFF_CODE_LENGTH;
}

/** "K7Q M4T": easier to read out at a desk. */
function dropoff_code_display(?string $code): string
{
    $code = (string) $code;
    return strlen($code) === DROPOFF_CODE_LENGTH ? substr($code, 0, 3) . ' ' . substr($code, 3) : $code;
}

/**
 * Everywhere something can be left right now, places first (A–Z), then organisations (A–Z):
 * key ('p12' or 'o3') => ['key', 'kind' => place|organisation, 'id', 'name', 'location', 'notes', 'organisation_id'].
 */
function dropoff_points(): array
{
    if (!dropoffs_enabled()) {
        return [];
    }
    $points = [];
    try {
        foreach (current_meetups() as $m) {
            if ($m['kind'] === 'place' && !empty($m['dropoff']) && trim((string) $m['location']) !== '') {
                $points['p' . (int) $m['id']] = ['key' => 'p' . (int) $m['id'], 'kind' => 'place', 'id' => (int) $m['id'],
                    'name' => (string) $m['name'], 'location' => (string) $m['location'], 'notes' => (string) ($m['dropoff_notes'] ?? ''),
                    'organisation_id' => null, 'days' => (int) ($m['dropoff_days'] ?? DROPOFF_EVERY_DAY),
                    'opens' => $m['dropoff_opens'] ?? null, 'closes' => $m['dropoff_closes'] ?? null,
                    'closed_from' => $m['dropoff_closed_from'] ?? null, 'closed_until' => $m['dropoff_closed_until'] ?? null];
            }
        }
        $orgs = db()->query("SELECT id, name, dropoff_address, dropoff_notes, dropoff_days, dropoff_opens, dropoff_closes, dropoff_closed_from, dropoff_closed_until FROM organisations
                             WHERE status = 'approved' AND dropoff = 1 AND dropoff_address <> '' ORDER BY name")->fetchAll();
        foreach ($orgs as $o) {
            $points['o' . (int) $o['id']] = ['key' => 'o' . (int) $o['id'], 'kind' => 'organisation', 'id' => (int) $o['id'],
                'name' => (string) $o['name'], 'location' => (string) $o['dropoff_address'], 'notes' => (string) $o['dropoff_notes'],
                'organisation_id' => (int) $o['id'], 'days' => (int) $o['dropoff_days'], 'opens' => $o['dropoff_opens'], 'closes' => $o['dropoff_closes'],
                'closed_from' => $o['dropoff_closed_from'], 'closed_until' => $o['dropoff_closed_until']];
        }
    } catch (PDOException) {
        return []; // part-way through an upgrade
    }
    return $points;
}

/* ---------- Opening hours ---------- */

// The days a drop-off point is open, as a bit for each day: Monday is 1, Tuesday 2 … Sunday 64.
const DROPOFF_EVERY_DAY = 127;
const DROPOFF_DAY_NAMES = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
const DROPOFF_LATEST = '20:00'; // "leave it by" means by this time when a point has no closing time

/** The bit for an ISO weekday (1 = Monday … 7 = Sunday). */
function dropoff_day_bit(int $isoDay): int
{
    return 1 << (max(1, min(7, $isoDay)) - 1);
}

/** True when a point with these open days is open on that ISO weekday. */
function dropoff_open_on_day(int $days, int $isoDay): bool
{
    return ($days & dropoff_day_bit($isoDay)) !== 0;
}

/** "Mon–Fri", "Tue, Thu and Sat", "every day" or "no days". */
function dropoff_days_label(int $days): string
{
    $days &= DROPOFF_EVERY_DAY;
    if ($days === DROPOFF_EVERY_DAY) {
        return 'every day';
    }
    if ($days === 0) {
        return 'no days';
    }
    // Runs of 3 or more days in a row read as "Mon–Fri".
    $parts = [];
    $run = [];
    foreach (range(1, 8) as $d) {
        if ($d <= 7 && dropoff_open_on_day($days, $d)) {
            $run[] = $d;
            continue;
        }
        if ($run) {
            $short = static fn (int $n): string => substr(DROPOFF_DAY_NAMES[$n], 0, 3);
            if (count($run) >= 3) {
                $parts[] = $short($run[0]) . '–' . $short(end($run));
            } else {
                array_push($parts, ...array_map($short, $run));
            }
            $run = [];
        }
    }
    return count($parts) === 1 ? $parts[0] : implode(', ', array_slice($parts, 0, -1)) . ' and ' . end($parts);
}

/** "Closed 24 Dec to 2 Jan" while a closure is still to come or going on (null $today: today), or ''. */
function dropoff_closure_label(array $point, ?string $today = null): string
{
    $from = (string) ($point['closed_from'] ?? '');
    $until = (string) ($point['closed_until'] ?? '');
    $today ??= (new DateTimeImmutable('now', site_tz()))->format('Y-m-d');
    if ($from === '' || $until === '' || $until < $today) {
        return '';
    }
    $short = static fn (string $d): string => (new DateTimeImmutable($d, site_tz()))->format('j M');
    return $from === $until ? 'Closed ' . $short($from) : 'Closed ' . $short($from) . ' to ' . $short($until);
}

/** True when the point is closed for a while on that day ('Y-m-d'). */
function dropoff_closed_on(array $point, string $day): bool
{
    $from = (string) ($point['closed_from'] ?? '');
    $until = (string) ($point['closed_until'] ?? '');
    return $from !== '' && $until !== '' && $day >= $from && $day <= $until;
}

/** "Open Mon–Fri, 10:00–16:00", or '' when it's open every day and no times were given. */
function dropoff_hours_label(array $point): string
{
    $days = (int) ($point['days'] ?? DROPOFF_EVERY_DAY);
    $opens = hm($point['opens'] ?? null);
    $closes = hm($point['closes'] ?? null);
    $times = $opens !== '' && $closes !== '' ? $opens . '–' . $closes : ($closes !== '' ? 'until ' . $closes : ($opens !== '' ? 'from ' . $opens : ''));
    if (($days & DROPOFF_EVERY_DAY) === DROPOFF_EVERY_DAY && $times === '') {
        return '';
    }
    return 'Open ' . dropoff_days_label($days) . ($times !== '' ? ', ' . $times : '');
}

/**
 * Opening hours from a form: open_days[] (1–7), opens and closes ("HH:MM", both optional).
 * Returns [days, opens or null, closes or null, error, closed_from or null, closed_until or null]
 * (closed_from and closed_until: an optional closure, such as over the holidays).
 */
function dropoff_hours_from_input(array $in): array
{
    $days = 0;
    foreach ((array) ($in['open_days'] ?? []) as $d) {
        if (is_scalar($d) && (int) $d >= 1 && (int) $d <= 7) {
            $days |= dropoff_day_bit((int) $d);
        }
    }
    $time = static function (mixed $raw): ?string {
        $raw = is_string($raw) ? trim($raw) : '';
        return preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $raw) ? $raw : null;
    };
    $opens = $time($in['opens'] ?? null);
    $closes = $time($in['closes'] ?? null);
    $error = '';
    if ($days === 0) {
        $error = 'Tick at least one day it\'s open.';
    } elseif ((trim((string) ($in['opens'] ?? '')) !== '' && $opens === null) || (trim((string) ($in['closes'] ?? '')) !== '' && $closes === null)) {
        $error = 'Opening times need to be like 09:30.';
    } elseif ($opens !== null && $closes !== null && $opens >= $closes) {
        $error = 'The closing time needs to be after the opening time.';
    }
    // Closed for a while (optional): both days, the second not before the first.
    $date = static function (mixed $raw): ?string {
        $raw = is_string($raw) ? trim($raw) : '';
        $d = $raw !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $raw) : false;
        return $d && $d->format('Y-m-d') === $raw ? $raw : null;
    };
    $closedFrom = $date($in['closed_from'] ?? null);
    $closedUntil = $date($in['closed_until'] ?? null);
    if ($error === '') {
        if ((trim((string) ($in['closed_from'] ?? '')) !== '' && $closedFrom === null) || (trim((string) ($in['closed_until'] ?? '')) !== '' && $closedUntil === null)) {
            $error = 'The closed dates need to be real days.';
        } elseif (($closedFrom === null) !== ($closedUntil === null)) {
            $error = 'Give both the first and last day it\'s closed, or neither.';
        } elseif ($closedFrom !== null && $closedUntil < $closedFrom) {
            $error = 'The last day it\'s closed can\'t be before the first.';
        }
    }
    return [$days, $opens, $closes, $error, $closedFrom, $closedUntil];
}

/** The opening-hours fields for a form: a tick for each day, and opening and closing times. */
function dropoff_hours_fields(string $idPrefix, int $days, ?string $opens, ?string $closes, ?string $closedFrom = null, ?string $closedUntil = null): string
{
    $html = '<fieldset class="dropoff-hours"><legend>When it\'s open <span class="hint">so members don\'t pick a day it\'s closed</span></legend><div class="dropoff-days">';
    foreach (DROPOFF_DAY_NAMES as $n => $dayName) {
        $html .= '<label class="check"><input type="checkbox" name="open_days[]" value="' . $n . '"'
            . (dropoff_open_on_day($days, $n) ? ' checked' : '') . '> <abbr title="' . $dayName . '">' . substr($dayName, 0, 3) . '</abbr></label>';
    }
    $html .= '</div><div class="dropoff-times">'
        . '<div><label for="' . e($idPrefix) . '-opens">Opens <span class="hint">optional</span></label>'
        . '<input id="' . e($idPrefix) . '-opens" name="opens" type="time" value="' . e(hm($opens)) . '"></div>'
        . '<div><label for="' . e($idPrefix) . '-closes">Closes <span class="hint">optional</span></label>'
        . '<input id="' . e($idPrefix) . '-closes" name="closes" type="time" value="' . e(hm($closes)) . '"></div>'
        . '</div><div class="dropoff-times dropoff-closure"><p class="hint">Closed for a while, such as over the holidays? Members can\'t choose those days. <span>Leave both empty if not.</span></p>'
        . '<div><label for="' . e($idPrefix) . '-closed-from">Closed from</label>'
        . '<input id="' . e($idPrefix) . '-closed-from" name="closed_from" type="date" value="' . e((string) $closedFrom) . '"></div>'
        . '<div><label for="' . e($idPrefix) . '-closed-until">Until <span class="hint">the last day it\'s closed</span></label>'
        . '<input id="' . e($idPrefix) . '-closed-until" name="closed_until" type="date" value="' . e((string) $closedUntil) . '"></div>'
        . '</div></fieldset>';
    return $html;
}

/** True when the point is open on that day ('Y-m-d', site time). */
function dropoff_point_open_on(array $point, string $day): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, site_tz());
    return $date !== false && !dropoff_closed_on($point, $day) && dropoff_open_on_day((int) ($point['days'] ?? DROPOFF_EVERY_DAY), (int) $date->format('N'));
}

/** The last open day on or before $day ('Y-m-d'), within DROPOFF_MAX_DAYS, or null: "leave it by Saturday instead". */
function dropoff_open_day_before(array $point, string $day): ?string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, site_tz());
    for ($i = 0; $date !== false && $i <= DROPOFF_MAX_DAYS; $i++, $date = $date->modify('-1 day')) {
        if (dropoff_point_open_on($point, $date->format('Y-m-d'))) {
            return $date->format('Y-m-d');
        }
    }
    return null;
}

/** A drop-off point by its key ('p12' or 'o3'), if things can still be left there. */
function find_dropoff_point(string $key): ?array
{
    return dropoff_points()[$key] ?? null;
}

/** The drop-off point a plan was made for, as it is now (null if it no longer takes drop-offs). */
function dropoff_point_for(array $proposal): ?array
{
    if (($proposal['handover'] ?? 'meet') !== 'dropoff') {
        return null;
    }
    $key = $proposal['dropoff_org_id'] !== null ? 'o' . (int) $proposal['dropoff_org_id'] : 'p' . (int) $proposal['meetup_id'];
    return find_dropoff_point($key);
}

/** True for a plan to leave something rather than meet. */
function is_dropoff(array $proposal): bool
{
    return ($proposal['handover'] ?? 'meet') === 'dropoff';
}

/** "Sat 3 Jan": drop-offs have a day to leave it by, not a time. */
function dropoff_by_label(string $utcDate): string
{
    return (new DateTimeImmutable($utcDate, new DateTimeZone('UTC')))->setTimezone(site_tz())->format('D j M Y');
}

/**
 * The "leave it by" day from the form (YYYY-MM-DD, site time), as the UTC time stored on the plan
 * (the point's closing time that day, or 8pm), or null if it isn't today or a later day within DROPOFF_MAX_DAYS.
 */
function dropoff_by_from_input(string $day, ?int $now = null, ?string $closes = null): ?string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, site_tz());
    if (!$date || $date->format('Y-m-d') !== $day) {
        return null;
    }
    $today = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(site_tz())->setTime(0, 0);
    if ($date < $today || $date > $today->modify('+' . DROPOFF_MAX_DAYS . ' days')) {
        return null;
    }
    [$hour, $minute] = array_map('intval', explode(':', hm($closes) !== '' ? hm($closes) : DROPOFF_LATEST));
    return $date->setTime($hour, $minute)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/**
 * Drop-offs at an organisation, for the people running it: ones on their way or waiting to be
 * collected, then ones collected in the last DROPOFF_COLLECTED_SHOWN_DAYS days.
 */
function organisation_dropoffs(int $orgId): array
{
    $stmt = db()->prepare(
        "SELECT p.id, p.listing_id, p.status, p.starts_at, p.dropoff_code, p.proposer_completed_at, p.recipient_completed_at, l.title
         FROM meetup_proposals p JOIN listings l ON l.id = p.listing_id
         WHERE p.handover = 'dropoff' AND p.dropoff_org_id = ?
           AND (p.status = 'accepted' OR (p.status = 'completed' AND p.recipient_completed_at > UTC_TIMESTAMP() - INTERVAL " . DROPOFF_COLLECTED_SHOWN_DAYS . " DAY))
         ORDER BY p.status = 'completed', p.proposer_completed_at IS NULL, p.starts_at LIMIT 100"
    );
    $stmt->execute([$orgId]);
    return $stmt->fetchAll();
}

/** How many drop-offs are waiting to be collected at an organisation (left, not yet collected). */
function organisation_dropoffs_waiting(int $orgId): int
{
    try {
        $stmt = db()->prepare("SELECT COUNT(*) FROM meetup_proposals WHERE handover = 'dropoff' AND dropoff_org_id = ?
                               AND status = 'accepted' AND proposer_completed_at IS NOT NULL");
        $stmt->execute([$orgId]);
        return (int) $stmt->fetchColumn();
    } catch (PDOException) {
        return 0;
    }
}

/**
 * Marks a drop-off collected: the exchange is complete. $byUserId is the collector or someone
 * running the organisation it was left at. Returns false if it wasn't waiting to be collected.
 */
function mark_dropoff_collected(int $proposalId, int $byUserId): bool
{
    $stmt = db()->prepare("UPDATE meetup_proposals SET recipient_completed_at = UTC_TIMESTAMP(), collected_by = ?, status = 'completed', updated_at = UTC_TIMESTAMP()
                           WHERE id = ? AND handover = 'dropoff' AND status = 'accepted' AND proposer_completed_at IS NOT NULL AND recipient_completed_at IS NULL");
    $stmt->execute([$byUserId, $proposalId]);
    return $stmt->rowCount() > 0;
}

/** The text sent to the collector once it's been left: where, the code, and how to collect it. */
function dropoff_left_message(array $proposal, ?array $point): string
{
    $text = "I've left “{$proposal['title']}” at {$proposal['meetup_name']} ({$proposal['location']}) for you to collect. "
        . 'Your collection code is ' . dropoff_code_display((string) $proposal['dropoff_code']) . ': give it when you pick it up.';
    if ($point && trim($point['notes']) !== '') {
        $text .= "\n\nHow to collect: " . trim($point['notes']);
    }
    return $text . "\n\nPress “I've collected it” in this conversation once you have it.";
}
