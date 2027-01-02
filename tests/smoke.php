<?php
declare(strict_types=1);

/*
 * Smoke test: loads every page as a visitor, a member, a moderator and an admin,
 * and fails on any server error (HTTP 500), PHP warning, notice, deprecation or
 * fatal error, on the page or in error.log.
 *
 *   1. Create an EMPTY test database and a user for it in MySQL/MariaDB.
 *   2. cp tests/test-config.example.php tests/test-config.php   (and fill it in)
 *   3. EUPHORIA_CONFIG=tests/test-config.php php tests/smoke.php
 *
 * It DELETES EVERYTHING in the test database first, so it refuses to run unless the
 * config says 'is_test_database' => true.
 */

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
$root = dirname(__DIR__) . '/UPLOAD';  // the site itself
$configPath = (string) getenv('EUPHORIA_CONFIG');
if ($configPath === '' || !is_file($configPath)) {
    fwrite(STDERR, "Set EUPHORIA_CONFIG to a test config (copy tests/test-config.example.php).\n");
    exit(2);
}
$configPath = realpath($configPath);
$cfg = require $configPath;
if (empty($cfg['is_test_database'])) {
    fwrite(STDERR, "Refusing to run: the test config must set 'is_test_database' => true (this test empties the database).\n");
    exit(2);
}

/* ---------- 1. Fresh test database ---------- */
$pdo = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['db_host'], (int) ($cfg['db_port'] ?? 3306), $cfg['db_name']),
    $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
    $pdo->exec('DROP TABLE `' . str_replace('`', '', $table) . '`');
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$emptiedNote = "Emptied test database {$cfg['db_name']}.\n"; // printed after bootstrap.php has started the session

// Load the site in this process to create the tables and seed data.
putenv('EUPHORIA_CONFIG=' . $configPath);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require $root . '/bootstrap.php';
echo $emptiedNote;
$db = db();

/* ---------- 2. Seed data ---------- */
$password = 'smoke-test-password-1';
$hash = password_hash($password, PASSWORD_DEFAULT);
$newUser = function (string $username, array $extra = []) use ($db, $hash): int {
    $cols = array_merge([
        'username' => $username, 'email' => $username . '@example.test', 'password_hash' => $hash,
        'display_name' => ucfirst($username), 'pronouns' => 'they/them', 'area' => 'Gloucester',
        'approval' => 'approved', 'email_verified_at' => gmdate('Y-m-d H:i:s'),
    ], $extra);
    $db->prepare('INSERT INTO users (' . implode(', ', array_keys($cols)) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
        ->execute(array_values($cols));
    return (int) $db->lastInsertId();
};
$memberId = $newUser('member', ['size_clothing' => 'UK 14, M', 'size_shoes' => 'UK 7',
    'muted_words' => "sequins\nfaux fur", 'muted_categories' => 'gear/packers,books']);
$sellerId = $newUser('seller');
$moderatorId = $newUser('moderator', ['is_moderator' => 1]);
$adminId = $newUser('admin', ['is_admin' => 1]);

foreach (['wanted_enabled' => '1', 'demo_enabled' => '1', 'charity_enabled' => '1', 'public_meetups' => '1',
    // Discord verification set up, so its panels show (pages never contact Discord; only cron does).
    'discord_verify_enabled' => '1', 'discord_client_id' => '123456789012345678', 'discord_client_secret' => 'smoke-secret',
    'discord_guild_id' => '223456789012345678', 'discord_role_ids' => '323456789012345678', 'discord_bot_token' => 'smoke-bot',
    'discord_role_hint' => 'Ask for the Verified role.', 'discord_invite_url' => 'https://discord.gg/smoketest'] as $k => $v) {
    set_setting($k, $v);
}
$db->prepare("UPDATE users SET discord_id = ?, discord_username = 'smoke-member', discord_role_ok = 1, discord_checked_at = UTC_TIMESTAMP() WHERE id = ?")
    ->execute(['423456789012345678', $memberId]);
$db->prepare('INSERT INTO charities (name, number, website, description) VALUES (?, ?, ?, ?)')
    ->execute(['Test Trans Support', '123456', 'https://example.test', 'A test charity.']);
$charityId = (int) $db->lastInsertId();
// Organisations: one approved (run by the seller, with the member as a manager), one waiting for the team.
$db->prepare("INSERT INTO organisations (name, kind, description, website, area, status, requested_by, request_note) VALUES (?, 'group', ?, ?, 'Gloucester', 'approved', ?, ?)")
    ->execute(['Smoke Swap Collective', 'Monthly clothes swaps for the community.', 'https://example.test', $sellerId, 'I run it.']);
$orgId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO organisation_members (organisation_id, user_id, role, accepted_at) VALUES (?, ?, 'owner', UTC_TIMESTAMP()), (?, ?, 'manager', UTC_TIMESTAMP())")
    ->execute([$orgId, $sellerId, $orgId, $memberId]);
$db->prepare("INSERT INTO organisations (name, kind, description, status, requested_by, request_note) VALUES (?, 'charity', ?, 'pending', ?, ?)")
    ->execute(['Waiting Charity', 'A charity waiting for approval.', $memberId, 'I volunteer there.']);
$pendingOrgId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO organisation_members (organisation_id, user_id, role, accepted_at) VALUES (?, ?, 'owner', UTC_TIMESTAMP())")->execute([$pendingOrgId, $memberId]);

$newListing = function (int $userId, array $extra = []) use ($db): int {
    $cols = array_merge([
        'user_id' => $userId, 'category' => 'clothing', 'subcategory' => 'tops', 'title' => 'Smoke test top',
        'description' => 'A perfectly ordinary test listing.', 'kind' => 'sell', 'price_pence' => 800,
        'item_condition' => 'good', 'size' => 'UK 14', 'area' => 'Kingsholm', 'show_area' => 1,
        'area_precision' => 'town', 'area_shown' => 'Gloucester',
        'details' => json_encode(['brand' => 'Testbrand', 'colour' => 'navy']), 'status' => 'active',
    ], $extra);
    $db->prepare('INSERT INTO listings (' . implode(', ', array_keys($cols)) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
        ->execute(array_values($cols));
    return (int) $db->lastInsertId();
};
$listingId = $newListing($sellerId, ['charity_id' => $charityId, 'charity_percent' => 25]);
$swapId = $newListing($sellerId, ['kind' => 'swap', 'price_pence' => null, 'swap_for' => 'Jeans', 'category' => 'shoes', 'subcategory' => 'boots-heels', 'size' => 'UK 7']);
$freeId = $newListing($memberId, ['kind' => 'free', 'price_pence' => null, 'show_area' => 0, 'area' => '', 'area_shown' => '']);
$pendingId = $newListing($sellerId, ['status' => 'pending', 'title' => 'Waiting for review']);
$draftId = $newListing($memberId, ['status' => 'draft', 'title' => 'Half-finished draft', 'category' => '', 'subcategory' => '', 'item_condition' => null]);
$soldId = $newListing($memberId, ['status' => 'done', 'title' => 'Already gone', 'sold_to' => $sellerId]);
// The approved organisation's picture, its own account and a listing for it (organisation_lib.php).
$orgPhoto = null;
if (function_exists('imagepng')) {
    $orgPhoto = bin2hex(random_bytes(16)) . '.png';
    $orgImage = imagecreatetruecolor(8, 8);
    imagepng($orgImage, photo_upload_directory() . '/' . $orgPhoto);
    $db->prepare('UPDATE organisations SET photo = ?, cover = ? WHERE id = ?')->execute([$orgPhoto, $orgPhoto, $orgId]); // the same image as both, for the pages
}
$orgAccountId = organisation_account_id(find_organisation($orgId));
sync_organisation_account($orgId);
$orgListingId = $newListing($orgAccountId, ['title' => 'Organisation clothes rail', 'kind' => 'sell', 'price_pence' => 500]);
// Books on the bookshelf (book_lib.php): one to buy or borrow, one to borrow, one out on loan (to the admin) and a request.
$bookExtra = ['category' => 'books', 'subcategory' => 'memoirs', 'size' => '', 'lendable' => 1, 'loan_max_days' => 21,
    'details' => json_encode(['author' => 'Smoke Author', 'isbn' => '9780306406157'])];
$bookId = $newListing($sellerId, ['title' => 'Smoke shelf memoir', 'kind' => 'sell', 'price_pence' => 500] + $bookExtra);
$lendBookId = $newListing($sellerId, ['title' => 'Smoke zine to borrow', 'kind' => 'lend', 'price_pence' => null, 'subcategory' => 'zines', 'loan_max_days' => 14] + $bookExtra);
$onLoanBookId = $newListing($sellerId, ['title' => 'Smoke book out on loan', 'kind' => 'lend', 'price_pence' => null] + $bookExtra);
$db->prepare("INSERT INTO book_loans (listing_id, owner_id, borrower_id, status, days, due_on, decided_at) VALUES (?, ?, ?, 'on_loan', 14, UTC_DATE() + INTERVAL 7 DAY, UTC_TIMESTAMP())")
    ->execute([$onLoanBookId, $sellerId, $adminId]);
$db->prepare("INSERT INTO book_loans (listing_id, owner_id, borrower_id, status, days, note) VALUES (?, ?, ?, 'requested', 21, 'Could I borrow it for a few weeks?')")
    ->execute([$bookId, $sellerId, $adminId]);
log_organisation($orgId, $sellerId, 'edited', 'Changed: description'); // so its activity page has a row to show
log_organisation($orgId, $adminId, 'approved', '', true);

$db->prepare("INSERT INTO meetups (kind, name, location, description, starts_at, ends_at) VALUES ('event', ?, ?, ?, ?, ?)")
    ->execute(['Smoke swap', 'Community hall', 'Test event', gmdate('Y-m-d H:i:s', time() + 7 * 86400), gmdate('Y-m-d H:i:s', time() + 7 * 86400 + 7200)]);
$meetupId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO meetups (kind, name, location, description, repeat_rule, repeat_weekday, start_time, end_time) VALUES ('event', ?, ?, ?, 'weekly', 6, '11:00:00', '14:00:00')")
    ->execute(['Weekly swap', 'Library', 'Repeating test event']);
$db->prepare("INSERT INTO meetups (kind, name, location, description, dropoff, dropoff_notes, dropoff_days, dropoff_opens, dropoff_closes) VALUES ('place', ?, ?, ?, 1, ?, 127, '08:00:00', '18:00:00')")
    ->execute(['Test café', 'Near the bus station', 'A test place', 'Leave it with the staff at the counter.']);
$dropoffPlaceId = (int) $db->lastInsertId();
$db->prepare('INSERT INTO listing_meetups (listing_id, meetup_id) VALUES (?, ?)')->execute([$listingId, $meetupId]);

$send = $db->prepare('INSERT INTO messages (listing_id, sender_id, recipient_id, body) VALUES (?, ?, ?, ?)');
$send->execute([$listingId, $memberId, $sellerId, 'Hi! Is this still available?']);
$send->execute([$listingId, $sellerId, $memberId, 'Yes, it is.']);
$db->prepare("INSERT INTO meetup_proposals (listing_id, proposer_id, recipient_id, meetup_id, meetup_name, starts_at, location, status, proposer_completed_at)
              VALUES (?, ?, ?, ?, 'Smoke swap', ?, 'Community hall', 'accepted', UTC_TIMESTAMP())")
    ->execute([$listingId, $memberId, $sellerId, $meetupId, gmdate('Y-m-d H:i:s', time() + 7 * 86400)]);
$proposalId = (int) $db->lastInsertId();
// A meet-up two hours ago, so both members are asked how it went.
$db->prepare("INSERT INTO meetup_proposals (listing_id, proposer_id, recipient_id, starts_at, location, status)
              VALUES (?, ?, ?, ?, 'Community hall', 'accepted')")
    ->execute([$listingId, $sellerId, $memberId, gmdate('Y-m-d H:i:s', time() - 7200)]);
$checkinProposalId = (int) $db->lastInsertId();
// A meet-up in an hour, so the reminder goes out.
$db->prepare("INSERT INTO meetup_proposals (listing_id, proposer_id, recipient_id, starts_at, location, status)
              VALUES (?, ?, ?, ?, 'Library steps', 'accepted')")
    ->execute([$listingId, $memberId, $sellerId, gmdate('Y-m-d H:i:s', time() + 3600)]);
$soonProposalId = (int) $db->lastInsertId();
// Drop-offs (dropoff_lib.php): one agreed at the café, one left at the organisation and waiting to be collected.
$db->prepare("UPDATE organisations SET dropoff = 1, dropoff_address = 'The Hub, 1 Test Street', dropoff_notes = 'Front desk, weekdays', dropoff_days = 31, dropoff_opens = '10:00:00', dropoff_closes = '16:00:00',
    dropoff_closed_from = UTC_DATE() + INTERVAL 20 DAY, dropoff_closed_until = UTC_DATE() + INTERVAL 25 DAY WHERE id = ?")->execute([$orgId]);
$send->execute([$swapId, $memberId, $sellerId, 'Could you leave the boots somewhere?']);
$db->prepare("INSERT INTO meetup_proposals (listing_id, proposer_id, recipient_id, meetup_id, meetup_name, starts_at, location, status, handover, dropoff_code)
              VALUES (?, ?, ?, ?, 'Test café', ?, 'Near the bus station', 'accepted', 'dropoff', 'K7QM4T')")
    ->execute([$swapId, $sellerId, $memberId, $dropoffPlaceId, gmdate('Y-m-d 20:00:00', time() + 3 * 86400)]);
$dropoffProposalId = (int) $db->lastInsertId();
$orgDropoffListingId = $newListing($sellerId, ['title' => 'Left at the organisation', 'kind' => 'free', 'price_pence' => null]);
$db->prepare("INSERT INTO meetup_proposals (listing_id, proposer_id, recipient_id, meetup_name, starts_at, location, status, handover, dropoff_org_id, dropoff_code, proposer_completed_at)
              VALUES (?, ?, ?, 'Smoke Swap Collective', ?, 'The Hub, 1 Test Street', 'accepted', 'dropoff', ?, 'ABC234', UTC_TIMESTAMP())")
    ->execute([$orgDropoffListingId, $sellerId, $adminId, gmdate('Y-m-d 20:00:00', time() + 86400), $orgId]);
// A time-swap (skills) listing, a conversation about it with hours noted, and a help request in its category.
$timeId = $newListing($sellerId, ['title' => 'Trouser hems taken up', 'kind' => 'time', 'price_pence' => null, 'category' => 'skills',
    'subcategory' => 'alterations', 'size' => '', 'item_condition' => null, 'details' => null, 'swap_for' => 'A cuppa and a chat']);
$send->execute([$timeId, $memberId, $sellerId, 'Could you take in some trousers?']);
$send->execute([$timeId, $sellerId, $memberId, 'Happy to!']);
$db->prepare('INSERT INTO time_swap_hours (listing_id, giver_id, receiver_id, minutes, session_on, logged_by) VALUES (?, ?, ?, 90, UTC_DATE(), ?)')
    ->execute([$timeId, $sellerId, $memberId, $sellerId]);
$db->prepare("INSERT INTO wanted_posts (user_id, category, subcategory, title, description) VALUES (?, 'skills', 'alterations', ?, ?)")
    ->execute([$memberId, 'Can someone take in these trousers?', 'About two inches at the waist.']);
$helpWantedId = (int) $db->lastInsertId();
$db->prepare('INSERT INTO listing_view_days (listing_id, day, views) VALUES (?, UTC_DATE(), 12), (?, UTC_DATE() - INTERVAL 3 DAY, 30)')->execute([$listingId, $listingId]);
$db->prepare('INSERT INTO saved_listings (user_id, listing_id) VALUES (?, ?)')->execute([$memberId, $listingId]);
$db->prepare("INSERT INTO wanted_posts (user_id, category, subcategory, title, description, size) VALUES (?, 'clothing', 'tops', ?, ?, 'UK 14')")
    ->execute([$memberId, 'Looking for a navy top', 'Any style, size UK 14 please.']);
$wantedId = (int) $db->lastInsertId();
// Measurements: the seller's top is close to the member's saved pit to pit, so it "fits" by measurement too.
$db->prepare('UPDATE listings SET meas_chest = 520, meas_length = 680 WHERE id = ?')->execute([$listingId]);
$db->prepare('UPDATE users SET measurements = ? WHERE id = ?')->execute(['{"chest":510,"waist":400}', $memberId]);
// A swap match: the member wants boots like the seller's swap listing, and the seller wants trousers like the member's.
$memberSwapId = $newListing($memberId, ['kind' => 'swap', 'price_pence' => null, 'swap_for' => 'Boots', 'title' => 'Wide-leg trousers to swap',
    'subcategory' => 'trousers', 'size' => 'UK 14', 'meas_waist' => 400, 'meas_inside_leg' => 780]);
$db->prepare("INSERT INTO wanted_posts (user_id, category, subcategory, title, description, size) VALUES (?, 'shoes', 'boots-heels', ?, ?, '')")
    ->execute([$memberId, 'Any boots to swap', 'Happy to swap something for boots.']);
$db->prepare("INSERT INTO wanted_posts (user_id, category, subcategory, title, description, size, meas_waist) VALUES (?, 'clothing', 'trousers', ?, ?, '', 410)")
    ->execute([$sellerId, 'Trousers wanted', 'Any trousers, any style.']);
$sellerWantedId = (int) $db->lastInsertId();
$db->prepare('UPDATE users SET swap_match_searches = 1 WHERE id = ?')->execute([$sellerId]);
// Quiet hours (for the account page), and a note and warning for the member history page.
$db->prepare("UPDATE users SET quiet_from = '22:00:00', quiet_until = '07:00:00', quiet_held = 2 WHERE id = ?")->execute([$moderatorId]);
$db->prepare('INSERT INTO member_notes (user_id, author_id, note) VALUES (?, ?, ?)')->execute([$sellerId, $adminId, 'Smoke test note: friendly, slow to reply.']);
// Members a message must never reach (see the refused-message checks in section 6).
$blockerId = $newUser('blocker');
$blockerListingId = $newListing($blockerId, ['title' => 'Listed by a blocker']);
$db->prepare('INSERT INTO member_blocks (blocker_id, blocked_id) VALUES (?, ?)')->execute([$blockerId, $memberId]);
$suspendedId = $newUser('suspended', ['is_banned' => 1]);
$waitingId = $newUser('waiting', ['approval' => 'pending']);
// Bundles, photo descriptions, a paused member and an announcement.
$bundleItemId = $newListing($sellerId, ['title' => 'Second bundle item', 'kind' => 'free', 'price_pence' => null]);
$mutedListingId = $newListing($sellerId, ['title' => 'Sparkly sequins top']);
$db->prepare("INSERT INTO bundles (user_id, title, description, price_pence) VALUES (?, 'Smoke test bundle', 'All together please.', 1200)")
    ->execute([$sellerId]);
$bundleId = (int) $db->lastInsertId();
save_bundle_listings($bundleId, [$listingId, $bundleItemId, $mutedListingId]);
$db->prepare("INSERT INTO bundles (user_id, title, status) VALUES (?, 'Bundle waiting for review', 'pending')")->execute([$sellerId]);
$pendingBundleId = (int) $db->lastInsertId();
save_bundle_listings($pendingBundleId, [$listingId, $swapId]);
save_listing_photos($listingId, [['file' => str_repeat('a', 32) . '.jpg', 'alt' => 'Navy top laid flat']]);
$pausedId = $newUser('paused', ['listings_paused_at' => gmdate('Y-m-d H:i:s'), 'away_until' => gmdate('Y-m-d', strtotime('+10 days'))]);
$pausedListingId = $newListing($pausedId, ['title' => 'Listed by someone on a break']);
$db->prepare("INSERT INTO messages (listing_id, sender_id, recipient_id, body, listing_refs, bundle_id) VALUES (?, ?, ?, ?, ?, ?)")
    ->execute([$listingId, $memberId, $sellerId, 'Could I take the whole bundle?', (string) $swapId, $bundleId]);
$db->prepare("INSERT INTO announcements (body, link_url, audience) VALUES ('The swap meet has moved to the library this Saturday.', 'meetups', 'everyone')")->execute();
if (function_exists('create_offer_for_tests')) {
    create_offer_for_tests($listingId, $memberId, $sellerId);
}
echo "Seeded test data.\n";

/* ---------- 3. Start PHP's built-in server ---------- */
$port = 18000 + random_int(0, 999);
$base = "http://127.0.0.1:{$port}/";
$errorLog = $root . '/error.log';
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $root, __DIR__ . '/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes, $root, ['EUPHORIA_CONFIG' => $configPath] + getenv()
);
register_shutdown_function(function () use ($server) {
    if (is_resource($server)) {
        proc_terminate($server);
    }
});
for ($i = 0; $i < 50 && @file_get_contents($base . 'rules') === false; $i++) {
    usleep(100000);
}

/* ---------- 4. A tiny HTTP client with cookies ---------- */
function http(string $method, string $url, array $cookies = [], array $post = [], array $extraHeaders = []): array
{
    $headers = $extraHeaders;
    if ($cookies) {
        $headers[] = 'Cookie: ' . implode('; ', array_map(fn ($k, $v) => "$k=$v", array_keys($cookies), $cookies));
    }
    $opts = ['method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30];
    if ($post) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $opts['content'] = http_build_query($post);
    }
    $opts['header'] = implode("\r\n", $headers);
    $body = @file_get_contents($url, false, stream_context_create(['http' => $opts]));
    $responseHeaders = $http_response_header ?? [];
    $status = isset($responseHeaders[0]) && preg_match('/\s(\d{3})\s?/', $responseHeaders[0], $m) ? (int) $m[1] : 0;
    foreach ($responseHeaders as $h) {
        if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $h, $m)) {
            $cookies[$m[1]] = $m[2];
        }
    }
    return [$status, (string) $body, $cookies, $responseHeaders];
}

function login(string $base, string $username, string $password): array
{
    [, $page, $cookies] = http('GET', $base . 'login');
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    [$status, , $cookies] = http('POST', $base . 'login', $cookies, ['csrf' => $m[1] ?? '', 'login' => $username, 'password' => $password]);
    if ($status !== 302) {
        throw new RuntimeException("Could not log in as {$username} (HTTP {$status}).");
    }
    return $cookies;
}

/* ---------- 5. Every page ---------- */
$includeOnly = ['bootstrap', 'config', 'config.example'];
$pages = [];
foreach (glob($root . '/*.php') as $file) {
    $name = basename($file, '.php');
    if (in_array($name, $includeOnly, true) || str_ends_with($name, '_lib')) {
        continue;
    }
    $pages[] = $name === 'index' ? '' : $name;
}
$pages = array_merge($pages, [
    "listing?id={$listingId}", "listing?id={$swapId}", "listing?id={$freeId}", "listing?id={$pendingId}",
    "member?id={$sellerId}", "member?id={$memberId}", "wanted?id={$wantedId}",
    "messages?listing={$listingId}&with={$sellerId}", "messages?listing={$listingId}&with={$memberId}",
    "listing-form?id={$listingId}", "listing-form?id={$freeId}", "listing-form?wanted={$wantedId}&cat=clothing/tops",
    "bundle?id={$bundleId}", "bundle?id={$pendingBundleId}", "bundle-form?id={$bundleId}", "listing?id={$mutedListingId}",
    "listing?id={$mutedListingId}&show=1", "listing?id={$pausedListingId}", "member?id={$pausedId}", 'admin?tab=stats&format=csv',
    'messages?view=archived', "report?type=bundle&id={$bundleId}", "report?type=member&id={$sellerId}&proposal={$checkinProposalId}",
    "wanted?id={$wantedId}&show=1", "listing-form?copy={$freeId}", "meetup-flyer?id={$meetupId}",
    "messages?listing={$listingId}&with={$sellerId}&pages=2", '?q=navy+top', '?q=uk',
    "?cat=clothing", "?cat=clothing&sub=tops", "?size=UK+14", "?brand=test&price_max=20", "?might_fit=1", "?meetup={$meetupId}",
    "?q=top&kind=sell&condition=good&colour=navy&material=cotton&price_min=1&area=king",
    'demo?view=listing&id=1', 'demo?view=events', "meetups", "report?type=listing&id={$listingId}",
    "verify?token=" . str_repeat('a', 64), 'magic-link?token=bad', 'reset-password?token=bad',
    'help', 'easy-read', 'accessibility',
    "organisation?id={$orgId}", "organisation?id={$pendingOrgId}", "organisation?id={$orgId}&preview=1", "organisation-messages?id={$orgId}", "organisation-messages?id={$pendingOrgId}", "organisation-log?id={$orgId}", "listing-form?org={$orgId}", "listing?id={$orgListingId}", "listing-form?org={$orgId}&cat=books/other-books", "bookshelf?owner={$orgAccountId}", "bookshelf?owner={$sellerId}&group=owner", "organisation-form?id={$orgId}", "organisation-form?id={$pendingOrgId}", 'organisations?q=swap&kind=group',
    // Drafts (only their writer sees them), a sold listing, and "new since your last visit".
    "listing-form?id={$draftId}", "listing?id={$draftId}", 'my-listings?filter=drafts', "listing?id={$soldId}", '?new=1',
    // Show sold on a profile, and a member on a break with a return date.
    "member?id={$memberId}&sold=1", "messages?listing={$pausedListingId}&with={$pausedId}",
    "meetup-plan-calendar?id={$soonProposalId}",
    // Drop-offs, time-swap hours, help requests and the impact page.
    "messages?listing={$swapId}&with={$memberId}", "messages?listing={$swapId}&with={$sellerId}", "messages?listing={$timeId}&with={$memberId}",
    "messages?listing={$timeId}&with={$sellerId}", "listing?id={$timeId}", "wanted?id={$helpWantedId}", 'wanted-form?help=1',
    "impact?org={$orgId}", 'impact?format=csv', "impact?org={$orgId}&format=csv", 'admin?tab=reports&show=all', 'admin?tab=reports&show=mine',
    // Swap matches, measurements and member history.
    "listing?id={$memberSwapId}", "listing-form?id={$memberSwapId}",
    "admin?tab=users&member={$sellerId}", "admin?tab=users&member={$memberId}", '?format=cards', '?format=cards&page=2&sort=price_low', "wanted?id={$sellerWantedId}", "wanted-form?id={$sellerWantedId}",
    // The bookshelf: each view and grouping, the filters, books in each state, and listing a book.
    'bookshelf?view=grid', 'bookshelf?view=list&group=owner', 'bookshelf?group=recent', 'bookshelf?avail=now',
    'bookshelf?avail=borrow&q=978-0-306-40615-7&genre=memoirs&condition=good&price_min=1&price_max=20', 'bookshelf?avail=buy&q=smoke',
    "listing?id={$bookId}", "listing?id={$lendBookId}", "listing?id={$onLoanBookId}", "listing?id={$bookId}&ask=buy",
    "listing-form?id={$bookId}", "listing-form?id={$lendBookId}", 'listing-form?cat=books/other-books&kind=lend', '?cat=books', 'isbn-lookup?isbn=123',
    // Each Account page (see ACCOUNT_SECTIONS in lib/core/layout.php).
    'account?section=sizes', 'account?section=away', 'account?section=muted', 'account?section=notifications', 'account?section=password', 'account?section=security', 'account?section=privacy',
]);
preg_match('/const ADMIN_TABS = \[(.*?)\];/s', (string) file_get_contents($root . '/admin.php'), $tabMatch);
preg_match_all("/'([a-z_]+)'\s*=>/", $tabMatch[1] ?? '', $tabNames);
foreach ($tabNames[1] ?: ['review', 'users', 'listings', 'settings'] as $tab) { // every admin tab, read from admin.php
    $pages[] = "admin?tab={$tab}";
}
preg_match('/const ADMIN_SETTINGS_SECTIONS = \[(.*?)\];/s', (string) file_get_contents($root . '/admin.php'), $sectionMatch);
preg_match_all("/'([a-z_]+)'\s*=>/", $sectionMatch[1] ?? '', $sectionNames);
foreach ($sectionNames[1] ?: ['general', 'connections', 'maintenance'] as $settingsSection) { // and every Settings page
    $pages[] = "admin?tab=settings&section={$settingsSection}";
}
$pages = array_values(array_unique($pages));

$roles = ['visitor' => null, 'member' => 'member', 'moderator' => 'moderator', 'admin' => 'admin'];
$problems = [];
// A logo on a tall transparent canvas is trimmed to the logo and centred on a square (organisation_lib.php).
if (function_exists('imagecropauto') && function_exists('imagepng')) {
    $logoName = bin2hex(random_bytes(16)) . '.png';
    $logo = imagecreatetruecolor(40, 80);
    imagealphablending($logo, false);
    imagesavealpha($logo, true);
    imagefill($logo, 0, 0, imagecolorallocatealpha($logo, 0, 0, 0, 127));
    imagefilledrectangle($logo, 15, 50, 34, 69, imagecolorallocate($logo, 200, 100, 150)); // 20x20, low and to the right
    imagepng($logo, photo_upload_directory() . '/' . $logoName);
    fit_organisation_picture($logoName);
    $fitted = @getimagesize(config('upload_dir') . '/' . $logoName);
    if (!$fitted || $fitted[0] !== $fitted[1] || $fitted[0] < 20 || $fitted[0] > 24) {
        $problems[] = '[organisations] a logo on a large transparent canvas should be trimmed and squared, got ' . ($fitted ? $fitted[0] . 'x' . $fitted[1] : 'nothing');
    }
    delete_photo($logoName);
}
$checked = 0;
foreach ($roles as $role => $username) {
    try {
        $cookies = $username ? login($base, $username, $password) : [];
    } catch (RuntimeException $ex) {
        $problems[] = "[{$role}] " . $ex->getMessage();
        continue;
    }
    foreach ($pages as $page) {
        $logBefore = is_file($errorLog) ? filesize($errorLog) : 0;
        clearstatcache();
        [$status, $body, $cookies] = http('GET', $base . $page, $cookies);
        $checked++;
        clearstatcache();
        $newLog = is_file($errorLog) && filesize($errorLog) > $logBefore
            ? trim((string) file_get_contents($errorLog, false, null, $logBefore)) : '';
        $issues = [];
        if ($status === 0) {
            $issues[] = 'no response';
        } elseif ($status >= 500) {
            $issues[] = "HTTP {$status}";
        }
        if (preg_match('/(?:(?:Fatal error|Parse error|Warning|Notice|Deprecated):|Uncaught\b)[^<\n]{0,300}/', strip_tags($body), $m)) {
            $issues[] = 'on page: ' . trim($m[0]);
        }
        if (str_contains($body, 'Sorry, something went wrong')) {
            $issues[] = 'error page shown';
        }
        if ($newLog !== '') {
            $issues[] = 'error.log: ' . mb_substr(str_replace("\n", ' | ', $newLog), 0, 400);
        }
        if ($status === 200) {
            array_push($issues, ...accessibility_issues($body));
        }
        if ($issues) {
            $problems[] = sprintf('[%s] /%s → %s', $role, $page, implode('; ', $issues));
        }
    }
}

/**
 * Basic automated accessibility checks on a page of HTML: no duplicate ids, labels and ARIA
 * references that point to real elements, one main heading, alt text on every image, a label for
 * every form field, and a name for every button and link.
 * These catch common slips; they don't replace the manual checks in ACCESSIBILITY.md.
 */
function accessibility_issues(string $html): array
{
    if (!str_contains($html, '<main') || !class_exists('DOMDocument')) {
        return [];
    }
    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($doc);
    $issues = [];
    $describe = static function (DOMElement $el): string {
        $bits = [$el->tagName];
        foreach (['id', 'name', 'type', 'class', 'href', 'src'] as $attr) {
            if ($el->hasAttribute($attr)) {
                $bits[] = $attr . '="' . mb_strimwidth($el->getAttribute($attr), 0, 40, '…') . '"';
            }
        }
        return '<' . implode(' ', $bits) . '>';
    };
    $hidden = static function (DOMElement $el): bool {
        for ($node = $el; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->getAttribute('aria-hidden') === 'true' || $node->hasAttribute('hidden')) {
                return true;
            }
        }
        return false;
    };
    $seenIds = [];
    foreach ($xpath->query('//*[@id]') as $el) {
        $id = $el->getAttribute('id');
        if (isset($seenIds[$id])) {
            $issues[] = 'a11y: duplicate id "' . $id . '"';
        }
        $seenIds[$id] = true;
    }
    // References to other elements (labels, descriptions such as error messages and help notes,
    // and what a button opens) must point to something that's on the page.
    foreach (['aria-describedby', 'aria-labelledby', 'aria-controls'] as $attr) {
        foreach ($xpath->query('//*[@' . $attr . ']') as $el) {
            foreach (preg_split('/\s+/', trim($el->getAttribute($attr))) ?: [] as $ref) {
                if ($ref !== '' && !isset($seenIds[$ref])) {
                    $issues[] = "a11y: {$attr} points to a missing id \"{$ref}\" " . $describe($el);
                }
            }
        }
    }
    foreach ($xpath->query('//label[@for]') as $label) {
        if (!isset($seenIds[$label->getAttribute('for')])) {
            $issues[] = 'a11y: label for a missing field "' . $label->getAttribute('for') . '"';
        }
    }
    $h1s = $xpath->query('//h1')->length;
    if ($h1s !== 1) {
        $issues[] = "a11y: {$h1s} main headings (h1), expected 1";
    }
    foreach ($xpath->query('//img[not(@alt)]') as $img) {
        $issues[] = 'a11y: image without alt text ' . $describe($img);
    }
    $labelFor = [];
    foreach ($xpath->query('//label[@for]') as $label) {
        $labelFor[$label->getAttribute('for')] = true;
    }
    foreach ($xpath->query('//input | //select | //textarea') as $field) {
        if (in_array(strtolower($field->getAttribute('type')), ['hidden', 'submit', 'button', 'image', 'reset'], true)) {
            continue;
        }
        $labelled = trim($field->getAttribute('aria-label')) !== '' || $field->getAttribute('aria-labelledby') !== ''
            || trim($field->getAttribute('title')) !== '' || isset($labelFor[$field->getAttribute('id')])
            || $xpath->query('ancestor::label', $field)->length > 0;
        if (!$labelled) {
            $issues[] = 'a11y: form field without a label ' . $describe($field);
        }
    }
    foreach ($xpath->query('//button | //a[@href]') as $control) {
        if ($hidden($control)) {
            continue;
        }
        $name = trim($control->textContent) !== '' || trim($control->getAttribute('aria-label')) !== ''
            || trim($control->getAttribute('title')) !== '' || $control->getAttribute('aria-labelledby') !== '';
        foreach ($xpath->query('.//img[@alt!=""]', $control) as $img) {
            $name = true;
        }
        if (!$name) {
            $issues[] = 'a11y: ' . $control->tagName . ' with no accessible name ' . $describe($control);
        }
    }
    return array_values(array_unique($issues));
}

/* ---------- 5b. The demo: separate example data, nothing can change ---------- */
function page_issues(int $status, string $body, string $newLog): array
{
    $issues = [];
    if ($status === 0) {
        $issues[] = 'no response';
    } elseif ($status >= 500) {
        $issues[] = "HTTP {$status}";
    }
    if (preg_match('/(?:(?:Fatal error|Parse error|Warning|Notice|Deprecated):|Uncaught\b)[^<\n]{0,300}/', strip_tags($body), $m)) {
        $issues[] = 'on page: ' . trim($m[0]);
    }
    if (str_contains($body, 'Sorry, something went wrong')) {
        $issues[] = 'error page shown';
    }
    if ($newLog !== '') {
        $issues[] = 'error.log: ' . mb_substr(str_replace("\n", ' | ', $newLog), 0, 400);
    }
    return $issues;
}
try {
    [, $page, $cookies] = http('GET', $base . 'demo');
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    [$status, , $cookies] = http('POST', $base . 'demo', $cookies, ['csrf' => $m[1] ?? '', 'action' => 'start']);
    [$status2, , $cookies] = http('GET', $base . 'demo?go=1', $cookies);
    if ($status !== 302 || $status2 !== 302) {
        $problems[] = "[demo] starting the demo returned HTTP {$status} then {$status2}";
    }
    // Real data from the seed above that must never appear in the demo.
    $realMarkers = ['Smoke test top', 'Waiting for review', 'Looking for a navy top', '@example.test', 'Smoke swap', 'Test Trans Support'];
    $demoPages = ['', '?cat=shoes', '?cat=gear&sub=binders', 'account', 'my-listings', 'messages', 'saved', 'wanted', 'meetups',
        'notifications', 'listing?id=1', 'listing?id=6', 'member?id=1', 'member?id=2', 'messages?listing=6&with=3', 'messages?listing=9&with=2',
        'messages?listing=3&with=5', 'wanted?id=1', 'listing-form', 'rules', 'terms', 'privacy', 'demo',
        'bookshelf', 'bookshelf?view=grid', 'bookshelf?view=list&group=owner', 'loans', 'organisations', 'organisation?id=1', 'organisation-log?id=1'];
    $sawDemoData = false;
    foreach ($demoPages as $page) {
        $logBefore = is_file($errorLog) ? filesize($errorLog) : 0;
        clearstatcache();
        [$status, $body, $cookies] = http('GET', $base . $page, $cookies);
        $checked++;
        clearstatcache();
        $newLog = is_file($errorLog) && filesize($errorLog) > $logBefore ? trim((string) file_get_contents($errorLog, false, null, $logBefore)) : '';
        $issues = page_issues($status, $body, $newLog);
        foreach ($realMarkers as $marker) {
            if (str_contains($body, $marker)) {
                $issues[] = "REAL DATA VISIBLE IN DEMO: \"{$marker}\"";
            }
        }
        if (!str_contains($body, 'Exit demo')) {
            $issues[] = 'demo banner missing';
        }
        $sawDemoData = $sawDemoData || str_contains($body, 'Black ankle boots');
        if ($issues) {
            $problems[] = sprintf('[demo] /%s → %s', $page, implode('; ', $issues));
        }
    }
    if (!$sawDemoData) {
        $problems[] = '[demo] the example listings never appeared';
    }
    // Changes are refused.
    [, $page, $cookies] = http('GET', $base . 'listing?id=12', $cookies);
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    $demoCsrf = $m[1] ?? '';
    [$status, $body] = http('POST', $base . 'saved-action', $cookies, ['csrf' => $demoCsrf, 'action' => 'save_listing', 'listing_id' => 12, 'ajax' => '1']);
    if ($status !== 403 || !str_contains($body, 'demo')) {
        $problems[] = "[demo] a change (favourite) wasn't refused: HTTP {$status} " . mb_substr($body, 0, 120);
    }
    // Exiting returns to the real site.
    [$status, , $cookies] = http('POST', $base . 'demo', $cookies, ['csrf' => $demoCsrf, 'action' => 'exit']);
    [, $body] = http('GET', $base, $cookies);
    if (!str_contains($body, 'Smoke test top') || str_contains($body, 'Black ankle boots') || str_contains($body, 'Exit demo')) {
        $problems[] = '[demo] after exiting, the real site (and only the real site) should show';
    }
} catch (Throwable $ex) {
    $problems[] = 'demo: ' . $ex->getMessage();
}

/* ---------- 6. A few key actions ---------- */
try {
    $cookies = login($base, 'member', $password);
    [, $page, $cookies] = http('GET', $base . "listing?id={$listingId}", $cookies);
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    $csrf = $m[1] ?? '';
    // Browse's category menu: section tabs; the current category's section is marked, showing its subcategories.
    [, $browseShoes] = http('GET', $base . '?cat=shoes', $cookies);
    if (!str_contains($browseShoes, 'class="mega-tab is-current"') || !str_contains($browseShoes, 'data-mega-subs="shoes" aria-label="Shoes">')
        || !str_contains($browseShoes, 'data-mega-subs="clothing" aria-label="Clothing" hidden')
        || !str_contains($browseShoes, 'class="browse-search-toggle') || !str_contains($browseShoes, 'name="q" type="search" form="browse-filters"')) {
        $problems[] = '[member] Browse should have the category menu, with the current category\'s subcategories showing';
    }
    // Swap matches: the member and seller each have something the other wants.
    [$swapStatus, $swapPage] = http('GET', $base . 'swap-matches', $cookies);
    if ($swapStatus === 200 && !str_contains($swapPage, 'id="swap-with-' . $sellerId . '"')) {
        $problems[] = '[member] swap matches should show the seller (boots for trousers)';
    }
    [, $measPage] = http('GET', $base . 'listing?id=' . $listingId, $cookies);
    if (!str_contains($measPage, '52 cm (20½ in)')) {
        $problems[] = '[member] a listing should show its measurements in cm and inches';
    }
    // Fits me: one tap shows only the member's sizes, stays on (cookie) until turned off; cards in their sizes say "Your size".
    [, $fitsPage, $fitCookies] = http('GET', $base . '?might_fit=1', $cookies);
    [, $fitsAgain] = http('GET', $base, $fitCookies);
    [, $fitsOff, $fitCookies] = http('GET', $base . '?might_fit=0', $fitCookies);
    [, $fitsStillOff] = http('GET', $base, $fitCookies);
    if (!str_contains($fitsPage, 'class="fits-toggle is-on"') || !str_contains($fitsAgain, 'class="fits-toggle is-on"')
        || str_contains($fitsOff, 'fits-toggle is-on') || str_contains($fitsStillOff, 'fits-toggle is-on')) {
        $problems[] = '[member] "Fits me" should stay on until it\'s turned off';
    }
    if (!str_contains($fitsPage, 'class="tipped fit-tag"') || !str_contains($fitsPage, '>Your size<span class="tip"')) {
        $problems[] = '[member] a listing in the member\'s sizes should be tagged "Your size"';
    }
    // New recovery codes come with a "Download backup codes" link: a text file built into the link.
    $db->exec("UPDATE users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE id = {$memberId}");
    http('POST', $base . 'account', $cookies, ['csrf' => $csrf, 'action' => 'new_codes', 'current_password' => $password]);
    [, $securityPage] = http('GET', $base . 'account?section=security', $cookies);
    if (!str_contains($securityPage, 'Download backup codes') || !str_contains($securityPage, 'href="data:text/plain;charset=utf-8,')
        || !str_contains($securityPage, '-recovery-codes.txt"')) {
        $problems[] = '[member] new recovery codes should come with a "Download backup codes" text file';
    }
    $db->exec("UPDATE users SET totp_secret = NULL, totp_last_step = NULL WHERE id = {$memberId}");
    $db->exec("DELETE FROM recovery_codes WHERE user_id = {$memberId}");
    // A sold listing offers "List a similar item": a new listing with its wording copied, ready for new photos.
    [, $soldPage] = http('GET', $base . "listing?id={$soldId}", $cookies);
    [, $similarForm] = http('GET', $base . "listing-form?copy={$soldId}", $cookies);
    if (!str_contains($soldPage, 'href="listing-form?copy=' . $soldId . '">List a similar item')
        || !preg_match('~name="title"[^>]*value="Already gone"|value="Already gone"[^>]*name="title"~', $similarForm)) {
        $problems[] = '[member] a sold listing should offer "List a similar item", copying its title and details';
    }
    [$status, $body] = http('POST', $base . 'saved-action', $cookies, ['csrf' => $csrf, 'action' => 'remove_listing', 'listing_id' => $listingId, 'ajax' => '1']);
    if (!str_contains($body, '"ok":true')) {
        $problems[] = "[member] favourite toggle (ajax) didn't return ok: HTTP {$status} " . mb_substr($body, 0, 200);
    }
    $messageCount = fn (): int => (int) $db->query('SELECT COUNT(*) FROM messages')->fetchColumn();
    $before = $messageCount();
    [$status] = http('POST', $base . 'messages?listing=' . $listingId . '&with=' . $sellerId, $cookies, ['csrf' => $csrf, 'body' => 'Smoke test reply']);
    if ($status !== 302 || $messageCount() !== $before + 1) {
        $problems[] = "[member] sending a message returned HTTP {$status} and saved " . ($messageCount() - $before) . ' messages (expected 1)';
    }

    // Asking about a bundle and other items in one message: only the seller's own live listings are kept.
    http('POST', $base . 'messages?listing=' . $listingId . '&with=' . $sellerId, $cookies, [
        'csrf' => $csrf, 'body' => 'Smoke test: the bundle and the boots?', 'bundle_id' => $bundleId,
        'also' => [$swapId, $pausedListingId, $pendingId],
    ]);
    $saved = $db->query("SELECT listing_refs, bundle_id FROM messages WHERE body = 'Smoke test: the bundle and the boots?'")->fetch();
    if (!$saved || $saved['listing_refs'] !== (string) $swapId || (int) $saved['bundle_id'] !== $bundleId) {
        $problems[] = '[member] a message about a bundle and other items saved the wrong references: ' . json_encode($saved);
    }

    // Muted words and categories, and paused members, are left out of browsing.
    [, $body] = http('GET', $base, $cookies);
    if (str_contains($body, 'Sparkly sequins top')) {
        $problems[] = '[member] a listing with a muted word showed when browsing';
    }
    if (str_contains($body, 'Listed by someone on a break')) {
        $problems[] = '[member] a paused member\'s listing showed when browsing';
    }
    [, $body] = http('GET', $base . "listing?id={$mutedListingId}", $cookies);
    if (!str_contains($body, 'This listing is hidden')) {
        $problems[] = '[member] opening a muted listing didn\'t ask first';
    }
    // The meet-up check-in shows in the conversation, and answering it is private.
    [, $body] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
    if (!str_contains($body, 'How did your meet-up go?')) {
        $problems[] = '[member] the meet-up check-in didn\'t show in the conversation';
    }
    $sellerMessages = (int) $db->query("SELECT COUNT(*) FROM messages WHERE recipient_id = {$sellerId}")->fetchColumn();
    http('POST', $base . 'meetup-proposal', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId,
        'proposal_id' => $checkinProposalId, 'action' => 'checkin_missed']);
    $answer = $db->query("SELECT recipient_checkin FROM meetup_proposals WHERE id = {$checkinProposalId}")->fetchColumn();
    if ($answer !== 'missed') {
        $problems[] = "[member] the check-in answer wasn't saved (got " . var_export($answer, true) . ')';
    }
    if ((int) $db->query("SELECT COUNT(*) FROM messages WHERE recipient_id = {$sellerId}")->fetchColumn() !== $sellerMessages) {
        $problems[] = '[member] answering a check-in sent the other member a message';
    }

    // A quick reply without JavaScript sends its text.
    http('POST', $base . 'messages?listing=' . $listingId . '&with=' . $sellerId, $cookies, ['csrf' => $csrf, 'body' => '', 'quick' => 'event']);
    if (!(int) $db->query("SELECT COUNT(*) FROM messages WHERE body = 'Could we meet at the next site event?'")->fetchColumn()) {
        $problems[] = '[member] a quick reply wasn\'t sent';
    }

    // A meet-up suggestion is a card in the chat, answered there (not in the Meet-up plans above it).
    $cardSellerCookies = login($base, 'seller', $password);
    [, $sellerThread, $cardSellerCookies] = http('GET', $base . "messages?listing={$listingId}&with={$memberId}", $cardSellerCookies);
    preg_match('/name="csrf" value="([^"]+)"/', $sellerThread, $sm);
    http('POST', $base . 'meetup-proposal', $cardSellerCookies, ['csrf' => $sm[1] ?? '', 'listing_id' => $listingId, 'with_id' => $memberId,
        'action' => 'propose', 'starts_at' => date('Y-m-d\\TH:i', time() + 5 * 86400), 'location' => 'Smoke card café', 'note' => '']);
    $cardProposalId = (int) $db->query("SELECT id FROM meetup_proposals WHERE listing_id = {$listingId} AND location = 'Smoke card café' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $cardMessage = (int) $db->query("SELECT COUNT(*) FROM messages WHERE proposal_id = {$cardProposalId}")->fetchColumn();
    [, $buyerThread] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
    $cardAt = strpos($buyerThread, 'id="proposal-' . $cardProposalId . '"');
    $cardHtml = $cardAt === false ? '' : substr($buyerThread, $cardAt, (int) strpos($buyerThread, '</form>', $cardAt) - $cardAt);
    [$acceptStatus, , , $acceptHeaders] = http('POST', $base . 'meetup-proposal', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId,
        'proposal_id' => $cardProposalId, 'action' => 'accept', 'from_card' => '1']);
    $cardStatus = (string) $db->query("SELECT status FROM meetup_proposals WHERE id = {$cardProposalId}")->fetchColumn();
    if (!$cardProposalId || $cardMessage !== 1 || !str_contains($cardHtml, 'value="accept"') || !str_contains($cardHtml, 'value="decline"')
        || !str_contains($buyerThread, 'Accept or decline it in the conversation') || $cardStatus !== 'accepted'
        || !preg_grep('/^Location:.*#proposal-' . $cardProposalId . '$/i', $acceptHeaders)) {
        $problems[] = '[member] a meet-up suggestion should be a card in the chat with Accept and Decline, answered there';
    }
    $db->exec("UPDATE meetup_proposals SET status = 'cancelled' WHERE id = {$cardProposalId}");

    // Archiving hides a conversation from the inbox only.
    $threadLink = "messages?listing={$listingId}&amp;with={$sellerId}";
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'archive']);
    [, $inbox] = http('GET', $base . 'messages', $cookies);
    [, $archive] = http('GET', $base . 'messages?view=archived', $cookies);
    if (str_contains($inbox, $threadLink) || !str_contains($archive, $threadLink)) {
        $problems[] = '[member] an archived conversation should leave the inbox and show under Archived';
    }
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'unarchive']);

    // Pinning keeps a conversation at the top of the inbox, marked as pinned.
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'pin']);
    [, $inbox] = http('GET', $base . 'messages', $cookies);
    // (The row starts with its select tick box, so the link isn't straight after the <li>.)
    if (!preg_match('/<li class="[^"]*pinned[^"]*"[^>]*>(?:(?!<\/li>).)*?<a href="' . preg_quote($threadLink, '/') . '/s', $inbox)) {
        $problems[] = '[member] a pinned conversation should show as pinned in the inbox';
    }
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'unpin']);

    // "Add to calendar" for an agreed meet-up: a calendar file, only for the two people in it.
    [$status, $body] = http('GET', $base . "meetup-plan-calendar?id={$proposalId}", $cookies);
    if ($status !== 200 || !str_contains($body, 'BEGIN:VCALENDAR') || !str_contains($body, 'Community hall')) {
        $problems[] = "[member] an agreed meet-up didn't download as a calendar file (HTTP {$status})";
    }
    [$status] = http('GET', $base . "meetup-plan-calendar?id={$proposalId}", login($base, 'moderator', $password));
    if ($status !== 404) {
        $problems[] = "[moderator] someone else's meet-up plan shouldn't download (HTTP {$status})";
    }

    // Folding the quick replies is remembered on the account, and the next page starts folded.
    [$status, $body] = http('POST', $base . 'preference', $cookies, ['csrf' => $csrf, 'name' => 'quick_replies_folded', 'value' => '1']);
    [, $threadPage] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
    if (!str_contains($body, '"ok":true') || (int) $db->query("SELECT quick_replies_folded FROM users WHERE id = {$memberId}")->fetchColumn() !== 1
        || !str_contains($threadPage, '<details class="quick-replies" data-preference="quick_replies_folded">')) {
        $problems[] = "[member] folding the quick replies wasn't remembered (HTTP {$status})";
    }
    [$status] = http('POST', $base . 'preference', $cookies, ['csrf' => $csrf, 'name' => 'is_admin', 'value' => '1']);
    if ($status !== 400 || (int) $db->query("SELECT is_admin FROM users WHERE id = {$memberId}")->fetchColumn() !== 0) {
        $problems[] = "[member] only the listed preferences can be changed (HTTP {$status})";
    }
    http('POST', $base . 'preference', $cookies, ['csrf' => $csrf, 'name' => 'quick_replies_folded', 'value' => '0']);

    // "Kit is typing…": the member is told while the seller is typing, unless the seller hides their last seen time.
    $db->prepare('INSERT INTO typing_states (user_id, listing_id, other_id, typed_at) VALUES (?, ?, ?, UTC_TIMESTAMP())')
        ->execute([$sellerId, $listingId, $memberId]);
    [$status, $body] = http('POST', $base . 'typing', $cookies, ['action' => 'check', 'listing' => $listingId, 'with' => $sellerId]);
    if ($status !== 200 || !str_contains($body, '"typing":true')) {
        $problems[] = "[member] the other person typing wasn't shown (HTTP {$status}) " . mb_substr($body, 0, 100);
    }
    $db->prepare('UPDATE users SET show_last_seen = 0 WHERE id = ?')->execute([$sellerId]);
    [, $body] = http('POST', $base . 'typing', $cookies, ['action' => 'check', 'listing' => $listingId, 'with' => $sellerId]);
    if (!str_contains($body, '"typing":false')) {
        $problems[] = '[member] typing should stay private for members who hide their last seen time';
    }
    $db->prepare('UPDATE users SET show_last_seen = 1 WHERE id = ?')->execute([$sellerId]);
    // The same check tells an open conversation its newest message, so a new one shows within seconds (issue #6).
    $newestInThread = (int) $db->query(
        "SELECT COALESCE(MAX(id), 0) FROM messages WHERE listing_id = {$listingId}
         AND ((sender_id = {$memberId} AND recipient_id = {$sellerId}) OR (sender_id = {$sellerId} AND recipient_id = {$memberId}))"
    )->fetchColumn();
    [, $body] = http('POST', $base . 'typing', $cookies, ['action' => 'check', 'listing' => $listingId, 'with' => $sellerId]);
    if (!str_contains($body, '"latest":' . $newestInThread)) {
        $problems[] = "[member] the quick check should give the conversation's newest message ({$newestInThread}): " . mb_substr($body, 0, 100);
    }
    // Typing is only noted in a conversation that has started, not to any lister.
    $typingNoted = static fn (int $listing, int $with): int => (int) $db->query(
        "SELECT COUNT(*) FROM typing_states WHERE user_id = {$memberId} AND listing_id = {$listing} AND other_id = {$with}"
    )->fetchColumn();
    http('POST', $base . 'typing', $cookies, ['csrf' => $csrf, 'action' => 'start', 'listing' => $listingId, 'with' => $sellerId]);
    http('POST', $base . 'typing', $cookies, ['csrf' => $csrf, 'action' => 'start', 'listing' => $pausedListingId, 'with' => $pausedId]);
    if ($typingNoted($listingId, $sellerId) !== 1 || $typingNoted($pausedListingId, $pausedId) !== 0) {
        $problems[] = '[member] typing should be noted in a conversation that has started, and nowhere else';
    }
    [, $threadPage] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
    if (!str_contains($threadPage, 'id="typing-indicator"')) {
        $problems[] = '[member] the conversation should have a place to show "is typing…"';
    }

    // Profile badges: the admin's profile shows "Site team"; hiding all badges takes the row away.
    [, $adminProfile] = http('GET', $base . "member?id={$adminId}", $cookies);
    if (!str_contains($adminProfile, 'class="profile-qr"') || !str_contains($adminProfile, '<svg') || !preg_match('~data-share-url="[^"]*member\?id=' . $adminId . '"~', $adminProfile)) {
        $problems[] = '[member] a profile should have Share and a QR code that opens it';
    }
    if (!str_contains($adminProfile, 'class="profile-badges"') || !str_contains($adminProfile, 'Site team')) {
        $problems[] = '[member] the admin\'s profile should show the "Site team" badge';
    }
    $db->exec("UPDATE users SET hidden_badges = 'all' WHERE id = {$adminId}");
    [, $adminProfile] = http('GET', $base . "member?id={$adminId}", $cookies);
    if (str_contains($adminProfile, 'class="profile-badges"')) {
        $problems[] = '[member] badges a member has hidden should not show';
    }
    $db->exec("UPDATE users SET hidden_badges = '' WHERE id = {$adminId}");

    // Admin options: moderator permissions, pausing the site, a temporary restriction, invite-only joining,
    // and hiding one message. Each setting is put back afterwards.
    $setOption = static function (string $name, string $value) use ($db): void {
        $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')->execute([$name, $value]);
    };
    $modCookies = login($base, 'moderator', $password);
    [$status] = http('GET', $base . 'admin?tab=users', $modCookies);
    if ($status !== 403) {
        $problems[] = "[moderator] the Members tab should be closed to moderators by default (HTTP {$status})";
    }
    $setOption('mod_perm_members', '1');
    [$status, $membersPage] = http('GET', $base . 'admin?tab=users', $modCookies);
    if ($status !== 200 || str_contains($membersPage, '@example.test')) {
        $problems[] = "[moderator] with the Members permission they should see the tab, but not email addresses (HTTP {$status})";
    }
    $setOption('mod_perm_members', '0');

    $messagesBefore = $messageCount();
    $setOption('site_paused', '1');
    [, $pausedPage] = http('POST', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies, ['csrf' => $csrf, 'body' => 'Sent while paused']);
    if ($messageCount() !== $messagesBefore || !str_contains($pausedPage, 'site-paused-banner')) {
        $problems[] = '[member] while the site is paused, messages should be refused and a notice shown';
    }
    $setOption('site_paused', '0');

    $db->exec("UPDATE users SET messages_paused_until = UTC_TIMESTAMP() + INTERVAL 1 DAY WHERE id = {$memberId}");
    [, $restrictedPage] = http('POST', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies, ['csrf' => $csrf, 'body' => 'Sent while restricted']);
    if ($messageCount() !== $messagesBefore || !str_contains($restrictedPage, 'paused your messages')) {
        $problems[] = '[member] a member whose messages are paused should be told and their message not sent';
    }
    $db->exec("UPDATE users SET messages_paused_until = NULL WHERE id = {$memberId}");

    $setOption('signup_mode', 'invite');
    [, $joinPage] = http('GET', $base . 'register');
    if (!str_contains($joinPage, 'name="invite_code"')) {
        $problems[] = '[visitor] invite-only joining should ask for an invite code';
    }
    $setOption('signup_mode', 'open');

    // Admins can switch to the moderator view (Settings closed there) and back again.
    $previewCookies = login($base, 'admin', $password);
    [, $footerPage, $previewCookies] = http('GET', $base . 'help', $previewCookies);
    [, , $previewCookies] = http('GET', $base . 'admin?view=moderator', $previewCookies);
    [, $footerPreview] = http('GET', $base . 'help', $previewCookies);
    // A dark mode logo as well as the main one: the header has both, each marked with the looks it's for.
    $logoRows = $db->query("SELECT name, value FROM settings WHERE name IN ('site_logo', 'site_logo_dark', 'site_logo_contrast', 'logo_only')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $db->exec("INSERT INTO settings (name, value) VALUES ('site_logo', '" . str_repeat('a', 32) . ".png'), ('site_logo_dark', '" . str_repeat('b', 32) . ".png'), ('site_logo_contrast', ''), ('logo_only', '0')
        ON DUPLICATE KEY UPDATE value = VALUES(value)");
    [, $logoPage] = http('GET', $base . 'help');
    $db->exec("UPDATE settings SET value = '1' WHERE name = 'logo_only'");
    [, $logoOnlyPage] = http('GET', $base . 'help');
    $db->exec("DELETE FROM settings WHERE name IN ('site_logo', 'site_logo_dark', 'site_logo_contrast', 'logo_only')");
    foreach ($logoRows as $logoName => $logoValue) {
        $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')->execute([$logoName, (string) $logoValue]);
    }
    if (!preg_match('/class="brand-logo brand-logo-by-look logo-light logo-hc-light" src="photo\?file=a{32}\.png/', $logoPage)
        || !preg_match('/class="brand-logo brand-logo-by-look logo-dark logo-hc-dark" src="photo\?file=b{32}\.png/', $logoPage)) {
        $problems[] = '[visitor] with a dark mode logo, the header should have the main logo for light mode and the dark one for dark mode';
    }
    if (str_contains($logoPage, 'brand-logo-only') || !str_contains($logoOnlyPage, 'class="brand brand-logo-only"')
        || !str_contains($logoOnlyPage, 'class="brand-name sr-only"')) {
        $problems[] = '[visitor] "logo only" should hide the site name beside the logo (keeping it for screen readers), and only when switched on';
    }
    if (!str_contains($footerPage, 'href="admin?view=moderator"') || !str_contains($footerPreview, 'href="admin?view=admin"')) {
        $problems[] = '[admin] the footer should link admins to the moderation view, and back to the admin view while in it';
    }
    [$status] = http('GET', $base . 'admin?tab=settings', $previewCookies);
    [, , $previewCookies] = http('GET', $base . 'admin?view=admin', $previewCookies);
    [$statusBack] = http('GET', $base . 'admin?tab=settings', $previewCookies);
    if ($status !== 403 || $statusBack === 403) {
        $problems[] = "[admin] the moderator view should close Settings, and switching back should open it (HTTP {$status}, then {$statusBack})";
    }

    $hideTarget = (int) $db->query("SELECT MAX(id) FROM messages WHERE listing_id = {$listingId} AND sender_id = {$sellerId} AND recipient_id = {$memberId}")->fetchColumn();
    $adminCookies = login($base, 'admin', $password);
    [, $adminPage, $adminCookies] = http('GET', $base . 'admin?tab=reports', $adminCookies);
    preg_match('/name="csrf" value="([^"]+)"/', $adminPage, $am);
    http('POST', $base . 'admin?tab=reports', $adminCookies, ['csrf' => $am[1] ?? '', 'action' => 'hide_message', 'id' => $hideTarget, 'reason' => 'Smoke test']);
    [, $threadPage] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
    if ($db->query("SELECT hidden_at FROM messages WHERE id = {$hideTarget}")->fetchColumn() === null || !str_contains($threadPage, 'Hidden by a moderator')) {
        $problems[] = '[admin] hiding a message should show "Hidden by a moderator" to members';
    }
    $db->exec("UPDATE messages SET hidden_at = NULL, hidden_by = NULL WHERE id = {$hideTarget}");

    // GIFs need a GIPHY key: without one, no picker and no searching.
    [, $threadPage] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
    [$status] = http('POST', $base . 'gif-search', $cookies, ['csrf' => $csrf, 'q' => 'hello'], ['Accept: application/json']);
    if (str_contains($threadPage, 'data-gif-picker') || $status !== 404) {
        $problems[] = "[member] without a GIPHY key there should be no GIF picker or searching (HTTP {$status})";
    }

    // Listing auto-save: a new listing becomes one draft, later saves update that same draft,
    // and a live listing is never changed by it.
    $autoFields = ['csrf' => $csrf, 'category' => 'clothing/tops', 'kind' => 'sell', 'description' => 'Still typing this one'];
    [$status, $saved] = http('POST', $base . 'listing-autosave', $cookies, $autoFields + ['draft_id' => 0, 'title' => 'Autosaved jumper'], ['Accept: application/json']);
    $autoId = (int) (json_decode($saved, true)['id'] ?? 0);
    http('POST', $base . 'listing-autosave', $cookies, $autoFields + ['draft_id' => $autoId, 'title' => 'Autosaved jumper, navy'], ['Accept: application/json']);
    $autoRow = $autoId ? $db->query("SELECT title, status, user_id FROM listings WHERE id = {$autoId}")->fetch(PDO::FETCH_ASSOC) : false;
    if ($status !== 200 || !$autoRow || $autoRow['status'] !== 'draft' || $autoRow['title'] !== 'Autosaved jumper, navy' || (int) $autoRow['user_id'] !== $memberId) {
        $problems[] = "[member] auto-save should keep one draft up to date (HTTP {$status}): " . substr((string) $saved, 0, 200);
    }
    $liveTitle = $db->query("SELECT title FROM listings WHERE id = {$listingId}")->fetchColumn();
    [, $refused] = http('POST', $base . 'listing-autosave', $cookies, $autoFields + ['draft_id' => $listingId, 'title' => 'Not this one'], ['Accept: application/json']);
    if (empty(json_decode($refused, true)['stop']) || $db->query("SELECT title FROM listings WHERE id = {$listingId}")->fetchColumn() !== $liveTitle) {
        $problems[] = '[member] auto-save must never change a live listing';
    }
    if ($autoId) {
        $db->exec("DELETE FROM listing_meetups WHERE listing_id = {$autoId}");
        $db->exec("DELETE FROM listings WHERE id = {$autoId}");
    }

    // Sharing a place as a card, then starring it and finding it in "Starred".
    $placeId = (int) $db->query("SELECT id FROM meetups WHERE kind = 'place' AND name = 'Test café'")->fetchColumn();
    http('POST', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies, ['csrf' => $csrf, 'body' => '', 'meetup_card' => $placeId]);
    $cardMessage = (int) $db->query("SELECT id FROM messages WHERE listing_id = {$listingId} AND sender_id = {$memberId} AND meetup_id = {$placeId} ORDER BY id DESC LIMIT 1")->fetchColumn();
    [, $threadPage] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
    if (!$cardMessage || !str_contains($threadPage, 'class="meetup-card"') || !str_contains($threadPage, 'openstreetmap.org/search?query=Near%20the%20bus%20station')) {
        $problems[] = '[member] sharing a place should send it as a card with a map link';
    }
    [$status, $starJson] = http('POST', $base . 'message-action', $cookies, ['csrf' => $csrf, 'action' => 'star', 'message_id' => $cardMessage], ['Accept: application/json']);
    [, $starredPage] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}&starred=1", $cookies);
    if ($status !== 200 || empty(json_decode($starJson, true)['starred']) || !str_contains($starredPage, 'data-message-id="' . $cardMessage . '"')
        || substr_count($starredPage, 'class="bubble ') !== 1) {
        $problems[] = "[member] a starred message should be the only one in the Starred view (HTTP {$status})";
    }
    $db->exec("DELETE FROM messages WHERE id = {$cardMessage}");

    // An offer is shown as a card on its message, answered there (the test offer is the member's own, so: Withdraw).
    $testOffer = (int) $db->query("SELECT id FROM listing_offers WHERE listing_id = {$listingId} AND buyer_id = {$memberId} ORDER BY id DESC LIMIT 1")->fetchColumn();
    if ($testOffer) {
        $db->prepare('INSERT INTO messages (listing_id, sender_id, recipient_id, body, offer_id) VALUES (?, ?, ?, ?, ?)')
            ->execute([$listingId, $memberId, $sellerId, 'Offer: test offer', $testOffer]);
        $offerMessage = (int) $db->lastInsertId();
        [, $offerPage] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
        if (!str_contains($offerPage, 'data-offer-id="' . $testOffer . '"') || !str_contains($offerPage, 'value="withdraw"')
            || !str_contains($offerPage, 'class="offer-expiry') || str_contains($offerPage, 'class="offer-list"')) {
            $problems[] = '[member] an offer should be shown as a card in the conversation, not in the Offers list';
        }
        [$status, $pollJson] = http('POST', $base . 'messages-poll', $cookies, ['csrf' => $csrf, 'listing' => $listingId, 'with' => $sellerId, 'after' => $offerMessage - 1], ['Accept: application/json']);
        $polled = json_decode($pollJson, true);
        if ($status !== 200 || !str_contains((string) ($polled['messages'][0]['offer_html'] ?? ''), 'offer-card') || empty($polled['offer_cards'][(string) $testOffer])) {
            $problems[] = "[member] the message check should send offer cards (HTTP {$status})";
        }
        $db->exec("DELETE FROM messages WHERE id = {$offerMessage}");
    }

    // Snooze: hidden from the inbox (shown under Snoozed) until woken; and the Buying filter still finds it once back.
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'snooze', 'until' => 'tomorrow']);
    [, $inboxPage] = http('GET', $base . 'messages', $cookies);
    [, $snoozedPage] = http('GET', $base . 'messages?view=snoozed', $cookies);
    $threadHref = 'messages?listing=' . $listingId . '&amp;with=' . $sellerId . '"';
    // In a folder or filter, the list's links keep it (&view=, &filter=), so the list stays the same.
    $threadIn = static fn (string $keep): string => 'messages?listing=' . $listingId . '&amp;with=' . $sellerId . $keep . '"';
    if (str_contains($inboxPage, $threadHref) || !str_contains($snoozedPage, $threadIn('&amp;view=snoozed'))) {
        $problems[] = '[member] a snoozed conversation should leave the inbox and show under Snoozed';
    }
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'unsnooze']);
    [, $buyingPage] = http('GET', $base . 'messages?filter=buying', $cookies);
    [, $sellingPage] = http('GET', $base . 'messages?filter=selling', $cookies);
    if (!str_contains($buyingPage, $threadIn('&amp;filter=buying')) || str_contains($sellingPage, $threadIn('&amp;filter=selling'))) {
        $problems[] = '[member] the Buying filter should show conversations about others\' items, and Selling should not';
    }
    // Your own quick replies: added on their page, shown first under the message box.
    http('POST', $base . 'quick-replies', $cookies, ['csrf' => $csrf, 'action' => 'add', 'body' => 'Smoke test reply, see you Saturday']);
    [, $withMine] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
    if (!str_contains($withMine, 'Smoke test reply, see you Saturday') || !str_contains($withMine, 'quick-reply is-mine')) {
        $problems[] = '[member] your own quick replies should show under the message box';
    }
    $db->exec("DELETE FROM member_quick_replies WHERE user_id = {$memberId}");

    // The folders and filters stay beside an open conversation, with the filter kept on its list.
    [, $filteredThread] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}&filter=buying", $cookies);
    if (!str_contains($filteredThread, 'class="message-views"') || !str_contains($filteredThread, 'message-search-toggle')
        || !str_contains($filteredThread, $threadIn('&amp;filter=buying'))) {
        $problems[] = '[member] the folders, filters and Search should stay when a conversation is open';
    }
    // A private note: saved, shown only on this member's side.
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'note', 'note' => 'Smoke note: bring a bag']);
    [, $notePage] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
    if (!str_contains($notePage, 'Smoke note: bring a bag') || !str_contains($notePage, 'id="private-note"')) {
        $problems[] = '[member] a private note should be saved and shown in the conversation';
    }
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'note_clear']);
    if ((string) $db->query("SELECT note FROM conversation_states WHERE user_id = {$memberId} AND listing_id = {$listingId} AND other_id = {$sellerId}")->fetchColumn() !== '') {
        $problems[] = '[member] "Delete note" should clear the private note';
    }
    // Muted: marked in the list, and its unread messages leave the badge.
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'unread']);
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'mute']);
    [, $mutedInbox] = http('GET', $base . 'messages', $cookies);
    if (!str_contains($mutedInbox, 'class="mute-mark"') || !str_contains($mutedInbox, 'badge is-muted')) {
        $problems[] = '[member] a muted conversation should be marked in the list with a grey count';
    }
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'unmute']);
    // "Mark all read" clears every unread message.
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'action' => 'read_all', 'return' => 'messages']);
    if ((int) $db->query("SELECT COUNT(*) FROM messages WHERE recipient_id = {$memberId} AND read_at IS NULL")->fetchColumn() !== 0) {
        $problems[] = '[member] "Mark all read" should leave nothing unread';
    }
    // Select: archive ticked conversations together, then move them back.
    $tick = ['csrf' => $csrf, 'conv' => ["{$listingId}-{$sellerId}", '999999-1', 'junk'], 'return' => 'messages'];
    http('POST', $base . 'conversation-action', $cookies, $tick + ['action' => 'bulk_archive']);
    [, $archivedPage] = http('GET', $base . 'messages?view=archived', $cookies);
    if (!str_contains($archivedPage, $threadIn('&amp;view=archived'))) {
        $problems[] = '[member] archiving ticked conversations should move them to Archived';
    }
    http('POST', $base . 'conversation-action', $cookies, $tick + ['action' => 'bulk_unarchive']);
    [, $backPage] = http('GET', $base . 'messages', $cookies);
    if (!str_contains($backPage, $threadHref)) {
        $problems[] = '[member] "Move to inbox" should bring ticked conversations back';
    }

    // Searching your own messages finds the conversation (sent as a POST, so it's not in any address).
    [$status, $found] = http('POST', $base . 'messages', $cookies, ['csrf' => $csrf, 'search' => 'still available']);
    if ($status !== 200 || !str_contains($found, 'search-result-list') || !str_contains($found, $threadLink)) {
        $problems[] = "[member] searching messages didn't find the conversation (HTTP {$status})";
    }

    // "Mark as unread" puts the other person's newest message back to unread.
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'unread']);
    if ($db->query("SELECT read_at FROM messages WHERE listing_id = {$listingId} AND sender_id = {$sellerId} AND recipient_id = {$memberId} ORDER BY id DESC LIMIT 1")->fetchColumn() !== null) {
        $problems[] = '[member] "Mark as unread" should make their newest message unread again';
    }

    // Replying to a particular message links it and shows the quote.
    $sellerMessageId = (int) $db->query("SELECT MAX(id) FROM messages WHERE listing_id = {$listingId} AND sender_id = {$sellerId} AND recipient_id = {$memberId}")->fetchColumn();
    http('POST', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies, ['csrf' => $csrf, 'body' => 'Saturday works for me', 'reply_to' => $sellerMessageId]);
    $replyId = (int) $db->query("SELECT id FROM messages WHERE body = 'Saturday works for me' ORDER BY id DESC LIMIT 1")->fetchColumn();
    [, $threadPage] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
    if ((int) $db->query("SELECT reply_to_id FROM messages WHERE id = {$replyId}")->fetchColumn() !== $sellerMessageId || !str_contains($threadPage, 'class="bubble-quote"')) {
        $problems[] = '[member] a reply should be linked to the message it answers and show the quote';
    }

    // Reacting, then deleting your own message (its text is then gone for members, kept for moderators).
    $json = ['Accept: application/json'];
    [$status, $body] = http('POST', $base . 'message-action', $cookies, ['csrf' => $csrf, 'action' => 'react', 'message_id' => $sellerMessageId, 'reaction' => 'heart'], $json);
    if ($status !== 200 || !str_contains($body, '"❤️":[1,true]')) { // the old name "heart" is stored as its emoji
        $problems[] = "[member] a reaction wasn't added (HTTP {$status}) " . mb_substr($body, 0, 120);
    }
    [$status] = http('POST', $base . 'message-action', $cookies, ['csrf' => $csrf, 'action' => 'react', 'message_id' => $replyId, 'reaction' => 'heart'], $json);
    if ($status !== 400) {
        $problems[] = "[member] you shouldn't be able to react to your own message (HTTP {$status})";
    }
    [$status] = http('POST', $base . 'message-action', $cookies, ['csrf' => $csrf, 'action' => 'delete', 'message_id' => $replyId], $json);
    [, $threadPage] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
    [, $inboxPage] = http('GET', $base . 'messages', $cookies);
    if ($status !== 200 || $db->query("SELECT deleted_at FROM messages WHERE id = {$replyId}")->fetchColumn() === null
        || str_contains($threadPage, 'Saturday works for me') || str_contains($inboxPage, 'Saturday works for me') || !str_contains($threadPage, 'You deleted this message')) {
        $problems[] = "[member] deleting your message should hide its text from the conversation and inbox (HTTP {$status})";
    }
    [$status] = http('POST', $base . 'message-action', $cookies, ['csrf' => $csrf, 'action' => 'delete', 'message_id' => $sellerMessageId], $json);
    if ($status !== 400 || $db->query("SELECT deleted_at FROM messages WHERE id = {$sellerMessageId}")->fetchColumn() !== null) {
        $problems[] = "[member] you shouldn't be able to delete someone else's message (HTTP {$status})";
    }

    // Muting a conversation.
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'mute']);
    if ((int) $db->query("SELECT muted FROM conversation_states WHERE user_id = {$memberId} AND listing_id = {$listingId} AND other_id = {$sellerId}")->fetchColumn() !== 1) {
        $problems[] = '[member] muting a conversation wasn\'t saved';
    }
    http('POST', $base . 'conversation-action', $cookies, ['csrf' => $csrf, 'listing_id' => $listingId, 'with_id' => $sellerId, 'action' => 'unmute']);

    // "New messages" line above unread messages, and "Seen" only when both have read receipts on.
    $send->execute([$listingId, $sellerId, $memberId, 'Are you still coming?']);
    $db->exec("UPDATE messages SET seen_at = UTC_TIMESTAMP() WHERE listing_id = {$listingId} AND sender_id = {$memberId} AND deleted_at IS NULL");
    $db->exec("UPDATE users SET read_receipts = 1 WHERE id IN ({$memberId}, {$sellerId})");
    [, $threadPage] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
    if (!str_contains($threadPage, 'id="new-messages"')) {
        $problems[] = '[member] a "New messages" line should mark where unread messages start';
    }
    if (!str_contains($threadPage, 'data-seen')) {
        $problems[] = '[member] "Seen" should show when both members have read receipts on';
    }
    $db->exec("UPDATE users SET read_receipts = 0 WHERE id = {$sellerId}");
    [, $threadPage] = http('GET', $base . "messages?listing={$listingId}&with={$sellerId}", $cookies);
    if (str_contains($threadPage, 'data-seen')) {
        $problems[] = '[member] "Seen" must not show unless both members have read receipts on';
    }
    $db->exec("UPDATE users SET read_receipts = 0 WHERE id = {$memberId}");

    // Removing a listing offers Undo, which brings it back as it was.
    http('POST', $base . 'listing-action', $cookies, ['csrf' => $csrf, 'id' => $freeId, 'action' => 'delete']);
    $removed = $db->query("SELECT status, removed_from FROM listings WHERE id = {$freeId}")->fetch();
    [, $undoPage] = http('GET', $base . 'my-listings', $cookies);
    if (($removed['status'] ?? '') !== 'removed' || ($removed['removed_from'] ?? '') !== 'active') {
        $problems[] = '[member] removing a listing should hide it and remember it was live';
    }
    if (!str_contains($undoPage, 'data-undo-bar') || !str_contains($undoPage, 'value="undo_remove"')) {
        $problems[] = '[member] the page after removing a listing should offer Undo';
    }
    http('POST', $base . 'listing-action', $cookies, ['csrf' => $csrf, 'ids' => [$freeId], 'action' => 'undo_remove']);
    if ($db->query("SELECT status FROM listings WHERE id = {$freeId}")->fetchColumn() !== 'active') {
        $problems[] = '[member] Undo should bring a removed listing back';
    }

    // Reporting a bundle.
    http('POST', $base . "report?type=bundle&id={$bundleId}", $cookies, ['csrf' => $csrf, 'reason' => 'spam', 'details' => 'Smoke test bundle report']);
    if ((int) $db->query("SELECT bundle_id FROM member_reports WHERE details = 'Smoke test bundle report'")->fetchColumn() !== $bundleId) {
        $problems[] = '[member] a bundle report wasn\'t saved against the bundle';
    }
    // The report page shows the title, so it only opens for things the member can see.
    $hiddenDraftId = $newListing($sellerId, ['status' => 'draft', 'title' => 'Secret draft title']);
    foreach (["type=listing&id={$hiddenDraftId}" => 'Secret draft title', "type=listing&id={$pendingId}" => 'Waiting for review',
        "type=listing&id={$pausedListingId}" => 'Listed by someone on a break', "type=listing&id={$blockerListingId}" => 'Listed by a blocker',
        "type=bundle&id={$pendingBundleId}" => 'Bundle waiting for review'] as $query => $hiddenTitle) {
        [$status, $body] = http('GET', $base . 'report?' . $query, $cookies);
        if ($status !== 404 || str_contains($body, $hiddenTitle)) {
            $problems[] = "[member] report?{$query} gave away something the member can't see (HTTP {$status})";
        }
    }
    [$status] = http('GET', $base . "report?type=listing&id={$listingId}", $cookies);
    if ($status !== 200) {
        $problems[] = "[member] a live listing should still be reportable (HTTP {$status})";
    }

    // A seller can't use the admin removal on their own bundle (it writes to the admin log).
    $bundleSellerCookies = login($base, 'seller', $password);
    [, $sellerPage, $bundleSellerCookies] = http('GET', $base . "bundle?id={$pendingBundleId}", $bundleSellerCookies);
    preg_match('/name="csrf" value="([^"]+)"/', $sellerPage, $bm);
    http('POST', $base . 'bundle-action', $bundleSellerCookies, ['csrf' => $bm[1] ?? '', 'id' => $pendingBundleId, 'action' => 'admin_remove']);
    if (!isset($bm[1]) || $db->query("SELECT status FROM bundles WHERE id = {$pendingBundleId}")->fetchColumn() !== 'pending'
        || (int) $db->query("SELECT COUNT(*) FROM admin_audit_log WHERE admin_id = {$sellerId}")->fetchColumn() !== 0) {
        $problems[] = '[seller] admin_remove should be refused for a seller, with nothing in the admin log';
    }

    // The notifications dropdown gets its list as JSON (and visitors get none).
    [$status, $body] = http('GET', $base . 'notifications?format=json', $cookies);
    if ($status !== 200 || !str_contains($body, '"notifications"')) {
        $problems[] = "[member] the notifications dropdown didn't get its list (HTTP {$status})";
    }
    [$status] = http('GET', $base . 'notifications?format=json');
    if ($status !== 401) {
        $problems[] = "[visitor] the notifications list should need signing in (HTTP {$status})";
    }

    // Push choices.
    http('POST', $base . 'account', $cookies, ['csrf' => $csrf, 'action' => 'push_preferences', 'push_on' => ['messages', 'checkins']]);
    $muted = (string) $db->query("SELECT push_muted FROM users WHERE id = {$memberId}")->fetchColumn();
    if (str_contains($muted, 'messages') || !str_contains($muted, 'digest')) {
        $problems[] = "[member] push choices weren't saved (push_muted = '{$muted}')";
    }

    // Discord choices are saved on their own, without touching the push choices.
    $discordBefore = $db->query("SELECT discord_dm, discord_muted FROM users WHERE id = {$memberId}")->fetch();
    http('POST', $base . 'account', $cookies, ['csrf' => $csrf, 'action' => 'discord_dm', 'discord_dm' => '1', 'discord_on' => ['messages', 'reminders']]);
    $discordAfter = $db->query("SELECT discord_dm, discord_muted, push_muted FROM users WHERE id = {$memberId}")->fetch();
    if ((int) $discordAfter['discord_dm'] !== 1 || str_contains((string) $discordAfter['discord_muted'], 'messages')
        || !str_contains((string) $discordAfter['discord_muted'], 'checkins') || (string) $discordAfter['push_muted'] !== $muted) {
        $problems[] = "[member] Discord choices weren't saved apart from push (discord_muted = '{$discordAfter['discord_muted']}')";
    }
    $db->prepare('UPDATE users SET discord_dm = ?, discord_muted = ? WHERE id = ?')
        ->execute([$discordBefore['discord_dm'], $discordBefore['discord_muted'], $memberId]);

    // Signing out everywhere else keeps this device signed in.
    $versionBefore = (int) $db->query("SELECT session_version FROM users WHERE id = {$memberId}")->fetchColumn();
    [, , $cookies] = http('POST', $base . 'account', $cookies, ['csrf' => $csrf, 'action' => 'signout_others']);
    [$status, $body] = http('GET', $base . 'account?section=security', $cookies);
    if ((int) $db->query("SELECT session_version FROM users WHERE id = {$memberId}")->fetchColumn() !== $versionBefore + 1
        || $status !== 200 || !str_contains($body, 'Sign out everywhere else')) {
        $problems[] = '[member] "Sign out everywhere else" should sign out other devices but keep this one signed in';
    }
    // Signed-in devices: only this one is left, and it's marked as this device.
    if ((int) $db->query("SELECT COUNT(*) FROM user_sessions WHERE user_id = {$memberId}")->fetchColumn() !== 1
        || !str_contains($body, 'This device')) {
        $problems[] = '[member] after "Sign out everywhere else", Signed-in devices should list just this device';
    }
    preg_match('/name="csrf" value="([^"]+)"/', $body, $m);
    $csrf = $m[1] ?? $csrf;

    // Signing out another device by its row: a second row is added, removed, and this one stays.
    $db->exec("INSERT INTO user_sessions (user_id, token_hash, label) VALUES ({$memberId}, '" . str_repeat('a', 64) . "', 'Smoke test phone')");
    $otherDevice = (int) $db->lastInsertId();
    http('POST', $base . 'account', $cookies, ['csrf' => $csrf, 'action' => 'signout_device', 'session_id' => (string) $otherDevice]);
    [$status] = http('GET', $base . 'account', $cookies);
    if ((int) $db->query("SELECT COUNT(*) FROM user_sessions WHERE id = {$otherDevice}")->fetchColumn() !== 0 || $status !== 200) {
        $problems[] = '[member] signing out one device should remove it and keep this one signed in';
    }

    // Away message: saved with a break, cleared when it ends.
    http('POST', $base . 'account', $cookies, ['csrf' => $csrf, 'action' => 'pause', 'away_message' => 'Back on the 20th']);
    if ((string) $db->query("SELECT away_message FROM users WHERE id = {$memberId}")->fetchColumn() !== 'Back on the 20th') {
        $problems[] = '[member] the away message should be saved when taking a break';
    }
    http('POST', $base . 'account', $cookies, ['csrf' => $csrf, 'action' => 'unpause']);
    if ((string) $db->query("SELECT away_message FROM users WHERE id = {$memberId}")->fetchColumn() !== '') {
        $problems[] = '[member] the away message should be cleared when the break ends';
    }

    // The Accessibility page saves the same settings as the panel, without JavaScript.
    [, , $a11yCookies] = http('POST', $base . 'accessibility', $cookies, ['csrf' => $csrf, 'size' => 'text-lg', 'options' => ['targets', 'helptext', 'made-up']]);
    if (($a11yCookies['a11y'] ?? '') !== rawurlencode('text-lg,targets,helptext') && ($a11yCookies['a11y'] ?? '') !== 'text-lg,targets,helptext') {
        $problems[] = '[member] the Accessibility page should save only known settings in the a11y cookie (got "' . ($a11yCookies['a11y'] ?? '') . '")';
    }
    [, $a11yPage] = http('GET', $base . 'account', array_merge($cookies, ['a11y' => 'text-lg,targets,helptext']));
    if (!str_contains($a11yPage, 'a11y-targets') || !str_contains($a11yPage, 'a11y-helptext')) {
        $problems[] = '[member] saved accessibility settings should be applied to the page';
    }

    // Links to other websites: a warning page first, whose Continue link goes straight there.
    [$status, $leaving] = http('GET', $base . 'leaving?to=' . rawurlencode('https://example.org/page?a=1'), $cookies);
    if ($status !== 200 || !str_contains($leaving, 'You\'re leaving') || !str_contains($leaving, 'href="https://example.org/page?a=1"')) {
        $problems[] = "[member] the leaving page should warn, then link straight to the other website (HTTP {$status})";
    }
    // Wallet cards: with no wallet set up in admin there are no buttons, and asking for a card goes back to the profile.
    [, $walletProfile] = http('GET', $base . 'member?id=' . $memberId, $cookies);
    [$walletStatus, , , $walletHeaders] = http('GET', $base . 'wallet-pass?wallet=apple', $cookies);
    if (str_contains($walletProfile, 'wallet-pass?') || $walletStatus !== 302 || !preg_grep('/^Location:\s*member\?id=' . $memberId . '$/i', $walletHeaders)) {
        $problems[] = "[member] wallet cards shouldn't be offered until an admin sets them up (HTTP {$walletStatus})";
    }
    // Sizes have their own page: pressing size buttons saves them, and saving the profile keeps them.
    http('POST', $base . 'account?section=sizes', $cookies, ['csrf' => $csrf, 'action' => 'sizes',
        'size_clothing' => ['UK 14', 'M'], 'size_shoes' => ['UK 7'], 'size_gear_band' => ['34'], 'size_gear_cup' => ['DD'], 'size_gear_other' => 'Custom fit']);
    http('POST', $base . 'account', $cookies, ['csrf' => $csrf, 'action' => 'profile', 'display_name' => 'Smoke Member']);
    $sizes = $db->query("SELECT size_clothing, size_shoes, size_gear FROM users WHERE id = {$memberId}")->fetch();
    if (($sizes['size_clothing'] ?? '') !== 'UK 14, M' || ($sizes['size_shoes'] ?? '') !== 'UK 7' || ($sizes['size_gear'] ?? '') !== 'UK 34DD, Custom fit') {
        $problems[] = '[member] sizes should save from Account → Sizes (bras from a band and a cup) and stay when the profile is saved';
    }
    // What other members see is saved on Privacy & Data, and saving the profile leaves it alone.
    http('POST', $base . 'account?section=privacy', $cookies, ['csrf' => $csrf, 'action' => 'privacy', 'profile_area_visible' => '1', 'show_last_seen' => '1']);
    http('POST', $base . 'account', $cookies, ['csrf' => $csrf, 'action' => 'profile', 'display_name' => 'Smoke Member']);
    $shown = $db->query("SELECT profile_area_visible, show_last_seen FROM users WHERE id = {$memberId}")->fetch();
    if ((int) ($shown['profile_area_visible'] ?? 0) !== 1 || (int) ($shown['show_last_seen'] ?? 0) !== 1) {
        $problems[] = '[member] area and last-seen choices should save from Privacy & Data and stay when the profile is saved';
    }
    // "Tell me when something in my sizes is listed in Accessories": a saved search with instant alerts.
    http('POST', $base . 'saved-action', $cookies, ['csrf' => $csrf, 'action' => 'save_search', 'where' => 'accessories',
        'my_sizes' => '1', 'alert_now' => '1', 'return' => 'account?section=sizes#size-alerts']);
    $sizeAlert = $db->query("SELECT criteria, alert_now FROM saved_searches WHERE user_id = {$memberId} ORDER BY id DESC LIMIT 1")->fetch();
    $sizeAlertCriteria = json_decode((string) ($sizeAlert['criteria'] ?? ''), true) ?: [];
    if (!$sizeAlert || (int) $sizeAlert['alert_now'] !== 1 || ($sizeAlertCriteria['my_sizes'] ?? 0) !== 1 || ($sizeAlertCriteria['cat'] ?? '') !== 'accessories') {
        $problems[] = '[member] Account → Sizes should save an instant "in my sizes" alert for the chosen category';
    }
    [$status, $body] = http('GET', $base . 'account?section=sizes', $cookies);
    if ($status !== 200 || !str_contains($body, 'class="size-chip"') || !str_contains($body, 'value="UK 14" checked') || !str_contains($body, 'Accessories · In my sizes')
        || !str_contains($body, 'Chosen: UK 14, M') || !str_contains($body, 'data-size-steps') || !str_contains($body, 'Check and save') || !str_contains($body, 'data-measure-open') || !str_contains($body, 'class="size-item has-chosen"') || !str_contains($body, 'value="US 10" checked disabled')
        || !str_contains($body, 'value="M" checked disabled data-was="1"') || !str_contains($body, 'value="M" data-kept') || !str_contains($body, 'name="size_gear_band[]" value="34" checked') || !str_contains($body, 'name="size_gear_cup[]" value="DD" checked')) {
        $problems[] = '[member] Account → Sizes should show size buttons, with saved sizes pressed and listed';
    }

    [, $body] = http('GET', $base);
    if (!str_contains($body, 'Sparkly sequins top')) {
        $problems[] = '[visitor] mutes leaked into someone else\'s browsing';
    }
    if (!str_contains($body, 'The swap meet has moved to the library')) {
        $problems[] = '[visitor] the announcement wasn\'t shown';
    }

    // Messages that must be refused, each with a valid CSRF token: none may be saved.
    $refused = [
        'a conversation between two other members' => [$listingId, $moderatorId, $csrf],
        'a conversation with yourself' => [$freeId, $memberId, $csrf],
        'a listing that does not exist' => [999999, $sellerId, $csrf],
        'a listing still waiting for review' => [$pendingId, $sellerId, $csrf],
        'a member who has blocked you' => [$blockerListingId, $blockerId, $csrf],
        'a member taking a break, cold' => [$pausedListingId, $pausedId, $csrf],
        'a suspended member, cold (as the lister)' => [$freeId, $suspendedId, $csrf],
        'a member waiting for approval, cold (as the lister)' => [$freeId, $waitingId, $csrf],
        'a valid conversation without a CSRF token' => [$listingId, $sellerId, ''],
        'a valid conversation with a wrong CSRF token' => [$listingId, $sellerId, str_repeat('0', strlen($csrf))],
    ];
    foreach ($refused as $label => [$toListing, $toUser, $token]) {
        $before = $messageCount();
        [$status] = http('POST', $base . "messages?listing={$toListing}&with={$toUser}", $cookies, ['csrf' => $token, 'body' => 'This must not be saved']);
        if ($messageCount() !== $before) {
            $problems[] = "[member] a message was saved for {$label} (HTTP {$status})";
        }
    }
    $stray = (int) $db->query("SELECT COUNT(*) FROM messages WHERE body = 'This must not be saved'")->fetchColumn();
    if ($stray !== 0) {
        $problems[] = "[member] {$stray} refused message(s) ended up in the database";
    }
} catch (Throwable $ex) {
    $problems[] = 'actions: ' . $ex->getMessage();
}

/* ---------- 6b. Admin: report outcomes and formal warnings ---------- */
try {
    $adminCookies = login($base, 'admin', $password);
    [, $page, $adminCookies] = http('GET', $base . 'admin?tab=reports', $adminCookies);
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    $adminCsrf = $m[1] ?? '';
    // Discord settings need the admin's password: without it nothing is saved (and the panel says so);
    // with it typed in the form's own box, everything saves in one go, invite links however pasted.
    $discordForm = ['csrf' => $adminCsrf, 'action' => 'save_discord', 'discord_verify_enabled' => '1', 'discord_client_id' => '123456789012345678',
        'discord_guild_id' => '223456789012345678', 'discord_role_ids' => '323456789012345678, <@&423456789012345678>', 'discord_invite_url' => 'discord.gg/SmokeTest1/', 'discord_role_hint' => 'Ask for the Verified role.'];
    $db->exec("DELETE FROM settings WHERE name = 'discord_invite_url'");
    http('POST', $base . 'admin?tab=settings', $adminCookies, $discordForm);
    [, $settingsPage] = http('GET', $base . 'admin?tab=settings&section=connections', $adminCookies);
    $unsavedInvite = $db->query("SELECT value FROM settings WHERE name = 'discord_invite_url'")->fetchColumn();
    if ($unsavedInvite !== false || !str_contains($settingsPage, 'Nothing was saved') || !str_contains($settingsPage, 'name="reauth_password"')) {
        $problems[] = '[admin] Discord settings without the password should save nothing and say why, in the Discord panel';
    }
    http('POST', $base . 'admin?tab=settings', $adminCookies, $discordForm + ['reauth_password' => $password]);
    $savedInvite = (string) $db->query("SELECT value FROM settings WHERE name = 'discord_invite_url'")->fetchColumn();
    $savedRoles = (string) $db->query("SELECT value FROM settings WHERE name = 'discord_role_ids'")->fetchColumn();
    if ($savedInvite !== 'https://discord.gg/SmokeTest1' || $savedRoles !== '323456789012345678,423456789012345678') {
        $problems[] = "[admin] Discord settings with the password should save the roles and invite link (got \"{$savedRoles}\", \"{$savedInvite}\")";
    }
    $db->exec("UPDATE settings SET value = '323456789012345678' WHERE name = 'discord_role_ids'");
    // Community chat: each chat has its own test message button; one not set up says what's missing, in the panel.
    [, $settingsPage] = http('GET', $base . 'admin?tab=settings&section=connections', $adminCookies);
    http('POST', $base . 'admin?tab=settings', $adminCookies, ['csrf' => $adminCsrf, 'action' => 'test_chat', 'target' => 'matrix']);
    [, $chatPage] = http('GET', $base . 'admin?tab=settings&section=connections', $adminCookies);
    if (!str_contains($settingsPage, 'name="target" value="discord"') || !str_contains($settingsPage, 'name="target" value="matrix"')
        || !str_contains($chatPage, 'Save the Matrix server, room ID and access token first')) {
        $problems[] = '[admin] Community chat should have a test message button for Discord and Matrix, explaining when one isn\'t set up';
    }
    $db->exec("UPDATE settings SET value = 'https://discord.gg/smoketest' WHERE name = 'discord_invite_url'");

    // Settings is split into pages, each saved on its own: saving Moderation leaves every other
    // setting alone, and comes back to the Moderation page with its message in that panel.
    $settingValue = static fn (string $name) => $db->query('SELECT value FROM settings WHERE name = ' . $db->quote($name))->fetchColumn();
    $keptBefore = [$settingValue('site_name'), $settingValue('members_only'), $settingValue('feature_gifs'), $settingValue('disabled_categories')];
    $modBefore = $db->query("SELECT name, value FROM settings WHERE name LIKE 'mod\\_perm\\_%' OR name = 'require_approval'")->fetchAll(PDO::FETCH_KEY_PAIR);
    [$partStatus, , , $partHeaders] = http('POST', $base . 'admin?tab=settings&section=moderation', $adminCookies,
        ['csrf' => $adminCsrf, 'action' => 'settings', 'settings_part' => 'moderation', 'require_approval' => (string) ($modBefore['require_approval'] ?? '0') === '1' ? '1' : '']);
    [, $moderationPage] = http('GET', $base . 'admin?tab=settings&section=moderation', $adminCookies);
    $keptAfter = [$settingValue('site_name'), $settingValue('members_only'), $settingValue('feature_gifs'), $settingValue('disabled_categories')];
    $notePlace = strpos($moderationPage, 'Moderation saved.');
    if ($partStatus !== 302 || !preg_grep('/^Location:\s*admin\?tab=settings&section=moderation#settings-moderation$/i', $partHeaders)
        || $keptAfter !== $keptBefore || $notePlace === false || $notePlace < (int) strpos($moderationPage, 'id="settings-moderation"')) {
        $problems[] = '[admin] saving one Settings page should change only that page\'s settings, and come back to it with its message in the panel';
    }
    $db->exec("DELETE FROM settings WHERE name LIKE 'mod\\_perm\\_%' OR name = 'require_approval'");
    foreach ($modBefore as $modName => $modValue) { // as they were
        $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')->execute([$modName, (string) $modValue]);
    }
    // The search box: one match goes straight to it (without JavaScript too); more are listed.
    [$findStatus, , , $findHeaders] = http('GET', $base . 'admin?tab=settings&find=invite+code', $adminCookies);
    [, $findPage] = http('GET', $base . 'admin?tab=settings&find=discord', $adminCookies);
    if ($findStatus !== 302 || !preg_grep('/^Location:\s*admin\?tab=settings&section=joining#invites$/i', $findHeaders)
        || !str_contains($findPage, 'section=connections#discord-verification') || !str_contains($findPage, 'data-unsaved-warn')) {
        $problems[] = '[admin] searching Settings should go straight to a single match and list several, on pages that warn about unsaved changes';
    }
    // Several listings approved at once from the Review tab (each lister is told, as for one).
    $bulkA = $newListing($sellerId, ['status' => 'pending', 'title' => 'Smoke bulk one']);
    $bulkB = $newListing($sellerId, ['status' => 'pending', 'title' => 'Smoke bulk two']);
    [, $reviewBefore] = http('GET', $base . 'admin?tab=review', $adminCookies);
    http('POST', $base . 'admin?tab=review', $adminCookies, ['csrf' => $adminCsrf, 'action' => 'bulk_review', 'do' => 'approve', 'ids' => [$bulkA, $bulkB]]);
    $bulkLive = (int) $db->query("SELECT COUNT(*) FROM listings WHERE id IN ({$bulkA}, {$bulkB}) AND status = 'active'")->fetchColumn();
    if (!str_contains($reviewBefore, 'data-review-bulk') || $bulkLive !== 2) {
        $problems[] = '[admin] ticking listings in Review and pressing Approve ticked should approve them all';
    }
    // Review messages come from the site's own account (named after the site), not the reviewer; a
    // reply to it reaches the team in Review, and the team answers as the site.
    $reviewId = $newListing($sellerId, ['status' => 'pending', 'title' => 'Smoke site message']);
    http('POST', $base . 'admin?tab=review', $adminCookies, ['csrf' => $adminCsrf, 'action' => 'reject', 'id' => $reviewId, 'reason' => 'Needs a photo']);
    $siteSender = $db->query("SELECT u.id, u.username, u.display_name, u.is_system FROM messages m JOIN users u ON u.id = m.sender_id
        WHERE m.listing_id = {$reviewId} AND m.recipient_id = {$sellerId} ORDER BY m.id LIMIT 1")->fetch();
    $siteName = (string) ($db->query("SELECT value FROM settings WHERE name = 'site_name'")->fetchColumn() ?: '');
    $siteAccountId = (int) ($siteSender['id'] ?? 0);
    $replyCookies = login($base, 'seller', $password);
    [, $threadPage, $replyCookies] = http('GET', $base . "messages?listing={$reviewId}&with={$siteAccountId}", $replyCookies);
    preg_match('/name="csrf" value="([^"]+)"/', $threadPage, $rm);
    http('POST', $base . "messages?listing={$reviewId}&with={$siteAccountId}", $replyCookies, ['csrf' => $rm[1] ?? '', 'body' => 'What sort of photo?']);
    [, $reviewPage] = http('GET', $base . 'admin?tab=review', $adminCookies);
    [, $membersList] = http('GET', $base . 'admin?tab=users', $adminCookies);
    [, $siteProfile] = http('GET', $base . "member?id={$siteAccountId}", $replyCookies);
    http('POST', $base . 'admin?tab=review', $adminCookies, ['csrf' => $adminCsrf, 'action' => 'site_reply', 'listing_id' => $reviewId, 'member_id' => $sellerId, 'body' => 'One of the label, please.']);
    $teamReply = $db->query("SELECT sender_id FROM messages WHERE listing_id = {$reviewId} AND recipient_id = {$sellerId} AND body = 'One of the label, please.'")->fetchColumn();
    $stillWaiting = (int) $db->query("SELECT COUNT(*) FROM messages WHERE listing_id = {$reviewId} AND recipient_id = {$siteAccountId} AND read_at IS NULL")->fetchColumn();
    if (!$siteSender || (int) $siteSender['id'] === $adminId || !(int) $siteSender['is_system'] || ($siteName !== '' && $siteSender['display_name'] !== mb_substr($siteName, 0, 50))
        || !str_contains($threadPage, 'Replies here go to the site team') || !str_contains($reviewPage, 'id="site-replies"') || !str_contains($reviewPage, 'What sort of photo?')
        || str_contains($membersList, '@' . $siteSender['username']) || !str_contains($siteProfile, 'Member not found')
        || (int) $teamReply !== $siteAccountId || $stillWaiting !== 0) {
        $problems[] = '[admin] review messages should come from the site\'s own account (named after the site), with replies answered by the team from Review';
    }
    $db->exec("DELETE FROM listings WHERE id = {$reviewId}");
    // Members → Give badge: any badge (not Site team), the member is told, and it can be taken away again.
    $badgesBefore = (string) $db->query("SELECT manual_badges FROM users WHERE id = {$memberId}")->fetchColumn();
    [$giveStatus, , , $giveHeaders] = http('POST', $base . 'admin?tab=users', $adminCookies, ['csrf' => $adminCsrf, 'action' => 'give_badge', 'user_id' => $memberId, 'badge' => 'lister']);
    http('POST', $base . 'admin?tab=users', $adminCookies, ['csrf' => $adminCsrf, 'action' => 'give_badge', 'user_id' => $memberId, 'badge' => 'team']);
    $badgesGiven = (string) $db->query("SELECT manual_badges FROM users WHERE id = {$memberId}")->fetchColumn();
    $toldBadge = (int) $db->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$memberId} AND type = 'badge_given'")->fetchColumn();
    [, $membersPage] = http('GET', $base . 'admin?tab=users&q=member', $adminCookies);
    http('POST', $base . 'admin?tab=users', $adminCookies, ['csrf' => $adminCsrf, 'action' => 'take_badge', 'user_id' => $memberId, 'badge' => 'lister']);
    $badgesTaken = (string) $db->query("SELECT manual_badges FROM users WHERE id = {$memberId}")->fetchColumn();
    $db->prepare('UPDATE users SET manual_badges = ? WHERE id = ?')->execute([$badgesBefore, $memberId]);
    if ($giveStatus !== 302 || !preg_grep('/^Location:\s*admin\?tab=users#member-' . $memberId . '$/i', $giveHeaders)
        || !in_array('lister', explode(',', $badgesGiven), true) || in_array('team', explode(',', $badgesGiven), true) || $toldBadge < 1
        || !str_contains($membersPage, 'Take away 📸 Great lister') || !str_contains($membersPage, 'name="badge" required')
        || in_array('lister', explode(',', $badgesTaken), true)) {
        $problems[] = '[admin] Give badge should give any badge but Site team, tell the member, show "Take away", and take it away again';
    }
    // The Overview is the admin home: what's waiting, as links, and what needs an admin.
    $db->exec("UPDATE users SET approval = 'pending' WHERE id = {$memberId}");
    [, $overviewPage] = http('GET', $base . 'admin', $adminCookies);
    $db->exec("UPDATE users SET approval = 'approved' WHERE id = {$memberId}");
    if (!str_contains($overviewPage, 'Waiting for the team') || !preg_match('/<a href="admin\?tab=review">\d+ members? waiting<\/a>/', $overviewPage)
        || !str_contains($overviewPage, 'aria-labelledby="overview-site"')) {
        $problems[] = '[admin] the admin home should be the Overview, linking what\'s waiting (e.g. "1 member waiting") and showing the site\'s state';
    }
    $reportId = (int) $db->query("SELECT id FROM member_reports WHERE details = 'Smoke test bundle report'")->fetchColumn();
    if ($reportId) {
        http('POST', $base . 'admin?tab=reports', $adminCookies, ['csrf' => $adminCsrf, 'action' => 'resolve_report', 'id' => $reportId, 'tell_reporter' => '1']);
        $told = (string) $db->query("SELECT body FROM notifications WHERE user_id = {$memberId} AND type = 'report_update' ORDER BY id DESC LIMIT 1")->fetchColumn();
        if ($told === '' || str_contains($told, 'Seller') || str_contains($told, 'Smoke test bundle')) {
            $problems[] = '[admin] the reporter should be told their report was looked at, with no details about anyone else';
        }
    }
    http('POST', $base . 'admin?tab=users', $adminCookies, ['csrf' => $adminCsrf, 'action' => 'warn_member', 'user_id' => $sellerId, 'reason' => 'Smoke test warning']);
    if (!(int) $db->query("SELECT COUNT(*) FROM member_warnings WHERE user_id = {$sellerId} AND reason = 'Smoke test warning'")->fetchColumn()
        || !(int) $db->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$sellerId} AND type = 'account_warning'")->fetchColumn()) {
        $problems[] = '[admin] a formal warning wasn\'t recorded and sent to the member';
    }
    [, $page] = http('GET', $base . 'admin?tab=users', $adminCookies);
    if (!str_contains($page, '1 warning')) {
        $problems[] = '[admin] the Members tab should show the member\'s warning';
    }
    $sellerCookies = login($base, 'seller', $password);
    [, $page] = http('GET', $base . 'account', $sellerCookies);
    if (!str_contains($page, 'Smoke test warning')) {
        $problems[] = '[seller] a member should see their warning on their account page';
    }

    // Reserving from a conversation: the form picks that member and suggests an end; it's held for them until then, and they're told.
    $heldId = $newListing($sellerId, ['title' => 'Smoke test reserved top']);
    $db->prepare('INSERT INTO messages (listing_id, sender_id, recipient_id, body) VALUES (?, ?, ?, ?)')
        ->execute([$heldId, $memberId, $sellerId, 'Could you hold it until Saturday?']);
    [, $heldPage, $sellerCookies] = http('GET', $base . "messages?listing={$heldId}&with={$memberId}", $sellerCookies);
    preg_match('/name="csrf" value="([^"]+)"/', $heldPage, $m);
    if (!str_contains($heldPage, 'tb-reserve-menu') || !preg_match('/<option value="' . $memberId . '"[^>]*selected/', $heldPage)
        || !preg_match('/name="reserve_until" required value="\d{4}-\d\d-\d\dT23:59"/', $heldPage) || !str_contains($heldPage, 'name="reserve_for_username"')) {
        $problems[] = '[seller] Reserve in a conversation should pick that member and suggest an end date and time';
    }
    // Without an end, or for someone who isn't a member, nothing is reserved.
    http('POST', $base . 'listing-action', $sellerCookies, ['csrf' => $m[1] ?? '', 'id' => $heldId, 'with' => $memberId, 'action' => 'reserve', 'reserve_for' => $memberId, 'reserve_until' => '']);
    http('POST', $base . 'listing-action', $sellerCookies, ['csrf' => $m[1] ?? '', 'id' => $heldId, 'with' => $memberId, 'action' => 'reserve',
        'reserve_for' => $memberId, 'reserve_for_username' => 'nobody-by-this-name', 'reserve_until' => date('Y-m-d\T23:59', time() + 2 * 86400)]);
    if ((int) $db->query("SELECT reserved FROM listings WHERE id = {$heldId}")->fetchColumn()) {
        $problems[] = '[seller] a reservation needs an end, and someone on the site to be for';
    }
    http('POST', $base . 'listing-action', $sellerCookies, ['csrf' => $m[1] ?? '', 'id' => $heldId, 'with' => $memberId, 'action' => 'reserve',
        'reserve_for' => $memberId, 'reserve_until' => date('Y-m-d\T23:59', time() + 2 * 86400)]);
    $held = $db->query("SELECT reserved, reserved_for, reserved_until FROM listings WHERE id = {$heldId}")->fetch();
    [, $heldPage] = http('GET', $base . "messages?listing={$heldId}&with={$memberId}", $sellerCookies);
    $toldHeld = (int) $db->query("SELECT COUNT(*) FROM notifications WHERE type = 'reservation_made' AND user_id = {$memberId}")->fetchColumn();
    if (!(int) $held['reserved'] || (int) $held['reserved_for'] !== $memberId || $held['reserved_until'] === null
        || !str_contains($heldPage, 'Reserved for') || $toldHeld < 1) {
        $problems[] = '[seller] reserving from a conversation should hold it for that member until the chosen time, and tell them';
    }
    // The member sees it's held for them: on the listing (and can still message) and under Held for you.
    $heldMemberCookies = login($base, 'member', $password);
    [, $heldListingPage] = http('GET', $base . "listing?id={$heldId}", $heldMemberCookies);
    [, $heldSavedPage] = http('GET', $base . 'saved', $heldMemberCookies);
    if (!str_contains($heldListingPage, 'Reserved for you') || !str_contains($heldListingPage, 'class="contact"')
        || !str_contains($heldSavedPage, 'Held for you') || !str_contains($heldSavedPage, 'Smoke test reserved top')) {
        $problems[] = '[member] an item reserved for you should say so on the listing and show under Held for you';
    }
    // On the listing page the seller has the same form, with the people who asked about it.
    [, $heldListingPage] = http('GET', $base . "listing?id={$heldId}", $sellerCookies);
    if (!str_contains($heldListingPage, 'id="reserve"') || !preg_match('/<option value="' . $memberId . '"/', $heldListingPage)
        || !str_contains($heldListingPage, 'Change reservation')) {
        $problems[] = '[seller] the listing page should offer Reserve with who it\'s for and until when';
    }
    $db->exec("UPDATE listings SET reserved_until = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = {$heldId}");
    // An offer with a few hours left: both sides get one reminder (in the same scan).
    $db->prepare("INSERT INTO listing_offers (listing_id, buyer_id, seller_id, made_by, amount_pence, created_at)
                  VALUES (?, ?, ?, 'buyer', 500, UTC_TIMESTAMP() - INTERVAL 40 HOUR)")->execute([$heldId, $memberId, $sellerId]);
    $remindedOffer = (int) $db->lastInsertId();
    $db->exec("DELETE FROM settings WHERE name IN ('checkin_scan_last', 'cron_last_run')"); // let the next page view run the scan
    http('GET', $base . 'help', $sellerCookies);
    http('GET', $base . 'help', $sellerCookies); // the scan runs after a page is sent
    $held = $db->query("SELECT reserved, reserved_for, reserved_until FROM listings WHERE id = {$heldId}")->fetch();
    $endedFor = (int) $db->query("SELECT COUNT(DISTINCT user_id) FROM notifications WHERE type = 'reservation_ended' AND user_id IN ({$sellerId}, {$memberId})")->fetchColumn();
    if ((int) $held['reserved'] || $held['reserved_for'] !== null || $held['reserved_until'] !== null || $endedFor !== 2) {
        $problems[] = '[seller] a reservation whose time is up should end, and both members should be told';
    }
    $remindedFor = (int) $db->query("SELECT COUNT(DISTINCT user_id) FROM notifications WHERE type = 'offer_reminder' AND user_id IN ({$sellerId}, {$memberId})")->fetchColumn();
    if ($remindedFor !== 2 || $db->query("SELECT reminded_at FROM listing_offers WHERE id = {$remindedOffer}")->fetchColumn() === null) {
        $problems[] = '[seller] an offer about to run out should remind the buyer and the seller, once';
    }
} catch (Throwable $ex) {
    $problems[] = 'admin actions: ' . $ex->getMessage();
}

/* ---------- 6c. Organisations: ask, approve, invite, accept, rename ---------- */
try {
    $csrfOn = static function (string $url, array $cookies) use ($base): array {
        [, $page, $cookies] = http('GET', $base . $url, $cookies);
        preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
        return [$m[1] ?? '', $cookies, $page];
    };
    $orgMember = login($base, 'member', $password);
    [$orgCsrf, $orgMember] = $csrfOn('organisation-form', $orgMember);
    http('POST', $base . 'organisation-form', $orgMember, ['csrf' => $orgCsrf, 'name' => 'Smoke Peer Support', 'kind' => 'support',
        'description' => 'Peer support on Tuesday evenings.', 'website' => '', 'area' => '', 'request_note' => 'I facilitate the group.']);
    $askedOrg = $db->query("SELECT o.id, o.status, om.role FROM organisations o JOIN organisation_members om ON om.organisation_id = o.id AND om.user_id = {$memberId}
        WHERE o.name = 'Smoke Peer Support'")->fetch();
    $askedId = (int) ($askedOrg['id'] ?? 0);
    if (!$askedOrg || $askedOrg['status'] !== 'pending' || $askedOrg['role'] !== 'owner') {
        $problems[] = '[member] asking for an organisation profile should make it wait for the team, with the member as its owner';
    }
    $orgSeller = login($base, 'seller', $password);
    [$hiddenStatus] = http('GET', $base . 'organisation?id=' . $askedId, $orgSeller);
    [, $directory] = http('GET', $base . 'organisations', $orgSeller);
    if ($hiddenStatus !== 404 || str_contains($directory, 'Smoke Peer Support')) {
        $problems[] = '[seller] an organisation waiting for approval should be hidden from other members';
    }
    $orgModerator = login($base, 'moderator', $password);
    [$modCsrf, $orgModerator, $reviewPage] = $csrfOn('admin?tab=review', $orgModerator);
    http('POST', $base . 'admin?tab=review', $orgModerator, ['csrf' => $modCsrf, 'action' => 'approve_org', 'id' => $askedId]);
    $approvedStatus = (string) $db->query("SELECT status FROM organisations WHERE id = {$askedId}")->fetchColumn();
    $told = (int) $db->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$memberId} AND type = 'organisation_update'")->fetchColumn();
    if (!str_contains($reviewPage, 'Smoke Peer Support') || $approvedStatus !== 'approved' || $told < 1) {
        $problems[] = '[moderator] an organisation ask should be in Review, and approving it should list it and tell its owner';
    }
    // "View public profile": the owner sees it as other members do, with nothing to manage.
    [, $ownView] = http('GET', $base . 'organisation?id=' . $askedId, $orgMember);
    [, $publicView] = http('GET', $base . 'organisation?id=' . $askedId . '&preview=1', $orgMember);
    if (!str_contains($ownView, 'View public profile') || !str_contains($publicView, 'as other members see it')
        || str_contains($publicView, 'organisation-form?id=' . $askedId . '"') || str_contains($publicView, 'value="invite"')) {
        $problems[] = '[member] an organisation owner should be able to view the public profile without its editing tools';
    }
    // Invite the seller as a manager: nothing until they accept.
    [$orgCsrf, $orgMember] = $csrfOn('organisation?id=' . $askedId, $orgMember);
    http('POST', $base . 'organisation-action', $orgMember, ['csrf' => $orgCsrf, 'id' => $askedId, 'action' => 'invite', 'username' => 'seller', 'role' => 'manager']);
    // Ticking "Show them" on the invitation is kept (tried on someone else, then cancelled).
    http('POST', $base . 'organisation-action', $orgMember, ['csrf' => $orgCsrf, 'id' => $askedId, 'action' => 'invite', 'username' => 'moderator', 'role' => 'manager', 'shown' => '1']);
    $shownInvite = $db->query("SELECT shown FROM organisation_members WHERE organisation_id = {$askedId} AND user_id = {$moderatorId}")->fetchColumn();
    http('POST', $base . 'organisation-action', $orgMember, ['csrf' => $orgCsrf, 'id' => $askedId, 'action' => 'remove', 'user_id' => $moderatorId]);
    if ((string) $shownInvite !== '1') {
        $problems[] = '[member] choosing to show someone when inviting them should be kept on the invitation';
    }
    $invite = $db->query("SELECT role, shown, accepted_at FROM organisation_members WHERE organisation_id = {$askedId} AND user_id = {$sellerId}")->fetch();
    $invitedTold = (int) $db->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$sellerId} AND type = 'organisation_invite'")->fetchColumn();
    [, $sellerProfile] = http('GET', $base . 'member?id=' . $sellerId, $orgMember);
    if (!$invite || $invite['accepted_at'] !== null || (int) $invite['shown'] !== 0 || $invitedTold < 1 || str_contains($sellerProfile, 'Smoke Peer Support')) {
        $problems[] = '[member] inviting someone to run an organisation should ask them first, and show nothing on their profile yet';
    }
    [$sellerCsrf, $orgSeller] = $csrfOn('organisation?id=' . $askedId, $orgSeller);
    http('POST', $base . 'organisation-action', $orgSeller, ['csrf' => $sellerCsrf, 'id' => $askedId, 'action' => 'accept', 'shown' => '1']);
    // A manager can't change who runs it.
    http('POST', $base . 'organisation-action', $orgSeller, ['csrf' => $sellerCsrf, 'id' => $askedId, 'action' => 'invite', 'username' => 'admin', 'role' => 'owner']);
    $accepted = $db->query("SELECT accepted_at FROM organisation_members WHERE organisation_id = {$askedId} AND user_id = {$sellerId}")->fetchColumn();
    $managerInvited = (int) $db->query("SELECT COUNT(*) FROM organisation_members WHERE organisation_id = {$askedId} AND user_id = {$adminId}")->fetchColumn();
    // Activity: the owner sees who invited whom; a manager can't open it.
    [, $ownerLog] = http('GET', $base . 'organisation-log?id=' . $askedId, $orgMember);
    [$managerLogStatus] = http('GET', $base . 'organisation-log?id=' . $askedId, $orgSeller);
    if (!str_contains($ownerLog, 'Invited someone') || !str_contains($ownerLog, 'Joined') || !str_contains($ownerLog, 'The site team')
        || $managerLogStatus !== 302) {
        $problems[] = '[member] an organisation\'s owners should see its activity (invites, joining, the team\'s approval), and managers shouldn\'t';
    }
    // A new manager starts hidden, can't show themselves, and is shown once an owner chooses to.
    [, $hiddenManager] = http('GET', $base . 'member?id=' . $sellerId, $orgMember);
    http('POST', $base . 'organisation-action', $orgSeller, ['csrf' => $sellerCsrf, 'id' => $askedId, 'action' => 'set_shown', 'user_id' => $sellerId, 'shown' => '1']);
    $selfShown = (int) $db->query("SELECT shown FROM organisation_members WHERE organisation_id = {$askedId} AND user_id = {$sellerId}")->fetchColumn();
    http('POST', $base . 'organisation-action', $orgMember, ['csrf' => $orgCsrf, 'id' => $askedId, 'action' => 'set_shown', 'user_id' => $sellerId, 'shown' => '1']);
    [, $sellerProfile] = http('GET', $base . 'member?id=' . $sellerId, $orgMember);
    if ($accepted === null || $managerInvited !== 0 || str_contains($hiddenManager, 'Smoke Peer Support') || $selfShown !== 0
        || !str_contains($sellerProfile, 'Smoke Peer Support')) {
        $problems[] = '[seller] a new manager should start hidden and only an owner should show them; a manager shouldn\'t be able to invite people';
    }
    // The only owner can't leave while the seller still runs it.
    http('POST', $base . 'organisation-action', $orgMember, ['csrf' => $orgCsrf, 'id' => $askedId, 'action' => 'leave']);
    if ((int) $db->query("SELECT COUNT(*) FROM organisation_members WHERE organisation_id = {$askedId} AND user_id = {$memberId}")->fetchColumn() !== 1) {
        $problems[] = '[member] the last owner shouldn\'t be able to leave an organisation others still run';
    }
    // A new name waits for the team; the profile keeps its old one until then.
    [$sellerCsrf, $orgSeller] = $csrfOn('organisation-form?id=' . $askedId, $orgSeller);
    http('POST', $base . 'organisation-form?id=' . $askedId, $orgSeller, ['csrf' => $sellerCsrf, 'name' => 'Smoke Peer Support Network', 'kind' => 'support',
        'description' => 'Peer support on Tuesday and Thursday evenings.', 'website' => '', 'area' => '']);
    $renamed = $db->query("SELECT name, pending_name, description FROM organisations WHERE id = {$askedId}")->fetch();
    if ($renamed['name'] !== 'Smoke Peer Support' || $renamed['pending_name'] !== 'Smoke Peer Support Network' || !str_contains($renamed['description'], 'Thursday')) {
        $problems[] = '[seller] renaming an approved organisation should wait for the team, while other changes show straight away';
    }
    $db->exec("DELETE FROM organisations WHERE id = {$askedId}");

    // Its picture shows to members; a picture of an organisation still waiting doesn't.
    if ($orgPhoto !== null) {
        [$picStatus] = http('GET', $base . 'photo?file=' . $orgPhoto, $orgModerator);
        $db->prepare('UPDATE organisations SET photo = ? WHERE id = ?')->execute([$orgPhoto, $pendingOrgId]);
        $db->prepare('UPDATE organisations SET photo = NULL, cover = NULL WHERE id = ?')->execute([$orgId]);
        [$hiddenPicStatus] = http('GET', $base . 'photo?file=' . $orgPhoto, $orgSeller);
        $db->prepare('UPDATE organisations SET photo = NULL WHERE id = ?')->execute([$pendingOrgId]);
        $db->prepare('UPDATE organisations SET photo = ?, cover = ? WHERE id = ?')->execute([$orgPhoto, $orgPhoto, $orgId]);
        if ($picStatus !== 200 || $hiddenPicStatus !== 404) {
            $problems[] = "[member] an organisation's picture should show once it's approved (got {$picStatus}) and not while it's waiting (got {$hiddenPicStatus})";
        }
    }

    // A listing for the organisation: shown as the organisation's, run by everyone who runs it, no offer cards.
    $orgBuyer = login($base, 'admin', $password);
    [$buyerCsrf, $orgBuyer, $orgListingPage] = $csrfOn('listing?id=' . $orgListingId, $orgBuyer);
    [, $managerListing] = http('GET', $base . 'listing?id=' . $orgListingId, $orgMember);
    if (!str_contains($orgListingPage, 'organisation?id=' . $orgId) || str_contains($orgListingPage, '#make-offer')
        || !str_contains($managerListing, 'listing-form?id=' . $orgListingId)) {
        $problems[] = '[member] an organisation\'s listing should show the organisation as the lister (no offers), and let the people running it edit it';
    }
    // A message to it reaches everyone running it, in its shared inbox.
    http('POST', $base . "messages?listing={$orgListingId}&with={$orgAccountId}", $orgBuyer, ['csrf' => $buyerCsrf, 'body' => 'Is the rail still available?']);
    $toOrg = (int) $db->query("SELECT COUNT(*) FROM messages WHERE listing_id = {$orgListingId} AND sender_id = {$adminId} AND recipient_id = {$orgAccountId}")->fetchColumn();
    $orgTold = (int) $db->query("SELECT COUNT(DISTINCT user_id) FROM notifications WHERE type = 'new_message' AND user_id IN ({$sellerId}, {$memberId})
        AND target_url LIKE 'organisation-messages?id={$orgId}%'")->fetchColumn();
    [, $inboxList] = http('GET', $base . 'organisation-messages?id=' . $orgId, $orgSeller);
    if ($toOrg !== 1 || $orgTold !== 2 || !str_contains($inboxList, 'Admin')) {
        $problems[] = '[admin] a message to an organisation should reach its shared inbox and tell everyone who runs it';
    }
    // A manager answers as the organisation; who wrote it is kept for the team.
    $threadPath = "organisation-messages?id={$orgId}&listing={$orgListingId}&with={$adminId}";
    [$replyCsrf, $orgMember] = $csrfOn($threadPath, $orgMember);
    http('POST', $base . $threadPath, $orgMember, ['csrf' => $replyCsrf, 'body' => 'Yes! Come to the swap on Saturday.']);
    $orgReply = $db->query("SELECT sender_id, sent_by FROM messages WHERE listing_id = {$orgListingId} AND recipient_id = {$adminId} ORDER BY id DESC LIMIT 1")->fetch();
    [, $buyerThread] = http('GET', $base . "messages?listing={$orgListingId}&with={$orgAccountId}", $orgBuyer);
    if (!$orgReply || (int) $orgReply['sender_id'] !== $orgAccountId || (int) $orgReply['sent_by'] !== $memberId
        || !str_contains($buyerThread, 'Smoke Swap Collective') || str_contains($buyerThread, 'id="make-offer"') || str_contains($buyerThread, 'id="meetup-open"')) {
        $problems[] = '[member] a reply from the shared inbox should come from the organisation (noting who wrote it), with no offer or meet-up cards for the buyer';
    }
    // Someone who doesn't run it can't read its messages.
    [$outsiderStatus] = http('GET', $base . 'organisation-messages?id=' . $orgId, $orgModerator);
    if ($outsiderStatus !== 302) {
        $problems[] = '[moderator] only the people running an organisation should see its messages';
    }
} catch (Throwable $ex) {
    $problems[] = 'organisations: ' . $ex->getMessage();
}

/* ---------- 6d. The bookshelf: ask to borrow, lend, waitlist, return ---------- */
try {
    $csrfFrom = static function (string $url, array $cookies) use ($base): array {
        [, $page, $cookies] = http('GET', $base . $url, $cookies);
        preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
        return [$m[1] ?? '', $cookies, $page];
    };
    $bookOwner = login($base, 'seller', $password);
    $borrower = login($base, 'moderator', $password);
    $waiter = login($base, 'admin', $password);
    // The shelf shows the books, with their status, as spines.
    [, $shelf] = http('GET', $base . 'bookshelf', $borrower);
    if (!str_contains($shelf, 'Smoke zine to borrow') || !str_contains($shelf, 'class="spine') || !str_contains($shelf, 'On loan')) {
        $problems[] = '[moderator] the bookshelf should show books as spines, with the one out on loan marked On loan';
    }
    [, $borrowShelf] = http('GET', $base . 'bookshelf?avail=buy', $borrower);
    if (str_contains($borrowShelf, 'Smoke zine to borrow') || str_contains($borrowShelf, 'Smoke book out on loan') || !str_contains($borrowShelf, 'Smoke shelf memoir')) {
        $problems[] = '[moderator] "to buy" on the bookshelf should leave out books only to borrow and books out on loan';
    }
    // Ask to borrow.
    [$borrowCsrf, $borrower, $bookPage] = $csrfFrom('listing?id=' . $lendBookId, $borrower);
    if (!str_contains($bookPage, 'id="borrow"')) {
        $problems[] = '[moderator] a book to borrow should offer "Ask to borrow it"';
    }
    http('POST', $base . 'book-action', $borrower, ['csrf' => $borrowCsrf, 'action' => 'request', 'listing_id' => $lendBookId, 'days' => 14, 'note' => 'I\'d love to read it.']);
    $request = $db->query("SELECT id, status FROM book_loans WHERE listing_id = {$lendBookId} AND borrower_id = {$moderatorId}")->fetch();
    $ownerTold = (int) $db->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$sellerId} AND type = 'book_loan'")->fetchColumn();
    if (!$request || $request['status'] !== 'requested' || $ownerTold < 1) {
        $problems[] = '[moderator] asking to borrow a book should make a request and tell its owner';
    }
    http('POST', $base . 'book-action', $borrower, ['csrf' => $borrowCsrf, 'action' => 'request', 'listing_id' => $lendBookId, 'days' => 56]);
    if ((int) $db->query("SELECT COUNT(*) FROM book_loans WHERE listing_id = {$lendBookId} AND borrower_id = {$moderatorId}")->fetchColumn() !== 1) {
        $problems[] = '[moderator] asking twice (or for longer than the owner allows) shouldn\'t make a second request';
    }
    // Someone else can't answer it; the owner lends it.
    $requestId = (int) ($request['id'] ?? 0);
    [$waiterCsrf, $waiter] = $csrfFrom('loans', $waiter);
    http('POST', $base . 'book-action', $waiter, ['csrf' => $waiterCsrf, 'action' => 'lend', 'loan_id' => $requestId]);
    if ((string) $db->query("SELECT status FROM book_loans WHERE id = {$requestId}")->fetchColumn() !== 'requested') {
        $problems[] = '[admin] only a book\'s owner should be able to lend it';
    }
    [$ownerCsrf, $bookOwner, $ownerPage] = $csrfFrom('listing?id=' . $lendBookId, $bookOwner);
    if (!str_contains($ownerPage, 'id="book-requests"') || !str_contains($ownerPage, 'borrow')) {
        $problems[] = '[seller] a book\'s owner should see who has asked to borrow it, with their borrowing record';
    }
    http('POST', $base . 'book-action', $bookOwner, ['csrf' => $ownerCsrf, 'action' => 'lend', 'loan_id' => $requestId]);
    $lent = $db->query("SELECT status, due_on FROM book_loans WHERE id = {$requestId}")->fetch();
    if (!$lent || $lent['status'] !== 'on_loan' || $lent['due_on'] !== gmdate('Y-m-d', time() + 14 * 86400)) {
        $problems[] = '[seller] lending a book should put it on loan, due back after the length asked for';
    }
    // While it's out: the borrower's page says when it's due, others can join the waitlist, and it can't be removed.
    [, $borrowerLoans] = http('GET', $base . 'loans', $borrower);
    if (!str_contains($borrowerLoans, 'Smoke zine to borrow')) {
        $problems[] = '[moderator] a book you\'re borrowing should be on Borrowing and lending';
    }
    [$waiterCsrf, $waiter, $waiterPage] = $csrfFrom('listing?id=' . $lendBookId, $waiter);
    if (str_contains($waiterPage, 'id="borrow"') || !str_contains($waiterPage, 'waitlist_join')) {
        $problems[] = '[admin] a book out on loan should offer the waitlist, not "Ask to borrow it"';
    }
    http('POST', $base . 'book-action', $waiter, ['csrf' => $waiterCsrf, 'action' => 'waitlist_join', 'listing_id' => $lendBookId]);
    if ((int) $db->query("SELECT COUNT(*) FROM book_waitlist WHERE listing_id = {$lendBookId} AND user_id = {$adminId}")->fetchColumn() !== 1) {
        $problems[] = '[admin] joining a book\'s waitlist should be kept';
    }
    http('POST', $base . 'listing-action', $bookOwner, ['csrf' => $ownerCsrf, 'action' => 'delete', 'id' => $lendBookId]);
    if ((string) $db->query("SELECT status FROM listings WHERE id = {$lendBookId}")->fetchColumn() !== 'active') {
        $problems[] = '[seller] a book out on loan shouldn\'t be removable until it\'s back';
    }
    // The memoir is for sale and lendable: lent out, nobody can buy it (or make an offer) until it's back.
    $memoir = $db->query("SELECT * FROM listings WHERE id = {$bookId}")->fetch();
    $db->exec("UPDATE book_loans SET status = 'on_loan', due_on = UTC_DATE() + INTERVAL 21 DAY, decided_at = UTC_TIMESTAMP() WHERE listing_id = {$bookId} AND borrower_id = {$adminId}");
    if (offer_unavailable_reason($memoir, $moderatorId) === '' || !str_contains(offer_unavailable_reason($memoir, $moderatorId), 'loan')) {
        $problems[] = '[moderator] a book for sale that\'s out on loan shouldn\'t take offers';
    }
    [, $memoirPage] = http('GET', $base . 'listing?id=' . $bookId, $borrower);
    if (str_contains($memoirPage, '&amp;ask=buy') || str_contains($memoirPage, '&ask=buy')) {
        $problems[] = '[moderator] a book out on loan shouldn\'t show "Buy it"';
    }
    $db->exec("UPDATE book_loans SET status = 'returned', returned_at = UTC_TIMESTAMP() WHERE listing_id = {$bookId} AND borrower_id = {$adminId}");
    // Due soon: one reminder, however often cron runs.
    $db->exec("UPDATE book_loans SET due_on = UTC_DATE() + INTERVAL 1 DAY WHERE id = {$requestId}");
    book_reminder_scan();
    book_reminder_scan();
    if ((int) $db->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$moderatorId} AND type = 'book_due'")->fetchColumn() !== 1) {
        $problems[] = '[moderator] a borrowed book due back soon should be reminded about once';
    }
    // Returned: back on the shelf, and the waitlist is told.
    [$ownerCsrf, $bookOwner] = $csrfFrom('loans', $bookOwner);
    http('POST', $base . 'book-action', $bookOwner, ['csrf' => $ownerCsrf, 'action' => 'returned', 'loan_id' => $requestId, 'return' => 'loans']);
    $returned = (string) $db->query("SELECT status FROM book_loans WHERE id = {$requestId}")->fetchColumn();
    $waitTold = (int) $db->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$adminId} AND type = 'book_waitlist'")->fetchColumn();
    [, $backPage] = http('GET', $base . 'listing?id=' . $lendBookId, $waiter);
    if ($returned !== 'returned' || $waitTold < 1 || !str_contains($backPage, 'id="borrow"')) {
        $problems[] = '[seller] marking a book returned should put it back on the shelf and tell its waitlist';
    }
    // Put away for now: off the shelf without deleting it, and back again.
    http('POST', $base . 'book-action', $bookOwner, ['csrf' => $ownerCsrf, 'action' => 'put_away', 'listing_id' => $lendBookId]);
    [, $awayShelf] = http('GET', $base . 'bookshelf', $borrower);
    http('POST', $base . 'book-action', $bookOwner, ['csrf' => $ownerCsrf, 'action' => 'put_back', 'listing_id' => $lendBookId]);
    [, $backShelf] = http('GET', $base . 'bookshelf', $borrower);
    if (str_contains($awayShelf, 'Smoke zine to borrow') || !str_contains($backShelf, 'Smoke zine to borrow')) {
        $problems[] = '[seller] putting a book away should take it off the shelf until it\'s put back';
    }
} catch (Throwable $ex) {
    $problems[] = 'bookshelf: ' . $ex->getMessage();
}

/* ---------- 6b. Before launch: the countdown and the launch list (prelaunch_lib.php) ---------- */
try {
    $location = static function (array $headers): string {
        foreach ($headers as $h) {
            if (preg_match('/^Location:\s*(.+)$/i', $h, $m)) {
                return trim($m[1]);
            }
        }
        return '';
    };
    $mailBefore = [];
    foreach (['smtp_enabled' => '1', 'mail_transport' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '1', 'smtp_from_email' => 'smoke@example.test'] as $k => $v) {
        $mailBefore[$k] = setting($k) ?? '';
        set_setting($k, $v); // switched on, but nothing answers there, so nothing is ever sent
    }
    set_setting('launch_at', gmdate('Y-m-d H:i:s', time() + 4 * 86400));
    set_setting('prelaunch_enabled', '1');
    foreach (['', "listing?id={$listingId}", 'organisations', 'account'] as $closed) {
        [$status, , , $headers] = http('GET', $base . $closed);
        if ($status !== 302 || $location($headers) !== 'launch') {
            $problems[] = "[visitor] before launch, /{$closed} should go to the countdown (HTTP {$status})";
        }
    }
    foreach (['login', 'register', 'rules', 'privacy', 'help'] as $open) {
        [$status] = http('GET', $base . $open);
        if ($status !== 200) {
            $problems[] = "[visitor] before launch, /{$open} should still open (HTTP {$status})";
        }
    }
    [$status, $launchPage, $launchCookies] = http('GET', $base . 'launch');
    if ($status !== 200 || !str_contains($launchPage, 'data-countdown="') || !str_contains($launchPage, 'name="email"')
        || !str_contains($launchPage, 'launch?discord=1') || str_contains($launchPage, 'nav-join') || preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)/', $launchPage)) {
        $problems[] = "[visitor] the launch page should show the countdown, email and Discord, and no Join button (HTTP {$status})";
    }
    // Discord's sign-in asks only who they are; coming back with a cancelled sign-in saves nothing.
    preg_match('/launch\?discord=1&amp;csrf=([a-f0-9]+)/', $launchPage, $m);
    [, , $launchCookies, $headers] = http('GET', $base . 'launch?discord=1&csrf=' . ($m[1] ?? ''), $launchCookies);
    parse_str((string) parse_url($location($headers), PHP_URL_QUERY), $authorize);
    [, , , $headers] = http('GET', $base . 'discord-verify?error=access_denied&state=' . ($authorize['state'] ?? ''), $launchCookies);
    if (($authorize['scope'] ?? '') !== 'identify' || $location($headers) !== 'launch') {
        $problems[] = '[visitor] "Message me on Discord" should ask Discord only who they are, and come back to the launch page';
    }
    $launchMember = login($base, 'moderator', $password);
    [$status] = http('GET', $base, $launchMember);
    if ($status !== 200) {
        $problems[] = "[moderator] before launch, approved members should still be able to use the site (HTTP {$status})";
    }
    // Pre-registering: an account that waits at the countdown, with only its own pages open.
    [, $joinPage, $early] = http('GET', $base . 'register');
    preg_match('/name="csrf" value="([^"]+)"/', $joinPage, $m);
    http('POST', $base . 'register', $early, ['csrf' => $m[1] ?? '', 'username' => 'earlybird', 'display_name' => 'Early', 'email' => 'early@example.test',
        'pronouns' => '', 'area' => '', 'password' => $password, 'password_confirm' => $password, 'rules_ok' => '1', 'terms_ok' => '1', 'age_ok' => '1']);
    $db->exec("UPDATE users SET email_verified_at = UTC_TIMESTAMP(), approval = 'approved' WHERE username = 'earlybird'");
    $earlyFlag = (int) $db->query("SELECT prelaunch FROM users WHERE username = 'earlybird'")->fetchColumn();
    $early = login($base, 'earlybird', $password);
    [$homeStatus, , , $headers] = http('GET', $base, $early);
    [$formStatus] = http('GET', $base . 'listing-form', $early);
    [$accountStatus] = http('GET', $base . 'account', $early);
    [, $earlyPage] = http('GET', $base . 'launch', $early);
    if ($earlyFlag !== 1 || $homeStatus !== 302 || $location($headers) !== 'launch' || $formStatus !== 302 || $accountStatus !== 200
        || !str_contains($earlyPage, 'pre-registered, Early') || str_contains($earlyPage, 'href="messages"')) {
        $problems[] = "[pre-registered] a new account should wait at the countdown, with its Account pages open (flag {$earlyFlag}, home {$homeStatus}, new listing {$formStatus}, account {$accountStatus})";
    }
    set_setting('prelaunch_register', '0');
    [$status] = http('GET', $base . 'register');
    [, $noJoinPage] = http('GET', $base . 'launch');
    if ($status !== 302 || str_contains($noJoinPage, 'href="register"')) {
        $problems[] = "[visitor] with pre-registering switched off, joining should wait for launch (HTTP {$status})";
    }
    set_setting('prelaunch_register', '1');
    // Confirming by link; the leave link asks first.
    $waitingSignup = prelaunch_add('email', 'waiting@example.test');
    $unconfirmed = prelaunch_add('email', 'unconfirmed@example.test');
    http('GET', $base . 'launch?confirm=' . $unconfirmed['id'] . '-' . str_repeat('a', 64));
    http('GET', $base . substr(prelaunch_link('confirm', $waitingSignup), strlen(site_url())));
    [$status, $leavePage, $leaveCookies] = http('GET', $base . substr(prelaunch_link('leave', $waitingSignup), strlen(site_url())));
    if (prelaunch_find((int) $waitingSignup['id'])['confirmed_at'] === null || prelaunch_find((int) $unconfirmed['id'])['confirmed_at'] !== null
        || $status !== 200 || !str_contains($leavePage, 'Take me off the list')) {
        $problems[] = '[visitor] the launch list should confirm only with the right link, and opening the leave link should only ask';
    }
    if (prelaunch_announce_scan() !== 0) {
        $problems[] = 'nobody on the launch list should be told before the launch time';
    }
    set_setting('launch_at', gmdate('Y-m-d H:i:s', time() - 60));
    [$status] = http('GET', $base . 'listing-form', $early); // the same sign-in, now let in
    [$first, $second] = [prelaunch_announce_scan(), prelaunch_announce_scan()];
    $launchJobs = (int) $db->query("SELECT COUNT(*) FROM outbox WHERE kind = 'launch'")->fetchColumn();
    if ($status !== 200 || $first !== 2 || $second !== 0 || $launchJobs !== 2) {
        $problems[] = "once it's launch time the site should open, and each person who pre-registered or is on the list be told once (HTTP {$status}, {$first} then {$second} added, {$launchJobs} in the outbox)";
    }
    preg_match('/name="csrf" value="([^"]+)"/', $leavePage, $m);
    http('POST', $base . 'launch', $leaveCookies, ['csrf' => $m[1] ?? '', 'leave' => substr(strstr(prelaunch_link('leave', $waitingSignup), 'leave='), 6)]);
    if (prelaunch_find((int) $waitingSignup['id']) !== null) {
        $problems[] = '[visitor] people should be able to leave the launch list, even after launch';
    }
    $db->exec("DELETE FROM outbox WHERE kind = 'launch'");
    $db->exec('DELETE FROM launch_signups');
} catch (Throwable $ex) {
    $problems[] = 'launch countdown: ' . $ex->getMessage();
} finally {
    set_setting('prelaunch_enabled', '0');
    foreach ($mailBefore ?? [] as $k => $v) {
        set_setting($k, $v);
    }
}

// Discord posts follow their listings (chat_lib.php): what each should become. Nothing is sent.
try {
    $chatLister = $newUser('chatlister');
    $chatPostListing = $newListing($chatLister, ['title' => 'Posted to Discord']);
    chat_remember_post(chat_listing_card(['id' => $chatPostListing] + $db->query("SELECT * FROM listings WHERE id = {$chatPostListing}")->fetch()),
        'https://discord.com/api/webhooks/987654321/' . str_repeat('a', 30), '{"id":"1234567890"}');
    $chatWants = static fn (): string => (string) (chat_posts_due('987654321')[0]['wanted_state'] ?? 'nothing');
    $chatSteps = [
        ['just posted', '', 'nothing'],
        ['reserved', 'UPDATE listings SET reserved = 1 WHERE id = ' . $chatPostListing, 'reserved'],
        ['no longer reserved', 'UPDATE listings SET reserved = 0 WHERE id = ' . $chatPostListing, 'nothing'],
        ['sold', "UPDATE listings SET status = 'done' WHERE id = " . $chatPostListing, 'gone'],
        ['waiting for review', "UPDATE listings SET status = 'pending' WHERE id = " . $chatPostListing, 'away'],
        ['removed, can be undone', "UPDATE listings SET status = 'removed', removed_from = 'active', removed_at = UTC_TIMESTAMP() WHERE id = " . $chatPostListing, 'away'],
        ['removed for good', 'UPDATE listings SET removed_from = NULL WHERE id = ' . $chatPostListing, 'deleted'],
        ['live again', "UPDATE listings SET status = 'active', removed_at = NULL WHERE id = " . $chatPostListing, 'nothing'],
        ['on a break', 'UPDATE users SET listings_paused_at = UTC_TIMESTAMP() WHERE id = ' . $chatLister, 'away'],
        ['banned', 'UPDATE users SET is_banned = 1 WHERE id = ' . $chatLister, 'deleted'],
        ['account deleted', 'DELETE FROM users WHERE id = ' . $chatLister, 'deleted'],
    ];
    foreach ($chatSteps as [$chatStep, $chatSql, $chatExpected]) {
        if ($chatSql !== '') {
            $db->exec($chatSql);
        }
        if (($chatGot = $chatWants()) !== $chatExpected) {
            $problems[] = "[Discord posts] {$chatStep}: expected {$chatExpected}, got {$chatGot}";
        }
    }
    $db->exec('DELETE FROM chat_posts');
} catch (Throwable $ex) {
    $problems[] = 'Discord posts: ' . $ex->getMessage();
}

/* ---------- 7. Report ---------- */
echo "Checked {$checked} page loads across " . count($roles) . " roles.\n";
if ($problems) {
    echo "\n" . count($problems) . " problem(s):\n  - " . implode("\n  - ", $problems) . "\n";
    exit(1);
}
echo "All pages loaded without errors or warnings.\n";
exit(0);
