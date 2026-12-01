<?php
declare(strict_types=1);

require __DIR__ . '/../lib/helpers.php';
require __DIR__ . '/../lib/categories.php';
require __DIR__ . '/../lib/safety_lib.php';
require __DIR__ . '/../lib/meetup_lib.php';
require __DIR__ . '/../lib/saved_search_lib.php';
require __DIR__ . '/../lib/size_lib.php';
require __DIR__ . '/../lib/push_lib.php';
require __DIR__ . '/../lib/notification_lib.php';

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

fwrite(STDOUT, "Passed {$checks} regression checks.\n");
