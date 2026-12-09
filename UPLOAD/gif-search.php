<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * The GIF picker's search (lib/community/gif_lib.php): sent as a POST, so searches stay out of
 * addresses and server logs, and made by this server, so GIPHY never sees the member.
 */
if (!is_post()) {
    json_response(['error' => 'Method not allowed.'], 405);
}
verify_csrf_json();
$user = current_user();
if (!$user || !is_approved($user)) {
    json_response(['error' => 'Please sign in again.'], 401);
}
if (!gifs_ready()) {
    json_response(['error' => 'GIFs aren\'t available on this site.'], 404);
}
if (!gif_search_allowed()) {
    json_response(['error' => 'That\'s a lot of searches. Please wait a minute.'], 429);
}
session_write_close();
json_response(['gifs' => gif_search(input($_POST, 'q', 50)), 'attribution' => 'Powered by GIPHY']);
