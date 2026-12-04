<?php
declare(strict_types=1);

/** Accessibility options a visitor can switch on (kept in the "a11y" cookie). */
const A11Y_OPTIONS = ['text-lg', 'text-xl', 'contrast', 'readable', 'links', 'spacing', 'motion'];

/** A small donation box icon (a box with a coin going into the slot and a heart), coloured like the text around it. */
function donation_box_icon(): string
{
    return '<svg class="icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false" '
        . 'fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
        . '<circle cx="12" cy="6" r="3"/>'                                                         // coin dropping in
        . '<path d="M8.5 10H4a1 1 0 0 0-1 1v9a1 1 0 0 0 1 1h16a1 1 0 0 0 1-1v-9a1 1 0 0 0-1-1h-4.5"/>' // box, with a gap for the slot
        . '<path d="M12 18.5l-2.6-2.5a1.6 1.6 0 0 1 2.6-1.9 1.6 1.6 0 0 1 2.6 1.9z" fill="currentColor" stroke-width="1"/>' // heart
        . '</svg>';
}

/** A small key icon for passkey buttons, coloured like the text around it. */
function passkey_icon(): string
{
    return '<svg class="icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false" '
        . 'fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
        . '<circle cx="8" cy="15" r="4"/><path d="M10.8 12.2L19 4"/><path d="M16 7l2.5 2.5"/><path d="M14 9l2 2"/></svg>';
}

/** A small envelope icon for email actions. */
function email_icon(): string
{
    return '<svg class="icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false" '
        . 'fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
        . '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>';
}

/** Where the quick exit button goes (set in admin → Settings). */
function exit_url(): string
{
    $url = setting('exit_url') ?? '';
    return $url !== '' ? $url : 'https://www.bbc.co.uk/weather';
}

function render_header(string $title): void
{
    $user = current_user();
    // Unread messages and notifications in one query. (The result names mustn't be table
    // names: the demo renames every table name in a query to its demo_ copy.)
    $unread = $unreadNotifications = 0;
    if ($user) {
        $counts = db()->prepare(
            'SELECT (SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL) AS unread_messages,
                    (SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL) AS unread_notifications'
        );
        $counts->execute([(int) $user['id'], (int) $user['id']]);
        $row = $counts->fetch() ?: [];
        $unread = (int) ($row['unread_messages'] ?? 0);
        $unreadNotifications = (int) ($row['unread_notifications'] ?? 0);
    }
    $site = site_name();
    $siteLogo = photo_thumb_url(setting('site_logo'));
    // Light/dark choice from the toggle (no cookie = follow the device setting).
    $theme = in_array($_COOKIE['theme'] ?? '', ['light', 'dark'], true) ? $_COOKIE['theme'] : '';
    // Accessibility choices, applied as classes so the page renders correctly straight away.
    $a11y = array_values(array_intersect(explode(',', is_string($_COOKIE['a11y'] ?? null) ? $_COOKIE['a11y'] : ''), A11Y_OPTIONS));
    $htmlClass = implode(' ', array_map(fn ($o) => 'a11y-' . $o, $a11y));
    $page = basename($_SERVER['SCRIPT_NAME'] ?? '', '.php');
    // Drafts the browser can forget now they've been saved (see "drafts" in js/app.js).
    $clearDrafts = array_values(array_filter(is_array($_SESSION['clear_drafts'] ?? null) ? $_SESSION['clear_drafts'] : [],
        static fn ($k): bool => is_string($k) && (bool) preg_match('/^[a-z]+:\d+:[a-z0-9]+$/', $k)));
    unset($_SESSION['clear_drafts']);
    $announcements = current_announcements($user);
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    $here = ($page === 'index' || $page === '' ? './' : $page) . ($qs !== '' ? '?' . $qs : '');
    $nav = function (string $href, string $label, string $extra = '') use ($page): string {
        $current = $page === ($href === './' ? 'index' : $href) ? ' aria-current="page"' : '';
        $mobileLabels = [
            './' => 'Shop',
            'wanted' => 'Wants',
            'meetups' => 'Events',
            'listing-form' => '+ List',
            'my-listings' => 'Listings',
        ];
        $mobileLabel = $mobileLabels[$href] ?? null;
        $class = $mobileLabel === null ? '' : ' class="nav-compact"';
        $labelMarkup = $mobileLabel === null
            ? e($label)
            : '<span class="nav-label-full">' . e($label) . '</span><span class="nav-label-mobile">' . e($mobileLabel) . '</span>';
        return '<a href="' . e($href) . '"' . $class . $current . '>' . $labelMarkup . $extra . '</a>';
    };
    ?>
<!doctype html>
<html lang="en-GB"<?= $theme ? ' data-theme="' . $theme . '"' : '' ?><?= $htmlClass !== '' ? ' class="' . e($htmlClass) . '"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet, noimageindex">
    <meta name="theme-color" content="#6242a6">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="<?= e($site) ?>">
    <title><?= e($title === '' ? $site : $title . ' · ' . $site) ?></title>
    <link rel="icon" href="<?= e($siteLogo ?? 'icons/icon-192.png') ?>">
    <link rel="manifest" href="pwa/manifest.webmanifest">
    <link rel="apple-touch-icon" href="icons/apple-touch-icon.png">
    <?php if ($clearDrafts): ?><meta name="clear-drafts" content="<?= e(implode(' ', $clearDrafts)) ?>"><?php endif; ?>
    <link rel="stylesheet" href="css/style.css?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/css/style.css') ?>">
    <script src="js/app.js?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/js/app.js') ?>" defer></script>
</head>
<body>
<a class="skip-link" href="#main">Skip to main content</a>

<div class="side-widget" role="region" aria-label="Site controls">
    <a class="exit-button" id="quick-exit" href="<?= e(exit_url()) ?>" rel="noreferrer"
       title="Leave this site quickly. You can also press Esc twice.">
        <span aria-hidden="true" class="exit-icon">&#x2715;</span>
        <span class="exit-label">Exit site</span>
        <span class="sr-only">: leave this site quickly. You can also press the Escape key twice.</span>
    </a>
</div>

<div class="a11y-panel" id="a11y-panel" role="dialog" aria-modal="true" aria-labelledby="a11y-title" hidden>
    <div class="a11y-panel-head">
        <h2 id="a11y-title">Accessibility</h2>
        <button type="button" class="a11y-close" id="a11y-close" aria-label="Close accessibility options">&#x2715;</button>
    </div>
    <fieldset>
        <legend>Text size</legend>
        <div class="radio-row">
            <?php $size = in_array('text-xl', $a11y, true) ? 'text-xl' : (in_array('text-lg', $a11y, true) ? 'text-lg' : ''); ?>
            <?php foreach (['' => 'Default', 'text-lg' => 'Large', 'text-xl' => 'Extra large'] as $val => $label): ?>
                <label class="radio"><input type="radio" name="a11y-size" value="<?= e($val) ?>" <?= $size === $val ? 'checked' : '' ?>> <?= e($label) ?></label>
            <?php endforeach; ?>
        </div>
    </fieldset>
    <?php foreach ([
        'contrast' => ['High contrast', 'Stronger colours and borders'],
        'readable' => ['Easier-to-read font', 'Plainer letters with more space between them'],
        'links'    => ['Underline all links', 'Makes links easier to spot'],
        'spacing'  => ['More line spacing', 'More room between lines and paragraphs'],
        'motion'   => ['Reduce motion', 'Turns off animations and movement'],
    ] as $opt => [$label, $hint]): ?>
        <label class="check"><input type="checkbox" name="a11y-<?= e($opt) ?>" value="<?= e($opt) ?>" <?= in_array($opt, $a11y, true) ? 'checked' : '' ?>>
            <span><strong><?= e($label) ?></strong><br><span class="hint"><?= e($hint) ?></span></span></label>
    <?php endforeach; ?>
    <button type="button" class="button small ghost" id="a11y-reset">Reset to default</button>
    <p class="hint">Your choices are remembered on this device. You can also use your browser's zoom (Ctrl and +).</p>
</div>

<header class="site-header">
    <div class="wrap header-inner">
        <a class="brand" href="./">
            <?php if ($siteLogo): ?>
                <img class="brand-logo" src="<?= e($siteLogo) ?>" alt="" aria-hidden="true">
            <?php else: ?>
                <span class="brand-mark" aria-hidden="true"></span>
            <?php endif; ?>
            <?= e($site) ?>
        </a>
        <nav class="main-nav" aria-label="Main">
            <div class="main-nav-primary">
                <?= $nav('./', 'Browse') ?>
                <?php if (wanted_enabled()): ?><?= $nav('wanted', 'Wanted') ?><?php endif; ?>
                <?php if (can_view_meetups()): ?><?= $nav('meetups', 'Events & Places') ?><?php endif; ?>
                <?php if ($user && !is_approved($user)): ?>
                    <?= $nav('account-status', 'My account') ?>
                <?php elseif ($user): ?>
                    <?= $nav('listing-form', '+ New Listing') ?>
                    <?= $nav('my-listings', 'My Listings') ?>
                <?php else: ?>
                    <?= $nav('login', 'Log in') ?>
                    <a class="button small" href="register">Join</a>
                <?php endif; ?>
            </div>
            <?php if ($user): ?>
                <div class="main-nav-tools">
                    <?php if (!is_approved($user)): ?>
                        <?= notification_bell($unreadNotifications, $page === 'notifications', false) ?>
                        <form method="post" action="logout" class="inline">
                            <?= csrf_field() ?>
                            <button type="submit" class="logout-icon" aria-label="Log out" title="Log out">
                                <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false">
                                    <path d="M10 17l5-5-5-5M15 12H3M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"></path>
                                </svg>
                                <span class="sr-only">Log out</span>
                            </button>
                        </form>
                    <?php else: ?>
                        <a class="icon-nav" href="messages" aria-label="Messages" title="Messages" <?= $page === 'messages' ? 'aria-current="page"' : '' ?>>
                            <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false">
                                <path d="M3 5h18v14H3zM3 12h5l2 3h4l2-3h5"></path>
                            </svg>
                            <span class="sr-only">Messages</span>
                            <?php if ($unread): ?><span class="badge"><?= $unread ?></span><?php endif; ?>
                        </a>
                        <a class="icon-nav" href="saved" aria-label="Favourites" title="Favourites" <?= $page === 'saved' ? 'aria-current="page"' : '' ?>>
                            <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false">
                                <path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8l1.1 1.1L12 21l7.8-7.5 1.1-1.1a5.5 5.5 0 0 0-.1-7.8Z"></path>
                            </svg>
                            <span class="sr-only">Favourites</span>
                        </a>
                        <?= notification_bell($unreadNotifications, $page === 'notifications', true) ?>
                        <a class="icon-nav" href="account" aria-label="Account" title="Account" <?= $page === 'account' ? 'aria-current="page"' : '' ?>>
                            <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false">
                                <circle cx="12" cy="8" r="3.5"></circle>
                                <path d="M5 21v-1a7 7 0 0 1 14 0v1"></path>
                            </svg>
                            <span class="sr-only">Account</span>
                        </a>
                        <form method="post" action="logout" class="inline">
                            <?= csrf_field() ?>
                            <button type="submit" class="logout-icon" aria-label="Log out" title="Log out">
                                <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false">
                                    <path d="M10 17l5-5-5-5M15 12H3M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"></path>
                                </svg>
                                <span class="sr-only">Log out</span>
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </nav>
    </div>
</header>
<main class="wrap" id="main" tabindex="-1">
    <?php if (demo_active()): ?>
        <div class="demo-banner" role="note">
            <span><strong>Demo</strong> · You're browsing as an example member. Everything here is made up, and nothing you do is saved.</span>
            <form method="post" action="demo" class="inline">
                <?= csrf_field() ?>
                <button class="button small" name="action" value="exit">Exit demo</button>
            </form>
        </div>
    <?php endif; ?>
    <?php foreach ($announcements as $a): $external = str_starts_with($a['link_url'], 'https://'); ?>
        <div class="announcement" role="region" aria-label="Announcement">
            <span class="announcement-icon" aria-hidden="true">&#9873;</span>
            <p class="announcement-body"><?= nl2br(e($a['body'])) ?><?php if ($a['link_url'] !== ''): ?>
                <a href="<?= e($a['link_url']) ?>"<?= $external ? ' target="_blank" rel="noopener noreferrer"' : '' ?>>More details<?= $external ? '<span class="sr-only"> (opens another site)</span>' : '' ?></a><?php endif; ?></p>
            <form method="post" action="announcement-dismiss" class="announcement-dismiss">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                <input type="hidden" name="return" value="<?= e($here) ?>">
                <button type="submit" class="announcement-close" aria-label="Dismiss this announcement" title="Dismiss">&#x2715;</button>
            </form>
        </div>
    <?php endforeach; ?>
    <?php foreach (take_flashes() as $f): ?>
        <div class="flash flash-<?= e($f['type']) ?>" role="status"><?= e($f['message']) ?></div>
    <?php endforeach; ?>
<?php
}

function render_footer(): void
{
    $user = current_user();
    // Wanted-post match alerts and meet-up check-ins, when cron isn't set up (at most every
    // few minutes). They run after the page has been sent where the server allows it
    // (PHP-FPM / LiteSpeed), so nobody waits for them.
    static $scansScheduled = false;
    if (!$scansScheduled) {
        $scansScheduled = true;
        register_shutdown_function(static function (): void {
            if (function_exists('cron_running') && cron_running()) {
                return; // cron does these
            }
            if (function_exists('fastcgi_finish_request')) {
                session_write_close();
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                session_write_close();
                litespeed_finish_request();
            }
            if (function_exists('maybe_run_wanted_scan')) {
                maybe_run_wanted_scan();
            }
            if (function_exists('maybe_run_checkin_scan')) {
                maybe_run_checkin_scan();
            }
        });
    }
    ?>
</main>
<footer class="site-footer">
    <div class="wrap">
        <div class="footer-inner">
            <p>Buy, sell and swap in person. Be kind, be honest, stay safe, and give back.<br>
                <a href="rules">House rules and safety tips</a> · <a href="terms">Terms and conditions</a> · <a href="privacy">Privacy policy</a><?php if (!$user && setting('demo_enabled') === '1'): ?> · <a href="demo">Demo</a><?php endif; ?></p>
            <div class="footer-actions">
                <?php if ($user && can_moderate($user)): $isModerator = is_moderator($user) && !is_admin($user); $pendingReview = pending_count() + ($isModerator ? 0 : pending_member_count()); ?>
                    <a class="button small" href="admin"<?= basename($_SERVER['SCRIPT_NAME'] ?? '', '.php') === 'admin' ? ' aria-current="page"' : '' ?>><?= $isModerator ? 'Moderation' : 'Admin' ?><?= $pendingReview ? ' <span class="badge" title="Items waiting for review">' . $pendingReview . '</span>' : '' ?></a>
                <?php endif; ?>
                <?php if (($donateUrl = setting('donate_url') ?? '') !== ''): ?>
                    <a class="button small donate-button" href="<?= e($donateUrl) ?>" target="_blank" rel="noopener noreferrer"><?= donation_box_icon() ?><?= e((setting('donate_label') ?? '') !== '' ? setting('donate_label') : 'Donate') ?></a>
                <?php endif; ?>
                <div class="footer-controls">
                    <button type="button" class="a11y-button" id="a11y-toggle" aria-expanded="false" aria-controls="a11y-panel" hidden>
                        <svg class="a11y-icon" viewBox="0 0 24 24" width="26" height="26" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="6.8" r="1.5" fill="currentColor" stroke="none"/><path d="M6.8 9.4c1.8.6 3.5.9 5.2.9s3.4-.3 5.2-.9"/><path d="M12 10.3v3.6"/><path d="M12 13.9l-2.6 4.6M12 13.9l2.6 4.6"/></svg>
                        <span class="a11y-label">Accessibility</span>
                    </button>
                    <button type="button" class="theme-toggle" id="theme-toggle" hidden>Dark mode</button>
                </div>
            </div>
        </div>
        <div class="footer-brand">
            <svg class="footer-github-icon" aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" focusable="false"><path fill="currentColor" d="M12 .297a12.02 12.02 0 0 0-3.797 23.382c.6.111.82-.261.82-.577v-2.234c-3.338.726-4.043-1.416-4.043-1.416-.546-1.387-1.333-1.756-1.333-1.756-1.09-.745.083-.729.083-.729 1.205.084 1.84 1.237 1.84 1.237 1.07 1.834 2.807 1.304 3.492.997.108-.776.418-1.305.762-1.605-2.665-.304-5.466-1.332-5.466-5.93 0-1.31.469-2.381 1.236-3.221-.124-.303-.536-1.524.117-3.176 0 0 1.008-.322 3.301 1.23a11.5 11.5 0 0 1 6.004 0c2.292-1.552 3.298-1.23 3.298-1.23.655 1.652.243 2.873.12 3.176.77.84 1.235 1.911 1.235 3.221 0 4.61-2.805 5.624-5.475 5.921.43.372.823 1.102.823 2.222v3.293c0 .319.216.694.825.576A12.02 12.02 0 0 0 12 .297"/></svg>
            <a class="footer-brand-link" href="https://github.com/MichelleFindlay/EuphoriaExchange" target="_blank" rel="noopener noreferrer">EuphoriaExchange</a>
            <span aria-hidden="true">-</span>
            <span><?= e(app_version()) ?></span>
            <span aria-hidden="true">-</span>
            <a class="footer-brand-link" href="https://github.com/MichelleFindlay/EuphoriaExchange/issues" target="_blank" rel="noopener noreferrer">Report a Bug</a>
            <span aria-hidden="true">-</span>
            <a class="footer-brand-link" href="https://github.com/MichelleFindlay/EuphoriaExchange/issues" target="_blank" rel="noopener noreferrer">Request a Feature</a>
        </div>
    </div>
</footer>
</body>
</html>
<?php
}

/** The sign-up fields shared by registration and admin setup. */
function account_fields(array $v, array $errors): void
{
    ?>
    <label for="username">Username</label>
    <input id="username" name="username" value="<?= e($v['username']) ?>" autocomplete="username" required>
    <?= field_error($errors, 'username') ?>

    <label for="display_name">Display name <span class="hint">what people will see</span></label>
    <input id="display_name" name="display_name" value="<?= e($v['display_name']) ?>" autocomplete="nickname" required>
    <?= field_error($errors, 'display_name') ?>

    <label for="pronouns">Pronouns <span class="hint">optional</span></label>
    <input id="pronouns" name="pronouns" value="<?= e($v['pronouns']) ?>" placeholder="e.g. she/her, they/them">

    <label for="email">Email <span class="hint">never shown to other members</span></label>
    <input id="email" name="email" type="email" value="<?= e($v['email']) ?>" autocomplete="email" required>
    <?= field_error($errors, 'email') ?>

    <label for="area">Your general area <span class="hint">optional, e.g. a town or neighbourhood, never your address</span></label>
    <input id="area" name="area" value="<?= e($v['area']) ?>">

    <label for="password">Password <span class="hint">at least 10 characters</span></label>
    <input id="password" name="password" type="password" autocomplete="new-password" required>
    <?= field_error($errors, 'password') ?>

    <label for="password_confirm">Confirm password</label>
    <input id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" required>
    <?= field_error($errors, 'password_confirm') ?>
    <?php
}

/**
 * The notifications bell in the header. For approved members it opens a dropdown of the
 * latest notifications (loaded by app.js from notifications?format=json when it's opened);
 * without JavaScript, or for members still waiting for approval, it's a link to the page.
 */
function notification_bell(int $unread, bool $current, bool $dropdown): string
{
    $label = 'Notifications' . ($unread ? ' (' . $unread . ' unread)' : '');
    $html = '<div class="notify-menu">'
        . '<a class="icon-nav" href="notifications" id="' . ($dropdown ? 'notify-toggle' : 'notify-link') . '"'
        . ' aria-label="' . e($label) . '" title="Notifications"' . ($current ? ' aria-current="page"' : '')
        . ($dropdown ? ' aria-haspopup="dialog" aria-expanded="false" aria-controls="notify-panel"' : '') . '>'
        . '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path><path d="M10 21h4"></path></svg>'
        . '<span class="sr-only">Notifications</span>'
        . '<span class="badge" id="notify-badge"' . ($unread ? '' : ' hidden') . '>' . $unread . '</span></a>';
    if ($dropdown) {
        $html .= '<div class="notify-panel" id="notify-panel" role="dialog" aria-labelledby="notify-title" hidden data-csrf="' . e(csrf_token()) . '">'
            . '<div class="notify-panel-head"><h2 id="notify-title">Notifications</h2>'
            . '<button type="button" class="link-button" id="notify-mark-all"' . ($unread ? '' : ' hidden') . '>Mark all as read</button></div>'
            . '<div class="notify-panel-body" id="notify-list" aria-live="polite"><p class="hint">Loading…</p></div>'
            . '<a class="notify-panel-all" href="notifications">See all notifications</a></div>';
    }
    return $html . '</div>';
}

/**
 * Shows a field error, if any. Each error gets its own id; app.js then links it to the
 * field just before it (aria-describedby and aria-invalid), lists every error in a summary
 * at the top of the form and moves focus there, so screen reader users hear what went wrong.
 */
function field_error(array $errors, string $key): string
{
    static $count = 0;
    if (!isset($errors[$key])) {
        return '';
    }
    $count++;
    return '<p class="field-error" id="error-' . e(preg_replace('/[^a-z0-9_-]/i', '-', $key)) . '-' . $count . '">'
        . '<span class="sr-only">Error: </span>' . e($errors[$key]) . '</p>';
}

/** Listing ids the current member has favourited (one query per page). */
function favourite_ids(): array
{
    static $ids = null;
    if ($ids === null) {
        $ids = [];
        $viewer = current_user();
        if ($viewer && is_approved($viewer)) {
            $stmt = db()->prepare('SELECT listing_id FROM saved_listings WHERE user_id = ?');
            $stmt->execute([(int) $viewer['id']]);
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
    }
    return $ids;
}

function heart_svg(): string
{
    return '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="22" height="22">'
        . '<path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8l1.1 1.1L12 21l7.8-7.5 1.1-1.1a5.5 5.5 0 0 0-.1-7.8Z"/></svg>';
}

/**
 * Favourite counts for these listings, loaded in one query and cached for the page.
 * Pages showing a grid of cards call this with all their ids first, so each card
 * doesn't need its own query.
 */
function favourite_counts(array $listingIds): array
{
    static $counts = [];
    $missing = array_values(array_diff(array_unique(array_map('intval', $listingIds)), array_keys($counts)));
    if ($missing) {
        foreach ($missing as $id) {
            $counts[$id] = 0;
        }
        $stmt = db()->prepare('SELECT listing_id, COUNT(*) FROM saved_listings WHERE listing_id IN ('
            . implode(',', array_fill(0, count($missing), '?')) . ') GROUP BY listing_id');
        $stmt->execute($missing);
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $n) {
            $counts[(int) $id] = (int) $n;
        }
    }
    return $counts;
}

/** How many members have favourited a listing. */
function favourite_count(int $listingId): int
{
    return favourite_counts([$listingId])[$listingId];
}

/**
 * The heart pill on a listing's photo, with how many members have favourited it.
 * Tap to add to or remove from favourites. Visitors get a link to log in; on your
 * own listing it just shows the count.
 */
function favourite_heart(int $listingId, int $ownerId): string
{
    $viewer = current_user();
    $count = favourite_count($listingId);
    $countHtml = '<span class="heart-count">' . ($count > 0 ? $count : '') . '</span>';
    $here = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php', '.php');
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    $return = $here . ($qs !== '' ? '?' . $qs : '');
    $countText = $count === 1 ? '1 member has favourited this' : $count . ' members have favourited this';
    if ($viewer && (int) $viewer['id'] === $ownerId) {
        return $count > 0 ? '<span class="heart heart-static" title="' . e($countText) . '">' . heart_svg() . $countHtml
            . '<span class="sr-only">' . e($countText) . '</span></span>' : '';
    }
    if (!$viewer || !is_approved($viewer)) {
        return '<a class="heart" href="login?next=' . e(urlencode($return)) . '" aria-label="Log in to add this to your favourites" title="Log in to favourite">'
            . heart_svg() . $countHtml . '</a>';
    }
    $on = in_array($listingId, favourite_ids(), true);
    return '<form method="post" action="saved-action" class="heart-form">' . csrf_field()
        . '<input type="hidden" name="listing_id" value="' . $listingId . '">'
        . '<input type="hidden" name="return" value="' . e($return) . '">'
        . '<button type="submit" class="heart' . ($on ? ' is-on' : '') . '" name="action" value="' . ($on ? 'remove_listing' : 'save_listing') . '"'
        . ' data-favourite-listing="' . $listingId . '" aria-pressed="' . ($on ? 'true' : 'false') . '"'
        . ' aria-label="' . ($on ? 'Remove from favourites' : 'Add to favourites') . ($count > 0 ? ' (' . e($countText) . ')' : '') . '"'
        . ' title="' . ($on ? 'Remove from favourites' : 'Favourite') . '">'
        . heart_svg() . $countHtml . '</button></form>';
}

/** Short price line for cards: "£8", "Free", "Swap" or "Time-swap". Already escaped. */
function listing_card_price(array $l): string
{
    return match ($l['kind']) {
        'sell' => e(money($l['price_pence'] !== null ? (int) $l['price_pence'] : null)),
        'free' => 'Free',
        'swap' => 'Swap',
        'time' => 'Time-swap',
        default => '',
    };
}

/**
 * A listing tile in the browse grid: portrait photo with the favourite heart, then
 * make, title, condition (and size) and price. $href is the link start (the demo uses
 * its own pages).
 */
function listing_card(array $l, string $href = 'listing?id='): string
{
    $photo = photo_thumb_url($l['photo'] ?? null);
    $isDemo = $href !== 'listing?id=';
    $link = $href . (int) $l['id'];
    $condition = CONDITIONS_SHORT[$l['item_condition'] ?? ''] ?? '';
    $size = trim((string) ($l['size'] ?? ''));
    $details = implode(' · ', array_filter([$size, $condition]));
    ob_start(); ?>
    <div class="card-wrap">
        <div class="card-media">
            <a class="card-photo<?= $photo ? '' : ' no-photo' ?>" href="<?= e($link) ?>" tabindex="-1" aria-hidden="true">
                <?php if ($photo): ?>
                    <img src="<?= e($photo) ?>" alt="" loading="lazy">
                <?php else: ?>
                    <span><?= e(mb_substr(category_name($l['category']), 0, 1)) ?></span>
                <?php endif; ?>
            </a>
            <?php if (!empty($l['reserved'])): ?><span class="card-flag">Reserved</span><?php endif; ?>
            <?php if ($isDemo): ?>
                <?php if (!empty($l['demo_favourites'])): ?><span class="heart heart-static"><?= heart_svg() ?><span class="heart-count"><?= (int) $l['demo_favourites'] ?></span></span><?php endif; ?>
            <?php else: ?>
                <?= favourite_heart((int) $l['id'], (int) ($l['user_id'] ?? 0)) ?>
            <?php endif; ?>
        </div>
        <a class="card" href="<?= e($link) ?>">
            <span class="card-make"><?= e(listing_make($l)) ?></span>
            <span class="card-title"><?= e($l['title']) ?></span>
            <?php if ($details !== ''): ?><span class="card-condition"><?= e($details) ?></span><?php endif; ?>
            <span class="card-price card-price-<?= e($l['kind']) ?>"><?= listing_card_price($l) ?></span>
            <?php if ($donation = $l['demo_donation'] ?? listing_donation($l)): ?>
                <span class="donation-tag"><?= (int) $donation['percent'] ?>% to <?= e($donation['charity']['name']) ?></span>
            <?php endif; ?>
        </a>
    </div>
    <?php
    return (string) ob_get_clean();
}

/** Already-escaped HTML describing price / swap terms. */
function listing_price_label(array $l): string
{
    return match ($l['kind']) {
        'sell' => e(money($l['price_pence'] !== null ? (int) $l['price_pence'] : null)),
        'free' => 'Free',
        'swap' => $l['swap_for'] !== '' ? 'Swap for: ' . e($l['swap_for']) : 'Open to swaps',
        'time' => $l['swap_for'] !== '' ? 'In return: ' . e($l['swap_for']) : 'Time-swap',
        default => '',
    };
}
