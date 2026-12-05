<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Keeps a signed-in session going while someone is busy on a page (typing a long message, say),
 * and when they choose "Stay signed in" (see the session warning in js/app.js). Starting the
 * session in bootstrap.php is what counts as activity; this just answers whether they're still
 * signed in. Read-only, so it needs no CSRF token.
 */
if (!is_post()) {
    json_response(['error' => 'Method not allowed.'], 405);
}
$user = current_user();
session_write_close();
json_response(['signed_in' => $user !== null]);
