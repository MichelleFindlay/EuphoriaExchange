<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$user = require_login();
if (!is_post()) {
    http_response_code(405);
    header('Allow: POST');
    exit('Use the event RSVP form.');
}
verify_csrf();

$id = (int) ($_POST['meetup_id'] ?? 0);
$date = input($_POST, 'event_date', 10);
$action = input($_POST, 'action', 10);
$parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, site_tz());
$stmt = db()->prepare('SELECT * FROM meetups WHERE id = ?');
$stmt->execute([$id]);
$meetup = $stmt->fetch();
if (!$meetup || $meetup['kind'] !== 'event' || !$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
    http_response_code(404);
    exit('That event occurrence could not be found.');
}

if ($action === 'cancel') {
    db()->prepare('DELETE FROM meetup_rsvps WHERE meetup_id = ? AND event_date = ? AND user_id = ?')
        ->execute([$id, $date, $user['id']]);
    flash('success', 'Your RSVP was cancelled.');
} elseif ($action === 'going') {
    $nextDate = $meetup['active'] ? meetup_next($meetup)?->format('Y-m-d') : null;
    $occurrence = $nextDate === $date ? meetup_occurrence($meetup, $date) : null;
    if (!$occurrence) {
        flash('error', 'That event occurrence is no longer available for RSVP.');
        redirect('meetups#event-' . $id);
    }
    try {
        db()->prepare('INSERT INTO meetup_rsvps (meetup_id, event_date, user_id) VALUES (?, ?, ?)')
            ->execute([$id, $date, $user['id']]);
    } catch (PDOException $ex) {
        if ($ex->getCode() !== '23000' || !meetup_rsvp_is_going($id, $date, (int) $user['id'])) {
            throw $ex;
        }
    }
    flash('success', 'You are going to ' . $meetup['name'] . '.');
} else {
    http_response_code(400);
    exit('Choose whether to RSVP or cancel.');
}

redirect('meetups#event-' . $id);
