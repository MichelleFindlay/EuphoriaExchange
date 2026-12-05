<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Suggestions for area boxes as people type (called by app.js; see lib/core/places_lib.php).
 * POST, so what's typed (often roughly where someone lives) stays out of the web server's
 * access logs. Open to visitors too, because the join form has an area box. Read-only.
 */
if (!is_post()) {
    json_response(['error' => 'Method not allowed.'], 405);
}
session_write_close(); // nothing here changes the session, so don't hold it up

$query = input($_POST, 'q', 60);
if (mb_strlen(place_search_key($query)) < PLACE_QUERY_MIN) {
    json_response(['places' => []]);
}

// The site's own suggestions (admin list, and areas several members show) first, then places.
$key = place_search_key($query);
$local = array_values(array_filter(area_suggestions(), static fn (string $area): bool => str_starts_with(place_search_key($area), $key)));
$places = [];
foreach ([...$local, ...place_search($query)] as $place) {
    $places[mb_strtolower($place)] ??= $place;
}
json_response(['places' => array_slice(array_values($places), 0, PLACE_SEARCH_LIMIT)]);
