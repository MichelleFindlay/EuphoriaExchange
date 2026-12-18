<?php
declare(strict_types=1);

/*
 * Photos in private messages ("here's the label", "here's the stain").
 *
 * They're stored exactly like listing photos (store_photo(): resized, recompressed and with
 * hidden metadata such as location removed), and photo.php only shows them to the two members
 * in the conversation, or to admins and moderators once the message has been reported.
 * Brand-new accounts can't send them, like links and phone numbers (see scam_lib.php).
 */

const MESSAGE_PHOTOS_MAX = 3;   // photos per message
const MESSAGE_PHOTO_ALT_MAX = 250;

/**
 * The photos picked in the message form's photo rows, each with its description (for screen
 * readers): [['file' => one $_FILES entry, 'alt' => text], ...]. Empty rows are skipped.
 */
function message_photo_uploads(): array
{
    $f = $_FILES['message_photos'] ?? null;
    if (!is_array($f) || !is_array($f['name'] ?? null)) {
        return [];
    }
    $alts = is_array($_POST['message_photo_alt'] ?? null) ? $_POST['message_photo_alt'] : [];
    $uploads = [];
    foreach (array_keys($f['name']) as $i) {
        if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $alt = is_string($alts[$i] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $alts[$i])) : '';
        $uploads[] = [
            'file' => ['name' => $f['name'][$i], 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i],
                       'error' => $f['error'][$i], 'size' => $f['size'][$i]],
            'alt' => mb_substr($alt, 0, MESSAGE_PHOTO_ALT_MAX),
        ];
    }
    return $uploads;
}

/** What an inbox preview or report shows for a message: its text, or "Photo" when it's only photos. */
function message_preview_text(string $body): string
{
    return $body !== '' ? $body : '📷 Photo';
}

/** Why this member can't attach these photos, or '' if they can. */
function message_photo_problem(array $user, int $count): string
{
    if ($count === 0) {
        return '';
    }
    if ($count > MESSAGE_PHOTOS_MAX) {
        return 'You can send up to ' . MESSAGE_PHOTOS_MAX . ' photos in one message.';
    }
    if (!is_admin($user) && !is_moderator($user) && account_is_new($user)) {
        return "For everyone's safety, new accounts can't send photos in messages for their first " . site_limit('new_account_days') . ' days. '
            . 'You can describe it in words for now, or show it when you meet.';
    }
    return '';
}

/** Adds stored photos to a message, in the order given: [['file' => name, 'alt' => description], ...]. */
function save_message_photos(int $messageId, array $photos): void
{
    $insert = db()->prepare('INSERT INTO message_photos (message_id, file, alt_text, position) VALUES (?, ?, ?, ?)');
    foreach (array_values($photos) as $i => $photo) {
        $insert->execute([$messageId, (string) $photo['file'], mb_substr((string) ($photo['alt'] ?? ''), 0, MESSAGE_PHOTO_ALT_MAX), $i]);
    }
}

/** Photos for these messages: [message id => [['file' => …, 'alt' => …], ...]], in order. */
function message_photos_for(array $messageIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $messageIds))));
    if (!$ids) {
        return [];
    }
    $stmt = db()->prepare('SELECT message_id, file, alt_text FROM message_photos WHERE message_id IN ('
        . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY message_id, position, id');
    $stmt->execute($ids);
    $byMessage = [];
    foreach ($stmt->fetchAll() as $row) {
        $byMessage[(int) $row['message_id']][] = ['file' => (string) $row['file'], 'alt' => (string) $row['alt_text']];
    }
    return $byMessage;
}

/** A photo's text for screen readers: its description, or "Photo 1 of 2 from Sam". */
function message_photo_alt(array $photo, int $index, int $count, string $senderName): string
{
    $alt = trim((string) ($photo['alt'] ?? ''));
    return $alt !== '' ? $alt : 'Photo ' . ($count > 1 ? ($index + 1) . ' of ' . $count . ' ' : '') . 'from ' . $senderName;
}

/** The photo links under a message (the same markup app.js builds for new messages). */
function render_message_photos(array $photos, string $senderName): string
{
    if (!$photos) {
        return '';
    }
    $count = count($photos);
    // Photos and GIFs open in the site's photo viewer (one set per message), not a new window;
    // without JavaScript the link still shows the photo itself.
    $group = 'message-' . substr(hash('sha256', (string) $photos[array_key_first($photos)]['file']), 0, 12);
    $html = '<div class="message-photos">';
    foreach (array_values($photos) as $i => $photo) {
        $file = (string) $photo['file'];
        $alt = message_photo_alt($photo, $i, $count, $senderName);
        $html .= '<a href="' . e((string) photo_url($file)) . '" data-lightbox="' . e($group) . '">'
            . '<img src="' . e((string) photo_thumb_url($file)) . '" alt="' . e($alt) . '" loading="lazy"></a>';
    }
    return $html . '</div>';
}

/** The photos as the message poll sends them to app.js ('alt' is '' when there's no description). */
function message_photos_json(array $photos): array
{
    return array_map(static fn (array $photo): array => [
        'thumb' => (string) photo_thumb_url((string) $photo['file']),
        'full' => (string) photo_url((string) $photo['file']),
        'alt' => (string) $photo['alt'],
    ], array_values($photos));
}

/**
 * Whether this viewer may see a photo sent in a message: they sent or received it, or they
 * moderate and someone has reported the message. Returns null if the file isn't a message photo.
 */
function message_photo_allowed(string $file, ?array $viewer): ?bool
{
    $stmt = db()->prepare(
        'SELECT m.id, m.sender_id, m.recipient_id FROM message_photos p JOIN messages m ON m.id = p.message_id WHERE p.file = ?'
    );
    $stmt->execute([$file]);
    $rows = $stmt->fetchAll();
    if (!$rows) {
        return null;
    }
    if ($viewer === null) {
        return false;
    }
    $viewerId = (int) $viewer['id'];
    foreach ($rows as $row) {
        if ($viewerId === (int) $row['sender_id'] || $viewerId === (int) $row['recipient_id']) {
            return true;
        }
        // The people running an organisation see the photos in its shared inbox.
        if (function_exists('acts_for') && (acts_for($viewer, (int) $row['sender_id']) || acts_for($viewer, (int) $row['recipient_id']))) {
            return true;
        }
        if (can_moderate($viewer)) {
            $reported = db()->prepare('SELECT 1 FROM member_reports WHERE message_id = ? LIMIT 1');
            $reported->execute([(int) $row['id']]);
            if ($reported->fetchColumn()) {
                return true;
            }
        }
    }
    return false;
}

/** Files of every photo in messages this member sent or received (for deleting their account). */
function message_photo_files_for_member(int $userId): array
{
    $stmt = db()->prepare(
        'SELECT p.file FROM message_photos p JOIN messages m ON m.id = p.message_id WHERE m.sender_id = ?
         UNION SELECT p.file FROM message_photos p JOIN messages m ON m.id = p.message_id WHERE m.recipient_id = ?'
    );
    $stmt->execute([$userId, $userId]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}
