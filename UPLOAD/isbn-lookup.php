<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * "Look up this ISBN" on the listing form (book_lib.php): the book's details from Open Library,
 * asked for by this server so only the ISBN leaves the site (never who's asking).
 *   ?isbn=9781234567897  JSON: found, isbn, title, author, year, publisher, cover, preview
 *   ?cover=12345         the cover's preview image, passed through (pages only load the site's
 *                        own images), so the member can choose whether to add it
 * For signed-in, approved members, a few lookups a minute; admins can switch it off.
 */
const ISBN_LOOKUPS_PER_MINUTE = 20;

$user = current_user();
if (!$user || !is_approved($user)) {
    json_response(['found' => false, 'message' => 'Please sign in again.'], 401);
}
if (!feature_on('isbn_lookup') || !bookshelf_enabled()) {
    json_response(['found' => false, 'message' => 'Looking up books isn\'t available on this site.'], 404);
}
$now = time();
$recent = array_values(array_filter(is_array($_SESSION['isbn_lookups'] ?? null) ? $_SESSION['isbn_lookups'] : [],
    static fn ($t): bool => is_int($t) && $t > $now - 60));
if (count($recent) >= ISBN_LOOKUPS_PER_MINUTE) {
    json_response(['found' => false, 'message' => 'That\'s a lot of lookups. Please wait a minute.'], 429);
}
$recent[] = $now;
$_SESSION['isbn_lookups'] = $recent;
session_write_close();

if (isset($_GET['cover'])) {
    $coverId = (int) $_GET['cover'];
    $image = $coverId > 0 ? book_http_get('https://covers.openlibrary.org/b/id/' . $coverId . '-M.jpg', 1024 * 1024) : null;
    $info = $image !== null ? @getimagesizefromstring($image) : false;
    if ($info === false || $info[2] !== IMAGETYPE_JPEG) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Cache-Control: private, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    echo $image;
    exit;
}

$book = isbn_lookup(input($_GET, 'isbn', 20));
if ($book === null) {
    json_response(['found' => false, 'message' => 'We couldn\'t find that ISBN on Open Library. Fill in the details yourself.']);
}
$coverId = preg_match('~/b/id/(\d+)-L\.jpg$~', $book['cover'], $m) ? (int) $m[1] : 0;
json_response(['found' => true] + $book + ['preview' => $coverId ? 'isbn-lookup?cover=' . $coverId : '']);
