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
$root = dirname(__DIR__);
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
echo "Emptied test database {$cfg['db_name']}.\n";

// Load the site in this process to create the tables and seed data.
putenv('EUPHORIA_CONFIG=' . $configPath);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require $root . '/bootstrap.php';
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
$memberId = $newUser('member', ['size_clothing' => 'UK 14, M', 'size_shoes' => 'UK 7']);
$sellerId = $newUser('seller');
$moderatorId = $newUser('moderator', ['is_moderator' => 1]);
$adminId = $newUser('admin', ['is_admin' => 1]);

foreach (['wanted_enabled' => '1', 'demo_enabled' => '1', 'charity_enabled' => '1', 'public_meetups' => '1'] as $k => $v) {
    set_setting($k, $v);
}
$db->prepare('INSERT INTO charities (name, number, website, description) VALUES (?, ?, ?, ?)')
    ->execute(['Test Trans Support', '123456', 'https://example.test', 'A test charity.']);
$charityId = (int) $db->lastInsertId();

$newListing = function (int $userId, array $extra = []) use ($db): int {
    $cols = array_merge([
        'user_id' => $userId, 'category' => 'clothing', 'subcategory' => 'tops', 'title' => 'Smoke test top',
        'description' => 'A perfectly ordinary test listing.', 'kind' => 'sell', 'price_pence' => 800,
        'item_condition' => 'good', 'size' => 'UK 14', 'area' => 'Kingsholm', 'show_area' => 1,
        'details' => json_encode(['brand' => 'Testbrand', 'colour' => 'navy']), 'status' => 'active',
    ], $extra);
    $db->prepare('INSERT INTO listings (' . implode(', ', array_keys($cols)) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
        ->execute(array_values($cols));
    return (int) $db->lastInsertId();
};
$listingId = $newListing($sellerId, ['charity_id' => $charityId, 'charity_percent' => 25]);
$swapId = $newListing($sellerId, ['kind' => 'swap', 'price_pence' => null, 'swap_for' => 'Jeans', 'category' => 'shoes', 'subcategory' => 'boots-heels', 'size' => 'UK 7']);
$freeId = $newListing($memberId, ['kind' => 'free', 'price_pence' => null, 'show_area' => 0, 'area' => '']);
$pendingId = $newListing($sellerId, ['status' => 'pending', 'title' => 'Waiting for review']);

$db->prepare("INSERT INTO meetups (kind, name, location, description, starts_at, ends_at) VALUES ('event', ?, ?, ?, ?, ?)")
    ->execute(['Smoke swap', 'Community hall', 'Test event', gmdate('Y-m-d H:i:s', time() + 7 * 86400), gmdate('Y-m-d H:i:s', time() + 7 * 86400 + 7200)]);
$meetupId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO meetups (kind, name, location, description, repeat_rule, repeat_weekday, start_time, end_time) VALUES ('event', ?, ?, ?, 'weekly', 6, '11:00:00', '14:00:00')")
    ->execute(['Weekly swap', 'Library', 'Repeating test event']);
$db->prepare("INSERT INTO meetups (kind, name, location, description) VALUES ('place', ?, ?, ?)")
    ->execute(['Test café', 'Near the bus station', 'A test place']);
$db->prepare('INSERT INTO listing_meetups (listing_id, meetup_id) VALUES (?, ?)')->execute([$listingId, $meetupId]);

$send = $db->prepare('INSERT INTO messages (listing_id, sender_id, recipient_id, body) VALUES (?, ?, ?, ?)');
$send->execute([$listingId, $memberId, $sellerId, 'Hi! Is this still available?']);
$send->execute([$listingId, $sellerId, $memberId, 'Yes, it is.']);
$db->prepare("INSERT INTO meetup_proposals (listing_id, proposer_id, recipient_id, meetup_id, meetup_name, starts_at, location, status, proposer_completed_at)
              VALUES (?, ?, ?, ?, 'Smoke swap', ?, 'Community hall', 'accepted', UTC_TIMESTAMP())")
    ->execute([$listingId, $memberId, $sellerId, $meetupId, gmdate('Y-m-d H:i:s', time() + 7 * 86400)]);
$db->prepare('INSERT INTO saved_listings (user_id, listing_id) VALUES (?, ?)')->execute([$memberId, $listingId]);
$db->prepare("INSERT INTO wanted_posts (user_id, category, subcategory, title, description, size) VALUES (?, 'clothing', 'tops', ?, ?, 'UK 14')")
    ->execute([$memberId, 'Looking for a navy top', 'Any style, size UK 14 please.']);
$wantedId = (int) $db->lastInsertId();
// Members a message must never reach (see the refused-message checks in section 6).
$blockerId = $newUser('blocker');
$blockerListingId = $newListing($blockerId, ['title' => 'Listed by a blocker']);
$db->prepare('INSERT INTO member_blocks (blocker_id, blocked_id) VALUES (?, ?)')->execute([$blockerId, $memberId]);
$suspendedId = $newUser('suspended', ['is_banned' => 1]);
$waitingId = $newUser('waiting', ['approval' => 'pending']);
if (function_exists('create_offer_for_tests')) {
    create_offer_for_tests($listingId, $memberId, $sellerId);
}
echo "Seeded test data.\n";

/* ---------- 3. Start PHP's built-in server ---------- */
$port = 18000 + random_int(0, 999);
$base = "http://127.0.0.1:{$port}/";
$errorLog = $root . '/error.log';
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $root, $root . '/tests/router.php'],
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
function http(string $method, string $url, array $cookies = [], array $post = []): array
{
    $headers = [];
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
    "?cat=clothing", "?cat=clothing&sub=tops", "?size=UK+14", "?brand=test&price_max=20", "?might_fit=1", "?meetup={$meetupId}",
    "?q=top&kind=sell&condition=good&colour=navy&material=cotton&price_min=1&area=king",
    'demo?view=listing&id=1', 'demo?view=events', "meetups", "report?type=listing&id={$listingId}",
    "verify?token=" . str_repeat('a', 64), 'magic-link?token=bad', 'reset-password?token=bad',
]);
preg_match('/const ADMIN_TABS = \[(.*?)\];/s', (string) file_get_contents($root . '/admin.php'), $tabMatch);
preg_match_all("/'([a-z_]+)'\s*=>/", $tabMatch[1] ?? '', $tabNames);
foreach ($tabNames[1] ?: ['review', 'users', 'listings', 'settings'] as $tab) { // every admin tab, read from admin.php
    $pages[] = "admin?tab={$tab}";
}
$pages = array_values(array_unique($pages));

$roles = ['visitor' => null, 'member' => 'member', 'moderator' => 'moderator', 'admin' => 'admin'];
$problems = [];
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
        if (preg_match('/(Fatal error|Parse error|Warning|Notice|Deprecated|Uncaught)\b[^<\n]{0,300}/', strip_tags($body), $m)) {
            $issues[] = 'on page: ' . trim($m[0]);
        }
        if (str_contains($body, 'Sorry, something went wrong')) {
            $issues[] = 'error page shown';
        }
        if ($newLog !== '') {
            $issues[] = 'error.log: ' . mb_substr(str_replace("\n", ' | ', $newLog), 0, 400);
        }
        if ($issues) {
            $problems[] = sprintf('[%s] /%s → %s', $role, $page, implode('; ', $issues));
        }
    }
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
    if (preg_match('/(Fatal error|Parse error|Warning|Notice|Deprecated|Uncaught)\b[^<\n]{0,300}/', strip_tags($body), $m)) {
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
        'messages?listing=3&with=5', 'wanted?id=1', 'listing-form', 'rules', 'terms', 'privacy', 'demo'];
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

    // Messages that must be refused, each with a valid CSRF token: none may be saved.
    $refused = [
        'a conversation between two other members' => [$listingId, $moderatorId, $csrf],
        'a conversation with yourself' => [$freeId, $memberId, $csrf],
        'a listing that does not exist' => [999999, $sellerId, $csrf],
        'a listing still waiting for review' => [$pendingId, $sellerId, $csrf],
        'a member who has blocked you' => [$blockerListingId, $blockerId, $csrf],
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

/* ---------- 7. Report ---------- */
echo "Checked {$checked} page loads across " . count($roles) . " roles.\n";
if ($problems) {
    echo "\n" . count($problems) . " problem(s):\n  - " . implode("\n  - ", $problems) . "\n";
    exit(1);
}
echo "All pages loaded without errors or warnings.\n";
exit(0);
