<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Run from the command line.\n");
}

require __DIR__ . '/../UPLOAD/lib/core/helpers.php';
require __DIR__ . '/../UPLOAD/lib/listings/categories.php';
require __DIR__ . '/../UPLOAD/lib/members/safety_lib.php';
require __DIR__ . '/../UPLOAD/lib/members/mute_lib.php';
require __DIR__ . '/../UPLOAD/lib/community/announcement_lib.php';
require __DIR__ . '/../UPLOAD/lib/community/stats_lib.php';
require __DIR__ . '/../UPLOAD/lib/community/conversation_lib.php';
require __DIR__ . '/../UPLOAD/lib/community/message_tools_lib.php';
require __DIR__ . '/../UPLOAD/lib/community/gif_lib.php';
require __DIR__ . '/../UPLOAD/lib/community/checkin_lib.php';
require __DIR__ . '/../UPLOAD/lib/core/layout.php';
require __DIR__ . '/../UPLOAD/lib/core/flags_lib.php';
require __DIR__ . '/../UPLOAD/lib/core/site_options_lib.php';
require __DIR__ . '/../UPLOAD/lib/members/moderation_lib.php';
require __DIR__ . '/../UPLOAD/lib/core/markdown_lib.php';
require __DIR__ . '/../UPLOAD/lib/listings/house_rules.php';
require __DIR__ . '/../UPLOAD/lib/core/health_lib.php';
require __DIR__ . '/../UPLOAD/lib/community/meetup_lib.php';
require __DIR__ . '/../UPLOAD/lib/listings/saved_search_lib.php';
require __DIR__ . '/../UPLOAD/lib/listings/size_lib.php';
require __DIR__ . '/../UPLOAD/lib/listings/discovery_lib.php';
require __DIR__ . '/../UPLOAD/lib/listings/offer_lib.php';
require __DIR__ . '/../UPLOAD/lib/listings/book_lib.php';
require __DIR__ . '/../UPLOAD/lib/notify/push_lib.php';
require __DIR__ . '/../UPLOAD/lib/notify/notification_lib.php';
require __DIR__ . '/../UPLOAD/lib/core/image_meta_lib.php';
require __DIR__ . '/../UPLOAD/lib/members/twofa_lib.php';
require __DIR__ . '/../UPLOAD/lib/notify/mail_lib.php';
require __DIR__ . '/../UPLOAD/lib/members/webauthn_lib.php';
require __DIR__ . '/../UPLOAD/lib/core/updates_lib.php';
require __DIR__ . '/../UPLOAD/lib/members/device_lib.php';
require __DIR__ . '/../UPLOAD/lib/community/message_photo_lib.php';
require __DIR__ . '/../UPLOAD/lib/community/chat_lib.php';
require __DIR__ . '/../UPLOAD/lib/members/discord_lib.php';
require __DIR__ . '/../UPLOAD/lib/members/wallet_lib.php';
require __DIR__ . '/../UPLOAD/lib/core/places_lib.php';
require __DIR__ . '/../UPLOAD/lib/members/trust_lib.php';
require __DIR__ . '/../UPLOAD/lib/members/badges_lib.php';
require __DIR__ . '/../UPLOAD/lib/demo/demo_lib.php';
require __DIR__ . '/../UPLOAD/lib/community/organisation_lib.php';
require __DIR__ . '/../UPLOAD/lib/community/dropoff_lib.php';
require __DIR__ . '/../UPLOAD/lib/community/timeswap_lib.php';
require __DIR__ . '/../UPLOAD/lib/community/impact_lib.php';
require __DIR__ . '/../UPLOAD/lib/listings/insights_lib.php';
require __DIR__ . '/../UPLOAD/lib/core/jobs_lib.php';
require __DIR__ . '/../UPLOAD/lib/core/admin_digest_lib.php';
require_once __DIR__ . '/../UPLOAD/lib/core/audit_lib.php';
require __DIR__ . '/../UPLOAD/lib/listings/measure_lib.php';
require __DIR__ . '/../UPLOAD/lib/listings/swap_match_lib.php';
require __DIR__ . '/../UPLOAD/lib/notify/quiet_lib.php';
require __DIR__ . '/../UPLOAD/lib/core/prelaunch_lib.php';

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
$assert(str_contains($sizeProfileSql, 'l.category IN (?, ?)') && str_contains($sizeProfileSql, 'l.size REGEXP ?'), 'size matches are scoped to matching categories and exact size tokens');
$assert($sizeProfileParams === [
    'clothing', 'accessories', '(^|[^[:alnum:].])(UK 14|US 10|M)([^[:alnum:].]|$)',
    'shoes', '(^|[^[:alnum:].])(EU 42)([^[:alnum:].]|$)',
], 'size profile terms are parameterized in SQL order, clothing sizes also cover accessories, and UK sizes bring their equivalents');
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
$assert(app_update_parse_manifest(json_encode(['version' => 'v1.2.0', 'files' => ['admin.php' => $hash, 'lib/core/db.php' => $hash]])) !== null, 'a well-formed release manifest is accepted');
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

/* Muted words and categories. */
$assert(parse_muted_words("Binder, binder\n  Faux   Fur ;x;" . str_repeat('y', 41)) === ['binder', 'faux fur'],
    'muted words are trimmed, lower-cased, de-duplicated, and too-short or too-long words dropped');
$assert(count(parse_muted_words(implode(',', array_map(static fn (int $i): string => 'word' . $i, range(1, 80))))) === MUTED_WORDS_MAX,
    'members can mute at most MUTED_WORDS_MAX words');
$muter = ['muted_words' => "bra\n(tag)", 'muted_categories' => 'gear/packers,books,not a/category!'];
$assert(muted_categories($muter) === ['gear/packers', 'books'], 'stored muted categories must look like category slugs');
[$muteSql, $muteParams] = muted_listing_filter($muter);
$assert(str_contains($muteSql, 'NOT (CONCAT_WS') && str_contains($muteSql, 'l.category NOT IN (?)')
    && str_contains($muteSql, "CONCAT(l.category, '/', l.subcategory) NOT IN (?)"), 'muted filter covers words, whole categories and subcategories');
$assert($muteParams === ['(^|[^[:alnum:]])(bra|\\(tag\\))', 'books', 'gear/packers'], 'muted words are regex-escaped and bound as parameters');
$assert(muted_listing_filter(null) === ['', []] && muted_listing_filter(['muted_words' => '', 'muted_categories' => '']) === ['', []],
    'nothing muted means no filter');
$assert(listing_is_muted(['title' => 'Padded bra', 'description' => '', 'category' => 'clothing', 'subcategory' => 'tops'], $muter),
    'a muted word in the title hides the listing');
$assert(listing_is_muted(['title' => 'Bras, two pack', 'description' => '', 'category' => 'clothing', 'subcategory' => 'tops'], $muter),
    'a muted word also hides longer words starting with it');
$assert(!listing_is_muted(['title' => 'Zebra print scarf', 'description' => '', 'category' => 'clothing', 'subcategory' => 'tops'], $muter),
    'a muted word does not hide words that merely contain it');
$assert(listing_is_muted(['title' => 'Novel', 'description' => '', 'category' => 'books', 'subcategory' => 'fiction'], $muter),
    'a whole muted category hides its listings');
$assert(listing_is_muted(['title' => 'Soft', 'description' => '', 'category' => 'gear', 'subcategory' => 'packers'], $muter),
    'a muted subcategory hides its listings');
$assert(!listing_is_muted(['title' => 'Binder', 'description' => '', 'category' => 'gear', 'subcategory' => 'binders'], $muter),
    'other subcategories in a partly muted category still show');
$assert(listing_is_muted(['title' => 'Top', 'description' => '', 'category' => 'clothing', 'subcategory' => 'tops',
    'details' => json_encode(['brand' => 'Bravissimo'])], $muter), 'muted words are found in category details too');
$cats = ['gear' => ['subs' => ['binders' => [], 'packers' => []]], 'books' => ['subs' => ['fiction' => []]]];
$assert(normalize_muted_categories(['gear/packers', 'books', 'books/fiction', 'gear/nope', 'nope', ['x']], $cats) === ['books', 'gear/packers'],
    'muting a whole category drops its subcategories, and unknown choices are ignored');
[$digestSql, $digestParams] = saved_search_query(['cat' => '', 'sub' => '', 'kind' => '', 'q' => '', 'area' => '', 'meetup' => 0], 7, null, $muter);
$assert(str_contains($digestSql, 'u.listings_paused_at IS NULL') && str_contains($digestSql, 'NOT (CONCAT_WS')
    && array_slice($digestParams, -3) === $muteParams, 'saved-search digests leave out paused members and the member\'s mutes');

/* Pausing listings. */
$listingRow = ['status' => 'active', 'owner_id' => 5, 'owner_banned' => 0];
$assert(listing_visible_to($listingRow + ['owner_paused' => null], ['id' => 9, 'is_admin' => 0, 'is_moderator' => 0, 'approval' => 'approved'], false),
    'live listings are visible to other members');
$assert(!listing_visible_to($listingRow + ['owner_paused' => '2026-01-01 00:00:00'], ['id' => 9, 'is_admin' => 0, 'is_moderator' => 0, 'approval' => 'approved'], false),
    'a paused member\'s listings are hidden from other members');
$assert(listing_visible_to($listingRow + ['owner_paused' => '2026-01-01 00:00:00'], ['id' => 5, 'is_admin' => 0, 'is_moderator' => 0, 'approval' => 'approved'], false),
    'a paused member can still see their own listings');

/* Announcement links. */
$assert(clean_announcement_link('') === '' && clean_announcement_link('meetups') === 'meetups'
    && clean_announcement_link('/listing?id=3#top') === 'listing?id=3#top', 'announcement links can be pages on this site');
$assert(clean_announcement_link('https://example.org/news') === 'https://example.org/news', 'announcement links can be https addresses');
foreach (['javascript:alert(1)', 'http://example.org', '//evil.example', 'data:text/html,hi', 'https://exa mple.org', 'page"onmouseover=x'] as $badLink) {
    $assert(clean_announcement_link($badLink) === null, 'unsafe announcement link refused: ' . $badLink);
}

/* Community stats months. */
$assert(stats_months(3, strtotime('2026-03-31 12:00:00 UTC')) === ['2026-01', '2026-02', '2026-03'],
    'stats months are whole calendar months, even from the 31st');

/* Accessible form errors. */
$errorHtml = field_error(['title' => 'Give your listing a title.'], 'title');
$assert((bool) preg_match('/^<p class="field-error" id="error-title-\d+">/', $errorHtml), 'field errors get an id so fields can point to them');
$assert(str_contains($errorHtml, '<span class="sr-only">Error: </span>'), 'field errors say "Error" to screen readers');
$assert(field_error(['title' => 'x'], 'title') !== $errorHtml && field_error([], 'title') === '', 'each field error id is unique, and no error means no markup');
$assert(str_contains(field_error(['a"b' => '<b>'], 'a"b'), 'id="error-a-b-') && str_contains(field_error(['k' => '<b>'], 'k'), '&lt;b&gt;'),
    'field error ids and messages are made safe');

/* Conversation archive. */
$now = strtotime('2026-06-30 12:00:00 UTC');
$thread = ['created_at' => '2026-06-01 10:00:00', 'status' => 'active', 'state_archived' => null, 'state_at' => null];
$assert(!conversation_is_archived($thread, 0, $now), 'conversations start in the inbox');
$assert(conversation_is_archived(['state_archived' => 1, 'state_at' => '2026-06-02 09:00:00'] + $thread, 0, $now), 'a member can archive a conversation');
$assert(!conversation_is_archived(['state_archived' => 1, 'state_at' => '2026-05-31 09:00:00'] + $thread, 0, $now),
    'a newer message brings an archived conversation back to the inbox');
$assert(conversation_is_archived(['status' => 'done'] + $thread, 14, $now), 'conversations about sold items are archived automatically after the set days');
$assert(!conversation_is_archived(['status' => 'done'] + $thread, 60, $now), 'but not before the set days have passed');
$assert(!conversation_is_archived(['status' => 'active'] + $thread, 14, $now), 'conversations about live items are never archived automatically');
$assert(!conversation_is_archived(['status' => 'removed', 'state_archived' => 0, 'state_at' => '2026-06-02 09:00:00'] + $thread, 14, $now),
    'moving a conversation back to the inbox stops it being archived automatically');

/* Quick replies. */
$assert(quick_reply_text('available', true) !== '' && quick_reply_text('available', false) === '', 'sellers and buyers have their own quick replies');
$assert(quick_reply_text('nope', true) === '' && !isset(quick_replies(false, true)['cant']), 'unknown keys give nothing, and first messages get opening replies only');
$assert(!str_contains(render_quick_replies(true), '<script') && str_contains(render_quick_replies(true), 'formnovalidate'),
    'quick reply buttons work without JavaScript even when the message box is required');

/* Meet-up check-ins. */
$plan = ['proposer_id' => 1, 'recipient_id' => 2, 'status' => 'accepted', 'starts_at' => '2026-06-30 10:00:00',
    'proposer_checkin' => null, 'recipient_checkin' => null];
$assert(checkin_due($plan, 1, $now) && checkin_due($plan, 2, $now), 'both members are asked how the meet-up went');
$assert(!checkin_due($plan, 3, $now), 'nobody else is asked');
$assert(!checkin_due($plan, 1, strtotime('2026-06-30 10:30:00 UTC')), 'nobody is asked until an hour after the meet-up');
$assert(!checkin_due(['proposer_checkin' => 'ok'] + $plan, 1, $now) && checkin_due(['proposer_checkin' => 'ok'] + $plan, 2, $now),
    'answering only stops your own question');
$assert(!checkin_due(['status' => 'cancelled'] + $plan, 1, $now) && !checkin_due(['status' => 'pending'] + $plan, 1, $now),
    'cancelled or unconfirmed plans have no check-in');
$assert(!checkin_due($plan, 1, strtotime('2026-07-30 10:00:00 UTC')), 'old meet-ups stop asking after the check-in window');
$assert(checkin_column($plan, 2) === 'recipient_checkin' && checkin_column($plan, 9) === null, 'check-in answers go in the member\'s own column');

/* Muted words on the wanted board. */
[$wantedSql, $wantedParams] = muted_wanted_filter($muter);
$assert(str_contains($wantedSql, "CONCAT_WS(' ', w.title, w.description, w.size)") && str_contains($wantedSql, 'w.category NOT IN (?)')
    && !str_contains($wantedSql, 'l.'), 'the wanted board has its own muted filter');
$assert($wantedParams === $muteParams, 'the wanted board uses the same muted words and categories');
$assert(muted_listing_filter($muter) === [$muteSql, $muteParams], 'the listing muted filter is unchanged');
$assert(listing_is_muted(['title' => 'Wanted: padded bra', 'description' => '', 'size' => '', 'category' => 'clothing', 'subcategory' => ''], $muter),
    'muted words hide wanted posts too');

/* Push alert choices. */
$assert(push_category_for_tag('message-3-4') === 'messages' && push_category_for_tag('checkin-9') === 'checkins'
    && push_category_for_tag('listing-reminder-2') === 'listings' && push_category_for_tag('weekly-listing-digest') === 'digest'
    && push_category_for_tag('wanted-5') === 'wanted' && push_category_for_tag('announcement-1') === 'announcements',
    'every kind of push alert has a category members can turn off');
$assert(push_category_for_tag('account-warning') === null && push_category_for_tag('account-report-7') === null
    && push_category_for_tag('account-approved') === null, 'account and safety notices always come through');
$assert(push_muted_categories('digest,nonsense,messages') === ['messages', 'digest'] && push_muted_categories('') === [],
    'stored push choices only keep real categories');

/* Photo order. */
$photosIn = [['id' => 1], ['id' => 2], ['id' => 3]];
$ids = static fn (array $photos): array => array_column($photos, 'id');
$assert($ids(order_kept_photos($photosIn, [3, 1, 2])) === [3, 1, 2], 'photos are saved in the chosen order');
$assert($ids(order_kept_photos($photosIn, [2])) === [2, 1, 3], 'photos missing from the order keep their place after the ordered ones');
$assert($ids(order_kept_photos($photosIn, [1, 2, 3], '3:up')) === [1, 3, 2] && $ids(order_kept_photos($photosIn, [1, 2, 3], '1:down')) === [2, 1, 3],
    'the no-JavaScript arrows move one photo');
$assert($ids(order_kept_photos($photosIn, [1, 2, 3], '1:up')) === [1, 2, 3] && $ids(order_kept_photos($photosIn, [1, 2, 3], '9:down')) === [1, 2, 3]
    && $ids(order_kept_photos($photosIn, [1, 2, 3], '2:sideways')) === [1, 2, 3], 'moves past the ends or for unknown photos change nothing');

/* What reporters are told, and returning-member hints. */
$assert(report_outcome_text('reviewed') !== report_outcome_text('dismissed'), 'reporters hear whether action was needed');
$assert(distinctive_email_domain('Sam@Gmail.com') === '' && distinctive_email_domain('kit@smallcharity.org.uk') === 'smallcharity.org.uk'
    && distinctive_email_domain('no-at-sign') === '', 'only unusual email domains count as a hint');

/* Smaller photos and cacheable avatars. */
$photoName = str_repeat('ab', 16) . '.jpg';
$assert(photo_thumb_url($photoName) === 'photo?file=' . $photoName . '&size=small', 'cards and thumbnails ask for the small copy of a photo');
$assert(photo_thumb_url('demo-boots.svg') === 'images/demo/demo-boots.svg' && photo_thumb_url(null) === null,
    'demo pictures and missing photos are unchanged');
$assert(profile_photo_url(3, 'demo-avatar-alex.svg') === 'images/demo/demo-avatar-alex.svg'
    && is_file(dirname(__DIR__) . '/UPLOAD' . '/images/demo/demo-avatar-alex.svg'), 'demo members use the built-in avatar illustrations');
$assert(profile_photo_url(7, $photoName) === 'profile-photo?id=7&v=abababab&size=small'
    && profile_photo_url(7, 'cdcdcdcd' . substr($photoName, 8), false) === 'profile-photo?id=7&v=cdcdcdcd',
    'profile photo links change when the photo changes, so they can be cached');

/* Release notes (Markdown). */
$notes = render_markdown("A release.\n\n### Before you upgrade\n- **Sodium** is needed.\n- Sign-in limits:\n  - IPv6 per `/64`\n- Done\n\nSee [GitHub](https://github.com/x/y).");
$assert(str_contains($notes, '<p>A release.</p>') && str_contains($notes, '<h4>Before you upgrade</h4>'), 'release notes get paragraphs and headings');
$assert(str_contains($notes, '<li><strong>Sodium</strong> is needed.</li>') && str_contains($notes, '<li>Sign-in limits:<ul><li>IPv6 per <code>/64</code></li></ul></li><li>Done</li>'),
    'release notes get bold text, code and nested lists');
$assert(str_contains($notes, '<a href="https://github.com/x/y" target="_blank" rel="noopener noreferrer">GitHub</a>'), 'release notes link to https addresses');
$unsafe = render_markdown("<script>alert(1)</script> [x](javascript:alert(1)) **<b>hi</b>**");
$assert(!str_contains($unsafe, '<script') && !str_contains($unsafe, '<b>') && !str_contains($unsafe, 'href="javascript')
    && str_contains($unsafe, '&lt;script&gt;'), 'HTML and script links in release notes are shown as text, never run');
$assert(render_markdown("`**not bold**`") === '<p><code>**not bold**</code></p>', 'nothing inside code is formatted');

/* Full-text search. */
[$ftSql, $ftParams] = listing_search_clause('Black ankle boots, UK 9', true);
$assert(str_contains($ftSql, 'MATCH(l.title, l.description, l.size, l.swap_for, l.details) AGAINST (? IN BOOLEAN MODE)'),
    'search uses the full-text index when it exists');
$assert($ftParams === ['+black* +ankle* +boots*', '%uk%', '%9%'], 'longer words must all match (as word starts); short words are matched as text');
[, $ftParams] = listing_search_clause('the "bag" +-<>()~*@ with', true);
$assert($ftParams === ['+bag*'], 'full-text operators typed into search are removed, and common words ignored');
[$likeSql, $likeParams] = listing_search_clause('UK 9', true);
$assert(str_contains($likeSql, 'l.title LIKE ?') && $likeParams[0] === '%UK 9%', 'a search of only short words falls back to text matching');
[$likeSql] = listing_search_clause('boots', false);
$assert(!str_contains($likeSql, 'MATCH('), 'without the full-text index, search works as before');

/* Photo sizes. */
$assert(photo_medium_url($photoName) === 'photo?file=' . $photoName . '&size=medium', 'the listing page shows a medium-size photo');
$assert(photo_srcset($photoName) === 'photo?file=' . $photoName . '&size=medium 1024w, photo?file=' . $photoName . ' 1600w'
    && photo_srcset('demo-boots.svg') === '', 'sharp screens can still get the full-size photo');

/* Word lists. */
$assert(in_array('syringe', banned_terms(), true) && review_terms() === [], 'without admin changes, the built-in blocked words apply and nothing is held for review');
$assert(parse_word_list("Fake Brand\n  fake   brand ,Replica\n\n") === ['fake brand', 'replica'], 'word lists are trimmed, lower-cased and de-duplicated');
$assert(find_terms_in('A REPLICA bag', ['replica', 'rep']) === ['replica'] && find_terms_in('Representing', ['rep']) === [],
    'word list matches are whole words, ignoring capitals');
$assert(find_banned_terms('Selling my old syringes') === ['syringes'], 'blocked words still stop listings');

/* Site health. */
$assert(ini_bytes('8M') === 8388608 && ini_bytes('2G') === 2147483648 && ini_bytes('512K') === 524288 && ini_bytes('100') === 100,
    'PHP size settings are read correctly');

/* Files older updaters require. A site updates using the updater from the version it
   already has, and v1.0.0 and v1.1.0 refuse any release missing one of these paths. */
foreach (['admin.php', 'bootstrap.php', 'database/schema.sql', 'lib/updates_lib.php'] as $legacyRequired) {
    $assert(is_file(dirname(__DIR__) . '/UPLOAD' . '/' . $legacyRequired), "older updaters need {$legacyRequired} in every release, so it must not be moved or deleted");
}
foreach (['admin.php', 'bootstrap.php', 'database/schema.sql', 'lib/core/updates_lib.php'] as $currentRequired) {
    $assert(is_file(dirname(__DIR__) . '/UPLOAD' . '/' . $currentRequired), "the current updater needs {$currentRequired} in every release");
}

/* Result names in SQL mustn't be table names: the demo renames every table name in a query
   (FROM messages -> FROM demo_messages), aliases included, so code reading the result breaks. */
preg_match_all('/CREATE TABLE IF NOT EXISTS\s+(\w+)/', (string) file_get_contents(dirname(__DIR__) . '/UPLOAD' . '/database/schema.sql'), $schemaTables);
$tableAlternation = implode('|', $schemaTables[1]);
$clashes = [];
foreach (array_merge(glob(dirname(__DIR__) . '/UPLOAD' . '/*.php'), glob(dirname(__DIR__) . '/UPLOAD' . '/lib/*/*.php'), glob(dirname(__DIR__) . '/UPLOAD' . '/tools/*.php')) as $codeFile) {
    foreach (file($codeFile) as $lineNumber => $codeLine) {
        // "AS name" right after a closing bracket or a column, but not "FROM table AS t" / "JOIN table AS t".
        // SQL here is always written with a capital AS, so English like "as listings grow" doesn't count.
        if (preg_match('/[)\w]\s+AS\s+(' . $tableAlternation . ')\b/', $codeLine)
            && !preg_match('/(FROM|JOIN)\s+\w+\s+AS\s+(' . $tableAlternation . ')\b/', $codeLine)) {
            $clashes[] = basename($codeFile) . ':' . ($lineNumber + 1);
        }
    }
}
$assert($clashes === [], 'SQL result names must not be table names (they break in the demo): ' . implode(', ', $clashes));

/* Signed-in devices: a rough label from the browser string, never the string itself. */
$assert(device_label('Mozilla/5.0 (Android 14; Mobile; rv:133.0) Gecko/133.0 Firefox/133.0') === 'Firefox on Android', 'Firefox on Android is recognised');
$assert(device_label('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1') === 'Safari on iPhone', 'Safari on iPhone is recognised');
$assert(device_label('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0') === 'Edge on Windows', 'Edge is not mistaken for Chrome');
$assert(device_label('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36') === 'Chrome on Mac', 'Chrome is not mistaken for Safari');
$assert(device_label('Mozilla/5.0 (Linux; Android 14; SM-S911B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/26.0 Chrome/122.0.0.0 Mobile Safari/537.36') === 'Samsung Internet on Android', 'Samsung Internet is recognised');
$assert(device_label('') === 'Unknown browser' && device_label('curl/8.0') === 'Unknown browser', 'unrecognised browsers get a plain label');
$assert(device_idle_seconds() >= 1440 + 3600, 'devices stay listed for at least the default PHP session lifetime plus a margin');

/* Photos in messages. */
$assert(message_preview_text('') === '📷 Photo' && message_preview_text('Hello') === 'Hello', 'a photo-only message previews as "Photo"');

/* Community chat: only real Discord webhooks and Matrix room IDs are accepted. */
$assert(chat_discord_url_valid('https://discord.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz_ABCDEF-123'), 'a Discord webhook address is accepted');
$assert(!chat_discord_url_valid('https://discord.com.evil.example/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz')
    && !chat_discord_url_valid('http://discord.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz')
    && !chat_discord_url_valid('https://example.org/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz'), 'other addresses are not accepted as Discord webhooks');
$assert(chat_matrix_homeserver_valid('https://matrix.org') && chat_matrix_homeserver_valid('https://matrix.example.org:8448')
    && !chat_matrix_homeserver_valid('http://matrix.org') && !chat_matrix_homeserver_valid('https://matrix.org/path'), 'Matrix servers must be bare https addresses');
$assert(chat_matrix_room_valid('!AbCdEf123:matrix.org') && !chat_matrix_room_valid('#room:matrix.org') && !chat_matrix_room_valid('!nope'), 'Matrix rooms must be room IDs');

/* Discord verification: role IDs are read from a pasted list, and any one required role is enough. */
$assert(discord_parse_ids("123456789012345678, 234567890123456789\n123456789012345678 junk 42") === ['123456789012345678', '234567890123456789'],
    'Discord role IDs are read from a pasted list, without duplicates or short numbers');
$assert(discord_id_valid('123456789012345678') && !discord_id_valid('12345') && !discord_id_valid('12345678901234567x'), 'Discord IDs are long numbers');
$assert(discord_non_ids("123456789012345678, <@&234567890123456789>\n") === [] && discord_non_ids('@Verified, 123456789012345678') === ['@Verified']
    && discord_parse_ids('<@&234567890123456789>') === ['234567890123456789'],
    'role names in the Role IDs box are reported (not silently dropped); copied role mentions count as IDs');
$assert(discord_invite_url('https://discord.gg/AbC-12') === 'https://discord.gg/AbC-12' && discord_invite_url('discord.gg/AbC12/') === 'https://discord.gg/AbC12'
    && discord_invite_url('https://discord.com/invite/AbC12?event=1') === 'https://discord.gg/AbC12' && discord_invite_url('www.discord.gg/AbC12') === 'https://discord.gg/AbC12'
    && discord_invite_url('AbC12') === 'https://discord.gg/AbC12' && discord_invite_url('') === ''
    && discord_invite_url('https://evil.example/discord.gg/x') === null && discord_invite_url('https://discord.gg.evil.example/x') === null,
    'Discord invite links are accepted however they were pasted, and nothing else is');
$assert(discord_roles_match(['111111111111111111', '222222222222222222'], ['222222222222222222'])
    && !discord_roles_match(['111111111111111111'], ['222222222222222222']) && !discord_roles_match([], ['222222222222222222']),
    'any one required Discord role is enough, and no roles is not');

/* Place suggestions for area boxes (database/places.tsv, built by tools/build-places.php). */
$assert(is_file(places_file()) && str_starts_with((string) file_get_contents(places_file(), false, null, 0, 40), '# Place names from GeoNames'),
    'the place list ships with the site and credits GeoNames');
$assert((place_search('glouc')[0] ?? '') === 'Gloucester', 'typing the start of a town suggests it');
$assert((place_search('LONDON')[0] ?? '') === 'London', 'place search ignores capital letters');
$assert(in_array('Newcastle upon Tyne', place_search('tyne', 50), true), 'a later word in a place name matches too');
$assert(place_search('g') === [] && place_search('zzqxv') === [], 'one letter, or nonsense, suggests nothing');
$assert(count(place_search('new')) === PLACE_SEARCH_LIMIT, 'searches return a handful of suggestions, not the whole list');

/* Area privacy: rounding a listing's area to its town. */
foreach ([
    'Kingsholm, Gloucester' => 'Gloucester',   // a town named in the area
    'Kingsholm' => 'Gloucester',               // a neighbourhood, found in its town
    'Gloucester city centre' => 'Gloucester',  // words that aren't part of a name are ignored
    'Didsbury' => 'Manchester',                // a big neighbourhood goes to its city
    'Painswick' => 'Stroud',                   // a village close to a town
    'Winchcombe' => 'near Cheltenham',         // a village further out
    'North Shields' => 'North Shields',        // "North" is part of this name
    'Tewkesbury' => 'Tewkesbury',              // a town keeps its own name
    'Clifton, Bristol' => 'Bristol',
] as $typed => $shown) {
    $assert(place_round_to_town($typed) === $shown, "the area “{$typed}” is shown as “{$shown}”");
}
$assert(place_round_to_town('Clifton') === null && place_round_to_town('Nowhereville') === null && place_round_to_town(' , ') === null,
    'an ambiguous or unknown area is not guessed (the member is asked to add their town)');

/* Saved searches in my sizes, with instant alerts. */
$sizesSearch = ['my_sizes' => 1] + saved_search_defaults();
$assert(saved_search_name($sizesSearch) === 'In my sizes', 'a sizes search is named "In my sizes"');
$assert(str_contains(saved_search_url($sizesSearch), 'might_fit=1') && !str_contains(saved_search_url($sizesSearch), 'my_sizes'),
    'a sizes search opens Browse with "Might fit me" on');
$assert(push_category_for_tag('search-3-9') === 'searches', 'instant saved-search alerts have their own push category');
$assert(in_array('saved_search', MEMBER_NOTIFICATION_TYPES, true), 'instant saved-search alerts are a notification type');

/* Browse filter lists: filled from listings, each counted against the other filters. */
$facetRows = [
    ['kind' => 'sell', 'item_condition' => 'good', 'size' => 'UK 14, M', 'details' => '{"brand":"Nike","colour":"Black"}', 'show_area' => 1, 'area_shown' => 'Bristol', 'm_colour' => 1],
    ['kind' => 'swap', 'item_condition' => 'new', 'size' => 'M', 'details' => '{"brand":"nike","colour":"Navy"}', 'show_area' => 0, 'area_shown' => 'Leeds', 'm_colour' => 0],
    ['kind' => 'free', 'item_condition' => null, 'size' => '', 'details' => '{"brand":"Adidas","colour":"black"}', 'show_area' => 1, 'area_shown' => 'Bristol', 'm_colour' => 1],
    ['kind' => 'sell', 'item_condition' => 'good', 'size' => '', 'details' => 'not json', 'show_area' => 1, 'area_shown' => '', 'm_colour' => 1],
];
$facetLists = browse_facet_counts($facetRows, ['colour']);
$facetFlat = static fn (array $list): array => array_column($list, 'count', 'label');
$assert($facetFlat($facetLists['colour']) === ['Black' => 2, 'Navy' => 1],
    'a filter\'s own list ignores that filter and groups values ignoring case');
$assert($facetFlat($facetLists['brand']) === ['Adidas' => 1, 'Nike' => 1],
    'other lists only count listings the active filters leave');
$assert($facetFlat($facetLists['size']) === ['M' => 1, 'UK 14' => 1], 'sizes listed together are counted separately');
$assert($facetFlat($facetLists['area']) === ['Bristol' => 2], 'only areas listers chose to show are listed');
$assert(browse_facet_count_map($facetLists['condition']) === ['good' => 2] && browse_facet_count_map($facetLists['kind'])['free'] === 1,
    'condition and type options carry their counts; empty conditions are skipped');
$assert(browse_facet_counts([], [])['brand'] === [], 'with no listings every list is empty');

/* Saved searches as chips: each filter its own chip, and any one can be taken off. */
$chipSearch = ['brand' => 'Nike', 'colour' => 'Black', 'area' => 'Bristol', 'my_sizes' => 1] + saved_search_defaults();
$chipKeys = array_column(saved_search_chips($chipSearch), 'key');
$assert($chipKeys === ['area', 'my_sizes', 'brand', 'colour'], 'a saved search lists each of its filters as a chip');
$assert(saved_search_name($chipSearch) === implode(' · ', array_column(saved_search_chips($chipSearch), 'label')),
    'a saved search is named after its chips');
$withoutPrice = saved_search_without(['price_max' => 2000] + $chipSearch, 'price'); // (money() needs the site config, so no price chip here)
$assert($withoutPrice['price_max'] === 0 && $withoutPrice['brand'] === 'Nike', 'taking the price chip off clears just the price');
$assert(saved_search_without($chipSearch, 'not-a-filter') === array_replace(saved_search_defaults(), $chipSearch),
    'an unknown chip changes nothing');
$assert(saved_search_without(['cat' => 'clothing', 'sub' => 'tops', 'details' => ['fit' => 'loose']] + saved_search_defaults(), 'sub')['details'] === [],
    'taking a subcategory off also clears its details');

/* Price-drop alerts, view counts and "More like this". */
$assert(is_price_drop(['kind' => 'sell', 'price_pence' => 1500], ['kind' => 'sell', 'price_pence' => 1000]), 'a cheaper price is a price drop');
$assert(!is_price_drop(['kind' => 'sell', 'price_pence' => 1000], ['kind' => 'sell', 'price_pence' => 1000])
    && !is_price_drop(['kind' => 'sell', 'price_pence' => 1000], ['kind' => 'sell', 'price_pence' => 1200])
    && !is_price_drop(['kind' => 'sell', 'price_pence' => 1000], ['kind' => 'free', 'price_pence' => null])
    && !is_price_drop(['kind' => 'swap', 'price_pence' => null], ['kind' => 'sell', 'price_pence' => 500]),
    'the same or a higher price, or a change to or from selling, is not a price drop');
$assert(is_robot_user_agent('Mozilla/5.0 (compatible; Googlebot/2.1)') && is_robot_user_agent('')
    && !is_robot_user_agent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile Safari/604.1'),
    'robots aren\'t counted as views; phones are');
$assert(listing_brand(['details' => '{"colour":"Red","brand_model":"Dr Martens 1460"}']) === 'Dr Martens 1460'
    && listing_brand(['details' => 'not json']) === '' && listing_brand([]) === '',
    'a listing\'s brand comes from its first brand-like detail');
$savedServer = $_SERVER;
$_SERVER['HTTP_HOST'] = 'swap.example';
$_SERVER['SCRIPT_NAME'] = '/listing.php';
$assert(browse_return_url('https://swap.example/?cat=clothing&page=2') === './?cat=clothing&page=2'
    && browse_return_url('https://swap.example/index.php') === './'
    && browse_return_url('https://evil.example/?cat=clothing') === ''
    && browse_return_url('https://swap.example/messages?listing=1') === ''
    && browse_return_url('') === '',
    '"Back to results" only ever links to this site\'s own Browse page');
$_SERVER['SCRIPT_NAME'] = '/swap/listing.php';
$assert(browse_return_url('https://swap.example/swap/?q=boots') === './?q=boots' && browse_return_url('https://swap.example/?q=boots') === '',
    '"Back to results" works when the site is in a folder');
$_SERVER = $savedServer;
$assert(parse_away_until('2026-12-20', '2026-12-07') === '2026-12-20' && parse_away_until('', '2026-12-07') === null
    && parse_away_until('2026-12-07', '2026-12-07') === null && parse_away_until('2026-12-01', '2026-12-07') === null
    && parse_away_until('2028-01-01', '2026-12-07') === null && parse_away_until('2026-02-30', '2026-01-07') === null
    && parse_away_until('20/12/2026', '2026-12-07') === null,
    'a Take a break return date must be a real date from tomorrow to a year away');
$assert(away_until_label(['listings_paused_at' => '2026-12-01 10:00:00', 'away_until' => '2026-12-20']) === 'Back on Sunday 20 December'
    && away_until_label(['listings_paused_at' => null, 'away_until' => '2026-12-20']) === ''
    && away_until_label(['listings_paused_at' => '2026-12-01 10:00:00', 'away_until' => null]) === '',
    '"Back on …" shows only while a member is on a break with a return date');
$ics = ics_calendar('plan-1@test', 'Meet Sam: boots, size 7; black', 'Library steps', str_repeat('A long safety note. ', 10),
    new DateTimeImmutable('2026-12-20 15:00:00', new DateTimeZone('Europe/London')), new DateTimeImmutable('2026-12-20 16:00:00', new DateTimeZone('Europe/London')));
$icsLines = explode("\r\n", rtrim($ics, "\r\n"));
$assert(str_starts_with($ics, "BEGIN:VCALENDAR\r\n") && str_contains($ics, 'SUMMARY:Meet Sam: boots\\, size 7\\; black')
    && str_contains($ics, 'DTSTART:20261220T150000Z') && max(array_map('strlen', $icsLines)) <= 75,
    'calendar files escape text, fold long lines and give times in UTC');
$replyRows = [ // member 1's messages, by conversation then time
    ['listing_id' => 7, 'sender_id' => 2, 'recipient_id' => 1, 'created_at' => '2026-12-01 10:00:00'],
    ['listing_id' => 7, 'sender_id' => 2, 'recipient_id' => 1, 'created_at' => '2026-12-01 10:30:00'], // a second one in a row
    ['listing_id' => 7, 'sender_id' => 1, 'recipient_id' => 2, 'created_at' => '2026-12-01 12:00:00'], // 2 hours after the first
    ['listing_id' => 7, 'sender_id' => 2, 'recipient_id' => 1, 'created_at' => '2026-12-01 13:00:00'],
    ['listing_id' => 7, 'sender_id' => 1, 'recipient_id' => 2, 'created_at' => '2026-12-01 13:20:00'], // 20 minutes
    ['listing_id' => 8, 'sender_id' => 1, 'recipient_id' => 3, 'created_at' => '2026-12-02 09:00:00'], // they started this one
    ['listing_id' => 8, 'sender_id' => 3, 'recipient_id' => 1, 'created_at' => '2026-12-02 09:05:00'],
    ['listing_id' => 9, 'sender_id' => 4, 'recipient_id' => 1, 'created_at' => '2026-12-03 09:00:00'],
    ['listing_id' => 9, 'sender_id' => 1, 'recipient_id' => 4, 'created_at' => '2026-12-03 14:00:00'], // 5 hours
];
$assert(reply_delays($replyRows, 1) === [7200, 1200, 18000], 'reply times count from the first unanswered message in each conversation');
$assert(reply_time_band([7200, 1200, 18000]) === 'Usually replies within a few hours' && reply_time_band([600, 900]) === ''
    && reply_time_band([60, 120, 300]) === 'Usually replies within an hour' && reply_time_band([400000, 500000, 600000]) === '',
    '"Usually replies within…" uses the middle reply time, needs a few replies, and says nothing for very slow repliers');
$assert(message_search_snippet('Could we meet at the library on Saturday? I can bring the size 12 jeans too.', 'size 12', 20)
        === '…ay? I can bring the <mark>size 12</mark> jeans too.'
    && message_search_snippet('<b>Hi</b>', 'hi') === '&lt;b&gt;<mark>Hi</mark>&lt;/b&gt;',
    'message search shows the matching part, highlighted and escaped');
$now = strtotime('2026-12-07 12:00:00 UTC');
$assert(can_delete_message(['sender_id' => 1, 'deleted_at' => null, 'created_at' => '2026-12-07 11:55:00'], 1, $now)
    && !can_delete_message(['sender_id' => 1, 'deleted_at' => null, 'created_at' => '2026-12-07 11:45:00'], 1, $now)
    && !can_delete_message(['sender_id' => 2, 'deleted_at' => null, 'created_at' => '2026-12-07 11:59:00'], 1, $now)
    && !can_delete_message(['sender_id' => 1, 'deleted_at' => '2026-12-07 11:58:00', 'created_at' => '2026-12-07 11:57:00'], 1, $now),
    'you can delete only your own messages, once, within ' . MESSAGE_DELETE_MINUTES . ' minutes');
$assert(read_receipts_shared(['read_receipts' => 1], ['read_receipts' => 1]) && !read_receipts_shared(['read_receipts' => 1], ['read_receipts' => 0])
    && !read_receipts_shared(['read_receipts' => 0], ['read_receipts' => 1]), '"Seen" shows only when both members switch read receipts on');
$assert(reply_quote(['id' => 4, 'sender_id' => 2, 'body' => 'Could we do Saturday?', 'deleted_at' => null], 1, 'Kit') === ['id' => 4, 'who' => 'Kit', 'text' => 'Could we do Saturday?']
    && reply_quote(['id' => 4, 'sender_id' => 1, 'body' => 'x', 'deleted_at' => '2026-12-07 11:00:00'], 1, 'Kit')['text'] === 'Message deleted'
    && str_contains(render_reply_quote(['id' => 4, 'who' => 'Kit', 'text' => '<b>hi</b>']), '&lt;b&gt;hi&lt;/b&gt;'),
    'a reply quotes the message it answers (escaped), or says it was deleted');
$assert(message_reactions_json([9 => ['heart' => [1, 2], 'check' => [3]]], 2) === [9 => ['heart' => [2, true], 'check' => [1, false]]],
    'reactions are counted, with whether you reacted');
$assert(inbox_preview(['sender_id' => 2, 'body' => '', 'deleted_at' => '2026-12-07 11:00:00'], 1) === 'Message deleted'
    && inbox_preview(['sender_id' => 1, 'body' => 'See you then', 'deleted_at' => null], 1) === 'You: See you then',
    'the inbox never shows a deleted message\'s text');
$flagCss = (string) file_get_contents(__DIR__ . '/../UPLOAD/css/style.css');
$flagsOk = isset(PRIDE_FLAGS[PRIDE_FLAG_DEFAULTS['header']], PRIDE_FLAGS[PRIDE_FLAG_DEFAULTS['footer']]);
foreach (PRIDE_FLAGS as $flagKey => [$flagName, $flagCredit, $flagColours]) {
    $flagsOk = $flagsOk && $flagName !== '' && $flagCredit !== '' && count($flagColours) >= 2
        && !array_filter($flagColours, static fn (string $c): bool => !preg_match('/^[0-9A-F]{6}$/', $c))
        && str_contains($flagCss, '.flag-' . str_replace('_', '-', $flagKey) . ' { --flag: linear-gradient(');
}
$assert($flagsOk, 'every pride flag has a name, a credit, real colours and its CSS class (regenerate the CSS when adding one)');
// Inbox order: by when the newest message was sent (not its id), pinned first, or as chosen.
$inboxSample = [
    ['display_name' => 'Riley', 'created_at' => '2026-12-09 05:00:00', 'last_id' => 90, 'unread' => 0, 'pinned_at' => null],
    ['display_name' => 'Kit', 'created_at' => '2026-12-09 10:00:00', 'last_id' => 10, 'unread' => 1, 'pinned_at' => null],
    ['display_name' => 'Jordan', 'created_at' => '2026-12-09 08:00:00', 'last_id' => 50, 'unread' => 0, 'pinned_at' => null],
    ['display_name' => 'Sam', 'created_at' => '2026-12-08 09:00:00', 'last_id' => 70, 'unread' => 0, 'pinned_at' => '2026-12-09 11:00:00'],
];
$inboxNames = static fn (array $threads): array => array_column($threads, 'display_name');
$assert($inboxNames(sort_inbox_threads($inboxSample, 'newest')) === ['Sam', 'Kit', 'Jordan', 'Riley']
    && $inboxNames(sort_inbox_threads($inboxSample, 'oldest')) === ['Sam', 'Riley', 'Jordan', 'Kit']
    && $inboxNames(sort_inbox_threads($inboxSample, 'unread')) === ['Sam', 'Kit', 'Jordan', 'Riley']
    && $inboxNames(sort_inbox_threads($inboxSample, 'name')) === ['Sam', 'Jordan', 'Kit', 'Riley']
    && $inboxNames(sort_inbox_threads($inboxSample, 'nonsense')) === ['Sam', 'Kit', 'Jordan', 'Riley'],
    'conversations sort by their newest message\'s time (pinned first), oldest, unread or name');
// Reactions: any one emoji (with skin tones, joiners, keycaps and flags), but never text.
$assert(emoji_reaction_valid('😀') && emoji_reaction_valid('❤️') && emoji_reaction_valid('👍🏽') && emoji_reaction_valid('🏳️‍🌈')
    && emoji_reaction_valid('🏳️‍⚧️') && emoji_reaction_valid('1️⃣') && emoji_reaction_valid('🇬🇧')
    && !emoji_reaction_valid('') && !emoji_reaction_valid('hi') && !emoji_reaction_valid('😀 hi') && !emoji_reaction_valid('<b>')
    && !emoji_reaction_valid('1') && !emoji_reaction_valid(str_repeat('😀', 11)),
    'a reaction must be one real emoji, not text');
$assert(normalise_reaction('heart') === '❤️' && normalise_reaction('thumbs') === '👍' && normalise_reaction(' 🎉 ') === '🎉' && normalise_reaction('lol') === '',
    'old reaction names become their emoji; anything else that isn\'t an emoji is refused');
// Discord direct messages: formatting characters show as typed, and the link is kept whole at the end.
$dmText = discord_dm_text('New offer on *Dr Martens* [UK_7]', 'Sam offered £10', 'https://swap.example/messages?listing=1&with=2');
$assert($dmText === "**New offer on \\*Dr Martens\\* \\[UK\\_7\\]**\nSam offered £10\nhttps://swap.example/messages?listing=1&with=2"
    && mb_strlen(discord_dm_text('T', str_repeat('x', 5000), 'https://swap.example/')) <= 2000,
    'Discord DMs escape formatting, keep the link, and stay under Discord\'s length limit');
// Discord and Matrix cards: rich posts that still show titles as typed, never ping anyone, and say nothing about the lister.
$chatListing = ['id' => 12, 'title' => 'Black *ankle* boots', 'kind' => 'swap', 'price_pence' => null, 'category' => 'shoes',
    'subcategory' => array_key_first(categories()['shoes']['subs']), 'size' => 'UK 7', 'item_condition' => 'like_new',
    'details' => json_encode(['brand' => 'Dr. Martens']), 'swap_for' => '', 'area' => 'Kingsholm, Gloucester', 'user_id' => 5];
$chatCard = chat_listing_card($chatListing, 'https://swap.example/listing?id=12');
$chatDiscord = chat_discord_message($chatCard, 'Swap Shop');
$chatPhoto = ['filename' => 'photo.jpg', 'type' => 'image/jpeg', 'data' => 'JPEGDATA', 'width' => 10, 'height' => 10, 'alt' => 'Boots from the side'];
$chatWithPhoto = chat_discord_message($chatCard, 'Swap Shop', $chatPhoto);
$chatJson = json_encode($chatDiscord);
$assert(($chatCard['fields']['Type'] ?? '') === 'Open to swaps' && !isset($chatCard['fields']['Price'])
    && chat_listing_card(['kind' => 'free'] + $chatListing, '')['fields']['Type'] === 'Free', 'a listing card shows its price or type');
$assert(($chatCard['fields']['Condition'] ?? '') === 'Like new' && ($chatCard['fields']['Brand'] ?? '') === 'Dr. Martens' && ($chatCard['fields']['Size'] ?? '') === 'UK 7'
    && str_ends_with($chatCard['url'], 'listing?id=12') && $chatCard['listing_id'] === 12,
    'a listing card has its condition, brand, size and link');
$assert($chatDiscord['embeds'][0]['title'] === 'Black \*ankle\* boots' && $chatDiscord['embeds'][0]['url'] === $chatCard['url']
    && $chatDiscord['allowed_mentions'] === ['parse' => []] && !isset($chatDiscord['flags']) && !isset($chatDiscord['attachments'])
    && $chatDiscord['embeds'][0]['color'] === CHAT_COLOURS['swap'] && $chatDiscord['embeds'][0]['footer'] === ['text' => 'Swap Shop'],
    'a Discord post is an embed with the title escaped and linked, and no pings');
$assert($chatDiscord['content'] === '**New listing:** Black \*ankle\* boots · Open to swaps · UK 7'
    && !isset($chatDiscord['embeds'][0]['fields'])
    && $chatDiscord['embeds'][0]['description'] === "**Open to swaps** · UK 7 · Like new · Dr. Martens\n" . discord_escape($chatCard['fields']['Category']),
    'a Discord listing post says what it is in the alert, with its details on two lines');
$chatGoodCard = chat_listing_card(['size' => '12', 'item_condition' => 'good', 'details' => ''] + $chatListing, '');
$assert(str_starts_with(chat_discord_details($chatGoodCard), "**Open to swaps** · Size 12 · Good condition\n"),
    'a size that is only a number, and a good or fair condition, say what they are');
$chatEvent = chat_discord_message(['label' => 'New event', 'title' => 'Swap day', 'url' => 'https://swap.example/meetups#event-3',
    'fields' => ['When' => 'Sat 9 Jan', 'Where' => 'The Hub'], 'description' => 'Bring a bag', 'colour' => 'event', 'listing_id' => 0], 'Swap Shop');
$assert($chatEvent['content'] === '**New event:** Swap day · Sat 9 Jan' && count($chatEvent['embeds'][0]['fields']) === 2
    && $chatEvent['embeds'][0]['description'] === 'Bring a bag',
    'a Discord event post says when it is in the alert, and keeps its fields and description');
$chatReserved = chat_discord_message($chatCard, 'Swap Shop', $chatPhoto, 'reserved');
$chatGone = chat_discord_message($chatCard, 'Swap Shop', $chatPhoto, 'gone');
$assert(str_starts_with($chatReserved['content'], '**Reserved:** Black') && str_starts_with($chatReserved['embeds'][0]['description'], "**Reserved**\n**Open to swaps**")
    && $chatReserved['embeds'][0]['color'] === CHAT_COLOURS['reserved'] && isset($chatReserved['embeds'][0]['image'], $chatReserved['embeds'][0]['url']),
    'a reserved listing\'s Discord post says so, and keeps its details, link and photo');
$assert($chatGone['content'] === '**Gone:** Black \*ankle\* boots' && $chatGone['attachments'] === []
    && !isset($chatGone['embeds'][0]['image']) && !isset($chatGone['embeds'][0]['url']) && $chatGone['allowed_mentions'] === ['parse' => []],
    'a Discord post for something gone loses its photo and link');
$assert(chat_webhook_id('https://discord.com/api/webhooks/123456789/' . str_repeat('a', 30)) === '123456789' && chat_webhook_id('https://discord.com/') === '',
    'the webhook\'s ID is read from its address');
$assert(!str_contains($chatJson, 'Kingsholm') && !str_contains(chat_card_text($chatCard), 'Kingsholm') && !str_contains(chat_matrix_html($chatCard), 'Kingsholm'),
    'chat posts never include the lister\'s area');
$assert($chatWithPhoto['embeds'][0]['image'] === ['url' => 'attachment://photo.jpg']
    && $chatWithPhoto['attachments'] === [['id' => 0, 'filename' => 'photo.jpg', 'description' => 'Boots from the side']],
    'a Discord post with the cover photo attaches it, with its description as alt text');
[$multipartType, $multipartBody] = discord_multipart($chatWithPhoto, $chatPhoto);
$assert(preg_match('/^multipart\/form-data; boundary=(ee-[a-f0-9]{32})$/', $multipartType, $boundaryMatch) === 1
    && str_contains($multipartBody, 'name="payload_json"') && str_contains($multipartBody, 'name="files[0]"; filename="photo.jpg"')
    && str_contains($multipartBody, "Content-Type: image/jpeg\r\n\r\nJPEGDATA\r\n") && str_ends_with($multipartBody, '--' . $boundaryMatch[1] . "--\r\n"),
    'a post with a picture is sent as payload_json plus one file');
$assert(chat_matrix_html(['label' => 'New event', 'title' => '<Swap & chat>', 'url' => 'https://swap.example/meetups#event-3',
        'fields' => ['Where' => 'The "Hub"'], 'description' => "Line one\nLine two", 'colour' => 'event', 'listing_id' => 0])
    === '<strong>New event:</strong> <a href="https://swap.example/meetups#event-3">&lt;Swap &amp; chat&gt;</a><br><em>Where:</em> The &quot;Hub&quot;<br>Line one<br>' . "\nLine two",
    'Matrix posts are formatted HTML with everything escaped');
$assert(chat_card_clean(json_decode(json_encode($chatCard), true)) === $chatCard
    && chat_card_clean(['title' => ['x'], 'fields' => ['Size' => ['UK 7'], 'Brand' => 'Levi\'s', 3 => 'x'], 'listing_id' => '7'])
        === ['label' => '', 'title' => '', 'url' => '', 'fields' => ['Brand' => 'Levi\'s'], 'description' => '', 'colour' => '', 'listing_id' => 7],
    'a card read back from the outbox keeps only what it should');
$assert(str_starts_with(chat_card_text($chatCard), 'New listing: Black *ankle* boots · ') && str_contains(chat_card_text($chatCard), 'Size UK 7')
    && str_ends_with(chat_card_text($chatCard), "\n" . $chatCard['url']) && mb_strlen(chat_card_text(['description' => str_repeat('x', 5000)] + $chatCard)) <= 1900,
    'the plain-text version of a card keeps the link whole at the end');
// Discord DMs: a card for the page, with the listing when there is one, and nothing in discreet mode.
$assert(discord_link_listing_id('https://swap.example/listing?id=12') === 12 && discord_link_listing_id('https://swap.example/messages?listing=7&with=2') === 7
    && discord_link_listing_id('https://swap.example/organisation-messages?id=3&listing=9&with=2') === 9 && discord_link_listing_id('https://swap.example/listing.php?id=4') === 4
    && discord_link_listing_id('https://swap.example/account?section=notifications') === 0 && discord_link_listing_id('https://swap.example/listing?id=12abc') === 0
    && discord_link_listing_id('https://swap.example/listing?id[]=12') === 0,
    'a DM finds the listing its link is about, and only from a plain listing id');
$dmPreview = ['title' => 'Black boots', 'detail' => '£12 · Reserved', 'photo' => $chatPhoto];
$dmRich = discord_dm_message('New offer', 'Sam offered £10', 'https://swap.example/messages?listing=12&with=2', $dmPreview, false, 'Swap Shop', 'messages');
$dmPlain = discord_dm_message('Account approved', 'You can now browse.', 'https://swap.example/', null, false, 'Swap Shop');
$dmDiscreet = discord_dm_message('New update', '', 'https://swap.example/messages?listing=12&with=2', $dmPreview, true, 'Swap Shop', 'messages');
$assert($dmRich['content'] === "**New offer**\nSam offered £10" && $dmRich['embeds'][0]['title'] === 'Black boots'
    && $dmRich['embeds'][0]['thumbnail'] === ['url' => 'attachment://photo.jpg'] && $dmRich['embeds'][0]['color'] === DISCORD_DM_COLOURS['messages']
    && $dmRich['attachments'][0]['filename'] === 'photo.jpg' && $dmRich['allowed_mentions'] === ['parse' => []],
    'a DM about a listing shows it in a card with a small photo');
$assert($dmPlain['embeds'][0]['title'] === 'Open on Swap Shop' && !isset($dmPlain['attachments']) && $dmPlain['embeds'][0]['color'] === DISCORD_DM_COLOURS['']
    && !isset(discord_dm_message('T', 'B', '', null, false, 'Swap Shop')['embeds']),
    'other DMs link to the page, and DMs without a link have no card');
$assert($dmDiscreet['embeds'][0]['title'] === 'Open' && !isset($dmDiscreet['attachments']) && !isset($dmDiscreet['embeds'][0]['footer'])
    && !isset($dmDiscreet['embeds'][0]['thumbnail']) && $dmDiscreet['embeds'][0]['color'] === DISCORD_DM_DISCREET_COLOUR
    && !str_contains(json_encode($dmDiscreet), 'boots') && !str_contains(json_encode($dmDiscreet), 'Swap Shop'),
    'discreet mode DMs show no listing, picture, colour or site name');
// GIFs: only GIPHY addresses built from a real-looking id and a known size, so nothing else can be fetched.
$gifRefused = static function (string $id, string $size): bool {
    try {
        gif_media_url($id, $size);
        return false;
    } catch (InvalidArgumentException) {
        return true;
    }
};
$assert(gif_media_url('xT9IgDEI1iZyb2wqo8', 'send') === 'https://media.giphy.com/media/xT9IgDEI1iZyb2wqo8/200w.gif'
    && gif_id_valid('xT9IgDEI1iZyb2wqo8') && !gif_id_valid('../../etc') && !gif_id_valid('abc/def') && !gifs_ready()
    && $gifRefused('evil.example/x', 'send') && $gifRefused('xT9IgDEI1iZyb2wqo8', 'original'),
    'GIF addresses are built only from valid ids and known sizes, and GIFs stay off without a key');
// Admin options (no database here, so every setting falls back to its default).
$assert(site_limit('new_account_days') === 3 && site_limit('message_delete_minutes') === 10 && site_limit('undo_minutes') === 10
    && feature_on('typing') && feature_on('offline_messages') && signup_mode() === 'open' && !site_paused() && default_show_last_seen(),
    'site options default to how the site has always worked');
$assert(moderator_can(['is_admin' => 1], 'see_emails') && moderator_can(['is_moderator' => 1], 'review') && moderator_can(['is_moderator' => 1], 'reports')
    && !moderator_can(['is_moderator' => 1], 'members') && !moderator_can(['is_moderator' => 1], 'see_emails')
    && !moderator_can(['is_moderator' => 0], 'review') && !moderator_can(['is_moderator' => 1, 'is_banned' => 1], 'review') && !moderator_can(null, 'review'),
    'moderators start with review and reports only; admins can do everything; members and suspended accounts nothing');
$assert(normalise_invite_code(' ab-cd 23 ') === 'ABCD23' && normalise_invite_code('---') === '', 'invite codes ignore spaces, dashes and case');
$assert(messaging_paused(['messages_paused_until' => gmdate('Y-m-d H:i:s', time() + 3600)]) && !messaging_paused(['messages_paused_until' => gmdate('Y-m-d H:i:s', time() - 60)])
    && !messaging_paused(['messages_paused_until' => null]) && listings_under_review(['review_until' => gmdate('Y-m-d H:i:s', time() + 86400)]),
    'temporary restrictions last until their date, then end by themselves');
$assert(array_keys(badge_rules(['manual' => ['welcomer', 'host', 'nonsense']])) === ['host', 'welcomer'],
    'badges given by admins show (in the fixed order); unknown ones are ignored');
$givenBadges = badge_rules(['manual' => ['lister', 'team', 'years'], 'good_swaps' => 30]);
$earnedAndGiven = badge_rules(['manual' => ['swaps'], 'good_swaps' => 30]);
$assert(array_keys($givenBadges) === ['swaps', 'lister'] && str_contains($givenBadges['lister'][1], 'site team')
    && $earnedAndGiven['swaps'][0] === 'Super swapper' && !isset(giveable_badges()['team']) && !isset(giveable_badges()['years'])
    && isset(giveable_badges()['host'], giveable_badges()['verified']) && strlen(implode(',', array_keys(giveable_badges()))) <= 255,
    'admins can give any badge but Site team and Years; one they\'ve earned anyway keeps its earned wording, and all of them fit');
$noBadges = badge_rules([]);
$someBadges = badge_rules(['good_swaps' => 30, 'meetups_kept' => 4, 'meetups_missed' => 0, 'free_given' => 5, 'years' => 3,
    'listings_total' => 10, 'listings_complete' => 7, 'photos_total' => 10, 'photos_described' => 9, 'team' => true]);
$assert($noBadges === [] && array_keys($someBadges) === ['team', 'swaps', 'shows_up', 'gifter', 'describes', 'years']
    && $someBadges['swaps'][0] === 'Super swapper' && $someBadges['years'][0] === '2 years+',
    'badges are earned from what happened, in a fixed order, with tiers (and 7 of 10 listings isn\'t "Great lister")');
$assert(!isset(badge_rules(['meetups_kept' => 5, 'meetups_missed' => 1])['shows_up']) && isset(badge_rules(['good_swaps' => 100])['swaps'])
    && badge_rules(['good_swaps' => 100])['swaps'][0] === 'Swap legend' && !isset(badge_rules(['good_swaps' => 4])['swaps']),
    'a missed meet-up stops "Shows up"; good swaps start at 5');
$assert(array_keys(visible_badges(['hidden_badges' => 'gifter,years'], $someBadges)) === ['team', 'swaps', 'shows_up', 'describes']
    && visible_badges(['hidden_badges' => 'all'], $someBadges) === [],
    'members can hide any badge, or all of them');
$assert(str_contains(render_profile_badges(['gifter' => ['Gifter', 'Has given away <5> items.']]), 'Has given away &lt;5&gt; items.')
    && render_profile_badges([]) === '', 'badge text is escaped, and no badges means no row');
$_SESSION = [];
offer_undo_removal([5, 6]);
$firstUndo = take_undo_removal();
$assert($firstUndo === [5, 6] && take_undo_removal() === [], '"Undo" is offered once, on the next page');
$_SESSION['undo_removal'] = ['ids' => [5], 'at' => time() - LISTING_UNDO_SECONDS - 1];
$assert(take_undo_removal() === [], '"Undo" isn\'t offered once it can no longer work');

/* QR codes (event flyers, authenticator setup): the right size for their version, the three
   finder squares, the timing pattern and the fixed dark module, and quick to make. */
require_once __DIR__ . '/../UPLOAD/lib/core/qr_lib.php';
$qrStarted = microtime(true);
$qrOk = true;
foreach (['https://example.test/?meetup=1', str_repeat('otpauth://totp/Example:member?secret=ABCDEFGH', 3)] as $qrText) {
    [$qrVersion] = qr_codewords($qrText);
    $qr = qr_matrix($qrText);
    $qrSize = count($qr);
    $qrOk = $qrOk && $qrSize === 17 + 4 * $qrVersion;
    foreach ([[0, 0], [$qrSize - 7, 0], [0, $qrSize - 7]] as [$fx, $fy]) {
        for ($k = 0; $k < 7; $k++) {
            $qrOk = $qrOk && $qr[$fy][$fx + $k] === 1 && $qr[$fy + 6][$fx + $k] === 1 // finder outline
                && $qr[$fy + $k][$fx] === 1 && $qr[$fy + $k][$fx + 6] === 1;
        }
        $qrOk = $qrOk && $qr[$fy + 1][$fx + 1] === 0 && $qr[$fy + 3][$fx + 3] === 1; // white ring, dark centre
    }
    for ($k = 8; $k < $qrSize - 8; $k++) {
        $qrOk = $qrOk && $qr[6][$k] === ($k % 2 === 0 ? 1 : 0) && $qr[$k][6] === ($k % 2 === 0 ? 1 : 0); // timing
    }
    $qrOk = $qrOk && $qr[$qrSize - 8][8] === 1; // the dark module
}
$assert($qrOk, 'QR codes have the right size, finder squares, timing pattern and dark module');
$assert(microtime(true) - $qrStarted < 5, 'QR codes are made in well under a second');
$assert(str_starts_with(qr_svg('https://example.test/'), '<svg class="qr"'), 'QR codes come out as SVG');

/* Help: every help icon's "More help" link goes to a heading on the default Help page. */
require_once __DIR__ . '/../UPLOAD/lib/core/pages_lib.php';
preg_match_all('/^#{2,3}\s+(.+)$/m', default_help_text(), $helpHeadings);
$helpAnchors = array_map('policy_anchor', $helpHeadings[1]);
$brokenTips = [];
foreach (array_merge(glob(dirname(__DIR__) . '/UPLOAD' . '/*.php'), glob(dirname(__DIR__) . '/UPLOAD' . '/lib/*/*.php')) as $codeFile) {
    preg_match_all("/help_tip\((?:'(?:[^'\\\\]|\\\\.)*',\s*){2}'([a-z0-9-]+)'\)/", (string) file_get_contents($codeFile), $tipAnchors);
    foreach ($tipAnchors[1] as $anchor) {
        if (!in_array($anchor, $helpAnchors, true)) {
            $brokenTips[] = basename($codeFile) . ': ' . $anchor;
        }
    }
}
$assert($brokenTips === [], 'help icons link to headings on the Help page: ' . implode(', ', $brokenTips));
preg_match_all('~^!\[[^\]]*\]\(([^)]+)\)$~m', default_help_text(), $helpPictures);
$assert(count($helpPictures[1]) >= 6 && array_filter($helpPictures[1], static fn (string $f): bool => !is_file(dirname(__DIR__) . '/UPLOAD' . '/' . $f)) === [],
    'every screenshot on the Help page exists');
$assert(str_contains((string) policy_picture_html('![A test](images/help/help-size-buttons.svg)'), '<img src="images/help/help-size-buttons.svg" alt="A test"')
    && policy_picture_html('![x](https://example.org/a.png)') === null
    && policy_picture_html('![x](images/../config.php)') === null && policy_picture_html('![x](images/help/missing.png)') === null,
    'pages show pictures from the site\'s images folder only');
$assert(policy_anchor('Content Control') === 'content-control' && policy_anchor('Saved searches and alerts') === 'saved-searches-and-alerts',
    'headings get simple anchors');
$assert(str_contains(policy_inline('Press *Save search* now'), '<em>Save search</em>') && policy_inline('2 * 3 = 6') === '2 * 3 = 6',
    'help text supports *italics* without touching other asterisks');

/* Colour contrast (WCAG 1.4.3 and 1.4.11) for every theme: light, dark, and both high-contrast versions. */
$css = (string) file_get_contents(dirname(__DIR__) . '/UPLOAD' . '/css/style.css');
$tokens = static function (string $selector) use ($css): array {
    $start = strpos($css, $selector . ' {');
    if ($start === false) {
        return [];
    }
    $open = strpos($css, '{', $start);
    preg_match_all('/--([\w-]+):\s*(#[0-9a-fA-F]{6})\b/', substr($css, $open, strpos($css, '}', $open) - $open), $m);
    return array_combine($m[1], $m[2]);
};
$luminance = static function (string $hex): float {
    $channels = array_map(static function (string $pair): float {
        $c = hexdec($pair) / 255;
        return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    }, str_split(substr($hex, 1), 2));
    return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
};
$contrast = static function (string $a, string $b) use ($luminance): float {
    [$hi, $lo] = [max($luminance($a), $luminance($b)), min($luminance($a), $luminance($b))];
    return ($hi + 0.05) / ($lo + 0.05);
};
$light = $tokens(':root');
$dark = $tokens(':root[data-theme="dark"]');
$themes = ['light' => $light, 'dark' => $dark,
    'high contrast' => array_merge($light, $tokens('html.a11y-contrast')),
    'dark high contrast' => array_merge($dark, $tokens('html.a11y-contrast[data-theme="dark"]'))];
$contrastProblems = [];
foreach ($themes as $themeName => $t) {
    $pairs = [
        // [text colour, background, minimum]: 4.5 for text, 3 for focus outlines and borders that matter
        ['text', 'bg', 4.5], ['text', 'surface', 4.5], ['text', 'surface-2', 4.5], ['text', 'blue-soft', 4.5], ['text', 'pink-soft', 4.5],
        ['muted', 'bg', 4.5], ['muted', 'surface', 4.5], ['muted', 'surface-2', 4.5],
        ['accent', 'bg', 4.5], ['accent', 'surface', 4.5], ['accent-text', 'accent', 4.5],
        ['blue-text', 'bg', 4.5], ['blue-text', 'surface', 4.5], ['blue-text', 'surface-2', 4.5], ['blue-text', 'blue-soft', 4.5],
        ['success-text', 'success-bg', 4.5], ['error-text', 'error-bg', 4.5], ['danger', 'surface', 4.5],
        ['blue', 'surface', 3.0], ['blue', 'bg', 3.0],
    ];
    foreach ($pairs as [$fg, $bg, $min]) {
        if (!isset($t[$fg], $t[$bg])) {
            $contrastProblems[] = "{$themeName}: --{$fg} or --{$bg} is missing";
        } elseif (($ratio = $contrast($t[$fg], $t[$bg])) < $min) {
            $contrastProblems[] = "{$themeName}: --{$fg} on --{$bg} is " . round($ratio, 2) . ":1 (needs {$min}:1)";
        }
    }
}
$assert($contrastProblems === [], 'theme colours have enough contrast: ' . implode('; ', $contrastProblems));
$dupBlue = array_filter(preg_split('/\R/', $css) ?: [], static fn (string $l): bool => (bool) preg_match('/(?<![\w-])color:\s*var\(--blue\)/', $l));
$assert($dupBlue === [], 'text uses --blue-text, not --blue (which is too light for text in the light theme): ' . implode(' | ', $dupBlue));

/* Accessibility options: the panel, the Accessibility page and the server all use the same list. */
$assert(array_diff(array_keys(A11Y_CHECKBOXES), A11Y_OPTIONS) === [], 'every Accessibility panel option is accepted by the server');
$assert(str_contains((string) file_get_contents(dirname(__DIR__) . '/UPLOAD' . '/js/app.js'), "getAttribute('data-options')"),
    'the panel script reads its options from the page rather than its own list');

/* Demo: every built-in picture the example data names exists (extra listing photos, avatars). */
preg_match_all("/'(demo-[a-z0-9-]+\\.svg)'/", (string) file_get_contents(dirname(__DIR__) . '/UPLOAD' . '/lib/demo/demo_seed.php'), $demoPictures);
$missingDemo = array_filter(array_unique($demoPictures[1]), static fn (string $f): bool => !is_file(dirname(__DIR__) . '/UPLOAD' . '/images/demo/' . $f));
$assert(count($demoPictures[1]) >= 10 && $missingDemo === [], 'demo pictures exist: ' . implode(', ', $missingDemo));
/* Demo: every example listing has at least three photos (its main picture plus two more). */
$demoSeed = (string) file_get_contents(dirname(__DIR__) . '/UPLOAD' . '/lib/demo/demo_seed.php');
preg_match_all("/\\\$L\\['([a-z]+)'\\] = \\\$listing/", $demoSeed, $demoListings);
$fewPhotos = array_filter($demoListings[1], static function (string $key) use ($demoSeed): bool {
    $name = $key === 'sold' ? 'breton' : $key;
    preg_match("/^\\s*'" . $key . "' => \\[(.*?)\\]\\],?\$/ms", $demoSeed, $m);
    $extra = preg_match_all("/'demo-" . $name . "-\\d\\.svg'/", $m[1] ?? '');
    return !is_file(dirname(__DIR__) . '/UPLOAD' . '/images/demo/demo-' . $name . '.svg') || $extra < 2;
});
$assert(count($demoListings[1]) >= 20 && $fewPhotos === [], 'every demo listing has at least three photos: ' . implode(', ', $fewPhotos));

/* Updates: releases with the site at the top level (up to v1.2) and in an UPLOAD folder (v1.3 on) both install, and only the site's files are taken. */
if (class_exists(ZipArchive::class)) {
    $stageLayout = static function (string $prefix): array {
        $base = sys_get_temp_dir() . '/euphoria-stage-test-' . bin2hex(random_bytes(4));
        mkdir($base . '/stage', 0700, true);
        $zip = new ZipArchive();
        $zip->open($base . '/release.zip', ZipArchive::CREATE);
        foreach (['admin.php', 'bootstrap.php', 'database/schema.sql', 'lib/core/updates_lib.php', 'config.php'] as $file) {
            $zip->addFromString('Owner-Repo-abc123/' . $prefix . $file, '<?php // ' . $file);
        }
        if ($prefix !== '') {
            $zip->addFromString('Owner-Repo-abc123/README.md', '# readme');
            $zip->addFromString('Owner-Repo-abc123/tests/smoke.php', '<?php');
        }
        $zip->close();
        try {
            $staged = array_keys(app_update_stage_archive($base . '/release.zip', $base . '/stage'));
        } finally {
            app_update_remove_tree($base);
        }
        sort($staged);
        return $staged;
    };
    $expectedStaged = ['admin.php', 'bootstrap.php', 'database/schema.sql', 'lib/core/updates_lib.php'];
    $assert($stageLayout('') === $expectedStaged, 'releases with the site at the top level still install (config.php is never replaced)');
    $assert($stageLayout('UPLOAD/') === $expectedStaged, 'releases with the site in UPLOAD/ install just that folder, without the README or tests');
}

/* Lifts to appointments: always free favours, with the rules shown wherever a lift is arranged. */
$assert(subcategory_rules('skills', 'lifts')['lift'] === true, 'lifts to appointments are flagged as lifts');
$assert(subcategory_rules('skills', 'voice')['lift'] === false && subcategory_rules('clothing', 'tops')['lift'] === false, 'other categories are not lifts');
$assert(listing_price_label(['kind' => 'time', 'swap_for' => 'petrol money', 'category' => 'skills', 'subcategory' => 'lifts', 'price_pence' => null]) === 'Free lift',
    'a lift never shows anything asked for in return, even on an older listing');
$assert(listing_price_label(['kind' => 'time', 'swap_for' => 'a coffee', 'category' => 'skills', 'subcategory' => 'voice', 'price_pence' => null]) === 'In return: a coffee',
    'other time-swaps still show what they ask in return');
$liftNotice = lift_notice('skills', 'lifts');
$assert(str_contains($liftNotice, 'No money can change hands') && str_contains($liftNotice, 'insurance') && str_contains($liftNotice, 'private hire'),
    'the lift notice says money can\'t change hands, mentions licensing and asks drivers to check their insurance');
$assert(lift_notice('skills', 'voice') === '' && lift_notice('skills', 'voice', true) === '', 'no lift notice on other categories');
$assert(str_contains(lift_notice('skills', 'lifts', true), 'help#lifts-to-appointments'), 'the short lift reminder links to the help section');

/* Price history: "was £12" after a drop, kept through further drops, cleared when it goes back up or after 30 days. */
$now = '2026-12-14 12:00:00';
$live = ['status' => 'active', 'kind' => 'sell', 'price_pence' => 1200, 'was_price_pence' => null, 'price_dropped_at' => null];
$afterDrop = price_history_after($live, ['kind' => 'sell', 'price_pence' => 800], $now);
$assert($afterDrop === [1200, $now], 'a price drop remembers the price before it');
$dropped = ['price_pence' => 800, 'was_price_pence' => 1200, 'price_dropped_at' => $now] + $live;
$assert(price_history_after($dropped, ['kind' => 'sell', 'price_pence' => 600], $now) === [1200, $now], 'a second drop keeps the first, higher price');
$assert(price_history_after($dropped, ['kind' => 'sell', 'price_pence' => 800], $now) === [1200, $now], 'saving without changing the price keeps the drop');
$assert(price_history_after($dropped, ['kind' => 'sell', 'price_pence' => 1500], $now) === [null, null]
    && price_history_after($dropped, ['kind' => 'swap', 'price_pence' => null], $now) === [null, null]
    && price_history_after(['status' => 'draft'] + $live, ['kind' => 'sell', 'price_pence' => 500], $now) === [null, null],
    'going back up, no longer selling, or a draft: no price history');
$assert(listing_was_price($dropped, $now) === 1200 && listing_was_price($dropped, '2027-01-20 12:00:00') === null
    && listing_was_price(['was_price_pence' => 700] + $dropped, $now) === null,
    '"was" shows for 30 days, and only when it was higher');

/* Duplicate photos: the same file twice, or one already on the listing, is left out. */
$photoDir = sys_get_temp_dir() . '/ee-dupe-' . bin2hex(random_bytes(4));
mkdir($photoDir);
file_put_contents("$photoDir/a", 'photo-a');
file_put_contents("$photoDir/b", 'photo-b');
file_put_contents("$photoDir/a2", 'photo-a');
[$keptUploads, $keptHashes, $skippedNames, $keptIdx] = without_duplicate_photos([
    ['name' => 'a.jpg', 'tmp_name' => "$photoDir/a"], ['name' => 'b.jpg', 'tmp_name' => "$photoDir/b"],
    ['name' => 'a-again.jpg', 'tmp_name' => "$photoDir/a2"],
], []);
[, , $skippedKnown] = without_duplicate_photos([['name' => 'b.jpg', 'tmp_name' => "$photoDir/b"]], [hash('sha256', 'photo-b'), null]);
array_map('unlink', glob("$photoDir/*"));
rmdir($photoDir);
$assert(count($keptUploads) === 2 && $skippedNames === ['a-again.jpg'] && $keptIdx === [0, 1] && $keptHashes[0] === hash('sha256', 'photo-a')
    && $skippedKnown === ['b.jpg'], 'a photo picked twice, or already on the listing, is only kept once');

/* Event and place cards in conversations, and the star tool. */
$place = ['id' => 7, 'kind' => 'place', 'name' => 'Pride <Café>', 'location' => 'Westgate St, Gloucester', 'schedule_note' => 'Most days'];
$cardHtml = render_meetup_card($place);
$assert(meetup_card_text($place) === '📍 Pride <Café>' && str_contains($cardHtml, 'Pride &lt;Café&gt;')
    && str_contains($cardHtml, 'https://www.openstreetmap.org/search?query=Westgate%20St%2C%20Gloucester') && str_contains($cardHtml, 'meetups#event-7')
    && str_contains(render_meetup_card(null), 'no longer listed') && meetup_map_url('  ') === '',
    'a shared event or place shows its name (escaped), a map link and its details link');
$assert(isset(MESSAGE_TOOL_ICONS['star']) && str_contains((string) file_get_contents(dirname(__DIR__) . '/UPLOAD/js/app.js'), "star: '" . MESSAGE_TOOL_ICONS['star'] . "'"),
    'the star icon is the same in PHP and app.js');
// Inbox filters, snooze and meet-up day replies (lib/community/conversation_lib.php).
$filterThreads = [['user_id' => 7, 'unread' => 0], ['user_id' => 9, 'unread' => 2], ['user_id' => 7, 'unread' => 1]];
$assert(count(filter_inbox_threads($filterThreads, 'selling', 7)) === 2 && count(filter_inbox_threads($filterThreads, 'buying', 7)) === 1
    && count(filter_inbox_threads($filterThreads, 'unread', 7)) === 2 && count(filter_inbox_threads($filterThreads, '', 7)) === 3,
    'the inbox filters pick out selling, buying and unread conversations');
$snoozeFrom = new DateTimeImmutable('2026-12-16 14:00', site_tz()); // a Wednesday afternoon
$assert(snooze_until('later', $snoozeFrom) === $snoozeFrom->modify('+3 hours')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')
    && snooze_until('tomorrow', $snoozeFrom) === (new DateTimeImmutable('2026-12-17 09:00', site_tz()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')
    && snooze_until('saturday', $snoozeFrom) === (new DateTimeImmutable('2026-12-19 09:00', site_tz()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')
    && snooze_until('nonsense', $snoozeFrom) === null,
    'snooze times are later today, 9am tomorrow and 9am Saturday (site time)');
$assert(conversation_is_snoozed(['snoozed_until' => '2026-12-20 09:00:00', 'snoozed_at' => '2026-12-16 14:00:00', 'created_at' => '2026-12-16 13:00:00'], '2026-12-17 10:00:00')
    && !conversation_is_snoozed(['snoozed_until' => '2026-12-20 09:00:00', 'snoozed_at' => '2026-12-16 14:00:00', 'created_at' => '2026-12-16 15:00:00'], '2026-12-17 10:00:00')
    && !conversation_is_snoozed(['snoozed_until' => '2026-12-17 09:00:00', 'snoozed_at' => '2026-12-16 14:00:00', 'created_at' => '2026-12-16 13:00:00'], '2026-12-17 10:00:00'),
    'a snoozed conversation stays hidden until its time, unless a new message arrives');
$meetAt = strtotime('2026-12-19 11:00:00 UTC');
$meetPlan = [['status' => 'accepted', 'starts_at' => '2026-12-19 11:00:00']];
$assert(meetup_due_now($meetPlan, $meetAt - 3600) !== null && meetup_due_now($meetPlan, $meetAt + 7200) !== null
    && meetup_due_now($meetPlan, $meetAt - 5 * 3600) === null && meetup_due_now([['status' => 'pending', 'starts_at' => '2026-12-19 11:00:00']], $meetAt) === null,
    '"On my way" shows only around an agreed meet-up\'s time');
$assert(quick_reply_text('omw', false) === 'On my way' && quick_reply_text('mine-5', false) === '', 'meet-up day replies are quick replies, and "mine-" ones need the member');
$assert(photo_url('demo-gif-hearts.gif') === 'images/demo/demo-gif-hearts.gif' && photo_url('demo-gif-x.php') === 'photo?file=demo-gif-x.php',
    "the demo's own GIFs are served from images/demo, and nothing else is");
foreach (['demo-gif-hearts.gif', 'demo-gif-confetti.gif'] as $demoGif) {
    $assert(str_starts_with((string) @file_get_contents(dirname(__DIR__) . '/UPLOAD/images/demo/' . $demoGif), 'GIF89a'), "the demo GIF {$demoGif} is there");
}
$assert(in_array('gif-search', DEMO_ALLOWED_POSTS, true) && in_array('giphy_api_key', DEMO_SITE_SETTINGS, true),
    'GIF searches work in the demo, with the site\'s GIPHY key');
$assert(array_diff(MEMBER_NOTIFICATION_TYPES, array_keys(NOTIFICATION_ICONS)) === [],
    'every kind of notification has its own icon');
$assert(str_contains(notification_icon('listing_sold'), 'notify-icon-good') && str_contains(notification_icon('listing_sold'), 'aria-hidden="true"'),
    'a notification icon has its tone and is hidden from screen readers');
$assert(notification_icon_parts('no_such_type') === NOTIFICATION_ICON_DEFAULT, 'an unknown notification type falls back to the bell');
$assert(message_listing_link_ids('Is this still going? listing?id=12 and https://swap.example/listing?id=30', 'swap.example') === [12, 30]
    && message_listing_link_ids('see https://other.example/listing?id=4', 'swap.example') === []
    && message_listing_link_ids('my-listings?id=5, wanted?id=6, listings?id=7', 'swap.example') === []
    && message_listing_link_ids('https://SWAP.example:8443/sub/listing.php?ref=x&id=9 listing?id=9', 'swap.example') === [9],
    'links to this site\'s listings become cards (once each); other sites and pages don\'t');
$assert(strip_listing_links('Also, is this still going? listing?id=13', 'swap.example', [13]) === 'Also, is this still going?'
    && strip_listing_links('Like https://swap.example/listing?id=13&from=x, nice', 'swap.example', [13]) === 'Like, nice'
    && strip_listing_links('listing?id=13', 'swap.example', [13]) === '' && strip_listing_links('listing?id=13.', 'swap.example', [13]) === ''
    && strip_listing_links('See listing?id=14 and https://other.example/listing?id=13', 'swap.example', [13]) === 'See listing?id=14 and https://other.example/listing?id=13',
    'a listing link shown as a card is taken out of the text; other links stay');
$assert(count(message_listing_link_ids('listing?id=1 listing?id=2 listing?id=3 listing?id=4', 'swap.example')) === MESSAGE_LINK_CARDS_MAX,
    'a message shows at most a few listing cards');
$assert(meetup_eve_reminder_at('2026-12-19 11:00:00')->getTimestamp() === (new DateTimeImmutable('2026-12-18 18:00', site_tz()))->getTimestamp(),
    'the evening-before meet-up reminder is due at 6pm (site time) the day before');
$assert(str_starts_with(AWAY_AUTOREPLY_PREFIX, 'Automatic reply') && CONVERSATION_NOTE_MAX === 500 && BULK_CONVERSATIONS_MAX > 0,
    'away replies are labelled as automatic, and notes and bulk changes have limits');
$assert(message_text_html('Pay here: https://pay.example/x?a=1&b=<2>. Thanks') === 'Pay here: <a href="https://pay.example/x?a=1&amp;b=" target="_blank" rel="nofollow noopener noreferrer">https://pay.example/x?a=1&amp;b=</a>&lt;2&gt;. Thanks'
    && message_text_html('<b>hi</b> ftp://x.example') === '&lt;b&gt;hi&lt;/b&gt; ftp://x.example',
    'web addresses in messages become links, everything else stays escaped text');
[$trustedPatterns, $trustedRefused] = parse_trusted_links("https://NHS.uk/\n*.gov.uk, example.org/help/\nfiles.example/*.pdf\n*\n*.com\n*.co.uk\nnot a site");
$assert($trustedPatterns === ['nhs.uk', '*.gov.uk', 'example.org/help/', 'files.example/*.pdf'] && $trustedRefused === ['*', '*.com', '*.co.uk', 'not', 'a', 'site'],
    'trusted websites are cleaned up, and too-broad or broken entries are refused');
$assert(url_is_trusted('https://www.nhs.uk/conditions/', $trustedPatterns) && url_is_trusted('https://nhs.uk', $trustedPatterns)
    && !url_is_trusted('https://fake-nhs.uk/', $trustedPatterns) && !url_is_trusted('https://nhs.uk.evil.example/', $trustedPatterns),
    'a trusted website matches itself and www., not look-alikes');
$assert(url_is_trusted('https://gov.uk/x', $trustedPatterns) && url_is_trusted('https://a.b.gov.uk/', $trustedPatterns) && !url_is_trusted('https://notgov.uk/', $trustedPatterns),
    '"*." trusts a website and all its subdomains, nothing else');
$assert(url_is_trusted('https://example.org/help/page', $trustedPatterns) && !url_is_trusted('https://example.org/shop', $trustedPatterns)
    && url_is_trusted('http://files.example/docs/a.pdf', $trustedPatterns) && !url_is_trusted('http://files.example/a.exe', $trustedPatterns)
    && !url_is_trusted('https://user@example.org/help/', $trustedPatterns) && !url_is_trusted('javascript:alert(1)', $trustedPatterns),
    'a trusted path only covers pages under it, and * in a path matches anything');
$assert(url_is_trusted('https://github.com/MichelleFindlay/EuphoriaExchange/issues', parse_trusted_links(TRUSTED_LINKS_DEFAULT)[0])
    && url_is_trusted('https://github.com/MichelleFindlay/EuphoriaExchange', parse_trusted_links(TRUSTED_LINKS_DEFAULT)[0])
    && !url_is_trusted('https://github.com/someone-else/thing', parse_trusted_links(TRUSTED_LINKS_DEFAULT)[0]),
    'the project\'s own GitHub pages are trusted to start with, not the rest of GitHub');
$_SERVER['HTTP_HOST'] = 'swap.example';
$routed = route_external_links('<a href="https://other.example/x?a=1&amp;b=2">x</a> <a href="https://swap.example/listing?id=1">us</a> '
    . '<a class="exit-button" id="quick-exit" href="https://www.bbc.co.uk/weather">Exit</a> <a href="listing?id=2">in</a> <a href="https://discord.gg/abc" data-direct>join</a>');
$assert(str_contains($routed, 'href="leaving?to=https%3A%2F%2Fother.example%2Fx%3Fa%3D1%26b%3D2"') && str_contains($routed, 'href="https://swap.example/listing?id=1"')
    && str_contains($routed, 'href="https://www.bbc.co.uk/weather"') && str_contains($routed, 'href="listing?id=2"') && str_contains($routed, 'href="https://discord.gg/abc"'),
    'links to other websites go through the warning page; the site\'s own links, Exit site and marked links don\'t');

$reserveNow = new DateTimeImmutable('2026-12-14 10:00', site_tz()); // a Monday
$reserveAt = static fn (?string $utc): string => $utc === null ? '' : (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(site_tz())->format('Y-m-d H:i');
$meetUtc = static fn (string $local): string => (new DateTimeImmutable($local, site_tz()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$assert($reserveAt(reserve_default_until(null, $reserveNow)) === '2026-12-17 23:59'
    && $reserveAt(reserve_default_until($meetUtc('2026-12-19 14:30'), $reserveNow)) === '2026-12-19 23:59'
    && $reserveAt(reserve_default_until($meetUtc('2026-12-14 09:00'), $reserveNow)) === '2026-12-14 23:59'
    && $reserveAt(reserve_default_until($meetUtc('2026-12-13 14:00'), $reserveNow)) === '2026-12-17 23:59'
    && $reserveAt(reserve_default_until('', $reserveNow)) === '2026-12-17 23:59',
    'a reservation ends at the end of the day you\'ve agreed to meet, or 3 days ahead with no meet-up (or one that\'s passed)');
[$typedUntil, $typedProblem] = reserve_until_input('2026-12-18T18:30', $reserveNow);
$assert($reserveAt($typedUntil) === '2026-12-18 18:30' && $typedProblem === ''
    && reserve_until_input('', $reserveNow)[0] === null && reserve_until_input('2026-12-14T09:00', $reserveNow)[0] === null
    && reserve_until_input('2026-02-30T10:00', $reserveNow)[0] === null && reserve_until_input('tomorrow', $reserveNow)[0] === null
    && reserve_until_input('2027-03-01T10:00', $reserveNow)[0] === null && reserve_until_input('2027-02-12T10:00', $reserveNow)[1] === ''
    && reserve_input_value($meetUtc('2026-12-19 23:59')) === '2026-12-19T23:59',
    'a typed reservation end has to be a real time, after now and within 60 days');
$reservedListing = ['reserved' => 1, 'reserved_for' => 7, 'reserved_until' => $meetUtc('2026-12-19 23:59')];
$assert(reservation_until_label($reservedListing) === 'until Sat 19 Dec' && reservation_until_label(['reserved' => 0, 'reserved_until' => '2026-12-19 21:00:00']) === ''
    && reservation_until_text($meetUtc('2026-12-19 23:59')) === 'Saturday 19 December, 11:59pm'
    && str_starts_with(reservation_notice($reservedListing, 7), 'This item is reserved for you until Saturday 19 December, 11:59pm')
    && str_starts_with(reservation_notice($reservedListing, 8), 'This item is reserved right now until Saturday 19 December')
    && reservation_notice(['reserved' => 1], 8) === 'This item is reserved right now. Your conversation remains available.'
    && reservation_notice(['reserved' => 0], 7) === '',
    'a conversation says who it\'s reserved for and when that ends');
$assert(in_array('reservation_made', MEMBER_NOTIFICATION_TYPES, true), 'the member something is reserved for is told');
$offerMade = ['created_at' => '2026-12-14 10:00:00'];
$offerAt = static fn (string $utc): int => strtotime($utc . ' UTC');
$assert(offer_expires_at($offerMade) === $offerAt('2026-12-16 10:00:00') && OFFER_REMINDER_HOURS < OFFER_EXPIRY_HOURS
    && offer_expiry_label($offerMade, $offerAt('2026-12-14 10:00:30')) === 'Expires in 2 days'
    && offer_expiry_label($offerMade, $offerAt('2026-12-15 08:00:00')) === 'Expires in 1 day'
    && offer_expiry_label($offerMade, $offerAt('2026-12-15 15:00:00')) === 'Expires in 19 hours'
    && offer_expiry_label($offerMade, $offerAt('2026-12-16 09:00:00')) === 'Expires in 1 hour'
    && offer_expiry_label($offerMade, $offerAt('2026-12-16 09:40:10')) === 'Expires in 20 minutes'
    && offer_expiry_label($offerMade, $offerAt('2026-12-16 10:00:00')) === 'Expired',
    'a waiting offer says how long it has left');
$menuSections = category_sections(categories());
$menuCats = array_merge(...array_map(fn ($section) => array_keys($section['cats']), array_values($menuSections)));
$assert(count($menuCats) === count(categories()) && !array_diff(array_keys(categories()), $menuCats) && !isset($menuSections['more']),
    'every category is in exactly one Browse menu section');
$assert(array_keys(category_sections(['clothing' => categories()['clothing'], 'new-thing' => ['name' => 'New', 'subs' => ['x' => ['name' => 'X']]]])) === ['wear', 'more'],
    'empty Browse menu sections are left out, and a new category shows under More');
$fitter = ['size_clothing' => 'UK 14, M', 'size_shoes' => 'UK 7', 'size_gear' => ''];
$assert(size_profile_terms($fitter) === [[['clothing', 'accessories'], ['UK 14', 'M']], [['shoes'], ['UK 7']]],
    'saved sizes are split into terms, clothing covering accessories');
$assert(listing_fits_sizes(['category' => 'clothing', 'size' => 'uk 14 (fits 12-14)'], $fitter) && listing_fits_sizes(['category' => 'accessories', 'size' => 'M'], $fitter)
    && listing_fits_sizes(['category' => 'shoes', 'size' => 'UK 7'], $fitter) && !listing_fits_sizes(['category' => 'shoes', 'size' => 'UK 7.5'], $fitter)
    && !listing_fits_sizes(['category' => 'clothing', 'size' => 'UK 140'], $fitter) && !listing_fits_sizes(['category' => 'clothing', 'size' => 'XM'], $fitter)
    && !listing_fits_sizes(['category' => 'shoes', 'size' => 'UK 14'], $fitter) && !listing_fits_sizes(['category' => 'clothing', 'size' => ''], $fitter)
    && !listing_fits_sizes(['category' => 'clothing', 'size' => 'UK 14'], ['size_clothing' => '']),
    '"Your size" matches a whole saved size in the right categories, like Fits me');
$assert(size_equivalents('UK 12', ['clothing']) === ['UK 12', 'US 8', 'M']
    && size_equivalents('UK 7', ['footwear']) === ['UK 7', 'US W 9', 'US M 8']
    && size_equivalents('UK 8', ['footwear']) === ['UK 8', 'US W 10', 'US M 9']
    && size_equivalents('UK 34DD', ['gear', 'clothing']) === ['UK 34DD', 'Cup DD']
    && size_equivalents('Chest 40in', ['clothing']) === ['Chest 40in']
    && size_equivalents('UK 7', ['clothing']) === ['UK 7'] && size_equivalents('Adjustable', ['clothing', 'footwear', 'gear']) === ['Adjustable']
    && size_equivalents('US 8', ['clothing']) === ['US 8'],
    'a UK size matches the usual US and letter equivalents (only sizes the site offers, and only from UK)');
$assert(!is_standard_size('EU 40') && !is_standard_size('JP 25.5cm') && is_standard_size('US W 9') && is_standard_size('UK 34DD') && is_standard_size('Chest 40in')
    && !isset(size_catalogue()['footwear']['EU']) && split_size_profile('UK 12, EU 40') === [['UK 12'], ['EU 40']],
    'only UK and US sizes are offered for now; a size saved from a list that\'s off is kept as another size');
$assert(listing_fits_sizes(['category' => 'clothing', 'size' => 'US 10'], $fitter) && listing_fits_sizes(['category' => 'shoes', 'size' => 'US W 9'], $fitter)
    && listing_fits_sizes(['category' => 'shoes', 'size' => 'us m 8'], $fitter) && !listing_fits_sizes(['category' => 'shoes', 'size' => 'US W 9.5'], $fitter)
    && size_profile_terms($fitter, true)[1] === [['shoes'], ['UK 7', 'US W 9', 'US M 8']],
    '"Your size" and Fits me find listings in US sizes from saved UK sizes');
$assert(submitted_size_profile(['size_gear_band' => ['34', '36'], 'size_gear_cup' => ['DD'], 'size_gear' => ['Cup C'], 'size_gear_other' => ''], 'size_gear') === 'Cup C, UK 34DD, UK 36DD'
    && submitted_size_profile(['size_gear_band' => ['34'], 'size_gear_cup' => [], 'size_gear_other' => ''], 'size_gear') === ''
    && submitted_size_profile(['size_gear_band' => ['33', '34'], 'size_gear_cup' => ['Z', 'B'], 'size_gear_other' => ''], 'size_gear') === 'UK 34B'
    && size_profile_bra_parts(['UK 34DD', 'UK 36D', 'Cup C', 'UK 14']) === [[34, 36], ['DD', 'D']],
    'bras on Account → Sizes are a band row and a cup row: each band chosen goes with each cup chosen');
$assert(is_standard_size('UK 24AA') && is_standard_size('UK 60H') && is_standard_size('UK 48DD') && !is_standard_size('UK 62B') && !is_standard_size('UK 25B')
    && submitted_size_profile(['size_gear_band' => ['24', '60'], 'size_gear_cup' => ['F'], 'size_gear_other' => ''], 'size_gear') === 'UK 24F, UK 60F'
    && size_profile_bra_parts(['UK 24A', 'UK 56G']) === [[24, 56], ['A', 'G']],
    'bra bands cover every UK size from 24 to 60');
$assert(size_bra_for(31, 36) === [32, 'D'] && size_bra_for(33.5, 39) === [34, 'DD'] && size_bra_for(30, 29) === [30, 'AA']
    && size_bra_for(60, 72) === null && size_bra_for(20, 24) === null
    && size_foot_cm(7) === 25.5 && size_shoe_for_foot(25.5) === 7.0 && size_shoe_for_foot(25.7) === 7.0 && size_shoe_for_foot(10) === null
    && size_dress_measurements(12) === ['bust' => 36, 'waist' => 29, 'hips' => 39] && size_inches_text(56) === '56in (142cm)',
    'measuring: a bra size from underbust and bust, a shoe size from foot length, and the usual dress measurements');
$dressGuide = size_measure_guide('dress');
$topGuide = size_measure_guide('top');
$assert(str_contains($dressGuide, 'How to measure') && str_contains($dressGuide, '<th scope="row">UK 32</th>') && str_contains($dressGuide, '56in (142cm)')
    && str_contains($topGuide, '<th scope="row">S</th><td>32–34in</td>') && str_contains($topGuide, '<th scope="row">XXS</th><td>28in</td>')
    && str_contains(size_measure_guide('bra'), 'data-bra-calc hidden') && str_contains(size_measure_guide('shoe'), 'data-shoe-calc hidden')
    && str_contains(size_measure_guide('binder'), 'Never size down') && size_measure_guide('us') === '' && size_measure_guide('other') === '',
    'each clothing tile has a How to measure guide, and the letter chart agrees with the UK sizes they\'re matched from');
$measureAll = size_measure_guide_all();
$assert(substr_count($measureAll, 'data-measure-tab') === 9 && substr_count($measureAll, 'role="tabpanel"') === 9
    && str_contains($measureAll, 'href="help#measuring-for-your-sizes"') && str_contains($measureAll, 'id="measure-bra"')
    && !str_contains($measureAll, 'data-bra-calc') && str_contains($measureAll, 'The Bras tile has a calculator')
    && substr_count($measureAll, 'aria-selected="true"') === 1 && !str_contains($measureAll, 'id="measure-us"'),
    'the Sizes page\'s How to measure has a tab for each kind of clothing (calculators stay in the tiles), and links to Help without JavaScript');
// Wallet passes, with throwaway keys and certificates made here (no Apple or Google account needed).
$walletPass = ['serial' => 'profile-7', 'site' => 'Test Exchange', 'name' => 'Sam', 'since' => 'March 2026',
    'link' => 'https://swap.example/member?id=7', 'about' => 'Scan to open Sam\'s profile on Test Exchange.', 'logo' => 'https://swap.example/icons/icon-192.png'];
$assert(wallet_apple_ids_problem('pass.uk.example.exchange', 'ABCDE12345') === '' && wallet_apple_ids_problem('uk.example', '') !== ''
    && wallet_apple_ids_problem('', 'abc') !== '' && wallet_rgb('#6242a6') === 'rgb(98, 66, 166)'
    && wallet_google_id('3388000000012345678', 'profile 7') === '3388000000012345678.profile_7',
    'wallet settings check Apple\'s ID formats, and Google IDs use only allowed characters');
// Site logos for each look: one logo shows everywhere; a dark or high contrast one takes over only its looks.
$assert(site_logo_plan(['light' => null, 'dark' => null, 'contrast' => null]) === []
    && site_logo_plan(['light' => 'L', 'dark' => null, 'contrast' => null]) === ['L' => ['light', 'dark', 'hc-light', 'hc-dark']]
    && site_logo_plan(['light' => 'L', 'dark' => 'D', 'contrast' => null]) === ['L' => ['light', 'hc-light'], 'D' => ['dark', 'hc-dark']]
    && site_logo_plan(['light' => 'L', 'dark' => 'D', 'contrast' => 'C']) === ['L' => ['light'], 'D' => ['dark'], 'C' => ['hc-light', 'hc-dark']]
    && site_logo_plan(['light' => null, 'dark' => 'D', 'contrast' => null]) === ['D' => ['light', 'dark', 'hc-light', 'hc-dark']],
    'each look (light, dark, high contrast) gets its own logo, or borrows the nearest one');
$walletKey = function_exists('openssl_pkey_new') ? openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]) : false;
if ($walletKey !== false) {
    $selfSigned = static function (array $subject, $key): string {
        $cert = openssl_csr_sign(openssl_csr_new($subject, $key), null, $key, 30);
        openssl_x509_export($cert, $pem);
        return $pem;
    };
    openssl_pkey_export($walletKey, $walletKeyPem);
    $walletCert = $selfSigned(['CN' => 'Pass Type ID: pass.test.example'], $walletKey);
    $wwdrPem = $selfSigned(['CN' => 'Apple Worldwide Developer Relations Test'], $walletKey);
    openssl_pkcs12_export($walletCert, $p12, $walletKey, 'secret');
    [$p12Cert, $p12Key, $p12Problem] = wallet_read_p12($p12, 'secret');
    $wwdrDer = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $wwdrPem));
    $assert($p12Problem === '' && str_contains($p12Cert, 'BEGIN CERTIFICATE') && str_contains($p12Key, 'PRIVATE KEY')
        && wallet_read_p12($p12, 'wrong')[2] !== '' && wallet_read_wwdr($wwdrDer) !== '' && wallet_read_wwdr($wwdrPem) === $wwdrPem
        && wallet_read_wwdr($walletCert) === '' && str_starts_with(wallet_cert_summary($walletCert), 'Pass Type ID: pass.test.example, expires'),
        'the pass certificate is read from a .p12 with its password, and Apple\'s WWDR certificate from a .cer or PEM');
    // The admin Overview warns a month before a saved certificate runs out (this one lasts 30 days), and once it has.
    $soon = wallet_cert_warnings(['cert' => $walletCert, 'wwdr' => ''], time() + 86400);
    $gone = wallet_cert_warnings(['cert' => $walletCert, 'wwdr' => $wwdrPem], time() + 40 * 86400);
    $assert(count($soon) === 1 && str_contains($soon[0], 'pass certificate expires on') && count($gone) === 2 && str_contains($gone[0], 'expired on')
        && wallet_cert_warnings(['cert' => '', 'wwdr' => '']) === [] && wallet_cert_warnings(['cert' => $walletCert, 'wwdr' => ''], time() - 40 * 86400) === []
        && wallet_cert_expires($walletCert) > time() && wallet_cert_expires('') === 0,
        'wallet certificates that have run out, or will within a month, are flagged for the admin Overview');
    $appleSettings = ['pass_type_id' => 'pass.test.example', 'team_id' => 'ABCDE12345', 'cert' => $p12Cert, 'key' => $p12Key, 'wwdr' => $wwdrPem];
    $passJson = json_decode(wallet_apple_pass_json($walletPass, $appleSettings), true);
    $assert($passJson['passTypeIdentifier'] === 'pass.test.example' && $passJson['serialNumber'] === 'profile-7'
        && $passJson['barcodes'][0]['format'] === 'PKBarcodeFormatQR' && $passJson['barcodes'][0]['message'] === 'https://swap.example/member?id=7'
        && $passJson['generic']['primaryFields'][0]['value'] === 'Sam' && $passJson['sharingProhibited'] === true,
        'an Apple Wallet card holds the profile QR code and the display name');
    if (class_exists('ZipArchive') && function_exists('openssl_pkcs7_sign')) {
        $pkpass = wallet_apple_pkpass($walletPass, $appleSettings);
        $zipPath = tempnam(sys_get_temp_dir(), 'eet');
        file_put_contents($zipPath, $pkpass);
        $zip = new ZipArchive();
        $zip->open($zipPath);
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true) ?: [];
        $hashesMatch = $manifest !== [];
        foreach ($manifest as $name => $hash) {
            $hashesMatch = $hashesMatch && sha1((string) $zip->getFromName($name)) === $hash;
        }
        $signature = (string) $zip->getFromName('signature');
        $zip->close();
        unlink($zipPath);
        $assert($hashesMatch && isset($manifest['pass.json'], $manifest['icon.png'], $manifest['logo.png']) && strlen($signature) > 500 && $signature[0] === "\x30",
            'an Apple Wallet pass is a zip with a manifest of every file\'s hash, and a signature');
    }
    $googleJson = json_encode(['type' => 'service_account', 'client_email' => 'wallet@test.iam.gserviceaccount.com', 'private_key' => $walletKeyPem]);
    [$googleEmail, $googleKey, $googleProblem] = wallet_read_google_key($googleJson);
    $assert($googleProblem === '' && $googleEmail === 'wallet@test.iam.gserviceaccount.com' && wallet_read_google_key('{"type":"user"}')[2] !== '',
        'a Google service account key is read from its JSON file');
    $saveUrl = wallet_google_save_url($walletPass, ['issuer_id' => '3388000000012345678', 'client_email' => $googleEmail, 'private_key' => $googleKey], 'https://swap.example');
    $jwt = explode('.', substr($saveUrl, strlen('https://pay.google.com/gp/v/save/')));
    $claims = json_decode((string) base64_decode(strtr($jwt[1] ?? '', '-_', '+/')), true) ?: [];
    $object = $claims['payload']['genericObjects'][0] ?? [];
    $publicKey = openssl_pkey_get_details($walletKey)['key'];
    $assert(str_starts_with($saveUrl, 'https://pay.google.com/gp/v/save/') && count($jwt) === 3
        && openssl_verify($jwt[0] . '.' . $jwt[1], (string) base64_decode(strtr($jwt[2], '-_', '+/')), $publicKey, OPENSSL_ALGO_SHA256) === 1
        && $claims['aud'] === 'google' && $claims['typ'] === 'savetowallet' && $claims['origins'] === ['https://swap.example']
        && $object['id'] === '3388000000012345678.profile-7' && $object['classId'] === '3388000000012345678.profile_card'
        && $object['barcode'] === ['type' => 'QR_CODE', 'value' => 'https://swap.example/member?id=7']
        && $object['header']['defaultValue']['value'] === 'Sam' && isset($object['logo']),
        'the Save to Google Wallet link is a signed card with the profile QR code');
}
// Organisations: asking for a profile, and who may do what with it.
[$orgData, $orgErrors] = validate_organisation(['name' => '  Gloucester   Trans  Group ', 'kind' => 'group', 'website' => 'example.org',
    'description' => 'A monthly peer support meet-up.', 'request_note' => 'I run the group.'], true);
$assert($orgErrors === [] && $orgData['name'] === 'Gloucester Trans Group' && $orgData['website'] === 'https://example.org',
    'an organisation ask is tidied: spaces in the name squeezed, https:// added to the website');
[, $orgErrors] = validate_organisation(['name' => 'X', 'kind' => 'spaceship', 'website' => 'not a website', 'description' => 'short'], true);
$assert(isset($orgErrors['name'], $orgErrors['kind'], $orgErrors['website'], $orgErrors['description'], $orgErrors['request_note']),
    'an organisation ask needs a name, a known kind, a real website, a description and a note for the team');
[, $orgErrors] = validate_organisation(['name' => 'Tidy Group', 'kind' => 'group', 'description' => 'We swap clothes every month.'], false);
$assert($orgErrors === [], 'editing an organisation doesn\'t ask for the note for the team again');
[, $orgErrors] = validate_organisation(['name' => 'HRT Swap Shop', 'kind' => 'business', 'description' => 'Cheap estradiol and syringes.', 'request_note' => 'Mine.'], true);
$assert(isset($orgErrors['name'], $orgErrors['description']), 'organisation names and descriptions are checked against the banned words');
$owner = ['role' => 'owner', 'accepted_at' => '2026-12-01 10:00:00'];
$manager = ['role' => 'manager', 'accepted_at' => '2026-12-01 10:00:00'];
$invitedOwner = ['role' => 'owner', 'accepted_at' => null];
$assert(organisation_can($owner, 'edit') && organisation_can($owner, 'people'), 'an organisation\'s owner can edit it and choose who runs it');
$assert(organisation_can($manager, 'edit') && !organisation_can($manager, 'people'), 'a manager can edit the profile but not change who runs it');
$assert(!organisation_can($invitedOwner, 'edit') && !organisation_can(null, 'edit') && organisation_role($invitedOwner) === '',
    'someone only invited (or not part of it) can\'t change an organisation until they accept');
$assert(organisation_can(null, 'people', true) && !organisation_can(null, 'delete', true), 'site admins can look after any organisation\'s people');
$assert(!organisation_visible_to(['status' => 'pending'], null, false) && organisation_visible_to(['status' => 'pending'], $manager, false)
    && organisation_visible_to(['status' => 'pending'], null, true) && organisation_visible_to(['status' => 'approved'], null, false)
    && !organisation_visible_to(['status' => 'hidden'], $invitedOwner, false),
    'an organisation waiting for approval (or hidden) is seen only by the people running it and the team');
$people = [['user_id' => 1, 'role' => 'owner', 'accepted_at' => 'x'], ['user_id' => 2, 'role' => 'manager', 'accepted_at' => 'x'], ['user_id' => 3, 'role' => 'owner', 'accepted_at' => null]];
$assert(organisation_would_lose_last_owner($people, 1) && !organisation_would_lose_last_owner($people, 2),
    'the last owner can\'t leave (or be made a manager) while others still run it; an invited owner doesn\'t count');
$assert(!organisation_would_lose_last_owner([['user_id' => 1, 'role' => 'owner', 'accepted_at' => 'x']], 1),
    'the only person running an organisation can still leave it');
$assert(can_see_organisation_log(['role' => 'owner', 'accepted_at' => 'x'], false) && !can_see_organisation_log(['role' => 'manager', 'accepted_at' => 'x'], false)
    && !can_see_organisation_log(['role' => 'owner', 'accepted_at' => null], false) && !can_see_organisation_log(null, false) && can_see_organisation_log(null, true),
    'an organisation\'s activity is for its owners (once they\'ve accepted) and site admins, not managers or the invited');
$assert(isset(ORGANISATION_LOG_ACTIONS['picture'], ORGANISATION_LOG_ACTIONS['cover'], ORGANISATION_LOG_ACTIONS['listing_changed'], ORGANISATION_LOG_ACTIONS['emptied']),
    'every organisation activity has a name to show');
$assert(is_organisation_account(['is_system' => 2]) && !is_organisation_account(['is_system' => 1]) && !is_organisation_account(['is_system' => 0])
    && !is_organisation_account(null), 'an organisation\'s account is told apart from the site\'s own account and members');

// The bookshelf (books to buy or borrow).
$assert(isbn_normalise('978-0-306 40615-7') === '9780306406157' && isbn_normalise('0-8044-2957-x') === '080442957X', 'ISBNs are read with or without dashes and spaces');
$assert(isbn_valid('9780306406157') && isbn_valid('0306406152') && isbn_valid('080442957X'), 'real ISBN-13s and ISBN-10s (with a final X) pass their check digit');
$assert(!isbn_valid('9780306406158') && !isbn_valid('0306406153') && !isbn_valid('12345') && !isbn_valid('9990306406157'), 'ISBNs with the wrong check digit or length are refused');
$assert(book_status(['status' => 'active', 'kind' => 'sell', 'lendable' => 0]) === 'sale' && book_status(['status' => 'active', 'kind' => 'sell', 'lendable' => 1]) === 'both'
    && book_status(['status' => 'active', 'kind' => 'lend', 'lendable' => 1]) === 'borrow', 'a book is for sale, to borrow, or both');
$assert(book_status(['status' => 'active', 'kind' => 'sell', 'lendable' => 1], '2027-01-10') === 'on_loan' && book_status(['status' => 'done', 'kind' => 'sell'], '2027-01-10') === 'sold'
    && book_status(['status' => 'active', 'kind' => 'lend', 'paused_at' => '2026-12-01 10:00:00']) === 'away', 'a sold book shows Sold even if a loan was open; one out shows On loan; one put away shows Not available');
foreach (['sale', 'borrow', 'both', 'on_loan', 'sold', 'away'] as $bookStatus) {
    $assert(isset(BOOK_STATUSES[$bookStatus]), "book status {$bookStatus} has a badge");
}
$assert(array_keys(book_loan_choices(21)) === [7, 14, 21] && book_loan_choices(3) === [], 'a borrower can ask for a loan up to the owner\'s longest');
$assert(isset(BOOK_LOAN_LENGTHS[BOOK_LOAN_DEFAULT_DAYS]), 'the usual loan length is one of the choices');
$assert(borrower_record_text(['returned' => 0, 'late' => 0, 'on_loan' => 0, 'overdue' => 0]) === 'Hasn\'t borrowed a book here before.', 'a first-time borrower is said to be new');
$assert(borrower_record_text(['returned' => 3, 'late' => 1, 'on_loan' => 1, 'overdue' => 1]) === 'Has borrowed 3 books; 1 came back late. Borrowing 1 now (1 overdue).', 'an owner sees late and overdue books in the borrowing record');
$assert(book_offer_text(['kind' => 'lend', 'lendable' => 1, 'loan_max_days' => 14, 'price_pence' => null]) === 'Borrow for up to 2 weeks', 'a book to borrow says for how long');
$assert(book_offer_text(['kind' => 'lend', 'lendable' => 0, 'loan_max_days' => null, 'price_pence' => null]) === 'To borrow', 'a book to borrow with no length still says so');
$assert(subcategory_rules('books', 'memoirs')['lendable'] === true && subcategory_rules('clothing', 'tops')['lendable'] === false, 'only books can be lent');
$assert(isset(LISTING_KINDS['lend'], FEATURE_SWITCHES['bookshelf'], FEATURE_SWITCHES['isbn_lookup']), 'books to borrow, the bookshelf and the ISBN lookup are listed');
$assert(listing_card_price(['kind' => 'lend', 'price_pence' => null]) === 'To borrow', 'a card for a book to borrow says so');
$assert(book_spine_classes(['id' => 5, 'title' => 'Gender Outlaw']) === book_spine_classes(['id' => 5, 'title' => 'Gender Outlaw'])
    && preg_match('/^spine-c[0-7] spine-h[0-4] spine-w[0-3]$/', book_spine_classes(['id' => 9, 'title' => str_repeat('Long title ', 20)])) === 1, 'a book\'s spine looks the same every time and stays within the styles');

// The Booknook cat's breeds (users.cat_skin).
$assert(bookshelf_cat_skin(null) === 'tabby' && bookshelf_cat_skin(['cat_skin' => '']) === 'tabby' && bookshelf_cat_skin(['cat_skin' => 'nonsense']) === 'tabby'
    && bookshelf_cat_skin(['cat_skin' => 'siamese']) === 'siamese', 'visitors and unknown breeds get the grey tabby; a chosen breed is kept');
$catCss = (string) file_get_contents(dirname(__DIR__) . '/UPLOAD/css/style.css');
$missingSkins = array_filter(array_keys(BOOKSHELF_CAT_SKINS), fn ($skin) => $skin !== BOOKSHELF_CAT_DEFAULT && !str_contains($catCss, '.cat-skin-' . $skin . ' {'));
$assert($missingSkins === [], 'every cat breed has its colours in style.css (missing: ' . implode(', ', $missingSkins) . ')');
$assert(str_contains(bookshelf_cat('calico'), 'cat-skin-calico') && str_contains(bookshelf_cat('<script>'), 'cat-skin-tabby') && !str_contains(bookshelf_cat('<script>'), '<script>'),
    'the cat is drawn as the chosen breed, and anything else falls back to the tabby');
$assert(str_contains(bookshelf_cat('tabby', 'Pages'), '>Pages</text>') && !str_contains(bookshelf_cat('tabby', ''), 'cat-name')
    && str_contains(bookshelf_cat('tabby', '<b>Mx & Co</b>'), '&lt;b&gt;Mx &amp; Co&lt;/b&gt;') && !str_contains(bookshelf_cat('tabby', '<b>x</b>'), '<b>'),
    'the cat\'s name is shown (made safe), and nothing when it has none');
$assert(str_contains(bookshelf_cat_face('tuxedo'), 'cat-skin-tuxedo'), 'each breed has a face to choose it by');
$assert(max(array_map('strlen', array_keys(BOOKSHELF_CAT_SKINS))) <= 20, 'breed names fit users.cat_skin');
$assert(cat_shown_to(null, 'site') && cat_shown_to(['cat_where' => ''], 'site') && !cat_shown_to(['cat_where' => ''], 'site', false)
    && cat_shown_to(['cat_where' => 'booknook'], 'booknook') && !cat_shown_to(['cat_where' => 'booknook'], 'site')
    && !cat_shown_to(['cat_where' => 'off'], 'booknook') && !cat_shown_to(['cat_where' => 'off'], 'site'),
    'the cat shows where the member chose (everywhere, only the Booknook, or nowhere), and admins can keep it to the Booknook');
$allOn = static fn (string $key): bool => true;
$season = static fn (string $date, ?callable $on = null): string => bookshelf_cat_season(strtotime($date . ' 12:00'), $on ?? $allOn);
$assert($season('2026-12-19') === 'christmas' && $season('2026-12-01') === 'aids_day' && $season('2026-10-31') === 'halloween'
    && $season('2026-10-26') === 'intersex' && $season('2026-06-10') === 'pride' && $season('2026-03-31') === 'trans'
    && $season('2026-11-15') === 'trans' && $season('2026-11-20') === '' && $season('2026-08-01') === '' && $season('2026-09-23') === 'bi'
    && $season('2028-02-29') === 'lgbt_history', 'the cat dresses for the day, the week or the month, and not on the Trans Day of Remembrance');
$assert($season('2026-12-01', static fn (string $key): bool => $key !== 'aids_day') === 'christmas'
    && $season('2026-12-19', static fn (string $key): bool => $key !== 'christmas') === '', 'an outfit admins switched off isn\'t worn (the next one that fits is)');
$outfits = array_column(BOOKSHELF_CAT_SEASONS, 2);
$assert(array_diff($outfits, ['santa', 'witch', 'ribbon'], array_keys(BOOKSHELF_CAT_FLAGS)) === []
    && str_contains(bookshelf_cat_flag_gradient('bi'), 'stop-color="#d60270"'), 'every outfit is a hat, the ribbon or a known flag');
$assert(max(array_map('strlen', array_keys(BOOKSHELF_CAT_SEASONS))) <= 40, 'outfit settings have short names');
// The drawing holds every outfit; only the classes on the <svg> itself say which one is worn.
$catClasses = static fn (string $svg): string => preg_match('/<svg class="([^"]*)"/', $svg, $m) ? ' ' . $m[1] . ' ' : '';
$assert(str_contains($catClasses(bookshelf_cat_outfit_preview('halloween', 'black')), ' season-witch ')
    && str_contains($catClasses(bookshelf_cat_outfit_preview('bi')), ' flag-bi ')
    && str_contains($catClasses(bookshelf_cat_outfit_preview('pride')), ' cat-outfit-preview ')
    && !str_contains($catClasses(bookshelf_cat('tabby', '', '', [], false, '')), 'season-'),
    'admins see each outfit on the cat, and a cat can be shown wearing nothing');
$assert(site_cat_caption('{Cat} is keeping the sofa warm.', 'Pages') === 'Pages is keeping the sofa warm.'
    && site_cat_caption('{Cat} looked for {cat}.', '') === 'The cat looked for the cat.' && site_cat_caption('{Cat}!', '<i>') === '&lt;i&gt;!',
    'the cat\'s caption uses its name, or "the cat", made safe');
$twoCats = bookshelf_cat('tabby') . bookshelf_cat('ginger', '', 'box', ['peek', 'nonsense'], true);
$assert(preg_match_all('/id="cat-fur(-\d+)?"/', $twoCats) === 2 && count(array_unique(preg_match_all('/id="(cat-fur[^"]*)"/', $twoCats, $furIds) ? $furIds[1] : [])) === 2,
    'two cats on one page don\'t share gradient ids');
$assert(str_contains($twoCats, 'prop-box mood-peek') && !str_contains($twoCats, 'nonsense') && str_contains($twoCats, 'data-cat-greet')
    && !str_contains(bookshelf_cat('tabby', '', 'rocket'), 'prop-rocket'), 'only known props and moods reach the cat\'s classes');
$assert(isset(FEATURE_SWITCHES['site_cat']) && str_contains((string) file_get_contents(dirname(__DIR__) . '/UPLOAD/offline.html'), 'id="offline-cat"'),
    'admins can switch off the cat around the site, and the offline page has one');

// Drop-offs: collection codes are easy to read out and type back.
$dropCode = dropoff_new_code();
$assert(strlen($dropCode) === DROPOFF_CODE_LENGTH && dropoff_code_valid($dropCode) && strpbrk($dropCode, '01OIL') === false,
    'drop-off codes use only letters and numbers that can\'t be mixed up');
$assert(dropoff_code_valid('k7q m4t') && dropoff_code_valid('K7Q-M4T') && !dropoff_code_valid('K7QM4') && !dropoff_code_valid('K7QM40'),
    'a typed drop-off code can be in lower case, with a space or dash, but must be the right letters');
$assert(dropoff_code_display('K7QM4T') === 'K7Q M4T' && dropoff_code_display(null) === '', 'drop-off codes show in two halves');
$dropNow = (new DateTimeImmutable('2026-12-14 10:00', site_tz()))->getTimestamp();
$dropBy = dropoff_by_from_input('2026-12-15', $dropNow);
$assert($dropBy !== null && (new DateTimeImmutable($dropBy, new DateTimeZone('UTC')))->setTimezone(site_tz())->format('Y-m-d H:i') === '2026-12-15 20:00'
    && dropoff_by_from_input('2026-12-14', $dropNow) !== null && dropoff_by_from_input('2026-12-13', $dropNow) === null
    && dropoff_by_from_input('2027-03-01', $dropNow) === null && dropoff_by_from_input('2026-02-30', $dropNow) === null
    && dropoff_by_from_input('tomorrow', $dropNow) === null, 'a drop-off is left by 8pm on a real day from today to 60 days ahead');
$assert(is_dropoff(['handover' => 'dropoff']) && !is_dropoff(['handover' => 'meet']) && !is_dropoff([]),
    'plans from before drop-offs are meet-ups');

// Time-swap hours: forgiving input, tidy labels.
$assert(time_minutes_from_input('1.5') === 90 && time_minutes_from_input('1,5') === 90 && time_minutes_from_input('.5') === 30
    && time_minutes_from_input('1:30') === 90 && time_minutes_from_input(' 2 ') === 120 && time_minutes_from_input('0.33') === 20
    && time_minutes_from_input('10') === 600, 'time-swap hours take 1.5, 1,5, .5 or 1:30, rounded to 5 minutes');
$assert(time_minutes_from_input('0.1') === null && time_minutes_from_input('11') === null && time_minutes_from_input('') === null
    && time_minutes_from_input('.') === null && time_minutes_from_input('an hour') === null && time_minutes_from_input('1:75') === null,
    'time-swap hours under 15 minutes, over 10 hours or not a number are refused');
$assert(time_hours_label(90) === '1h 30m' && time_hours_label(45) === '45m' && time_hours_label(360) === '6h' && time_hours_label(0) === '0h',
    'time-swap hours read as 1h 30m, 45m or 6h');
$assert(time_balance_text(['gave' => 360, 'received' => 240]) === 'gave 6h · received 4h', 'the time-swap balance reads "gave 6h · received 4h"');

// Report outcome templates.
$assert(parse_report_note_templates("  Warned them \n\nWarned them\r\nNo   rule broken\n") === ['Warned them', 'No rule broken']
    && count(parse_report_note_templates(implode("\n", range(1, 30)))) === REPORT_NOTE_TEMPLATES_MAX
    && count(REPORT_NOTE_TEMPLATES) <= REPORT_NOTE_TEMPLATES_MAX, 'report note templates are tidied, kept unique and capped');

// Listing insights: tips only where they help, and at most three.
$noBench = ['more' => 0.0, 'fewer' => 0.0, 'more_n' => 0, 'fewer_n' => 0];
$insightStats = ['views' => 30, 'views_week' => 5, 'saves' => 0, 'enquirers' => 0, 'offers' => 0, 'photos' => 1, 'days_live' => 5];
$weakTips = listing_insight_tips(['kind' => 'sell', 'size' => '', 'description' => 'Top'], $insightStats, $noBench, true);
$assert(count($weakTips) === 3 && str_contains($weakTips[0], '3 or more photos') && str_contains($weakTips[0], 'Yours has 1.'),
    'a listing with one photo, no size and a short description gets three tips, photos first');
$goodTips = listing_insight_tips(['kind' => 'sell', 'size' => 'UK_12', 'description' => str_repeat('Lovely soft jumper. ', 6)],
    ['photos' => 4, 'enquirers' => 2] + $insightStats, $noBench, true);
$assert($goodTips === [], 'a full listing that people message gets no tips');
$benchTips = listing_insight_tips(['kind' => 'swap', 'size' => 'UK_12', 'description' => str_repeat('x', 100)],
    ['photos' => 2, 'enquirers' => 1] + $insightStats, ['more' => 0.6, 'fewer' => 0.3, 'more_n' => 40, 'fewer_n' => 40], false);
$assert(count($benchTips) === 1 && str_contains($benchTips[0], 'about 2.0 times as many'), 'the photo tip quotes the site\'s own figures when there are enough');
$assert(listing_insight_tips(['kind' => 'swap', 'size' => '', 'description' => str_repeat('x', 100)],
    ['photos' => 2, 'enquirers' => 1] + $insightStats, ['more' => 0.3, 'fewer' => 0.3, 'more_n' => 40, 'fewer_n' => 40], false) === [],
    'no photo tip when photos made no difference here');

// The impact page never shows small numbers that could pick someone out.
$impactTotals = ['rehomed' => 3, 'free' => 0, 'swapped' => 12, 'donated' => 2500, 'donations' => 2, 'hours' => 600, 'sessions' => 7];
$assert(impact_value('rehomed', $impactTotals) === 'Fewer than 5' && impact_value('free', $impactTotals) === '0'
    && impact_value('swapped', $impactTotals) === '12' && impact_value('rehomed', $impactTotals, true) === '3',
    'impact figures from 1 to 4 show as "Fewer than 5", except to the organisation itself');
$assert(impact_value('donated', $impactTotals) === 'Fewer than 5 donations' && impact_value('hours', $impactTotals) === '10',
    'impact money and hours are hidden by how many donations or sessions are behind them');
$assert(!array_key_exists('members', impact_measures(true)) && array_key_exists('members', impact_measures(false)),
    'an organisation\'s impact leaves out site-wide measures');

// The weekly admin summary.
$mondayMorning = (new DateTimeImmutable('2026-12-21 ' . sprintf('%02d', DAILY_JOB_HOUR) . ':05', site_tz()));
$thisWeek = $mondayMorning->format('o-W');
$assert(admin_digest_due($mondayMorning->getTimestamp(), '') && !admin_digest_due($mondayMorning->getTimestamp(), $thisWeek)
    && !admin_digest_due($mondayMorning->modify('-2 hours')->getTimestamp(), '2026-51')
    && admin_digest_due($mondayMorning->modify('+2 days')->getTimestamp(), '2026-51')
    && !admin_digest_due($mondayMorning->modify('-1 day')->getTimestamp(), '2026-51'),
    'the admin summary goes once a week, from Monday\'s daily-job hour, catching up later in the week if missed');
$digestSummary = ['new_members' => 1, 'new_listings' => 4, 'exchanges' => 0, 'members_waiting' => 2, 'listings_waiting' => 0,
    'organisations_waiting' => 0, 'open_reports' => 3, 'unclaimed_reports' => 1, 'oldest_report_days' => 5, 'failed_messages' => 0,
    'cron_running' => 1, 'health' => ['Worth a look: HTTPS'], 'update' => 'v9.9.9'];
$digest = admin_digest_text($digestSummary, 'Sam', 'Test Exchange', 'https://example.org/admin');
$assert(str_contains($digest, '- 1 new member') && str_contains($digest, '- 4 new listings') && str_contains($digest, '- 2 members to approve')
    && str_contains($digest, '3 open reports (1 not claimed by anyone), the oldest from 5 days ago') && !str_contains($digest, 'listings to review')
    && str_contains($digest, 'An update is available: v9.9.9.') && str_contains($digest, 'Worth a look: HTTPS')
    && !str_contains($digest, 'Cron isn') && str_contains($digest, 'https://example.org/admin'), 'the admin summary lists the week and only what needs doing');
$quiet = admin_digest_text(['members_waiting' => 0, 'open_reports' => 0, 'update' => '', 'health' => []] + $digestSummary, 'Sam', 'Test Exchange', 'x');
$assert(str_contains($quiet, 'Nothing is waiting for the team.') && str_contains($quiet, 'all clear'), 'a quiet week says so');

$assert(isset(FEATURE_SWITCHES['dropoffs'], FEATURE_SWITCHES['time_hours'], FEATURE_SWITCHES['listing_insights'], FEATURE_SWITCHES['impact_page'])
    && in_array('dropoff', MEMBER_NOTIFICATION_TYPES, true) && in_array('help_request', MEMBER_NOTIFICATION_TYPES, true)
    && in_array('time_hours', MEMBER_NOTIFICATION_TYPES, true), 'the new features have switches and notification types');

// Drop-off opening hours.
$assert(dropoff_days_label(DROPOFF_EVERY_DAY) === 'every day' && dropoff_days_label(0) === 'no days'
    && dropoff_days_label(31) === 'Mon–Fri' && dropoff_days_label(2 | 8 | 32) === 'Tue, Thu and Sat'
    && dropoff_days_label(1 | 2 | 4 | 64) === 'Mon–Wed and Sun', 'opening days read as "Mon–Fri" or a list');
$assert(dropoff_hours_label(['days' => DROPOFF_EVERY_DAY]) === ''
    && dropoff_hours_label(['days' => 31, 'opens' => '10:00:00', 'closes' => '16:00:00']) === 'Open Mon–Fri, 10:00–16:00'
    && dropoff_hours_label(['days' => DROPOFF_EVERY_DAY, 'closes' => '17:30']) === 'Open every day, until 17:30',
    'opening hours show only when they say something');
[$hDays, $hOpens, $hCloses, $hError] = dropoff_hours_from_input(['open_days' => ['1', '3', '9', 'x'], 'opens' => '09:30', 'closes' => '']);
$assert($hDays === (1 | 4) && $hOpens === '09:30' && $hCloses === null && $hError === '', 'opening hours are read from the form, ignoring junk days');
$assert(dropoff_hours_from_input(['opens' => '09:00'])[3] !== ''
    && dropoff_hours_from_input(['open_days' => ['1'], 'opens' => '9am'])[3] !== ''
    && dropoff_hours_from_input(['open_days' => ['1'], 'opens' => '16:00', 'closes' => '10:00'])[3] !== '',
    'opening hours need a day, real times, and closing after opening');
$weekdays = ['days' => 31];
$assert(dropoff_point_open_on($weekdays, '2026-12-14') && !dropoff_point_open_on($weekdays, '2026-12-19')
    && dropoff_point_open_on(['days' => DROPOFF_EVERY_DAY], '2026-12-20') && !dropoff_point_open_on($weekdays, 'soon'),
    'a weekday drop-off point is closed at the weekend');
$assert(dropoff_open_day_before($weekdays, '2026-12-20') === '2026-12-18' && dropoff_open_day_before($weekdays, '2026-12-16') === '2026-12-16'
    && dropoff_open_day_before(['days' => 0], '2026-12-16') === null, 'a closed day suggests the last open day before it');
$dropClose = dropoff_by_from_input('2026-12-15', $dropNow, '16:00:00');
$assert($dropClose !== null && (new DateTimeImmutable($dropClose, new DateTimeZone('UTC')))->setTimezone(site_tz())->format('H:i') === '16:00',
    'a drop-off is left by the point\'s closing time');

// Measurements.
$assert(measurement_mm('52') === 520 && measurement_mm('52,5') === 525 && measurement_mm('20.5', 'in') === 521
    && measurement_mm('20"') === 508 && measurement_mm('52cm', 'in') === 520 && measurement_mm('') === null
    && measurement_mm('about 50') === false && measurement_mm('-5') === false, 'measurements are read in cm or inches');
$assert(measurement_label(520) === '52 cm (20½ in)' && measurement_label(508) === '51 cm (20 in)', 'measurements show in both units');
[$mValues, $mErrors] = submitted_measurements(['meas_unit' => 'in', 'meas_chest' => '20', 'meas_waist' => 'wide', 'meas_inside_leg' => '2', 'meas_length' => ''], ['chest', 'waist', 'inside_leg', 'length', 'nonsense']);
$assert($mValues === ['chest' => 508, 'waist' => null, 'inside_leg' => null, 'length' => null]
    && isset($mErrors['waist'], $mErrors['inside_leg']) && !isset($mErrors['chest'], $mErrors['length']),
    'submitted measurements are checked for numbers and sensible sizes');
$assert(measurements_for('clothing', 'trousers') === ['waist', 'inside_leg', 'length'] && measurements_for('home', 'kitchen') === [],
    'each kind of clothing has its own measurements');
$memberMeas = member_measurements(['measurements' => encode_member_measurements(['chest' => 510, 'waist' => null, 'length' => 700])]);
$assert($memberMeas === ['chest' => 510] && member_measurements(['measurements' => '{bad']) === [] && member_measurements(null) === [],
    'only matchable saved measurements are kept');
$assert(measurements_fit(['chest' => 530, 'length' => 900], ['chest' => 510]) && !measurements_fit(['chest' => 540], ['chest' => 510])
    && !measurements_fit(['waist' => 400], ['chest' => 510]) && !measurements_fit(['chest' => 510, 'waist' => 300], ['chest' => 510, 'waist' => 400]),
    'a listing fits when every shared measurement is close, and it shares at least one');
$assert(listing_fits_measurements(['category' => 'clothing', 'meas_chest' => 520], ['measurements' => '{"chest":510}'])
    && !listing_fits_measurements(['category' => 'home', 'meas_chest' => 520], ['measurements' => '{"chest":510}']),
    'measurements only count for clothing and gear');
[$mSql, $mParams] = measurement_fit_filter(['measurements' => '{"chest":510}']);
$assert(str_contains($mSql, 'l.meas_chest BETWEEN ? AND ?') && $mParams === ['clothing', 'gear', 485, 535]
    && measurement_fit_filter([]) === ['', []], 'Fits me can search by measurements');

// Quiet hours.
$assert(quiet_time_inside('23:00', '22:00', '07:00') && quiet_time_inside('06:59:00', '22:00:00', '07:00:00')
    && !quiet_time_inside('07:00', '22:00', '07:00') && !quiet_time_inside('12:00', '22:00', '07:00')
    && quiet_time_inside('13:30', '13:00', '14:00') && !quiet_time_inside('14:00', '13:00', '14:00')
    && !quiet_time_inside('10:00', '10:00', '10:00'), 'quiet hours can cross midnight');
$assert(quiet_hours_label('22:00:00', '07:00:00') === '10pm to 7am' && quiet_hours_label('00:30', '12:45') === '12:30am to 12:45pm',
    'quiet hours read like "10pm to 7am"');
$assert(quiet_summary_text(1)[0] === '1 notification while it was quiet' && quiet_summary_text(4)[0] === '4 notifications while it was quiet',
    'the quiet hours summary counts what arrived');

// Word list testing.
$wordTest = word_list_test('Selling my spare syringes and a binder, plus some sparkly leggings', ['syringes', 'spa'], ['binder', 'legging']);
$assert($wordTest['banned'] === ['syringes'] && $wordTest['review'] === ['binder'] && in_array('spa', $wordTest['partial'], true)
    && in_array('legging', $wordTest['partial'], true) && !in_array('syringes', $wordTest['partial'], true),
    'the word list tester shows what would stop a listing, hold it for review, or only appears inside a longer word');

// Admin history labels, swap matches and the new switches.
$assert(admin_action_label('approve_member') === 'Approved member' && admin_action_label('something_new') === 'Something new',
    'staff actions have readable names');
$assert(swap_match_reasons([]) === '' && swap_match_reasons(['a']) === 'a' && swap_match_reasons(['a', 'b', 'c']) === 'a, b and c',
    'swap match reasons read as a list');
$assert(isset(FEATURE_SWITCHES['swap_matches'], FEATURE_SWITCHES['quiet_hours']), 'swap matches and quiet hours have switches');

// schema.sql is split on ';' after whole-line comments are removed, so an inline comment must never contain one.
$schemaBadLines = array_keys(array_filter(file(__DIR__ . '/../UPLOAD/database/schema.sql'),
    static fn (string $line): bool => !str_starts_with(ltrim($line), '--') && str_contains($line, '--') && str_contains(substr($line, strpos($line, '--')), ';')));
$assert($schemaBadLines === [], 'no inline comment in schema.sql contains a semicolon (line ' . implode(', ', array_map(static fn (int $n): int => $n + 1, $schemaBadLines)) . ')');

// Drop-off closures (closed for a while, such as over the holidays).
$closedPoint = ['days' => DROPOFF_EVERY_DAY, 'closed_from' => '2026-12-24', 'closed_until' => '2027-01-02'];
$assert(dropoff_closed_on($closedPoint, '2026-12-24') && dropoff_closed_on($closedPoint, '2027-01-02') && !dropoff_closed_on($closedPoint, '2027-01-03')
    && !dropoff_closed_on(['days' => DROPOFF_EVERY_DAY], '2026-12-25'), 'a closure covers its first and last days');
$assert(!dropoff_point_open_on($closedPoint, '2026-12-28') && dropoff_point_open_on($closedPoint, '2026-12-23')
    && dropoff_open_day_before($closedPoint, '2026-12-30') === '2026-12-23', 'a closed point can\'t be chosen, and the day before the closure is suggested');
$assert(dropoff_closure_label($closedPoint, '2026-12-20') === 'Closed 24 Dec to 2 Jan' && dropoff_closure_label($closedPoint, '2027-01-03') === ''
    && dropoff_closure_label(['closed_from' => '2026-12-25', 'closed_until' => '2026-12-25'], '2026-12-20') === 'Closed 25 Dec', 'closures read as "Closed 24 Dec to 2 Jan" until they\'re over');
$closeIn = dropoff_hours_from_input(['open_days' => ['1'], 'closed_from' => '2026-12-24', 'closed_until' => '2027-01-02']);
$assert($closeIn[3] === '' && $closeIn[4] === '2026-12-24' && $closeIn[5] === '2027-01-02'
    && dropoff_hours_from_input(['open_days' => ['1'], 'closed_from' => '2026-12-24'])[3] !== ''
    && dropoff_hours_from_input(['open_days' => ['1'], 'closed_from' => '2027-01-02', 'closed_until' => '2026-12-24'])[3] !== ''
    && dropoff_hours_from_input(['open_days' => ['1'], 'closed_from' => '2026-02-30', 'closed_until' => '2026-03-02'])[3] !== '',
    'a closure needs two real days, in order');

// Measurements on wanted posts.
$assert(wanted_measurement_keys('clothing', 'trousers') === ['waist', 'inside_leg'] && wanted_measurement_keys('clothing', '') === []
    && (wanted_measurements_for()['clothing/tops'] ?? null) === ['chest'] && (wanted_measurements_for()['clothing/dresses'] ?? null) === ['chest', 'waist'],
    'wanted posts ask only for measurements that are matched');
[$pairShared, $pairWithin] = measurement_pair_sql('w', 'l');
$assert(str_contains($pairShared, 'w.meas_waist IS NOT NULL AND l.meas_waist IS NOT NULL') && str_contains($pairWithin, 'l.meas_chest BETWEEN w.meas_chest - 25 AND w.meas_chest + 25')
    && !str_contains($pairWithin, 'meas_length') && !str_contains($pairWithin, 'ABS('), 'wanted posts and listings are compared on shared measurements');

// Swap match alerts, undo messages and tooltips.
$assert(swap_match_seen_ids(['swap_match_seen' => '4,9,x,,12']) === [4, 9, 12] && swap_match_seen_ids([]) === [], 'members already told about are remembered');
$assert(in_array('swap_match', MEMBER_NOTIFICATION_TYPES, true) && isset(NOTIFICATION_ICONS['swap_match']) && push_category_for_tag('wanted-swap-match') === 'wanted',
    'swap match alerts have a notification type and a push category');
$_SESSION = [];
flash_undo('Archived.', 'conversation-action', ['action' => 'unarchive', 'conv' => ['1-2', '3-4']]);
$undoBar = take_flash_undo();
$assert(($undoBar['action'] ?? '') === 'conversation-action' && $undoBar['fields']['conv'] === ['1-2', '3-4'] && take_flash_undo() === null,
    'an Undo message shows once');
flash_undo('Nope.', 'https://example.com/', []);
$assert(take_flash_undo() === null, 'Undo only ever posts to a page on this site');
$tipHtml = tip_label('Live', 'Anyone can see it.', 'my-listing-status status-active');
$assert(str_contains($tipHtml, 'class="tipped my-listing-status status-active" data-tip>Live<span class="tip" role="tooltip"> Anyone can see it.</span>')
    && !str_contains($tipHtml, 'tabindex') && str_contains(tip_label('a', 'b', '', true), 'tabindex="0"'), 'tooltips have one shape everywhere');
// ("was £12" uses tip_label() too, but money() needs the site config, which these checks don't load.)

// Launch countdown (prelaunch_lib.php).
$londonTz = new DateTimeZone('Europe/London');
$assert(prelaunch_parse_time('2027-01-04T09:00', $londonTz) === gmmktime(9, 0, 0, 1, 4, 2027)
    && prelaunch_parse_time('2027-07-04T09:00', $londonTz) === gmmktime(8, 0, 0, 7, 4, 2027), 'the launch time is read in the site\'s time zone, summer time included');
$assert(prelaunch_parse_time('2027-02-31T09:00', $londonTz) === null && prelaunch_parse_time('', $londonTz) === null
    && prelaunch_parse_time('soon', $londonTz) === null, 'dates that don\'t exist aren\'t accepted as a launch time');
$assert(prelaunch_parse_time(PRELAUNCH_DEFAULT_TIME, $londonTz) !== null, 'the launch time offered before one is saved is a real one');
$assert(prelaunch_countdown(4 * 86400 + 3 * 3600 + 2 * 60 + 1) === ['days' => 4, 'hours' => 3, 'minutes' => 2, 'seconds' => 1]
    && prelaunch_countdown(-5) === ['days' => 0, 'hours' => 0, 'minutes' => 0, 'seconds' => 0], 'the countdown splits into days, hours, minutes and seconds, and stops at 0');
$launchCode = prelaunch_code('confirm', 7, 'a@example.test', 'secret');
$assert($launchCode === prelaunch_code('confirm', 7, 'a@example.test', 'secret') && $launchCode !== prelaunch_code('leave', 7, 'a@example.test', 'secret')
    && $launchCode !== prelaunch_code('confirm', 8, 'a@example.test', 'secret') && $launchCode !== prelaunch_code('confirm', 7, 'a@example.test', 'other'),
    'launch list links only work for their own purpose, person and site');
$assert(prelaunch_page_open('login') && prelaunch_page_open('launch') && prelaunch_page_open('cron') && prelaunch_page_open('privacy')
    && !prelaunch_page_open('index') && !prelaunch_page_open('account') && prelaunch_page_open('account', true) && !prelaunch_page_open('listing-form', true) && !prelaunch_page_open('listing'), 'before launch visitors can log in and read the policies, people who pre-registered can open their account too, and nobody can browse');
foreach (array_merge(PRELAUNCH_OPEN_PAGES, PRELAUNCH_ACCOUNT_PAGES) as $openPage) {
    $assert(is_file(__DIR__ . '/../UPLOAD/' . $openPage . '.php'), "the page open before launch exists: {$openPage}");
}

fwrite(STDOUT, "Passed {$checks} regression checks.\n");
