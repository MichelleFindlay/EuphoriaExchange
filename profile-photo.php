<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$viewer = require_login();
$id = (int) input($_GET, 'id', 10);
$stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
$stmt->execute([$id]);
$member = $stmt->fetch();
if (!$member || $member['is_banned'] || !is_approved($member)
    || member_blocked_between((int) $viewer['id'], $id)
    || !is_string($member['profile_photo'])) {
    http_response_code(404);
    exit;
}

serve_upload($member['profile_photo'], 'private, no-store');
