<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
if (!is_post()) {
    redirect('saved');
}
verify_csrf();

$uid = (int) $user['id'];
$action = input($_POST, 'action', 30);
$listingId = (int) ($_POST['listing_id'] ?? 0);
// The heart button sends ajax=1 to toggle without reloading the page.
$ajax = ($_POST['ajax'] ?? '') === '1';

function favourite_json(bool $favourite, string $error = ''): never
{
    json_response($error !== '' ? ['error' => $error] : ['ok' => true, 'favourite' => $favourite], $error !== '' ? 400 : 200);
}

switch ($action) {
    case 'save_listing':
        $stmt = db()->prepare(
            "SELECT l.user_id, l.price_pence, l.status, l.reserved
             FROM listings l JOIN users u ON u.id = l.user_id
             WHERE l.id = ? AND l.status = 'active' AND u.is_banned = 0 AND u.listings_paused_at IS NULL"
        );
        $stmt->execute([$listingId]);
        $listing = $stmt->fetch();
        $ownerId = (int) ($listing['user_id'] ?? 0);
        if (!$ownerId || $ownerId === $uid || member_blocked_between($uid, $ownerId)) {
            if ($ajax) {
                favourite_json(false, 'That listing can’t be added to your favourites.');
            }
            flash('error', 'That listing can’t be added to your favourites.');
            redirect('saved');
        }
        db()->prepare(
            'INSERT IGNORE INTO saved_listings
                (user_id, listing_id, last_seen_price_pence, last_seen_status, last_seen_reserved)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$uid, $listingId, $listing['price_pence'], $listing['status'], $listing['reserved']]);
        if ($ajax) {
            favourite_json(true);
        }
        flash('success', 'Added to your favourites.');
        redirect(safe_next(input($_POST, 'return', 500)));

    case 'remove_listing':
        db()->prepare('DELETE FROM saved_listings WHERE user_id = ? AND listing_id = ?')->execute([$uid, $listingId]);
        if ($ajax) {
            favourite_json(false);
        }
        $return = input($_POST, 'return', 500);
        flash_undo('Removed from your favourites.', 'saved-action', ['action' => 'save_listing', 'listing_id' => $listingId, 'return' => $return !== '' ? $return : 'saved']);
        redirect($return !== '' ? safe_next($return) : 'saved');

    case 'save_search':
        $source = $_POST;
        // Account → Sizes sends one "where" choice: "clothing" or "clothing/tops" (or nothing, for anywhere).
        if (is_string($_POST['where'] ?? null)) {
            [$source['cat'], $source['sub']] = array_pad(explode('/', $_POST['where'], 2), 2, '');
        }
        $criteria = normalize_saved_search($source);
        $return = input($_POST, 'return', 200);
        $back = $return !== '' ? safe_next($return) : 'saved';
        if (!array_filter($criteria, static fn ($value): bool => is_array($value)
            ? $value !== []
            : ($value !== '' && $value !== 0))) {
            flash('error', 'Add a category, keyword, area, type or event filter before saving this search.');
            redirect($return !== '' ? $back : './');
        }
        if (!empty($criteria['my_sizes']) && size_profile_filter($user)[0] === '') {
            flash('error', 'Add your sizes first, so we know what fits you.');
            redirect(account_url('sizes'));
        }
        $stmt = db()->prepare('SELECT COUNT(*) FROM saved_searches WHERE user_id = ?');
        $stmt->execute([$uid]);
        if ((int) $stmt->fetchColumn() >= 20) {
            flash('error', 'You can save up to 20 searches. Remove one before adding another.');
            redirect($back);
        }
        $json = json_encode($criteria, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $stmt = db()->prepare('SELECT id FROM saved_searches WHERE user_id = ? AND criteria = ? LIMIT 1');
        $stmt->execute([$uid, $json]);
        if ($stmt->fetchColumn()) {
            flash('info', 'You already saved those search filters.');
            redirect($back);
        }
        $alertNow = !empty($_POST['alert_now']);
        db()->prepare('INSERT INTO saved_searches (user_id, name, criteria, alert_now, alert_checked_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())')
            ->execute([$uid, saved_search_name($criteria), $json, $alertNow ? 1 : 0]);
        flash('success', $alertNow
            ? 'Search saved. We\'ll tell you as soon as something new matches (you can turn that off under Favourites), and include it in your weekly email if that\'s on.'
            : 'Search saved. New matches go in your weekly email if that\'s on (Account → Notifications).');
        redirect($back);

    case 'toggle_alert':
        $on = !empty($_POST['alert_now']);
        // Switching on starts from now, so it doesn't alert about listings from before.
        db()->prepare('UPDATE saved_searches SET alert_now = ?, alert_checked_at = UTC_TIMESTAMP() WHERE id = ? AND user_id = ?')
            ->execute([$on ? 1 : 0, (int) ($_POST['search_id'] ?? 0), $uid]);
        flash('success', $on ? 'We\'ll tell you as soon as something new matches.' : 'Instant alerts are off for that search. It still goes in your weekly email if that\'s on.');
        $return = input($_POST, 'return', 200);
        redirect($return !== '' ? safe_next($return) : 'saved');

    case 'remove_search_filter':
        // Take one filter (a chip on the Favourites page) off a saved search.
        $searchId = (int) ($_POST['search_id'] ?? 0);
        $stmt = db()->prepare('SELECT criteria FROM saved_searches WHERE id = ? AND user_id = ?');
        $stmt->execute([$searchId, $uid]);
        $criteria = decode_saved_search((string) $stmt->fetchColumn());
        $narrower = $criteria !== null ? saved_search_without($criteria, input($_POST, 'filter', 80)) : null;
        if ($narrower === null || $narrower === $criteria || !saved_search_chips($narrower)) {
            flash('error', 'That filter couldn\'t be taken off. A saved search needs at least one filter.');
            redirect('saved');
        }
        db()->prepare('UPDATE saved_searches SET name = ?, criteria = ? WHERE id = ? AND user_id = ?')->execute([
            saved_search_name($narrower), json_encode($narrower, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $searchId, $uid,
        ]);
        flash('success', 'Filter taken off. The search is now “' . saved_search_name($narrower) . '”.');
        redirect('saved');

    case 'delete_search':
        db()->prepare('DELETE FROM saved_searches WHERE id = ? AND user_id = ?')
            ->execute([(int) ($_POST['search_id'] ?? 0), $uid]);
        flash('success', 'Saved search removed.');
        $return = input($_POST, 'return', 200);
        redirect($return !== '' ? safe_next($return) : 'saved');
}

redirect('saved');
