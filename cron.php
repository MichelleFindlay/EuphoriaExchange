<?php
declare(strict_types=1);

/*
 * Background tasks: run this every minute (every 5 minutes is fine too).
 *
 *   From the command line:   php /path/to/cron.php
 *   As a web address:        https://your-site/cron?key=SECRET   (for hosts that only offer "fetch a URL")
 *
 * The exact lines to copy, with your path and secret filled in, are in admin → Settings.
 * Add --daily on the command line to run the daily notifications job straight away.
 */
define('EUPHORIA_CRON', true);
require __DIR__ . '/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    // Web access needs the secret key, so strangers can't trigger runs.
    $key = $_GET['key'] ?? '';
    if (!is_string($key) || !hash_equals(cron_key(), $key)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        exit("Forbidden\n");
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    ignore_user_abort(true); // keep going even if the cron service stops waiting
}

$force = PHP_SAPI === 'cli' && in_array('--daily', $argv ?? [], true);
echo run_cron($force), "\n";
