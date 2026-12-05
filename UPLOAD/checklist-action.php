<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/* Hides the first-visit checklist (lib/members/checklist_lib.php). */
$user = require_login();
if (!is_post()) {
    redirect('./');
}
verify_csrf();
if (input($_POST, 'action', 20) === 'dismiss') {
    checklist_mark((int) $user['id'], 'dismissed');
    flash('success', 'Hidden. You can find everything again under Account.');
}
redirect(safe_next(input($_POST, 'return', 200)));
