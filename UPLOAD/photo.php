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

// The site's logos (light, dark and high contrast) show to everyone, even on a members-only site.
$isLogo = false;
foreach (array_keys(SITE_LOGO_SETTINGS) as $logoSetting) {
    $isLogo = $isLogo || hash_equals((string) (setting($logoSetting) ?? ''), $file);
}
$size = in_array($_GET['size'] ?? '', ['small', 'medium'], true) ? (string) $_GET['size'] : '';

if ($isLogo) {
    session_write_close();
} else {
    $viewer = current_user();
    // Done with the session: release its lock so the browser's other photo requests
    // on this page can load at the same time instead of one after another.
    session_write_close();
    if (members_only() && ($viewer === null || !is_approved($viewer))) {
        photo_not_found();
    }
    // An organisation's picture or cover image: shown wherever its profile could be seen (organisation.php).
    try {
        $orgStmt = db()->prepare('SELECT * FROM organisations WHERE photo = ? OR cover = ? LIMIT 1');
        $orgStmt->execute([$file, $file]);
        $photoOrg = $orgStmt->fetch();
    } catch (PDOException) {
        $photoOrg = false; // before the database upgrade
    }
    if ($photoOrg) {
        $orgMembership = $viewer && is_approved($viewer) ? organisation_membership((int) $photoOrg['id'], (int) $viewer['id']) : null;
        if (!organisation_visible_to($photoOrg, $orgMembership, $viewer !== null && can_review_organisations($viewer))) {
            photo_not_found();
        }
        serve_upload($file, 'private, max-age=86400', $size);
    }
    // A photo sent in a private message: only the two members in that conversation (and
    // moderators, once the message is reported) can see it.
    $messagePhoto = message_photo_allowed($file, $viewer);
    if ($messagePhoto !== null) {
        if (!$messagePhoto) {
            photo_not_found();
        }
        serve_upload($file, 'private, max-age=86400', $size);
    }
    // Two indexed lookups (listings_photo and listing_photos_file) rather than one OR.
    $stmt = db()->prepare(
        'SELECT l.id, l.status, l.user_id AS owner_id, u.is_banned AS owner_banned, u.listings_paused_at AS owner_paused
         FROM listings l JOIN users u ON u.id = l.user_id WHERE l.photo = ?
         UNION
         SELECT l.id, l.status, l.user_id, u.is_banned, u.listings_paused_at
         FROM listing_photos p JOIN listings l ON l.id = p.listing_id JOIN users u ON u.id = l.user_id WHERE p.file = ?'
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

// Photo files never change (a turned photo gets a new name), so browsers can keep them a day.
serve_upload($file, $isLogo ? 'public, max-age=86400' : 'private, max-age=86400', $size);
