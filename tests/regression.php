<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Run from the command line.\n");
}

require __DIR__ . '/../lib/helpers.php';
require __DIR__ . '/../lib/categories.php';
require __DIR__ . '/../lib/safety_lib.php';
require __DIR__ . '/../lib/meetup_lib.php';
require __DIR__ . '/../lib/saved_search_lib.php';
require __DIR__ . '/../lib/size_lib.php';
require __DIR__ . '/../lib/push_lib.php';
require __DIR__ . '/../lib/notification_lib.php';
require __DIR__ . '/../lib/image_meta_lib.php';
require __DIR__ . '/../lib/twofa_lib.php';
require __DIR__ . '/../lib/mail_lib.php';
require __DIR__ . '/../lib/webauthn_lib.php';
require __DIR__ . '/../lib/updates_lib.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

[$visibilitySql, $visibilityParams] = member_listing_visibility_filter(42);
$assert(str_contains($visibilitySql, 'mb.blocker_id = ? AND mb.blocked_id = l.user_id'), 'block filter hides listings blocked by the viewer');
$assert(str_contains($visibilitySql, 'mb.blocker_id = l.user_id AND mb.blocked_id = ?'), 'block filter also hides listings from members who blocked the viewer');
$assert($visibilityParams === [42, 42], 'block filter binds the viewer id in both directions');
$assert(member_listing_visibility_filter(0) === ['', []], 'anonymous browsing has no block filter');

$criteria = [
    'cat' => 'clothing',
    'sub' => 'tops',
    'kind' => 'sell',
    'condition' => 'good',
    'size' => 'UK_14',
    'q' => 'binder%_',
    'area' => 'South_\\West',
    'meetup' => 17,
    'details' => ['brand' => 'Uniq%'],
];
[$sql, $params] = saved_search_query($criteria, 42, '2026-01-02 03:04:05');
$assert(str_contains($sql, "l.status = 'active'") && str_contains($sql, 'l.reserved = 0'), 'search digests match available listings only');
$assert(str_contains($sql, 'l.created_at > ?'), 'search digest only includes listings newer than the previous send');
$assert(str_contains($sql, 'EXISTS (SELECT 1 FROM listing_meetups'), 'saved search includes its meetup filter');
$assert(str_contains($sql, "JSON_EXTRACT(l.details, '$.brand')"), 'saved searches filter category-specific listing details');
$assert($params === [
    42, 42, 42, 'clothing', 'tops', 'sell', 'good', '(^|[^[:alnum:].])UK_14([^[:alnum:].]|$)', '%binder\\%\\_%',
    '%binder\\%\\_%', '%binder\\%\\_%', '%binder\\%\\_%', '%binder\\%\\_%',
    '%South\\_\\\\West%', 17, '%Uniq\\%%',
    '2026-01-02 03:04:05',
], 'saved-search filters are parameterized and LIKE metacharacters are escaped');
$normalizedDetails = normalize_detail_search_filters(
    ['brand' => '  Example Co  ', 'unknown_field' => 'ignored'],
    'clothing',
    'tops'
);
$assert($normalizedDetails === ['brand' => 'Example Co'], 'category detail filters accept only known fields and trim values');
[$detailWhere, $detailParams] = listing_detail_filter_query(['brand' => 'Uniq%', 'unsafe.key' => 'ignored']);
$assert($detailWhere === ["JSON_UNQUOTE(JSON_EXTRACT(l.details, '$.brand')) LIKE ?"], 'detail filter SQL uses only catalog field keys');
$assert($detailParams === ['%Uniq\\%%'], 'detail filter values are parameterized and escaped');
[$sizeProfileSql, $sizeProfileParams] = size_profile_filter([
    'size_clothing' => 'UK 14, M',
    'size_shoes' => 'EU 42',
    'size_gear' => '',
]);
$assert(str_contains($sizeProfileSql, 'l.category = ?') && str_contains($sizeProfileSql, 'l.size REGEXP ?'), 'size matches are scoped to matching categories and exact size tokens');
$assert($sizeProfileParams === [
    'clothing', '(^|[^[:alnum:]])(UK 14|M)([^[:alnum:]]|$)',
    'shoes', '(^|[^[:alnum:]])(EU 42)([^[:alnum:]]|$)',
], 'size profile terms are parameterized in SQL order');
$assert(size_profile_filter(['size_clothing' => '', 'size_shoes' => '', 'size_gear' => '']) === ['', []], 'empty size profiles do not add a browse filter');
$assert(in_array('scam', MEMBER_REPORT_REASONS, true), 'report form offers scam as a reason');
$assert(!in_array('javascript', MEMBER_REPORT_REASONS, true), 'report reasons reject arbitrary values');
$pushBytes = "\0push\xff";
$assert(push_base64url_decode(push_base64url_encode($pushBytes)) === $pushBytes, 'push key encoding round-trips binary data');
$assert(push_endpoint_allowed('https://fcm.googleapis.com/fcm/send/example'), 'Chrome push endpoints are accepted');
$assert(push_endpoint_allowed('https://updates.push.services.mozilla.com/wpush/v2/example'), 'Firefox push endpoints are accepted');
$assert(!push_endpoint_allowed('http://fcm.googleapis.com/fcm/send/example'), 'unencrypted push endpoints are rejected');
$assert(!push_endpoint_allowed('https://fcm.googleapis.com.attacker.invalid/token'), 'lookalike push hosts are rejected');
$assert(!push_endpoint_allowed('https://127.0.0.1/private'), 'private network push endpoints are rejected');
$moderator = ['is_admin' => 0, 'is_moderator' => 1, 'is_banned' => 0, 'approval' => 'approved'];
$assert(is_moderator($moderator) && can_moderate($moderator), 'approved moderators can access moderation tools');
$assert(!is_admin($moderator), 'moderators do not receive administrator permissions');
$assert(!can_moderate(array_replace($moderator, ['approval' => 'pending'])), 'unapproved moderators cannot access moderation tools');
$assert(!is_moderator(array_replace($moderator, ['is_banned' => 1])), 'suspended moderators cannot access moderation tools');
$assert(notification_target_is_safe('messages?listing=12&with=7'), 'notification targets allow internal routes with query values');
$assert(!notification_target_is_safe('https://attacker.invalid/'), 'notification targets reject external URLs');
$assert(!notification_target_is_safe('//attacker.invalid/'), 'notification targets reject protocol-relative URLs');
$assert(!notification_target_is_safe('\\\\attacker.invalid\\'), 'notification targets reject backslash-based external URLs');

date_default_timezone_set('Europe/London');
$assert(meetup_proposal_when('2026-07-14 11:30:00') === 'Tue 14 Jul 2026, 12:30', 'meet-up proposal times display in the site timezone');
$rsvpTestDay = new DateTimeImmutable('next Saturday', site_tz());
$rsvpTestDate = $rsvpTestDay->format('Y-m-d');
$weeklyEvent = [
    'kind' => 'event', 'repeat_rule' => 'weekly', 'repeat_from' => $rsvpTestDate, 'repeat_until' => null,
    'repeat_weekday' => 6, 'start_time' => '11:00:00', 'end_time' => '14:00:00',
    'created_at' => (new DateTimeImmutable('now', site_tz()))->format('Y-m-d H:i:s'),
];
$occurrence = meetup_occurrence($weeklyEvent, $rsvpTestDate);
$assert($occurrence !== null && $occurrence['start']->format('Y-m-d H:i') === $rsvpTestDate . ' 11:00', 'RSVPs resolve the requested repeating-event occurrence');
$assert(meetup_occurrence($weeklyEvent, $rsvpTestDay->modify('+1 day')->format('Y-m-d')) === null, 'RSVPs reject dates outside a repeating event schedule');

/* Photo metadata (EXIF, XMP, comments) is removed from images kept as uploaded. */
$gif = "GIF89a\x01\x00\x01\x00\x80\x00\x00" . "\x00\x00\x00\xff\xff\xff"
    . "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00"
    . "\x21\xFF\x0BXMP DataXMP\x05GPS42\x00"
    . "\x21\xFE\x08secret!!\x00"
    . "\x21\xF9\x04\x00\x00\x00\x00\x00"
    . "\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00"
    . "\x3B" . 'trailing<script>';
$cleanGif = strip_gif_metadata($gif);
$assert($cleanGif !== null && str_ends_with($cleanGif, "\x3B"), 'GIF metadata stripping keeps a complete GIF');
$assert(str_contains((string) $cleanGif, 'NETSCAPE2.0') && str_contains((string) $cleanGif, "\x21\xF9"), 'GIF stripping keeps looping and frame timing');
$assert(!str_contains((string) $cleanGif, 'GPS42') && !str_contains((string) $cleanGif, 'secret!!'), 'GIF stripping removes XMP and comments');
$assert(!str_contains((string) $cleanGif, 'trailing'), 'GIF stripping drops data after the trailer');
$assert(strip_gif_metadata(substr($gif, 0, 40)) === null, 'a truncated GIF is refused');

$pngChunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
$png = "\x89PNG\r\n\x1a\n" . $pngChunk('IHDR', pack('NNCCCCC', 1, 1, 8, 0, 0, 0, 0))
    . $pngChunk('eXIf', 'GPS42') . $pngChunk('tEXt', "Comment\0secret!!")
    . $pngChunk('IDAT', (string) gzcompress("\x00\x00")) . $pngChunk('IEND', '') . 'trailing';
$cleanPng = strip_png_metadata($png);
$assert($cleanPng !== null && str_contains($cleanPng, 'IHDR') && str_contains($cleanPng, 'IDAT') && str_ends_with($cleanPng, $pngChunk('IEND', '')), 'PNG stripping keeps the image chunks');
$assert(!str_contains((string) $cleanPng, 'GPS42') && !str_contains((string) $cleanPng, 'secret!!'), 'PNG stripping removes eXIf and text chunks');
$assert(strip_png_metadata(substr($png, 0, 30)) === null, 'a truncated PNG is refused');

$webpChunk = static fn (string $type, string $data): string => $type . pack('V', strlen($data)) . $data . (strlen($data) % 2 ? "\0" : '');
$webpBody = 'WEBP' . $webpChunk('VP8X', "\x0E\x00\x00\x00" . "\x00\x00\x00" . "\x00\x00\x00")
    . $webpChunk('ANIM', "\x00\x00\x00\x00\x00\x00") . $webpChunk('EXIF', 'GPS42') . $webpChunk('XMP ', 'secret!!')
    . $webpChunk('ANMF', str_repeat("\x00", 16));
$cleanWebp = strip_webp_metadata('RIFF' . pack('V', strlen($webpBody)) . $webpBody);
$assert($cleanWebp !== null && str_contains($cleanWebp, 'ANIM') && str_contains($cleanWebp, 'ANMF'), 'WebP stripping keeps the animation chunks');
$assert(!str_contains((string) $cleanWebp, 'GPS42') && !str_contains((string) $cleanWebp, 'secret!!'), 'WebP stripping removes EXIF and XMP');
$assert(unpack('V', substr((string) $cleanWebp, 4, 4))[1] === strlen((string) $cleanWebp) - 8, 'WebP stripping rewrites the RIFF size');
$assert((ord(((string) $cleanWebp)[20]) & 0x0C) === 0 && (ord(((string) $cleanWebp)[20]) & 0x02) === 0x02, 'WebP stripping clears the EXIF/XMP flags but keeps the animation flag');

/* Trusted proxy ranges (sign-in limits behind a CDN). */
$assert(ip_in_ranges('173.245.48.10', ['173.245.48.0/20']), 'IPv4 CIDR ranges match addresses inside them');
$assert(!ip_in_ranges('173.245.64.1', ['173.245.48.0/20']), 'IPv4 CIDR ranges reject addresses outside them');
$assert(ip_in_ranges('127.0.0.1', ['127.0.0.1']) && !ip_in_ranges('127.0.0.2', ['127.0.0.1']), 'single addresses match exactly');
$assert(ip_in_ranges('2400:cb00::1', ['2400:cb00::/32']) && !ip_in_ranges('2400:cb01::1', ['2400:cb00::/32']), 'IPv6 CIDR ranges match by prefix');
$assert(!ip_in_ranges('127.0.0.1', ['::1/128']) && !ip_in_ranges('not-an-ip', ['0.0.0.0/0']), 'mismatched families and junk never match');

/* Canonical site address. */
$assert(site_url_base('https://exchange.example.org', null) === 'https://exchange.example.org/', 'a plain site address is accepted');
$assert(site_url_base('https://exchange.example.org/?a=1', 'https://fallback.example.org') === 'https://fallback.example.org/', 'a site address with a query string is rejected');
$assert(site_url_base('https://user@exchange.example.org', null) === 'https://localhost/', 'a site address with credentials is rejected');
$assert(site_url_base('javascript:alert(1)', null) === 'https://localhost/', 'non-web site addresses are rejected');

$assert(mask_email('member@example.org') === 'm***@example.org', 'logged email addresses are masked');

/* Passkey data: deeply nested CBOR is refused instead of exhausting the stack. */
try {
    cbor_decode(str_repeat("\x81", 100) . "\x00");
    $assert(false, 'deeply nested CBOR is refused');
} catch (RuntimeException) {
    $assert(true, 'deeply nested CBOR is refused');
}
$assert(cbor_decode("\xA1\x01\x82\x02\x03")[0] === [1 => [2, 3]], 'ordinary CBOR still decodes');

/* Release manifests (updater). */
$hash = str_repeat('a', 64);
$assert(app_update_parse_manifest(json_encode(['version' => 'v1.2.0', 'files' => ['admin.php' => $hash, 'lib/db.php' => $hash]])) !== null, 'a well-formed release manifest is accepted');
$assert(app_update_parse_manifest(json_encode(['version' => 'v1.2.0', 'files' => ['../config.php' => $hash]])) === null, 'manifests with path traversal are rejected');
$assert(app_update_parse_manifest(json_encode(['version' => 'v1.2.0', 'files' => ['/etc/passwd' => $hash]])) === null, 'manifests with absolute paths are rejected');
$assert(app_update_parse_manifest(json_encode(['version' => 'latest', 'files' => ['admin.php' => $hash]])) === null, 'manifests need a version tag');
$assert(app_update_parse_manifest(json_encode(['version' => 'v1.2.0', 'files' => ['admin.php' => 'nothex']])) === null, 'manifests need SHA-256 hashes');
$old = ['version' => 'v1.1.0', 'files' => ['admin.php' => $hash, 'old-page.php' => $hash, 'uploads/.htaccess' => $hash]];
$new = ['version' => 'v1.2.0', 'files' => ['admin.php' => $hash]];
$assert(app_update_obsolete_files($old, $new) === ['old-page.php'], 'files dropped from a release are removed, but uploads are kept');
$assert(app_update_obsolete_files(null, $new) === [] && app_update_obsolete_files($old, null) === [], 'nothing is removed without both manifests');
if (function_exists('sodium_crypto_sign_keypair')) {
    $keypair = sodium_crypto_sign_keypair();
    $publicKey = base64_encode(sodium_crypto_sign_publickey($keypair));
    $signature = base64_encode(sodium_crypto_sign_detached('manifest', sodium_crypto_sign_secretkey($keypair)));
    $assert(app_update_signature_valid('manifest', $signature, $publicKey), 'a correctly signed manifest verifies');
    $assert(!app_update_signature_valid('manifest!', $signature, $publicKey), 'a changed manifest fails verification');
    $assert(!app_update_signature_valid('manifest', 'not base64!', $publicKey), 'a malformed signature fails verification');
}

/* Email messages (shared by SMTP and PHP mail()). */
$mailParts = email_message_parts(
    ['from_email' => 'noreply@example.org', 'from_name' => "Site\r\nBcc: victim@example.org"],
    "Hello\nBcc: victim@example.org",
    "Line one\nLine two"
);
$assert(!str_contains(implode("\n", $mailParts['headers']) . $mailParts['subject'], "\nBcc:")
    && !preg_grep('/^Bcc:/i', $mailParts['headers']), 'line breaks in names and subjects cannot add email headers');
$assert(str_starts_with($mailParts['subject'], '=?UTF-8?B?'), 'email subjects are UTF-8 encoded');
$assert(base64_decode(str_replace("\r\n", '', $mailParts['body'])) === "Line one\r\nLine two", 'email bodies are base64 with CRLF line endings');
$assert(max(array_map('strlen', explode("\r\n", $mailParts['body']))) <= 76, 'encoded email body lines stay within 76 characters');

fwrite(STDOUT, "Passed {$checks} regression checks.\n");
