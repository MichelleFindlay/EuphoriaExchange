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

$escapeText = static function (string $text): string {
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\,', '\\n'], $text);
};
$foldLine = static function (string $line): string {
    $result = '';
    $continuation = false;
    while (strlen($line) > ($continuation ? 74 : 75)) {
        $chunk = mb_strcut($line, 0, $continuation ? 74 : 75, 'UTF-8');
        $result .= ($continuation ? "\r\n " : '') . $chunk;
        $line = substr($line, strlen($chunk));
        $continuation = true;
    }
    return $result . ($continuation ? "\r\n " : '') . $line . "\r\n";
};
$formatDateTime = static fn (DateTimeImmutable $value): string => $value
    ->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
$lines = [
    'BEGIN:VCALENDAR',
    'VERSION:2.0',
    'PRODID:-//Euphoria Exchange//Swap Events//EN',
    'CALSCALE:GREGORIAN',
    'METHOD:PUBLISH',
    'BEGIN:VEVENT',
    'UID:meetup-' . $id . '-' . str_replace('-', '', $date) . '@euphoriaexchange',
    'DTSTAMP:' . gmdate('Ymd\THis\Z'),
    'SUMMARY:' . $escapeText((string) $meetup['name']),
    'LOCATION:' . $escapeText((string) $meetup['location']),
    'DESCRIPTION:' . $escapeText((string) $meetup['description']),
];
if ($occurrence['all_day']) {
    $lines[] = 'DTSTART;VALUE=DATE:' . $occurrence['start']->format('Ymd');
    $lines[] = 'DTEND;VALUE=DATE:' . $occurrence['end']->format('Ymd');
} else {
    $lines[] = 'DTSTART:' . $formatDateTime($occurrence['start']);
    $lines[] = 'DTEND:' . $formatDateTime($occurrence['end']);
}
$lines[] = 'END:VEVENT';
$lines[] = 'END:VCALENDAR';
$calendar = implode('', array_map($foldLine, $lines));

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="euphoria-event-' . $id . '-' . $date . '.ics"');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
echo $calendar;
