<?php
declare(strict_types=1);

/*
 * The community impact page (impact.php): what the community has done together, as totals for all
 * time and the last 12 months, for members, partners and funding reports. Counted from records the
 * site already keeps. Nothing identifies a member: small numbers (1 to 4) show as "Fewer than 5",
 * and amounts given to charity are only shown once there have been 5 or more donations.
 *
 * Organisations get their own totals too (impact?org=…), seen only by the people running them and
 * site admins: what they've rehomed and lent, drop-offs handed over, and money they've donated.
 */

const IMPACT_SMALL_NUMBER = 5;   // counts below this (but above 0) show as "Fewer than 5"
const IMPACT_RECENT_MONTHS = 12;

function impact_page_enabled(): bool
{
    return feature_on('impact_page');
}

/** The measures, in order: key => [label, explanation]. 'money' and 'minutes' are shown as such. */
const IMPACT_MEASURES = [
    'rehomed'   => ['Items rehomed', 'Items marked sold, swapped or given away.'],
    'free'      => ['Given away free', 'Of those, items given for nothing.'],
    'swapped'   => ['Swapped', 'Of those, items swapped for something else.'],
    'exchanges' => ['Hand-overs confirmed', 'Meet-ups and drop-offs both people confirmed were done.'],
    'dropoffs'  => ['Drop-offs', 'Hand-overs without meeting: left at a drop-off point and collected.'],
    'hours'     => ['Hours of skills shared', 'Time-swap sessions members noted, such as lessons and alterations.'],
    'books'     => ['Books lent', 'Loans from the Booknook.'],
    'found'     => ['Wanted posts found', 'Requests, including for help, that their poster marked found.'],
    'donated'   => ['Given to charity', 'Amounts sellers confirmed donating from their sales.'],
    'members'   => ['Members', 'People who joined in this time.'],
];

/**
 * Totals since $since (UTC 'Y-m-d H:i:s', or null for all time). With $org (a row from organisations),
 * only what that organisation did. Returns key => int, plus 'donations' (how many) and 'sessions'.
 */
function impact_totals(?string $since = null, ?array $org = null): array
{
    $from = $since ?? '1970-01-01 00:00:00';
    $account = $org !== null ? (int) ($org['account_id'] ?? 0) : 0;
    $one = static function (string $sql, array $params): int {
        try {
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            return (int) $stmt->fetchColumn();
        } catch (PDOException) {
            return 0; // a table from a later upgrade isn't there yet
        }
    };
    // Listings: everyone's, or the organisation's own account's (one with no account has none).
    $byWhom = $org !== null ? ' AND l.user_id = ' . $account : '';
    $listed = static fn (string $kinds): int => $one(
        "SELECT COUNT(*) FROM listings l WHERE l.status = 'done' AND l.kind IN ({$kinds}) AND l.updated_at >= ?{$byWhom}", [$from]);
    $completedAt = 'GREATEST(p.proposer_completed_at, p.recipient_completed_at)';
    $t = [
        'rehomed' => $listed("'sell','swap','free'"),
        'free' => $listed("'free'"),
        'swapped' => $listed("'swap'"),
        'exchanges' => $one("SELECT COUNT(*) FROM meetup_proposals p JOIN listings l ON l.id = p.listing_id
                             WHERE p.status = 'completed' AND {$completedAt} >= ?{$byWhom}", [$from]),
        'dropoffs' => $org !== null
            ? $one("SELECT COUNT(*) FROM meetup_proposals p WHERE p.status = 'completed' AND p.handover = 'dropoff'
                    AND p.recipient_completed_at >= ? AND p.dropoff_org_id = ?", [$from, (int) $org['id']])
            : $one("SELECT COUNT(*) FROM meetup_proposals p WHERE p.status = 'completed' AND p.handover = 'dropoff' AND p.recipient_completed_at >= ?", [$from]),
        'hours' => $org !== null ? 0 : $one('SELECT COALESCE(SUM(minutes), 0) FROM time_swap_hours WHERE session_on >= ?', [substr($from, 0, 10)]),
        'sessions' => $org !== null ? 0 : $one('SELECT COUNT(*) FROM time_swap_hours WHERE session_on >= ?', [substr($from, 0, 10)]),
        'books' => $one("SELECT COUNT(*) FROM book_loans b WHERE b.status IN ('on_loan','returned') AND b.decided_at >= ?"
            . ($org !== null ? ' AND b.owner_id = ' . $account : ''), [$from]),
        'found' => $org !== null ? 0 : $one("SELECT COUNT(*) FROM wanted_posts WHERE status = 'found' AND updated_at >= ?", [$from]),
        'donated' => $one('SELECT COALESCE(SUM(amount_pence), 0) FROM charity_donations WHERE donated_at >= ?'
            . ($org !== null ? ' AND seller_id = ' . $account : ''), [$from]),
        'donations' => $one('SELECT COUNT(*) FROM charity_donations WHERE donated_at >= ?'
            . ($org !== null ? ' AND seller_id = ' . $account : ''), [$from]),
        'members' => $org !== null ? 0 : $one("SELECT COUNT(*) FROM users WHERE is_system = 0 AND approval = 'approved' AND created_at >= ?", [$from]),
    ];
    return $t;
}

/** The measures that apply: an organisation's page leaves out the site-wide ones. */
function impact_measures(bool $forOrg): array
{
    return $forOrg ? array_diff_key(IMPACT_MEASURES, array_flip(['hours', 'found', 'members'])) : IMPACT_MEASURES;
}

/**
 * One figure for display. On the public page ($exact false), 1 to 4 show as "Fewer than 5", and
 * money and hours only once they come from 5 or more donations or sessions, so nobody can be picked out.
 */
function impact_value(string $key, array $totals, bool $exact = false): string
{
    $n = (int) ($totals[$key] ?? 0);
    $basis = match ($key) {
        'donated' => (int) ($totals['donations'] ?? 0),
        'hours' => (int) ($totals['sessions'] ?? 0),
        default => $n,
    };
    if (!$exact && $basis > 0 && $basis < IMPACT_SMALL_NUMBER) {
        return match ($key) {
            'donated' => 'Fewer than ' . IMPACT_SMALL_NUMBER . ' donations',
            'hours' => 'Fewer than ' . IMPACT_SMALL_NUMBER . ' sessions',
            default => 'Fewer than ' . IMPACT_SMALL_NUMBER,
        };
    }
    return match ($key) {
        'donated' => money($n),
        'hours' => number_format(intdiv($n, 60) + (($n % 60) >= 30 ? 1 : 0)),
        default => number_format($n),
    };
}

/** The impact figures as CSV: one row per measure, with all time and the last 12 months. */
function impact_csv(array $allTime, array $recent, bool $forOrg, bool $exact): string
{
    $out = fopen('php://temp', 'r+');
    fputcsv($out, ['Measure', 'All time', 'Last ' . IMPACT_RECENT_MONTHS . ' months', 'What it counts'], ',', '"', '');
    foreach (impact_measures($forOrg) as $key => [$label, $help]) {
        fputcsv($out, [$label, impact_value($key, $allTime, $exact), impact_value($key, $recent, $exact), $help], ',', '"', '');
    }
    rewind($out);
    return (string) stream_get_contents($out);
}
