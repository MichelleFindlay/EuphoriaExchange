<?php
declare(strict_types=1);

/*
 * Loaded at the top of every page.
 */

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('Euphoria Exchange needs PHP 8.1 or newer.');
}

$updateMarker = __DIR__ . '/.update-in-progress';
if (is_file($updateMarker)) {
    http_response_code(503);
    header('Retry-After: 30');
    exit('A site update is in progress. Try again shortly. If the site remains unavailable, check error.log and restore the updater recovery files before removing .update-in-progress.');
}

function config(string $key): mixed
{
    static $config = null;
    if ($config === null) {
        // Tests (command line or PHP's built-in server only) can point at a separate
        // test database with EUPHORIA_CONFIG=/path/to/test-config.php.
        $testConfig = in_array(PHP_SAPI, ['cli', 'cli-server'], true) ? (string) getenv('EUPHORIA_CONFIG') : '';
        if ($testConfig !== '' && is_file($testConfig)) {
            $config = require $testConfig;
            return $config[$key] ?? null;
        }
        if (!is_file(__DIR__ . '/config.php')) {
            http_response_code(500);
            exit('Setup needed: copy config.example.php to config.php and add your database details.');
        }
        $config = require __DIR__ . '/config.php';
    }
    return $config[$key] ?? null;
}

/*
 * Error handling: log every error to error.log (blocked from the web by .htaccess).
 * Set 'debug' => true in config.php to also show the details on the page while fixing a problem.
 */
error_reporting(E_ALL);
ini_set('display_errors', config('debug') ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/error.log');

function show_fatal_error(string $summary): void
{
    error_log('Euphoria Exchange: ' . $summary . ' (page: ' . ($_SERVER['REQUEST_URI'] ?? '?') . ')');
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<div style="font:16px system-ui,sans-serif;max-width:640px;margin:40px auto;padding:0 16px">'
        . '<h1>Sorry, something went wrong</h1><p>Please try again in a moment.</p>';
    if (config('debug')) {
        echo '<pre style="white-space:pre-wrap;background:#fde7e6;padding:12px;border-radius:8px">'
            . htmlspecialchars($summary, ENT_QUOTES, 'UTF-8') . '</pre>';
    } else {
        echo '<p style="color:#666">If you run this site, the details are in <code>error.log</code>.</p>';
    }
    echo '</div>';
}

set_exception_handler(function (Throwable $ex): void {
    show_fatal_error(get_class($ex) . ': ' . $ex->getMessage() . ' in ' . basename($ex->getFile()) . ' line ' . $ex->getLine());
});

register_shutdown_function(function (): void {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        show_fatal_error($err['message'] . ' in ' . basename($err['file']) . ' line ' . $err['line']);
    }
});

date_default_timezone_set((string) (config('timezone') ?: 'Europe/London'));

$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
// The __Host- prefix requires Secure; use it on HTTPS while keeping HTTP development sessions functional.
session_name($isHttps ? '__Host-EuphoriaExchange' : 'EuphoriaExchange');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
// Background checks that mustn't count as activity (so an open tab doesn't stop idle sign-out)
// define EE_SESSION_READ_ONLY first: the session is read, then closed without being saved.
session_start(defined('EE_SESSION_READ_ONLY') ? ['read_and_close' => true] : []);

header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
// Ask search engines and scrapers not to index, follow, cache or use anything here.
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex, noai, noimageai');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'");

// Shared code, in lib/ (core, notify, members, listings, community, demo). They only define
// functions and constants, so the order matters only where a file uses another's constants
// at load time; this order has always worked.
foreach ([
    'demo/demo_lib.php',
    'listings/categories.php',
    'core/db.php',
    'core/helpers.php',
    'core/image_meta_lib.php',
    'core/updates_lib.php',
    'members/safety_lib.php',
    'members/mute_lib.php',
    'listings/bundle_lib.php',
    'community/announcement_lib.php',
    'community/stats_lib.php',
    'community/conversation_lib.php',
    'community/message_tools_lib.php',
    'community/gif_lib.php',
    'community/message_photo_lib.php',
    'community/checkin_lib.php',
    'members/moderation_lib.php',
    'core/markdown_lib.php',
    'core/health_lib.php',
    'members/checklist_lib.php',
    'listings/house_rules.php',
    'community/meetup_lib.php',
    'community/dropoff_lib.php',
    'community/timeswap_lib.php',
    'community/impact_lib.php',
    'listings/saved_search_lib.php',
    'listings/discovery_lib.php',
    'listings/insights_lib.php',
    'core/audit_lib.php',
    'listings/charity_lib.php',
    'core/pages_lib.php',
    'notify/notification_lib.php',
    'notify/mail_lib.php',
    'notify/push_lib.php',
    'notify/quiet_lib.php',
    'members/twofa_lib.php',
    'members/device_lib.php',
    'members/discord_lib.php',
    'members/wallet_lib.php',
    'members/webauthn_lib.php',
    'core/qr_lib.php',
    'core/places_lib.php',
    'core/jobs_lib.php',
    'core/admin_digest_lib.php',
    'notify/discreet_lib.php',
    'community/wanted_lib.php',
    'community/organisation_lib.php',
    'community/chat_lib.php',
    'members/trust_lib.php',
    'members/badges_lib.php',
    'members/site_account_lib.php',
    'listings/size_lib.php',
    'listings/measure_lib.php',
    'listings/swap_match_lib.php',
    'community/scam_lib.php',
    'listings/offer_lib.php',
    'listings/book_lib.php',
    'core/flags_lib.php',
    'core/site_options_lib.php',
    'core/prelaunch_lib.php',
    'core/layout.php',
] as $libFile) {
    require __DIR__ . '/lib/' . $libFile;
}

// In the demo, form submissions are refused (nothing can be changed).
demo_refuse_changes();
// Before launch, visitors are sent to the countdown (prelaunch_lib.php).
prelaunch_gate();
// Without cron, Discord posts about listings are brought up to date after changes (chat_lib.php).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    register_shutdown_function('chat_posts_sync_after_request');
}
