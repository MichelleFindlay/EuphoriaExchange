<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * "Add to calendar" for a meet-up two members have agreed in a conversation: a calendar file
 * (.ics) with the time, the place and a safety reminder. Only the two people in the plan can
 * download it, and only once it's been accepted.
 */
$user = require_login();
$me = (int) $user['id'];
$stmt = db()->prepare(
    "SELECT p.*, l.title, a.display_name AS proposer_name, b.display_name AS recipient_name
     FROM meetup_proposals p
     JOIN listings l ON l.id = p.listing_id
     JOIN users a ON a.id = p.proposer_id
     JOIN users b ON b.id = p.recipient_id
     WHERE p.id = ? AND (p.proposer_id = ? OR p.recipient_id = ?) AND p.status IN ('accepted', 'completed')"
);
$stmt->execute([(int) ($_GET['id'] ?? 0), $me, $me]);
$plan = $stmt->fetch();
if (!$plan) {
    http_response_code(404);
    exit('That meet-up plan could not be found.');
}

$otherName = (int) $plan['proposer_id'] === $me ? (string) $plan['recipient_name'] : (string) $plan['proposer_name'];
$otherId = (int) $plan['proposer_id'] === $me ? (int) $plan['recipient_id'] : (int) $plan['proposer_id'];
$start = new DateTimeImmutable((string) $plan['starts_at'], new DateTimeZone('UTC'));
$calendar = ics_calendar(
    'meetup-plan-' . (int) $plan['id'] . '@euphoriaexchange',
    'Meet ' . $otherName . ': ' . $plan['title'],
    (string) $plan['location'],
    'Meet-up with ' . $otherName . ' about “' . $plan['title'] . '”, arranged on ' . site_name() . ".\n"
        . 'Your conversation: ' . site_url('messages?listing=' . (int) $plan['listing_id'] . '&with=' . $otherId) . "\n\n"
        . 'Meet somewhere public, tell a friend where you\'re going, and trust your instincts: it\'s fine to leave.',
    $start,
    $start->modify('+1 hour'), // plans have a start time only; an hour is a sensible block
    false,
    'Meet-ups'
);

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="meetup-' . (int) $plan['id'] . '.ics"');
header('Cache-Control: no-store, private');
echo $calendar;
