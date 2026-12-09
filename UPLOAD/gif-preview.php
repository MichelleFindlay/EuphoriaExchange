<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * A small preview for the GIF picker, passed through this site (pages only load images from here,
 * and members' browsers never talk to GIPHY). The address is built from the id; nothing else.
 */
$user = current_user();
session_write_close();
$id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
if (!$user || !is_approved($user) || !gifs_ready() || !gif_id_valid($id) || ($bytes = gif_fetch($id, 'preview')) === null) {
    http_response_code(404);
    exit;
}
header('Content-Type: image/gif');
header('Content-Length: ' . strlen($bytes));
header('Cache-Control: private, max-age=86400');
header('Cross-Origin-Resource-Policy: same-origin');
echo $bytes;
