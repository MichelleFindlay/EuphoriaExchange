<?php
declare(strict_types=1);

/*
 * Site-wide announcements: short notices from admins ("The swap meet has moved to the
 * library this Saturday") shown at the top of every page until they end or the visitor
 * dismisses them. Dismissals are remembered in a cookie on that device only, so nothing
 * about who read what is stored on the server. Admins can also send one as a push alert.
 */

const ANNOUNCEMENT_COOKIE = 'dismissed_notices';
const ANNOUNCEMENT_MAX_SHOWN = 3;

/** Announcement ids this browser has dismissed. */
function dismissed_announcement_ids(): array
{
    $raw = is_string($_COOKIE[ANNOUNCEMENT_COOKIE] ?? null) ? $_COOKIE[ANNOUNCEMENT_COOKIE] : '';
    return array_values(array_unique(array_filter(array_map('intval', explode('.', $raw)), static fn (int $id): bool => $id > 0)));
}

/** Remembers a dismissal in the cookie (keeps the 20 most recent). */
function dismiss_announcement(int $id): void
{
    $ids = array_slice(array_values(array_unique([$id, ...dismissed_announcement_ids()])), 0, 20);
    setcookie(ANNOUNCEMENT_COOKIE, implode('.', $ids), [
        'expires' => time() + 365 * 86400,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => false, // app.js updates it when the dismiss button is used without reloading
        'samesite' => 'Lax',
    ]);
}

/** The announcements to show on this page for this visitor. */
function current_announcements(?array $user): array
{
    try {
        $rows = db()->query(
            'SELECT id, body, link_url, audience FROM announcements
             WHERE active = 1 AND (ends_at IS NULL OR ends_at > UTC_TIMESTAMP())
             ORDER BY created_at DESC, id DESC LIMIT 10'
        )->fetchAll();
    } catch (PDOException) {
        return []; // e.g. while the database is being upgraded
    }
    $member = $user !== null && is_approved($user);
    $dismissed = dismissed_announcement_ids();
    $rows = array_filter($rows, static fn (array $a): bool => ($a['audience'] === 'everyone' || $member)
        && !in_array((int) $a['id'], $dismissed, true));
    return array_slice(array_values($rows), 0, ANNOUNCEMENT_MAX_SHOWN);
}

/**
 * Checks an announcement's optional link: a page on this site ("meetups", "listing?id=3")
 * or a full https:// address. Returns the cleaned link, '' for none, or null if invalid.
 */
function clean_announcement_link(string $link): ?string
{
    $link = trim($link);
    if ($link === '') {
        return '';
    }
    if (preg_match('~^https://[^\s<>"\'\\\\]+$~i', $link) && filter_var($link, FILTER_VALIDATE_URL)) {
        return mb_substr($link, 0, 300);
    }
    $local = ltrim($link, '/');
    if (preg_match('~^[a-z0-9_\-]+(\?[^\s<>"\'\\\\]*)?(#[a-z0-9_\-]*)?$~i', $local)) {
        return mb_substr($local, 0, 300);
    }
    return null;
}

/**
 * Sends an announcement as a push alert to every approved member with push turned on.
 * Discreet mode is applied per member by send_push_to_user(). Returns how many members it went to.
 */
function push_announcement(array $announcement): int
{
    $url = $announcement['link_url'] !== '' && !str_starts_with($announcement['link_url'], 'https://')
        ? $announcement['link_url'] : './';
    $verifiedSql = email_verification_required() ? ' AND u.email_verified_at IS NOT NULL' : '';
    $ids = db()->query(
        "SELECT DISTINCT p.user_id FROM push_subscriptions p JOIN users u ON u.id = p.user_id
         WHERE u.approval = 'approved' AND u.is_banned = 0{$verifiedSql}"
    )->fetchAll(PDO::FETCH_COLUMN);
    $sent = 0;
    foreach ($ids as $userId) {
        if (send_push_to_user((int) $userId, site_name(), mb_strimwidth($announcement['body'], 0, 200, '…'),
            $url, 'announcement-' . (int) $announcement['id'])) {
            $sent++;
        }
    }
    db()->prepare('UPDATE announcements SET pushed_at = UTC_TIMESTAMP() WHERE id = ?')->execute([(int) $announcement['id']]);
    return $sent;
}
