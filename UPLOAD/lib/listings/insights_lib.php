<?php
declare(strict_types=1);

/*
 * Insights for listers: on their own listing, how it's doing (views this week and in all, saves,
 * how many people messaged about it and made offers) and a few tips. Only the lister (or the people
 * running the organisation that listed it) sees them. Nothing new is collected about who looked:
 * views are counted per day in listing_view_days, the same way as listings.view_count.
 *
 * Tips are worked out from the site's own listings where there are enough of them (for example,
 * whether listings with 3 or more photos really do get more messages here), and are general
 * advice otherwise.
 */

const INSIGHTS_PHOTO_TIP_MIN = 3;          // "listings with 3 or more photos…"
const INSIGHTS_BENCHMARK_SAMPLE = 20;      // listings needed on each side before quoting the site's own figures
const INSIGHTS_BENCHMARK_DAYS = 180;       // listings from this far back are compared
const INSIGHTS_BENCHMARK_HOURS = 24;       // the comparison is worked out again after this long
const INSIGHTS_VIEW_DAYS_KEPT = 90;

function listing_insights_enabled(): bool
{
    return feature_on('listing_insights');
}

/** Adds one view to today's count for a listing (called with record_listing_view()). */
function record_listing_view_day(int $listingId): void
{
    try {
        db()->prepare('INSERT INTO listing_view_days (listing_id, day, views) VALUES (?, UTC_DATE(), 1)
                       ON DUPLICATE KEY UPDATE views = views + 1')->execute([$listingId]);
    } catch (PDOException $ex) {
        error_log('Euphoria Exchange: could not count a listing view for the day: ' . $ex->getMessage());
    }
}

/**
 * A listing's figures: views (all time, and in the last 7 days), saves, people who messaged
 * about it, people who made an offer, photos and days since it was listed.
 */
function listing_insights(array $listing): array
{
    $id = (int) $listing['id'];
    $ownerId = (int) $listing['user_id'];
    $one = static function (string $sql, array $params): int {
        try {
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            return (int) $stmt->fetchColumn();
        } catch (PDOException) {
            return 0; // part-way through an upgrade
        }
    };
    return [
        'views' => (int) ($listing['view_count'] ?? 0),
        'views_week' => $one('SELECT COALESCE(SUM(views), 0) FROM listing_view_days WHERE listing_id = ? AND day > UTC_DATE() - INTERVAL 7 DAY', [$id]),
        'saves' => $one('SELECT COUNT(*) FROM saved_listings WHERE listing_id = ?', [$id]),
        'enquirers' => $one('SELECT COUNT(DISTINCT sender_id) FROM messages WHERE listing_id = ? AND sender_id <> ? AND recipient_id = ?', [$id, $ownerId, $ownerId]),
        'offers' => $one("SELECT COUNT(DISTINCT buyer_id) FROM listing_offers WHERE listing_id = ? AND made_by = 'buyer'", [$id]),
        'photos' => $one('SELECT COUNT(*) FROM listing_photos WHERE listing_id = ?', [$id]) ?: ((string) ($listing['photo'] ?? '') !== '' ? 1 : 0),
        'days_live' => max(0, (int) floor((time() - strtotime((string) $listing['created_at'] . ' UTC')) / 86400)),
    ];
}

/**
 * How many people message about listings with and without INSIGHTS_PHOTO_TIP_MIN photos here, from
 * recent listings: ['more' => average, 'fewer' => average, 'more_n' => listings, 'fewer_n' => listings].
 * Kept in a setting and worked out again once a day.
 */
function insights_photo_benchmark(bool $refresh = false): array
{
    $saved = json_decode((string) (setting('insights_benchmark') ?? ''), true);
    if (!$refresh && is_array($saved) && (int) ($saved['at'] ?? 0) > time() - INSIGHTS_BENCHMARK_HOURS * 3600) {
        return $saved;
    }
    $result = ['at' => time(), 'more' => 0.0, 'fewer' => 0.0, 'more_n' => 0, 'fewer_n' => 0];
    try {
        $rows = db()->query(
            "SELECT (SELECT COUNT(*) FROM listing_photos p WHERE p.listing_id = l.id) >= " . INSIGHTS_PHOTO_TIP_MIN . " AS many,
                    COUNT(*) AS n,
                    AVG((SELECT COUNT(DISTINCT m.sender_id) FROM messages m WHERE m.listing_id = l.id AND m.recipient_id = l.user_id AND m.sender_id <> l.user_id)) AS enquirers
             FROM listings l
             WHERE l.status IN ('active', 'done') AND l.kind <> 'time' AND l.created_at > UTC_TIMESTAMP() - INTERVAL " . INSIGHTS_BENCHMARK_DAYS . ' DAY
             GROUP BY many'
        )->fetchAll();
        foreach ($rows as $row) {
            $side = (int) $row['many'] ? 'more' : 'fewer';
            $result[$side] = round((float) $row['enquirers'], 2);
            $result[$side . '_n'] = (int) $row['n'];
        }
        set_setting('insights_benchmark', (string) json_encode($result));
    } catch (PDOException) {
        // keep the empty result: the tips fall back to general advice
    }
    return $result;
}

/**
 * Up to three tips for a listing, most useful first, from its figures ($stats, as listing_insights())
 * and the site's photo comparison ($benchmark, as insights_photo_benchmark()). $sized: whether its
 * category uses sizes.
 */
function listing_insight_tips(array $listing, array $stats, array $benchmark, bool $sized): array
{
    $tips = [];
    $service = ($listing['kind'] ?? '') === 'time';
    if (!$service && $stats['photos'] < INSIGHTS_PHOTO_TIP_MIN) {
        $enough = $benchmark['more_n'] >= INSIGHTS_BENCHMARK_SAMPLE && $benchmark['fewer_n'] >= INSIGHTS_BENCHMARK_SAMPLE;
        $ratio = $enough && $benchmark['fewer'] > 0 ? $benchmark['more'] / $benchmark['fewer'] : 0.0;
        $have = $stats['photos'] === 1 ? 'Yours has 1.' : 'Yours has ' . $stats['photos'] . '.';
        if ($ratio >= 1.15) {
            $tips[] = 'Listings here with ' . INSIGHTS_PHOTO_TIP_MIN . ' or more photos get '
                . ($ratio >= 1.95 ? 'about ' . number_format($ratio, $ratio < 3 ? 1 : 0) . ' times as many' : 'about ' . (int) round(($ratio - 1) * 100) . '% more')
                . ' messages. ' . $have . ' A close-up of the label, the fabric or any wear helps.';
        } elseif (!$enough) {
            $tips[] = 'Listings with ' . INSIGHTS_PHOTO_TIP_MIN . ' or more photos tend to get more messages. ' . $have . ' A close-up of the label, the fabric or any wear helps.';
        }
    }
    if ($sized && trim((string) ($listing['size'] ?? '')) === '') {
        $tips[] = 'Add a size, so it shows up for members browsing with Fits me on.';
    }
    if (mb_strlen(trim((string) ($listing['description'] ?? ''))) < 80) {
        $tips[] = $service
            ? 'Say a bit more about what you offer: how long a session takes, where, and any experience.'
            : 'Add a little more detail, such as the fit, the colour and any wear. Short descriptions tend to get fewer messages.';
    }
    if ($stats['views'] >= 20 && $stats['enquirers'] === 0) {
        $tips[] = 'Plenty of people have looked, but nobody has messaged yet. A clearer first photo'
            . (($listing['kind'] ?? '') === 'sell' ? ', or a lower price,' : '') . ' may help.';
    } elseif (($listing['kind'] ?? '') === 'sell' && $stats['days_live'] >= 21 && $stats['enquirers'] === 0 && $stats['saves'] > 0) {
        $tips[] = 'It\'s been saved but nobody has messaged. Lowering the price tells the people who saved it.';
    }
    return array_slice($tips, 0, 3);
}

/** 1,284 / 12.9K: the value on a stat tile. */
function insights_number(int $n): string
{
    if ($n >= 1_000_000) {
        return rtrim(rtrim(number_format($n / 1_000_000, 1), '0'), '.') . 'M';
    }
    if ($n >= 10_000) {
        return rtrim(rtrim(number_format($n / 1000, 1), '0'), '.') . 'K';
    }
    return number_format($n);
}
