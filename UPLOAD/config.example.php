<?php
declare(strict_types=1);

/*
 * Euphoria Exchange settings.
 *
 * Copy this file to config.php and fill in your database details.
 * config.php is ignored by git, so your password never gets committed.
 */
return [
    'site_name' => 'Euphoria Exchange',
    // Canonical public URL (for example https://exchange.example.org/).
    // Never derive this from the incoming Host header.
    'site_url' => '',

    // Show error details on the page. Only turn on briefly while fixing a problem.
    // Errors are always written to error.log in the site folder either way.
    'debug' => false,

    // MySQL / MariaDB connection. Your hosting control panel shows these
    // when you create a database (often under "MySQL Databases").
    'db_host' => 'localhost',
    'db_port' => 3306,
    'db_name' => 'euphoria',
    'db_user' => 'euphoria_user',
    'db_pass' => 'change-me',

    // Secret used once on setup.php to create the first admin account.
    // Set it to a long random string (16+ characters) before visiting setup.php.
    'setup_key' => 'change-me-to-a-long-random-string',

    // Default for the "members only" setting: when true, only logged-in
    // members can browse and see listings. Admins can change it in the admin panel.
    'members_only' => false,

    // Where listing photos are stored (created automatically).
    'upload_dir' => __DIR__ . '/uploads',
    'max_upload_bytes' => 5 * 1024 * 1024,
    // Most photos allowed on one listing.
    'max_photos' => 6,

    // Some groups only accept binders and gaffs new. Set to true to enforce that.
    'binders_gaffs_new_only' => false,

    // Timezone for event times (see https://www.php.net/manual/en/timezones.php).
    'timezone' => 'Europe/London',

    // Currency symbol shown next to prices.
    'currency' => '£',

    // Minimum age to register (people meet in person).
    'min_age' => 18,

    // Login throttling: max failed attempts per IP within the window.
    'login_max_attempts' => 10,
    'login_window_minutes' => 15,

    // Only if the site sits behind a reverse proxy or CDN (such as Cloudflare): the
    // proxy addresses or CIDR ranges, e.g. ['127.0.0.1', '173.245.48.0/20']. The
    // visitor's real address is then read from X-Forwarded-For. Leave empty otherwise:
    // listing addresses here that aren't your proxy lets visitors fake their address.
    'trusted_proxies' => [],
];
