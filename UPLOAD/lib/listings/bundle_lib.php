<?php
declare(strict_types=1);

/*
 * Bundles: a seller groups some of their own live listings into one deal, such as
 * "all 5 for £20" or "take the lot". Each item is still its own listing; the bundle page
 * shows the items that are still available, and buyers message the seller about the
 * whole bundle in one conversation.
 *
 * Buyers can also ask about several of one seller's listings in a single message
 * ("Also asking about…"). Both are stored on the message (messages.bundle_id and
 * messages.listing_refs) and shown as links under it.
 */

const BUNDLE_MIN_ITEMS = 2;
const BUNDLE_MAX_ITEMS = 20;
const MESSAGE_MAX_LISTING_REFS = 10;
const BUNDLE_STATUSES = [
    'active'   => 'Live',
    'pending'  => 'Waiting for review',
    'rejected' => 'Not approved',
    'done'     => 'Sold',
    'removed'  => 'Removed',
];

/** A bundle with its seller's details, or null. */
function find_bundle(int $id): ?array
{
    if ($id < 1) {
        return null;
    }
    $stmt = db()->prepare(
        'SELECT b.*, u.id AS owner_id, u.display_name, u.pronouns, u.profile_photo, u.created_at AS member_since,
                u.is_banned AS owner_banned, u.listings_paused_at AS owner_paused
         FROM bundles b JOIN users u ON u.id = b.user_id WHERE b.id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** The listings in a bundle, in the seller's order. Only live ones unless $all. */
function bundle_items(int $bundleId, bool $all = false): array
{
    $stmt = db()->prepare(
        'SELECT l.* FROM bundle_listings bl JOIN listings l ON l.id = bl.listing_id
         WHERE bl.bundle_id = ?' . ($all ? " AND l.status <> 'removed'" : " AND l.status = 'active'") . '
         ORDER BY bl.position, l.id'
    );
    $stmt->execute([$bundleId]);
    return $stmt->fetchAll();
}

/**
 * Whether someone may see a bundle page. Like listings: live bundles are public (or
 * members-only when the site is), and the owner and moderators can always see their own
 * or review it. A bundle with fewer than two items left is hidden from everyone else.
 */
function bundle_visible_to(array $bundle, ?array $viewer, int $availableCount): bool
{
    if ($bundle['status'] === 'removed') {
        return false;
    }
    $isOwner = $viewer !== null && (int) $viewer['id'] === (int) $bundle['owner_id'];
    if (($isOwner && empty($bundle['owner_banned'])) || can_moderate($viewer)) {
        return true;
    }
    if (!in_array($bundle['status'], ['active', 'done'], true) || !empty($bundle['owner_banned']) || !empty($bundle['owner_paused'])) {
        return false;
    }
    if ($viewer !== null && member_blocked_between((int) $viewer['id'], (int) $bundle['owner_id'])) {
        return false;
    }
    return $bundle['status'] === 'done' || $availableCount >= BUNDLE_MIN_ITEMS;
}

/** "All 5 for £20", "Free: take all 3" or "Take all 4: make an offer". Not escaped. */
function bundle_price_label(array $bundle, int $itemCount): string
{
    $all = $itemCount === 2 ? 'Both' : 'All ' . $itemCount;
    if ($bundle['price_pence'] === null) {
        return 'Take ' . mb_strtolower($all) . ': ask the seller';
    }
    if ((int) $bundle['price_pence'] === 0) {
        return 'Free: take ' . mb_strtolower($all);
    }
    return $all . ' for ' . money((int) $bundle['price_pence']);
}

/** Live bundles a seller has with enough items left, as seen by $viewer (mutes respected). */
function member_bundles(int $ownerId, ?array $viewer): array
{
    $stmt = db()->prepare(
        "SELECT b.*, u.id AS owner_id, u.is_banned AS owner_banned, u.listings_paused_at AS owner_paused
         FROM bundles b JOIN users u ON u.id = b.user_id
         WHERE b.user_id = ? AND b.status = 'active' ORDER BY b.created_at DESC LIMIT 20"
    );
    $stmt->execute([$ownerId]);
    return bundles_with_counts($stmt->fetchAll(), $viewer);
}

/** Live bundles that include this listing. */
function listing_bundles(int $listingId, ?array $viewer): array
{
    $stmt = db()->prepare(
        "SELECT b.*, u.id AS owner_id, u.is_banned AS owner_banned, u.listings_paused_at AS owner_paused
         FROM bundle_listings bl JOIN bundles b ON b.id = bl.bundle_id JOIN users u ON u.id = b.user_id
         WHERE bl.listing_id = ? AND b.status = 'active' ORDER BY b.created_at DESC LIMIT 5"
    );
    $stmt->execute([$listingId]);
    return bundles_with_counts($stmt->fetchAll(), $viewer);
}

/** Adds item_count to each bundle and drops the ones the viewer can't see. */
function bundles_with_counts(array $bundles, ?array $viewer): array
{
    $out = [];
    foreach ($bundles as $bundle) {
        $items = bundle_items((int) $bundle['id']);
        $bundle['item_count'] = count($items);
        $isOwner = $viewer !== null && (int) $viewer['id'] === (int) $bundle['owner_id'];
        if (!$isOwner) {
            $bundle['item_count'] = count(array_filter($items, static fn (array $l): bool => !listing_is_muted($l, $viewer)));
        }
        if ($bundle['item_count'] >= BUNDLE_MIN_ITEMS && bundle_visible_to($bundle, $viewer, $bundle['item_count'])) {
            $out[] = $bundle;
        }
    }
    return $out;
}

/** A link to a bundle with its price, for profiles and listing pages. Already escaped. */
function bundle_summary_link(array $bundle): string
{
    return '<a class="bundle-link" href="bundle?id=' . (int) $bundle['id'] . '">'
        . '<span class="bundle-icon" aria-hidden="true">&#9638;</span>'
        . '<span><strong>' . e($bundle['title']) . '</strong>'
        . '<span class="meta">' . e(bundle_price_label($bundle, (int) $bundle['item_count'])) . '</span></span></a>';
}

/** The seller's listings that can go in a bundle (live ones), newest first. */
function bundle_candidate_listings(int $ownerId): array
{
    $stmt = db()->prepare(
        "SELECT id, title, photo, kind, price_pence, category, subcategory, size, item_condition, swap_for
         FROM listings WHERE user_id = ? AND status = 'active' ORDER BY created_at DESC LIMIT 100"
    );
    $stmt->execute([$ownerId]);
    return $stmt->fetchAll();
}

/**
 * Checks the bundle form. Returns [array $data, int[] $listingIds, array $errors].
 * $allowedIds are the seller's listings that may be included.
 */
function validate_bundle(array $in, array $allowedIds): array
{
    $errors = [];
    $title = input($in, 'title', 120);
    $description = input($in, 'description', 1000);
    $priceRaw = input($in, 'price', 20);
    $price = null;
    if (!empty($in['free'])) {
        $price = 0;
    } elseif ($priceRaw !== '') {
        $price = parse_money($priceRaw);
        if ($price === null) {
            $errors['price'] = 'Enter a price for the lot, e.g. 20 or 12.50, or leave it blank.';
        }
    }
    if (mb_strlen($title) < 3) {
        $errors['title'] = 'Give your bundle a title (at least 3 characters), e.g. "Size 12 clear-out".';
    }
    $ids = [];
    foreach (is_array($in['listings'] ?? null) ? $in['listings'] : [] as $raw) {
        $id = is_scalar($raw) ? (int) $raw : 0;
        if (in_array($id, $allowedIds, true)) {
            $ids[$id] = $id;
        }
    }
    $ids = array_values($ids);
    if (count($ids) < BUNDLE_MIN_ITEMS) {
        $errors['listings'] = 'Choose at least ' . BUNDLE_MIN_ITEMS . ' of your live listings.';
    } elseif (count($ids) > BUNDLE_MAX_ITEMS) {
        $errors['listings'] = 'A bundle can have up to ' . BUNDLE_MAX_ITEMS . ' listings.';
    }
    if ($banned = find_banned_terms($title . ' ' . $description)) {
        $errors['rules'] = 'Bundles can\'t mention hormones, prescription medication, needles or sharps (flagged: '
            . implode(', ', $banned) . '). If this was a false alarm, try rewording it.';
    }
    return [['title' => $title, 'description' => $description, 'price_pence' => $price], $ids, $errors];
}

/** Saves the bundle's items in the order given. */
function save_bundle_listings(int $bundleId, array $listingIds): void
{
    db()->prepare('DELETE FROM bundle_listings WHERE bundle_id = ?')->execute([$bundleId]);
    $insert = db()->prepare('INSERT INTO bundle_listings (bundle_id, listing_id, position) VALUES (?, ?, ?)');
    foreach (array_values($listingIds) as $pos => $listingId) {
        $insert->execute([$bundleId, (int) $listingId, $pos]);
    }
}

/** The seller's bundles that aren't removed, newest first, with how many items are still live. */
function owner_bundles(int $ownerId): array
{
    $stmt = db()->prepare(
        "SELECT b.*,
            (SELECT COUNT(*) FROM bundle_listings bl JOIN listings l ON l.id = bl.listing_id
             WHERE bl.bundle_id = b.id AND l.status = 'active') AS item_count
         FROM bundles b WHERE b.user_id = ? AND b.status <> 'removed'
         ORDER BY FIELD(b.status, 'rejected', 'pending', 'active', 'done'), b.created_at DESC"
    );
    $stmt->execute([$ownerId]);
    return $stmt->fetchAll();
}

function pending_bundle_count(): int
{
    return (int) db()->query("SELECT COUNT(*) FROM bundles WHERE status = 'pending'")->fetchColumn();
}

/* ---------- Asking about several listings in one message ---------- */

/**
 * The other listings a buyer ticked ("Also asking about"), checked: live listings by the
 * same seller, not the one the conversation is about, at most MESSAGE_MAX_LISTING_REFS.
 */
function valid_listing_refs(mixed $raw, int $ownerId, int $threadListingId): array
{
    $ids = [];
    foreach (is_array($raw) ? $raw : [] as $value) {
        $id = is_scalar($value) ? (int) $value : 0;
        if ($id > 0 && $id !== $threadListingId) {
            $ids[$id] = $id;
        }
    }
    if (!$ids) {
        return [];
    }
    $ids = array_slice(array_values($ids), 0, MESSAGE_MAX_LISTING_REFS);
    $stmt = db()->prepare(
        "SELECT id FROM listings WHERE user_id = ? AND status = 'active' AND reserved = 0
         AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')'
    );
    $stmt->execute([$ownerId, ...$ids]);
    $valid = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    return array_values(array_filter($ids, static fn (int $id): bool => in_array($id, $valid, true)));
}

/** A bundle id from a message form, if it's a live bundle by this seller that includes the thread's listing. */
function valid_message_bundle(mixed $raw, int $ownerId, int $threadListingId): ?int
{
    $id = is_scalar($raw) ? (int) $raw : 0;
    if ($id < 1) {
        return null;
    }
    $stmt = db()->prepare(
        "SELECT 1 FROM bundles b JOIN bundle_listings bl ON bl.bundle_id = b.id
         WHERE b.id = ? AND b.user_id = ? AND b.status = 'active' AND bl.listing_id = ?"
    );
    $stmt->execute([$id, $ownerId, $threadListingId]);
    return $stmt->fetchColumn() ? $id : null;
}

/**
 * What each message also refers to, keyed by message id:
 * ['bundle' => ?['title', 'url'], 'listings' => [['title', 'url'], ...]].
 * A url is null when that bundle or listing is no longer available to open.
 */
function message_refs_for(array $messages, int $viewerId): array
{
    $listingIds = [];
    $bundleIds = [];
    foreach ($messages as $m) {
        foreach (array_filter(array_map('intval', explode(',', (string) ($m['listing_refs'] ?? '')))) as $id) {
            $listingIds[$id] = $id;
        }
        if (!empty($m['bundle_id'])) {
            $bundleIds[(int) $m['bundle_id']] = (int) $m['bundle_id'];
        }
    }
    $listings = [];
    if ($listingIds) {
        $stmt = db()->prepare('SELECT id, title, status, user_id FROM listings WHERE id IN ('
            . implode(',', array_fill(0, count($listingIds), '?')) . ')');
        $stmt->execute(array_values($listingIds));
        foreach ($stmt->fetchAll() as $l) {
            $open = $l['status'] === 'active' || ((int) $l['user_id'] === $viewerId && $l['status'] !== 'removed');
            $listings[(int) $l['id']] = [
                'title' => $l['title'] . match ($l['status']) { 'done' => ' (sold)', 'removed' => ' (removed)', 'active' => '', default => ' (unavailable)' },
                'url' => $open ? 'listing?id=' . (int) $l['id'] : null,
            ];
        }
    }
    $bundles = [];
    if ($bundleIds) {
        $stmt = db()->prepare('SELECT id, title, status, price_pence, user_id FROM bundles WHERE id IN ('
            . implode(',', array_fill(0, count($bundleIds), '?')) . ')');
        $stmt->execute(array_values($bundleIds));
        foreach ($stmt->fetchAll() as $b) {
            $open = in_array($b['status'], ['active', 'done'], true) || ((int) $b['user_id'] === $viewerId && $b['status'] !== 'removed');
            $bundles[(int) $b['id']] = [
                'title' => $b['title'] . ($b['status'] === 'done' ? ' (sold)' : ($b['status'] === 'active' ? '' : ' (unavailable)')),
                'url' => $open ? 'bundle?id=' . (int) $b['id'] : null,
            ];
        }
    }
    $out = [];
    foreach ($messages as $m) {
        $refs = [];
        foreach (array_filter(array_map('intval', explode(',', (string) ($m['listing_refs'] ?? '')))) as $id) {
            if (isset($listings[$id])) {
                $refs[] = $listings[$id];
            }
        }
        $out[(int) $m['id']] = [
            'bundle' => !empty($m['bundle_id']) ? ($bundles[(int) $m['bundle_id']] ?? null) : null,
            'listings' => $refs,
        ];
    }
    return $out;
}

/** The "About the bundle" / "Also asking about" lines under a message. Already escaped. */
function render_message_refs(?array $refs): string
{
    if (!$refs || (!$refs['bundle'] && !$refs['listings'])) {
        return '';
    }
    $link = static fn (array $item): string => $item['url'] !== null
        ? '<a href="' . e($item['url']) . '">' . e($item['title']) . '</a>' : e($item['title']);
    $html = '<div class="message-refs">';
    if ($refs['bundle']) {
        $html .= '<p><span class="meta">About the bundle:</span> ' . $link($refs['bundle']) . '</p>';
    }
    if ($refs['listings']) {
        $html .= '<p class="meta">Also asking about:</p><ul>';
        foreach ($refs['listings'] as $item) {
            $html .= '<li>' . $link($item) . '</li>';
        }
        $html .= '</ul>';
    }
    return $html . '</div>';
}

/**
 * The seller's other live listings a buyer can tick to ask about in the same message.
 * Leaves out the conversation's own listing and anything the buyer has muted.
 */
function also_ask_candidates(int $ownerId, int $excludeListingId, array $viewer): array
{
    $stmt = db()->prepare(
        "SELECT id, title, category, subcategory, description, swap_for, size, details, kind, price_pence
         FROM listings WHERE user_id = ? AND id <> ? AND status = 'active' AND reserved = 0
         ORDER BY created_at DESC LIMIT 30"
    );
    $stmt->execute([$ownerId, $excludeListingId]);
    return array_values(array_filter($stmt->fetchAll(), static fn (array $l): bool => !listing_is_muted($l, $viewer)));
}

/** The optional "Also ask about…" checkboxes for a message form. Already escaped. */
function render_also_ask_picker(array $candidates, string $ownerName, string $idPrefix): string
{
    if (!$candidates) {
        return '';
    }
    $html = '<details class="also-ask"><summary>Also ask about other items from ' . e($ownerName) . '</summary>'
        . '<fieldset><legend class="sr-only">Other items to ask about</legend>'
        . '<p class="hint">Tick up to ' . MESSAGE_MAX_LISTING_REFS . '. They\'ll be listed under your message so you can sort everything in one conversation.</p>';
    foreach ($candidates as $l) {
        $html .= '<label class="check"><input type="checkbox" name="also[]" value="' . (int) $l['id'] . '"> <span>'
            . e($l['title']) . ' <span class="hint">' . listing_card_price($l) . '</span></span></label>';
    }
    return $html . '</fieldset></details>';
}
