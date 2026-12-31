<?php
declare(strict_types=1);

/** The Account pages, each its own page (account?section=…), in menu order. */
const ACCOUNT_SECTIONS = [
    'profile'       => 'Profile',
    'sizes'         => 'Sizes',
    'away'          => 'Away Mode',
    'muted'         => 'Content Control',
    'notifications' => 'Notifications',
    'password'      => 'Password',
    'security'      => 'Security',
    'privacy'       => 'Privacy & Data',
];

/** The address of an Account page, e.g. account_url('security', 'two-factor'). */
function account_url(string $section = 'profile', string $anchor = ''): string
{
    return ($section === 'profile' ? 'account' : 'account?section=' . rawurlencode($section)) . ($anchor !== '' ? '#' . $anchor : '');
}

/** Suggestions for the pronouns box. Members can still type anything. */
const PRONOUN_SUGGESTIONS = [
    'she/her', 'he/him', 'they/them', 'she/they', 'he/they', 'they/she', 'they/he', 'she/he', 'he/she',
    'xe/xem', 'ze/zir', 'ze/hir', 'fae/faer', 'it/its', 'any pronouns', 'no pronouns, use my name', 'ask me',
];

/** An area is only suggested once at least this many different members use it, so it can't point to one person. */
const AREA_SUGGESTION_MIN_MEMBERS = 3;

/**
 * Suggestions for area boxes: the admin's list (Settings) first, then areas already shown on the
 * site (on profiles and listings whose owners chose to show their area) by at least
 * AREA_SUGGESTION_MIN_MEMBERS different members, most used first.
 */
function area_suggestions(): array
{
    static $areas = null;
    if ($areas !== null) {
        return $areas;
    }
    $areas = [];
    foreach (preg_split('/\R/u', setting('area_suggestions') ?? '') ?: [] as $line) {
        if (($line = trim($line)) !== '') {
            $areas[mb_strtolower($line)] = mb_substr($line, 0, 100);
        }
    }
    try {
        $rows = db()->prepare(
            "SELECT MIN(a.area) AS area_name, COUNT(DISTINCT a.user_id) AS members FROM (
                SELECT id AS user_id, TRIM(area) AS area FROM users WHERE area <> '' AND profile_area_visible = 1 AND is_banned = 0
                UNION ALL
                SELECT user_id, TRIM(area_shown) FROM listings WHERE area_shown <> '' AND area_shown NOT LIKE 'near %' AND show_area = 1 AND status NOT IN ('removed', 'draft')
             ) a GROUP BY a.area HAVING COUNT(DISTINCT a.user_id) >= ? ORDER BY members DESC, area_name LIMIT 200"
        );
        $rows->execute([AREA_SUGGESTION_MIN_MEMBERS]);
        foreach ($rows->fetchAll() as $row) {
            $areas[mb_strtolower((string) $row['area_name'])] ??= (string) $row['area_name'];
        }
    } catch (PDOException $ex) {
        error_log('Euphoria Exchange: could not read area suggestions: ' . $ex->getMessage());
    }
    return $areas = array_values($areas);
}

/** The <datalist> for pronoun boxes (list="pronoun-suggestions"). Printed once per page. */
function pronoun_datalist(): string
{
    static $done = false;
    if ($done) {
        return '';
    }
    $done = true;
    return '<datalist id="pronoun-suggestions">'
        . implode('', array_map(static fn (string $p): string => '<option value="' . e($p) . '">', PRONOUN_SUGGESTIONS))
        . '</datalist>';
}

/** The <datalist> for area boxes (list="area-suggestions"). Printed once per page. */
function area_datalist(): string
{
    static $done = false;
    if ($done) {
        return '';
    }
    $done = true;
    return '<datalist id="area-suggestions">'
        . implode('', array_map(static fn (string $a): string => '<option value="' . e($a) . '">', area_suggestions()))
        . '</datalist>';
}

/**
 * A small "?" next to a heading that explains the section, shown on hover, keyboard focus or tap
 * (a "toggletip"). The note is linked to the button with aria-describedby, so screen readers read
 * it out when the button is focused; Esc or clicking elsewhere closes it (see app.js), and without
 * JavaScript hovering or focusing still shows it. $anchor links to that part of the Help page.
 */
function help_tip(string $label, string $text, string $anchor = ''): string
{
    static $count = 0;
    $id = 'help-tip-' . (++$count);
    return '<span class="help-tip">'
        . '<button type="button" class="help-tip-button" aria-expanded="false" aria-controls="' . $id . '" aria-describedby="' . $id . '">'
        . '<span aria-hidden="true">?</span><span class="sr-only">Help: ' . e($label) . '</span></button>'
        . '<span class="help-tip-bubble" id="' . $id . '" role="note">' . e($text)
        . ($anchor !== '' ? ' <a href="help#' . e($anchor) . '">More help</a>' : '')
        . '</span></span>';
}

/**
 * The "i" beside area boxes: where the place suggestions come from. GeoNames' licence
 * (CC BY 4.0) asks for credit wherever the data is used, and the README isn't uploaded to the
 * site, so it's credited here. Same toggletip as help_tip(), but with links.
 */
function places_info_tip(): string
{
    static $count = 0;
    $id = 'places-tip-' . (++$count);
    $link = static fn (string $url, string $text): string => '<a href="' . e($url) . '" target="_blank" rel="noopener noreferrer">' . e($text) . '</a>';
    return '<span class="help-tip info-tip">'
        . '<button type="button" class="help-tip-button" aria-expanded="false" aria-controls="' . $id . '" aria-describedby="' . $id . '">'
        . '<span aria-hidden="true">i</span><span class="sr-only">About the place suggestions</span></button>'
        . '<span class="help-tip-bubble" id="' . $id . '" role="note">Place suggestions come from '
        . $link('https://www.geonames.org/', 'GeoNames') . ', licensed under '
        . $link('https://creativecommons.org/licenses/by/4.0/', 'CC BY 4.0')
        . '. The list is kept on this site, so what you type isn\'t sent anywhere else.</span></span>';
}

/** Accessibility options a visitor can switch on (kept in the "a11y" cookie). */
const A11Y_OPTIONS = ['text-lg', 'text-xl', 'contrast', 'readable', 'links', 'spacing', 'motion',
    'targets', 'hidephotos', 'helptext', 'readaloud'];

/** The on/off options in the Accessibility panel and on the Accessibility page: option => [label, hint]. */
const A11Y_CHECKBOXES = [
    'contrast'   => ['High contrast', 'Stronger colours and borders'],
    'readable'   => ['Easier-to-read font', 'Plainer letters with more space between them'],
    'links'      => ['Underline all links', 'Makes links easier to spot'],
    'spacing'    => ['More line spacing', 'More room between lines and paragraphs'],
    'motion'     => ['Reduce motion', 'Turns off animations and movement'],
    'targets'    => ['Larger buttons', 'Bigger buttons, links and controls that are easier to press'],
    'hidephotos' => ['Hide photos until I tap them', 'Shows a plain box instead, and saves mobile data'],
    'helptext'   => ['Always show help text', 'Shows the notes behind each ? under its heading'],
    'readaloud'  => ['Read aloud buttons', 'Adds buttons that read listings and messages aloud, using your device'],
];

/** The visitor's accessibility choices, from the a11y cookie (only known values). */
function a11y_choices(): array
{
    return array_values(array_intersect(explode(',', is_string($_COOKIE['a11y'] ?? null) ? $_COOKIE['a11y'] : ''), A11Y_OPTIONS));
}

/**
 * The site logo, one for each look (Settings → General): the main one (light mode), and optional
 * ones for dark mode and high contrast. Setting name => what it's for.
 */
const SITE_LOGO_SETTINGS = [
    'site_logo'          => 'light',
    'site_logo_dark'     => 'dark',
    'site_logo_contrast' => 'contrast',
];

/**
 * Which logo shows in each look, from ['light' => url|null, 'dark' => …, 'contrast' => …]:
 * [url => [looks]], where the looks are light, dark, hc-light and hc-dark (high contrast in light
 * or dark mode). A look without its own logo borrows one: dark and light use each other's, and high
 * contrast uses that mode's. One entry means the same logo everywhere; none means no logo at all.
 */
function site_logo_plan(array $logos): array
{
    $light = $logos['light'] ?? null;
    $dark = $logos['dark'] ?? null;
    $contrast = $logos['contrast'] ?? null;
    $looks = [
        'light'    => $light ?? $dark ?? $contrast,
        'dark'     => $dark ?? $light ?? $contrast,
        'hc-light' => $contrast ?? $light ?? $dark,
        'hc-dark'  => $contrast ?? $dark ?? $light,
    ];
    $plan = [];
    foreach ($looks as $look => $url) {
        if ($url !== null && $url !== '') {
            $plan[$url][] = $look;
        }
    }
    return $plan;
}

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
    // The page is collected and sent from render_footer(), so the error summary at the top can
    // list errors shown further down (see add_error_summary()).
    if (!defined('EE_PAGE_BUFFERED')) {
        define('EE_PAGE_BUFFERED', true);
        ob_start();
    }
    $user = current_user();
    // Unread messages (not counting muted conversations, as unread_count()) and notifications in one query. (The result names mustn't be table
    // names: the demo renames every table name in a query to its demo_ copy.)
    $unread = $unreadNotifications = 0;
    if ($user) {
        $counts = db()->prepare(
            'SELECT (SELECT COUNT(*) FROM messages m WHERE m.recipient_id = ? AND m.read_at IS NULL
                       AND NOT EXISTS (SELECT 1 FROM conversation_states cs WHERE cs.user_id = m.recipient_id
                                       AND cs.listing_id = m.listing_id AND cs.other_id = m.sender_id AND cs.muted = 1)) AS unread_messages,
                    (SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL) AS unread_notifications'
        );
        $counts->execute([(int) $user['id'], (int) $user['id']]);
        $row = $counts->fetch() ?: [];
        $unread = (int) ($row['unread_messages'] ?? 0);
        $unreadNotifications = (int) ($row['unread_notifications'] ?? 0);
    }
    $site = site_name();
    $siteLogo = photo_thumb_url(setting('site_logo'));
    $logoPlan = site_logo_plan(array_combine(SITE_LOGO_SETTINGS, array_map(static fn (string $name): ?string => photo_thumb_url(setting($name)), array_keys(SITE_LOGO_SETTINGS))));
    // Light/dark choice from the toggle (no cookie = follow the device setting).
    $theme = in_array($_COOKIE['theme'] ?? '', ['light', 'dark'], true) ? $_COOKIE['theme'] : '';
    // Accessibility choices, applied as classes so the page renders correctly straight away.
    $a11y = a11y_choices();
    $htmlClass = implode(' ', array_map(fn ($o) => 'a11y-' . $o, $a11y));
    $page = basename($_SERVER['SCRIPT_NAME'] ?? '', '.php');
    // Drafts the browser can forget now they've been saved (see "drafts" in js/app.js).
    $clearDrafts = array_values(array_filter(is_array($_SESSION['clear_drafts'] ?? null) ? $_SESSION['clear_drafts'] : [],
        static fn ($k): bool => is_string($k) && (bool) preg_match('/^[a-z]+:\d+:[a-z0-9]+$/', $k)));
    unset($_SESSION['clear_drafts']);
    $announcements = current_announcements($user);
    $beforeLaunch = prelaunch_holds($user); // only the countdown is open to them, so the menu is just "Log in", or their account
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    $here = ($page === 'index' || $page === '' ? './' : $page) . ($qs !== '' ? '?' . $qs : '');
    $nav = function (string $href, string $label, string $extra = '') use ($page): string {
        $current = $page === ($href === './' ? 'index' : $href) ? ' aria-current="page"' : '';
        // On phones these links become the tab bar along the bottom: a short label under an icon.
        $mobileLabels = [
            './' => 'Browse',
            'wanted' => 'Wants',
            'meetups' => 'Events',
            'listing-form' => 'List',
            'my-listings' => 'Listings',
            'login' => 'Log in',
            'account-status' => 'Account',
            'account' => 'Account',
        ];
        $mobileLabel = $mobileLabels[$href] ?? null;
        $class = $mobileLabel === null ? '' : ' class="nav-compact"';
        $labelMarkup = $mobileLabel === null
            ? e($label)
            : nav_icon($href) . '<span class="nav-label-full">' . e($label) . '</span><span class="nav-label-mobile">' . e($mobileLabel) . '</span>';
        return '<a href="' . e($href) . '"' . $class . $current . '>' . $labelMarkup . $extra . '</a>';
    };
    ?>
<!doctype html>
<html lang="en-GB" data-site-cat="<?= cat_shown_to($user, 'site', feature_on('site_cat')) ? 'on' : 'off' ?>"<?= $theme ? ' data-theme="' . $theme . '"' : '' ?><?= $htmlClass !== '' ? ' class="' . e($htmlClass) . '"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet, noimageindex">
    <meta name="theme-color" content="#6242a6">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="<?= e($site) ?>">
    <?php // Waiting messages and notifications show in the tab, e.g. "(2) Browse · Site"; app.js keeps it current. ?>
    <title><?= ($unread + $unreadNotifications) > 0 && $user && is_approved($user) ? '(' . ($unread + $unreadNotifications) . ') ' : '' ?><?= e($title === '' ? $site : $title . ' · ' . $site) ?></title>
    <link rel="icon" href="<?= e($siteLogo ?? 'icons/icon-192.png') ?>">
    <link rel="manifest" href="pwa/manifest.webmanifest">
    <link rel="apple-touch-icon" href="icons/apple-touch-icon.png">
    <?php if ($clearDrafts): ?><meta name="clear-drafts" content="<?= e(implode(' ', $clearDrafts)) ?>"><?php endif; ?>
    <link rel="stylesheet" href="css/style.css?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/css/style.css') ?>">
    <script src="js/app.js?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/js/app.js') ?>" defer></script>
    <?php // Where the emoji picker's list is, with its own ?v= so browsers fetch it again when it changes. ?>
    <meta name="ee-emoji-data" content="js/emoji-data.js?v=<?= (int) @filemtime(dirname(__DIR__, 2) . '/js/emoji-data.js') ?>">
</head>
<body<?= $user && !demo_active() ? ' data-session-seconds="' . max(300, (int) ini_get('session.gc_maxlifetime')) . '"' : '' ?><?= $user && is_approved($user) ? ' data-unread="' . $unread . ',' . $unreadNotifications . '"' : '' ?><?= $user ? ' data-cache-owner="' . substr(hash('sha256', 'ee-cache:' . (int) $user['id']), 0, 16) . '"' : '' ?><?= feature_on('offline_messages') ? '' : ' data-offline-off' ?>>
<a class="skip-link" href="#main">Skip to main content</a>

<div class="side-widget" role="region" aria-label="Site controls">
    <a class="exit-button" id="quick-exit" href="<?= e(exit_url()) ?>" rel="noreferrer"
       title="Leave this site quickly. You can also press Esc twice.">
        <span aria-hidden="true" class="exit-icon">&#x2715;</span>
        <span class="exit-label"><span class="exit-label-long">Exit site</span><span class="exit-label-short">Exit</span></span>
        <span class="sr-only">: leave this site quickly. You can also press the Escape key twice.</span>
    </a>
</div>

<div class="a11y-panel" id="a11y-panel" role="dialog" aria-modal="true" aria-labelledby="a11y-title" hidden data-options="<?= e(implode(',', A11Y_OPTIONS)) ?>">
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
    <?php foreach (A11Y_CHECKBOXES as $opt => [$label, $hint]): ?>
        <label class="check"><input type="checkbox" name="a11y-<?= e($opt) ?>" value="<?= e($opt) ?>" <?= in_array($opt, $a11y, true) ? 'checked' : '' ?>>
            <span><strong><?= e($label) ?></strong><br><span class="hint"><?= e($hint) ?></span></span></label>
    <?php endforeach; ?>
    <button type="button" class="button small ghost" id="a11y-reset">Reset to default</button>
    <p class="hint">Your choices are remembered on this device. You can also use your browser's zoom (Ctrl and +). <a href="accessibility">More about accessibility</a></p>
</div>

<header class="site-header flag-<?= e(str_replace('_', '-', pride_flag('header'))) ?>">
    <div class="wrap header-inner">
        <?php // "Logo only" (Settings → General): the name is still there for screen readers, just not shown. ?>
        <?php $logoOnly = $logoPlan && setting('logo_only') === '1'; ?>
        <a class="brand<?= $logoOnly ? ' brand-logo-only' : '' ?>" href="./">
            <?php if (count($logoPlan) === 1): ?>
                <img class="brand-logo" src="<?= e((string) array_key_first($logoPlan)) ?>" alt="" aria-hidden="true">
            <?php elseif ($logoPlan): // one for each look; the stylesheet shows the one for light/dark and high contrast ?>
                <?php foreach ($logoPlan as $logoUrl => $logoLooks): ?>
                    <img class="brand-logo brand-logo-by-look <?= e(implode(' ', array_map(static fn (string $look): string => 'logo-' . $look, $logoLooks))) ?>" src="<?= e((string) $logoUrl) ?>" alt="" aria-hidden="true">
                <?php endforeach; ?>
            <?php else: ?>
                <span class="brand-mark" aria-hidden="true"></span>
            <?php endif; ?>
            <span class="brand-name<?= $logoOnly ? ' sr-only' : '' ?>"><?= e($site) ?></span>
        </a>
        <nav class="main-nav" aria-label="Main">
            <div class="main-nav-primary">
                <?php if (!$beforeLaunch): ?>
                <?= $nav('./', 'Browse') ?>
                <?php if (wanted_enabled()): ?><?= $nav('wanted', 'Wanted') ?><?php endif; ?>
                <?php if (can_view_meetups()): ?><?= $nav('meetups', 'Events & Places') ?><?php endif; ?>
                <?php // Not in the phone tab bar (it's full): members get a book icon in the top bar there, and the footer and Books category link to it. ?>
                <?php if (bookshelf_enabled() && ($user || !members_only())): ?><a class="nav-wide-only" href="bookshelf"<?= $page === 'bookshelf' ? ' aria-current="page"' : '' ?>>Booknook</a><?php endif; ?>
                <?php endif; ?>
                <?php if ($user && $beforeLaunch && is_approved($user)): ?>
                    <?= $nav('account', 'My account') ?>
                <?php elseif ($user && !is_approved($user)): ?>
                    <?= $nav('account-status', 'My account') ?>
                <?php elseif ($user): ?>
                    <?= $nav('listing-form', '+ New Listing') ?>
                    <?= $nav('my-listings', 'My Listings') ?>
                <?php else: ?>
                    <?= $nav('login', 'Log in') ?>
                    <?php if (!$beforeLaunch): ?><a class="button small nav-join" href="register"><?= nav_icon('register') ?><span>Join</span></a><?php endif; ?>
                <?php endif; ?>
            </div>
            <?php if ($user): ?>
                <div class="main-nav-tools">
                    <span class="nav-divider" aria-hidden="true"></span>
                    <?php if ($beforeLaunch || !is_approved($user)): ?>
                        <?php if (!$beforeLaunch): ?><?= notification_bell($unreadNotifications, $page === 'notifications', false) ?><?php endif; ?>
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
                        <?php // Phones only: the Booknook's text link is hidden there, as the tab bar along the bottom is full. ?>
                        <?php if (bookshelf_enabled()): ?>
                            <a class="icon-nav nav-phone-only" href="bookshelf" aria-label="Booknook" title="Booknook" <?= in_array($page, ['bookshelf', 'loans'], true) ? 'aria-current="page"' : '' ?>>
                                <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false">
                                    <path d="M4 4h6a2 2 0 0 1 2 2v14a2 2 0 0 0-2-2H4zM20 4h-6a2 2 0 0 0-2 2v14a2 2 0 0 1 2-2h6z"></path>
                                </svg>
                                <span class="sr-only">Booknook</span>
                            </a>
                        <?php endif; ?>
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
                        <?= search_dropdown() ?>
                        <?= notification_bell($unreadNotifications, $page === 'notifications', true) ?>
                        <div class="account-menu">
                            <a class="icon-nav" href="account" id="account-toggle" aria-label="Account" title="Account"
                               aria-expanded="false" aria-controls="account-panel" <?= $page === 'account' ? 'aria-current="page"' : '' ?>>
                                <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false">
                                    <circle cx="12" cy="8" r="3.5"></circle>
                                    <path d="M5 21v-1a7 7 0 0 1 14 0v1"></path>
                                </svg>
                                <span class="sr-only">Account</span>
                            </a>
                            <nav class="account-panel" id="account-panel" aria-label="Account" hidden>
                                <a class="account-panel-name" href="my-listings" title="My listings"><strong><?= e($user['display_name']) ?></strong> <span class="meta">@<?= e($user['username']) ?></span><span class="sr-only">: my listings</span></a>
                                <ul>
                                    <?php foreach (ACCOUNT_SECTIONS as $sectionKey => $sectionLabel): ?>
                                        <li><a href="<?= e(account_url($sectionKey)) ?>"<?= $page === 'account' && ($_GET['section'] ?? 'profile') === $sectionKey ? ' aria-current="page"' : '' ?>><?= e($sectionLabel) ?></a></li>
                                    <?php endforeach; ?>
                                    <li><a href="organisations"<?= in_array($page, ['organisations', 'organisation', 'organisation-form'], true) ? ' aria-current="page"' : '' ?>>Organisations</a></li>
                                    <?php if (bookshelf_enabled()): ?><li><a href="loans"<?= $page === 'loans' ? ' aria-current="page"' : '' ?>>Borrowing and lending</a></li><?php endif; ?>
                                    <?php if (function_exists('swap_matches_enabled') && swap_matches_enabled() && is_approved($user)): ?><li><a href="swap-matches"<?= $page === 'swap-matches' ? ' aria-current="page"' : '' ?>>Swap matches</a></li><?php endif; ?>
                                    <?php if (function_exists('time_hours_enabled') && time_hours_enabled()): ?><li><a href="time-swaps"<?= $page === 'time-swaps' ? ' aria-current="page"' : '' ?>>Time-swap hours</a></li><?php endif; ?>
                                </ul>
                                <form method="post" action="logout" class="account-panel-logout">
                                    <?= csrf_field() ?>
                                    <button type="submit"><svg aria-hidden="true" viewBox="0 0 24 24" focusable="false"><path d="M10 17l5-5-5-5M15 12H3M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"></path></svg>Log out</button>
                                </form>
                            </nav>
                        </div>
                        <form method="post" action="logout" class="inline nav-logout">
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
            <span><strong>Demo</strong> · <span class="demo-banner-long">You're browsing as an example member. Everything here is made up, and nothing you do is saved.</span><span class="demo-banner-short">Made-up data. Nothing is saved.</span></span>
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
    <?php if (function_exists('site_paused') && site_paused()): ?>
        <div class="flash flash-info site-paused-banner" role="status"><strong>Paused:</strong> <?= e(site_pause_message()) ?></div>
    <?php endif; ?>
    <?php foreach (take_flashes() as $f): ?>
        <div class="flash flash-<?= e($f['type']) ?>" role="status"><?= e($f['message']) ?></div>
    <?php endforeach; ?>
    <?php // "Listing removed. Undo", once, on the page after removing (see listing-action.php). ?>
    <?php if ($undo = take_undo_removal()): ?>
        <form method="post" action="listing-action" class="flash flash-success undo-bar" role="status" data-undo-bar>
            <?= csrf_field() ?>
            <?php foreach ($undo as $undoId): ?><input type="hidden" name="ids[]" value="<?= (int) $undoId ?>"><?php endforeach; ?>
            <span><?= count($undo) === 1 ? 'Listing removed.' : count($undo) . ' listings removed.' ?> Existing messages are kept.</span>
            <button type="submit" class="button small" name="action" value="undo_remove">Undo</button>
        </form>
    <?php endif; ?>
    <?php // "Archived. Undo" and the like (flash_undo()): the action's done, and one tap puts it back. ?>
    <?php if ($flashUndo = take_flash_undo()): ?>
        <form method="post" action="<?= e($flashUndo['action']) ?>" class="flash flash-success undo-bar" role="status" data-undo-bar>
            <?= csrf_field() ?>
            <?php foreach ($flashUndo['fields'] as $undoName => $undoValue): ?>
                <?php foreach ((array) $undoValue as $undoOne): ?>
                    <input type="hidden" name="<?= e((string) $undoName) . (is_array($undoValue) ? '[]' : '') ?>" value="<?= e((string) $undoOne) ?>">
                <?php endforeach; ?>
            <?php endforeach; ?>
            <span><?= e($flashUndo['message']) ?></span>
            <button type="submit" class="button small">Undo</button>
        </form>
    <?php endif; ?>
    <!--ee-error-summary-->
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
            if (function_exists('maybe_run_saved_search_alerts')) {
                maybe_run_saved_search_alerts();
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
<footer class="site-footer flag-<?= e(str_replace('_', '-', pride_flag('footer'))) ?>">
    <div class="wrap">
        <div class="footer-inner">
            <p>Buy, sell and swap in person. Be kind, be honest, stay safe, and give back.<br>
                <a href="help">Help</a><?php if (($user || !members_only()) && !prelaunch_holds($user)): ?> · <a href="organisations">Organisations</a><?php if (function_exists('impact_page_enabled') && impact_page_enabled()): ?> · <a href="impact">Our impact</a><?php endif; ?><?php endif; ?> · <a href="accessibility">Accessibility</a> · <a href="rules">House rules and safety tips</a> · <a href="terms">Terms and conditions</a> · <a href="privacy">Privacy policy</a><?php if (!$user && setting('demo_enabled') === '1'): ?> · <a href="demo">Demo</a><?php endif; ?></p>
            <div class="footer-actions">
                <?php if ($user && can_moderate($user)): $isModerator = is_moderator($user) && !is_admin($user); $pendingReview = pending_count() + ($isModerator ? 0 : pending_member_count()) + (moderator_can($user, 'organisations') ? pending_organisation_count() : 0); ?>
                    <a class="button small" href="admin"<?= basename($_SERVER['SCRIPT_NAME'] ?? '', '.php') === 'admin' ? ' aria-current="page"' : '' ?>><?= $isModerator ? 'Moderation' : 'Admin' ?><?= $pendingReview ? ' <span class="badge" title="Items waiting for review">' . $pendingReview . '</span>' : '' ?></a>
                    <?php if (is_admin($user)): // admins can see exactly what moderators get, and switch back ?>
                        <?php if (!empty($_SESSION['admin_view_as_moderator'])): ?>
                            <a class="button small ghost" href="admin?view=admin">Back to admin view</a>
                        <?php else: ?>
                            <a class="button small ghost" href="admin?view=moderator">Moderation view</a>
                        <?php endif; ?>
                    <?php endif; ?>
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
            <a class="footer-brand-link" href="https://github.com/MichelleFindlay/EuphoriaExchange/blob/main/LICENSE" target="_blank" rel="noopener noreferrer license">GPL-3.0 license</a>
            <span class="footer-brand-lead" aria-hidden="true">-</span>
            <span class="footer-brand-extra">
                <a class="footer-brand-link" href="https://github.com/MichelleFindlay/EuphoriaExchange/issues" target="_blank" rel="noopener noreferrer">Report a Bug</a>
                <span aria-hidden="true">-</span>
                <a class="footer-brand-link" href="https://github.com/MichelleFindlay/EuphoriaExchange/issues" target="_blank" rel="noopener noreferrer">Request a Feature</a>
            </span>
        </div>
    </div>
</footer>
</body>
</html>
<?php
    if (defined('EE_PAGE_BUFFERED') && ob_get_level() > 0) {
        echo route_external_links(add_error_summary((string) ob_get_clean(), field_errors_shown()));
    }
}

/** Whether an address is on another website (not this site's own address or the one being visited). */
function is_external_url(string $url): bool
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    if ($host === '' || !preg_match('~^https?://~i', $url)) {
        return false; // a link within the site
    }
    $own = [strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) ?? '')];
    if (function_exists('message_site_host')) {
        $own[] = strtolower(message_site_host());
    }
    return !in_array($host, array_filter($own), true);
}

/* ---------- Trusted websites (no "You're leaving" warning) ---------- */

/** Most entries in the trusted websites list. */
const TRUSTED_LINKS_MAX = 100;

/**
 * Turns the admin's list (one per line, or separated by commas) into clean patterns, and the
 * entries it couldn't use. A pattern is a website, optionally with the start of a path:
 *   example.org          example.org and www.example.org, any page
 *   *.example.org        example.org and every subdomain (shop.example.org, a.b.example.org)
 *   example.org/help/    only pages under /help/
 *   example.org/*.pdf    * in a path matches anything
 * "https://" and a trailing slash on a bare website are ignored. Too-broad entries such as
 * "*", "*.com" or "*.co.uk" (anyone can register under those) are refused; "*.gov.uk" is fine.
 * Returns [patterns, refused].
 */
function parse_trusted_links(string $raw): array
{
    $patterns = [];
    $refused = [];
    foreach (preg_split('/[\s,]+/u', $raw) ?: [] as $entry) {
        $entry = strtolower(trim($entry));
        if ($entry === '') {
            continue;
        }
        $clean = preg_replace('~^(?:https?:)?//~', '', $entry) ?? $entry;
        [$host, $path] = array_pad(explode('/', $clean, 2), 2, null);
        $host = preg_replace('/:\d+$/', '', (string) $host) ?? '';
        $bare = str_starts_with($host, '*.') ? substr($host, 2) : $host;
        $labels = explode('.', $bare);
        // A real website name: letters, digits and hyphens, at least "name.tld", with * only as a leading "*.".
        $ok = preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z0-9-]{2,}$/', $bare)
            && !(str_starts_with($host, '*.') && (count($labels) < 2 || (count($labels) === 2 && strlen($labels[0]) <= 3 && in_array($labels[0], ['co', 'com', 'org', 'net', 'ltd', 'plc', 'me'], true))));
        if (!$ok) {
            $refused[] = $entry;
            continue;
        }
        $path = $path === null || $path === '' ? '' : '/' . $path;
        $pattern = $host . $path;
        if (!in_array($pattern, $patterns, true)) {
            $patterns[] = $pattern;
        }
        if (count($patterns) >= TRUSTED_LINKS_MAX) {
            break;
        }
    }
    return [$patterns, $refused];
}

/** The trusted websites set in Admin → Settings. */
/**
 * Trusted until an admin saves their own list (they can take it off): the project's own
 * GitHub pages, which the footer links to (the code, its licence, reporting a bug).
 */
const TRUSTED_LINKS_DEFAULT = "github.com/michellefindlay/euphoriaexchange";

function trusted_link_patterns(): array
{
    return parse_trusted_links((string) (setting('trusted_links') ?? TRUSTED_LINKS_DEFAULT))[0];
}

/** Whether a link to another website is on the trusted list, so it opens without the warning. */
function url_is_trusted(string $url, ?array $patterns = null): bool
{
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    $host = strtolower((string) $parts['host']);
    $path = (string) ($parts['path'] ?? '/');
    foreach ($patterns ?? trusted_link_patterns() as $pattern) {
        [$patternHost, $patternPath] = array_pad(explode('/', $pattern, 2), 2, null);
        $hostOk = str_starts_with($patternHost, '*.')
            ? ($host === substr($patternHost, 2) || str_ends_with($host, substr($patternHost, 1)))
            : ($host === $patternHost || $host === 'www.' . $patternHost);
        if (!$hostOk) {
            continue;
        }
        if ($patternPath === null) {
            return true; // any page on that website
        }
        $regex = '~^' . str_replace('\*', '.*', preg_quote('/' . $patternPath, '~')) . '~i';
        if (preg_match($regex, $path)) {
            return true;
        }
    }
    return false;
}

/** The warning page's address for a link to another website ("You're leaving …"). */
function leaving_url(string $url): string
{
    return 'leaving?to=' . rawurlencode($url);
}

/**
 * Sends every link to another website through the warning page (leaving.php): nobody should
 * need to leave the site, and being asked to is a common scam. Not the Exit site button (it
 * must leave at once), links marked data-direct (the warning page's own "Continue"), or
 * websites on the trusted list (Admin → Settings → Trusted websites).
 */
function route_external_links(string $html): string
{
    $trusted = null;
    if (str_contains($html, 'http')) {
        try {
            $trusted = trusted_link_patterns();
        } catch (Throwable) {
            $trusted = []; // e.g. before the database is set up
        }
    }
    return preg_replace_callback('~<a\b[^>]*>~i', static function (array $m) use (&$trusted): string {
        $tag = $m[0];
        if (str_contains($tag, 'id="quick-exit"') || str_contains($tag, 'data-direct')
            || !preg_match('~\shref="(https?://[^"]+)"~i', $tag, $href)) {
            return $tag;
        }
        $url = html_entity_decode($href[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (!is_external_url($url) || url_is_trusted($url, $trusted)) {
            return $tag; // within the site, or a website the admins trust
        }
        return str_replace($href[0], ' href="' . e(leaving_url($url)) . '"', $tag);
    }, $html) ?? $html;
}

/** Every error field_error() has shown on this page: [[id, message], ...]. */
function field_errors_shown(?array $add = null): array
{
    static $shown = [];
    if ($add !== null) {
        $shown[] = $add;
    }
    return $shown;
}

/**
 * Without needing JavaScript: puts a "There's a problem" summary, linking to each error, at the
 * top of the page, and marks the field before each error aria-invalid and describes it with the
 * error (a group of choices, the fieldset, is described instead). app.js adds the same links to
 * the field itself and moves focus to the summary.
 */
function add_error_summary(string $html, array $errors): string
{
    $marker = '<!--ee-error-summary-->';
    if (!$errors) {
        return str_replace($marker, '', $html);
    }
    // Link each error to its field, last first, so earlier positions don't move.
    $positions = [];
    foreach ($errors as [$id]) {
        if (($pos = strpos($html, 'id="' . $id . '"')) !== false && ($start = strrpos(substr($html, 0, $pos), '<')) !== false) {
            $positions[$id] = $start;
        }
    }
    arsort($positions);
    foreach ($positions as $id => $errorStart) {
        $windowStart = max(0, $errorStart - 8000);
        $window = substr($html, $windowStart, $errorStart - $windowStart);
        if (!preg_match_all('/<(input|select|textarea)\b[^>]*>/i', $window, $fields, PREG_OFFSET_CAPTURE)) {
            continue;
        }
        $target = null;
        for ($i = count($fields[0]) - 1; $i >= 0; $i--) {
            if (!preg_match('/\btype="(hidden|submit|button|reset)"/i', $fields[0][$i][0])) {
                $target = $fields[0][$i];
                break;
            }
        }
        if ($target === null) {
            continue;
        }
        $between = substr($window, $target[1] + strlen($target[0]));
        if (preg_match('/<\/?form\b/i', $between)) {
            continue; // not the same form
        }
        if (preg_match('/<(label|legend)\b/i', $between)) {
            continue; // another field's label comes first: the error belongs to a field after it (app.js links those)
        }
        $isChoice = (bool) preg_match('/\btype="(radio|checkbox)"/i', $target[0]);
        $closesGroup = stripos($between, '</fieldset>') !== false;
        $invalid = true;
        if ($isChoice || $closesGroup) {
            // A group of choices: describe the fieldset instead (it can't be "invalid").
            $searchUpTo = $closesGroup ? $target[1] + strlen($target[0]) + stripos($between, '</fieldset>') : $target[1];
            $open = strripos(substr($window, 0, $searchUpTo), '<fieldset');
            if ($open === false || (!$closesGroup && stripos(substr($window, $open, $target[1] - $open), '</fieldset') !== false)) {
                continue; // no group still open around it
            }
            $tagEnd = strpos($window, '>', $open);
            $target = [substr($window, $open, $tagEnd - $open + 1), $open];
            $invalid = false;
        }
        $tag = $target[0];
        if (preg_match('/\baria-describedby="([^"]*)"/', $tag, $m)) {
            $newTag = str_replace($m[0], 'aria-describedby="' . trim($m[1] . ' ' . $id) . '"', $tag);
        } else {
            $newTag = preg_replace('/\s*\/?>$/', ' aria-describedby="' . $id . '"$0', $tag, 1);
        }
        if ($invalid && !str_contains($newTag, 'aria-invalid=')) {
            $newTag = preg_replace('/\s*\/?>$/', ' aria-invalid="true"$0', (string) $newTag, 1);
        }
        $html = substr_replace($html, (string) $newTag, $windowStart + $target[1], strlen($tag));
    }
    $count = count($errors);
    $summary = '<div class="error-summary" role="alert" tabindex="-1" data-server-summary>'
        . '<h2>' . ($count === 1 ? 'There\'s a problem' : 'There are ' . $count . ' problems') . '</h2><ul>';
    foreach ($errors as [$id, $message]) {
        $summary .= '<li><a href="#' . e($id) . '">' . e($message) . '</a></li>';
    }
    return str_replace($marker, $summary . '</ul></div>', $html);
}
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
    <input id="pronouns" name="pronouns" value="<?= e($v['pronouns']) ?>" placeholder="e.g. she/her, they/them" list="pronoun-suggestions" autocomplete="off"><?= pronoun_datalist() ?>

    <label for="email">Email <span class="hint">never shown to other members</span></label>
    <input id="email" name="email" type="email" value="<?= e($v['email']) ?>" autocomplete="email" required>
    <?= field_error($errors, 'email') ?>

    <div class="label-row"><label for="area">Your general area <span class="hint">optional, e.g. a town or neighbourhood, never your address</span></label><?= places_info_tip() ?></div>
    <input id="area" name="area" value="<?= e($v['area']) ?>" list="area-suggestions" autocomplete="off"><?= area_datalist() ?>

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
/** Icon shown above a main link's short label in the phone tab bar (hidden on wider screens). */
function nav_icon(string $href): string
{
    $paths = [
        './' => '<path d="M6 7h12l1 14H5z"></path><path d="M9 7a3 3 0 0 1 6 0"></path>',
        'wanted' => '<circle cx="11" cy="11" r="7"></circle><path d="M20 20l-4-4"></path>',
        'meetups' => '<rect x="3" y="5" width="18" height="16" rx="2"></rect><path d="M3 10h18M8 3v4M16 3v4"></path>',
        'listing-form' => '<circle cx="12" cy="12" r="9"></circle><path d="M12 8v8M8 12h8"></path>',
        'my-listings' => '<path d="M9 6h12M9 12h12M9 18h12M4 6h.01M4 12h.01M4 18h.01"></path>',
        'login' => '<path d="M14 3h5a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-5M10 17l5-5-5-5M15 12H3"></path>',
        'account-status' => '<circle cx="12" cy="8" r="3.5"></circle><path d="M5 21v-1a7 7 0 0 1 14 0v1"></path>',
        'account' => '<circle cx="12" cy="8" r="3.5"></circle><path d="M5 21v-1a7 7 0 0 1 14 0v1"></path>',
        'register' => '<circle cx="10" cy="8" r="3.5"></circle><path d="M3 21v-1a7 7 0 0 1 12.5-4.3M19 14v6M16 17h6"></path>',
    ];
    return isset($paths[$href])
        ? '<svg class="nav-icon" aria-hidden="true" viewBox="0 0 24 24" focusable="false">' . $paths[$href] . '</svg>'
        : '';
}

/**
 * The search icon in the header. Opens a small search box (like the notifications dropdown);
 * without JavaScript it's a plain link to Browse, which has the full search and filters.
 */
/** "Fits me" under the header search box, for members who've saved sizes (ticked when it's on for this device). */
function search_fits_me_option(): string
{
    $user = current_user();
    if ($user === null || !is_approved($user) || !has_fit_profile($user)) {
        return '';
    }
    $on = ($_COOKIE[FITS_ME_COOKIE] ?? '') === '1';
    // While it's on, a hidden 0 is sent if it's unticked, so unticking turns it off.
    return ($on ? '<input type="hidden" name="might_fit" value="0">' : '')
        . '<label class="check search-fits-me"><input type="checkbox" name="might_fit" value="1"' . ($on ? ' checked' : '') . '> Fits me (only my sizes)</label>';
}

function search_dropdown(): string
{
    $q = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
    $html = '<div class="notify-menu search-menu">'
        . '<a class="icon-nav" href="./#browse-filters" id="search-toggle" aria-label="Search" title="Search"'
        . ' aria-haspopup="dialog" aria-expanded="false" aria-controls="search-panel">'
        . '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false"><circle cx="11" cy="11" r="7"></circle><path d="M20 20l-4-4"></path></svg>'
        . '<span class="sr-only">Search</span></a>'
        . '<div class="notify-panel search-panel" id="search-panel" role="dialog" aria-labelledby="search-title" hidden>'
        . '<div class="notify-panel-head"><h2 id="search-title">Search listings</h2></div>'
        . '<form method="get" action="./" class="search-panel-form">'
        . '<div class="browse-search">'
        . '<label class="sr-only" for="nav-q">Search listings</label>'
        . '<svg class="browse-search-icon" aria-hidden="true" viewBox="0 0 24 24" width="20" height="20"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/></svg>'
        . '<input id="nav-q" class="browse-search-input" name="q" type="search" placeholder="e.g. black boots" value="' . e($q) . '" autocomplete="off" enterkeyhint="search">'
        . '<button type="submit" class="button browse-search-go">Search</button>'
        . '</div>'
        . search_fits_me_option()
        . '</form>';
    $cats = function_exists('enabled_categories') ? enabled_categories() : [];
    if ($cats) {
        $html .= '<div class="search-panel-cats"><p class="hint">Or browse a category</p><ul>';
        foreach ($cats as $slug => $c) {
            $html .= '<li><a class="filter-chip" href="./?cat=' . e(rawurlencode((string) $slug)) . '">' . e($c['name']) . '</a></li>';
        }
        $html .= '</ul></div>';
    }
    return $html . '<a class="notify-panel-all" href="./#browse-filters">More filters on Browse</a></div></div>';
}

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
    $id = 'error-' . preg_replace('/[^a-z0-9_-]/i', '-', $key) . '-' . $count;
    field_errors_shown([$id, (string) $errors[$key]]); // for the summary at the top (add_error_summary())
    return '<p class="field-error" id="' . e($id) . '">'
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

function pin_svg(): string
{
    return '<svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" width="14" height="14">'
        . '<path d="M9 3h6l-1 6 4 4H6l4-4-1-6zM12 13v8"/></svg>';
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
        'lend' => 'To borrow',
        default => '',
    } . (($l['kind'] === 'sell' && !empty($l['lendable'])) ? ' · or borrow' : '');
}

/**
 * A listing tile in the browse grid: portrait photo with the favourite heart, then
 * make, title, condition (and size) and price. $href is the link start (the demo uses
 * its own pages).
 */
/** The signed-in member, if they've saved any sizes: for the "Your size" tag on cards (looked up once). */
function card_size_viewer(): ?array
{
    static $viewer = false;
    if ($viewer === false) {
        $user = current_user();
        $viewer = $user !== null && is_approved($user) && has_fit_profile($user) ? $user : null;
    }
    return $viewer;
}

/**
 * A charity pledge as a small heart and percentage over a photo, with the details in a tooltip on
 * hover, focus or tap (put it outside the card's link, so a tap shows the details). $more follows
 * "Pledged 10% to <charity>".
 */
function pledge_chip(int $percent, string $charity, string $more): string
{
    return tip_label('<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10z"/></svg>' . $percent . '%',
        '<strong>' . $percent . '% to ' . e($charity) . '</strong> ' . e($more), 'pledge-chip', true);
}

/**
 * A small label with an explanation in a tooltip, shown on hover, keyboard focus or tap (the same
 * look everywhere). $labelHtml and $tipHtml are already escaped. $focusable: give it its own tab
 * stop (only outside links; inside a link, the first tap on a touch screen shows the tooltip,
 * app.js). Screen readers read the explanation with the label.
 */
function tip_label(string $labelHtml, string $tipHtml, string $class = '', bool $focusable = false): string
{
    return '<span class="tipped' . ($class !== '' ? ' ' . e($class) : '') . '" data-tip' . ($focusable ? ' tabindex="0"' : '') . '>'
        . $labelHtml . '<span class="tip" role="tooltip"> ' . $tipHtml . '</span></span>';
}

function listing_card(array $l, string $href = 'listing?id='): string
{
    $photo = photo_thumb_url($l['photo'] ?? null);
    $isDemo = $href !== 'listing?id=';
    $link = $href . (int) $l['id'];
    $condition = CONDITIONS_SHORT[$l['item_condition'] ?? ''] ?? '';
    $size = trim((string) ($l['size'] ?? ''));
    $details = implode(' · ', array_filter([$size, $condition]));
    $sizeViewer = $href === 'listing?id=' ? card_size_viewer() : null;
    $fitsMe = $sizeViewer !== null && (int) ($l['user_id'] ?? 0) !== (int) $sizeViewer['id'] && listing_fits_sizes($l, $sizeViewer);
    ob_start(); ?>
    <div class="card-wrap">
        <div class="card-media">
            <a class="card-photo<?= $photo ? '' : ' no-photo' ?>" href="<?= e($link) ?>" tabindex="-1" aria-hidden="true">
                <?php if ($photo): ?>
                    <img src="<?= e($photo) ?>" alt="" loading="lazy">
                <?php else: ?>
                    <?= listing_placeholder((string) $l['category'], (string) ($l['subcategory'] ?? '')) ?>
                <?php endif; ?>
            </a>
            <?php if (($l['status'] ?? '') === 'done'): ?><span class="card-flag card-flag-sold">Sold</span><?php elseif (!empty($l['reserved'])): ?><span class="card-flag">Reserved</span><?php elseif (!empty($l['is_new'])): ?><span class="card-flag card-flag-new">New<span class="sr-only"> since your last visit</span></span><?php endif; ?>
            <?php if ($donation = $l['demo_donation'] ?? listing_donation($l)): ?>
                <?= pledge_chip((int) $donation['percent'], (string) $donation['charity']['name'], 'The seller will give this share of the price to the charity when it sells.') ?>
            <?php endif; ?>
            <?php if ($isDemo): ?>
                <?php if (!empty($l['demo_favourites'])): ?><span class="heart heart-static"><?= heart_svg() ?><span class="heart-count"><?= (int) $l['demo_favourites'] ?></span></span><?php endif; ?>
            <?php else: ?>
                <?= favourite_heart((int) $l['id'], (int) ($l['user_id'] ?? 0)) ?>
            <?php endif; ?>
        </div>
        <a class="card" href="<?= e($link) ?>">
            <span class="card-make"><?= e(listing_make($l)) ?></span>
            <span class="card-title"><?= e($l['title']) ?></span>
            <?php if ($details !== ''): ?><span class="card-condition"><?= e($details) ?><?php if ($fitsMe): ?> <?= tip_label('Your size', 'In a size you\'ve saved on Account → Sizes, or close to your measurements. Only you see this.', 'fit-tag') ?><?php endif; ?></span><?php endif; ?>
            <span class="card-price card-price-<?= e($l['kind']) ?>"><?= listing_card_price($l) ?><?= listing_was_price_html($l, 'card-was') ?></span>
        </a>
    </div>
    <?php
    return (string) ob_get_clean();
}

/** Already-escaped HTML describing price / swap terms. */
function listing_price_label(array $l): string
{
    // Lifts are always free favours, whatever an older listing asked for in return (lift_rules()).
    if (subcategory_rules((string) ($l['category'] ?? ''), (string) ($l['subcategory'] ?? ''))['lift']) {
        return 'Free lift';
    }
    return match ($l['kind']) {
        'sell' => e(money($l['price_pence'] !== null ? (int) $l['price_pence'] : null)),
        'free' => 'Free',
        'swap' => $l['swap_for'] !== '' ? 'Swap for: ' . e($l['swap_for']) : 'Open to swaps',
        'time' => $l['swap_for'] !== '' ? 'In return: ' . e($l['swap_for']) : 'Time-swap',
        'lend' => 'To borrow' . (!empty($l['loan_max_days']) ? ' (up to ' . e(book_loan_length_label((int) $l['loan_max_days'])) . ')' : ''),
        default => '',
    } . (($l['kind'] === 'sell' && !empty($l['lendable'])) ? ' · or borrow it' : '');
}
