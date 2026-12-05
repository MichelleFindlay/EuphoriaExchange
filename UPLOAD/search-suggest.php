<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Suggestions for the search boxes as people type (called by app.js; see search_suggestions()
 * in lib/listings/discovery_lib.php). POST, so searches stay out of the web server's access
 * logs. Read-only, and only shows what the visitor could find by browsing.
 */
if (!is_post()) {
    json_response(['error' => 'Method not allowed.'], 405);
}
if (members_only() && !current_user()) {
    json_response(['suggestions' => []]);
}
session_write_close(); // nothing here changes the session, so don't hold it up

try {
    json_response(['suggestions' => search_suggestions(input($_POST, 'q', 60), current_user())]);
} catch (PDOException $ex) {
    error_log('Euphoria Exchange: search suggestions failed: ' . $ex->getMessage());
    json_response(['suggestions' => []]);
}
