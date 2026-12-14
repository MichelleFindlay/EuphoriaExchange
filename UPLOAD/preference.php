<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Saves a small display preference on the member's account, so it's the same on every device
 * (sent by app.js when someone opens or folds something, such as the quick replies). Only the
 * on/off settings listed here can be changed.
 */
const MEMBER_PREFERENCES = [
    'quick_replies_folded' => 'quick_replies_folded', // name sent => users column
];

if (!is_post()) {
    json_response(['error' => 'Method not allowed.'], 405);
}
verify_csrf_json();
$user = current_user();
if (!$user) {
    json_response(['error' => 'Please sign in again.'], 401);
}
$name = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
if (!isset(MEMBER_PREFERENCES[$name])) {
    json_response(['error' => 'Unknown preference.'], 400);
}
$value = ($_POST['value'] ?? '') === '1' ? 1 : 0;
// The demo throws away every database change, so there it's kept for the visit, in the session.
if (function_exists('demo_active') && demo_active()) {
    $_SESSION['demo_preferences'][$name] = $value;
    json_response(['ok' => true]);
}
session_write_close();
// The column name comes from the fixed list above, never from what was sent.
db()->prepare('UPDATE users SET ' . MEMBER_PREFERENCES[$name] . ' = ? WHERE id = ?')->execute([$value, (int) $user['id']]);
json_response(['ok' => true]);
