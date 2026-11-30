<?php
declare(strict_types=1);

/*
 * Router for PHP's built-in server, used by the smoke test (and handy for trying the
 * site locally): it maps clean addresses like /listing?id=3 to listing.php, as the
 * .htaccess rewrite rules do on the real server.
 *
 *   EUPHORIA_CONFIG=tests/test-config.php php -S 127.0.0.1:8080 -t . tests/router.php
 */
$root = dirname(__DIR__);
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));

// Real files (css, js, images, uploads) are served as they are.
if ($path !== '/' && is_file($root . $path) && !str_ends_with($path, '.php')) {
    return false;
}
$name = trim($path, '/');
if ($name === '' || $name === 'index') {
    $name = 'index';
}
if (str_ends_with($name, '.php')) {
    $name = substr($name, 0, -4);
}
if (!preg_match('/^[a-z0-9_-]+$/i', $name) || !is_file("{$root}/{$name}.php")) {
    http_response_code(404);
    echo 'Not found';
    return true;
}
$_SERVER['SCRIPT_NAME'] = '/' . $name . '.php';
$_SERVER['SCRIPT_FILENAME'] = "{$root}/{$name}.php";
chdir($root);
require "{$root}/{$name}.php";
return true;
