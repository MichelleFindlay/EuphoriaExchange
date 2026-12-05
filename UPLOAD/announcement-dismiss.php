<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Hides an announcement on this device (a cookie; nothing is stored on the server).
 * app.js does the same without reloading, so this is the no-JavaScript route.
 */
if (!is_post()) {
    redirect('./');
}
verify_csrf();
$id = (int) ($_POST['id'] ?? 0);
if ($id > 0) {
    dismiss_announcement($id);
}
redirect(safe_next(input($_POST, 'return', 500)));
