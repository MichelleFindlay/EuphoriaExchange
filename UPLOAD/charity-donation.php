<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
$id = (int) ($_POST['id'] ?? 0);
$returnTo = 'my-listings?filter=sold';

if (!is_post()) {
    http_response_code(405);
    header('Allow: POST');
    exit('Use the form on My Listings to confirm a donation.');
}
verify_csrf();

$stmt = db()->prepare(
    'SELECT id, user_id, kind, status, charity_name, charity_percent
     FROM listings WHERE id = ? AND user_id = ?'
);
$stmt->execute([$id, $user['id']]);
$listing = $stmt->fetch();
if (!$listing || $listing['kind'] !== 'sell' || $listing['charity_name'] === '' || !(int) $listing['charity_percent']) {
    http_response_code(404);
    exit('No charity pledge was found for this listing.');
}
if ($listing['status'] !== 'done') {
    flash('error', 'Mark the listing as sold before confirming its donation.');
    redirect('my-listings');
}

$amount = parse_money(input($_POST, 'amount', 20));
if ($amount === null || $amount <= 0) {
    flash('error', 'Enter the amount actually donated, greater than zero.');
    redirect($returnTo);
}

try {
    db()->prepare(
        'INSERT INTO charity_donations (listing_id, seller_id, charity_name, amount_pence)
         VALUES (?, ?, ?, ?)'
    )->execute([$id, $user['id'], $listing['charity_name'], $amount]);
    flash('success', 'Thanks for confirming ' . money($amount) . ' donated to ' . $listing['charity_name'] . '.');
} catch (PDOException $ex) {
    if ($ex->getCode() !== '23000') {
        throw $ex;
    }
    $existingDonation = db()->prepare('SELECT 1 FROM charity_donations WHERE listing_id = ?');
    $existingDonation->execute([$id]);
    if (!$existingDonation->fetchColumn()) {
        throw $ex;
    }
    flash('info', 'This listing already has a confirmed donation.');
}
redirect($returnTo);
