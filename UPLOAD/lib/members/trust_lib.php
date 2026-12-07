<?php
declare(strict_types=1);

/*
 * Trust without ratings. After a meet-up, each person can say "This swap went well".
 * Profiles show how many good swaps someone has had. There are deliberately no star
 * ratings, no negative feedback and no written reviews, which can be turned into a
 * harassment tool. Problems go through blocking and reporting instead.
 *
 * Only meet-ups that BOTH people confirmed as complete count, so nobody can collect
 * good swaps from a meet-up that didn't happen.
 */

/** How many completed meet-ups other members said went well with this person. */
function good_swap_count(int $userId): int
{
    try {
        $stmt = db()->prepare(
            "SELECT COUNT(*) FROM swap_feedback f
             JOIN meetup_proposals p ON p.id = f.proposal_id AND p.status = 'completed'
             WHERE f.to_user_id = ?"
        );
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    } catch (Throwable) {
        return 0; // e.g. before the database upgrade has run
    }
}

/** The "12 good swaps" badge, or '' for nobody yet. Already escaped HTML. */
function good_swaps_badge(int $userId): string
{
    $n = good_swap_count($userId);
    if ($n === 0) {
        return '';
    }
    return '<span class="good-swaps" title="Completed meet-ups where the other person said it went well">'
        . '<span aria-hidden="true">&#10003;</span> ' . $n . ' good ' . ($n === 1 ? 'swap' : 'swaps') . '</span>';
}

/** Proposal ids (from a list) that this member has already said went well. */
function feedback_given_for(int $userId, array $proposalIds): array
{
    $ids = array_values(array_filter(array_map('intval', $proposalIds)));
    if (!$ids) {
        return [];
    }
    try {
        $stmt = db()->prepare('SELECT proposal_id FROM swap_feedback WHERE from_user_id = ? AND proposal_id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$userId, ...$ids]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable) {
        return [];
    }
}

/**
 * Can this member say the swap went well? They must be part of it, have confirmed it
 * complete themselves, and not have said so already.
 */
function can_give_feedback(array $proposal, int $userId, array $givenIds): bool
{
    $isProposer = (int) $proposal['proposer_id'] === $userId;
    if (!$isProposer && (int) $proposal['recipient_id'] !== $userId) {
        return false;
    }
    $myCompletion = $isProposer ? $proposal['proposer_completed_at'] : $proposal['recipient_completed_at'];
    return in_array($proposal['status'], ['accepted', 'completed'], true)
        && $myCompletion !== null
        && !in_array((int) $proposal['id'], $givenIds, true);
}

/** "Usually replies within…" looks at this many days of messages, and needs this many replies. */
const REPLY_TIME_DAYS = 90;
const REPLY_TIME_MIN_REPLIES = 3;

/**
 * How long a member usually takes to reply, from their conversations in the last REPLY_TIME_DAYS
 * days: for each message someone sent them, the time until their next message back in that
 * conversation. The middle value (median) is turned into a rough band, so no exact times are shown.
 * Returns e.g. "Usually replies within a few hours", or '' with too few replies to go on.
 */
function reply_time_label(int $userId): string
{
    if (!feature_on('reply_time')) {
        return '';
    }
    try {
        $stmt = db()->prepare(
            'SELECT listing_id, sender_id, recipient_id, created_at FROM messages
             WHERE (sender_id = ? OR recipient_id = ?) AND created_at > UTC_TIMESTAMP() - INTERVAL ' . REPLY_TIME_DAYS . ' DAY
             ORDER BY listing_id, IF(sender_id = ?, recipient_id, sender_id), id LIMIT 5000'
        );
        $stmt->execute([$userId, $userId, $userId]);
        $rows = $stmt->fetchAll();
    } catch (Throwable) {
        return '';
    }
    return reply_time_band(reply_delays($rows, $userId));
}

/**
 * The reply delays (in seconds) in a member's messages, ordered by conversation then time: each
 * time someone writes to them, how long until they write back. Several messages in a row from
 * the other person count once, from the first. Pure, so it can be tested.
 */
function reply_delays(array $rows, int $userId): array
{
    $delays = [];
    $waitingSince = null;
    $thread = null;
    foreach ($rows as $row) {
        $other = (int) $row['sender_id'] === $userId ? (int) $row['recipient_id'] : (int) $row['sender_id'];
        $key = $row['listing_id'] . ':' . $other;
        if ($key !== $thread) {
            $thread = $key;
            $waitingSince = null;
        }
        $at = strtotime($row['created_at'] . ' UTC');
        if ((int) $row['sender_id'] !== $userId) {
            $waitingSince ??= $at; // the first unanswered message from them
        } elseif ($waitingSince !== null) {
            $delays[] = max(0, $at - $waitingSince);
            $waitingSince = null;
        }
    }
    return $delays;
}

/** Turns reply delays into "Usually replies within…" (median, in rough bands), or ''. */
function reply_time_band(array $delays): string
{
    if (count($delays) < REPLY_TIME_MIN_REPLIES) {
        return '';
    }
    sort($delays);
    $n = count($delays);
    $median = $n % 2 ? $delays[intdiv($n, 2)] : intdiv($delays[$n / 2 - 1] + $delays[$n / 2], 2);
    return match (true) {
        $median <= 3600 => 'Usually replies within an hour',
        $median <= 6 * 3600 => 'Usually replies within a few hours',
        $median <= 86400 => 'Usually replies within a day',
        $median <= 3 * 86400 => 'Usually replies within a few days',
        default => '',
    };
}
