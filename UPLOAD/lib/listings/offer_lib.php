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
/** A waiting offer gets one reminder when this many hours are left. */
const OFFER_REMINDER_HOURS = 12;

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
    if ($listing['status'] !== 'active' || !empty($listing['reserved']) || !empty($listing['paused_at'])) {
        return 'This item isn\'t available for offers right now.';
    }
    // A book out on loan can't be bought until it's back (book_lib.php).
    if (!empty($listing['lendable']) && function_exists('db') && function_exists('book_current_loan') && book_current_loan((int) $listing['id'])) {
        return 'This book is out on loan, so it can\'t be bought until it\'s back.';
    }
    if (member_blocked_between($buyerId, (int) $listing['user_id'])) {
        return 'Offers are unavailable in this conversation.';
    }
    // An organisation's listing: ask about the price in a message (nobody answers offer cards for it).
    if (function_exists('db') && function_exists('organisation_for_account') && organisation_for_account((int) $listing['user_id'])) {
        return 'Organisations don\'t take offers here. Ask about the price in your message instead.';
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

/** When a waiting offer runs out (a Unix time). */
function offer_expires_at(array $offer): int
{
    return strtotime($offer['created_at'] . ' UTC') + OFFER_EXPIRY_HOURS * 3600;
}

/** "Expires in 2 days", "Expires in 5 hours", "Expires in 20 minutes" for a waiting offer. */
function offer_expiry_label(array $offer, ?int $now = null): string
{
    $left = offer_expires_at($offer) - ($now ?? time());
    if ($left <= 0) {
        return 'Expired';
    }
    if ($left >= 86400) {
        $days = max(1, (int) round($left / 86400));
        return 'Expires in ' . $days . ($days === 1 ? ' day' : ' days');
    }
    if ($left >= 3600) {
        $hours = (int) floor($left / 3600);
        return 'Expires in ' . $hours . ($hours === 1 ? ' hour' : ' hours');
    }
    $minutes = max(1, (int) ceil($left / 60));
    return 'Expires in ' . $minutes . ($minutes === 1 ? ' minute' : ' minutes');
}

/**
 * Waiting offers with less than OFFER_REMINDER_HOURS left get one reminder: the buyer always
 * (to answer a seller's price, or to know theirs is about to lapse), and the seller too when
 * it's the buyer's offer waiting on them. Returns how many offers were reminded about.
 */
function offer_reminder_scan(?int $now = null): int
{
    $now ??= time();
    $from = gmdate('Y-m-d H:i:s', $now - OFFER_EXPIRY_HOURS * 3600);
    $to = gmdate('Y-m-d H:i:s', $now - (OFFER_EXPIRY_HOURS - OFFER_REMINDER_HOURS) * 3600);
    $stmt = db()->prepare(
        "SELECT o.*, l.title, b.display_name AS buyer_name, s.display_name AS seller_name
         FROM listing_offers o
         JOIN listings l ON l.id = o.listing_id
         JOIN users b ON b.id = o.buyer_id
         JOIN users s ON s.id = o.seller_id
         WHERE o.status = 'pending' AND o.reminded_at IS NULL AND o.created_at > ? AND o.created_at <= ?
           AND l.status = 'active'
         ORDER BY o.created_at LIMIT 200"
    );
    $stmt->execute([$from, $to]);
    $mark = db()->prepare("UPDATE listing_offers SET reminded_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending' AND reminded_at IS NULL");
    $sent = 0;
    foreach ($stmt->fetchAll() as $o) {
        $mark->execute([(int) $o['id']]);
        if (!$mark->rowCount()) {
            continue; // answered or reminded in the meantime
        }
        $buyerId = (int) $o['buyer_id'];
        $sellerId = (int) $o['seller_id'];
        if (member_blocked_between($buyerId, $sellerId)) {
            continue;
        }
        $sent++;
        $hours = max(1, (int) ceil((offer_expires_at($o) - $now) / 3600));
        $inHours = 'in about ' . $hours . ($hours === 1 ? ' hour' : ' hours');
        $amount = money((int) $o['amount_pence']);
        $title = (string) $o['title'];
        $tag = 'reminder-offer-' . (int) $o['id'];
        try {
            $buyerLink = "messages?listing={$o['listing_id']}&with={$sellerId}";
            $buyerBody = $o['made_by'] === 'seller'
                ? "{$o['seller_name']} suggested {$amount} for “{$title}”. It runs out {$inHours}: accept it or suggest another price in your conversation."
                : "Your offer of {$amount} for “{$title}” runs out {$inHours}, and {$o['seller_name']} hasn't answered yet. You could send them a message.";
            create_notification($buyerId, 'offer_reminder', 'Offer running out', $buyerBody, $buyerLink);
            send_push_to_user($buyerId, 'Offer running out', "Your offer for “{$title}” runs out {$inHours}.", site_url($buyerLink), $tag);
            if ($o['made_by'] === 'buyer') {
                $sellerLink = "messages?listing={$o['listing_id']}&with={$buyerId}";
                create_notification($sellerId, 'offer_reminder', 'Offer running out',
                    "{$o['buyer_name']}'s offer of {$amount} for “{$title}” runs out {$inHours}. Accept, decline or suggest another price in your conversation.", $sellerLink);
                send_push_to_user($sellerId, 'Offer running out', "{$o['buyer_name']}'s offer for “{$title}” runs out {$inHours}.", site_url($sellerLink), $tag);
            }
        } catch (Throwable $ex) {
            error_log('Euphoria Exchange: offer reminder failed for offer ' . (int) $o['id'] . ': ' . $ex->getMessage());
        }
    }
    return $sent;
}

/** Snapshot of a conversation's offers, so open pages can tell when something changed. */
function offers_snapshot(int $listingId, int $buyerId): string
{
    return implode('|', array_map(fn ($o) => $o['id'] . ':' . $o['status'], thread_offers($listingId, $buyerId)));
}

/* ---------- Offers as cards in the conversation ---------- */

/** This conversation's offers by id (old pending ones count as expired), for the cards. */
function thread_offers_by_id(int $listingId, int $buyerId): array
{
    $offers = [];
    foreach (thread_offers($listingId, $buyerId) as $o) {
        $offers[(int) $o['id']] = $o;
    }
    return $offers;
}

/** Ids of the offers that have a card in the conversation (offers from before cards are listed under Offers instead). */
function offers_with_cards(int $listingId, int $buyerId): array
{
    $stmt = db()->prepare('SELECT DISTINCT m.offer_id FROM messages m JOIN listing_offers o ON o.id = m.offer_id
                           WHERE m.listing_id = ? AND o.buyer_id = ? AND m.offer_id IS NOT NULL');
    $stmt->execute([$listingId, $buyerId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * An offer as a card in the conversation: the item, the price offered against the asking price,
 * where it's got to, and (while it's waiting) Accept / Decline / Suggest another price for the
 * person it was sent to, or Withdraw for the person who made it. The same forms as before, posted
 * to offer-action.php, so it all works without JavaScript.
 *
 * $view: listing (id, title, photo, price_pence), role ('buyer' or 'seller', the viewer's),
 * with_id, other_name, blocked, csrf (the hidden CSRF field).
 */
function render_offer_card(array $offer, array $view): string
{
    $listing = $view['listing'];
    $status = (string) $offer['status'];
    $byMe = $offer['made_by'] === $view['role'];
    $amount = money((int) $offer['amount_pence']);
    $asking = (int) $listing['price_pence'];
    $who = $byMe ? 'You' : (string) $view['other_name'];
    $verb = $offer['parent_id'] ? 'suggested' : 'offered';
    $offerId = (int) $offer['id'];
    $thumb = photo_thumb_url($listing['photo'] ?? null);

    $html = '<div class="offer-card offer-card-' . e($status) . '" data-offer-id="' . $offerId . '" data-offer-status="' . e($status) . '">'
        . '<div class="offer-card-head">'
        . ($thumb !== null ? '<img class="offer-card-thumb" src="' . e($thumb) . '" alt="" loading="lazy">' : '')
        . '<div class="offer-card-text">'
        . '<p class="offer-card-who"><strong>' . e($who) . '</strong> ' . $verb . '</p>'
        . '<p class="offer-card-price"><strong class="offer-amount">' . e($amount) . '</strong>'
        . ($asking > 0 && $asking !== (int) $offer['amount_pence']
            ? ' <s class="offer-card-asking"><span class="sr-only">asking price </span>' . e(money($asking)) . '</s>' : '')
        . '</p>'
        . '<p class="offer-card-item">' . e((string) $listing['title']) . '</p>'
        . '<p class="offer-card-status"><span class="tag offer-status-tag">' . e(OFFER_STATUSES[$status] ?? $status) . '</span>'
        . ($status === 'pending'
            ? ' <span class="offer-expiry' . (offer_expires_at($offer) - time() <= OFFER_REMINDER_HOURS * 3600 ? ' is-soon' : '') . '">'
                . e(offer_expiry_label($offer)) . '</span>'
            : '')
        . '</p>'
        . '</div></div>';

    if ($status === 'pending' && empty($view['blocked'])) {
        $hidden = $view['csrf']
            . '<input type="hidden" name="listing_id" value="' . (int) $listing['id'] . '">'
            . '<input type="hidden" name="with_id" value="' . (int) $view['with_id'] . '">'
            . '<input type="hidden" name="offer_id" value="' . $offerId . '">';
        if ($byMe) {
            $html .= '<form method="post" action="offer-action" class="offer-card-actions">' . $hidden
                . '<button class="button small ghost" name="action" value="withdraw">Withdraw</button></form>'
                . '<p class="offer-card-note">Waiting for ' . e((string) $view['other_name']) . ' to reply.</p>';
        } else {
            $html .= '<form method="post" action="offer-action" class="offer-card-actions">' . $hidden
                . '<button class="button small ghost" name="action" value="decline">Decline</button>'
                . '<button class="button small" name="action" value="accept">Accept<span class="sr-only"> ' . e($amount) . '</span></button></form>'
                . '<details class="offer-card-counter"><summary>Suggest another price</summary>'
                . '<form method="post" action="offer-action" class="offer-counter">' . $hidden
                . '<label class="sr-only" for="counter-' . $offerId . '">Your price</label>'
                . '<span class="money-input"><span>' . e((string) config('currency')) . '</span>'
                . '<input id="counter-' . $offerId . '" name="amount" inputmode="decimal" placeholder="Your price" required></span>'
                . '<button class="button small ghost" name="action" value="counter">Send</button></form></details>';
        }
    }
    return $html . '</div>';
}
