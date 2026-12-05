<?php
declare(strict_types=1);

/*
 * Make an offer: buyers propose a price for an item for sale, and the seller accepts,
 * declines or counters, right in the conversation. Either side can answer a counter
 * the same way. Each step is posted into the conversation as a message.
 *
 * Accepting reserves the item for that buyer and declines any other pending offers.
 */

const OFFER_EXPIRY_HOURS = 48;

const OFFER_STATUSES = [
    'pending'   => 'Waiting for a reply',
    'accepted'  => 'Accepted',
    'declined'  => 'Declined',
    'countered' => 'Countered',
    'withdrawn' => 'Withdrawn',
    'expired'   => 'Expired',
];

/** Offers between this buyer and the seller on a listing, newest first. Old pending offers count as expired. */
function thread_offers(int $listingId, int $buyerId): array
{
    $stmt = db()->prepare('SELECT * FROM listing_offers WHERE listing_id = ? AND buyer_id = ? ORDER BY id DESC LIMIT 50');
    $stmt->execute([$listingId, $buyerId]);
    $offers = $stmt->fetchAll();
    foreach ($offers as &$o) {
        if ($o['status'] === 'pending' && strtotime($o['created_at'] . ' UTC') < time() - OFFER_EXPIRY_HOURS * 3600) {
            $o['status'] = 'expired';
        }
    }
    return $offers;
}

/** The pending offer in a buyer/seller conversation, if there is one. */
function pending_offer(int $listingId, int $buyerId): ?array
{
    foreach (thread_offers($listingId, $buyerId) as $o) {
        if ($o['status'] === 'pending') {
            return $o;
        }
    }
    return null;
}

/** The accepted offer in a conversation, if there is one. */
function accepted_offer(int $listingId, int $buyerId): ?array
{
    foreach (thread_offers($listingId, $buyerId) as $o) {
        if ($o['status'] === 'accepted') {
            return $o;
        }
    }
    return null;
}

/** Can this buyer make a new offer on this listing right now? Returns '' or the reason not. */
function offer_unavailable_reason(array $listing, int $buyerId): string
{
    if ((int) $listing['user_id'] === $buyerId) {
        return 'You can\'t make an offer on your own listing.';
    }
    if ($listing['kind'] !== 'sell' || !$listing['price_pence']) {
        return 'Offers are only for items for sale.';
    }
    if ($listing['status'] !== 'active' || !empty($listing['reserved'])) {
        return 'This item isn\'t available for offers right now.';
    }
    if (member_blocked_between($buyerId, (int) $listing['user_id'])) {
        return 'Offers are unavailable in this conversation.';
    }
    if (pending_offer((int) $listing['id'], $buyerId)) {
        return 'There\'s already an offer waiting for a reply.';
    }
    return '';
}

/** Checks an offer amount (in pence) against the listing price. Returns '' or a reason. */
function offer_amount_problem(?int $pence, array $listing): string
{
    if ($pence === null || $pence < 1) {
        return 'Enter an amount, e.g. 6 or 6.50.';
    }
    if ($pence > (int) $listing['price_pence']) {
        return 'Offers can\'t be more than the asking price of ' . money((int) $listing['price_pence']) . '.';
    }
    return '';
}

function create_offer(array $listing, int $buyerId, string $madeBy, int $pence, ?int $parentId = null): int
{
    db()->prepare('INSERT INTO listing_offers (listing_id, buyer_id, seller_id, made_by, amount_pence, parent_id) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$listing['id'], $buyerId, $listing['user_id'], $madeBy, $pence, $parentId]);
    return (int) db()->lastInsertId();
}

/** Used by the smoke test to create a sample offer. */
function create_offer_for_tests(int $listingId, int $buyerId, int $sellerId): void
{
    db()->prepare("INSERT INTO listing_offers (listing_id, buyer_id, seller_id, made_by, amount_pence) VALUES (?, ?, ?, 'buyer', 600)")
        ->execute([$listingId, $buyerId, $sellerId]);
}

/** Pending offers older than the expiry time become expired (run by cron). Returns how many. */
function expire_old_offers(): int
{
    return (int) db()->exec("UPDATE listing_offers SET status = 'expired', responded_at = UTC_TIMESTAMP()
                             WHERE status = 'pending' AND created_at < UTC_TIMESTAMP() - INTERVAL " . OFFER_EXPIRY_HOURS . ' HOUR');
}

/** Snapshot of a conversation's offers, so open pages can tell when something changed. */
function offers_snapshot(int $listingId, int $buyerId): string
{
    return implode('|', array_map(fn ($o) => $o['id'] . ':' . $o['status'], thread_offers($listingId, $buyerId)));
}
