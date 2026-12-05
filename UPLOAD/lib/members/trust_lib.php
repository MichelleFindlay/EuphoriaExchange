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
