<?php
declare(strict_types=1);

// Runs from the command line, or once a day from cron.php (which includes this file).
if (PHP_SAPI !== 'cli' && !defined('EUPHORIA_CRON')) {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/bootstrap.php';

if (mail_enabled() && (setting('site_url') ?? '') === '') {
    $msg = "Set the public site address in Admin → Email before sending daily notifications.";
    if (defined('EUPHORIA_CRON')) {
        echo $msg;
        return;
    }
    fwrite(STDERR, $msg . "\n");
    exit(1);
}
if ((int) db()->query("SELECT GET_LOCK('euphoria-daily-notifications', 0)")->fetchColumn() !== 1) {
    echo "Another daily notification run is already in progress.\n";
    return;
}

$sent = 0;
$advanced = 0;
$expired = 0;
$reminded = 0;
$pushed = 0;

$staleCandidates = db()->query(
    "SELECT l.id, l.title, l.availability_reminder_at, u.id AS user_id, u.email, u.display_name,
            u.email_notify_listing_availability
     FROM listings l JOIN users u ON u.id = l.user_id
     WHERE l.status = 'active' AND u.listings_paused_at IS NULL
       AND l.availability_reminder_at IS NOT NULL
       AND l.availability_reminder_at <= UTC_TIMESTAMP() - INTERVAL 7 DAY
       AND l.availability_confirmed_at <= l.availability_reminder_at
     ORDER BY l.id"
)->fetchAll();
$expire = db()->prepare(
    "UPDATE listings SET status = 'stale', reserved = 0, updated_at = UTC_TIMESTAMP()
     WHERE id = ? AND status = 'active' AND availability_reminder_at = ?
       AND availability_confirmed_at <= availability_reminder_at"
);
foreach ($staleCandidates as $listing) {
    $expire->execute([(int) $listing['id'], $listing['availability_reminder_at']]);
    if (!$expire->rowCount()) {
        continue;
    }
    $expired++;
    create_notification((int) $listing['user_id'], 'listing_availability', 'Listing hidden',
        'Your listing was hidden because availability was not confirmed.', 'my-listings');
    if (mail_enabled() && email_notification_enabled('listing_availability', $listing)) {
        $site = site_name();
        $body = "Hi {$listing['display_name']},\n\n"
            . "Your listing “{$listing['title']}” has been hidden because you didn't confirm it was still available.\n"
            . "You can make it visible again from your listings page:\n"
            . site_url('listing?id=' . (int) $listing['id'])
            . "\n\n{$site}\n";
        send_email($listing['email'], "Your listing was hidden from {$site}", $body);
    }
    if (send_push_to_user((int) $listing['user_id'], 'Listing hidden',
        'Your listing was hidden because availability was not confirmed.', 'my-listings', 'listing-stale-' . (int) $listing['id'])) {
        $pushed++;
    }
}

$reminderCandidates = db()->query(
    "SELECT l.id, l.title, l.availability_confirmed_at, u.id AS user_id, u.email, u.display_name,
            u.email_notify_listing_availability, u.email_verified_at
     FROM listings l JOIN users u ON u.id = l.user_id
     WHERE l.status = 'active' AND l.availability_reminder_at IS NULL
       AND l.availability_confirmed_at <= UTC_TIMESTAMP() - INTERVAL 30 DAY
       AND u.approval = 'approved' AND u.is_banned = 0 AND u.listings_paused_at IS NULL
     ORDER BY l.id"
)->fetchAll();
$markReminder = db()->prepare(
    "UPDATE listings SET availability_reminder_at = UTC_TIMESTAMP()
     WHERE id = ? AND status = 'active' AND availability_reminder_at IS NULL
       AND availability_confirmed_at = ?"
);
foreach ($reminderCandidates as $listing) {
    $site = site_name();
    $body = "Hi {$listing['display_name']},\n\n"
        . "Is your listing “{$listing['title']}” still available?\n"
        . "Confirm within 7 days to keep it visible. Otherwise it will be hidden until you confirm again:\n"
        . site_url('listing?id=' . (int) $listing['id'])
        . "\n\n{$site}\n";
    $emailSent = mail_enabled() && !empty($listing['email_verified_at'])
        && email_notification_enabled('listing_availability', $listing)
        && send_email($listing['email'], "Is your listing still available? — {$site}", $body);
    create_notification((int) $listing['user_id'], 'listing_availability', 'Confirm your listing',
        'Please confirm your listing is still available.', 'my-listings');
    $pushSent = send_push_to_user((int) $listing['user_id'], 'Confirm your listing',
        'Please confirm your listing is still available.', 'my-listings', 'listing-reminder-' . (int) $listing['id']);
    if ($pushSent) {
        $pushed++;
    }
    $markReminder->execute([(int) $listing['id'], $listing['availability_confirmed_at']]);
    $reminded += $markReminder->rowCount();
}

$due = db()->query(
    "SELECT s.id AS search_id, s.user_id, s.name, s.criteria, s.last_sent_at,
            u.email, u.display_name, u.email_notify_search_digest, u.email_verified_at, u.search_digest_sent_at,
            u.muted_words, u.muted_categories
     FROM saved_searches s JOIN users u ON u.id = s.user_id
     WHERE s.last_sent_at <= UTC_TIMESTAMP() - INTERVAL 7 DAY
       AND u.search_digest_sent_at <= UTC_TIMESTAMP() - INTERVAL 7 DAY
       AND u.approval = 'approved' AND u.is_banned = 0
     ORDER BY s.user_id, s.id"
)->fetchAll();

$savedChanges = db()->query(
    "SELECT s.user_id, s.listing_id, s.last_seen_price_pence, s.last_seen_status, s.last_seen_reserved,
            l.title, l.area, l.show_area, l.price_pence, l.kind, l.status, l.reserved, l.updated_at,
            u.email, u.display_name, u.email_notify_search_digest, u.email_verified_at, u.search_digest_sent_at
     FROM saved_listings s
     JOIN listings l ON l.id = s.listing_id
     JOIN users u ON u.id = s.user_id
     JOIN users owner ON owner.id = l.user_id
     WHERE l.updated_at >= s.last_notified_at
       AND (NOT (s.last_seen_price_pence <=> l.price_pence)
            OR s.last_seen_status <> l.status OR s.last_seen_reserved <> l.reserved)
       AND u.approval = 'approved' AND u.is_banned = 0
       AND u.search_digest_sent_at <= UTC_TIMESTAMP() - INTERVAL 7 DAY
       AND owner.is_banned = 0 AND owner.listings_paused_at IS NULL
       AND NOT EXISTS (
           SELECT 1 FROM member_blocks mb
           WHERE (mb.blocker_id = s.user_id AND mb.blocked_id = l.user_id)
              OR (mb.blocker_id = l.user_id AND mb.blocked_id = s.user_id)
       )
     ORDER BY s.user_id, l.updated_at DESC, s.listing_id
     LIMIT 2000"
)->fetchAll();

$byUser = [];
foreach ($due as $search) {
    $userId = (int) $search['user_id'];
    $byUser[$userId]['user'] = $search;
    $byUser[$userId]['searches'][] = $search;
}
foreach ($savedChanges as $change) {
    $userId = (int) $change['user_id'];
    $byUser[$userId]['user'] ??= $change;
    $byUser[$userId]['saved_changes'][] = $change;
}

$updateSearch = db()->prepare('UPDATE saved_searches SET last_sent_at = UTC_TIMESTAMP() WHERE id = ? AND user_id = ?');
$updateDigest = db()->prepare('UPDATE users SET search_digest_sent_at = UTC_TIMESTAMP() WHERE id = ?');
$updateSaved = db()->prepare(
    'UPDATE saved_listings s JOIN listings l ON l.id = s.listing_id
     SET s.last_notified_at = UTC_TIMESTAMP(), s.last_seen_price_pence = l.price_pence,
         s.last_seen_status = l.status, s.last_seen_reserved = l.reserved
     WHERE s.user_id = ? AND s.listing_id = ? AND l.updated_at = ?'
);

foreach ($byUser as $userId => $group) {
    $member = $group['user'];
    $searches = $group['searches'] ?? [];
    $groupChanges = $group['saved_changes'] ?? [];
    $emailEligible = mail_enabled() && !empty($member['email_verified_at'])
        && email_notification_enabled('search_digest', $member);
    $pushEligible = push_user_has_subscriptions((int) $userId);
    $changes = array_slice($groupChanges, 0, 20);
    $matches = [];

    foreach ($searches as $search) {
        $decoded = json_decode($search['criteria'], true);
        if (!is_array($decoded)) {
            error_log('Euphoria Exchange: invalid saved-search criteria for search ' . (int) $search['search_id']);
            continue;
        }
        $criteria = array_replace(
            [
                'cat' => '', 'sub' => '', 'kind' => '', 'condition' => '', 'size' => '',
                'q' => '', 'area' => '', 'meetup' => 0, 'details' => [],
                'brand' => '', 'colour' => '', 'material' => '', 'price_min' => 0, 'price_max' => 0,
            ],
            $decoded
        );
        if (!is_array($criteria['details'])) {
            $criteria['details'] = [];
        }
        [$sql, $params] = saved_search_query($criteria, (int) $userId, $search['last_sent_at'], $search);
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $listing) {
            $matches[(int) $listing['id']] = $listing;
        }
    }

    if (!$matches && !$changes) {
        foreach ($searches as $search) {
            $updateSearch->execute([(int) $search['search_id'], (int) $userId]);
            $advanced++;
        }
        continue;
    }

    uasort($matches, static fn (array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));
    $matches = array_slice($matches, 0, 20, true);
    $sections = [];
    if ($matches) {
        $lines = [];
        foreach ($matches as $listing) {
            $line = '- ' . $listing['title'] . (!empty($listing['show_area']) && $listing['area'] !== '' ? ' (' . $listing['area'] . ')' : '');
            if ($listing['price_pence'] !== null) {
                $line .= ' — ' . money((int) $listing['price_pence']);
            } elseif ($listing['kind'] === 'free') {
                $line .= ' — Free';
            } else {
                $line .= ' — ' . LISTING_KINDS[$listing['kind']];
            }
            $lines[] = $line . "\n  " . site_url('listing?id=' . (int) $listing['id']);
        }
        $sections[] = "New listings matching your saved searches:\n\n" . implode("\n\n", $lines);
    }

    if ($changes) {
        $labels = [
            'active' => 'available',
            'done' => 'sold',
            'pending' => 'temporarily unavailable while under review',
            'rejected' => 'not available',
            'stale' => 'hidden until the lister confirms availability',
        ];
        $lines = [];
        foreach ($changes as $change) {
            $line = '- ' . $change['title'];
            if ($change['last_seen_price_pence'] !== $change['price_pence']) {
                $line .= ': now ' . ($change['price_pence'] === null
                    ? LISTING_KINDS[$change['kind']]
                    : money((int) $change['price_pence']));
            }
            if ($change['last_seen_status'] !== $change['status']) {
                $line .= ' — ' . ($labels[$change['status']] ?? 'updated');
            } elseif ((int) $change['last_seen_reserved'] !== (int) $change['reserved']) {
                $line .= $change['reserved'] ? ' — reserved' : ' — available again';
            }
            $lines[] = in_array($change['status'], ['active', 'done'], true)
                ? $line . "\n  " . site_url('listing?id=' . (int) $change['listing_id'])
                : $line . "\n  This listing is currently not visible.";
        }
        $sections[] = "Changes to your favourites:\n\n" . implode("\n\n", $lines);
    }

    $site = site_name();
    $body = "Hi {$member['display_name']},\n\n" . implode("\n\n", $sections)
        . "\n\nManage your favourites and saved searches, or change email preferences:\n"
        . site_url('saved') . "\n\n{$site}\n";
    if ($emailEligible) {
        send_email($member['email'], "Your weekly listing digest from {$site}", $body);
    }
    $pushBody = trim(($matches ? count($matches) . ' new listing match' . (count($matches) === 1 ? '' : 'es') : '')
        . ($matches && $changes ? ' and ' : '')
        . ($changes ? count($changes) . ' update' . (count($changes) === 1 ? '' : 's') . ' to your favourites' : ''));
    create_notification((int) $userId, 'search_digest', 'Your weekly listing update', $pushBody, 'saved');
    $pushSent = $pushEligible && send_push_to_user((int) $userId, 'Your weekly listing update', $pushBody,
        'saved', 'weekly-listing-digest');
    if ($pushSent) {
        $pushed++;
    }
    $sent++;
    $updateDigest->execute([$userId]);
    foreach ($searches as $search) {
        $updateSearch->execute([(int) $search['search_id'], (int) $userId]);
        $advanced++;
    }
    foreach ($changes as $change) {
        $updateSaved->execute([$userId, (int) $change['listing_id'], $change['updated_at']]);
    }
}

db()->query("SELECT RELEASE_LOCK('euphoria-daily-notifications')");
echo "Sent {$sent} digest(s); delivered {$pushed} push notification(s); advanced {$advanced} saved search(es); sent {$reminded} availability reminder(s); hid {$expired} stale listing(s).\n";
