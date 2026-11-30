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
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($error !== '') {
        http_response_code(400);
    }
    echo json_encode($error !== '' ? ['error' => $error] : ['ok' => true, 'favourite' => $favourite]);
    exit;
}

switch ($action) {
    case 'save_listing':
        $stmt = db()->prepare(
            "SELECT l.user_id, l.price_pence, l.status, l.reserved
             FROM listings l JOIN users u ON u.id = l.user_id
             WHERE l.id = ? AND l.status = 'active' AND u.is_banned = 0"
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
        flash('success', 'Removed from your favourites.');
        $return = input($_POST, 'return', 500);
        redirect($return !== '' ? safe_next($return) : 'saved');

    case 'save_search':
        $criteria = normalize_saved_search($_POST);
        if (!array_filter($criteria, static fn ($value): bool => is_array($value)
            ? $value !== []
            : ($value !== '' && $value !== 0))) {
            flash('error', 'Add a category, keyword, area, type or event filter before saving this search.');
            redirect('./');
        }
        $stmt = db()->prepare('SELECT COUNT(*) FROM saved_searches WHERE user_id = ?');
        $stmt->execute([$uid]);
        if ((int) $stmt->fetchColumn() >= 20) {
            flash('error', 'You can save up to 20 searches. Remove one before adding another.');
            redirect('saved');
        }
        $json = json_encode($criteria, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $stmt = db()->prepare('SELECT id FROM saved_searches WHERE user_id = ? AND criteria = ? LIMIT 1');
        $stmt->execute([$uid, $json]);
        if ($stmt->fetchColumn()) {
            flash('info', 'You already saved those search filters.');
            redirect('saved');
        }
        db()->prepare('INSERT INTO saved_searches (user_id, name, criteria) VALUES (?, ?, ?)')
            ->execute([$uid, saved_search_name($criteria), $json]);
        flash('success', 'Search saved. You can manage daily email alerts in your account settings.');
        redirect('saved');

    case 'delete_search':
        db()->prepare('DELETE FROM saved_searches WHERE id = ? AND user_id = ?')
            ->execute([(int) ($_POST['search_id'] ?? 0), $uid]);
        flash('success', 'Saved search removed.');
        redirect('saved');
}

redirect('saved');
