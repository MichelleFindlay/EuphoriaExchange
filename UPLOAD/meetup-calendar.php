<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

if (!can_view_meetups()) {
    require_login('Events & places are only available to members. Please log in or join.');
}
require_member_if_locked();

$id = (int) ($_GET['id'] ?? 0);
$date = input($_GET, 'date', 10);
$stmt = db()->prepare('SELECT * FROM meetups WHERE id = ? AND active = 1 AND kind = \'event\'');
$stmt->execute([$id]);
$meetup = $stmt->fetch();
$occurrence = $meetup ? meetup_occurrence($meetup, $date) : null;
if (!$meetup || !$occurrence) {
    http_response_code(404);
    exit('That upcoming event occurrence could not be found.');
}

$calendar = ics_calendar(
    'meetup-' . $id . '-' . str_replace('-', '', $date) . '@euphoriaexchange',
    (string) $meetup['name'], (string) $meetup['location'], (string) $meetup['description'],
    $occurrence['start'], $occurrence['end'], (bool) $occurrence['all_day']
);

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="euphoria-event-' . $id . '-' . $date . '.ics"');
header('Cache-Control: no-store, private');
echo $calendar;
