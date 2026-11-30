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
    || !preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|gif)$/', (string) $member['profile_photo'])) {
    http_response_code(404);
    exit;
}

$path = config('upload_dir') . '/' . $member['profile_photo'];
$image = is_file($path) ? @getimagesize($path) : false;
$types = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp', IMAGETYPE_GIF => 'image/gif'];
if ($image === false || !isset($types[$image[2]])) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $types[$image[2]]);
header('Content-Length: ' . (string) filesize($path));
header('Cache-Control: private, no-store');
readfile($path);
