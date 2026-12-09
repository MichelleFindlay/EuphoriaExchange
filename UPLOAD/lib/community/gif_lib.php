<?php
declare(strict_types=1);

/*
 * GIFs in messages, from GIPHY (free API, no usage costs; an admin adds a free API key in Settings).
 * Everything goes through this site: searches are made by the server (so GIPHY never sees members'
 * addresses or what they type next to whom), previews are passed through gif-preview.php, and the
 * GIF someone sends is downloaded and stored like a message photo. So it's private to the two
 * members, follows the photo rules (no photos from brand-new accounts, the usual moderation), and
 * the page never loads anything from another site. Addresses are always built here from a GIF's
 * id, never taken from a request, so this can't be used to fetch anything else.
 * GIPHY asks for "Powered by GIPHY" where people search: the picker shows it.
 */

const GIPHY_API = 'https://api.giphy.com/v1/gifs/';
/** GIPHY ids are letters and digits. */
const GIF_ID_PATTERN = '/^[A-Za-z0-9]{5,40}$/';
/** The sizes used: a small one for the picker, a medium one to send. */
const GIF_RENDITIONS = ['preview' => '100w.gif', 'send' => '200w.gif'];
/** Content ratings an admin can choose (GIPHY's own). */
const GIF_RATINGS = ['g' => 'G (suitable for everyone)', 'pg' => 'PG', 'pg-13' => 'PG-13'];
const GIF_SEARCH_LIMIT = 24;
/** Searches one member can make a minute (GIPHY's free key has an hourly limit for the whole site). */
const GIF_SEARCHES_PER_MINUTE = 20;
const GIF_MAX_BYTES = 4 * 1024 * 1024;

/** Whether GIFs can be sent: switched on, with a GIPHY API key saved. */
function gifs_ready(): bool
{
    return feature_on('gifs') && trim((string) (option_setting('giphy_api_key') ?? '')) !== '';
}

function gif_id_valid(string $id): bool
{
    return (bool) preg_match(GIF_ID_PATTERN, $id);
}

/** The GIPHY address of one size of a GIF, built from its id (never from anything a member sent). */
function gif_media_url(string $id, string $size): string
{
    if (!gif_id_valid($id) || !isset(GIF_RENDITIONS[$size])) {
        throw new InvalidArgumentException('Not a GIF');
    }
    return 'https://media.giphy.com/media/' . $id . '/' . GIF_RENDITIONS[$size];
}

/** A GET request to GIPHY. Returns the body, or null. */
function gif_http_get(string $url, int $maxBytes): ?string
{
    $context = stream_context_create([
        'http' => ['method' => 'GET', 'timeout' => 8, 'ignore_errors' => true, 'max_redirects' => 2,
                   'header' => "Accept: */*\r\nUser-Agent: EuphoriaExchange\r\nConnection: close"],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $body = @file_get_contents($url, false, $context, 0, $maxBytes + 1);
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $m)) {
            $status = (int) $m[1];
        }
    }
    return is_string($body) && $status === 200 && strlen($body) <= $maxBytes ? $body : null;
}

/** GIFs matching a search (or trending ones for an empty search): a list of ['id', 'title']. */
function gif_search(string $query): array
{
    $query = mb_substr(trim($query), 0, 50);
    $params = [
        'api_key' => trim((string) option_setting('giphy_api_key')),
        'limit' => GIF_SEARCH_LIMIT,
        'rating' => isset(GIF_RATINGS[(string) option_setting('gif_rating')]) ? (string) option_setting('gif_rating') : 'pg',
        'bundle' => 'messaging_non_clips',
    ];
    if ($query !== '') {
        $params['q'] = $query;
        $params['lang'] = 'en';
    }
    $json = gif_http_get(GIPHY_API . ($query === '' ? 'trending' : 'search') . '?' . http_build_query($params), 512 * 1024);
    $data = $json !== null ? json_decode($json, true) : null;
    $gifs = [];
    foreach (is_array($data['data'] ?? null) ? $data['data'] : [] as $item) {
        $id = (string) ($item['id'] ?? '');
        if (gif_id_valid($id)) {
            $gifs[] = ['id' => $id, 'title' => mb_substr(trim((string) ($item['title'] ?? '')), 0, 100)];
        }
    }
    return $gifs;
}

/** One size of a GIF's bytes, checked to really be a GIF, or null. */
function gif_fetch(string $id, string $size): ?string
{
    $bytes = gif_http_get(gif_media_url($id, $size), GIF_MAX_BYTES);
    return $bytes !== null && str_starts_with($bytes, 'GIF8') ? $bytes : null;
}

/**
 * Downloads the GIF someone picked and stores it like a message photo (store_photo() keeps it
 * animated and removes its metadata). Returns the stored file name. Throws RuntimeException.
 */
function store_gif_photo(string $id): string
{
    $bytes = gif_fetch($id, 'send');
    if ($bytes === null) {
        throw new RuntimeException('That GIF couldn\'t be fetched. Please pick another or try again.');
    }
    $tmp = tempnam(sys_get_temp_dir(), 'eegif');
    if ($tmp === false || file_put_contents($tmp, $bytes) === false) {
        throw new RuntimeException('That GIF couldn\'t be saved. Please try again.');
    }
    try {
        $file = store_photo(['name' => 'gif.gif', 'type' => 'image/gif', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)]);
    } finally {
        @unlink($tmp);
    }
    if ($file === null) {
        throw new RuntimeException('That GIF couldn\'t be saved. Please try again.');
    }
    return $file;
}

/** Whether this member may search right now (a few searches a minute each), counted in their session. */
function gif_search_allowed(): bool
{
    $now = time();
    $recent = array_values(array_filter(is_array($_SESSION['gif_searches'] ?? null) ? $_SESSION['gif_searches'] : [],
        static fn ($t): bool => is_int($t) && $t > $now - 60));
    if (count($recent) >= GIF_SEARCHES_PER_MINUTE) {
        return false;
    }
    $recent[] = $now;
    $_SESSION['gif_searches'] = $recent;
    return true;
}
