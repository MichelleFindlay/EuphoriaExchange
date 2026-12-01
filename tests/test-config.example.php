<?php
declare(strict_types=1);

/*
 * Settings for the smoke test. Copy to tests/test-config.php and point it at a
 * SEPARATE, EMPTY database: the smoke test deletes everything in it before each run.
 * Never use your real site's database here.
 */
return [
    'is_test_database' => true,   // the smoke test refuses to run without this

    'site_name' => 'Euphoria Exchange (test)',
    'debug'     => true,          // show PHP warnings on pages, so the test can spot them

    'db_host' => '127.0.0.1',
    'db_port' => 3306,
    'db_name' => 'euphoria_test',
    'db_user' => 'euphoria_test',
    'db_pass' => 'euphoria_test',

    'upload_dir' => sys_get_temp_dir() . '/euphoria-test-uploads',
    'upload_url' => 'uploads',
    'max_upload_bytes' => 5 * 1024 * 1024,
    'max_photos' => 6,
    'setup_key' => 'smoke-test-setup-key-not-secret',
    'members_only' => false,
    'timezone' => 'Europe/London',
    'currency' => '£',
    'min_age' => 18,
    'login_max_attempts' => 1000,
    'login_window_minutes' => 15,
];
