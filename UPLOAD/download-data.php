<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * "Download my data" (UK GDPR right of access / data portability).
 * Gives the member a ZIP file containing data.json, a README and their photos,
 * or just data.json if the server doesn't have PHP's zip extension.
 *
 * Other members appear by display name only (never their email or account id), and
 * security secrets (password hash, authenticator key, passkey keys) are left out.
 */
$user = require_login();
if (!is_post()) {
    redirect(account_url('privacy', 'download'));
}
verify_csrf();
$password = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
if (($problem = current_password_problem($user, $password)) !== '') {
    flash('error', $problem . ' Your data wasn\'t downloaded.');
    redirect(account_url('privacy', 'download'));
}
$uid = (int) $user['id'];

$rows = function (string $sql, array $params) {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
};

/* ---------- Gather everything ---------- */
$account = [];
foreach (['username', 'email', 'display_name', 'pronouns', 'area', 'profile_text', 'profile_area_visible', 'show_last_seen',
    'size_clothing', 'size_shoes', 'size_gear', 'measurements', 'cat_skin', 'cat_name', 'cat_where',
    'last_seen_at', 'approval', 'approval_note', 'join_note', 'email_verified_at', 'discreet_mode', 'is_admin',
    'listings_paused_at', 'away_message', 'away_until', 'away_autoreply', 'help_alerts', 'admin_digest', 'quiet_from', 'quiet_until', 'swap_match_searches', 'swap_match_alerts', 'quick_replies_folded', 'read_receipts', 'hidden_badges', 'discord_dm', 'discord_muted', 'checklist', 'discord_id', 'discord_username', 'discord_role_ok',
    'discord_checked_at', 'approved_by_discord', 'created_at'] as $k) {
    if (array_key_exists($k, $user)) {
        $account[$k] = $user[$k];
    }
}
$account['email_preferences'] = [];
foreach ($user as $k => $val) {
    if (str_starts_with($k, 'email_notify_')) {
        $account['email_preferences'][substr($k, 13)] = (bool) $val;
    }
}
$account['two_factor_sign_in'] = [
    'authenticator_app' => !empty($user['totp_secret']),
    'passkeys' => $rows('SELECT name, created_at, last_used_at FROM passkeys WHERE user_id = ?', [$uid]),
    'recovery_codes_left' => recovery_codes_left($uid),
];
$account['push_devices'] = (int) $rows('SELECT COUNT(*) AS n FROM push_subscriptions WHERE user_id = ?', [$uid])[0]['n'];
$account['signed_in_devices'] = $rows('SELECT label, created_at, last_seen_at FROM user_sessions WHERE user_id = ? ORDER BY last_seen_at DESC', [$uid]);
$account['good_swaps'] = good_swap_count($uid);
$account['muted_words'] = muted_words($user);
$account['muted_categories'] = muted_categories($user);
$account['push_alerts_turned_off'] = push_muted_categories($user['push_muted'] ?? '');
$account['warnings_from_the_site_team'] = $rows('SELECT reason, created_at FROM member_warnings WHERE user_id = ? ORDER BY created_at', [$uid]);

$listings = $rows('SELECT * FROM listings WHERE user_id = ? ORDER BY created_at', [$uid]);
$photoFiles = []; // [path inside the zip => file on disk]
foreach ($listings as &$l) {
    unset($l['user_id']);
    $l['details'] = $l['details'] !== null ? (json_decode((string) $l['details'], true) ?? $l['details']) : null;
    $l['photos'] = [];
    foreach (listing_photos((int) $l['id']) as $i => $p) {
        $name = 'photos/listing-' . (int) $l['id'] . '-' . ($i + 1) . '.' . pathinfo($p['file'], PATHINFO_EXTENSION);
        $l['photos'][] = ['file' => $name, 'description' => $p['alt_text']];
        $photoFiles[$name] = config('upload_dir') . '/' . $p['file'];
    }
    $l['events_and_places'] = array_column(listing_meetups((int) $l['id'], false), 'name');
}
unset($l);
if (!empty($user['profile_photo']) && preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|gif)$/', $user['profile_photo'])) {
    $account['profile_photo'] = 'photos/profile.' . pathinfo($user['profile_photo'], PATHINFO_EXTENSION);
    $photoFiles[$account['profile_photo']] = config('upload_dir') . '/' . $user['profile_photo'];
}

$messages = $rows(
    "SELECT m.created_at, m.read_at, IF(m.sender_id = ?, 'sent', 'received') AS direction,
            other.display_name AS other_member, l.title AS about_listing,
            CASE WHEN m.hidden_at IS NOT NULL THEN '(hidden by a moderator)'
                 WHEN m.deleted_at IS NOT NULL AND m.sender_id <> ? THEN '(message deleted by the sender)' ELSE m.body END AS body, m.id AS message_ref,
            EXISTS (SELECT 1 FROM message_stars st WHERE st.message_id = m.id AND st.user_id = ?) AS starred_by_you
     FROM messages m
     JOIN users other ON other.id = IF(m.sender_id = ?, m.recipient_id, m.sender_id)
     LEFT JOIN listings l ON l.id = m.listing_id
     WHERE m.sender_id = ? OR m.recipient_id = ? ORDER BY m.created_at",
    [$uid, $uid, $uid, $uid, $uid, $uid]
);
// Photos sent in messages: the member's own are included as files; ones the other member sent
// are only counted, since they're that member's photos.
$messagePhotoFiles = message_photos_for(array_column($messages, 'message_ref'));
foreach ($messages as $mi => &$m) {
    $files = $messagePhotoFiles[(int) $m['message_ref']] ?? [];
    unset($m['message_ref']);
    if (!$files) {
        continue;
    }
    if ($m['direction'] === 'sent') {
        $m['photos'] = [];
        foreach ($files as $pi => $photo) {
            $file = (string) $photo['file'];
            if (preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|gif)$/', $file)) {
                $name = 'photos/message-' . ($mi + 1) . '-' . ($pi + 1) . '.' . pathinfo($file, PATHINFO_EXTENSION);
                $m['photos'][] = $photo['alt'] !== '' ? ['file' => $name, 'description' => $photo['alt']] : $name;
                $photoFiles[$name] = config('upload_dir') . '/' . $file;
            }
        }
    } else {
        $m['photos_from_other_member'] = count($files);
    }
}
unset($m);
$offers = $rows(
    "SELECT o.created_at, IF(o.buyer_id = ?, 'you were buying', 'you were selling') AS your_side,
            other.display_name AS other_member, l.title AS about_listing,
            IF((o.made_by = 'buyer') = (o.buyer_id = ?), 'you', 'them') AS offered_by,
            o.amount_pence, o.status, o.responded_at
     FROM listing_offers o
     JOIN users other ON other.id = IF(o.buyer_id = ?, o.seller_id, o.buyer_id)
     LEFT JOIN listings l ON l.id = o.listing_id
     WHERE o.buyer_id = ? OR o.seller_id = ? ORDER BY o.created_at",
    [$uid, $uid, $uid, $uid, $uid]
);
$meetups = $rows(
    "SELECT p.created_at, IF(p.proposer_id = ?, 'you proposed', 'they proposed') AS who_proposed,
            other.display_name AS other_member, l.title AS about_listing, p.starts_at, p.location, p.meetup_name,
            p.note, p.handover AS meet_or_drop_off, p.status, IF(p.proposer_id = ?, p.proposer_completed_at, p.recipient_completed_at) AS you_confirmed_complete_at,
            IF(p.proposer_id = ?, p.proposer_checkin, p.recipient_checkin) AS your_checkin_answer,
            (SELECT COUNT(*) FROM swap_feedback f WHERE f.proposal_id = p.id AND f.from_user_id = ?) AS you_said_it_went_well
     FROM meetup_proposals p
     JOIN users other ON other.id = IF(p.proposer_id = ?, p.recipient_id, p.proposer_id)
     LEFT JOIN listings l ON l.id = p.listing_id
     WHERE p.proposer_id = ? OR p.recipient_id = ? ORDER BY p.created_at",
    [$uid, $uid, $uid, $uid, $uid, $uid, $uid]
);
$timeSwapHours = $rows(
    "SELECT h.session_on, h.minutes, IF(h.giver_id = ?, 'you helped them', 'they helped you') AS who_helped,
            other.display_name AS other_member, l.title AS about_listing, h.created_at
     FROM time_swap_hours h
     JOIN users other ON other.id = IF(h.giver_id = ?, h.receiver_id, h.giver_id)
     LEFT JOIN listings l ON l.id = h.listing_id
     WHERE h.giver_id = ? OR h.receiver_id = ? ORDER BY h.session_on, h.id",
    [$uid, $uid, $uid, $uid]
);
$conversationStates = $rows(
    "SELECT other.display_name AS other_member, l.title AS about_listing, IF(c.archived = 1, 'archived', 'kept in inbox') AS your_choice, c.updated_at, c.snoozed_until, c.muted, c.note AS your_private_note
     FROM conversation_states c JOIN users other ON other.id = c.other_id JOIN listings l ON l.id = c.listing_id
     WHERE c.user_id = ? ORDER BY c.updated_at",
    [$uid]
);
$eventRsvps = $rows(
    'SELECT r.event_date, r.created_at, m.name AS event_name, m.location
     FROM meetup_rsvps r JOIN meetups m ON m.id = r.meetup_id
     WHERE r.user_id = ? ORDER BY r.event_date',
    [$uid]
);
$charityDonations = $rows(
    'SELECT d.charity_name, d.amount_pence, d.donated_at, l.title AS listing_title
     FROM charity_donations d LEFT JOIN listings l ON l.id = d.listing_id
     WHERE d.seller_id = ? ORDER BY d.donated_at',
    [$uid]
);
$bundles = $rows('SELECT id, title, description, price_pence, status, review_note, created_at, updated_at
                  FROM bundles WHERE user_id = ? ORDER BY created_at', [$uid]);
foreach ($bundles as &$b) {
    $b['listings'] = array_column($rows('SELECT l.title FROM bundle_listings bl JOIN listings l ON l.id = bl.listing_id
                                         WHERE bl.bundle_id = ? ORDER BY bl.position', [(int) $b['id']]), 'title');
}
unset($b);
$wanted = $rows('SELECT id, category, subcategory, title, description, size, area, needed_by, status, created_at, updated_at
                 FROM wanted_posts WHERE user_id = ? ORDER BY created_at', [$uid]);
$wantedOffers = $rows('SELECT o.created_at, w.title AS wanted_post, l.title AS your_listing
                       FROM wanted_offers o JOIN wanted_posts w ON w.id = o.wanted_id JOIN listings l ON l.id = o.listing_id
                       WHERE o.user_id = ? ORDER BY o.created_at', [$uid]);
$savedSearches = array_map(function ($s) {
    $s['criteria'] = json_decode((string) $s['criteria'], true) ?? $s['criteria'];
    return $s;
}, $rows('SELECT name, criteria, created_at, last_sent_at FROM saved_searches WHERE user_id = ? ORDER BY created_at', [$uid]));
$favourites = $rows('SELECT s.created_at AS favourited_at, l.title FROM saved_listings s JOIN listings l ON l.id = s.listing_id
                     WHERE s.user_id = ? ORDER BY s.created_at', [$uid]);
$following = $rows('SELECT u.display_name, f.created_at FROM member_follows f JOIN users u ON u.id = f.followed_id WHERE f.follower_id = ?', [$uid]);
$blocked = $rows('SELECT u.display_name, b.created_at FROM member_blocks b JOIN users u ON u.id = b.blocked_id WHERE b.blocker_id = ?', [$uid]);
$reports = $rows('SELECT reason, details, status, created_at, reviewed_at FROM member_reports WHERE reporter_id = ? ORDER BY created_at', [$uid]);
$myQuickReplies = $rows('SELECT body, created_at FROM member_quick_replies WHERE user_id = ? ORDER BY id', [$uid]);
$organisationsYouRun = $rows(
    'SELECT o.name, o.kind, o.status, om.role, om.shown AS shown_on_profiles, om.created_at AS invited_or_added_at, om.accepted_at,
            IF(o.requested_by = ?, o.request_note, NULL) AS your_note_to_the_team
     FROM organisation_members om JOIN organisations o ON o.id = om.organisation_id
     WHERE om.user_id = ? ORDER BY om.created_at',
    [$uid, $uid]
);
// Books you asked to borrow or borrowed, and loans of your own books (without the borrower's name).
$booksYouBorrowed = $rows(
    'SELECT l.title, bl.status, bl.days, bl.note AS your_note, bl.owner_note AS owners_reply, bl.created_at AS asked_at,
            bl.decided_at, bl.due_on, bl.returned_at
     FROM book_loans bl JOIN listings l ON l.id = bl.listing_id WHERE bl.borrower_id = ? ORDER BY bl.id',
    [$uid]
);
$yourBooksLent = $rows(
    'SELECT l.title, bl.status, bl.days, bl.created_at AS asked_at, bl.decided_at, bl.due_on, bl.returned_at
     FROM book_loans bl JOIN listings l ON l.id = bl.listing_id WHERE l.user_id = ? ORDER BY bl.id',
    [$uid]
);
$bookWaitlists = $rows(
    'SELECT l.title, w.created_at AS joined_at FROM book_waitlist w JOIN listings l ON l.id = w.listing_id WHERE w.user_id = ? ORDER BY w.created_at',
    [$uid]
);
// What you did to organisation profiles, as their owners see it on its activity page.
$organisationActivity = $rows(
    'SELECT o.name AS organisation, ol.action, ol.detail, ol.by_team AS as_the_site_team, ol.created_at
     FROM organisation_log ol JOIN organisations o ON o.id = ol.organisation_id
     WHERE ol.actor_id = ? ORDER BY ol.id',
    [$uid]
);
$organisationMessages = $rows(
    'SELECT o.name AS organisation, l.title AS about_listing, m.body, m.created_at
     FROM messages m JOIN organisations o ON o.account_id = m.sender_id JOIN listings l ON l.id = m.listing_id
     WHERE m.sent_by = ? AND m.deleted_at IS NULL ORDER BY m.created_at',
    [$uid]
);
$notifications = $rows('SELECT type, title, body, created_at, read_at FROM notifications WHERE user_id = ? ORDER BY created_at', [$uid]);

$site = site_name();
$export = [
    'about' => "Your data from {$site}, downloaded " . gmdate('Y-m-d H:i') . ' UTC. Times are in UTC. Amounts are in pence.',
    'account' => $account,
    'listings' => $listings,
    'bundles' => $bundles,
    'wanted_posts' => $wanted,
    'wanted_offers_you_made' => $wantedOffers,
    'messages' => $messages,
    'offers' => $offers,
    'meetup_plans' => $meetups,
    'time_swap_hours' => $timeSwapHours,
    'conversations_you_archived_or_kept' => $conversationStates,
    'event_rsvps' => $eventRsvps,
    'confirmed_charity_donations' => $charityDonations,
    'organisations_you_run_or_were_invited_to' => $organisationsYouRun,
    'messages_you_wrote_for_organisations' => $organisationMessages,
    'organisation_activity_you_did' => $organisationActivity,
    'books_you_asked_to_borrow_or_borrowed' => $booksYouBorrowed,
    'loans_of_your_books' => $yourBooksLent,
    'book_waitlists_you_are_on' => $bookWaitlists,
    'saved_searches' => $savedSearches,
    'favourites' => $favourites,
    'members_you_follow' => $following,
    'members_you_blocked' => $blocked,
    'reports_you_made' => $reports,
    'notifications' => $notifications,
    'your_quick_replies' => $myQuickReplies,
];
$json = json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
$base = 'my-data-' . gmdate('Y-m-d');

/* ---------- Send it ---------- */
header('Cache-Control: no-store');
if (class_exists('ZipArchive')) {
    $tmp = tempnam(sys_get_temp_dir(), 'export');
    $zip = new ZipArchive();
    if ($tmp !== false && $zip->open($tmp, ZipArchive::OVERWRITE) === true) {
        $zip->addFromString("{$base}/data.json", (string) $json);
        $zip->addFromString("{$base}/README.txt",
            "Your data from {$site}\r\n\r\n"
            . "data.json  - everything we hold about you: your account and preferences (including muted words), listings, bundles, wanted posts,\r\n"
            . "             messages, offers, meet-up plans, favourites and saved searches, people you follow or blocked,\r\n"
            . "             event RSVPs, confirmed donations, reports you made and notifications. Open it in any text editor.\r\n"
            . "photos/    - your listing photos, profile photo and photos you sent in messages.\r\n\r\n"
            . "Other members are shown by display name only. Security details such as your password are never included.\r\n"
            . "Questions? See the privacy policy on the site.\r\n");
        foreach ($photoFiles as $name => $path) {
            if (is_file($path)) {
                $zip->addFile($path, "{$base}/{$name}");
            }
        }
        $zip->close();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $base . '.zip"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp);
        unlink($tmp);
        exit;
    }
}
// No zip support: the data on its own (photos are listed by name in it).
header('Content-Type: application/json; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $base . '.json"');
echo $json;
