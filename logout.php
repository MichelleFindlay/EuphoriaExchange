<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

if (is_post()) {
    verify_csrf();
    $_SESSION = [];
    session_regenerate_id(true);
    flash('info', 'You\'ve been logged out.');
}
redirect('./');
