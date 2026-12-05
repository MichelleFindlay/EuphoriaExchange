<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * The "Recently viewed" row on Browse. The list of ids lives only in the visitor's browser
 * (app.js); this turns it into cards, leaving out anything sold, hidden or blocked since.
 * POST, so the ids stay out of the web server's access logs. Nothing is stored.
 */
if (!is_post()) {
    json_response(['error' => 'Method not allowed.'], 405);
}
if (members_only() && !current_user()) {
    json_response(['html' => '', 'ids' => []]);
}

// The cards' hearts send people back to Browse after favouriting, not to this address.
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['QUERY_STRING'] = '';

$ids = array_slice(explode(',', input($_POST, 'ids', 200)), 0, RECENTLY_VIEWED_LIMIT);
$listings = recently_viewed_listings($ids, current_user());
favourite_counts(array_column($listings, 'id'));
$html = '';
foreach ($listings as $listing) {
    $html .= listing_card($listing);
}
session_write_close();
json_response(['html' => $html, 'ids' => array_map(static fn (array $l): int => (int) $l['id'], $listings)]);
