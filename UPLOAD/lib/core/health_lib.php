<?php
declare(strict_types=1);

/*
 * Admin → Site health: checks what the server provides, because several features quietly
 * stop working without it (photos need GD, updates need sodium, and so on). Each check says
 * what it's for and, when something's missing, what to ask the hosting company.
 */

/** Size settings such as "8M" in bytes. */
function ini_bytes(string $value): int
{
    $value = trim($value);
    $number = (int) $value;
    return match (strtolower(substr($value, -1))) {
        'g' => $number * 1024 ** 3,
        'm' => $number * 1024 ** 2,
        'k' => $number * 1024,
        default => $number,
    };
}

/**
 * Every check: ['group', 'label', 'status' => ok|warn|fail, 'detail', 'fix'].
 * 'fail' means a feature doesn't work; 'warn' means it works less well or needs attention.
 */
function site_health_checks(): array
{
    $checks = [];
    $add = static function (string $group, string $label, string $status, string $detail, string $fix = '') use (&$checks): void {
        $checks[] = compact('group', 'label', 'status', 'detail', 'fix');
    };
    $ext = static fn (string $name): string => "Ask your hosting company to switch on PHP's {$name} extension (often a tick box in the control panel under \"PHP extensions\" or \"Select PHP version\").";

    /* --- PHP --- */
    $add('PHP', 'PHP version ' . PHP_VERSION, version_compare(PHP_VERSION, '8.1.0', '>=') ? 'ok' : 'fail',
        'The site needs PHP 8.1 or newer.', 'Choose PHP 8.1 or newer in your hosting control panel.');
    foreach (['pdo_mysql' => 'the database', 'mbstring' => 'text in every language'] as $name => $for) {
        $add('PHP', $name, extension_loaded($name) ? 'ok' : 'fail', "Needed for {$for}.", $ext($name));
    }

    /* --- Photos --- */
    $gd = function_exists('gd_info') ? gd_info() : [];
    $add('Photos', 'GD image library', $gd ? 'ok' : 'fail',
        $gd ? 'Photos are resized, compressed and cleaned of hidden location data.' : 'Without it, photo uploads are refused.', $ext('gd'));
    foreach (['JPEG Support' => 'JPEG', 'PNG Support' => 'PNG', 'WebP Support' => 'WebP'] as $key => $format) {
        if ($gd) {
            $add('Photos', "GD: {$format} photos", !empty($gd[$key]) ? 'ok' : 'fail',
                "Needed to accept {$format} photos and make small copies of them.",
                "Ask your hosting company for a PHP GD build with {$format} support.");
        }
    }
    $add('Photos', 'EXIF', function_exists('exif_read_data') ? 'ok' : 'fail',
        'Turns phone photos the right way up. Without it, JPEG uploads are refused.', $ext('exif'));
    $uploadDir = (string) config('upload_dir');
    $writable = is_dir($uploadDir) ? is_writable($uploadDir) : is_writable(dirname($uploadDir));
    $add('Photos', 'Uploads folder can be written to', $writable ? 'ok' : 'fail',
        'Photos are saved in ' . basename($uploadDir) . '/.',
        'Set the uploads folder\'s permissions so the web server can write to it (usually 755 or 775), using your host\'s file manager.');
    foreach (PHOTO_SIZES as $size => [$edge, $folder]) {
        $dir = $uploadDir . '/' . $folder;
        if (!is_dir($dir) && $writable) {
            @mkdir($dir, 0775, true);
        }
        $add('Photos', "Folder for {$size} copies ({$folder}/)", is_dir($dir) && is_writable($dir) ? 'ok' : 'warn',
            "Smaller {$edge}px copies make pages load faster. Without this folder, full-size photos are sent instead.",
            "Create uploads/{$folder} and let the web server write to it.");
    }
    $waiting = photo_copies_waiting();
    $add('Photos', $waiting ? "Smaller photo copies: {$waiting} photos still to do" : 'Smaller photo copies are all made', $waiting ? 'warn' : 'ok',
        'Pages load faster with smaller copies. Until a photo has them, its full-size version is sent. New photos get them when they\'re saved; older ones are made a few at a time by cron.',
        'Make sure cron is running, or make them all at once with: php tools/make-photo-copies.php');
    $maxUpload = min(ini_bytes((string) ini_get('upload_max_filesize')), ini_bytes((string) ini_get('post_max_size')) ?: PHP_INT_MAX);
    $wanted = (int) config('max_upload_bytes');
    $add('Photos', 'Upload size limit (' . ini_get('upload_max_filesize') . ' per file, ' . ini_get('post_max_size') . ' per form)',
        $maxUpload >= $wanted ? 'ok' : 'warn',
        'The site allows photos up to ' . round($wanted / 1048576) . ' MB each.',
        'Ask your host to raise upload_max_filesize and post_max_size, or lower max_upload_bytes in config.php.');
    $free = @disk_free_space(is_dir($uploadDir) ? $uploadDir : dirname($uploadDir));
    if ($free !== false) {
        $add('Photos', 'Free disk space: ' . round($free / 1073741824, 1) . ' GB', $free > 500 * 1048576 ? 'ok' : 'warn',
            'Room for new photos.', 'Free up space or ask your host for more.');
    }

    /* --- Security and sign-in --- */
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || str_starts_with((string) setting('site_url'), 'https://');
    $add('Security', 'HTTPS', $https ? 'ok' : 'fail',
        'Needed for passkeys, push notifications and secure sign-in cookies.',
        'Turn on a free SSL certificate (often called Let\'s Encrypt or AutoSSL) in your hosting control panel, then use the https:// address.');
    $add('Security', 'OpenSSL', extension_loaded('openssl') ? 'ok' : 'fail',
        'Needed for push notifications, passkeys and email over SSL.', $ext('openssl'));
    $add('Security', 'Sodium', function_exists('sodium_crypto_sign_verify_detached') ? 'ok' : 'fail',
        'Needed to check that software updates really come from this project before installing them.', $ext('sodium'));

    /* --- Members' features --- */
    $add('Features', 'Zip', class_exists('ZipArchive') ? 'ok' : 'warn',
        'Lets members download their data as a ZIP with their photos. Without it they get the data file only.', $ext('zip'));
    $add('Features', 'Push notification delivery', push_delivery_ready() ? 'ok' : 'fail',
        'Push alerts are sent to browsers over the internet.',
        'Ask your host to set allow_url_fopen = On for PHP.');
    $add('Features', 'Email', mail_enabled() ? 'ok' : 'warn',
        mail_enabled() ? 'Email is set up.' : 'Email is off, so there are no sign-in links, password resets or email alerts.',
        'Set it up in the E-mail tab.');
    $siteUrl = (string) (setting('site_url') ?? '');
    $add('Features', 'Site address', $siteUrl !== '' ? 'ok' : 'warn',
        $siteUrl !== '' ? 'Links in emails and alerts go to ' . $siteUrl . '.' : 'Links in emails and alerts need the site\'s public address.',
        'Enter it in the E-mail tab.');
    $add('Features', 'Background tasks (cron)', cron_running() ? 'ok' : 'warn',
        cron_running() ? 'Last ran ' . nice_date((string) setting('cron_last_run')) . '.'
            : 'Not running. Emails and alerts are sent while pages load instead, which can slow them down.',
        'Set up the cron job shown under Settings → Maintenance → Background tasks.');

    /* --- Database --- */
    $version = (string) db()->query('SELECT VERSION()')->fetchColumn();
    $isMaria = stripos($version, 'mariadb') !== false;
    $okVersion = $isMaria ? version_compare($version, '10.3', '>=') : version_compare($version, '5.7', '>=');
    $add('Database', ($isMaria ? 'MariaDB ' : 'MySQL ') . preg_replace('/-.*$/', '', $version), $okVersion ? 'ok' : 'warn',
        'The site needs MySQL 5.7+ or MariaDB 10.3+.', 'Ask your host to upgrade the database server.');
    $add('Database', 'Fast search index', setting('search_fulltext') === '1' ? 'ok' : 'warn',
        'A full-text index keeps search quick as listings grow. Without it, search still works but more slowly.',
        'Check error.log for why the index couldn\'t be made.');

    /* --- Web server (only detectable when PHP runs as an Apache module) --- */
    if (function_exists('apache_get_modules')) {
        $modules = apache_get_modules();
        foreach (['mod_rewrite' => 'Clean page addresses', 'mod_headers' => 'Security headers and browser caching',
                  'mod_expires' => 'Browser caching', 'mod_deflate' => 'Compressing pages'] as $module => $for) {
            $add('Web server', $module, in_array($module, $modules, true) ? 'ok' : ($module === 'mod_rewrite' ? 'fail' : 'warn'),
                $for . '.', "Ask your host to enable Apache's {$module}.");
        }
    }
    return $checks;
}
