<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Run from the command line.\n");
}

require __DIR__ . '/../lib/core/helpers.php';
require __DIR__ . '/../lib/listings/categories.php';
require __DIR__ . '/../lib/members/safety_lib.php';
require __DIR__ . '/../lib/members/mute_lib.php';
require __DIR__ . '/../lib/community/announcement_lib.php';
require __DIR__ . '/../lib/community/stats_lib.php';
require __DIR__ . '/../lib/community/conversation_lib.php';
require __DIR__ . '/../lib/community/checkin_lib.php';
require __DIR__ . '/../lib/core/layout.php';
require __DIR__ . '/../lib/members/moderation_lib.php';
require __DIR__ . '/../lib/core/markdown_lib.php';
require __DIR__ . '/../lib/listings/house_rules.php';
require __DIR__ . '/../lib/core/health_lib.php';
require __DIR__ . '/../lib/community/meetup_lib.php';
require __DIR__ . '/../lib/listings/saved_search_lib.php';
require __DIR__ . '/../lib/listings/size_lib.php';
require __DIR__ . '/../lib/notify/push_lib.php';
require __DIR__ . '/../lib/notify/notification_lib.php';
require __DIR__ . '/../lib/core/image_meta_lib.php';
require __DIR__ . '/../lib/members/twofa_lib.php';
require __DIR__ . '/../lib/notify/mail_lib.php';
require __DIR__ . '/../lib/members/webauthn_lib.php';
require __DIR__ . '/../lib/core/updates_lib.php';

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
    $assert(is_file(dirname(__DIR__) . '/' . $legacyRequired), "older updaters need {$legacyRequired} in every release, so it must not be moved or deleted");
}
foreach (['admin.php', 'bootstrap.php', 'database/schema.sql', 'lib/core/updates_lib.php'] as $currentRequired) {
    $assert(is_file(dirname(__DIR__) . '/' . $currentRequired), "the current updater needs {$currentRequired} in every release");
}

/* Result names in SQL mustn't be table names: the demo renames every table name in a query
   (FROM messages -> FROM demo_messages), aliases included, so code reading the result breaks. */
preg_match_all('/CREATE TABLE IF NOT EXISTS\s+(\w+)/', (string) file_get_contents(dirname(__DIR__) . '/database/schema.sql'), $schemaTables);
$tableAlternation = implode('|', $schemaTables[1]);
$clashes = [];
foreach (array_merge(glob(dirname(__DIR__) . '/*.php'), glob(dirname(__DIR__) . '/lib/*/*.php'), glob(dirname(__DIR__) . '/tools/*.php')) as $codeFile) {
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

fwrite(STDOUT, "Passed {$checks} regression checks.\n");
