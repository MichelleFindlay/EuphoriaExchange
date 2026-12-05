<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$viewer = require_login();
session_write_close(); // let the page's other images load alongside this one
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

// Links include part of the photo's name (?v=), so a new photo gets a new address and the
// old one can be cached. Without a matching v=, ask the browser to check again each time.
$versioned = is_string($_GET['v'] ?? null) && $_GET['v'] !== '' && str_starts_with($member['profile_photo'], $_GET['v']);
serve_upload($member['profile_photo'], $versioned ? 'private, max-age=86400' : 'private, no-cache', ($_GET['size'] ?? '') === 'small' ? 'small' : '');
