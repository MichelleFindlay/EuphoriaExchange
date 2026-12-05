<?php
declare(strict_types=1);

/*
 * How many messages and notifications are waiting, for the count in the browser tab
 * (see "Unread count in the tab" in js/app.js). Asked about once a minute while a page is open,
 * so it reads the session without saving it: an open tab never keeps an idle sign-in going.
 * Read-only, so it needs no CSRF token.
 */
const EE_SESSION_READ_ONLY = true;
require __DIR__ . '/bootstrap.php';

if (!is_post()) {
    json_response(['error' => 'Method not allowed.'], 405);
}
$user = current_user();
if (!$user || !is_approved($user)) {
    json_response(['signed_in' => $user !== null, 'messages' => 0, 'notifications' => 0]);
}
json_response([
    'signed_in' => true,
    'messages' => unread_count((int) $user['id']),
    'notifications' => unread_notification_count((int) $user['id']),
]);
