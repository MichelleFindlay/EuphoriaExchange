<?php
declare(strict_types=1);

/*
 * Community stats for admins (Admin → Stats): monthly totals to help plan events and
 * report to funders or partner groups. Everything is counted from records the site already
 * keeps; nothing new is collected, and no figure identifies a member.
 */

const STATS_MONTHS = 12;

/** The rows shown in the stats table: key => [label, explanation]. */
const STATS_ROWS = [
    'new_members'    => ['New members', 'Accounts created that month.'],
    'active_members' => ['Active members', 'Different members who listed something, sent a message, posted a wanted post or RSVPed to an event.'],
    'new_listings'   => ['New listings', 'Items and skills listed, including ones later removed.'],
    'gone'           => ['Items marked sold or gone', 'Counted in the month the lister last changed them.'],
    'exchanges'      => ['Completed exchanges', 'Meet-ups both members confirmed were complete.'],
    'rsvps'          => ['Event RSVPs', 'RSVPs for events held that month.'],
    'wanted_found'   => ['Wanted posts found', 'Wanted posts their poster marked as found.'],
    'donations'      => ['Confirmed donations', 'Amounts sellers confirmed giving to charity.'],
];

/** The last $months calendar months, oldest first, as 'YYYY-MM'. */
function stats_months(int $months = STATS_MONTHS, ?int $now = null): array
{
    $first = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone('UTC'))->modify('first day of this month');
    $out = [];
    for ($i = $months - 1; $i >= 0; $i--) {
        $out[] = $first->modify("-{$i} months")->format('Y-m');
    }
    return $out;
}

/**
 * Monthly counts: ['months' => [...], 'rows' => [key => ['YYYY-MM' => n, ...]], 'totals' => [key => n]].
 * Months are calendar months in UTC.
 */
function community_stats(int $months = STATS_MONTHS): array
{
    $monthList = stats_months($months);
    $since = $monthList[0] . '-01 00:00:00';
    $queries = [
        'new_members' => ['SELECT DATE_FORMAT(created_at, \'%Y-%m\') AS m, COUNT(*) FROM users WHERE created_at >= ? AND is_system = 0 GROUP BY m', 1],
        'new_listings' => ['SELECT DATE_FORMAT(created_at, \'%Y-%m\') AS m, COUNT(*) FROM listings WHERE created_at >= ? GROUP BY m', 1],
        'gone' => ["SELECT DATE_FORMAT(updated_at, '%Y-%m') AS m, COUNT(*) FROM listings WHERE status = 'done' AND updated_at >= ? GROUP BY m", 1],
        'exchanges' => ["SELECT DATE_FORMAT(GREATEST(proposer_completed_at, recipient_completed_at), '%Y-%m') AS m, COUNT(*)
                         FROM meetup_proposals WHERE status = 'completed' AND GREATEST(proposer_completed_at, recipient_completed_at) >= ? GROUP BY m", 1],
        'rsvps' => ['SELECT DATE_FORMAT(event_date, \'%Y-%m\') AS m, COUNT(*) FROM meetup_rsvps WHERE event_date >= ? AND event_date <= CURDATE() GROUP BY m', 1],
        'wanted_found' => ["SELECT DATE_FORMAT(updated_at, '%Y-%m') AS m, COUNT(*) FROM wanted_posts WHERE status = 'found' AND updated_at >= ? GROUP BY m", 1],
        'donations' => ['SELECT DATE_FORMAT(donated_at, \'%Y-%m\') AS m, SUM(amount_pence) FROM charity_donations WHERE donated_at >= ? GROUP BY m', 1],
        'active_members' => ["SELECT m, COUNT(DISTINCT uid) FROM (
                SELECT user_id AS uid, DATE_FORMAT(created_at, '%Y-%m') AS m FROM listings WHERE created_at >= ?
                UNION SELECT sender_id, DATE_FORMAT(created_at, '%Y-%m') FROM messages WHERE created_at >= ?
                UNION SELECT user_id, DATE_FORMAT(created_at, '%Y-%m') FROM wanted_posts WHERE created_at >= ?
                UNION SELECT user_id, DATE_FORMAT(created_at, '%Y-%m') FROM meetup_rsvps WHERE created_at >= ?
            ) activity GROUP BY m", 4],
    ];
    $rows = [];
    foreach (array_keys(STATS_ROWS) as $key) {
        [$sql, $binds] = $queries[$key];
        $stmt = db()->prepare($sql);
        $stmt->execute(array_fill(0, $binds, $since));
        $counts = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        $rows[$key] = array_combine($monthList, array_map(static fn (string $m): int => $counts[$m] ?? 0, $monthList));
    }
    $totals = array_map('array_sum', $rows);
    // Active members over the whole period counts each person once, not once a month.
    $stmt = db()->prepare("SELECT COUNT(DISTINCT uid) FROM (
            SELECT user_id AS uid FROM listings WHERE created_at >= ?
            UNION SELECT sender_id FROM messages WHERE created_at >= ?
            UNION SELECT user_id FROM wanted_posts WHERE created_at >= ?
            UNION SELECT user_id FROM meetup_rsvps WHERE created_at >= ?
        ) activity");
    $stmt->execute(array_fill(0, 4, $since));
    $totals['active_members'] = (int) $stmt->fetchColumn();
    return ['months' => $monthList, 'rows' => $rows, 'totals' => $totals];
}

/** Live listings per category right now (members in good standing, not paused). */
function live_listings_by_category(): array
{
    return array_map('intval', db()->query(
        "SELECT l.category, COUNT(*) FROM listings l JOIN users u ON u.id = l.user_id
         WHERE l.status = 'active' AND u.is_banned = 0 AND u.listings_paused_at IS NULL
         GROUP BY l.category ORDER BY COUNT(*) DESC"
    )->fetchAll(PDO::FETCH_KEY_PAIR));
}

/** "Mar 2026" for '2026-03'. */
function stats_month_label(string $month): string
{
    return (new DateTimeImmutable($month . '-01'))->format('M Y');
}

/** A stats value for display: money for donations, a plain number otherwise. */
function stats_value(string $key, int $value): string
{
    return $key === 'donations' ? money($value) : number_format($value);
}

/** The stats as CSV text (one row per measure, one column per month, then the total). */
function community_stats_csv(array $stats): string
{
    $out = fopen('php://temp', 'r+');
    fputcsv($out, ['Measure', ...array_map('stats_month_label', $stats['months']), 'Total'], ',', '"', '');
    foreach (STATS_ROWS as $key => [$label]) {
        $values = array_values($stats['rows'][$key]);
        $total = $stats['totals'][$key];
        if ($key === 'donations') {
            $label .= ' (' . config('currency') . ')';
            $values = array_map(static fn (int $p): string => number_format($p / 100, 2, '.', ''), $values);
            $total = number_format($total / 100, 2, '.', '');
        }
        fputcsv($out, [$label, ...$values, $total], ',', '"', '');
    }
    rewind($out);
    return (string) stream_get_contents($out);
}
