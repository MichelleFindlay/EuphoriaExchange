<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Serves uploaded photos. The uploads folder itself is closed to the web, so
 * every photo goes through here and is only shown to people who could see
 * the listing it belongs to (same rules as listing.php). The site logo is
 * public because it appears on the login page.
 */

function photo_not_found(): never
{
    http_response_code(404);
    exit;
}

$file = (string) ($_GET['file'] ?? '');
if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|gif)$/', $file)) {
    photo_not_found();
}

$isLogo = hash_equals((string) (setting('site_logo') ?? ''), $file);

if (!$isLogo) {
    $viewer = current_user();
    if (members_only() && ($viewer === null || !is_approved($viewer))) {
        photo_not_found();
    }
    $stmt = db()->prepare(
        'SELECT l.id, l.status, l.user_id AS owner_id, u.is_banned AS owner_banned
         FROM listings l JOIN users u ON u.id = l.user_id
         WHERE l.photo = ? OR l.id IN (SELECT p.listing_id FROM listing_photos p WHERE p.file = ?)'
    );
    $stmt->execute([$file, $file]);
    $allowed = false;
    foreach ($stmt->fetchAll() as $listing) {
        $blocked = $viewer && !can_moderate($viewer)
            && (int) $viewer['id'] !== (int) $listing['owner_id']
            && member_blocked_between((int) $viewer['id'], (int) $listing['owner_id']);
        if (listing_visible_to($listing, $viewer, $blocked)) {
            $allowed = true;
            break;
        }
    }
    if (!$allowed) {
        photo_not_found();
    }
}

$path = config('upload_dir') . '/' . $file;
$image = is_file($path) ? @getimagesize($path) : false;
$types = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp', IMAGETYPE_GIF => 'image/gif'];
if ($image === false || !isset($types[$image[2]])) {
    photo_not_found();
}

header('Content-Type: ' . $types[$image[2]]);
header('Content-Length: ' . (string) filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
readfile($path);
