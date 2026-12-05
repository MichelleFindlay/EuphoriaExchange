<?php
declare(strict_types=1);

/*
 * Makes the smaller copies of every photo that doesn't have them yet (used for cards,
 * thumbnails, avatars and the listing page). Cron does this a few photos at a time; this
 * does them all now, without slowing the site, because it runs outside the web server.
 *
 *   php tools/make-photo-copies.php
 *
 * Safe to stop and run again: it carries on where it left off.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/bootstrap.php';

@set_time_limit(0);
$total = 0;
echo 'Photos waiting: ' . photo_copies_waiting() . "\n";
while (($done = make_missing_photo_copies(microtime(true) + 30, 100)) > 0) {
    $total += $done;
    echo "Made copies for {$total} photos so far…\n";
    usleep(200000); // a short pause between batches, so the database isn't kept busy
}
echo "Finished: {$total} photos done. Photos waiting: " . photo_copies_waiting() . "\n";
