<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$admin = require_moderator();
$adminId = (int) $admin['id'];
// Admins can switch to the moderator view to see (and use) exactly what moderators get, with the
// permissions set in Settings, then switch back. Only the view changes, never their account.
$realAdmin = is_admin($admin);
if ($realAdmin && isset($_GET['view']) && in_array($_GET['view'], ['moderator', 'admin'], true)) {
    $_SESSION['admin_view_as_moderator'] = $_GET['view'] === 'moderator';
    redirect('admin');
}
$moderatorPreview = $realAdmin && !empty($_SESSION['admin_view_as_moderator']);
$isSiteAdmin = $realAdmin && !$moderatorPreview;
$permissionsOf = $moderatorPreview ? ['is_admin' => 0, 'is_moderator' => 1] + $admin : $admin;

const ADMIN_TABS = [
    'overview' => 'Overview',
    'review'   => 'Review',
    'reports'  => 'Reports',
    'activity' => 'Activity',
    'stats'    => 'Stats',
    'announcements' => 'Announcements',
    'users'    => 'Members',
    'listings' => 'Listings',
    'meetups'  => 'Events & places',
    'charity'  => 'Charity',
    'organisations' => 'Organisations',
    'pages'    => 'Pages',
    'email'    => 'E-mail',
    'updates'  => 'Updates',
    'health'   => 'Site health',
    'settings' => 'Settings',
];
/** Settings is split into these pages (admin?tab=settings&section=…), each saved on its own. */
const ADMIN_SETTINGS_SECTIONS = [
    'general'     => 'General',
    'features'    => 'Features & limits',
    'joining'     => 'Joining & privacy',
    'moderation'  => 'Moderation',
    'categories'  => 'Categories',
    'connections' => 'Connections',
    'maintenance' => 'Maintenance',
];
/**
 * Every panel on the Settings pages: its id => [section, name, other words people might search for].
 * Used by the search box on Settings, and to send each save back to the panel it came from.
 */
const ADMIN_SETTINGS_FIND = [
    'branding'              => ['general', 'Site name and logos', 'branding title logo picture dark mode light high contrast logo only name text'],
    'pride-flags'           => ['general', 'Pride flags', 'flag stripe rainbow header footer random colours'],
    'exit-address'          => ['general', 'Quick exit address', 'exit escape esc safety leave button'],
    'features'              => ['features', 'Features', 'switch turn on off feature gifs push discord messages'],
    'giphy'                 => ['features', 'GIFs (GIPHY key and rating)', 'gif giphy rating api key'],
    'limits'                => ['features', 'Limits', 'limit maximum most how many photos listings per day'],
    'site-extras'           => ['features', 'Wanted section, demo and archiving', 'wanted demo example archive old conversations'],
    'cat-seasons'           => ['features', 'The cat\'s outfits', 'cat booknook season seasonal hat bandana flag pride lgbt trans bi lesbian ace pan nonbinary intersex christmas halloween'],
    'privacy-joining'       => ['joining', 'Who can join, last seen and pausing', 'join sign up signup register open closed invite only pause paused last seen privacy typing'],
    'prelaunch'             => ['joining', 'Launch countdown and pre-registration', 'launch countdown prelaunch pre-register preregister registration opening date coming soon list email discord'],
    'member-access'         => ['joining', 'Members only and approving new members', 'members only visitors public events places approve approval new members question areas suggestions'],
    'badges'                => ['joining', 'Badges', 'badge profile'],
    'invites'               => ['joining', 'Invite codes', 'invite invitation code join'],
    'moderator-permissions' => ['moderation', 'What moderators can do', 'moderator permissions team mods'],
    'listing-review'        => ['moderation', 'Review new listings before they go live', 'review approve approval listings'],
    'word-lists'            => ['moderation', 'Word lists', 'words banned blocked terms filter swear review'],
    'report-notes-settings' => ['moderation', 'Quick notes for reports', 'reports notes templates replies canned outcome dismiss reviewed'],
    'trusted-links'         => ['moderation', 'Trusted websites', 'links trusted websites leaving warning urls'],
    'categories'            => ['categories', 'Categories and subcategories', 'category categories subcategory subcategories hide'],
    'connections-summary'   => ['connections', 'What\'s connected', 'connections on off'],
    'community-chat'        => ['connections', 'Community chat', 'chat discord matrix webhook post channel room test message photo picture embed card'],
    'discord-verification'  => ['connections', 'Discord verification', 'discord verify verification role roles bot server invite'],
    'wallet-passes'         => ['connections', 'Wallet passes', 'wallet apple google pass qr card certificate'],
    'backup'                => ['maintenance', 'Database backup', 'backup download sql export database'],
    'cron'                  => ['maintenance', 'Background tasks (cron)', 'cron background tasks outbox failed emails schedule secret'],
];
/** Settings panels matching a search ("discord", "invite code"): every word must appear in its name, words or page. */
function admin_settings_find(string $query): array
{
    $words = preg_split('/\s+/u', mb_strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (!$words) {
        return [];
    }
    return array_filter(ADMIN_SETTINGS_FIND, static function (array $panel) use ($words): bool {
        $text = mb_strtolower($panel[1] . ' ' . $panel[2] . ' ' . ADMIN_SETTINGS_SECTIONS[$panel[0]]);
        foreach ($words as $word) {
            if (!str_contains($text, $word)) {
                return false;
            }
        }
        return true;
    });
}
// Moderators see the tabs their permissions allow (Settings → What moderators can do).
$can = static fn (string $permission): bool => moderator_can($permissionsOf, $permission);
$moderatorTabs = array_filter([
    'overview' => ADMIN_TABS['overview'],
    'review'   => $can('review') || $can('approve_members') || $can('organisations') ? ADMIN_TABS['review'] : null,
    'reports'  => $can('reports') ? ADMIN_TABS['reports'] : null,
    'users'    => $can('members') ? ADMIN_TABS['users'] : null,
    'listings' => $can('remove_listings') ? ADMIN_TABS['listings'] : null,
    'organisations' => $can('organisations') ? ADMIN_TABS['organisations'] : null,
]);
/*
 * Changes that could hand someone else the site (where sign-in emails go, new admins,
 * turning off someone's 2FA, deleting accounts, installing code) need the admin's
 * password again within the last ADMIN_REAUTH_MINUTES. Backups check this too.
 */
const ADMIN_REAUTH_ACTIONS = ['save_email', 'make_admin', 'reset_2fa', 'delete', 'updates_install', 'updates_auto_save', 'save_chat', 'save_discord', 'save_wallet'];
const ADMIN_REAUTH_TABS = ['users', 'email', 'updates', 'settings'];
/** A password box for a form whose change needs the admin's password, while it isn't confirmed. */
/** How this admin can confirm it's them, for the labels: password, plus an authenticator code if they use one. */
$reauthWhat = !empty($admin['totp_secret']) ? 'Your password or authenticator code' : 'Your password';
/** "Use a passkey" (shown by app.js when the browser supports passkeys and the admin has one). */
$reauthPasskey = static function () use ($admin): string {
    if (!function_exists('passkeys_available') || !passkeys_available() || passkey_count((int) $admin['id']) === 0) {
        return '';
    }
    return '<button type="button" class="button small ghost reauth-passkey" data-reauth-passkey data-csrf="' . e(csrf_token()) . '" hidden>'
        . '<svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16"><circle cx="8" cy="8" r="4"/><path d="M10.8 10.8 20 20M16 16l2-2M18 18l2-2"/></svg>Use a passkey</button>'
        . '<span class="reauth-passkey-error flash flash-error" role="alert" hidden></span>';
};
/** The box for confirming it's you, in a form whose change needs it (while it isn't confirmed). */
$reauthField = static function (string $id) use ($admin, $reauthWhat, $reauthPasskey): string {
    if (admin_recently_confirmed($admin)) {
        return '';
    }
    return '<div class="reauth-field"><label for="' . e($id) . '">' . e($reauthWhat) . ' <span class="hint">needed to save this; then not again for '
        . ADMIN_REAUTH_MINUTES . ' minutes</span></label>'
        . '<div class="reauth-row"><input id="' . e($id) . '" name="reauth_password" type="password" autocomplete="current-password" required data-reauth-input>'
        . $reauthPasskey() . '</div>'
        . '<p class="hint reauth-waiting" id="' . e($id) . '-note" hidden>Saving is greyed out until you confirm it\'s you.</p></div>';
};
$visibleTabs = $isSiteAdmin ? ADMIN_TABS : $moderatorTabs;
$requestedTab = input($_GET, 'tab', 20);
if (!$isSiteAdmin && isset(ADMIN_TABS[$requestedTab]) && !isset($moderatorTabs[$requestedTab])) {
    http_response_code(403);
    exit('Moderators can only use the parts of moderation an admin has given them.');
}
$tab = isset($visibleTabs[$requestedTab]) ? $requestedTab : (string) array_key_first($visibleTabs ?: ['review' => '']);
$q = input($_GET, 'q', 100);
$editId = (int) ($_GET['edit'] ?? 0);
$section = input($_GET, 'section', 20);
$section = isset(ADMIN_SETTINGS_SECTIONS[$section]) ? $section : 'general';
$settingsFind = input($_GET, 'find', 60);

/**
 * After a Settings save: back to the page and panel it came from, with its messages shown in
 * that panel (not at the top of the page), so you can see what happened where you were.
 */
$settingsDone = static function (string $panel, ?string $inSection = null): never {
    $inSection ??= ADMIN_SETTINGS_FIND[$panel][0] ?? 'general';
    foreach (take_flashes() as $f) {
        $_SESSION['panel_notes'][$panel][] = [$f['type'], $f['message']];
    }
    redirect('admin?tab=settings&section=' . $inSection . '#' . $panel);
};
/** The messages waiting for one Settings panel, shown (once) at its top. */
$panelNotes = static function (string $panel): string {
    $html = '';
    foreach ($_SESSION['panel_notes'][$panel] ?? [] as [$noteType, $noteText]) {
        $html .= '<p class="flash flash-' . e((string) $noteType) . '" role="' . ($noteType === 'error' ? 'alert' : 'status') . '">' . e((string) $noteText) . '</p>';
    }
    unset($_SESSION['panel_notes'][$panel]);
    return $html;
};

// Add/edit forms re-show with these when validation fails.
$formErrors = [];
$formValues = null;

/* ---------- Actions ---------- */
if (is_post()) {
    verify_csrf();
    $action = input($_POST, 'action', 30);
    // Approves or rejects one pending listing (Review tab, alone or ticked with others). Returns null when
    // done, or why it couldn't be. $quiet leaves the success message to the caller.
    $reviewListing = function (int $postId, string $do, string $reason, bool $quiet = false) use ($admin, $adminId, $isSiteAdmin): ?string {
        $stmt = db()->prepare("SELECT * FROM listings WHERE id = ? AND status = 'pending'");
        $stmt->execute([$postId]);
        $listing = $stmt->fetch();
        if (!$listing) {
            return 'That listing is no longer waiting for review.';
        }
        $ownerId = (int) $listing['user_id'];
        if (!$isSiteAdmin && acts_for($admin, $ownerId)) { // their own, or an organisation's they run
            return 'Your own listings need reviewing by another moderator or an admin.';
        }
        if ($do === 'approve') {
            db()->prepare("UPDATE listings SET status = 'active', review_note = '', created_at = CURRENT_TIMESTAMP,
                updated_at = CURRENT_TIMESTAMP, availability_confirmed_at = UTC_TIMESTAMP(), availability_reminder_at = NULL WHERE id = ?")
                ->execute([$postId]);
            record_admin_action($adminId, 'approve_listing', 'listing', $postId, $listing['title']);
            chat_announce_listing($postId); // to the community chat, if set up
            if ($ownerId !== $adminId) {
                // From the site's own account, not whoever reviewed it (replies reach the whole team).
                send_message($postId, site_account_id(), $ownerId,
                    "Good news: your listing \"{$listing['title']}\" has been approved and is now live.");
                $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
                $stmt->execute([$ownerId]);
                if ($owner = $stmt->fetch()) {
                    send_listing_approved_email($owner, $listing);
                }
            }
            if (!$quiet) {
                flash('success', 'Approved: "' . $listing['title'] . '" is live.');
            }
            return null;
        }
        db()->prepare("UPDATE listings SET status = 'rejected', review_note = ? WHERE id = ?")
            ->execute([$reason, $postId]);
        record_admin_action($adminId, 'reject_listing', 'listing', $postId, $listing['title'], $reason);
        if ($ownerId !== $adminId) {
            send_message($postId, site_account_id(), $ownerId,
                "Your listing \"{$listing['title']}\" wasn't approved."
                . ($reason !== '' ? "\n\nReason: {$reason}" : '')
                . "\n\nYou can edit it and send it for review again, or reply here if you have a question.");
        }
        if (!$quiet) {
            flash('success', 'Not approved. The lister has been sent a message.');
        }
        return null;
    };

    $moderatorActions = array_merge(
        $can('review') ? ['approve', 'reject', 'bulk_review', 'approve_bundle', 'reject_bundle', 'site_reply', 'site_reply_done'] : [],
        $can('approve_members') ? ['approve_member', 'reject_member'] : [],
        $can('reports') ? ['resolve_report', 'dismiss_report', 'claim_report', 'unclaim_report', 'report_team_note',
            'hide_message', 'unhide_message', 'hide_photo', 'unhide_photo'] : [],
        $can('remove_listings') ? ['delete_listing'] : [],
        $can('organisations') ? ['approve_org', 'reject_org', 'approve_org_name', 'reject_org_name', 'hide_org', 'show_org'] : [],
        $can('members') ? ['warn_member', 'restrict_member', 'add_member_note'] : [],
    );
    if (!$isSiteAdmin && !in_array($action, $moderatorActions, true)) {
        // Suspensions, admin rights, settings and badges given by hand stay with site admins.
        http_response_code(403);
        exit('Moderators can only use the parts of moderation an admin has given them.');
    }
    $back = 'admin?tab=' . $tab . ($tab === 'settings' ? '&section=' . $section : '') . ($q !== '' ? '&q=' . urlencode($q) : '')
        . ($tab === 'users' && (int) ($_GET['member'] ?? 0) > 0 ? '&member=' . (int) $_GET['member'] : '');
    $postId = (int) ($_POST['id'] ?? 0);

    if ($action === 'reauth') {
        $problem = admin_reauth_problem($admin, is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '');
        if ($problem === '') {
            admin_mark_confirmed($admin);
            flash('success', 'Confirmed. You can make sensitive changes for the next ' . ADMIN_REAUTH_MINUTES . ' minutes.');
        } else {
            flash('error', $problem);
        }
        redirect($back);
    }
    if (in_array($action, ADMIN_REAUTH_ACTIONS, true) && !admin_recently_confirmed($admin)) {
        // These forms carry their own password box (admin_reauth_field()), so confirming and
        // saving is one step. Without it, or with the wrong password, nothing is changed.
        $inlinePassword = is_string($_POST['reauth_password'] ?? null) ? $_POST['reauth_password'] : '';
        $inlineProblem = $inlinePassword === '' ? 'That change needs you to confirm it\'s you: type your password (or an authenticator code) above the save button, or use a passkey.' : admin_reauth_problem($admin, $inlinePassword);
        if ($inlineProblem !== '') {
            $message = 'Nothing was saved. ' . $inlineProblem;
            flash('error', $message);
            $panels = ['save_discord' => 'discord-verification', 'save_chat' => 'community-chat', 'save_wallet' => 'wallet-passes'];
            if (isset($panels[$action])) {
                $settingsDone($panels[$action]); // the message shows in that panel
            }
            redirect($back . '#admin-reauth');
        }
        admin_mark_confirmed($admin);
    }

    switch ($action) {
        /* --- The weekly summary email (admin_digest_lib.php), per admin --- */
        case 'admin_digest_pref':
            $wantsDigest = !empty($_POST['admin_digest']);
            db()->prepare('UPDATE users SET admin_digest = ? WHERE id = ?')->execute([$wantsDigest ? 1 : 0, $adminId]);
            flash('success', $wantsDigest ? 'You\'ll get the weekly summary email on Monday mornings.' : 'You won\'t get the weekly summary email.');
            redirect('admin#overview-digest');

        case 'admin_digest_send':
            if (!mail_enabled()) {
                flash('error', 'Email isn\'t set up yet, so the summary can\'t be sent.');
            } else {
                $digestSent = send_admin_digest($adminId);
                flash($digestSent ? 'success' : 'error', $digestSent ? 'This week\'s summary is on its way to ' . $admin['email'] . '.' : 'The summary couldn\'t be sent. Check the email settings.');
            }
            redirect('admin#overview-digest');

        /* --- Background tasks (cron) --- */
        case 'cron_run_now':
            $report = run_cron(!empty($_POST['daily']));
            flash('success', 'Background tasks ran: ' . $report);
            $settingsDone('cron');

        case 'outbox_retry':
            $n = db()->exec("UPDATE outbox SET status = 'queued', attempts = 0, run_after = UTC_TIMESTAMP(), last_error = '' WHERE status = 'failed'");
            flash('success', (int) $n . ' failed message(s) will be tried again on the next run.');
            $settingsDone('cron');

        case 'outbox_clear_failed':
            $n = db()->exec("DELETE FROM outbox WHERE status = 'failed'");
            flash('success', (int) $n . ' failed message(s) removed.');
            $settingsDone('cron');

        case 'cron_new_key':
            set_setting('cron_key', bin2hex(random_bytes(24)));
            record_admin_action($adminId, 'new_cron_key', 'setting', null, 'Cron secret');
            flash('success', 'New cron secret made. Update the web address in your cron job, or the old one will stop working.');
            $settingsDone('cron');

        case 'updates_auto_save':
            set_setting('auto_updates', !empty($_POST['auto_updates']) ? '1' : '0');
            record_admin_action($adminId, !empty($_POST['auto_updates']) ? 'auto_updates_on' : 'auto_updates_off', 'setting', null, 'Automatic updates');
            flash('success', !empty($_POST['auto_updates'])
                ? 'Automatic updates enabled. They run when cron is configured.'
                : 'Automatic updates disabled.');
            redirect('admin?tab=updates');

        case 'updates_check':
            try {
                $release = app_update_check();
                if ($release === null) {
                    flash('info', 'No published GitHub releases were found.');
                } elseif (app_update_is_newer($release)) {
                    flash('success', 'Release ' . $release['tag_name'] . ' is ready to install.');
                } else {
                    flash('info', 'You are already running the latest published release (' . app_version() . ').');
                }
            } catch (Throwable $ex) {
                flash('error', 'Could not check for updates: ' . $ex->getMessage());
            }
            redirect('admin?tab=updates');

        case 'updates_install':
            try {
                $version = app_update_install_latest();
                if ($version !== null) {
                    record_admin_action($adminId, 'install_update', 'release', null, $version);
                }
                flash($version === null ? 'info' : 'success', $version === null
                    ? 'No newer stable release is available.'
                    : 'Updated successfully to ' . $version . '.');
            } catch (Throwable $ex) {
                flash('error', 'Update failed: ' . $ex->getMessage());
            }
            redirect('admin?tab=updates');

        case 'settings':
            // Each Settings page sends its own part (settings_part) and only that part is saved, so a
            // box that isn't on the page is never switched off by accident. Without one, everything is saved.
            $part = input($_POST, 'settings_part', 20);
            $part = isset(ADMIN_SETTINGS_SECTIONS[$part]) ? $part : '';
            $saving = static fn (string $which): bool => $part === '' || $part === $which;
            $hasEnabledSubcategory = true;
            if ($saving('general')) {
                $siteName = trim(input($_POST, 'site_name', 100));
                if ($siteName === '') {
                    flash('error', 'Site name cannot be blank; the existing name was kept.');
                } else {
                    set_setting('site_name', $siteName);
                }
                // The logos: the main one (light mode), and optional ones for dark mode and high contrast.
                $logoNames = ['site_logo' => 'Logo', 'site_logo_dark' => 'Dark mode logo', 'site_logo_contrast' => 'High contrast logo'];
                foreach ($logoNames as $logoSetting => $logoName) {
                    $oldSiteLogo = setting($logoSetting) ?? '';
                    $newSiteLogo = null;
                    $siteLogoUploadFailed = false;
                    try {
                        $newSiteLogo = store_photo(is_array($_FILES[$logoSetting] ?? null) ? $_FILES[$logoSetting] : null);
                    } catch (RuntimeException $ex) {
                        $siteLogoUploadFailed = true;
                        flash('error', $logoName . ' was not changed: ' . $ex->getMessage());
                    }
                    if ($newSiteLogo !== null) {
                        try {
                            set_setting($logoSetting, $newSiteLogo);
                        } catch (PDOException $ex) {
                            delete_photo($newSiteLogo);
                            throw $ex;
                        }
                        delete_photo($oldSiteLogo);
                    } elseif (!$siteLogoUploadFailed && !empty($_POST['remove_' . $logoSetting])) {
                        set_setting($logoSetting, '');
                        delete_photo($oldSiteLogo);
                    }
                }
                set_setting('logo_only', !empty($_POST['logo_only']) ? '1' : '0');
                // Pride flags for the header and footer stripes: one each, or "random" from a ticked set.
                foreach (PRIDE_FLAG_DEFAULTS as $where => $default) {
                    $flagChoice = input($_POST, 'flag_' . $where, 30);
                    set_setting('flag_' . $where, $flagChoice === 'random' || isset(PRIDE_FLAGS[$flagChoice]) ? $flagChoice : $default);
                }
                $flagSet = is_array($_POST['flag_random_set'] ?? null) ? array_intersect($_POST['flag_random_set'], array_keys(PRIDE_FLAGS)) : [];
                set_setting('flag_random_set', implode(',', array_values($flagSet)));
                $exit = input($_POST, 'exit_url', 500);
                if ($exit !== '' && (!preg_match('~^https://~i', $exit) || !filter_var($exit, FILTER_VALIDATE_URL))) {
                    flash('error', 'The quick exit address must be a full web address starting with https://, so it wasn\'t changed.');
                } else {
                    set_setting('exit_url', $exit);
                }
            }
            if ($saving('categories')) {
                $allCategories = categories();
                $selectedCategories = is_array($_POST['categories'] ?? null)
                    ? array_values(array_intersect(array_keys($allCategories), array_filter($_POST['categories'], 'is_string')))
                    : [];
                $allSubcategories = [];
                foreach ($allCategories as $cat => $category) {
                    foreach (array_keys($category['subs']) as $sub) {
                        $allSubcategories[] = "$cat/$sub";
                    }
                }
                $selectedSubcategories = is_array($_POST['subcategories'] ?? null)
                    ? array_values(array_intersect($allSubcategories, array_filter($_POST['subcategories'], 'is_string')))
                    : [];
                $hasEnabledSubcategory = false;
                foreach ($selectedSubcategories as $key) {
                    [$cat] = explode('/', $key, 2);
                    if (in_array($cat, $selectedCategories, true)) {
                        $hasEnabledSubcategory = true;
                        break;
                    }
                }
                if (!$hasEnabledSubcategory) {
                    flash('error', 'At least one subcategory in an enabled category must stay switched on, so the category settings weren\'t changed.');
                } else {
                    set_setting('disabled_categories', implode(',', array_diff(array_keys($allCategories), $selectedCategories)));
                    set_setting('disabled_subcategories', implode(',', array_diff($allSubcategories, $selectedSubcategories)));
                }
            }
            if ($saving('features')) {
                foreach (array_keys(FEATURE_SWITCHES) as $feature) {
                    set_setting('feature_' . $feature, !empty($_POST['feature_' . $feature]) ? '1' : '0');
                }
                // GIPHY: the key is kept like a password (blank keeps it); the rating limits what can be found.
                if (!empty($_POST['clear_giphy_key'])) {
                    set_setting('giphy_api_key', '');
                } elseif (($giphyKey = input($_POST, 'giphy_api_key', 100)) !== '') {
                    set_setting('giphy_api_key', preg_replace('/[^A-Za-z0-9]/', '', $giphyKey));
                }
                $gifRating = input($_POST, 'gif_rating', 10);
                set_setting('gif_rating', isset(GIF_RATINGS[$gifRating]) ? $gifRating : 'pg');
                foreach (TUNABLE_LIMITS as $limitKey => [, , , $limitMin, $limitMax]) {
                    if (isset($_POST['limit_' . $limitKey]) && is_scalar($_POST['limit_' . $limitKey]) && $_POST['limit_' . $limitKey] !== '') {
                        set_setting('limit_' . $limitKey, (string) max($limitMin, min($limitMax, (int) $_POST['limit_' . $limitKey])));
                    }
                }
                set_setting('wanted_enabled', !empty($_POST['wanted_enabled']) ? '1' : '0');
                set_setting('demo_enabled', !empty($_POST['demo_enabled']) ? '1' : '0');
                foreach (array_keys(BOOKSHELF_CAT_SEASONS) as $season) { // the cat's outfits (book_lib.php)
                    set_setting('cat_season_' . $season, !empty($_POST['cat_season_' . $season]) ? '1' : '0');
                }
                set_setting('auto_archive_days', (string) max(0, min(3650, (int) input($_POST, 'auto_archive_days', 5))));
            }
            if ($saving('joining')) {
                set_setting('default_show_last_seen', !empty($_POST['default_show_last_seen']) ? '1' : '0');
                set_setting('site_paused', !empty($_POST['site_paused']) ? '1' : '0');
                set_setting('site_pause_message', input($_POST, 'site_pause_message', 300));
                $joinMode = input($_POST, 'signup_mode', 10);
                set_setting('signup_mode', in_array($joinMode, ['open', 'invite', 'closed'], true) ? $joinMode : 'open');
                $badgesOn = is_array($_POST['badges_on'] ?? null) ? $_POST['badges_on'] : [];
                set_setting('disabled_badges', implode(',', array_diff(array_keys(PROFILE_BADGES), $badgesOn)));
                set_setting('members_only', !empty($_POST['members_only']) ? '1' : '0');
                set_setting('public_meetups', !empty($_POST['public_meetups']) ? '1' : '0');
                set_setting('require_member_approval', !empty($_POST['require_member_approval']) ? '1' : '0');
                set_setting('join_question', input($_POST, 'join_question', 300));
                // Suggested areas for area boxes: one per line, tidied and without repeats.
                $suggestedAreas = [];
                foreach (preg_split('/\R/u', input($_POST, 'area_suggestions', 10000)) ?: [] as $line) {
                    if (($line = trim($line)) !== '') {
                        $suggestedAreas[mb_strtolower($line)] = mb_substr($line, 0, 100);
                    }
                }
                set_setting('area_suggestions', implode("\n", array_slice(array_values($suggestedAreas), 0, 300)));
            }
            if ($saving('moderation')) {
                foreach (array_keys(MODERATOR_PERMISSIONS) as $permission) {
                    set_setting('mod_perm_' . $permission, !empty($_POST['mod_perm_' . $permission]) ? '1' : '0');
                }
                set_setting('require_approval', !empty($_POST['require_approval']) ? '1' : '0');
            }
            record_admin_action($adminId, 'save_settings', 'setting', null, 'Site settings' . ($part !== '' ? ': ' . ADMIN_SETTINGS_SECTIONS[$part] : ''));
            if ($part !== 'categories' || $hasEnabledSubcategory) {
                flash('success', $part !== '' ? ADMIN_SETTINGS_SECTIONS[$part] . ' saved.' : ($hasEnabledSubcategory ? 'Settings saved.' : 'Other settings saved.'));
            }
            if ($part !== '') {
                $settingsDone('settings-' . $part, $part);
            }
            redirect($back);

        case 'save_word_lists':
            // "Test": check some text against the lists as typed, without saving them.
            if (!empty($_POST['test_words'])) {
                $testText = input($_POST, 'word_test_text', 5000);
                $testBanned = parse_word_list(input($_POST, 'banned_terms', 20000));
                $testReview = parse_word_list(input($_POST, 'review_terms', 20000));
                $_SESSION['word_test'] = [
                    'text' => $testText,
                    'banned_raw' => input($_POST, 'banned_terms', 20000),
                    'review_raw' => input($_POST, 'review_terms', 20000),
                    'result' => word_list_test($testText, $testBanned, $testReview),
                ];
                $settingsDone('word-lists');
            }
            unset($_SESSION['word_test']);
            if (!empty($_POST['reset_banned'])) {
                db()->prepare("DELETE FROM settings WHERE name = 'banned_terms'")->execute();
                setting('');
                $message = 'The blocked words are back to the built-in list.';
            } else {
                set_setting('banned_terms', implode("\n", parse_word_list(input($_POST, 'banned_terms', 20000))));
                $message = 'Word lists saved.';
            }
            set_setting('review_terms', implode("\n", parse_word_list(input($_POST, 'review_terms', 20000))));
            record_admin_action($adminId, 'save_word_lists', 'settings', null, 'Word lists');
            flash('success', $message . ' They apply to new and edited listings, bundles and wanted posts.');
            $settingsDone('word-lists');

        case 'save_report_notes':
            if (!empty($_POST['reset_report_notes'])) {
                db()->prepare("DELETE FROM settings WHERE name = 'report_note_templates'")->execute();
                setting('');
                flash('success', 'The quick notes are back to the built-in ones.');
            } else {
                set_setting('report_note_templates', implode("\n", parse_report_note_templates(input($_POST, 'report_note_templates', 5000))));
                flash('success', 'Quick notes saved.');
            }
            record_admin_action($adminId, 'save_report_notes', 'settings', null, 'Quick notes for reports');
            $settingsDone('report-notes-settings');

        case 'save_trusted_links':
            // Websites whose links open straight away, without the "You're leaving" page.
            [$trustedLinks, $refusedLinks] = parse_trusted_links(input($_POST, 'trusted_links', 10000));
            set_setting('trusted_links', implode("\n", $trustedLinks));
            record_admin_action($adminId, 'save_trusted_links', 'settings', null, 'Trusted websites');
            flash($refusedLinks ? 'error' : 'success', ($trustedLinks ? 'Trusted websites saved (' . count($trustedLinks) . ').' : 'Trusted websites cleared: every link to another website shows the warning.')
                . ($refusedLinks ? ' Not added, because they aren\'t a website or are too broad: ' . implode(', ', array_slice($refusedLinks, 0, 10)) . '.' : ''));
            $settingsDone('trusted-links');

        /* --- Community chat (Discord / Matrix) --- */
        case 'save_chat':
            $problems = [];
            $discord = trim(input($_POST, 'chat_discord_webhook', 500));
            if (!empty($_POST['clear_discord'])) {
                set_setting('chat_discord_webhook', '');
            } elseif ($discord !== '') {
                // Like a password, the saved address isn't shown again: blank keeps it.
                if (chat_discord_url_valid($discord)) {
                    set_setting('chat_discord_webhook', $discord);
                } else {
                    $problems[] = 'The Discord webhook address doesn\'t look right (it starts https://discord.com/api/webhooks/), so it wasn\'t changed.';
                }
            }
            $homeserver = rtrim(trim(input($_POST, 'chat_matrix_homeserver', 300)), '/');
            $room = trim(input($_POST, 'chat_matrix_room', 300));
            if ($homeserver !== '' && !chat_matrix_homeserver_valid($homeserver)) {
                $problems[] = 'The Matrix server must be an https:// address with nothing after it, e.g. https://matrix.org, so it wasn\'t changed.';
            } else {
                set_setting('chat_matrix_homeserver', $homeserver);
            }
            if ($room !== '' && !chat_matrix_room_valid($room)) {
                $problems[] = 'The Matrix room must be its room ID, starting with ! (Room settings → Advanced), so it wasn\'t changed.';
            } else {
                set_setting('chat_matrix_room', $room);
            }
            $token = trim(is_string($_POST['chat_matrix_token'] ?? null) ? $_POST['chat_matrix_token'] : '');
            if (!empty($_POST['clear_matrix_token'])) {
                set_setting('chat_matrix_token', '');
            } elseif ($token !== '') {
                set_setting('chat_matrix_token', mb_substr($token, 0, 500));
            }
            set_setting('chat_post_listings', !empty($_POST['chat_post_listings']) ? '1' : '0');
            set_setting('chat_post_events', !empty($_POST['chat_post_events']) ? '1' : '0');
            set_setting('chat_post_photos', !empty($_POST['chat_post_photos']) ? '1' : '0');
            $skip = is_array($_POST['chat_skip_categories'] ?? null)
                ? array_values(array_intersect(array_keys(categories()), array_filter($_POST['chat_skip_categories'], 'is_string')))
                : [];
            set_setting('chat_skip_categories', implode(',', $skip));
            record_admin_action($adminId, 'save_chat_settings', 'setting', null, 'Community chat',
                'Posting to: ' . (implode(', ', array_map(static fn (string $t): string => CHAT_TARGET_NAMES[$t], array_keys(chat_targets()))) ?: 'nowhere'));
            foreach ($problems as $problem) {
                flash('error', $problem);
            }
            flash('success', 'Community chat settings saved.'
                . ((setting('chat_post_listings') === '1' || setting('chat_post_events') === '1') && !chat_targets()
                    ? ' Nothing will be posted until a Discord webhook or a complete Matrix room is added.' : ''));
            $settingsDone('community-chat');

        case 'test_chat':
            // One chat (target=discord or matrix, from its own button), or every one set up.
            // The result shows in the Community chat panel, where the page opens.
            $targets = chat_targets();
            $asked = input($_POST, 'target', 20);
            $notes = [];
            if ($asked !== '' && isset(CHAT_TARGET_NAMES[$asked])) {
                $targets = array_intersect_key($targets, [$asked => true]);
                if (!$targets) {
                    $notes[] = ['error', $asked === 'discord'
                        ? 'Save a Discord webhook address first, then send a test message.'
                        : 'Save the Matrix server, room ID and access token first, then send a test message.'];
                }
            } elseif (!$targets) {
                $notes[] = ['error', 'Add a Discord webhook or a Matrix room first.'];
            }
            foreach (array_keys($targets) as $target) {
                try {
                    deliver_chat(['target' => $target, 'txn' => bin2hex(random_bytes(12)), 'card' => chat_test_card()]);
                    $notes[] = ['success', 'Test message sent to ' . CHAT_TARGET_NAMES[$target] . '. Check the ' . ($target === 'discord' ? 'channel' : 'room') . ' to see it.'];
                } catch (Throwable $ex) {
                    $notes[] = ['error', 'The ' . CHAT_TARGET_NAMES[$target] . ' test message failed: ' . $ex->getMessage()];
                }
            }
            $_SESSION['panel_notes']['community-chat'] = $notes;
            $settingsDone('community-chat');

        /* --- Launch countdown (prelaunch_lib.php) --- */
        case 'save_prelaunch':
            $launchAt = prelaunch_parse_time(input($_POST, 'launch_at', 20), site_tz());
            if ($launchAt === null) {
                flash('error', 'Enter the date and time the site opens. Nothing was changed.');
                $settingsDone('prelaunch');
            }
            set_setting('launch_at', gmdate('Y-m-d H:i:s', $launchAt));
            prelaunch_secret(); // made now, not by whichever visitor signs up first
            set_setting('prelaunch_register', !empty($_POST['prelaunch_register']) ? '1' : '0');
            set_setting('prelaunch_enabled', !empty($_POST['prelaunch_enabled']) ? '1' : '0');
            record_admin_action($adminId, 'save_settings', 'setting', null, 'Launch countdown',
                (prelaunch_on() ? 'On' : 'Off') . '; opens ' . prelaunch_time_text());
            flash('success', match (true) {
                prelaunch_waiting() => 'Saved. Visitors now see the countdown until ' . prelaunch_time_text() . '.',
                prelaunch_on() => 'Saved. That time has passed, so the site is open, and the launch list is told as cron runs.',
                default => 'Saved. The countdown is off, so the site is open. Nobody on the launch list is told while it\'s off.',
            });
            $settingsDone('prelaunch');

        /* --- Discord verification --- */
        case 'save_discord':
            $problems = [];
            $clientId = trim(input($_POST, 'discord_client_id', 40));
            $guildId = trim(input($_POST, 'discord_guild_id', 40));
            $roleText = input($_POST, 'discord_role_ids', 1000);
            $roleIds = discord_parse_ids($roleText);
            $roleNonIds = discord_non_ids($roleText);
            if ($clientId !== '' && !discord_id_valid($clientId)) {
                $problems[] = 'The application ID should be a long number (Discord Developer Portal → your application → General Information), so it wasn\'t changed.';
            } else {
                set_setting('discord_client_id', $clientId);
            }
            if ($guildId !== '' && !discord_id_valid($guildId)) {
                $problems[] = 'The server ID should be a long number (right-click the server with Developer Mode on → Copy Server ID), so it wasn\'t changed.';
            } else {
                set_setting('discord_guild_id', $guildId);
            }
            if ($roleNonIds) {
                // Not saved, so a role name typed by mistake doesn't wipe the roles that were there.
                $roleIds = discord_settings()['role_ids'];
                $problems[] = 'Role IDs must be the long numbers from Discord, not names: “' . implode('”, “', $roleNonIds) . '” isn\'t one, so the roles weren\'t changed. '
                    . 'Turn on Developer Mode (User Settings → Advanced), then Server Settings → Roles → right-click the role → Copy Role ID.';
            } else {
                set_setting('discord_role_ids', implode(',', $roleIds));
            }
            // Secrets, like the SMTP password: never shown again, and blank keeps the saved one.
            foreach (['discord_client_secret' => 'clear_discord_secret', 'discord_bot_token' => 'clear_discord_bot'] as $name => $clear) {
                $value = trim(is_string($_POST[$name] ?? null) ? $_POST[$name] : '');
                if (!empty($_POST[$clear])) {
                    set_setting($name, '');
                } elseif ($value !== '') {
                    set_setting($name, mb_substr($value, 0, 500));
                }
            }
            set_setting('discord_role_hint', input($_POST, 'discord_role_hint', 300));
            $invite = discord_invite_url(input($_POST, 'discord_invite_url', 300));
            if ($invite === null) {
                $problems[] = 'The invite link should be a Discord invite, like https://discord.gg/abc123 (in Discord: right-click the server → Invite People → Copy), so it wasn\'t changed.';
            } else {
                set_setting('discord_invite_url', $invite);
            }
            set_setting('discord_verify_enabled', !empty($_POST['discord_verify_enabled']) ? '1' : '0');
            record_admin_action($adminId, 'save_discord_settings', 'setting', null, 'Discord verification',
                (setting('discord_verify_enabled') === '1' ? 'On' : 'Off') . '; server ' . ($guildId ?: 'not set') . '; roles ' . (implode(', ', $roleIds) ?: 'none'));
            // Shown in the Discord panel itself (the page opens there, below the usual messages).
            $notes = array_map(fn ($p) => ['error', $p], $problems);
            if (setting('discord_verify_enabled') === '1' && !discord_verify_ready()) {
                $notes[] = ['info', 'Discord verification is switched on, but it needs the application ID, client secret, server ID and at least one role before members can use it.'];
            }
            $saved = discord_settings();
            $notes[] = [$problems ? 'info' : 'success', ($problems ? 'The other Discord settings were saved. ' : 'Discord settings saved. ')
                . 'Now: ' . ($saved['enabled'] ? 'on' : 'off') . '; ' . count($saved['role_ids']) . ' role' . (count($saved['role_ids']) === 1 ? '' : 's')
                . '; invite link ' . ($saved['invite'] !== '' ? $saved['invite'] : 'none') . '.'];
            $_SESSION['panel_notes']['discord-verification'] = $notes;
            $settingsDone('discord-verification');

        /* --- Wallet passes (Apple Wallet, Google Wallet) --- */
        case 'save_wallet':
            $notes = [];
            // An uploaded file's contents, or null if none was sent (or it's too big to be one of these).
            $upload = static function (string $field) use (&$notes): ?string {
                $file = $_FILES[$field] ?? null;
                if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    return null;
                }
                if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name']) || (int) $file['size'] > 200000) {
                    $notes[] = ['error', 'A file didn\'t upload properly (or was much bigger than a certificate or key), so it wasn\'t used.'];
                    return null;
                }
                return (string) file_get_contents((string) $file['tmp_name']);
            };
            // Apple Wallet
            $passTypeId = trim(input($_POST, 'wallet_apple_pass_type_id', 100));
            $teamId = strtoupper(trim(input($_POST, 'wallet_apple_team_id', 20)));
            $idsProblem = wallet_apple_ids_problem($passTypeId, $teamId);
            if ($idsProblem !== '') {
                $notes[] = ['error', $idsProblem . ' The Apple IDs weren\'t changed.'];
            } else {
                set_setting('wallet_apple_pass_type_id', $passTypeId);
                set_setting('wallet_apple_team_id', $teamId);
            }
            if (!empty($_POST['clear_wallet_apple'])) {
                foreach (['wallet_apple_cert', 'wallet_apple_key', 'wallet_apple_wwdr'] as $name) {
                    set_setting($name, '');
                }
            } else {
                if (($p12 = $upload('wallet_apple_p12')) !== null) {
                    $p12Password = is_string($_POST['wallet_apple_p12_password'] ?? null) ? $_POST['wallet_apple_p12_password'] : '';
                    [$cert, $key, $problem] = wallet_read_p12($p12, $p12Password);
                    if ($problem !== '') {
                        $notes[] = ['error', $problem];
                    } else {
                        set_setting('wallet_apple_cert', $cert);
                        set_setting('wallet_apple_key', $key);
                    }
                }
                if (($wwdrFile = $upload('wallet_apple_wwdr')) !== null) {
                    $wwdr = wallet_read_wwdr($wwdrFile);
                    if ($wwdr === '') {
                        $notes[] = ['error', 'That isn\'t Apple\'s WWDR certificate. Download "Worldwide Developer Relations - G4" from apple.com/certificateauthority.'];
                    } else {
                        set_setting('wallet_apple_wwdr', $wwdr);
                    }
                }
            }
            // Google Wallet
            $issuerId = trim(input($_POST, 'wallet_google_issuer_id', 40));
            if ($issuerId !== '' && !preg_match('/^\d{6,30}$/', $issuerId)) {
                $notes[] = ['error', 'The issuer ID is a long number (Google Pay & Wallet Console → Google Wallet API). It wasn\'t changed.'];
            } else {
                set_setting('wallet_google_issuer_id', $issuerId);
            }
            if (!empty($_POST['clear_wallet_google'])) {
                set_setting('wallet_google_client_email', '');
                set_setting('wallet_google_private_key', '');
            } elseif (($keyJson = $upload('wallet_google_key')) !== null) {
                [$email, $privateKey, $problem] = wallet_read_google_key($keyJson);
                if ($problem !== '') {
                    $notes[] = ['error', $problem];
                } else {
                    set_setting('wallet_google_client_email', $email);
                    set_setting('wallet_google_private_key', $privateKey);
                }
            }
            $appleOn = wallet_apple_ready();
            $googleOn = wallet_google_ready();
            record_admin_action($adminId, 'save_wallet_settings', 'setting', null, 'Wallet passes',
                'Apple Wallet ' . ($appleOn ? 'on' : 'off') . '; Google Wallet ' . ($googleOn ? 'on' : 'off'));
            $notes[] = [$notes ? 'info' : 'success', ($notes ? 'Everything else was saved. ' : 'Wallet settings saved. ')
                . 'Now: Apple Wallet ' . ($appleOn ? 'on' : 'off') . ', Google Wallet ' . ($googleOn ? 'on' : 'off') . '.'];
            $_SESSION['panel_notes']['wallet-passes'] = $notes;
            $settingsDone('wallet-passes');

        case 'discord_recheck_now':
            if (!discord_recheck_ready()) {
                flash('error', 'Re-checking needs a bot token, and Discord verification set up and switched on.');
                $settingsDone('discord-verification');
            }
            db()->exec('UPDATE users SET discord_checked_at = NULL WHERE discord_id IS NOT NULL');
            [$checked, $approvedNow, $sentBack] = discord_recheck_scan(microtime(true) + 20);
            $error = explode('|', setting('discord_last_error') ?? '', 2)[1] ?? '';
            flash($error !== '' && !$checked ? 'error' : 'success', $error !== '' && !$checked
                ? 'Discord didn\'t answer the role check: ' . $error . '. Check the bot token, and that the bot has been added to the server.'
                : "Checked {$checked} member(s): {$approvedNow} approved, {$sentBack} sent back for approval."
                    . ($checked >= DISCORD_RECHECK_BATCH ? ' The rest are checked by cron over the next few runs.' : ''));
            $settingsDone('discord-verification');

        case 'delete_listing':
            $stmt = db()->prepare('SELECT id, title FROM listings WHERE id = ?');
            $stmt->execute([$postId]);
            if ($listing = $stmt->fetch()) {
                delete_listing($postId);
                record_admin_action($adminId, 'remove_listing', 'listing', $postId, $listing['title']);
                flash('success', 'Listing removed. Existing message history is preserved.');
            }
            redirect($back);

        case 'claim_report':
        case 'unclaim_report':
            // "I'm handling this", so two of the team don't both act on one report.
            db()->prepare('UPDATE member_reports SET claimed_by = ?, claimed_at = ' . ($action === 'claim_report' ? 'UTC_TIMESTAMP()' : 'NULL') . ' WHERE id = ?')
                ->execute([$action === 'claim_report' ? $adminId : null, $postId]);
            flash('success', $action === 'claim_report' ? 'You\'re handling this report.' : 'Report released for someone else to pick up.');
            redirect('admin?tab=reports#report-' . $postId);

        case 'report_team_note':
            db()->prepare('UPDATE member_reports SET team_note = ? WHERE id = ?')->execute([input($_POST, 'team_note', 1000), $postId]);
            flash('success', 'Team note saved.');
            redirect('admin?tab=reports#report-' . $postId);

        case 'hide_message':
        case 'unhide_message':
            $hiddenMessage = set_message_hidden($postId, $adminId, $action === 'hide_message');
            if ($hiddenMessage) {
                record_admin_action($adminId, $action, 'message', $postId, 'Message #' . $postId, input($_POST, 'reason', 300));
                if ($action === 'hide_message') {
                    try {
                        create_notification((int) $hiddenMessage['sender_id'], 'account_warning', 'A message was hidden',
                            'A moderator hid one of your messages because it broke the house rules.' . (($why = input($_POST, 'reason', 300)) !== '' ? ' Reason: ' . $why : ''),
                            'rules');
                    } catch (Throwable) {
                        // the hiding still stands
                    }
                }
            }
            flash('success', $action === 'hide_message' ? 'Message hidden. Members see "Hidden by a moderator"; it\'s kept here.' : 'Message shown again.');
            redirect('admin?tab=reports' . ((int) ($_POST['report_id'] ?? 0) ? '#report-' . (int) $_POST['report_id'] : ''));

        case 'hide_photo':
        case 'unhide_photo':
            $photoListing = (int) ($_POST['listing_id'] ?? 0);
            $photoDone = $action === 'hide_photo'
                ? hide_listing_photo($photoListing, input($_POST, 'file', 64), $adminId)
                : unhide_listing_photo($postId);
            if ($photoDone) {
                record_admin_action($adminId, $action, 'listing', $photoListing ?: null, 'Listing photo', input($_POST, 'reason', 300));
                if ($action === 'hide_photo') {
                    $ownerStmt = db()->prepare('SELECT user_id FROM listings WHERE id = ?');
                    $ownerStmt->execute([$photoListing]);
                    try {
                        create_notification((int) $ownerStmt->fetchColumn(), 'account_warning', 'A photo was hidden',
                            'A moderator hid one of the photos on your listing because it broke the house rules. The rest of your listing is unchanged.',
                            'listing?id=' . $photoListing);
                    } catch (Throwable) {
                        // the hiding still stands
                    }
                }
            }
            flash($photoDone ? 'success' : 'error', $photoDone ? ($action === 'hide_photo' ? 'Photo hidden. It\'s kept for the record.' : 'Photo shown again.') : 'That photo could not be found.');
            redirect('admin?tab=reports' . ((int) ($_POST['report_id'] ?? 0) ? '#report-' . (int) $_POST['report_id'] : ''));

        case 'restrict_member':
            // Gentler steps between a warning and suspension: no messages, or listings reviewed, for some days.
            $restrictWho = (int) ($_POST['user_id'] ?? 0);
            $restrictKind = input($_POST, 'kind', 10) === 'messages' ? 'messages' : 'review';
            $restrictDays = max(0, min(90, (int) ($_POST['days'] ?? 0)));
            $restrictStmt = db()->prepare('SELECT is_admin, is_moderator FROM users WHERE id = ?');
            $restrictStmt->execute([$restrictWho]);
            $restrictTarget = $restrictStmt->fetch();
            if (!$restrictTarget || $restrictWho === $adminId || (!$isSiteAdmin && ($restrictTarget['is_admin'] || $restrictTarget['is_moderator']))) {
                flash('error', 'You can\'t restrict yourself or another member of the team.');
                redirect($back);
            }
            set_member_restriction($restrictWho, $restrictKind, $restrictDays);
            $what = $restrictKind === 'messages' ? 'messages paused' : 'listings reviewed';
            record_admin_action($adminId, 'restrict_member', 'user', $restrictWho, 'Member #' . $restrictWho,
                $restrictDays ? ucfirst($what) . " for {$restrictDays} days" : 'Lifted: ' . $what);
            if ($restrictDays) {
                try {
                    create_notification($restrictWho, 'account_warning', $restrictKind === 'messages' ? 'Messages paused' : 'Listings need review',
                        ($restrictKind === 'messages'
                            ? "A moderator has paused your messages for {$restrictDays} " . ($restrictDays === 1 ? 'day' : 'days') . '.'
                            : "For the next {$restrictDays} " . ($restrictDays === 1 ? 'day' : 'days') . ', your new and changed listings will be checked before they go live.')
                        . ' This is a temporary step, not a suspension. Please read the house rules.', 'rules');
                } catch (Throwable) {
                    // the restriction still stands
                }
            }
            flash('success', $restrictDays ? 'Restriction set.' : 'Restriction lifted.');
            redirect($back);

        case 'add_member_note':
            add_member_note((int) ($_POST['user_id'] ?? 0), $adminId, input($_POST, 'note', 1000));
            flash('success', 'Note added to their team history.');
            redirect($back);

        case 'give_badge':
        case 'take_badge':
        case 'toggle_badge':
            // Members → Give badge: any badge but Site team and Years as a member (those come from
            // their role and join date). Event host and Welcomer can only be given this way.
            $badgeWho = (int) ($_POST['user_id'] ?? 0);
            $badgeKey = input($_POST, 'badge', 20);
            $badgeStmt = db()->prepare('SELECT username, manual_badges FROM users WHERE id = ?');
            $badgeStmt->execute([$badgeWho]);
            $badgeMember = $badgeStmt->fetch();
            $giveable = giveable_badges();
            if (!$badgeMember || !isset($giveable[$badgeKey])) {
                flash('error', 'Choose a badge to give.');
                redirect($back);
            }
            $given = array_values(array_intersect(array_filter(explode(',', (string) $badgeMember['manual_badges'])), array_keys($giveable)));
            $had = in_array($badgeKey, $given, true);
            $giving = $action === 'give_badge' || ($action === 'toggle_badge' && !$had);
            if ($giving !== $had) {
                $given = $giving ? [...$given, $badgeKey] : array_values(array_diff($given, [$badgeKey]));
                db()->prepare('UPDATE users SET manual_badges = ? WHERE id = ?')->execute([implode(',', $given), $badgeWho]);
                record_admin_action($adminId, $giving ? 'give_badge' : 'take_badge', 'user', $badgeWho, $badgeMember['username'], $giveable[$badgeKey][0]);
                if ($giving) {
                    try {
                        create_notification($badgeWho, 'badge_given', 'You\'ve been given a badge: ' . $giveable[$badgeKey][0],
                            $giveable[$badgeKey][1] . ' It shows on your profile; you can hide it in Account → What other members see.', 'member?id=' . $badgeWho);
                    } catch (Throwable) {
                        // the badge still stands
                    }
                }
            }
            flash('success', ($giving ? 'Gave ' : 'Took away ') . $badgeMember['username'] . '\'s ' . $giveable[$badgeKey][0] . ' badge.'
                . ($giving && in_array($badgeKey, site_disabled_badges(), true) ? ' That badge is switched off for the site (Settings → Joining & privacy → Badges), so it won\'t show until it\'s switched back on.' : ''));
            redirect($back . '#member-' . $badgeWho);

        case 'create_invite':
            $inviteCode = create_invite_code($adminId, (int) ($_POST['uses'] ?? 1), (int) ($_POST['days'] ?? 14), input($_POST, 'note', 100));
            flash('success', 'Invite code made: ' . $inviteCode . '. Give it to the person you\'re inviting.');
            $settingsDone('invites');

        case 'revoke_invite':
            db()->prepare('DELETE FROM invite_codes WHERE code = ?')->execute([normalise_invite_code(input($_POST, 'code', 30))]);
            flash('success', 'Invite code cancelled.');
            $settingsDone('invites');

        case 'resolve_report':
        case 'dismiss_report':
            $reportStatus = $action === 'resolve_report' ? 'reviewed' : 'dismissed';
            $stmt = db()->prepare(
                'UPDATE member_reports SET status = ?, admin_note = ?, reviewed_by = ?, reviewed_at = UTC_TIMESTAMP()
                 WHERE id = ? AND status = \'open\''
            );
            $note = input($_POST, 'admin_note', 500);
            $stmt->execute([$reportStatus, $note, $adminId, $postId]);
            if ($stmt->rowCount()) {
                $reportStmt = db()->prepare('SELECT reason, reporter_id FROM member_reports WHERE id = ?');
                $reportStmt->execute([$postId]);
                $reportRow = $reportStmt->fetch();
                record_admin_action($adminId, $action, 'report', $postId, 'Report: ' . (string) $reportRow['reason'], $note);
                // Let the reporter know it was looked at, without any details about anyone else.
                $toldReporter = false;
                if (!empty($_POST['tell_reporter']) && $reportRow['reporter_id'] !== null) {
                    $outcome = report_outcome_text($reportStatus);
                    create_notification((int) $reportRow['reporter_id'], 'report_update', 'About your report', $outcome, 'notifications');
                    send_push_to_user((int) $reportRow['reporter_id'], 'About your report', $outcome, 'notifications', 'account-report-' . $postId);
                    $toldReporter = true;
                }
                flash('success', 'Report updated.' . ($toldReporter ? ' The person who reported it has been told it was looked at.' : ''));
            } else {
                flash('info', 'That report was already reviewed.');
            }
            redirect('admin?tab=reports');

        /* --- Review --- */
        /* --- Member approval --- */
        case 'approve_member':
        case 'reject_member':
            $stmt = db()->prepare("SELECT * FROM users WHERE id = ? AND approval <> 'approved'");
            $stmt->execute([(int) ($_POST['user_id'] ?? 0)]);
            $member = $stmt->fetch();
            if (!$member) {
                flash('error', 'That member is no longer waiting for approval.');
                redirect($back);
            }
            if ($action === 'approve_member') {
                db()->prepare("UPDATE users SET approval = 'approved', approval_note = '', approved_by_discord = 0 WHERE id = ?")->execute([$member['id']]);
                record_admin_action($adminId, $action, 'member', (int) $member['id'], $member['username']);
                $emailSent = send_approved_email($member);
                flash('success', $member['username'] . ' is approved' . ($emailSent ? ' and has been sent an email.' : ' and can now take part.'));
            } else {
                $reason = input($_POST, 'reason', 500);
                db()->prepare("UPDATE users SET approval = 'rejected', approval_note = ? WHERE id = ?")
                    ->execute([$reason, $member['id']]);
                record_admin_action($adminId, $action, 'member', (int) $member['id'], $member['username'], $reason);
                flash('success', $member['username'] . ' was not approved. They\'ll see your reason when they log in.');
            }
            redirect($back);

        case 'approve':
        case 'reject':
            $reviewError = $reviewListing($postId, $action, input($_POST, 'reason', 500));
            if ($reviewError !== null) {
                flash('error', $reviewError);
            }
            redirect('admin?tab=review');

        case 'bulk_review':
            // Several pending listings at once (Review tab): approve them all, or reject them all with one reason.
            $bulkDo = ($_POST['do'] ?? '') === 'reject' ? 'reject' : 'approve';
            $bulkIds = array_slice(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))), 0, 100);
            $bulkReason = input($_POST, 'reason', 500);
            if (!$bulkIds) {
                flash('error', 'Tick the listings first.');
                redirect('admin?tab=review');
            }
            $bulkDone = 0;
            $bulkSkipped = [];
            foreach ($bulkIds as $bulkId) {
                $reviewError = $reviewListing($bulkId, $bulkDo, $bulkReason, true);
                if ($reviewError === null) {
                    $bulkDone++;
                } else {
                    $bulkSkipped[] = $reviewError;
                }
            }
            flash($bulkDone ? 'success' : 'error', ($bulkDo === 'approve' ? 'Approved ' : 'Not approved: ') . $bulkDone . ' ' . ($bulkDone === 1 ? 'listing' : 'listings')
                . ($bulkDo === 'reject' && $bulkDone ? '. Each lister has been sent a message' : '') . '.'
                . ($bulkSkipped ? ' Skipped ' . count($bulkSkipped) . ': ' . implode(' ', array_unique($bulkSkipped)) : ''));
            redirect('admin?tab=review');

        case 'site_reply':
        case 'site_reply_done':
            // Replies to the site's own account (Review tab): answer as the site, or mark handled.
            $replyMember = (int) ($_POST['member_id'] ?? 0);
            $replyListing = (int) ($_POST['listing_id'] ?? 0);
            if ($action === 'site_reply') {
                $replyBody = input($_POST, 'body', 2000);
                $listingStmt = db()->prepare('SELECT * FROM listings WHERE id = ?');
                $listingStmt->execute([$replyListing]);
                $replyListingRow = $listingStmt->fetch();
                $memberStmt = db()->prepare('SELECT * FROM users WHERE id = ? AND is_system = 0');
                $memberStmt->execute([$replyMember]);
                $replyTo = $memberStmt->fetch();
                if ($replyBody === '' || !$replyListingRow || !$replyTo) {
                    flash('error', 'Write a reply first.');
                    redirect('admin?tab=review#site-replies');
                }
                send_message($replyListing, site_account_id(), $replyMember, $replyBody);
                record_admin_action($adminId, 'site_reply', 'user', $replyMember, $replyTo['username'], mb_strimwidth($replyBody, 0, 200, '…'));
                try {
                    send_message_notification($replyTo, ['id' => site_account_id(), 'display_name' => site_name()], $replyListingRow);
                } catch (Throwable) {
                    // the reply is still there for them to read
                }
            }
            site_account_mark_handled($replyListing, $replyMember);
            flash('success', $action === 'site_reply' ? 'Reply sent from ' . site_name() . '.' : 'Marked as handled.');
            redirect('admin?tab=review#site-replies');

        case 'approve_bundle':
        case 'reject_bundle':
            $stmt = db()->prepare("SELECT * FROM bundles WHERE id = ? AND status = 'pending'");
            $stmt->execute([$postId]);
            $pendingBundle = $stmt->fetch();
            if (!$pendingBundle) {
                flash('error', 'That bundle is no longer waiting for review.');
                redirect('admin?tab=review');
            }
            $bundleOwner = (int) $pendingBundle['user_id'];
            if ($bundleOwner === $adminId && !$isSiteAdmin) {
                flash('error', 'Your own bundles need reviewing by another moderator or an admin.');
                redirect('admin?tab=review');
            }
            if ($action === 'approve_bundle') {
                db()->prepare("UPDATE bundles SET status = 'active', review_note = '', updated_at = UTC_TIMESTAMP() WHERE id = ?")->execute([$postId]);
                record_admin_action($adminId, 'approve_bundle', 'bundle', $postId, $pendingBundle['title']);
                create_notification($bundleOwner, 'listing_approved', 'Bundle approved',
                    "Your bundle \"{$pendingBundle['title']}\" is now live.", 'bundle?id=' . $postId);
                flash('success', 'Approved: "' . $pendingBundle['title'] . '" is live.');
            } else {
                $reason = input($_POST, 'reason', 500);
                db()->prepare("UPDATE bundles SET status = 'rejected', review_note = ? WHERE id = ?")->execute([$reason, $postId]);
                record_admin_action($adminId, 'reject_bundle', 'bundle', $postId, $pendingBundle['title'], $reason);
                create_notification($bundleOwner, 'listing_approved', 'Bundle not approved',
                    "Your bundle \"{$pendingBundle['title']}\" wasn't approved." . ($reason !== '' ? " Reason: {$reason}" : ''), 'bundle?id=' . $postId);
                flash('success', 'Not approved. The seller has been told.');
            }
            redirect('admin?tab=review');

        /* --- Announcements --- */
        case 'save_announcement':
            $annBody = input($_POST, 'body', 500);
            $annLink = clean_announcement_link(input($_POST, 'link_url', 300));
            $annAudience = input($_POST, 'audience', 10) === 'members' ? 'members' : 'everyone';
            $annEnds = input($_POST, 'ends_on', 10);
            $annEndsAt = null;
            if ($annBody === '') {
                $formErrors['body'] = 'Write the announcement.';
            }
            if ($annLink === null) {
                $formErrors['link_url'] = 'Use a page on this site (such as meetups) or a full address starting https://.';
            }
            if ($annEnds !== '') {
                $endDate = DateTimeImmutable::createFromFormat('!Y-m-d', $annEnds, site_tz());
                if (!$endDate || $endDate->format('Y-m-d') !== $annEnds || $endDate < new DateTimeImmutable('today', site_tz())) {
                    $formErrors['ends_on'] = 'Choose today or a later date, or leave it blank.';
                } else {
                    // Shown until the end of that day, site time.
                    $annEndsAt = $endDate->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                }
            }
            if (!$formErrors) {
                db()->prepare('INSERT INTO announcements (body, link_url, audience, ends_at, created_by) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$annBody, $annLink, $annAudience, $annEndsAt, $adminId]);
                $annId = (int) db()->lastInsertId();
                record_admin_action($adminId, 'post_announcement', 'announcement', $annId, mb_strimwidth($annBody, 0, 190, '…'));
                $message = 'Announcement posted. It shows at the top of every page.';
                if (!empty($_POST['push'])) {
                    $pushedTo = push_announcement(['id' => $annId, 'body' => $annBody, 'link_url' => $annLink, 'audience' => $annAudience]);
                    $message .= ' Push alert ' . (should_queue() ? 'queued' : 'sent') . ' for ' . $pushedTo . ' ' . ($pushedTo === 1 ? 'member' : 'members') . ' with push turned on.';
                }
                flash('success', $message);
                redirect('admin?tab=announcements');
            }
            $formValues = ['body' => $annBody, 'link_url' => input($_POST, 'link_url', 300), 'audience' => $annAudience,
                'ends_on' => $annEnds, 'push' => !empty($_POST['push'])];
            break;

        case 'end_announcement':
            db()->prepare('UPDATE announcements SET active = 0 WHERE id = ?')->execute([$postId]);
            flash('success', 'Announcement ended. It no longer shows on the site.');
            redirect('admin?tab=announcements');

        case 'delete_announcement':
            db()->prepare('DELETE FROM announcements WHERE id = ?')->execute([$postId]);
            flash('success', 'Announcement deleted.');
            redirect('admin?tab=announcements');

        /* --- Events & places --- */
        case 'save_meetup':
            [$data, $formErrors] = validate_meetup($_POST);
            if (!$formErrors) {
                // Column names come from validate_meetup(), never from the request.
                $cols = array_keys($data);
                if ($postId) {
                    db()->prepare('UPDATE meetups SET ' . implode(', ', array_map(fn ($c) => "$c = ?", $cols)) . ' WHERE id = ?')
                        ->execute([...array_values($data), $postId]);
                    flash('success', 'Saved.');
                } else {
                    db()->prepare('INSERT INTO meetups (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
                        ->execute(array_values($data));
                    chat_announce_meetup((int) db()->lastInsertId()); // to the community chat, if set up
                    flash('success', MEETUP_KINDS[$data['kind']] . ' added.');
                }
                redirect('admin?tab=meetups');
            }
            // Re-show exactly what was typed.
            $formValues = ['id' => $postId];
            foreach (array_keys(meetup_form_values(null)) as $k) {
                if ($k !== 'id') {
                    $formValues[$k] = input($_POST, $k, 3000);
                }
            }
            [$formValues['dropoff_days'], $formValues['dropoff_opens'], $formValues['dropoff_closes'], , $formValues['dropoff_closed_from'], $formValues['dropoff_closed_until']] = dropoff_hours_from_input($_POST);
            break;

        case 'toggle_meetup':
            db()->prepare('UPDATE meetups SET active = 1 - active WHERE id = ?')->execute([$postId]);
            flash('success', 'Updated.');
            redirect('admin?tab=meetups');

        case 'delete_meetup':
            db()->prepare('DELETE FROM meetups WHERE id = ?')->execute([$postId]);
            flash('success', 'Deleted. Listings that mentioned it are unchanged otherwise.');
            redirect('admin?tab=meetups');

        /* --- Charity --- */
        /* --- Email (SMTP) --- */
        case 'save_email':
            $errorsFound = [];
            $host = input($_POST, 'smtp_host', 255);
            $port = (int) input($_POST, 'smtp_port', 5);
            $security = input($_POST, 'smtp_security', 10);
            $fromEmail = input($_POST, 'smtp_from_email', 254);
            $siteUrl = rtrim(input($_POST, 'site_url', 500), '/');
            if ($host !== '' && !preg_match('/^[A-Za-z0-9.\-]+$/', $host)) {
                $errorsFound[] = 'The server name should look like smtp.example.org.';
            }
            if ($port < 1 || $port > 65535) {
                $errorsFound[] = 'The port should be a number like 587 or 465.';
            }
            if ($fromEmail !== '' && !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
                $errorsFound[] = 'The "from" email address doesn\'t look right.';
            }
            if ($siteUrl !== '' && (!preg_match('~^https?://~i', $siteUrl) || !filter_var($siteUrl, FILTER_VALIDATE_URL))) {
                $errorsFound[] = 'The site address should be a full web address starting with https://';
            }
            if ($errorsFound) {
                flash('error', implode(' ', $errorsFound) . ' Nothing was saved.');
                redirect('admin?tab=email');
            }
            set_setting('smtp_enabled', !empty($_POST['smtp_enabled']) ? '1' : '0');
            $transport = input($_POST, 'mail_transport', 10);
            set_setting('mail_transport', isset(MAIL_TRANSPORTS[$transport]) ? $transport : 'smtp');
            set_setting('smtp_host', $host);
            set_setting('smtp_port', (string) $port);
            set_setting('smtp_security', isset(SMTP_SECURITY[$security]) ? $security : 'tls');
            set_setting('smtp_username', input($_POST, 'smtp_username', 255));
            // The password is never shown again: blank keeps the saved one.
            $password = is_string($_POST['smtp_password'] ?? null) ? $_POST['smtp_password'] : '';
            if (!empty($_POST['clear_password'])) {
                set_setting('smtp_password', '');
            } elseif ($password !== '') {
                set_setting('smtp_password', $password);
            }
            set_setting('smtp_from_email', $fromEmail);
            set_setting('smtp_from_name', input($_POST, 'smtp_from_name', 100));
            set_setting('site_url', $siteUrl === '' ? '' : $siteUrl . '/');
            set_setting('require_email_verification', !empty($_POST['require_email_verification']) ? '1' : '0');
            foreach (array_keys(EMAIL_NOTIFICATION_TYPES) as $type) {
                set_setting('email_notify_' . $type, !empty($_POST['email_notify_' . $type]) ? '1' : '0');
            }
            $usesPhpMail = setting('mail_transport') === 'phpmail';
            record_admin_action($adminId, 'save_email_settings', 'setting', null, 'Email settings',
                'Sending: ' . ($usesPhpMail ? 'PHP mail()' : 'SMTP ' . ($host !== '' ? $host : '(no server)'))
                . '; site address: ' . ($siteUrl !== '' ? $siteUrl : 'not set'));
            $missing = $usesPhpMail
                ? (function_exists('mail') ? 'a "from" address' : 'PHP\'s mail() function, which this server has switched off')
                : 'at least a server and a "from" address';
            flash('success', 'Email settings saved.' . (!empty($_POST['smtp_enabled']) && !mail_enabled()
                ? ' Email is switched on, but it needs ' . $missing . ' to send anything.' : ''));
            redirect('admin?tab=email');

        case 'test_email':
            $to = input($_POST, 'test_to', 254);
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                flash('error', 'Enter the email address to send the test to.');
                redirect('admin?tab=email');
            }
            try {
                $site = site_name();
                send_with_transport(smtp_settings(), $to, "Test email from {$site}",
                    "This is a test email from {$site}.\n\nIf you're reading this, the email settings work.\n\n" . site_url() . "\n");
                flash('success', "Test email sent to {$to}. If it doesn't arrive in a few minutes, check the spam folder.");
            } catch (Throwable $ex) {
                flash('error', 'The test email failed: ' . $ex->getMessage());
            }
            redirect('admin?tab=email');

        /* --- Terms and privacy pages --- */
        case 'save_pages':
            $email = input($_POST, 'contact_email', 254);
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                flash('error', 'The contact email doesn\'t look right, so it wasn\'t saved.');
            } else {
                set_setting('contact_email', $email);
            }
            foreach (array_keys(POLICY_PAGES) as $page) {
                $text = str_replace("\r\n", "\n", input($_POST, $page . '_text', 50000));
                $isDefault = trim($text) === trim(default_policy_text($page));
                // Store '' for the default wording, so future improvements to the default still apply.
                $newValue = $isDefault ? '' : $text;
                if ($newValue !== (setting($page . '_text') ?? '')) {
                    set_setting($page . '_text', $newValue);
                    set_setting($page . '_updated', date('Y-m-d'));
                }
            }
            flash('success', 'Pages saved.');
            redirect('admin?tab=pages');

        case 'reset_page':
            $page = input($_POST, 'page', 20);
            if (isset(POLICY_PAGES[$page])) {
                set_setting($page . '_text', '');
                set_setting($page . '_updated', date('Y-m-d'));
                flash('success', POLICY_PAGES[$page] . ' reset to the default wording.');
            }
            redirect('admin?tab=pages#' . $page);

        /* --- Organisations (see lib/community/organisation_lib.php) --- */
        case 'approve_org':
        case 'reject_org':
        case 'approve_org_name':
        case 'reject_org_name':
        case 'hide_org':
        case 'show_org':
        case 'delete_org':
            $org = find_organisation($postId);
            $orgBack = input($_POST, 'return', 20) === 'organisations' ? 'admin?tab=organisations' : 'admin?tab=review#organisations';
            if (!$org) {
                flash('error', 'That organisation no longer exists.');
                redirect($orgBack);
            }
            $orgName = (string) $org['name'];
            // As with listings: the team doesn't approve its own asks (another moderator or an admin does).
            if (!$isSiteAdmin && in_array($action, ['approve_org', 'approve_org_name'], true)
                && ((int) $org['requested_by'] === $adminId || organisation_role(organisation_membership($postId, $adminId)) !== '')) {
                flash('error', 'Organisations you run need approving by another moderator or an admin.');
                redirect($orgBack);
            }
            $reason = input($_POST, 'reason', 500);
            switch ($action) {
                case 'approve_org':
                case 'reject_org':
                    if ($org['status'] !== 'pending') {
                        flash('error', 'That organisation is no longer waiting for approval.');
                        redirect($orgBack);
                    }
                    $approved = $action === 'approve_org';
                    db()->prepare('UPDATE organisations SET status = ?, review_note = ?, reviewed_by = ?, reviewed_at = UTC_TIMESTAMP() WHERE id = ?')
                        ->execute([$approved ? 'approved' : 'rejected', $approved ? '' : $reason, $adminId, $postId]);
                    notify_organisation_people($postId, $approved ? $orgName . ' is approved' : $orgName . ' wasn\'t approved',
                        $approved ? 'Its profile is now on the Organisations page. Invite the people who run it with you from its page.'
                            : ($reason !== '' ? 'The team said: ' . $reason : 'You can change the profile and ask again.'));
                    flash('success', $orgName . ($approved ? ' is approved and now listed.' : ' wasn\'t approved. Its owners have been told.'));
                    break;
                case 'approve_org_name':
                case 'reject_org_name':
                    if ($org['pending_name'] === '') {
                        flash('error', 'That new name is no longer waiting.');
                        redirect($orgBack);
                    }
                    $newName = (string) $org['pending_name'];
                    if ($action === 'approve_org_name') {
                        db()->prepare("UPDATE organisations SET name = pending_name, pending_name = '', reviewed_by = ?, reviewed_at = UTC_TIMESTAMP() WHERE id = ?")
                            ->execute([$adminId, $postId]);
                        notify_organisation_people($postId, 'New name approved: ' . $newName, $orgName . ' is now called ' . $newName . '.');
                        flash('success', $orgName . ' is now called ' . $newName . '.');
                    } else {
                        db()->prepare("UPDATE organisations SET pending_name = '', review_note = ?, reviewed_by = ?, reviewed_at = UTC_TIMESTAMP() WHERE id = ?")
                            ->execute([$reason, $adminId, $postId]);
                        notify_organisation_people($postId, 'New name not approved: ' . $newName,
                            'It\'s still called ' . $orgName . '.' . ($reason !== '' ? ' The team said: ' . $reason : ''));
                        flash('success', 'The new name wasn\'t approved; it\'s still ' . $orgName . '.');
                    }
                    $orgName .= ' → ' . $newName;
                    break;
                case 'hide_org':
                case 'show_org':
                    $hiding = $action === 'hide_org';
                    // Only approved profiles are hidden, and only hidden ones shown again (never one that wasn't approved).
                    if ($org['status'] !== ($hiding ? 'approved' : 'hidden')) {
                        flash('error', $orgName . ($hiding ? ' isn\'t on show, so it can\'t be hidden.' : ' isn\'t hidden.'));
                        redirect($orgBack);
                    }
                    db()->prepare('UPDATE organisations SET status = ?, review_note = ?, reviewed_by = ?, reviewed_at = UTC_TIMESTAMP() WHERE id = ?')
                        ->execute([$hiding ? 'hidden' : 'approved', $hiding ? $reason : '', $adminId, $postId]);
                    notify_organisation_people($postId, $hiding ? $orgName . ' was hidden' : $orgName . ' is shown again',
                        $hiding ? 'The team hid its profile, so only the people running it can see it.' . ($reason !== '' ? ' They said: ' . $reason : '')
                            : 'Its profile is back on the Organisations page.');
                    flash('success', $orgName . ($hiding ? ' is hidden.' : ' is shown again.'));
                    break;
                case 'delete_org':
                    notify_organisation_people($postId, $orgName . ' was taken down', 'The site team deleted its profile.' . ($reason !== '' ? ' They said: ' . $reason : ''));
                    if ($org['account_id'] !== null) {
                        delete_account((int) $org['account_id']); // its listings and conversations go too (and its picture)
                    } elseif ($org['photo'] !== null) {
                        delete_photo((string) $org['photo']);
                    }
                    if ($org['cover'] !== null) {
                        delete_photo((string) $org['cover']);
                    }
                    db()->prepare('DELETE FROM organisations WHERE id = ?')->execute([$postId]);
                    flash('success', $orgName . ' was deleted.');
                    break;
            }
            if ($action !== 'delete_org') {
                sync_organisation_account($postId); // its account's name, and whether its listings show
                // On its owners' activity page, as the site team (the log is deleted with the organisation).
                $orgLogAction = ['approve_org' => 'approved', 'reject_org' => 'rejected', 'approve_org_name' => 'name_approved',
                    'reject_org_name' => 'name_rejected', 'hide_org' => 'hidden', 'show_org' => 'shown_again'][$action];
                $orgLogDetail = in_array($action, ['approve_org_name', 'reject_org_name'], true) ? $orgName : '';
                log_organisation($postId, $adminId, $orgLogAction, trim($orgLogDetail . ($reason !== '' ? ($orgLogDetail !== '' ? '. ' : '') . 'Reason: ' . $reason : '')), true);
            }
            record_admin_action($adminId, $action, 'organisation', $postId, $orgName, $reason);
            redirect($orgBack);

        case 'charity_settings':
            set_setting('charity_enabled', !empty($_POST['charity_enabled']) ? '1' : '0');
            set_setting('charity_info', input($_POST, 'charity_info', 2000));

            // Footer donate button: blank link hides it.
            $donateUrl = input($_POST, 'donate_url', 500);
            if ($donateUrl !== '' && !preg_match('~^https?://~i', $donateUrl)) {
                $donateUrl = 'https://' . $donateUrl;
            }
            if ($donateUrl !== '' && !filter_var($donateUrl, FILTER_VALIDATE_URL)) {
                flash('error', 'The donate button link doesn\'t look like a web address, so it wasn\'t saved.');
            } else {
                set_setting('donate_url', $donateUrl);
            }
            set_setting('donate_label', input($_POST, 'donate_label', 40));
            flash('success', 'Charity settings saved.');
            redirect('admin?tab=charity');

        case 'save_charity':
            [$data, $formErrors] = validate_charity($_POST);
            if (!$formErrors) {
                if ($postId) {
                    db()->prepare('UPDATE charities SET name = ?, number = ?, website = ?, description = ? WHERE id = ?')
                        ->execute([...array_values($data), $postId]);
                    flash('success', 'Charity saved.');
                } else {
                    db()->prepare('INSERT INTO charities (name, number, website, description) VALUES (?, ?, ?, ?)')
                        ->execute(array_values($data));
                    flash('success', 'Charity added.');
                }
                redirect('admin?tab=charity');
            }
            $formValues = ['id' => $postId] + $data;
            break;

        case 'toggle_charity':
            db()->prepare('UPDATE charities SET active = 1 - active WHERE id = ?')->execute([$postId]);
            flash('success', 'Updated. Listings only show a donation while its charity is active.');
            redirect('admin?tab=charity');

        case 'delete_charity':
            db()->prepare('DELETE FROM charities WHERE id = ?')->execute([$postId]);
            db()->prepare('UPDATE listings SET charity_percent = NULL WHERE charity_id IS NULL')->execute();
            flash('success', 'Charity deleted. Listings that used it no longer show a donation.');
            redirect('admin?tab=charity');

        /* --- Members: email verification --- */
        case 'reset_2fa':
            $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
            $stmt->execute([(int) ($_POST['user_id'] ?? 0)]);
            if ($member = $stmt->fetch()) {
                reset_two_factor((int) $member['id']);
                record_admin_action($adminId, 'reset_2fa', 'member', (int) $member['id'], $member['username']);
                bump_session_version((int) $member['id']); // sign them out everywhere
                security_email($member, 'An admin turned off two-factor sign-in on your account (authenticator app, passkeys and recovery codes), usually because you were locked out. You can set it up again from your Account page.');
                flash('success', 'Two-factor sign-in is off for ' . $member['username'] . '. They can log in with just their password and set it up again.');
            }
            redirect($back);

        case 'mark_verified':
        case 'resend_verification':
            $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
            $stmt->execute([(int) ($_POST['user_id'] ?? 0)]);
            if ($member = $stmt->fetch()) {
                if ($action === 'mark_verified') {
                    db()->prepare('UPDATE users SET email_verified_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$member['id']]);
                    record_admin_action($adminId, 'mark_verified', 'member', (int) $member['id'], $member['username']);
                    flash('success', $member['username'] . '\'s email is marked as confirmed.');
                } elseif (send_verification_email($member)) {
                    flash('success', 'A new confirmation email was sent to ' . $member['email'] . '.');
                } else {
                    flash('error', 'The email couldn\'t be sent. Check the Email tab settings and error.log.');
                }
            }
            redirect($back);

        /* --- Members --- */
        case 'warn_member':
            $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
            $stmt->execute([(int) ($_POST['user_id'] ?? 0)]);
            $target = $stmt->fetch();
            $warning = input($_POST, 'reason', 1000);
            // Moderators can't warn the team (admins and other moderators); admins can.
            if (!$target || (int) $target['id'] === $adminId || (!$isSiteAdmin && ($target['is_admin'] || $target['is_moderator']))) {
                flash('error', 'Member not found.');
                redirect($back);
            }
            if ($warning === '') {
                flash('error', 'Say what the warning is for, so ' . $target['username'] . ' knows what to change.');
                redirect($back);
            }
            give_member_warning($target, $adminId, $warning);
            record_admin_action($adminId, 'warn_member', 'member', (int) $target['id'], $target['username'], $warning);
            flash('success', $target['username'] . ' has been sent a formal warning. It\'s recorded on their account.');
            redirect($back);

        case 'make_admin':
        case 'remove_admin':
        case 'make_moderator':
        case 'remove_moderator':
        case 'ban':
        case 'unban':
        case 'delete':
            $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
            $stmt->execute([(int) ($_POST['user_id'] ?? 0)]);
            $target = $stmt->fetch();
            if (!$target) {
                flash('error', 'Member not found.');
                redirect($back);
            }
            $tid = (int) $target['id'];
            $name = $target['username'];
            if ($tid === $adminId) {
                flash('error', 'You can\'t change your own account from here. Ask another admin.');
                redirect($back);
            }
            if ($target['is_admin'] && in_array($action, ['ban', 'delete'], true)) {
                flash('error', "Remove {$name}'s admin rights first.");
                redirect($back);
            }
            if ($action === 'make_moderator'
                && ($target['is_admin'] || $target['is_banned'] || !is_approved($target))) {
                flash('error', 'Only active, approved members can be made moderators.');
                redirect($back);
            }
            if ($action === 'remove_moderator' && empty($target['is_moderator'])) {
                flash('info', "{$name} is not a moderator.");
                redirect($back);
            }
            $wasUnapproved = $target['approval'] !== 'approved';
            match ($action) {
                'make_admin'       => db()->prepare("UPDATE users SET is_admin = 1, is_moderator = 0, approval = 'approved', email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP()) WHERE id = ?")->execute([$tid]),
                'remove_admin'     => db()->prepare('UPDATE users SET is_admin = 0, is_moderator = 0 WHERE id = ?')->execute([$tid]),
                'make_moderator'   => db()->prepare('UPDATE users SET is_moderator = 1 WHERE id = ?')->execute([$tid]),
                'remove_moderator' => db()->prepare('UPDATE users SET is_moderator = 0 WHERE id = ?')->execute([$tid]),
                'ban'              => db()->prepare('UPDATE users SET is_banned = 1, is_moderator = 0 WHERE id = ?')->execute([$tid]),
                'unban'        => db()->prepare('UPDATE users SET is_banned = 0 WHERE id = ?')->execute([$tid]),
                'delete'       => delete_account($tid),
            };
            record_admin_action($adminId, $action . '_member', 'member', $tid, $name);
            $approvalEmailSent = $action === 'make_admin' && $wasUnapproved ? send_approved_email($target) : false;
            $message = match ($action) {
                'make_admin'       => "{$name} is now an admin.",
                'remove_admin'     => "{$name} is no longer an admin.",
                'make_moderator'   => "{$name} is now a moderator.",
                'remove_moderator' => "{$name} is no longer a moderator.",
                'ban'              => "{$name} is suspended. They can't log in and their listings are hidden.",
                'unban'            => "{$name} can log in again.",
                'delete'           => "{$name}'s account, listings and messages were deleted.",
            };
            flash('success', $message . ($approvalEmailSent ? ' They have been sent an approval email.' : ''));
            redirect($back);

        default:
            redirect($back);
    }
}

/* ---------- Data for the page ---------- */
$stats = db()->query(
    "SELECT
        (SELECT COUNT(*) FROM users WHERE is_system = 0) AS members,
        (SELECT COUNT(*) FROM users WHERE is_banned = 1) AS suspended,
        (SELECT COUNT(*) FROM listings WHERE status = 'active') AS live,
        (SELECT COUNT(*) FROM messages) AS message_count"
)->fetch();

$like = '%' . like_escape($q) . '%';
$users = $listings = $meetups = $charities = $pending = $pendingMembers = $reports = $activity = [];
$pendingBundles = $announcements = $pendingOrganisations = $organisations = [];
$communityStats = null;
$overviewTodo = $overviewAlerts = [];

// Settings search without JavaScript: one match goes straight there; more are listed on the page.
if ($tab === 'settings' && $settingsFind !== '') {
    $settingsMatches = admin_settings_find($settingsFind);
    if (count($settingsMatches) === 1) {
        $only = array_key_first($settingsMatches);
        redirect('admin?tab=settings&section=' . ADMIN_SETTINGS_FIND[$only][0] . '#' . $only);
    }
}

if ($tab === 'overview') {
    // One glance at what needs doing: each count is a link to where it's done.
    $plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
    if ($can('approve_members') && ($n = pending_member_count())) {
        $overviewTodo[] = [$plural($n, 'member waiting', 'members waiting'), 'admin?tab=review'];
    }
    if ($can('review') && ($n = pending_count())) {
        $overviewTodo[] = [$plural($n, 'listing to review', 'listings to review'), 'admin?tab=review'];
    }
    if ($can('review') && ($n = site_account_reply_count())) {
        $overviewTodo[] = [$plural($n, 'reply to ' . site_name(), 'replies to ' . site_name()), 'admin?tab=review#site-replies'];
    }
    if ($can('organisations') && ($n = pending_organisation_count())) {
        $overviewTodo[] = [$plural($n, 'organisation to approve', 'organisations to approve'), 'admin?tab=review#organisations'];
    }
    if ($can('reports') && ($n = (int) db()->query("SELECT COUNT(*) FROM member_reports WHERE status = 'open'")->fetchColumn())) {
        $overviewTodo[] = [$plural($n, 'open report', 'open reports'), 'admin?tab=reports'];
    }
    if ($isSiteAdmin) {
        if ($n = outbox_stats()['failed']) {
            $overviewTodo[] = [$plural($n, 'message failed to send', 'messages failed to send'), 'admin?tab=settings&section=maintenance#cron'];
        }
        // Anything about the site itself that needs an admin: [error|info, what, link].
        if (site_paused()) {
            $overviewAlerts[] = ['info', 'The site is paused: no new listings, messages or sign-ups.', 'admin?tab=settings&section=joining#privacy-joining'];
        }
        if (prelaunch_waiting()) {
            $overviewAlerts[] = ['info', 'The launch countdown is on: visitors see it until ' . prelaunch_time_text() . '.', 'admin?tab=settings&section=joining#prelaunch'];
        }
        if (!cron_running()) {
            $overviewAlerts[] = ['info', (setting('cron_last_run') ?? '') !== ''
                ? 'Cron isn\'t running (last run ' . nice_date((string) setting('cron_last_run')) . '). Emails and alerts are sent straight away instead, and daily jobs wait.'
                : 'Cron isn\'t set up. Emails and alerts are sent straight away instead, and daily jobs (digests, reminders, tidying up) don\'t run.',
                'admin?tab=settings&section=maintenance#cron'];
        }
        if (!mail_enabled()) {
            $overviewAlerts[] = ['error', 'Email isn\'t set up, so the site can\'t send password resets or email notifications.', 'admin?tab=email'];
        }
        if (($release = app_update_cached_release()) && app_update_is_newer($release)) {
            $overviewAlerts[] = ['info', 'An update is available: ' . $release['tag_name'] . ' (you have ' . app_version() . ').', 'admin?tab=updates'];
        }
        foreach (wallet_cert_warnings() as $certWarning) {
            $overviewAlerts[] = ['error', $certWarning, 'admin?tab=settings&section=connections#wallet-passes'];
        }
        $discordError = explode('|', setting('discord_last_error') ?? '', 2);
        if (($discordError[1] ?? '') !== '') {
            $overviewAlerts[] = ['error', 'The last Discord role re-check failed: ' . $discordError[1] . '.', 'admin?tab=settings&section=connections#discord-verification'];
        }
        $health = array_count_values(array_column(site_health_checks(), 'status'));
        if (($health['fail'] ?? 0) || ($health['warn'] ?? 0)) {
            $overviewAlerts[] = [($health['fail'] ?? 0) ? 'error' : 'info', 'Site health: '
                . implode(', ', array_filter([($health['fail'] ?? 0) ? $plural($health['fail'], 'problem stops a feature working', 'problems stop features working') : '',
                    ($health['warn'] ?? 0) ? $plural($health['warn'], 'thing is worth a look', 'things are worth a look') : ''])) . '.', 'admin?tab=health'];
        }
    }
} elseif ($tab === 'review') {
    if ($can('organisations')) {
        $pendingOrganisations = pending_organisations();
    }
    if ($can('approve_members')) {
        $pendingMembers = db()->query(
            "SELECT * FROM users WHERE approval = 'pending' AND is_banned = 0 ORDER BY created_at"
        )->fetchAll();
    }
    $pending = db()->query(
        "SELECT l.*, u.username, u.display_name, u.created_at AS member_since,
            (SELECT COUNT(*) FROM listings x WHERE x.user_id = u.id AND x.status IN ('active','done')) AS approved_count,
            (SELECT COUNT(*) FROM member_warnings w WHERE w.user_id = u.id) AS warning_count
         FROM listings l JOIN users u ON u.id = l.user_id
         WHERE l.status = 'pending' ORDER BY l.updated_at"
    )->fetchAll();
    $pendingBundles = db()->query(
        "SELECT b.*, u.username, u.display_name FROM bundles b JOIN users u ON u.id = b.user_id
         WHERE b.status = 'pending' ORDER BY b.updated_at"
    )->fetchAll();
} elseif ($tab === 'stats') {
    $communityStats = community_stats();
    if (($_GET['format'] ?? '') === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="community-stats-' . gmdate('Y-m-d') . '.csv"');
        header('Cache-Control: no-store');
        echo community_stats_csv($communityStats);
        exit;
    }
} elseif ($tab === 'announcements') {
    $announcements = db()->query(
        'SELECT a.*, u.username AS author FROM announcements a LEFT JOIN users u ON u.id = a.created_by
         ORDER BY a.created_at DESC, a.id DESC LIMIT 50'
    )->fetchAll();
    $formValues ??= ['body' => '', 'link_url' => '', 'audience' => 'everyone', 'ends_on' => '', 'push' => false];
} elseif ($tab === 'users') {
    $sql = "SELECT u.*, (SELECT COUNT(*) FROM listings l WHERE l.user_id = u.id AND l.status <> 'removed') AS listing_count,
                (SELECT COUNT(*) FROM member_warnings w WHERE w.user_id = u.id) AS warning_count FROM users u WHERE u.is_system = 0"; // not the site's own account
    $params = [];
    // One member's history with the team (?member=ID): their row, with every action, and the timeline below it.
    $memberView = max(0, (int) ($_GET['member'] ?? 0));
    if ($memberView) {
        $sql .= ' AND u.id = ?';
        $params[] = $memberView;
    }
    if ($q !== '' && !$memberView) {
        // Searching by email would show whose address it is, so only for those allowed to see emails.
        $sql .= $can('see_emails') ? ' AND (u.username LIKE ? OR u.display_name LIKE ? OR u.email LIKE ?)' : ' AND (u.username LIKE ? OR u.display_name LIKE ?)';
        $params = $can('see_emails') ? [$like, $like, $like] : [$like, $like];
    }
    $stmt = db()->prepare($sql . ' ORDER BY u.created_at DESC LIMIT 100');
    $stmt->execute($params);
    $users = $stmt->fetchAll();
    $memberNotes = member_notes_for(array_column($users, 'id'));
    $timeline = $memberView && $users ? member_timeline($memberView) : [];
} elseif ($tab === 'listings') {
    $sql = "SELECT l.id, l.title, l.status, l.category, l.subcategory, l.created_at, u.username, u.is_banned
            FROM listings l JOIN users u ON u.id = l.user_id WHERE l.status NOT IN ('removed', 'draft')";
    $params = [];
    if ($q !== '') {
        $sql .= ' AND (l.title LIKE ? OR l.description LIKE ? OR u.username LIKE ?)';
        $params = [$like, $like, $like];
    }
    $stmt = db()->prepare($sql . ' ORDER BY l.created_at DESC LIMIT 100');
    $stmt->execute($params);
    $listings = $stmt->fetchAll();
} elseif ($tab === 'meetups') {
    $meetups = all_meetups();
    if ($formValues === null) {
        $formValues = meetup_form_values($editId ? find_meetup($editId) : null);
    }
} elseif ($tab === 'organisations') {
    $organisations = all_organisations($q);
} elseif ($tab === 'charity') {
    $charities = all_charities();
    if ($formValues === null) {
        $formValues = ($editId ? find_charity($editId) : null)
            ?? ['id' => 0, 'name' => '', 'number' => '', 'website' => '', 'description' => ''];
    }
} elseif ($tab === 'reports') {
    // Open reports first by default; "Mine" is what this member of the team has claimed.
    $reportShow = in_array($_GET['show'] ?? '', ['open', 'mine', 'all'], true) ? (string) $_GET['show'] : 'open';
    $reportCounts = db()->prepare("SELECT SUM(status = 'open') AS open, SUM(status = 'open' AND claimed_by = ?) AS mine, COUNT(*) AS `all` FROM member_reports");
    $reportCounts->execute([$adminId]);
    $reportCounts = array_map('intval', $reportCounts->fetch() ?: []);
    $reportWhere = match ($reportShow) {
        'open' => "WHERE r.status = 'open'",
        'mine' => "WHERE r.status = 'open' AND r.claimed_by = " . $adminId,
        default => '',
    };
    $reports = db()->query(
        'SELECT r.*, reporter.username AS reporter_username, reporter.display_name AS reporter_name,
                target.username AS target_username, target.display_name AS target_name,
                l.title AS listing_title, m.body AS message_body, m.deleted_at AS message_deleted_at, m.hidden_at AS message_hidden_at, b.title AS bundle_title,
                claimer.username AS claimed_by_username,
                (SELECT COUNT(*) FROM member_warnings w WHERE w.user_id = r.target_user_id) AS target_warnings
         FROM member_reports r
         LEFT JOIN users claimer ON claimer.id = r.claimed_by
         LEFT JOIN users reporter ON reporter.id = r.reporter_id
         LEFT JOIN users target ON target.id = r.target_user_id
         LEFT JOIN listings l ON l.id = r.listing_id
         LEFT JOIN messages m ON m.id = r.message_id
         LEFT JOIN bundles b ON b.id = r.bundle_id
         ' . $reportWhere . '
         ORDER BY FIELD(r.status, \'open\', \'reviewed\', \'dismissed\'), ' . ($reportShow === 'all' ? 'r.created_at DESC' : 'r.created_at') . '
         LIMIT 200'
    )->fetchAll();
    // Photos in reported messages (photo.php lets moderators see these once reported).
    $reportPhotos = message_photos_for(array_column($reports, 'message_id'));
    // Photos on reported listings, so one can be hidden without removing the whole listing.
    $reportListingPhotos = $reportHiddenPhotos = [];
    foreach (array_unique(array_filter(array_map('intval', array_column($reports, 'listing_id')))) as $reportListingId) {
        $reportListingPhotos[$reportListingId] = listing_photos($reportListingId);
        $reportHiddenPhotos[$reportListingId] = hidden_photos_for($reportListingId);
    }
} elseif ($tab === 'activity') {
    $activity = db()->query(
        'SELECT a.*, u.username AS admin_username
         FROM admin_audit_log a LEFT JOIN users u ON u.id = a.admin_id
         ORDER BY a.created_at DESC, a.id DESC LIMIT 200'
    )->fetchAll();
}

/** A small one-button POST form. */
$button = function (string $action, array $fields, string $label, string $class = 'ghost', string $confirm = ''): string {
    $html = '<form method="post" class="inline"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field()
        . '<input type="hidden" name="action" value="' . e($action) . '">';
    foreach ($fields as $k => $val) {
        $html .= '<input type="hidden" name="' . e($k) . '" value="' . e($val) . '">';
    }
    return $html . '<button class="button small ' . e($class) . '">' . e($label) . '</button></form>';
};

render_header($isSiteAdmin ? 'Admin' : 'Moderation');
?>
<div class="admin-page">
<h1><?= $isSiteAdmin ? 'Admin' : 'Moderation' ?></h1>
<?php if ($moderatorPreview): ?>
    <p class="flash flash-info view-switch"><strong>You're seeing the moderator view.</strong> This is exactly what moderators get with the permissions in Settings. <a class="button small" href="admin?view=admin">Back to the admin view</a></p>
<?php elseif ($realAdmin): ?>
    <p class="view-switch-link"><a href="admin?view=moderator">See what moderators see</a></p>
<?php else: ?>
    <p class="hint">You can use the parts of moderation an admin has given moderators.</p>
<?php endif; ?>

<div class="stats">
    <div><strong><?= (int) $stats['members'] ?></strong> members</div>
    <div><strong><?= (int) $stats['live'] ?></strong> live listings</div>
    <div><strong><?= (int) $stats['message_count'] ?></strong> messages</div>
    <div><strong><?= (int) $stats['suspended'] ?></strong> suspended</div>
</div>

<nav class="tabs" aria-label="Admin sections">
    <?php foreach ($visibleTabs as $t => $label): ?>
        <a href="admin?tab=<?= e($t) ?>" <?= $tab === $t ? 'aria-current="page"' : '' ?>><?= e($label) ?><?php if ($t === 'review' && ($n = pending_count() + ($can('approve_members') ? pending_member_count() : 0) + ($can('organisations') ? pending_organisation_count() : 0))): ?> <span class="badge"><?= $n ?></span><?php elseif ($t === 'reports' && ($n = (int) db()->query("SELECT COUNT(*) FROM member_reports WHERE status = 'open'")->fetchColumn())): ?> <span class="badge"><?= $n ?></span><?php endif; ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($isSiteAdmin && in_array($tab, ADMIN_REAUTH_TABS, true) && !admin_recently_confirmed($admin)): ?>
    <form method="post" class="admin-panel inline-confirm" id="admin-reauth">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reauth">
        <p>Some changes on this page (email settings, making admins, turning off two-factor sign-in, deleting members, updates and backups) need you to confirm it's you: your password<?= !empty($admin['totp_secret']) ? ', a code from your authenticator app' : '' ?> or a passkey. It stays confirmed for <?= ADMIN_REAUTH_MINUTES ?> minutes.</p>
        <label class="sr-only" for="admin-reauth-password"><?= e($reauthWhat) ?></label>
        <input id="admin-reauth-password" name="current_password" type="password" autocomplete="current-password" placeholder="<?= e($reauthWhat) ?>" required>
        <button type="submit" class="button small">Confirm</button>
        <?= $reauthPasskey() ?>
    </form>
<?php endif; ?>

<?php if ($tab === 'overview'): ?>
    <section class="admin-panel wide-panel overview-panel" aria-labelledby="overview-todo">
        <h2 id="overview-todo">Waiting for the team</h2>
        <?php if ($overviewTodo): ?>
            <p class="overview-todo">
                <?php foreach ($overviewTodo as $i => [$todoText, $todoLink]): ?><?= $i ? ' <span aria-hidden="true">·</span> ' : '' ?><a href="<?= e($todoLink) ?>"><?= e($todoText) ?></a><?php endforeach; ?>
            </p>
        <?php else: ?>
            <p class="flash flash-success" role="status">Nothing's waiting: no members or listings to review, and no open reports.</p>
        <?php endif; ?>
    </section>
    <?php if ($isSiteAdmin): ?>
        <section class="admin-panel wide-panel overview-panel" aria-labelledby="overview-site">
            <h2 id="overview-site">The site</h2>
            <?php if ($overviewAlerts): ?>
                <ul class="overview-alerts">
                    <?php foreach ($overviewAlerts as [$alertType, $alertText, $alertLink]): ?>
                        <li class="flash flash-<?= e($alertType) ?>"><a href="<?= e($alertLink) ?>"><?= e($alertText) ?></a></li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="flash flash-success" role="status">All clear: cron is running, email is set up, no update is waiting and Site health has nothing to report.</p>
            <?php endif; ?>
        </section>
        <section class="admin-panel wide-panel overview-panel" aria-labelledby="overview-digest-title" id="overview-digest">
            <h2 id="overview-digest-title">Weekly summary email</h2>
            <p class="hint">On Monday mornings: new members and listings, what's waiting for the team, open reports, Site health problems and whether an update is available. Just for you: each admin chooses for themselves.</p>
            <form method="post" class="digest-pref">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="admin_digest_pref">
                <label class="check"><input type="checkbox" name="admin_digest" value="1"<?= !empty($admin['admin_digest']) ? ' checked' : '' ?>> Send me the weekly summary</label>
                <button type="submit" class="button small ghost">Save</button>
            </form>
            <?php if (mail_enabled()): ?>
                <?= $button('admin_digest_send', [], 'Send me this week\'s summary now', 'ghost') ?>
            <?php else: ?>
                <p class="hint">Email isn't set up yet, so nothing is sent.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>

<?php elseif ($tab === 'review'): ?>
    <p class="hint mod-keys-hint" hidden>Keyboard: <kbd>j</kbd>/<kbd>k</kbd> next and previous, <kbd>a</kbd> approve, <kbd>x</kbd> write a reason to reject (then <kbd>Enter</kbd>), <kbd>?</kbd> show these.</p>
    <?= render_reason_list('listing-reasons', REVIEW_REASONS_LISTING) ?>
    <?= render_reason_list('member-reasons', REVIEW_REASONS_MEMBER) ?>
    <?php // Members' replies to messages from the site (approved, not approved): answered as the site. ?>
    <?php if ($can('review') && ($siteReplies = site_account_replies())): $siteId = site_account_id(); ?>
        <section class="admin-panel wide-panel" id="site-replies">
            <h2>Replies to <?= e(site_name()) ?> <span class="badge"><?= count($siteReplies) ?></span></h2>
            <p class="hint">Members who replied to a message from the site, such as a listing that wasn't approved. Your reply comes from <?= e(site_name()) ?>, not from you.</p>
            <?php foreach ($siteReplies as $sr): ?>
                <article class="review-card site-reply">
                    <h3><?= e($sr['display_name']) ?> <span class="meta">@<?= e($sr['username']) ?> about <a href="listing?id=<?= (int) $sr['listing_id'] ?>"><?= e($sr['title']) ?></a></span></h3>
                    <ol class="site-reply-thread">
                        <?php foreach (site_account_thread((int) $sr['listing_id'], (int) $sr['member_id']) as $tm): ?>
                            <li class="<?= (int) $tm['sender_id'] === $siteId ? 'from-site' : 'from-member' ?>">
                                <strong><?= (int) $tm['sender_id'] === $siteId ? e(site_name()) : e($sr['display_name']) ?></strong>
                                <span class="meta"><?= e(nice_date($tm['created_at'])) ?></span><br>
                                <?= nl2br(e((string) $tm['body'])) ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                    <form method="post" class="site-reply-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="site_reply">
                        <input type="hidden" name="listing_id" value="<?= (int) $sr['listing_id'] ?>">
                        <input type="hidden" name="member_id" value="<?= (int) $sr['member_id'] ?>">
                        <label for="site-reply-<?= (int) $sr['listing_id'] ?>-<?= (int) $sr['member_id'] ?>">Reply as <?= e(site_name()) ?></label>
                        <textarea id="site-reply-<?= (int) $sr['listing_id'] ?>-<?= (int) $sr['member_id'] ?>" name="body" rows="3" maxlength="2000" required></textarea>
                        <div class="review-actions">
                            <button type="submit" class="button small">Send reply</button>
                        </div>
                    </form>
                    <?= $button('site_reply_done', ['listing_id' => $sr['listing_id'], 'member_id' => $sr['member_id']], 'Mark handled without replying') ?>
                </article>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
    <?php if ($pendingOrganisations): ?>
        <section class="admin-panel wide-panel" id="organisations">
            <h2>Organisations <span class="badge"><?= count($pendingOrganisations) ?></span></h2>
            <p class="hint">Shared profiles members asked for, and new names for approved ones. Nobody else sees a profile (or a new name) until it's approved.</p>
            <?php foreach ($pendingOrganisations as $o): $isRename = $o['status'] === 'approved'; $oid = (int) $o['id']; ?>
                <article class="review-card">
                    <div class="review-body">
                        <p class="meta"><?= $isRename ? 'New name asked for' : 'Asked for' ?> <?= e(nice_date($o['updated_at'])) ?><?php if ($o['requested_username'] !== null): ?> · first asked by <a href="member?id=<?= (int) $o['requested_by'] ?>"><?= e($o['requested_name']) ?></a> <span class="meta">@<?= e($o['requested_username']) ?>, member since <?= e(date('M Y', strtotime($o['requester_since'] . ' UTC'))) ?></span><?php endif; ?></p>
                        <h3><a href="organisation?id=<?= $oid ?>"><?= e($o['name']) ?></a><?php if ($isRename): ?> → <?= e($o['pending_name']) ?><?php endif; ?></h3>
                        <?php if (!$isRename && ($o['photo'] !== null || $o['cover'] !== null)): ?>
                            <p class="organisation-review-images">
                                <?php if ($o['photo'] !== null): ?><a href="<?= e((string) photo_url($o['photo'])) ?>" data-lightbox="org-<?= $oid ?>"><img src="<?= e((string) photo_thumb_url($o['photo'])) ?>" alt="<?= e($o['name']) ?>'s picture"></a><?php endif; ?>
                                <?php if ($o['cover'] !== null): ?><a href="<?= e((string) photo_url($o['cover'])) ?>" data-lightbox="org-<?= $oid ?>"><img class="is-cover" src="<?= e((string) photo_thumb_url($o['cover'])) ?>" alt="<?= e($o['name']) ?>'s cover image"></a><?php endif; ?>
                            </p>
                        <?php endif; ?>
                        <dl class="facts">
                            <dt>Kind</dt><dd><?= e(organisation_kind_name($o['kind'])) ?></dd>
                            <?php if ($o['area'] !== ''): ?><dt>Area</dt><dd><?= e($o['area']) ?></dd><?php endif; ?>
                            <?php if ($o['website'] !== ''): ?><dt>Website</dt><dd><a href="<?= e($o['website']) ?>" rel="noopener noreferrer" target="_blank"><?= e($o['website']) ?></a></dd><?php endif; ?>
                        </dl>
                        <?php if (!$isRename): ?>
                            <div class="description"><?= nl2br(e($o['description'])) ?></div>
                            <p class="meta">How they're connected to it:</p>
                            <div class="description"><?= $o['request_note'] !== '' ? nl2br(e($o['request_note'])) : '<span class="meta">No answer.</span>' ?></div>
                        <?php endif; ?>
                        <div class="review-actions">
                            <?= $button($isRename ? 'approve_org_name' : 'approve_org', ['id' => $oid], $isRename ? 'Approve new name' : 'Approve', '') ?>
                            <form method="post" class="reject-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="<?= $isRename ? 'reject_org_name' : 'reject_org' ?>">
                                <input type="hidden" name="id" value="<?= $oid ?>">
                                <label class="sr-only" for="oreason-<?= $oid ?>">Reason</label>
                                <input id="oreason-<?= $oid ?>" name="reason" maxlength="500" placeholder="Reason (its owners will see this)">
                                <button class="button small danger">Reject</button>
                            </form>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
    <?php if ($can('approve_members') && ($pendingMembers || member_approval_on())): ?>
        <h2>New members</h2>
        <?php if (!member_approval_on()): ?>
            <p class="flash flash-info">Member approval is switched off, so new members can take part straight away. These signed up while it was on.</p>
        <?php endif; ?>
        <?php if (!$pendingMembers): ?>
            <div class="empty"><p>No new members waiting.</p></div>
        <?php endif; ?>
        <?php foreach ($pendingMembers as $u): ?>
            <article class="review-card member-card">
                <div class="review-body">
                    <p class="meta">Signed up <?= e(nice_date($u['created_at'])) ?></p>
                    <h3><?= e($u['display_name']) ?> <span class="meta">@<?= e($u['username']) ?></span>
                        <?php if ($u['pronouns'] !== ''): ?><span class="pronouns">(<?= e($u['pronouns']) ?>)</span><?php endif; ?></h3>
                    <dl class="facts">
                        <dt>Email</dt><dd><?= e($u['email']) ?> <?= is_email_verified($u) ? '<span class="tag">confirmed</span>' : '<span class="tag">not confirmed yet</span>' ?></dd>
                        <?php if (discord_verify_ready() || !empty($u['discord_id'])): ?>
                            <dt>Discord</dt><dd><?= !empty($u['discord_id'])
                                ? e($u['discord_username']) . ' <span class="meta">(' . e($u['discord_id']) . ')</span> <span class="tag">' . ($u['discord_role_ok'] ? 'has the role' : 'doesn\'t have the role') . '</span>'
                                : 'Not linked' ?></dd>
                        <?php endif; ?>
                        <?php if ($u['area'] !== ''): ?><dt>Area</dt><dd><?= e($u['area']) ?></dd><?php endif; ?>
                    </dl>
                    <?php if ($hints = returning_member_hints($u)): ?>
                        <div class="flash flash-info returning-hint">
                            <strong>Worth a look:</strong>
                            <ul><?php foreach ($hints as $hint): ?><li><?= e($hint) ?></li><?php endforeach; ?></ul>
                            <span class="hint">This is a hint, not proof: people share networks (homes, libraries, community centres) and workplaces. Nothing has been blocked.</span>
                        </div>
                    <?php endif; ?>
                    <?php if ($u['join_note'] !== ''): ?>
                        <p class="meta"><?= e(join_question()) ?></p>
                        <div class="description"><?= nl2br(e($u['join_note'])) ?></div>
                    <?php else: ?>
                        <p class="meta">They didn't answer the joining question.</p>
                    <?php endif; ?>
                    <div class="review-actions">
                        <?= $button('approve_member', ['user_id' => $u['id']], 'Approve', '') ?>
                        <form method="post" class="reject-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="reject_member">
                            <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                            <label class="sr-only" for="mreason-<?= (int) $u['id'] ?>">Reason</label>
                            <input id="mreason-<?= (int) $u['id'] ?>" name="reason" maxlength="500" list="member-reasons" placeholder="Reason (they'll see this when they log in)">
                            <button class="button small danger">Reject</button>
                            <?= render_reason_chips('mreason-' . (int) $u['id'], REVIEW_REASONS_MEMBER) ?>
                        </form>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php if (setting('require_approval') !== '1'): ?>
        <p class="flash flash-info">Review is switched off, so new listings go live straight away.<?= $isSiteAdmin ? ' Turn it on in <a href="admin?tab=settings&amp;section=moderation#listing-review">Settings → Moderation</a>.' : '' ?><?= $pending ? ' The listings below were submitted while it was on.' : '' ?></p>
    <?php endif; ?>
    <h2>Listings</h2>
    <?php if (!$pending): ?>
        <div class="empty"><p>Nothing waiting for review.</p></div>
    <?php elseif (count($pending) > 1): ?>
        <?php // Tick several, then approve them all or reject them all with one reason (each lister gets their own message). ?>
        <form method="post" id="review-bulk" class="review-bulk bulk-dock" data-review-bulk>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="bulk_review">
            <label class="check"><input type="checkbox" data-review-all> Select all <span class="meta" data-review-count></span></label>
            <button class="button small" name="do" value="approve" data-review-needs>Approve ticked</button>
            <label class="sr-only" for="bulk-reason">Reason for not approving the ticked listings</label>
            <input id="bulk-reason" name="reason" maxlength="500" list="listing-reasons" placeholder="Reason (sent to each lister)">
            <button class="button small danger" name="do" value="reject" data-review-needs>Reject ticked</button>
        </form>
    <?php endif; ?>
    <?php foreach ($pending as $l): $photo = photo_url($l['photo']); $donation = listing_donation($l); $lm = listing_meetups((int) $l['id']); $detailValues = listing_detail_values($l); $detailFields = listing_detail_fields($l['category'], $l['subcategory']); ?>
        <article class="review-card">
            <div class="review-photo<?= $photo ? '' : ' no-photo' ?>">
                <?php if ($photo): ?><a href="<?= e($photo) ?>" data-lightbox="review-<?= (int) $l['id'] ?>"><img src="<?= e(photo_thumb_url($l['photo'])) ?>" alt="Photo of <?= e($l['title']) ?>"></a>
                <?php else: ?><?= listing_placeholder((string) $l['category'], (string) $l['subcategory']) ?><?php endif; ?>
            </div>
            <div class="review-body">
                <?php if (count($pending) > 1): ?>
                    <label class="check review-tick"><input type="checkbox" name="ids[]" value="<?= (int) $l['id'] ?>" form="review-bulk" data-review-item> <span>Tick for approving or rejecting together<span class="sr-only">: <?= e($l['title']) ?></span></span></label>
                <?php endif; ?>
                <p class="meta"><?= e(category_name($l['category'])) ?> › <?= e(subcategory_name($l['category'], $l['subcategory'])) ?>
                    · submitted <?= e(nice_date($l['updated_at'])) ?></p>
                <h2><a href="listing?id=<?= (int) $l['id'] ?>"><?= e($l['title']) ?></a></h2>
                <p><span class="kind kind-<?= e($l['kind']) ?>"><?= e(LISTING_KINDS[$l['kind']]) ?></span> <strong><?= listing_price_label($l) ?></strong>
                    <?php if ($donation): ?> · <span class="donation-tag"><?= (int) $donation['percent'] ?>% to <?= e($donation['charity']['name']) ?></span><?php endif; ?></p>
                <dl class="facts">
                    <?php if ($l['item_condition']): ?><dt>Condition</dt><dd><?= e(CONDITIONS[$l['item_condition']] ?? $l['item_condition']) ?></dd><?php endif; ?>
                    <?php if ($l['washed']): ?><dt>Washed</dt><dd>Confirmed</dd><?php endif; ?>
                    <?php if ($l['size'] !== ''): ?><dt>Size</dt><dd><?= e($l['size']) ?></dd><?php endif; ?>
                    <?php foreach ($detailFields as $key => $field): ?>
                        <?php if (($value = $detailValues[$key] ?? '') !== ''): ?>
                            <dt><?= e($field['label']) ?></dt><dd><?= nl2br(e($value)) ?></dd>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php if ($l['area'] !== ''): ?><dt>Area</dt><dd><?= e($l['area']) ?><?= empty($l['show_area']) ? ' (hidden)' : ($l['area_shown'] !== $l['area'] ? ' <span class="meta">(shown as “' . e($l['area_shown']) . '”)</span>' : '') ?></dd><?php endif; ?>
                    <?php if ($lm): ?><dt>Can bring to</dt><dd><?= e(implode(', ', array_map('meetup_label', $lm))) ?></dd><?php endif; ?>
                    <?php $listerWarnings = (int) $l['warning_count']; ?>
                    <dt>Lister</dt><dd><?= e($l['display_name']) ?> (@<?= e($l['username']) ?>), joined <?= e(nice_date($l['member_since'])) ?>, <?= (int) $l['approved_count'] ?> approved before<?php if ($listerWarnings): ?> <span class="tag tag-warning"><?= $listerWarnings ?> <?= $listerWarnings === 1 ? 'warning' : 'warnings' ?></span><?php endif; ?></dd>
                </dl>
                <div class="description"><?= nl2br(e($l['description'])) ?></div>
                <?php $allPhotos = listing_photos((int) $l['id']); if (count($allPhotos) > 1): ?>
                    <div class="thumbs" aria-label="All photos">
                        <?php foreach ($allPhotos as $i => $p): ?>
                            <a class="thumb" href="<?= e(photo_url($p['file'])) ?>" data-lightbox="review-<?= (int) $l['id'] ?>" data-alt="<?= e(listing_photo_alt($p, $i, count($allPhotos), (string) $l['title'])) ?>"><img src="<?= e(photo_thumb_url($p['file'])) ?>" alt="Photo <?= $i + 1 ?>"></a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php $photoDescriptions = array_filter(array_map(static fn (array $p): string => trim((string) $p['alt_text']), $allPhotos)); ?>
                <?php if ($photoDescriptions): ?>
                    <p class="meta">Photo descriptions:</p>
                    <ol class="photo-descriptions"><?php foreach ($allPhotos as $p): ?><li><?= trim((string) $p['alt_text']) !== '' ? e($p['alt_text']) : '<span class="meta">(none)</span>' ?></li><?php endforeach; ?></ol>
                <?php endif; ?>
                <?php $reviewText = $l['title'] . ' ' . $l['description'] . ' ' . $l['swap_for'] . ' ' . implode(' ', $detailValues) . ' ' . implode(' ', $photoDescriptions); ?>
                <?php if ($flags = find_banned_terms($reviewText)): ?>
                    <p class="field-error">Flagged words: <?= e(implode(', ', $flags)) ?></p>
                <?php endif; ?>
                <?php if ($checkWords = find_review_terms($reviewText)): ?>
                    <p class="flash flash-info">Sent for review because it mentions: <strong><?= e(implode(', ', $checkWords)) ?></strong></p>
                <?php endif; ?>
                <div class="review-actions">
                    <?= $button('approve', ['id' => $l['id']], 'Approve', '') ?>
                    <form method="post" class="reject-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="reject">
                        <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                        <label class="sr-only" for="reason-<?= (int) $l['id'] ?>">Reason</label>
                        <input id="reason-<?= (int) $l['id'] ?>" name="reason" maxlength="500" list="listing-reasons" placeholder="Reason for not approving (sent to the lister)">
                        <button class="button small danger">Reject</button>
                        <?= render_reason_chips('reason-' . (int) $l['id'], REVIEW_REASONS_LISTING) ?>
                    </form>
                </div>
            </div>
        </article>
    <?php endforeach; ?>

    <?php if ($pendingBundles): ?>
        <h2>Bundles</h2>
        <?php foreach ($pendingBundles as $b): $bItems = bundle_items((int) $b['id']); ?>
            <article class="review-card">
                <div class="review-body">
                    <p class="meta">Bundle · submitted <?= e(nice_date($b['updated_at'])) ?> by <?= e($b['display_name']) ?> (@<?= e($b['username']) ?>)</p>
                    <h2><a href="bundle?id=<?= (int) $b['id'] ?>"><?= e($b['title']) ?></a></h2>
                    <p><strong><?= e(bundle_price_label($b, count($bItems))) ?></strong></p>
                    <?php if ($b['description'] !== ''): ?><div class="description"><?= nl2br(e($b['description'])) ?></div><?php endif; ?>
                    <p class="meta">Items: <?= e(implode(', ', array_column($bItems, 'title'))) ?: 'none still available' ?></p>
                    <?php if ($flags = find_banned_terms($b['title'] . ' ' . $b['description'])): ?>
                        <p class="field-error">Flagged words: <?= e(implode(', ', $flags)) ?></p>
                    <?php endif; ?>
                    <?php if ($checkWords = find_review_terms($b['title'] . ' ' . $b['description'])): ?>
                        <p class="flash flash-info">Sent for review because it mentions: <strong><?= e(implode(', ', $checkWords)) ?></strong></p>
                    <?php endif; ?>
                    <div class="review-actions">
                        <?= $button('approve_bundle', ['id' => $b['id']], 'Approve', '') ?>
                        <form method="post" class="reject-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="reject_bundle">
                            <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                            <label class="sr-only" for="breason-<?= (int) $b['id'] ?>">Reason</label>
                            <input id="breason-<?= (int) $b['id'] ?>" name="reason" maxlength="500" list="listing-reasons" placeholder="Reason for not approving (sent to the seller)">
                            <button class="button small danger">Reject</button>
                            <?= render_reason_chips('breason-' . (int) $b['id'], REVIEW_REASONS_LISTING) ?>
                        </form>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>

<?php elseif ($tab === 'health'): $healthChecks = site_health_checks();
    $failing = count(array_filter($healthChecks, static fn (array $c): bool => $c['status'] === 'fail'));
    $warnings = count(array_filter($healthChecks, static fn (array $c): bool => $c['status'] === 'warn')); ?>
    <h2>Site health</h2>
    <p class="flash <?= $failing ? 'flash-error' : ($warnings ? 'flash-info' : 'flash-success') ?>" role="status">
        <?= $failing ? $failing . ' ' . ($failing === 1 ? 'problem stops a feature' : 'problems stop features') . ' working.' : 'Everything the site needs is working.' ?>
        <?= $warnings ? $warnings . ' ' . ($warnings === 1 ? 'thing is' : 'things are') . ' worth a look.' : '' ?>
    </p>
    <p class="hint">What this server provides for the site's features. If something's missing, the “What to do” column says what to ask your hosting company. Checked each time you open this tab.</p>
    <?php $groups = []; foreach ($healthChecks as $c) { $groups[$c['group']][] = $c; } ?>
    <?php foreach ($groups as $group => $items): ?>
        <h3><?= e($group) ?></h3>
        <div class="table-wrap">
            <table class="list-table health-table">
                <thead><tr><th>Check</th><th>Status</th><th>What it's for</th><th>What to do</th></tr></thead>
                <tbody>
                <?php foreach ($items as $c): ?>
                    <tr class="health-<?= e($c['status']) ?>">
                        <td><?= e($c['label']) ?></td>
                        <td><span class="health-status"><span aria-hidden="true"><?= $c['status'] === 'ok' ? '&#10003;' : ($c['status'] === 'warn' ? '!' : '&#10007;') ?></span>
                            <?= $c['status'] === 'ok' ? 'Working' : ($c['status'] === 'warn' ? 'Worth a look' : 'Not working') ?></span></td>
                        <td><?= e($c['detail']) ?></td>
                        <td><?= $c['status'] === 'ok' ? '<span class="meta">Nothing</span>' : e($c['fix']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endforeach; ?>

<?php elseif ($tab === 'stats'): $s = $communityStats; ?>
    <h2>Community stats</h2>
    <p class="hint">Monthly totals for the last <?= STATS_MONTHS ?> months, counted from what the site already records. Nothing extra is collected, and no figure identifies a member. Months run in UTC.</p>
    <p><a class="button small ghost" href="admin?tab=stats&amp;format=csv">Download as a spreadsheet (CSV)</a><?php if (impact_page_enabled()): ?> <a class="button small ghost" href="impact">The public impact page</a><?php endif; ?></p>
    <div class="table-wrap stats-table-wrap" tabindex="0" role="region" aria-label="Community stats by month">
        <table class="stats-table">
            <caption class="sr-only">Community activity by month</caption>
            <thead>
                <tr><th scope="col">Measure</th>
                    <?php foreach ($s['months'] as $m): ?><th scope="col"><?= e(stats_month_label($m)) ?></th><?php endforeach; ?>
                    <th scope="col">Total</th></tr>
            </thead>
            <tbody>
                <?php foreach (STATS_ROWS as $key => [$label, $help]): ?>
                    <tr>
                        <th scope="row"><?= e($label) ?><span class="hint"><?= e($help) ?></span></th>
                        <?php foreach ($s['rows'][$key] as $value): ?><td><?= e(stats_value($key, $value)) ?></td><?php endforeach; ?>
                        <td class="stats-total"><?= e(stats_value($key, (int) $s['totals'][$key])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="hint">The active members total counts each person once across the whole period.</p>
    <?php $byCategory = live_listings_by_category(); ?>
    <h2>Live listings right now</h2>
    <?php if (!$byCategory): ?>
        <div class="empty"><p>No live listings.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="list-table">
                <thead><tr><th>Category</th><th>Live listings</th></tr></thead>
                <tbody>
                    <?php foreach ($byCategory as $catSlug => $n): ?>
                        <tr><td><?= e(category_name((string) $catSlug)) ?></td><td><?= (int) $n ?></td></tr>
                    <?php endforeach; ?>
                    <tr><td><strong>All categories</strong></td><td><strong><?= array_sum($byCategory) ?></strong></td></tr>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

<?php elseif ($tab === 'announcements'): $f = $formValues; ?>
    <form method="post" class="admin-panel" action="admin?tab=announcements" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_announcement">
        <h2>New announcement</h2>
        <p class="hint">Shown in a banner at the top of every page until it ends, you end it, or the visitor dismisses it on their device.</p>
        <label for="ann-body">Message</label>
        <textarea id="ann-body" name="body" rows="3" maxlength="500" required placeholder="e.g. This Saturday's swap meet has moved to the library."><?= e($f['body']) ?></textarea>
        <?= field_error($formErrors, 'body') ?>
        <label for="ann-link">Link for “More details” <span class="hint">optional: a page here, such as meetups, or a full https:// address</span></label>
        <input id="ann-link" name="link_url" maxlength="300" value="<?= e($f['link_url']) ?>" placeholder="meetups">
        <?= field_error($formErrors, 'link_url') ?>
        <fieldset>
            <legend>Who sees it?</legend>
            <div class="radio-row">
                <label class="radio"><input type="radio" name="audience" value="everyone" <?= $f['audience'] === 'everyone' ? 'checked' : '' ?>> Everyone, including visitors</label>
                <label class="radio"><input type="radio" name="audience" value="members" <?= $f['audience'] === 'members' ? 'checked' : '' ?>> Signed-in members only</label>
            </div>
        </fieldset>
        <label for="ann-ends">Show until <span class="hint">optional. It stops at the end of this day</span></label>
        <input id="ann-ends" name="ends_on" type="date" value="<?= e($f['ends_on']) ?>">
        <?= field_error($formErrors, 'ends_on') ?>
        <label class="check"><input type="checkbox" name="push" value="1" <?= $f['push'] ? 'checked' : '' ?>>
            <span><strong>Also send it as a push alert</strong><br><span class="hint">To members who turned on push notifications. Members using discreet mode get a neutral alert.</span></span></label>
        <button type="submit" class="button">Post announcement</button>
    </form>

    <h2>Announcements</h2>
    <?php if (!$announcements): ?>
        <div class="empty"><p>No announcements yet.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="list-table">
                <thead><tr><th>Message</th><th>Who sees it</th><th>Status</th><th>Posted</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($announcements as $a):
                    $live = $a['active'] && ($a['ends_at'] === null || strtotime($a['ends_at'] . ' UTC') > time()); ?>
                    <tr>
                        <td><?= nl2br(e($a['body'])) ?><?php if ($a['link_url'] !== ''): ?><br><span class="meta">Link: <?= e($a['link_url']) ?></span><?php endif; ?></td>
                        <td><?= $a['audience'] === 'members' ? 'Members' : 'Everyone' ?><?= $a['pushed_at'] ? ' · push sent' : '' ?></td>
                        <td><?= $live ? '<span class="tag">Showing</span>' . ($a['ends_at'] ? ' <span class="meta">until ' . e((new DateTimeImmutable($a['ends_at'], new DateTimeZone('UTC')))->setTimezone(site_tz())->modify('-1 minute')->format('j M Y')) . '</span>' : '') : 'Ended' ?></td>
                        <td><?= e(nice_date($a['created_at'])) ?><?= $a['author'] ? ' by ' . e($a['author']) : '' ?></td>
                        <td>
                            <?php if ($live): ?><?= $button('end_announcement', ['id' => $a['id']], 'End now') ?><?php endif; ?>
                            <?= $button('delete_announcement', ['id' => $a['id']], 'Delete', 'danger', 'Delete this announcement?') ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

<?php elseif ($tab === 'reports'): $noteTemplates = report_note_templates(); ?>
    <h2>Member reports</h2>
    <nav class="filter-tabs report-filters" aria-label="Which reports">
        <?php foreach (['open' => 'Open', 'mine' => 'Claimed by me', 'all' => 'All'] as $showKey => $showLabel): ?>
            <a href="admin?tab=reports<?= $showKey === 'open' ? '' : '&amp;show=' . $showKey ?>"<?= $reportShow === $showKey ? ' aria-current="page"' : '' ?>><?= e($showLabel) ?> <span class="count"><?= (int) ($reportCounts[$showKey] ?? 0) ?></span></a>
        <?php endforeach; ?>
    </nav>
    <p class="hint mod-keys-hint" hidden>Keyboard: <kbd>j</kbd>/<kbd>k</kbd> next and previous report, <kbd>c</kbd> claim, <kbd>n</kbd> write a note, <kbd>r</kbd> mark reviewed, <kbd>d</kbd> dismiss, <kbd>?</kbd> show these. Oldest open reports come first.</p>
    <?= render_reason_list('report-notes', $noteTemplates) ?>
    <?php if (!$reports): ?><div class="empty"><p><?= $reportShow === 'all' ? 'No reports yet.' : ($reportShow === 'mine' ? 'You haven\'t claimed any open reports.' : 'No open reports. Nice.') ?></p></div><?php endif; ?>
    <?php foreach ($reports as $report): $rid = (int) $report['id']; ?>
        <article class="review-card member-card" id="report-<?= $rid ?>" tabindex="-1">
            <div class="review-body">
                <p class="meta"><?= e(ucfirst($report['status'])) ?> · reported <?= e(nice_date($report['created_at'])) ?>
                    <?php if ($report['reporter_username']): ?> · by @<?= e($report['reporter_username']) ?><?php endif; ?></p>
                <?php // "I'm handling this", so two of the team don't both act on it. ?>
                <form method="post" class="report-claim">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $rid ?>">
                    <?php if ($report['claimed_by_username']): ?>
                        <span class="tag <?= (int) $report['claimed_by'] === $adminId ? 'tag-mine' : '' ?>">Being handled by <?= (int) $report['claimed_by'] === $adminId ? 'you' : '@' . e($report['claimed_by_username']) ?></span>
                        <?php if ((int) $report['claimed_by'] === $adminId || $isSiteAdmin): ?><button class="button small ghost" name="action" value="unclaim_report">Release</button><?php endif; ?>
                    <?php elseif ($report['status'] === 'open'): ?>
                        <button class="button small ghost" name="action" value="claim_report">I'm handling this</button>
                    <?php endif; ?>
                </form>
                <h3><?= e(ucfirst($report['reason'])) ?></h3>
                <?php if ($report['details'] !== ''): ?><div class="description"><?= nl2br(e($report['details'])) ?></div><?php endif; ?>
                <?php if ($report['target_name']): $targetWarnings = (int) $report['target_warnings']; ?>
                    <p>Member: <?= e($report['target_name']) ?> (@<?= e($report['target_username']) ?>)
                        <?php if ($targetWarnings): ?><span class="tag tag-warning"><?= $targetWarnings ?> earlier <?= $targetWarnings === 1 ? 'warning' : 'warnings' ?></span><?php endif; ?>
                        <?php if ($can('members')): ?><a href="admin?tab=users&amp;member=<?= (int) $report['target_user_id'] ?>">Their history</a><?php endif; ?></p>
                <?php endif; ?>
                <?php if ($report['listing_title']): ?><p>Listing: <a href="listing?id=<?= (int) $report['listing_id'] ?>"><?= e($report['listing_title']) ?></a></p><?php endif; ?>
                <?php if ($report['bundle_title']): ?><p>Bundle: <a href="bundle?id=<?= (int) $report['bundle_id'] ?>"><?= e($report['bundle_title']) ?></a></p><?php endif; ?>
                <?php if ($report['message_body'] !== null): ?><?php if (!empty($report['message_deleted_at'])): ?><p class="meta"><strong>The sender deleted this message</strong> <?= e(nice_date((string) $report['message_deleted_at'])) ?>. Members no longer see it; this is what it said.</p><?php endif; ?><div class="description"><?= nl2br(e(message_preview_text((string) $report['message_body']))) ?></div>
                    <?= render_message_photos($reportPhotos[(int) $report['message_id']] ?? [], (string) ($report['target_name'] ?? 'the member')) ?>
                    <?php // Hide just this message: members see "Hidden by a moderator"; it stays here. ?>
                    <form method="post" class="report-hide">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $report['message_id'] ?>">
                        <input type="hidden" name="report_id" value="<?= $rid ?>">
                        <?php if (!empty($report['message_hidden_at'])): ?>
                            <span class="tag">Hidden from members</span>
                            <button class="button small ghost" name="action" value="unhide_message">Show it again</button>
                        <?php else: ?>
                            <label class="sr-only" for="hide-reason-<?= $rid ?>">Reason (the sender sees this)</label>
                            <input id="hide-reason-<?= $rid ?>" name="reason" maxlength="300" placeholder="Reason (the sender sees this)">
                            <button class="button small ghost" name="action" value="hide_message">Hide this message</button>
                        <?php endif; ?>
                    </form><?php endif; ?>
                <?php if ($report['listing_id'] && (!empty($reportListingPhotos[(int) $report['listing_id']]) || !empty($reportHiddenPhotos[(int) $report['listing_id']]))): $rlid = (int) $report['listing_id']; ?>
                    <?php // Hide one photo instead of removing the whole listing. ?>
                    <div class="report-photos">
                        <?php foreach ($reportListingPhotos[$rlid] as $rp): ?>
                            <form method="post" class="report-photo">
                                <?= csrf_field() ?>
                                <img src="<?= e((string) photo_thumb_url($rp['file'])) ?>" alt="<?= e($rp['alt_text'] !== '' ? $rp['alt_text'] : 'Listing photo') ?>" loading="lazy">
                                <input type="hidden" name="listing_id" value="<?= $rlid ?>">
                                <input type="hidden" name="file" value="<?= e($rp['file']) ?>">
                                <input type="hidden" name="report_id" value="<?= $rid ?>">
                                <button class="button small ghost" name="action" value="hide_photo">Hide photo</button>
                            </form>
                        <?php endforeach; ?>
                        <?php foreach ($reportHiddenPhotos[$rlid] as $hp): ?>
                            <form method="post" class="report-photo is-hidden">
                                <?= csrf_field() ?>
                                <span class="tag">Hidden photo</span>
                                <input type="hidden" name="id" value="<?= (int) $hp['id'] ?>">
                                <input type="hidden" name="listing_id" value="<?= $rlid ?>">
                                <input type="hidden" name="report_id" value="<?= $rid ?>">
                                <button class="button small ghost" name="action" value="unhide_photo">Show it again</button>
                            </form>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($report['status'] === 'open'): ?>
                    <form method="post" class="report-review-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $report['id'] ?>">
                        <label class="sr-only" for="report-note-<?= (int) $report['id'] ?>">Admin note</label>
                        <input id="report-note-<?= (int) $report['id'] ?>" name="admin_note" maxlength="500" list="report-notes" placeholder="Optional admin note" data-mod-note>
                        <?= render_reason_chips('report-note-' . (int) $report['id'], $noteTemplates) ?>
                        <label class="check report-tell"><input type="checkbox" name="tell_reporter" value="1" checked> Let the person who reported it know it was looked at <span class="hint">(no details about anyone else are shared)</span></label>
                        <button class="button small" name="action" value="resolve_report">Mark reviewed</button>
                        <button class="button small danger" name="action" value="dismiss_report">Dismiss</button>
                    </form>
                <?php elseif ($report['admin_note'] !== ''): ?>
                    <p class="meta">Admin note: <?= e($report['admin_note']) ?></p>
                <?php endif; ?>
                <?php // A note for the team only (the reporter and member never see it). ?>
                <form method="post" class="report-team-note">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $rid ?>">
                    <label for="team-note-<?= $rid ?>">Team note <span class="hint">only the team sees this</span></label>
                    <textarea id="team-note-<?= $rid ?>" name="team_note" rows="2" maxlength="1000"><?= e($report['team_note'] ?? '') ?></textarea>
                    <button class="button small ghost" name="action" value="report_team_note">Save note</button>
                </form>
            </div>
        </article>
    <?php endforeach; ?>
    <?php if ($isSiteAdmin): ?><p class="hint">Change the quick notes in <a href="admin?tab=settings&amp;section=moderation#report-notes-settings">Settings → Moderation</a>.</p><?php endif; ?>

<?php elseif ($tab === 'activity'): ?>
    <h2>Moderation history</h2>
    <p class="hint">Recent moderation decisions and security-related admin changes are recorded here. Entries are retained if their target account or listing is later deleted.</p>
    <?php if (!$activity): ?><div class="empty"><p>No moderation actions have been recorded yet.</p></div><?php else: ?>
        <div class="table-wrap">
            <table class="list-table">
                <thead><tr><th>When</th><th>Reviewed by</th><th>Action</th><th>Target</th><th>Note</th></tr></thead>
                <tbody>
                <?php foreach ($activity as $entry):
                    $actionLabel = admin_action_label((string) $entry['action']);
                    ?>
                    <tr>
                        <td><?= e(nice_date($entry['created_at'])) ?></td>
                        <td><?= e($entry['admin_username'] ?? ($entry['admin_id'] === null && str_starts_with((string) $entry['action'], 'discord_') ? 'Automatic (Discord)' : 'Deleted admin')) ?></td>
                        <td><?= e($actionLabel) ?></td>
                        <td><?= e($entry['target_label']) ?> <span class="meta">(<?= e($entry['target_type']) ?><?= $entry['target_id'] !== null ? ' #' . (int) $entry['target_id'] : '' ?>)</span></td>
                        <td><?= e($entry['note']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

<?php elseif ($tab === 'settings'): ?>
    <nav class="tabs settings-nav" aria-label="Settings pages">
        <?php foreach (ADMIN_SETTINGS_SECTIONS as $settingsKey => $settingsLabel): ?>
            <a href="admin?tab=settings&amp;section=<?= e($settingsKey) ?>" <?= $section === $settingsKey ? 'aria-current="page"' : '' ?>><?= e($settingsLabel) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php $settingsMatches = $settingsFind !== '' ? admin_settings_find($settingsFind) : []; ?>
    <div class="settings-find" data-settings-find>
        <form method="get" action="admin" role="search">
            <input type="hidden" name="tab" value="settings">
            <input type="hidden" name="section" value="<?= e($section) ?>">
            <label class="sr-only" for="settings-find-box">Search settings</label>
            <input id="settings-find-box" name="find" type="search" maxlength="60" autocomplete="off" value="<?= e($settingsFind) ?>"
                   placeholder="Search settings, e.g. discord or invite" aria-controls="settings-find-results" data-settings-find-input>
            <button type="submit" class="button small ghost">Find</button>
        </form>
        <ul class="settings-find-results" id="settings-find-results" <?= $settingsFind === '' ? 'hidden' : '' ?>>
            <?php foreach (ADMIN_SETTINGS_FIND as $panelId => [$panelSection, $panelName, $panelWords]): ?>
                <li data-find="<?= e(mb_strtolower($panelName . ' ' . $panelWords . ' ' . ADMIN_SETTINGS_SECTIONS[$panelSection])) ?>" <?= isset($settingsMatches[$panelId]) ? '' : 'hidden' ?>>
                    <a href="admin?tab=settings&amp;section=<?= e($panelSection) ?>#<?= e($panelId) ?>"><?= e($panelName) ?> <span class="meta"><?= e(ADMIN_SETTINGS_SECTIONS[$panelSection]) ?></span></a>
                </li>
            <?php endforeach; ?>
            <li class="hint" data-settings-find-none <?= $settingsFind !== '' && !$settingsMatches ? '' : 'hidden' ?>>No settings match that. Try another word, such as “email”, “photos” or “join”.</li>
        </ul>
    </div>

    <?php if ($section === 'general'): ?>
        <form method="post" class="admin-panel wide-panel settings-part" id="settings-general" action="admin?tab=settings&amp;section=general" enctype="multipart/form-data" data-unsaved-warn>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="settings">
            <input type="hidden" name="settings_part" value="general">
            <h2>General</h2>
            <?= $panelNotes('settings-general') ?>
            <div class="settings-block" id="branding">
                <h3>Site name and logos</h3>
                <label for="site_name">Site name</label>
                <input id="site_name" name="site_name" maxlength="100" value="<?= e(site_name()) ?>" required>
                <p class="hint">Logos can be JPEG, PNG, WebP or GIF, and are compressed on upload. Use a PNG or WebP with a see-through background so it sits on the header's colour. The dark mode and high contrast logos are optional: without one, the main logo is used (or the dark one, in dark mode).</p>
                <div class="logo-grid">
                    <?php foreach ([
                        'site_logo'          => ['Main logo', 'light mode, and anywhere without its own', 'light'],
                        'site_logo_dark'     => ['Dark mode logo', 'when members use dark mode', 'dark'],
                        'site_logo_contrast' => ['High contrast logo', 'with high contrast on, which can be white or black, so make it work on both', 'contrast'],
                    ] as $logoSetting => [$logoLabel, $logoHint, $logoLook]): ?>
                        <div class="logo-choice">
                            <label for="<?= e($logoSetting) ?>"><?= e($logoLabel) ?> <span class="hint"><?= e($logoHint) ?></span></label>
                            <?php if ($logoNow = photo_url(setting($logoSetting))): ?>
                                <img class="site-logo-preview logo-preview-<?= e($logoLook) ?>" src="<?= e($logoNow) ?>" alt="Current <?= e(mb_strtolower($logoLabel)) ?>">
                            <?php else: ?>
                                <p class="meta logo-preview-none">Not added<?= $logoSetting !== 'site_logo' ? ': uses the ' . ($logoLook === 'dark' ? 'main logo' : 'main or dark mode logo') : '' ?></p>
                            <?php endif; ?>
                            <input id="<?= e($logoSetting) ?>" name="<?= e($logoSetting) ?>" type="file" accept="image/jpeg,image/png,image/webp,image/gif">
                            <?php if ($logoNow): ?>
                                <label class="check"><input type="checkbox" name="remove_<?= e($logoSetting) ?>" value="1"> <span>Remove this logo</span></label>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <label class="check">
                    <input type="checkbox" name="logo_only" value="1" <?= setting('logo_only') === '1' ? 'checked' : '' ?>>
                    <span><strong>Show the logo only, without the site name beside it</strong><br>
                    <span class="hint">For a logo that already has the name in it. The logo is shown larger, and screen readers still hear the site name. Only applies once a logo is added.</span></span>
                </label>
            </div>

            <fieldset class="flag-settings" id="pride-flags">
                <legend>Pride flags</legend>
                <p class="hint">The thin stripes under the header and above the footer. Choose a flag for each, or “Random” to show a different one from the ticked flags on each page.</p>
                <?php $savedSet = array_filter(explode(',', (string) (setting('flag_random_set') ?? ''))); ?>
                <?php foreach (['header' => 'Under the header', 'footer' => 'Above the footer'] as $where => $label):
                    $current = (string) (setting('flag_' . $where) ?? '');
                    $current = $current === 'random' || isset(PRIDE_FLAGS[$current]) ? $current : PRIDE_FLAG_DEFAULTS[$where]; ?>
                    <label for="flag_<?= $where ?>"><?= e($label) ?></label>
                    <select id="flag_<?= $where ?>" name="flag_<?= $where ?>">
                        <option value="random" <?= $current === 'random' ? 'selected' : '' ?>>Random (from the flags ticked below)</option>
                        <?php foreach (PRIDE_FLAGS as $flagKey => [$flagName]): ?>
                            <option value="<?= e($flagKey) ?>" <?= $current === $flagKey ? 'selected' : '' ?>><?= e($flagName) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endforeach; ?>
                <p class="hint flag-set-hint">Flags to pick from for “Random” <span>(none ticked means all of them)</span></p>
                <div class="flag-grid">
                    <?php foreach (PRIDE_FLAGS as $flagKey => [$flagName, $flagCredit]): ?>
                        <label class="check flag-choice">
                            <input type="checkbox" name="flag_random_set[]" value="<?= e($flagKey) ?>" <?= in_array($flagKey, $savedSet, true) ? 'checked' : '' ?>>
                            <span class="flag-swatch flag-<?= e(str_replace('_', '-', $flagKey)) ?>" aria-hidden="true"></span>
                            <span><?= e($flagName) ?> <span class="hint"><?= e($flagCredit) ?></span></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>

            <fieldset class="option-settings" id="exit-address">
                <legend>Quick exit</legend>
                <label for="exit_url">Quick exit address <span class="hint">where the "Exit site" button and pressing Esc twice go</span></label>
                <input id="exit_url" name="exit_url" maxlength="500" value="<?= e(setting('exit_url') ?? '') ?>" placeholder="<?= e(exit_url()) ?>">
                <p class="hint">Pick an everyday site that won't draw attention, such as a weather or news page. Leave blank for BBC Weather.</p>
            </fieldset>

            <button type="submit" class="button">Save general settings</button>
        </form>
    <?php endif; ?>
    <?php if ($section === 'features'): ?>
        <form method="post" class="admin-panel wide-panel settings-part" id="settings-features" action="admin?tab=settings&amp;section=features" data-unsaved-warn>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="settings">
            <input type="hidden" name="settings_part" value="features">
            <h2>Features &amp; limits</h2>
            <?= $panelNotes('settings-features') ?>
            <fieldset class="option-settings" id="features">
                <legend>Features</legend>
                <p class="hint">Communities differ: switch off anything you'd rather not have. Nothing is deleted, and switching back on brings it back.</p>
                <?php foreach (FEATURE_SWITCHES as $feature => [$featureLabel, $featureHint]): ?>
                    <label class="check">
                        <input type="checkbox" name="feature_<?= e($feature) ?>" value="1" <?= feature_on($feature) ? 'checked' : '' ?>>
                        <span><strong><?= e($featureLabel) ?></strong><br><span class="hint"><?= e($featureHint) ?></span></span>
                    </label>
                <?php endforeach; ?>
            </fieldset>

            <fieldset class="option-settings" id="cat-seasons">
                <legend>The cat's outfits</legend>
                <p class="hint">The cat in the Booknook (and around the site) dresses up for these days. Untick any you'd rather it didn't. Where they overlap, the one higher in the list is worn. It never dresses up on the Trans Day of Remembrance (20 November).</p>
                <?php $previewSkin = bookshelf_cat_skin($admin); // in the admin's own cat's colours ?>
                <?php foreach (BOOKSHELF_CAT_SEASONS as $season => [$seasonName, $seasonWhen, $seasonOutfit]): ?>
                    <label class="check cat-season-option">
                        <input type="checkbox" name="cat_season_<?= e($season) ?>" value="1" <?= setting('cat_season_' . $season) !== '0' ? 'checked' : '' ?>>
                        <?= bookshelf_cat_outfit_preview($season, $previewSkin) ?>
                        <span><strong><?= e($seasonName) ?></strong><br><span class="hint"><?= e($seasonWhen) ?>: <?= e(bookshelf_cat_outfit_label($seasonOutfit)) ?></span></span>
                    </label>
                <?php endforeach; ?>
            </fieldset>

            <fieldset class="option-settings" id="giphy">
                <legend>GIFs</legend>
                <?php $giphySaved = trim((string) (setting('giphy_api_key') ?? '')) !== ''; ?>
                <label for="giphy_api_key">GIPHY API key <span class="hint">for GIFs in messages; free from developers.giphy.com (create an API app)</span></label>
                <input id="giphy_api_key" name="giphy_api_key" type="password" maxlength="100" autocomplete="off" placeholder="<?= $giphySaved ? 'Saved. Leave blank to keep it' : 'Paste your free GIPHY API key' ?>">
                <?php if ($giphySaved): ?><label class="check"><input type="checkbox" name="clear_giphy_key" value="1"> Remove the saved key (turns GIFs off)</label><?php endif; ?>
                <label for="gif_rating">Most a GIF can be rated</label>
                <select id="gif_rating" name="gif_rating">
                    <?php $savedRating = (string) (setting('gif_rating') ?? 'pg'); foreach (GIF_RATINGS as $rating => $ratingLabel): ?>
                        <option value="<?= e($rating) ?>" <?= $savedRating === $rating ? 'selected' : '' ?>><?= e($ratingLabel) ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="hint">Searches are made by this server, so GIPHY never sees your members' addresses, and a GIF that's sent is saved like a message photo. GIPHY's free key allows a limited number of searches an hour across the site; ask GIPHY for a production key (also free) if you run out.</p>
            </fieldset>

            <fieldset class="option-settings" id="limits">
                <legend>Limits</legend>
                <div class="limit-grid">
                    <?php foreach (TUNABLE_LIMITS as $limitKey => [$limitLabel, $limitHint, , $limitMin, $limitMax]): ?>
                        <div>
                            <label for="limit_<?= e($limitKey) ?>"><?= e($limitLabel) ?></label>
                            <input id="limit_<?= e($limitKey) ?>" name="limit_<?= e($limitKey) ?>" type="number" inputmode="numeric" min="<?= $limitMin ?>" max="<?= $limitMax ?>" value="<?= site_limit($limitKey) ?>">
                            <?php if ($limitHint !== ''): ?><p class="hint"><?= e($limitHint) ?></p><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </fieldset>

            <fieldset class="option-settings" id="site-extras">
                <legend>Wanted, demo and archiving</legend>
                <label class="check">
                    <input type="checkbox" name="wanted_enabled" value="1" <?= wanted_enabled() ? 'checked' : '' ?>>
                    <span><strong>Wanted section</strong><br>
                    <span class="hint">Lets members post what they're looking for and get offers and match alerts. Off by default. Switching it off hides the Wanted menu and pages and stops alerts. Existing wanted posts are kept and come back if you switch it on again.</span></span>
                </label>
                <label class="check">
                    <input type="checkbox" name="demo_enabled" value="1" <?= setting('demo_enabled') === '1' ? 'checked' : '' ?>>
                    <span><strong>Enable the demo</strong><br>
                    <span class="hint">Lets visitors look around the real site as an example member, with made-up listings in every category, messages, an offer and a meet-up. It uses separate example data, so no real members or listings ever appear, and it's look-only: nothing can be changed, and everything resets when they exit. Off by default.</span></span>
                </label>
                <label for="auto_archive_days">Archive old conversations automatically <span class="hint">days after the last message, for items that are sold or removed. 0 means never</span></label>
                <input id="auto_archive_days" name="auto_archive_days" type="number" min="0" max="3650" step="1" inputmode="numeric" value="<?= auto_archive_days() ?>">
                <p class="hint">Archived conversations leave members' inboxes but aren't deleted. Members can still open them under Messages → Archived, and a new message brings them back. Members can also archive conversations themselves at any time.</p>
            </fieldset>

            <button type="submit" class="button">Save features and limits</button>
        </form>
    <?php endif; ?>
    <?php if ($section === 'joining'): ?>
        <form method="post" class="admin-panel wide-panel settings-part" id="settings-joining" action="admin?tab=settings&amp;section=joining" data-unsaved-warn>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="settings">
            <input type="hidden" name="settings_part" value="joining">
            <h2>Joining &amp; privacy</h2>
            <?= $panelNotes('settings-joining') ?>
            <fieldset class="option-settings" id="privacy-joining">
                <legend>Privacy and joining</legend>
                <label class="check">
                    <input type="checkbox" name="default_show_last_seen" value="1" <?= default_show_last_seen() ? 'checked' : '' ?>>
                    <span><strong>New members start with “show my last seen time” on</strong><br>
                    <span class="hint">It also lets people see when they're typing and roughly how quickly they reply. Untick to have new members start private; they can still switch it on. Existing members keep their choice.</span></span>
                </label>
                <label for="signup_mode">Who can join</label>
                <select id="signup_mode" name="signup_mode">
                    <option value="open" <?= signup_mode() === 'open' ? 'selected' : '' ?>>Anyone can sign up</option>
                    <option value="invite" <?= signup_mode() === 'invite' ? 'selected' : '' ?>>Invite only (needs an invite code, made below)</option>
                    <option value="closed" <?= signup_mode() === 'closed' ? 'selected' : '' ?>>Closed: nobody new can join</option>
                </select>
                <label class="check">
                    <input type="checkbox" name="site_paused" value="1" <?= site_paused() ? 'checked' : '' ?>>
                    <span><strong>Pause the site</strong><br>
                    <span class="hint">Everything stays readable, but no new listings, messages or sign-ups (admins aren't affected). Useful during a spam wave or while moving hosts.</span></span>
                </label>
                <label for="site_pause_message">Message while paused <span class="hint">shown at the top of every page</span></label>
                <input id="site_pause_message" name="site_pause_message" maxlength="300" value="<?= e((string) (setting('site_pause_message') ?? '')) ?>" placeholder="<?= e(site_pause_message()) ?>">
            </fieldset>

            <fieldset class="option-settings" id="member-access">
                <legend>Who can see the site, and new members</legend>
                <label class="check">
                    <input type="checkbox" name="members_only" value="1" <?= members_only() ? 'checked' : '' ?>>
                    <span><strong>Members only</strong><br>
                    <span class="hint">Only logged-in members can browse, see listings, and see events &amp; places. Visitors can still read the house rules, log in and join.</span></span>
                </label>
                <label class="check">
                    <input type="checkbox" name="public_meetups" value="1" <?= public_meetups_enabled() ? 'checked' : '' ?>>
                    <span><strong>Show events &amp; places to visitors</strong><br>
                    <span class="hint">Turn this off to hide meetup pages and details from visitors. Approved members can still see them and use them on listings.</span></span>
                </label>
                <label class="check">
                    <input type="checkbox" name="require_member_approval" value="1" <?= member_approval_on() ? 'checked' : '' ?>>
                    <span><strong>Approve new members before they can take part</strong><br>
                    <span class="hint">New sign-ups wait in the Review tab. Until you approve them they can log in but can't browse a members-only site, list things or send messages. Existing members aren't affected.</span></span>
                </label>
                <label for="join_question">Question for new members <span class="hint">shown on the join form when member approval is on; answering is optional</span></label>
                <input id="join_question" name="join_question" maxlength="300" value="<?= e(setting('join_question') ?? '') ?>" placeholder="<?= e(join_question()) ?>">

                <label for="area_suggestions">Suggested areas <span class="hint">one per line, e.g. towns or neighbourhoods near you; offered as people type in area boxes</span></label>
                <textarea id="area_suggestions" name="area_suggestions" rows="4" placeholder="e.g. Gloucester&#10;Cheltenham&#10;Stroud"><?= e(setting('area_suggestions') ?? '') ?></textarea>
                <p class="hint">Areas members have chosen to show on their profiles or listings, used by at least <?= AREA_SUGGESTION_MIN_MEMBERS ?> different members are suggested too, so a suggestion never points to just one person.</p>
            </fieldset>

            <fieldset class="option-settings" id="badges">
                <legend>Badges</legend>
                <p class="hint">Untick a badge to stop showing it anywhere. Event host and Welcomer are given by hand in the Members tab.</p>
                <div class="flag-grid">
                    <?php $offBadges = site_disabled_badges(); foreach (PROFILE_BADGES as $badgeKey => [$badgeIcon, $badgeTone]): ?>
                        <label class="check badge-choice">
                            <input type="checkbox" name="badges_on[]" value="<?= e($badgeKey) ?>" <?= in_array($badgeKey, $offBadges, true) ? '' : 'checked' ?>>
                            <span class="pbadge pbadge-<?= e($badgeTone) ?>" aria-hidden="true"><span class="pbadge-icon"><?= $badgeIcon ?></span></span>
                            <span><?= e(PROFILE_BADGE_NAMES[$badgeKey]) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>

            <button type="submit" class="button">Save joining and privacy</button>
        </form>

        <section class="admin-panel" id="prelaunch">
            <h2>Launch countdown</h2>
            <?= $panelNotes('prelaunch') ?>
            <p class="hint">Until the site opens, visitors see a countdown. They can pre-register (create their account now), or just ask to be told by email or Discord message. People who pre-register can set up their account but wait for launch; members who joined before the countdown, and the team, can use the site. It opens by itself at the time below, then everyone is told, once.</p>
            <form method="post" action="admin?tab=settings&amp;section=joining" data-unsaved-warn>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_prelaunch">
                <label class="check">
                    <input type="checkbox" name="prelaunch_enabled" value="1" <?= prelaunch_on() ? 'checked' : '' ?>>
                    <span><strong>Show the countdown until launch</strong><br>
                    <span class="hint">Leave this on after launch, until everyone has been told. To open early, change the time rather than unticking this.</span></span>
                </label>
                <label class="check">
                    <input type="checkbox" name="prelaunch_register" value="1" <?= option_setting('prelaunch_register') !== '0' ? 'checked' : '' ?>>
                    <span><strong>Let people pre-register</strong><br>
                    <span class="hint">They create their account before launch. Your <em>Who can join</em> and approval settings above still apply, so you can approve people ahead of the day.</span></span>
                </label>
                <label for="launch_at">Opens on <span class="hint">site time (<?= e(site_tz()->getName()) ?>)</span></label>
                <input id="launch_at" name="launch_at" type="datetime-local" value="<?= e(date('Y-m-d\TH:i', prelaunch_time())) ?>" required>
                <button type="submit" class="button">Save the countdown</button>
            </form>
            <?php $launchList = prelaunch_stats(); ?>
            <p><strong><?= $launchList['members'] ?></strong> pre-registered. <strong><?= $launchList['email'] ?></strong> by email and <strong><?= $launchList['discord'] ?></strong> by Discord on the list<?= $launchList['unconfirmed'] ? ', and ' . $launchList['unconfirmed'] . ' not confirmed yet' : '' ?>.<?= $launchList['told'] ? ' Told so far: ' . $launchList['told'] . ' (' . $launchList['to_tell'] . ' to go).' : '' ?><?php if (prelaunch_waiting()): ?> <a href="launch">See the page</a><?php endif; ?></p>
            <ul class="hint">
                <li>Email: <?= mail_enabled() ? 'ready.' : '<strong>not set up</strong>, so the page can\'t offer it. <a href="admin?tab=email">Set up email</a>' ?></li>
                <li>Discord: <?= prelaunch_discord_ready() ? 'ready. The bot must be in your server, and people need to join it.' : '<strong>not set up</strong>, so the page can\'t offer it. It needs the application ID, client secret and bot token in <a href="admin?tab=settings&amp;section=connections#discord-verification">Discord verification</a> (which doesn\'t have to be switched on), and this address in the application\'s Redirects:' ?><?php if (!prelaunch_discord_ready()): ?> <code><?= e(discord_redirect_uri()) ?></code><?php endif; ?></li>
                <li>Cron: <?= cron_running() ? 'running.' : '<strong>not running</strong>. The site still opens on time, but the launch messages need cron. <a href="admin?tab=settings&amp;section=maintenance#cron">Set up cron</a>' ?></li>
                <?php if (signup_mode() !== 'open' || site_paused()): ?><li><strong>Joining isn't open to everyone</strong> (<em><?= site_paused() ? 'Pause the site' : 'Who can join' ?></em>, above), so not everyone can pre-register, or sign up on launch day.</li><?php endif; ?>
            </ul>
        </section>

        <section class="admin-panel" id="invites">
            <h2>Invite codes</h2>
            <?= $panelNotes('invites') ?>
            <p class="hint">For invite-only joining (<em>Who can join</em> above). Each code works the number of times you choose, until it expires. Codes are easy to read out: no 0/O or 1/I.</p>
            <form method="post" class="invite-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_invite">
                <label for="invite_uses">Uses</label>
                <input id="invite_uses" name="uses" type="number" min="1" max="1000" value="1">
                <label for="invite_days">Expires after (days, 0 = never)</label>
                <input id="invite_days" name="days" type="number" min="0" max="365" value="14">
                <label for="invite_note">Note <span class="hint">only the team sees this, e.g. who it's for</span></label>
                <input id="invite_note" name="note" maxlength="100">
                <button type="submit" class="button small">Make an invite code</button>
            </form>
            <?php $invites = db()->query('SELECT i.*, u.username AS made_by FROM invite_codes i LEFT JOIN users u ON u.id = i.created_by ORDER BY i.created_at DESC LIMIT 50')->fetchAll(); ?>
            <?php if ($invites): ?>
                <div class="table-wrap">
                    <table class="list-table">
                        <thead><tr><th>Code</th><th>Uses left</th><th>Expires</th><th>Note</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($invites as $invite): $expired = $invite['expires_at'] !== null && strtotime($invite['expires_at'] . ' UTC') < time(); ?>
                            <tr class="<?= $expired || !(int) $invite['uses_left'] ? 'is-done' : '' ?>">
                                <td><code><?= e($invite['code']) ?></code></td>
                                <td><?= (int) $invite['uses_left'] ?></td>
                                <td><?= $invite['expires_at'] ? e(($expired ? 'expired ' : '') . date('j M Y', strtotime($invite['expires_at'] . ' UTC'))) : 'never' ?></td>
                                <td><?= e($invite['note']) ?><?= $invite['made_by'] ? ' <span class="meta">by ' . e($invite['made_by']) . '</span>' : '' ?></td>
                                <td><?= $button('revoke_invite', ['code' => $invite['code']], 'Cancel', 'ghost') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php if ($section === 'moderation'): ?>
        <form method="post" class="admin-panel wide-panel settings-part" id="settings-moderation" action="admin?tab=settings&amp;section=moderation" data-unsaved-warn>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="settings">
            <input type="hidden" name="settings_part" value="moderation">
            <h2>Moderation</h2>
            <?= $panelNotes('settings-moderation') ?>
            <fieldset class="option-settings" id="moderator-permissions">
                <legend>What moderators can do</legend>
                <p class="hint">Admins can always do everything. Suspending, admin rights, settings and badges given by hand stay with admins.</p>
                <?php foreach (MODERATOR_PERMISSIONS as $permission => [$permissionLabel, $permissionDefault]):
                    $permissionSaved = setting('mod_perm_' . $permission);
                    $permissionOn = $permissionSaved === null || $permissionSaved === '' ? $permissionDefault : $permissionSaved === '1'; ?>
                    <label class="check"><input type="checkbox" name="mod_perm_<?= e($permission) ?>" value="1" <?= $permissionOn ? 'checked' : '' ?>> <?= e($permissionLabel) ?></label>
                <?php endforeach; ?>
            </fieldset>
            <fieldset class="option-settings" id="listing-review">
                <legend>Listings</legend>
                <label class="check">
                    <input type="checkbox" name="require_approval" value="1" <?= setting('require_approval') === '1' ? 'checked' : '' ?>>
                    <span><strong>Review new listings before they go live</strong><br>
                    <span class="hint">New listings, and changes to live ones, wait in the Review tab until an admin or moderator approves them. Listers get a message when you approve or reject. Admins' own listings go live straight away.</span></span>
                </label>
            </fieldset>

            <button type="submit" class="button">Save moderation settings</button>
        </form>

        <form method="post" class="admin-panel" id="word-lists" action="admin?tab=settings&amp;section=moderation" data-unsaved-warn>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_word_lists">
            <h2>Word lists</h2>
            <?= $panelNotes('word-lists') ?>
            <p class="hint">Checked whenever a listing, bundle or wanted post is saved, as whole words, ignoring capitals. One word or phrase per line.</p>
            <?php $wordTest = $_SESSION['word_test'] ?? null; unset($_SESSION['word_test']); ?>
            <?php if ($wordTest): ?><p class="flash flash-info" role="status">These lists are as you left them for the test, and <strong>aren't saved yet</strong>.</p><?php endif; ?>
            <label for="banned_terms">Words that stop it being saved <span class="hint">the member is asked to reword it</span></label>
            <textarea id="banned_terms" name="banned_terms" rows="8"><?= e($wordTest ? $wordTest['banned_raw'] : implode("\n", banned_terms())) ?></textarea>
            <p class="hint"><?= setting('banned_terms') === null ? 'This is the built-in list (hormones, prescription medication, needles and sharps).' : 'You\'ve changed this from the built-in list.' ?></p>
            <label for="review_terms">Words that send it for review first <span class="hint">it waits in the Review tab, even when review is off</span></label>
            <textarea id="review_terms" name="review_terms" rows="5" placeholder="e.g. a brand name that's often counterfeit"><?= e($wordTest ? $wordTest['review_raw'] : implode("\n", review_terms())) ?></textarea>
            <p class="hint">Admins' own listings aren't held back.</p>
            <div class="word-test" id="word-test">
                <label for="word_test_text">Try it out <span class="hint">paste a listing title or description to see which words would catch it, using the lists above as they are now, before saving</span></label>
                <textarea id="word_test_text" name="word_test_text" rows="3" maxlength="5000" placeholder="e.g. Spirograph set, unused, plus a sharps-free craft kit"><?= e($wordTest['text'] ?? '') ?></textarea>
                <button type="submit" class="button small ghost" name="test_words" value="1" formnovalidate>Test these lists</button>
                <?php if ($wordTest): $wr = $wordTest['result']; ?>
                    <div class="word-test-result" role="status">
                        <?php if ($wordTest['text'] === ''): ?>
                            <p>Type or paste some text to test.</p>
                        <?php elseif (!$wr['banned'] && !$wr['review']): ?>
                            <p class="flash flash-success">Nothing would stop this or send it for review.</p>
                        <?php endif; ?>
                        <?php if ($wr['banned']): ?>
                            <p class="flash flash-error"><strong>Stopped:</strong> it couldn't be saved, because of <?= e(implode(', ', array_map(static fn (string $t): string => '“' . $t . '”', $wr['banned']))) ?>.</p>
                        <?php endif; ?>
                        <?php if ($wr['review']): ?>
                            <p class="flash flash-info"><strong>Sent for review</strong>, because of <?= e(implode(', ', array_map(static fn (string $t): string => '“' . $t . '”', $wr['review']))) ?>.</p>
                        <?php endif; ?>
                        <?php if ($wr['partial']): ?>
                            <p class="hint">Not caught, because they're only part of a longer word here: <?= e(implode(', ', array_map(static fn (string $t): string => '“' . $t . '”', $wr['partial']))) ?>. Words are matched whole, so “spiro” doesn't catch “spirograph”. Add the longer word to a list if it should be caught.</p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
            <button type="submit" class="button">Save word lists</button>
            <?php if (setting('banned_terms') !== null): ?>
                <label class="check"><input type="checkbox" name="reset_banned" value="1"> Put the blocked words back to the built-in list when saving</label>
            <?php endif; ?>
        </form>

        <form method="post" class="admin-panel" id="report-notes-settings" action="admin?tab=settings&amp;section=moderation" data-unsaved-warn>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_report_notes">
            <h2>Quick notes for reports</h2>
            <?= $panelNotes('report-notes-settings') ?>
            <p class="hint">Offered as buttons beside the admin note when the team closes a report, so common outcomes take one click. One per line, up to <?= REPORT_NOTE_TEMPLATES_MAX ?>. The person who reported it never sees the note.</p>
            <label for="report_note_templates">Quick notes</label>
            <textarea id="report_note_templates" name="report_note_templates" rows="8" maxlength="5000"><?= e(implode("\n", report_note_templates())) ?></textarea>
            <button type="submit" class="button">Save quick notes</button>
            <?php if (setting('report_note_templates') !== null): ?>
                <label class="check"><input type="checkbox" name="reset_report_notes" value="1"> Put back the built-in notes when saving</label>
            <?php endif; ?>
        </form>

        <form method="post" class="admin-panel" id="trusted-links" action="admin?tab=settings&amp;section=moderation" data-unsaved-warn>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_trusted_links">
            <h2>Trusted websites</h2>
            <?= $panelNotes('trusted-links') ?>
            <p class="hint">Links to other websites show a “You're leaving” warning first. Links to these open straight away. One per line; up to <?= TRUSTED_LINKS_MAX ?>.</p>
            <label for="trusted_links">Websites to trust</label>
            <textarea id="trusted_links" name="trusted_links" rows="6" spellcheck="false" placeholder="nhs.uk&#10;*.gov.uk&#10;example.org/help/" aria-describedby="trusted-links-help"><?= e(implode("\n", trusted_link_patterns())) ?></textarea>
            <ul class="hint" id="trusted-links-help">
                <li>The project's own GitHub pages (<code>github.com/michellefindlay/euphoriaexchange</code>, linked from the footer) are on the list to start with; take them off if you'd rather they weren't.</li>
                <li><code>example.org</code>: that website (and www.example.org), any page</li>
                <li><code>*.example.org</code>: example.org and all its subdomains, such as shop.example.org</li>
                <li><code>example.org/help/</code>: only pages that start with /help/; <code>*</code> in a path matches anything, such as <code>example.org/*.pdf</code></li>
                <li>Entries anyone could register under, such as <code>*</code>, <code>*.com</code> or <code>*.co.uk</code>, aren't allowed. Members' messages can contain links too, so only trust websites you're sure of.</li>
            </ul>
            <button type="submit" class="button">Save trusted websites</button>
        </form>
    <?php endif; ?>
    <?php if ($section === 'categories'): ?>
        <form method="post" class="admin-panel wide-panel settings-part" id="settings-categories" action="admin?tab=settings&amp;section=categories" data-unsaved-warn>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="settings">
            <input type="hidden" name="settings_part" value="categories">
            <h2>Categories</h2>
            <?= $panelNotes('settings-categories') ?>
            <fieldset class="category-toggles" id="categories">
                <legend>Categories and subcategories</legend>
                <p class="hint">Untick a category or subcategory to hide it from browsing, the list-something form and the house rules page. Existing listings are kept, not deleted, and come back if you tick it again.</p>
                <?php $disabled = disabled_categories(); ?>
                <?php $disabledSubcategories = disabled_subcategories(); ?>
                <div class="category-grid">
                    <?php foreach (categories() as $slug => $c): ?>
                        <div class="category-group">
                            <label class="check">
                                <input type="checkbox" name="categories[]" value="<?= e($slug) ?>" <?= in_array($slug, $disabled, true) ? '' : 'checked' ?>>
                                <strong><?= e($c['name']) ?></strong>
                            </label>
                            <div class="subcategory-toggles">
                                <?php foreach ($c['subs'] as $subSlug => $sub): $key = "$slug/$subSlug"; ?>
                                    <label class="check">
                                        <input type="checkbox" name="subcategories[]" value="<?= e($key) ?>" <?= in_array($key, $disabledSubcategories, true) ? '' : 'checked' ?>>
                                        <span><?= e($sub['name']) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </fieldset>

            <button type="submit" class="button">Save categories</button>
        </form>
    <?php endif; ?>
    <?php if ($section === 'connections'): ?>
        <?php
        $chatOn = chat_targets();
        $discordSaved = discord_settings();
        $connections = [
            ['community-chat', 'Community chat', $chatOn ? 'on' : 'off', $chatOn ? 'Posting to ' . implode(' and ', array_map(static fn (string $t): string => CHAT_TARGET_NAMES[$t], array_keys($chatOn))) : 'Not posting anywhere'],
            ['discord-verification', 'Discord verification', discord_verify_ready() ? 'on' : ($discordSaved['enabled'] ? 'half' : 'off'),
                discord_verify_ready() ? (discord_recheck_ready() ? 'With daily role re-checks' : 'Without daily re-checks (no bot token)') : ($discordSaved['enabled'] ? 'Switched on, but not finished setting up' : 'Members can\'t verify with Discord')],
            ['wallet-passes', 'Apple Wallet', wallet_apple_ready() ? 'on' : 'off', wallet_apple_ready() ? 'Members can add their QR card' : 'Not set up'],
            ['wallet-passes', 'Google Wallet', wallet_google_ready() ? 'on' : 'off', wallet_google_ready() ? 'Members can add their QR card' : 'Not set up'],
        ];
        ?>
        <section class="admin-panel wide-panel" id="connections-summary">
            <h2>What's connected</h2>
            <ul class="connection-list">
                <?php foreach ($connections as [$connectionPanel, $connectionName, $connectionState, $connectionNote]): ?>
                    <li>
                        <a href="#<?= e($connectionPanel) ?>"><?= e($connectionName) ?></a>
                        <span class="tag connection-<?= e($connectionState) ?>"><?= $connectionState === 'on' ? 'On' : ($connectionState === 'half' ? 'Not finished' : 'Off') ?></span>
                        <span class="hint"><?= e($connectionNote) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>

        <?php
        $chatTargets = chat_targets();
        $chatDiscordSaved = (setting('chat_discord_webhook') ?? '') !== '';
        $chatTokenSaved = (setting('chat_matrix_token') ?? '') !== '';
        $chatSkipped = chat_skipped_categories();
        ?>
        <form method="post" class="admin-panel wide-panel" id="community-chat" action="admin?tab=settings&amp;section=connections" data-unsaved-warn>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_chat">
            <h2>Community chat <span class="tag"><?= $chatTargets ? 'Posting to ' . e(implode(' and ', array_map(static fn (string $t): string => CHAT_TARGET_NAMES[$t], array_keys($chatTargets)))) : 'Off' ?></span></h2>
            <?= $panelNotes('community-chat') ?>
            <p class="hint">Post new listings and events to a Discord channel or Matrix room your group already uses, so people there see what's new. Each post is a card with the title, price or type, category, size, condition and brand, and a link. It never includes who listed it or their area, and only includes a photo if you tick <em>Include the cover photo</em>. Anyone in that channel sees the posts<?= members_only() ? ', but the links only open for signed-in members, because the site is members-only' : '' ?>.</p>

            <fieldset>
                <legend>What to post</legend>
                <label class="check"><input type="checkbox" name="chat_post_listings" value="1" <?= setting('chat_post_listings') === '1' ? 'checked' : '' ?>>
                    <span><strong>New listings</strong><br><span class="hint">When a listing first goes live (after review, if review is on). Listings already live aren't posted. In Discord, the post is then marked reserved or gone, or deleted if the listing is taken down.</span></span></label>
                <label class="check"><input type="checkbox" name="chat_post_events" value="1" <?= setting('chat_post_events') === '1' ? 'checked' : '' ?>>
                    <span><strong>New events and places</strong><br><span class="hint">When you add one in Events &amp; places.<?= !public_meetups_enabled() ? ' Events are currently hidden from visitors on the site; posting shares their details with the channel.' : '' ?></span></span></label>
                <label class="check"><input type="checkbox" name="chat_post_photos" value="1" <?= setting('chat_post_photos') === '1' ? 'checked' : '' ?>>
                    <span><strong>Include the cover photo</strong> with new listings<br><span class="hint">The listing's first photo, made smaller and without its hidden details (such as where it was taken), is uploaded to Discord or Matrix with the post. Discord posts lose it when the listing goes; in Matrix it stays.<?= members_only() ? ' The site is members-only, so this shows the photo to everyone in the channel, including people who aren\'t members here.' : '' ?></span></span></label>
            </fieldset>

            <fieldset>
                <legend>Never post listings from these categories</legend>
                <p class="hint">For example, ones members might not want announced somewhere more public.</p>
                <?php foreach (categories() as $slug => $category): ?>
                    <label class="check"><input type="checkbox" name="chat_skip_categories[]" value="<?= e($slug) ?>" <?= in_array($slug, $chatSkipped, true) ? 'checked' : '' ?>> <?= e($category['name']) ?></label>
                <?php endforeach; ?>
            </fieldset>

            <h3>Discord</h3>
            <label for="chat_discord_webhook">Webhook address <span class="hint">in Discord: Channel settings → Integrations → Webhooks → New webhook → Copy webhook URL</span></label>
            <input id="chat_discord_webhook" name="chat_discord_webhook" type="password" maxlength="500" autocomplete="off"
                   placeholder="<?= $chatDiscordSaved ? 'Saved. Leave blank to keep it' : 'https://discord.com/api/webhooks/…' ?>">
            <?php if ($chatDiscordSaved): ?>
                <label class="check"><input type="checkbox" name="clear_discord" value="1"> Stop posting to Discord (remove the saved webhook)</label>
            <?php endif; ?>
            <p class="hint">Anyone with this address can post to the channel, so it's kept like a password and not shown again.</p>
            <p class="chat-test-row">
                <button type="submit" form="chat-test-form" name="target" value="discord" class="button small ghost"<?= isset($chatTargets['discord']) ? '' : ' disabled aria-describedby="chat-test-discord-note"' ?>>Send test message to Discord</button>
                <?php if (!isset($chatTargets['discord'])): ?><span class="hint" id="chat-test-discord-note">Save a webhook address first.</span><?php endif; ?>
            </p>

            <h3>Matrix</h3>
            <div class="charity-row">
                <div>
                    <label for="chat_matrix_homeserver">Server <span class="hint">the bot account's homeserver</span></label>
                    <input id="chat_matrix_homeserver" name="chat_matrix_homeserver" maxlength="300" value="<?= e(setting('chat_matrix_homeserver') ?? '') ?>" placeholder="https://matrix.org">
                </div>
                <div>
                    <label for="chat_matrix_room">Room ID <span class="hint">Room settings → Advanced</span></label>
                    <input id="chat_matrix_room" name="chat_matrix_room" maxlength="300" value="<?= e(setting('chat_matrix_room') ?? '') ?>" placeholder="!AbCdEf123:matrix.org">
                </div>
            </div>
            <label for="chat_matrix_token">Access token <span class="hint">from a separate bot account that has joined the room</span></label>
            <input id="chat_matrix_token" name="chat_matrix_token" type="password" maxlength="500" autocomplete="off"
                   placeholder="<?= $chatTokenSaved ? 'Saved. Leave blank to keep it' : '' ?>">
            <?php if ($chatTokenSaved): ?>
                <label class="check"><input type="checkbox" name="clear_matrix_token" value="1"> Stop posting to Matrix (remove the saved token)</label>
            <?php endif; ?>
            <p class="hint">Use an account made just for this, never your own: the token can do anything that account can. It's not shown again after saving.</p>
            <p class="chat-test-row">
                <button type="submit" form="chat-test-form" name="target" value="matrix" class="button small ghost"<?= isset($chatTargets['matrix']) ? '' : ' disabled aria-describedby="chat-test-matrix-note"' ?>>Send test message to Matrix</button>
                <?php if (!isset($chatTargets['matrix'])): ?><span class="hint" id="chat-test-matrix-note">Save the server, room ID and access token first.</span><?php endif; ?>
            </p>

            <p class="hint">Posts go out with emails and push alerts<?= cron_running() ? ' in the background, and failed ones are retried (Settings → Maintenance)' : '; set up cron (Settings → Maintenance) so failed posts are retried' ?>.</p>
            <?= $reauthField('reauth-chat') ?>
            <button type="submit" class="button">Save community chat settings</button>
        </form>
        <?php // The test message buttons above (one for each chat) send this form. ?>
        <form method="post" id="chat-test-form" action="admin?tab=settings&amp;section=connections" hidden>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="test_chat">
        </form>

        <?php
        $discord = discord_settings();
        $discordStats = discord_stats();
        $discordError = explode('|', setting('discord_last_error') ?? '', 2);
        ?>
        <form method="post" class="admin-panel wide-panel" id="discord-verification" action="admin?tab=settings&amp;section=connections" data-unsaved-warn>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_discord">
            <h2>Discord verification <span class="tag"><?= discord_verify_ready() ? 'On' : 'Off' ?></span></h2>
            <?= $panelNotes('discord-verification') ?>
            <p class="hint">New members waiting for approval can sign in with Discord once. If they have one of the roles below in your Discord server, they're approved straight away; otherwise they wait for you as usual. The site keeps only their Discord username and ID (shown to admins only), and cancels Discord's login token straight after the check.</p>
            <?php if (!member_approval_on()): ?>
                <p class="flash flash-info">Member approval is switched off (Settings → Joining &amp; privacy), so new members are approved anyway. Turn it on for Discord verification to make a difference.</p>
            <?php endif; ?>
            <?php if (discord_verify_ready()): ?>
                <div class="stats">
                    <div><strong><?= $discordStats['linked'] ?></strong> linked</div>
                    <div><strong><?= $discordStats['with_role'] ?></strong> with the role</div>
                    <div><strong><?= $discordStats['approved_by_discord'] ?></strong> approved by their role</div>
                </div>
            <?php endif; ?>

            <label class="check"><input type="checkbox" name="discord_verify_enabled" value="1" <?= $discord['enabled'] ? 'checked' : '' ?>>
                <span><strong>Let members verify with Discord</strong></span></label>

            <h3>1. Your Discord application</h3>
            <p class="hint">At <strong>discord.com/developers/applications</strong>, make a new application. Under <strong>OAuth2</strong>, add this redirect exactly:</p>
            <pre class="cron-line"><code><?= e(discord_redirect_uri()) ?></code></pre>
            <p class="hint">If that address is wrong, set the site address in the E-mail tab first.</p>
            <div class="charity-row">
                <div>
                    <label for="discord_client_id">Application (client) ID</label>
                    <input id="discord_client_id" name="discord_client_id" maxlength="40" inputmode="numeric" value="<?= e($discord['client_id']) ?>">
                </div>
                <div>
                    <label for="discord_client_secret">Client secret <span class="hint">OAuth2 → Reset Secret</span></label>
                    <input id="discord_client_secret" name="discord_client_secret" type="password" maxlength="500" autocomplete="off"
                           placeholder="<?= $discord['client_secret'] !== '' ? 'Saved. Leave blank to keep it' : '' ?>">
                    <?php if ($discord['client_secret'] !== ''): ?><label class="check"><input type="checkbox" name="clear_discord_secret" value="1"> Remove the saved secret</label><?php endif; ?>
                </div>
            </div>

            <h3>2. Your server and roles</h3>
            <p class="hint">In Discord, turn on Developer Mode (User Settings → Advanced), then right-click your server or a role to copy its ID.</p>
            <div class="charity-row">
                <div>
                    <label for="discord_guild_id">Server ID</label>
                    <input id="discord_guild_id" name="discord_guild_id" maxlength="40" inputmode="numeric" value="<?= e($discord['guild_id']) ?>">
                </div>
                <div>
                    <label for="discord_role_ids">Role IDs <span class="hint">any one of these is enough; separate with commas</span></label>
                    <input id="discord_role_ids" name="discord_role_ids" maxlength="1000" value="<?= e(implode(', ', $discord['role_ids'])) ?>">
                </div>
            </div>
            <label for="discord_role_hint">What members should know <span class="hint">shown on the waiting page, e.g. how to get the role</span></label>
            <input id="discord_role_hint" name="discord_role_hint" maxlength="300" value="<?= e($discord['hint']) ?>" placeholder="e.g. You'll need the Verified role, which our Discord mods give after a quick chat.">
            <label for="discord_invite_url">Invite link to your server <span class="hint">optional</span></label>
            <input id="discord_invite_url" name="discord_invite_url" maxlength="300" value="<?= e($discord['invite']) ?>" placeholder="https://discord.gg/…">

            <h3>3. Daily re-checks <span class="hint">recommended</span></h3>
            <p class="hint">With a bot token, each linked member's roles are checked once a day by cron. Anyone approved because of their role who no longer has it (or has left the server) goes back to waiting for approval, and you and they are told. Members you approved yourself are never sent back. In the Developer Portal, under <strong>Bot</strong>, copy the token, then add the bot to your server (OAuth2 → URL Generator → scope "bot", no permissions needed).</p>
            <p class="hint">The bot also sends verified members their notifications (new messages, offers, meet-ups) as <strong>Discord direct messages</strong>, without any message text. Members can switch this off in Account → Notifications, and you can switch it off for everyone under Settings → Features &amp; limits. A member only gets them if they allow direct messages from your server in Discord.</p>
            <label for="discord_bot_token">Bot token</label>
            <input id="discord_bot_token" name="discord_bot_token" type="password" maxlength="500" autocomplete="off"
                   placeholder="<?= $discord['bot_token'] !== '' ? 'Saved. Leave blank to keep it' : 'Without one, roles are only checked when a member verifies' ?>">
            <?php if ($discord['bot_token'] !== ''): ?><label class="check"><input type="checkbox" name="clear_discord_bot" value="1"> Remove the saved bot token (stop daily re-checks)</label><?php endif; ?>
            <p class="hint">The client secret and bot token are kept like passwords and not shown again.<?= !cron_running() && $discord['bot_token'] !== '' ? ' Cron isn\'t running, so daily re-checks won\'t happen until it is (Settings → Maintenance).' : '' ?></p>
            <?php if (($discordError[1] ?? '') !== ''): ?>
                <p class="flash flash-error">The last re-check failed (<?= e(nice_date($discordError[0])) ?>): <?= e($discordError[1]) ?>. Check the bot token, and that the bot is in the server. Nobody was sent back because of it.</p>
            <?php endif; ?>

            <?= $reauthField('reauth-discord') ?>
            <button type="submit" class="button">Save Discord settings</button>
        </form>
        <?php if (discord_recheck_ready()): ?>
            <form method="post" class="admin-panel wide-panel" action="admin?tab=settings&amp;section=connections">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="discord_recheck_now">
                <strong>Check everyone's roles now</strong>
                <p class="hint">Useful after changing the roles above. Up to <?= DISCORD_RECHECK_BATCH ?> members are checked straight away, and cron does the rest.</p>
                <button class="button small">Check roles now</button>
            </form>
        <?php endif; ?>

        <?php $apple = wallet_apple_settings(); $google = wallet_google_settings(); ?>
        <form method="post" class="admin-panel wide-panel" id="wallet-passes" action="admin?tab=settings&amp;section=connections" enctype="multipart/form-data" data-unsaved-warn>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_wallet">
            <h2>Wallet passes <span class="tag">Apple <?= wallet_apple_ready() ? 'on' : 'off' ?></span> <span class="tag">Google <?= wallet_google_ready() ? 'on' : 'off' ?></span></h2>
            <?= $panelNotes('wallet-passes') ?>
            <p class="hint">Members can keep their profile QR code as a card in Apple Wallet or Google Wallet, to show at swaps. The card shows the site's name, their display name, when they joined and the QR code; nothing else. The buttons appear under <strong>QR code</strong> on members' own profiles once a wallet is set up here. Each needs this site's own account with Apple or Google.</p>
            <?php if (!function_exists('openssl_pkcs7_sign') || !class_exists('ZipArchive')): ?>
                <p class="flash flash-info">Apple Wallet needs PHP's OpenSSL and ZIP extensions, and this server is missing <?= !function_exists('openssl_pkcs7_sign') ? 'OpenSSL' : 'ZIP' ?>.</p>
            <?php endif; ?>

            <h3>Apple Wallet</h3>
            <p class="hint">Needs an Apple Developer account (paid). At <strong>developer.apple.com</strong>: Identifiers → add a <strong>Pass Type ID</strong>; then Certificates → <strong>Pass Type ID Certificate</strong> for it. Open the certificate on a Mac, then in Keychain Access export it with its key as a <strong>.p12</strong> file with a password. Also download Apple's <strong>Worldwide Developer Relations - G4</strong> certificate from apple.com/certificateauthority.</p>
            <div class="charity-row">
                <div>
                    <label for="wallet_apple_pass_type_id">Pass Type ID</label>
                    <input id="wallet_apple_pass_type_id" name="wallet_apple_pass_type_id" maxlength="100" value="<?= e($apple['pass_type_id']) ?>" placeholder="pass.uk.example.exchange" spellcheck="false">
                </div>
                <div>
                    <label for="wallet_apple_team_id">Team ID <span class="hint">Membership details</span></label>
                    <input id="wallet_apple_team_id" name="wallet_apple_team_id" maxlength="20" value="<?= e($apple['team_id']) ?>" placeholder="ABCDE12345" spellcheck="false">
                </div>
            </div>
            <div class="charity-row">
                <div>
                    <label for="wallet_apple_p12">Pass certificate (.p12) <span class="hint"><?= $apple['cert'] !== '' ? 'saved: ' . e(wallet_cert_summary($apple['cert'])) : 'not saved yet' ?></span></label>
                    <input id="wallet_apple_p12" name="wallet_apple_p12" type="file" accept=".p12,.pfx,application/x-pkcs12">
                    <label for="wallet_apple_p12_password">Its password</label>
                    <input id="wallet_apple_p12_password" name="wallet_apple_p12_password" type="password" maxlength="200" autocomplete="off">
                </div>
                <div>
                    <label for="wallet_apple_wwdr">Apple WWDR G4 certificate (.cer) <span class="hint"><?= $apple['wwdr'] !== '' ? 'saved: ' . e(wallet_cert_summary($apple['wwdr'])) : 'not saved yet' ?></span></label>
                    <input id="wallet_apple_wwdr" name="wallet_apple_wwdr" type="file" accept=".cer,.pem,.crt">
                </div>
            </div>
            <?php if ($apple['cert'] !== '' || $apple['wwdr'] !== ''): ?><label class="check"><input type="checkbox" name="clear_wallet_apple" value="1"> Remove the saved Apple certificates (turns Apple Wallet off)</label><?php endif; ?>

            <h3>Google Wallet</h3>
            <p class="hint">At <strong>pay.google.com/business/console</strong>, sign up for the Google Wallet API and copy your <strong>issuer ID</strong>. In <strong>Google Cloud</strong>, turn on the Google Wallet API, make a <strong>service account</strong>, and download a <strong>JSON key</strong> for it. Back in the Wallet console, under Users, invite the service account's email as a Developer. Google lets you test straight away; to let every member use it, ask Google for publishing access in the console.</p>
            <div class="charity-row">
                <div>
                    <label for="wallet_google_issuer_id">Issuer ID</label>
                    <input id="wallet_google_issuer_id" name="wallet_google_issuer_id" maxlength="40" inputmode="numeric" value="<?= e($google['issuer_id']) ?>">
                </div>
                <div>
                    <label for="wallet_google_key">Service account key (.json) <span class="hint"><?= $google['client_email'] !== '' ? 'saved: ' . e($google['client_email']) : 'not saved yet' ?></span></label>
                    <input id="wallet_google_key" name="wallet_google_key" type="file" accept=".json,application/json">
                </div>
            </div>
            <?php if ($google['client_email'] !== ''): ?><label class="check"><input type="checkbox" name="clear_wallet_google" value="1"> Remove the saved Google key (turns Google Wallet off)</label><?php endif; ?>
            <p class="hint">Keys and certificates are kept like passwords: never shown again, and choosing no file keeps the saved one.</p>

            <?= $reauthField('reauth-wallet') ?>
            <button type="submit" class="button">Save wallet settings</button>
        </form>
    <?php endif; ?>
    <?php if ($section === 'maintenance'): ?>
        <section class="admin-panel" id="backup">
            <h2>Database backup</h2>
            <p class="hint">Download a complete SQL backup for restoring into a newly created empty database. It includes email addresses, password hashes, authentication keys, messages and SMTP settings; store it securely. The file is streamed to your device and isn't saved on this server.</p>
            <form method="post" action="database-backup">
                <?= csrf_field() ?>
                <button type="submit" class="button">Download database backup</button>
            </form>
        </section>

        <?php
        $cronLast = setting('cron_last_run') ?? '';
        $outbox = outbox_stats();
        $failedJobs = db()->query("SELECT id, kind, payload, attempts, last_error, created_at FROM outbox WHERE status = 'failed' ORDER BY id DESC LIMIT 10")->fetchAll();
        $cronUrl = site_url('cron?key=' . cron_key());
        ?>
        <section class="admin-panel wide-panel" id="cron">
            <h2>Background tasks (cron)</h2>
            <?= $panelNotes('cron') ?>
            <p class="hint">Cron is a scheduler on your web host that runs <code>cron.php</code> regularly. It sends emails and push alerts in the background, so pages stay fast and failed sends are retried. It also runs the daily notifications (saved-search digests and "is this still available?" reminders) once a day from <?= DAILY_JOB_HOUR ?>:00, and tidies up old records.</p>

            <p class="flash <?= cron_running() ? 'flash-success' : 'flash-info' ?>">
                <?php if (cron_running()): ?>
                    Cron is running. Last run <?= e(nice_date($cronLast)) ?>. Emails and push alerts are being sent in the background.
                <?php elseif ($cronLast !== ''): ?>
                    Cron hasn't run since <?= e(nice_date($cronLast)) ?>. Until it does, emails and push alerts are sent straight away instead, so nothing is lost.
                <?php else: ?>
                    Cron isn't set up yet. Emails and push alerts are sent straight away instead, so everything still works. Setting cron up makes pages faster and retries failed sends.
                <?php endif; ?>
            </p>
            <?php if (($r = setting('cron_last_report') ?? '') !== ''): ?><p class="meta">Last report: <?= e($r) ?></p><?php endif; ?>

            <div class="stats">
                <div><strong><?= $outbox['queued'] ?></strong> waiting to send</div>
                <div><strong><?= $outbox['sent_today'] ?></strong> sent in the last 24 hours</div>
                <div><strong><?= $outbox['failed'] ?></strong> failed</div>
            </div>

            <h3>Set it up</h3>
            <p>In your hosting control panel, look for <strong>Cron jobs</strong> (often under "Advanced"), choose <strong>every minute</strong> (or every 5 minutes if that's the shortest allowed), and paste <strong>one</strong> of these:</p>
            <p class="meta">If your host lets you run commands (most cPanel and Plesk hosts):</p>
            <pre class="cron-line"><code>php <?= e(__DIR__ . '/cron.php') ?> &gt; /dev/null 2&gt;&amp;1</code></pre>
            <p class="meta">If your host only lets you visit a web address on a schedule:</p>
            <pre class="cron-line"><code><?= e($cronUrl) ?></code></pre>
            <p class="hint">Keep that address private: it contains a secret. Some hosts need the full path to PHP instead of just <code>php</code>, e.g. <code>/usr/local/bin/php</code>. Their help pages will say.</p>

            <div class="review-actions">
                <?= $button('cron_run_now', [], 'Run now', '') ?>
                <?= $button('cron_run_now', ['daily' => '1'], 'Run now, including the daily job', 'ghost', 'Run the daily notifications now? Members may get their digest and reminders today instead of tomorrow.') ?>
                <?= $button('cron_new_key', [], 'Make a new secret', 'ghost', 'Make a new cron secret? The current web address will stop working until you update your cron job.') ?>
            </div>

            <?php if ($failedJobs): ?>
                <h3>Failed messages</h3>
                <p class="hint">These were tried <?= OUTBOX_MAX_ATTEMPTS ?> times. Check the E-mail settings, then try them again.</p>
                <div class="table-wrap">
                    <table class="list-table">
                        <thead><tr><th>Type</th><th>To</th><th>Reason</th><th>Queued</th></tr></thead>
                        <tbody>
                        <?php foreach ($failedJobs as $j): $p = json_decode((string) $j['payload'], true) ?: []; ?>
                            <tr>
                                <td><?= match ($j['kind']) { 'email' => 'Email', 'chat' => 'Chat post', 'launch' => 'Launch message', default => 'Push' } ?></td>
                                <td><?= e(match ($j['kind']) {
                                    'email' => (string) ($p['to'] ?? ''),
                                    'chat' => CHAT_TARGET_NAMES[(string) ($p['target'] ?? '')] ?? 'Chat',
                                    'launch' => isset($p['user_id']) ? 'Member #' . (int) $p['user_id'] : 'Launch list #' . (int) ($p['signup_id'] ?? 0),
                                    default => 'Member #' . (int) ($p['user_id'] ?? 0),
                                }) ?><br>
                                    <span class="meta"><?= e(mb_strimwidth((string) ($p['subject'] ?? $p['title'] ?? $p['text'] ?? ''), 0, 120, '…')) ?></span></td>
                                <td><?= e($j['last_error']) ?></td>
                                <td><?= e(nice_date($j['created_at'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="review-actions">
                    <?= $button('outbox_retry', [], 'Try all failed messages again', '') ?>
                    <?= $button('outbox_clear_failed', [], 'Remove failed messages', 'danger', 'Remove all failed messages? They won\'t be sent.') ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

<?php elseif ($tab === 'updates'): $release = app_update_cached_release(); ?>
    <section class="admin-panel wide-panel">
        <h2>Software updates</h2>
        <p>Installed version: <strong><?= e(app_version()) ?></strong></p>
        <p class="hint">Updates are downloaded from the latest stable release published by
            <a href="https://github.com/<?= e(APP_UPDATE_REPOSITORY) ?>" target="_blank" rel="noopener noreferrer"><?= e(APP_UPDATE_REPOSITORY) ?></a>.
            The updater preserves <code>config.php</code>, uploaded files and <code>error.log</code>. Database schema changes run automatically when the updated site next starts.</p>
        <?php if (APP_UPDATE_PUBLIC_KEY !== ''): ?>
            <p class="hint">Releases are signature-checked: only releases signed with the project's key install.</p>
        <?php else: ?>
            <p class="hint">This version doesn't check release signatures yet, so updates trust the GitHub account above.</p>
        <?php endif; ?>
        <?php if (APP_UPDATE_PUBLIC_KEY !== '' && !function_exists('sodium_crypto_sign_verify_detached')): ?>
            <p class="flash flash-info">Your server needs the PHP sodium extension to check release signatures, so updates can't be installed.</p>
        <?php endif; ?>
        <?php if (!class_exists(ZipArchive::class)): ?>
            <p class="flash flash-info">Your server needs the PHP ZIP extension to install releases.</p>
        <?php endif; ?>
        <?php if (!is_writable(__DIR__)): ?>
            <p class="flash flash-info">The application folder is not writable by PHP, so updates cannot be installed from the site.</p>
        <?php endif; ?>
        <?php if (($checked = setting('updates_last_checked') ?? '') !== ''): ?>
            <p class="meta">Last checked <?= e(nice_date($checked)) ?>.</p>
        <?php endif; ?>
        <?php if (($updateError = setting('updates_last_error') ?? '') !== ''): ?>
            <p class="flash flash-error">Last automatic update error: <?= e($updateError) ?></p>
        <?php endif; ?>

        <form method="post" action="admin?tab=updates" class="inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="updates_check">
            <button type="submit" class="button">Check for updates</button>
        </form>

        <?php if ($release): ?>
            <h3>Latest published release: <?= e((string) $release['tag_name']) ?></h3>
            <?php if (($release['name'] ?? '') !== ''): ?><p><?= e((string) $release['name']) ?></p><?php endif; ?>
            <?php if (($release['published_at'] ?? '') !== ''): ?><p class="meta">Published <?= e((string) $release['published_at']) ?></p><?php endif; ?>
            <p><a href="<?= e((string) $release['html_url']) ?>" target="_blank" rel="noopener noreferrer">Release details on GitHub</a></p>
            <?php if (($release['body'] ?? '') !== ''): ?>
                <div class="description markdown"><?= render_markdown((string) $release['body']) ?></div>
            <?php endif; ?>
            <?php if (app_update_is_newer($release)): ?>
                <form method="post" action="admin?tab=updates">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="updates_install">
                    <button type="submit" class="button" data-confirm="Install <?= e((string) $release['tag_name']) ?> now? The site will briefly enter maintenance mode.">Install <?= e((string) $release['tag_name']) ?></button>
                </form>
            <?php else: ?>
                <p class="flash flash-success">This site is up to date.</p>
            <?php endif; ?>
        <?php else: ?>
            <p class="empty"><?= ($checked ?? '') !== ''
                ? 'No published stable GitHub release was found.'
                : 'No published stable release has been checked yet. Select “Check for updates” to query GitHub.' ?></p>
        <?php endif; ?>
    </section>

    <form method="post" action="admin?tab=updates" class="admin-panel">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="updates_auto_save">
        <h2>Automatic updates</h2>
        <label class="check">
            <input type="checkbox" name="auto_updates" value="1" <?= setting('auto_updates') === '1' ? 'checked' : '' ?>>
            <span><strong>Install stable releases automatically</strong><br>
            <span class="hint">When enabled, cron checks GitHub at most every six hours and installs a newer stable release. This is off by default. Automatic updates require the cron job to be running and PHP to be allowed to write the application files.</span></span>
        </label>
        <?= $reauthField('reauth-auto-update') ?>
        <button type="submit" class="button">Save automatic update setting</button>
    </form>

<?php elseif ($tab === 'users' || $tab === 'listings'): ?>
    <form class="filters" method="get" action="admin">
        <input type="hidden" name="tab" value="<?= e($tab) ?>">
        <label class="sr-only" for="q">Search</label>
        <input id="q" name="q" type="search" value="<?= e($q) ?>"
               placeholder="<?= $tab === 'users' ? ($can('see_emails') ? 'Search username, name or email' : 'Search username or name') : 'Search title, description or username' ?>">
        <button type="submit" class="button">Search</button>
    </form>
<?php endif; ?>

<?php if ($tab === 'users'): ?>
    <div class="table-wrap">
        <table class="list-table">
            <thead><tr><th>Member</th><th>Email</th><th>Joined</th><th>Listings</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($users as $u): $self = (int) $u['id'] === $adminId;
                $givenBadges = array_values(array_intersect(array_keys(giveable_badges()), array_filter(explode(',', (string) ($u['manual_badges'] ?? ''))))); ?>
                <tr class="<?= $u['is_banned'] ? 'is-done' : '' ?>" id="member-<?= (int) $u['id'] ?>">
                    <td><strong><?= e($u['display_name']) ?></strong><br><span class="meta">@<?= e($u['username']) ?></span>
                        <?php if (!$memberView): ?><br><a class="member-history-link" href="admin?tab=users&amp;member=<?= (int) $u['id'] ?>">History<span class="sr-only"> of <?= e($u['username']) ?></span></a><?php endif; ?></td>
                    <td><?= $can('see_emails') ? e($u['email']) : '<span class="meta">hidden</span>' ?></td>
                    <td><?= e(nice_date($u['created_at'])) ?></td>
                    <td><?= (int) $u['listing_count'] ?></td>
                    <td>
                        <?php if ($u['is_admin']): ?><span class="tag">admin</span><?php endif; ?>
                        <?php if ($u['is_moderator']): ?><span class="tag">moderator</span><?php endif; ?>
                        <?php if ($u['is_banned']): ?><span class="tag">suspended</span><?php endif; ?>
                        <?php if ($u['approval'] === 'pending'): ?><a class="tag" href="admin?tab=review">waiting for approval</a><?php endif; ?>
                        <?php if ($u['approval'] === 'rejected'): ?><span class="tag">not approved</span><?php endif; ?>
                        <?php if (!is_email_verified($u)): ?><span class="tag">email not confirmed</span><?php endif; ?>
                        <?php if (has_two_factor($u)): ?><span class="tag">2FA on</span><?php endif; ?>
                        <?php if (!empty($u['discord_id'])): ?><span class="tag" title="Discord: <?= e($u['discord_username']) ?> (<?= e($u['discord_id']) ?>)">Discord<?= $u['discord_role_ok'] ? ' ✓' : ': no role' ?></span><?php endif; ?>
                        <?php if (!empty($u['approved_by_discord']) && $u['approval'] === 'approved'): ?><span class="tag">approved by Discord role</span><?php endif; ?>
                        <?php if ((int) $u['warning_count']): $warnings = member_warnings((int) $u['id']); ?>
                            <details class="warning-history">
                                <summary><span class="tag tag-warning"><?= (int) $u['warning_count'] ?> <?= (int) $u['warning_count'] === 1 ? 'warning' : 'warnings' ?></span></summary>
                                <ol>
                                    <?php foreach ($warnings as $w): ?>
                                        <li><?= e($w['reason']) ?> <span class="meta"><?= e(nice_date($w['created_at'])) ?><?= $w['admin_username'] ? ' by ' . e($w['admin_username']) : '' ?></span></li>
                                    <?php endforeach; ?>
                                </ol>
                            </details>
                        <?php endif; ?>
                        <?php if (messaging_paused($u)): ?><span class="tag tag-warning">messages paused until <?= e(date('j M', strtotime($u['messages_paused_until'] . ' UTC'))) ?></span><?php endif; ?>
                        <?php if (listings_under_review($u)): ?><span class="tag tag-warning">listings reviewed until <?= e(date('j M', strtotime($u['review_until'] . ' UTC'))) ?></span><?php endif; ?>
                        <?php foreach ($givenBadges as $given): ?><span class="tag" title="Badge given by the team"><?= PROFILE_BADGES[$given][0] ?> <?= e(giveable_badges()[$given][0]) ?></span><?php endforeach; ?>
                        <?php if ($dupes = returning_member_hints($u)): ?>
                            <?php foreach ($dupes as $hint): ?><span class="tag tag-warning" title="A hint to look into, not proof"><?= e($hint) ?></span><?php endforeach; ?>
                        <?php endif; ?>
                    </td>
                    <td class="actions">
                        <?php if ($isSiteAdmin && !$self && has_two_factor($u)): ?>
                            <?= $button('reset_2fa', ['user_id' => $u['id']], 'Reset 2FA', 'ghost', 'Turn off two-factor sign-in for ' . $u['username'] . '? Only do this if you\'re sure it\'s really them asking (they\'ll get an email).') ?>
                        <?php endif; ?>
                        <?php if ($self): ?>
                            <span class="meta">You</span>
                        <?php elseif ($u['is_admin']): ?>
                            <?php if ($isSiteAdmin): ?><?= $button('remove_admin', ['user_id' => $u['id']], 'Remove admin') ?><?php endif; ?>
                        <?php else: ?>
                            <?php if ($isSiteAdmin): ?>
                                <?php if ($u['is_moderator']): ?>
                                    <?= $button('remove_moderator', ['user_id' => $u['id']], 'Remove moderator') ?>
                                <?php elseif (!$u['is_banned'] && is_approved($u)): ?>
                                    <?= $button('make_moderator', ['user_id' => $u['id']], 'Make moderator', 'ghost', 'Make ' . $u['username'] . ' a moderator? They get what you\'ve allowed under Settings → What moderators can do.') ?>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if (!$u['is_banned']): ?>
                                <?php if ($u['approval'] !== 'approved' && $can('approve_members')): ?>
                                    <?= $button('approve_member', ['user_id' => $u['id']], 'Approve') ?>
                                <?php endif; ?>
                                <?php if ($isSiteAdmin && !is_email_verified($u)): ?>
                                    <?php if (mail_enabled()): ?><?= $button('resend_verification', ['user_id' => $u['id']], 'Resend email') ?><?php endif; ?>
                                    <?= $button('mark_verified', ['user_id' => $u['id']], 'Mark email confirmed', 'ghost', 'Mark ' . $u['username'] . '\'s email as confirmed without them clicking the link?') ?>
                                <?php endif; ?>
                                <?php if ($isSiteAdmin): ?><?= $button('make_admin', ['user_id' => $u['id']], 'Make admin', 'ghost', 'Give ' . $u['username'] . ' full admin rights?') ?><?php endif; ?>
                                <form method="post" class="warn-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="warn_member">
                                    <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                    <label class="sr-only" for="warn-<?= (int) $u['id'] ?>">Warning for <?= e($u['username']) ?></label>
                                    <input id="warn-<?= (int) $u['id'] ?>" name="reason" maxlength="1000" required placeholder="Warning (they'll see this)">
                                    <button class="button small ghost">Warn</button>
                                </form>
                                <?php // Gentler than suspending: pause messages, or check their listings, for a few days. ?>
                                <form method="post" class="restrict-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="restrict_member">
                                    <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                    <label class="sr-only" for="restrict-kind-<?= (int) $u['id'] ?>">Restriction for <?= e($u['username']) ?></label>
                                    <select id="restrict-kind-<?= (int) $u['id'] ?>" name="kind">
                                        <option value="messages">Pause messages</option>
                                        <option value="review">Review their listings</option>
                                    </select>
                                    <label class="sr-only" for="restrict-days-<?= (int) $u['id'] ?>">For how long</label>
                                    <select id="restrict-days-<?= (int) $u['id'] ?>" name="days">
                                        <option value="1">for 1 day</option>
                                        <option value="3">for 3 days</option>
                                        <option value="7" selected>for a week</option>
                                        <option value="30">for 30 days</option>
                                        <option value="0">Lift it</option>
                                    </select>
                                    <button class="button small ghost">Apply</button>
                                </form>
                                <?php if ($isSiteAdmin): ?>
                                    <?php // Give badge: any badge but Site team and Years as a member; the member is told. ?>
                                    <?php $toGive = array_diff_key(giveable_badges(), array_flip($givenBadges)); $offSite = site_disabled_badges(); ?>
                                    <?php if ($toGive): ?>
                                        <form method="post" class="badge-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="give_badge">
                                            <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                            <label class="sr-only" for="give-badge-<?= (int) $u['id'] ?>">Badge to give <?= e($u['username']) ?></label>
                                            <select id="give-badge-<?= (int) $u['id'] ?>" name="badge" required>
                                                <option value="">Choose a badge…</option>
                                                <?php foreach ($toGive as $badgeKey => [$badgeName]): ?>
                                                    <option value="<?= e($badgeKey) ?>"><?= PROFILE_BADGES[$badgeKey][0] ?> <?= e($badgeName) ?><?= in_array($badgeKey, $offSite, true) ? ' (switched off for the site)' : '' ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button class="button small ghost">Give badge</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php foreach ($givenBadges as $badgeKey): ?>
                                        <?= $button('take_badge', ['user_id' => $u['id'], 'badge' => $badgeKey], 'Take away ' . PROFILE_BADGES[$badgeKey][0] . ' ' . giveable_badges()[$badgeKey][0], 'ghost', 'Take away ' . $u['username'] . '\'s ' . giveable_badges()[$badgeKey][0] . ' badge? They aren\'t told.') ?>
                                    <?php endforeach; ?>
                                    <?= $button('ban', ['user_id' => $u['id']], 'Suspend', 'ghost', 'Suspend ' . $u['username'] . '? They won\'t be able to log in and their listings will be hidden.') ?>
                                <?php endif; ?>
                            <?php elseif ($isSiteAdmin): ?>
                                <?= $button('unban', ['user_id' => $u['id']], 'Unsuspend') ?>
                            <?php endif; ?>
                            <?php if ($isSiteAdmin): ?><?= $button('delete', ['user_id' => $u['id']], 'Delete', 'danger', 'Permanently delete ' . $u['username'] . ' with all their listings and messages?') ?><?php endif; ?>
                        <?php endif; ?>
                        <?php // The team's private history of this member (dated, newest first). ?>
                        <details class="member-notes">
                            <summary>Team notes<?= !empty($memberNotes[(int) $u['id']]) ? ' (' . count($memberNotes[(int) $u['id']]) . ')' : '' ?></summary>
                            <?php foreach ($memberNotes[(int) $u['id']] ?? [] as $note): ?>
                                <p class="member-note"><?= nl2br(e($note['note'])) ?> <span class="meta"><?= e(nice_date($note['created_at'])) ?><?= $note['author_name'] ? ' · ' . e($note['author_name']) : '' ?></span></p>
                            <?php endforeach; ?>
                            <form method="post">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="add_member_note">
                                <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                <label class="sr-only" for="note-<?= (int) $u['id'] ?>">Add a team note about <?= e($u['username']) ?></label>
                                <textarea id="note-<?= (int) $u['id'] ?>" name="note" rows="2" maxlength="1000" required placeholder="Add a note (only the team sees this)"></textarea>
                                <button class="button small ghost">Add note</button>
                            </form>
                        </details>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$users): ?><tr><td colspan="6" class="meta">No members found.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($memberView && $users): $timelineMember = $users[0]; $reportsMade = member_reports_made($memberView); ?>
        <section class="admin-panel wide-panel member-timeline" aria-labelledby="timeline-title">
            <h2 id="timeline-title">History with the team: <?= e($timelineMember['display_name']) ?></h2>
            <p class="hint">Warnings, team notes, actions on them or anything of theirs, and reports about them, newest first. Only the team sees this.
                <?= $reportsMade ? 'They\'ve made ' . $reportsMade . ' ' . ($reportsMade === 1 ? 'report' : 'reports') . ' themselves.' : '' ?>
                <a href="admin?tab=users">All members</a></p>
            <?php if (count($timeline) <= 1): ?>
                <p class="empty">Nothing recorded apart from joining. Add a team note above if there's something to remember.</p>
            <?php endif; ?>
            <ol class="timeline">
                <?php foreach ($timeline as $event): ?>
                    <li class="timeline-<?= e($event['kind']) ?>">
                        <p class="timeline-head"><span class="timeline-kind"><?= e(match ($event['kind']) { 'warning' => 'Warning', 'note' => 'Note', 'report' => 'Report', 'joined' => 'Joined', default => 'Action' }) ?></span>
                            <strong><?= e($event['title']) ?></strong>
                            <span class="meta"><time datetime="<?= e(str_replace(' ', 'T', $event['at'])) ?>Z"><?= e(nice_date($event['at'])) ?></time><?= $event['by'] !== '' ? ' · ' . e($event['by']) : '' ?></span></p>
                        <?php if ($event['text'] !== ''): ?><p class="timeline-text"><?= nl2br(e($event['text'])) ?></p><?php endif; ?>
                        <?php if ($event['link'] !== ''): ?><p class="timeline-link"><a href="<?= e($event['link']) ?>">See it</a></p><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        </section>
    <?php endif; ?>

<?php elseif ($tab === 'listings'): ?>
    <div class="table-wrap">
        <table class="list-table">
            <thead><tr><th>Listing</th><th>Category</th><th>Lister</th><th>Status</th><th>Listed</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($listings as $l): ?>
                <tr class="<?= $l['status'] === 'done' ? 'is-done' : '' ?>">
                    <td><a href="listing?id=<?= (int) $l['id'] ?>"><?= e($l['title']) ?></a></td>
                    <td><?= e(subcategory_name($l['category'], $l['subcategory'])) ?></td>
                    <td>@<?= e($l['username']) ?><?= $l['is_banned'] ? ' <span class="tag">suspended</span>' : '' ?></td>
                    <td><?= e(LISTING_STATUSES[$l['status']] ?? $l['status']) ?></td>
                    <td><?= e(nice_date($l['created_at'])) ?></td>
                    <td><?= $button('delete_listing', ['id' => $l['id']], 'Remove', 'danger', 'Remove this listing from the site? Existing conversations and messages will be kept.') ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$listings): ?><tr><td colspan="6" class="meta">No listings found.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

<?php elseif ($tab === 'meetups'): $f = $formValues; ?>
    <p>Swap events and regular places appear on the <a href="meetups">Events &amp; places</a> page. Listers can tick which ones they'll bring an item to, and people can filter listings by them. Past events drop off automatically.</p>

    <div class="table-wrap">
        <table class="list-table">
            <thead><tr><th>Name</th><th>Type</th><th>When / where</th><th>Items</th><th>Going</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($meetups as $m):
                $rsvpDate = null;
                if ($m['kind'] === 'event') {
                    $nextOccurrence = meetup_next($m);
                    if ($nextOccurrence && meetup_occurrence($m, $nextOccurrence->format('Y-m-d'))) {
                        $rsvpDate = $nextOccurrence->format('Y-m-d');
                    } else {
                        $rsvpDate = meetup_latest_rsvp_date((int) $m['id']);
                    }
                }
                $rsvpAttendees = $rsvpDate ? meetup_rsvp_attendees((int) $m['id'], $rsvpDate) : [];
            ?>
                <tr class="<?= $m['is_current'] ? '' : 'is-done' ?>">
                    <td><strong><?= e($m['name']) ?></strong></td>
                    <td><?= e(MEETUP_KINDS[$m['kind']]) ?><?= $m['kind'] === 'place' && !empty($m['dropoff']) ? '<br><span class="tag">Drop-offs</span>' . (($dropHours = dropoff_hours_label($m + ['days' => $m['dropoff_days'] ?? DROPOFF_EVERY_DAY, 'opens' => $m['dropoff_opens'] ?? null, 'closes' => $m['dropoff_closes'] ?? null])) !== '' ? ' <span class="meta">' . e($dropHours) . '</span>' : '')
                        . (($dropClosed = dropoff_closure_label(['closed_from' => $m['dropoff_closed_from'] ?? null, 'closed_until' => $m['dropoff_closed_until'] ?? null])) !== '' ? ' <span class="tag tag-warning">' . e($dropClosed) . '</span>' : '') : '' ?></td>
                    <td><?php if ($m['kind'] === 'event'): ?><?= e(meetup_when($m)) ?><br><?php endif; ?><span class="meta"><?= e($m['location']) ?></span></td>
                    <td><?= (int) $m['listing_count'] ?></td>
                    <td>
                        <?php if ($rsvpDate): ?>
                            <details>
                                <summary><?= count($rsvpAttendees) ?> going · <?= e(date('D j M Y', strtotime($rsvpDate))) ?></summary>
                                <?php if ($rsvpAttendees): ?>
                                    <ul><?php foreach ($rsvpAttendees as $attendee): ?><li><?= e($attendee['display_name']) ?> (@<?= e($attendee['username']) ?>)</li><?php endforeach; ?></ul>
                                <?php else: ?>
                                    <span class="meta">No RSVPs.</span>
                                <?php endif; ?>
                            </details>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td><?= !$m['active'] ? 'Hidden' : ($m['is_current'] ? 'Showing' : 'Finished') ?></td>
                    <td class="actions">
                        <a class="button small ghost" href="admin?tab=meetups&amp;edit=<?= (int) $m['id'] ?>#meetup-form">Edit</a>
                        <?= $button('toggle_meetup', ['id' => $m['id']], $m['active'] ? 'Hide' : 'Show') ?>
                        <?= $button('delete_meetup', ['id' => $m['id']], 'Delete', 'danger', 'Delete ' . $m['name'] . '?') ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$meetups): ?><tr><td colspan="7" class="meta">No events or places yet. Add one below.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

    <form method="post" class="admin-panel" id="meetup-form" action="admin?tab=meetups" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_meetup">
        <input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
        <h2><?= $f['id'] ? 'Edit ' . e($f['name']) : 'Add an event or place' ?></h2>

        <fieldset>
            <legend>Type</legend>
            <div class="radio-row">
                <?php foreach (MEETUP_KINDS as $k => $label): ?>
                    <label class="radio"><input type="radio" name="kind" value="<?= e($k) ?>" <?= $f['kind'] === $k ? 'checked' : '' ?>> <?= e($label) ?></label>
                <?php endforeach; ?>
            </div>
            <p class="hint">An event can be one-off or repeating, with or without set dates. A regular place is somewhere members can always meet, such as a community centre during opening hours.</p>
            <?= field_error($formErrors, 'kind') ?>
        </fieldset>

        <label for="m-name">Name</label>
        <input id="m-name" name="name" maxlength="120" value="<?= e($f['name']) ?>" placeholder="e.g. Winter Clothes Swap">
        <?= field_error($formErrors, 'name') ?>

        <label for="m-location">Where</label>
        <input id="m-location" name="location" maxlength="200" value="<?= e($f['location']) ?>" placeholder="e.g. Gloucester Library, Brunswick Road, Gloucester">
        <?= field_error($formErrors, 'location') ?>

        <div id="meetup-schedule">
            <label for="m-repeat-rule">Repeats</label>
            <select id="m-repeat-rule" name="repeat_rule"><?php foreach (REPEAT_RULES as $k => $label): ?><option value="<?= e((string) $k) ?>" <?= (string) $f['repeat_rule'] === (string) $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>

            <div id="schedule-once" class="charity-row">
                <div>
                    <label for="m-starts">Starts <span class="hint">optional</span></label>
                    <input id="m-starts" name="starts_at" type="datetime-local" value="<?= e($f['starts_at']) ?>">
                    <?= field_error($formErrors, 'starts_at') ?>
                </div>
                <div>
                    <label for="m-ends">Ends <span class="hint">optional</span></label>
                    <input id="m-ends" name="ends_at" type="datetime-local" value="<?= e($f['ends_at']) ?>">
                    <?= field_error($formErrors, 'ends_at') ?>
                </div>
                <p class="hint full">Leave both empty if the date isn't fixed yet. It will show as "Date to be confirmed" until you add one or hide it.</p>
            </div>

            <div id="schedule-repeat">
                <div class="charity-row">
                    <div id="m-week-field">
                        <label for="m-repeat-week">Which week</label>
                        <select id="m-repeat-week" name="repeat_week"><option value="">Choose…</option><?php foreach (MONTH_WEEKS as $k => $label): ?><option value="<?= e((string) $k) ?>" <?= (string) $f['repeat_week'] === (string) $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
                        <?= field_error($formErrors, 'repeat_week') ?>
                    </div>
                    <div>
                        <label for="m-repeat-weekday">Day</label>
                        <select id="m-repeat-weekday" name="repeat_weekday"><option value="">Choose…</option><?php foreach (WEEKDAYS as $k => $label): ?><option value="<?= e((string) $k) ?>" <?= (string) $f['repeat_weekday'] === (string) $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
                        <?= field_error($formErrors, 'repeat_weekday') ?>
                    </div>
                </div>
                <div class="charity-row">
                    <div>
                        <label for="m-start-time">From <span class="hint">optional</span></label>
                        <input id="m-start-time" name="start_time" type="time" value="<?= e($f['start_time']) ?>">
                        <?= field_error($formErrors, 'start_time') ?>
                    </div>
                    <div>
                        <label for="m-end-time">To <span class="hint">optional</span></label>
                        <input id="m-end-time" name="end_time" type="time" value="<?= e($f['end_time']) ?>">
                        <?= field_error($formErrors, 'end_time') ?>
                    </div>
                </div>
                <div class="charity-row">
                    <div>
                        <label for="m-repeat-from">Starting on <span class="hint">optional</span></label>
                        <input id="m-repeat-from" name="repeat_from" type="date" value="<?= e($f['repeat_from']) ?>">
                        <?= field_error($formErrors, 'repeat_from') ?>
                    </div>
                    <div>
                        <label for="m-repeat-until">Until <span class="hint">optional</span></label>
                        <input id="m-repeat-until" name="repeat_until" type="date" value="<?= e($f['repeat_until']) ?>">
                        <?= field_error($formErrors, 'repeat_until') ?>
                    </div>
                </div>
                <p class="hint">For "every two weeks", the first session is the first matching day on or after the starting date (or the day you add it).</p>
            </div>

            <label for="m-schedule-note">Schedule note <span class="hint">optional, e.g. "Except bank holidays" or "Dates announced on our Discord"</span></label>
            <input id="m-schedule-note" name="schedule_note" maxlength="200" value="<?= e($f['schedule_note']) ?>">
        </div>

        <label for="m-desc">Details <span class="hint">optional: opening times, access, what to bring</span></label>
        <textarea id="m-desc" name="description" rows="4" maxlength="3000"><?= e($f['description']) ?></textarea>

        <fieldset class="meetup-dropoff">
            <legend>Drop-offs <span class="hint">regular places only</span></legend>
            <label class="check"><input type="checkbox" name="dropoff" value="1" <?= $f['dropoff'] !== '' ? 'checked' : '' ?>> Members can leave items here for someone to collect</label>
            <p class="hint">For members who can't meet in person: the lister leaves it here, and the other member collects it with a code. Only tick this if the place has agreed to look after items.<?= dropoffs_enabled() ? '' : ' Drop-offs are switched off in Settings → Features, so this has no effect until they\'re on.' ?></p>
            <label for="m-dropoff-notes">How to leave and collect things <span class="hint">optional, shown to both members, e.g. "Hand it to the front desk"</span></label>
            <input id="m-dropoff-notes" name="dropoff_notes" maxlength="500" value="<?= e($f['dropoff_notes']) ?>">
            <?= dropoff_hours_fields('m-dropoff', (int) $f['dropoff_days'], $f['dropoff_opens'], $f['dropoff_closes'], $f['dropoff_closed_from'] ?? null, $f['dropoff_closed_until'] ?? null) ?>
            <?= field_error($formErrors, 'dropoff_hours') ?>
        </fieldset>

        <button type="submit" class="button"><?= $f['id'] ? 'Save changes' : 'Add' ?></button>
        <?php if ($f['id']): ?><a class="button ghost" href="admin?tab=meetups">Cancel</a><?php endif; ?>
    </form>

<?php elseif ($tab === 'organisations'): ?>
    <p>Shared profiles for groups, charities, collectives and small businesses, each run by members. New ones and new names wait in <a href="admin?tab=review#organisations">Review</a>. Hiding one takes it off the site until it's shown again; only the people running it can still see it.</p>
    <form class="filters" method="get" action="admin">
        <input type="hidden" name="tab" value="organisations">
        <label class="sr-only" for="org-q">Search</label>
        <input id="org-q" name="q" type="search" placeholder="Search by name" value="<?= e($q) ?>">
        <button type="submit" class="button">Search</button>
    </form>
    <div class="table-wrap">
        <table class="list-table">
            <thead><tr><th>Organisation</th><th>Kind</th><th>People</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($organisations as $o): $oid = (int) $o['id']; ?>
                <tr class="<?= in_array($o['status'], ['hidden', 'rejected'], true) ? 'is-done' : '' ?>">
                    <td><a href="organisation?id=<?= $oid ?>"><strong><?= e($o['name']) ?></strong></a>
                        <?php if ($o['pending_name'] !== ''): ?><br><span class="meta">New name waiting: <?= e($o['pending_name']) ?></span><?php endif; ?></td>
                    <td><?= e(organisation_kind_name($o['kind'])) ?></td>
                    <td><?= (int) $o['people_count'] ?></td>
                    <td><?= e(organisation_status_label($o)) ?></td>
                    <td class="actions">
                        <?php if ($o['status'] === 'approved'): ?>
                            <form method="post" class="inline org-hide-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="hide_org">
                                <input type="hidden" name="id" value="<?= $oid ?>">
                                <input type="hidden" name="return" value="organisations">
                                <label class="sr-only" for="ohide-<?= $oid ?>">Reason for hiding</label>
                                <input id="ohide-<?= $oid ?>" name="reason" maxlength="500" placeholder="Reason (optional)">
                                <button class="button small ghost">Hide</button>
                            </form>
                        <?php elseif ($o['status'] === 'hidden'): ?>
                            <?= $button('show_org', ['id' => $oid, 'return' => 'organisations'], 'Show again') ?>
                        <?php endif; ?>
                        <?php if ($isSiteAdmin): ?>
                            <?= $button('delete_org', ['id' => $oid, 'return' => 'organisations'], 'Delete', 'danger', 'Delete ' . $o['name'] . '? Its profile goes for good, and the people running it are told.') ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$organisations): ?><tr><td colspan="5" class="meta"><?= $q !== '' ? 'No organisations match.' : 'No organisations yet. Members ask for them from the Organisations page.' ?></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($isSiteAdmin): ?><p class="hint">To look after one nobody runs any more, open its page: as an admin you can invite people to run it.</p><?php endif; ?>

<?php elseif ($tab === 'charity'): $f = $formValues; ?>
    <form method="post" class="admin-panel" action="admin?tab=charity">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="charity_settings">
        <label class="check">
            <input type="checkbox" name="charity_enabled" value="1" <?= charity_enabled() ? 'checked' : '' ?>>
            <span><strong>Let sellers donate part of a sale to charity</strong><br>
            <span class="hint">Sellers of items for sale can pick one of the active charities below and a percentage, which is shown on their listing. Switching this off hides all donation details.</span></span>
        </label>
        <label for="charity_info">Note for sellers <span class="hint">optional, shown on the listing form</span></label>
        <textarea id="charity_info" name="charity_info" rows="3" maxlength="2000" placeholder="e.g. Please donate through the charity's website after the sale and keep the receipt."><?= e(charity_info()) ?></textarea>

        <h3>Donate button</h3>
        <p class="hint">Shows a button in the footer of every page, next to the light/dark switch. Leave the link empty to hide it.</p>
        <div class="charity-row">
            <div>
                <label for="donate_url">Link to the donation page</label>
                <input id="donate_url" name="donate_url" maxlength="500" value="<?= e(setting('donate_url') ?? '') ?>" placeholder="https://">
            </div>
            <div>
                <label for="donate_label">Button text</label>
                <input id="donate_label" name="donate_label" maxlength="40" value="<?= e(setting('donate_label') ?? '') ?>" placeholder="Donate">
            </div>
        </div>
        <button type="submit" class="button">Save</button>
        <?php if (charity_enabled() && !array_filter($charities, fn ($c) => $c['active'])): ?>
            <p class="field-error">Donations are switched on, but sellers won't see the option until you add an active charity.</p>
        <?php endif; ?>
    </form>

    <h2>Charities</h2>
    <div class="table-wrap">
        <table class="list-table">
            <thead><tr><th>Charity</th><th>Number</th><th>Live listings</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($charities as $c): ?>
                <tr class="<?= $c['active'] ? '' : 'is-done' ?>">
                    <td><strong><?= e($c['name']) ?></strong>
                        <?php if ($c['website'] !== ''): ?><br><a class="meta" href="<?= e($c['website']) ?>" rel="noopener noreferrer" target="_blank"><?= e(preg_replace('~^https?://~', '', $c['website'])) ?></a><?php endif; ?></td>
                    <td><?= e($c['number']) ?></td>
                    <td><?= (int) $c['listing_count'] ?></td>
                    <td><?= $c['active'] ? 'Active' : 'Hidden' ?></td>
                    <td class="actions">
                        <a class="button small ghost" href="admin?tab=charity&amp;edit=<?= (int) $c['id'] ?>#charity-form">Edit</a>
                        <?= $button('toggle_charity', ['id' => $c['id']], $c['active'] ? 'Hide' : 'Show') ?>
                        <?= $button('delete_charity', ['id' => $c['id']], 'Delete', 'danger', 'Delete ' . $c['name'] . '? Listings using it will stop showing a donation.') ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$charities): ?><tr><td colspan="5" class="meta">No charities yet. Add one below.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

    <form method="post" class="admin-panel" id="charity-form" action="admin?tab=charity" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_charity">
        <input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
        <h2><?= $f['id'] ? 'Edit ' . e($f['name']) : 'Add a charity' ?></h2>

        <label for="c-name">Name</label>
        <input id="c-name" name="name" maxlength="120" value="<?= e($f['name']) ?>">
        <?= field_error($formErrors, 'name') ?>

        <label for="c-number">Registered charity number <span class="hint">optional</span></label>
        <input id="c-number" name="number" maxlength="40" value="<?= e($f['number']) ?>">

        <label for="c-website">Website <span class="hint">optional</span></label>
        <input id="c-website" name="website" maxlength="255" value="<?= e($f['website']) ?>" placeholder="https://">
        <?= field_error($formErrors, 'website') ?>

        <label for="c-desc">Short description <span class="hint">optional, shown on listings</span></label>
        <textarea id="c-desc" name="description" rows="3" maxlength="2000"><?= e($f['description']) ?></textarea>

        <button type="submit" class="button"><?= $f['id'] ? 'Save changes' : 'Add charity' ?></button>
        <?php if ($f['id']): ?><a class="button ghost" href="admin?tab=charity">Cancel</a><?php endif; ?>
    </form>

<?php elseif ($tab === 'pages'): ?>
    <p>These pages are linked in the footer of every page, and new members agree to them when they join. The default wording is a starting point for a UK community site, not legal advice. Please read it and adjust it to how you actually run things.</p>

    <form method="post" class="admin-panel wide-panel" action="admin?tab=pages">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_pages">

        <label for="contact_email">Contact email <span class="hint">shown wherever the pages say {contact_email}</span></label>
        <input id="contact_email" name="contact_email" type="email" maxlength="254" value="<?= e(contact_email()) ?>" placeholder="e.g. hello@example.org">
        <?php if (contact_email() === ''): ?>
            <p class="field-error">No contact email yet. The privacy policy needs one so people can ask about their data.</p>
        <?php endif; ?>

        <details class="hint format-help">
            <summary>How to format the text</summary>
            <ul>
                <li><code>## Heading</code> for a heading, <code>### Smaller heading</code> for a subheading</li>
                <li><code>- item</code> for a bullet point, and <code>*words*</code> for italics</li>
                <li><code>![what it shows](images/help/picture.png)</code> on its own line for a picture from the site's <code>images</code> folder (the Help page's screenshots are in <code>images/help/</code>)</li>
                <li>A blank line starts a new paragraph</li>
                <li>Web addresses and email addresses become links automatically</li>
                <li><code>{site_name}</code> and <code>{contact_email}</code> are filled in for you</li>
            </ul>
        </details>

        <?php foreach (POLICY_PAGES as $page => $title): $updated = policy_updated($page); ?>
            <h2 id="<?= e($page) ?>"><?= e($title) ?></h2>
            <p class="meta">
                <?= (setting($page . '_text') ?? '') === '' ? 'Using the default wording.' : 'Customised.' ?>
                <?php if ($updated): ?>Last changed <?= e((new DateTimeImmutable($updated))->format('j M Y')) ?>.<?php endif; ?>
                <a href="<?= e($page) ?>" target="_blank">View page</a>
            </p>
            <label class="sr-only" for="<?= e($page) ?>_text"><?= e($title) ?></label>
            <textarea id="<?= e($page) ?>_text" name="<?= e($page) ?>_text" rows="18" class="policy-editor"><?= e(policy_text($page)) ?></textarea>
        <?php endforeach; ?>

        <button type="submit" class="button">Save pages</button>
    </form>

    <div class="admin-panel wide-panel">
        <strong>Start again</strong>
        <p class="hint">Replace a page with the default wording. Your changes to that page will be lost.</p>
        <?php foreach (POLICY_PAGES as $page => $title): ?>
            <?= $button('reset_page', ['page' => $page], 'Reset ' . strtolower($title), 'danger', 'Replace your ' . strtolower($title) . ' with the default wording? Your changes will be lost.') ?>
        <?php endforeach; ?>
    </div>
<?php elseif ($tab === 'email'): $smtp = smtp_settings(); ?>
    <p>Set up email so the site can send messages, such as "confirm your email" links for new members and "you're approved" messages. Use an SMTP server (your hosting control panel usually lists the details under Email accounts, or use a service like Brevo, Mailgun or your email provider's SMTP settings), or PHP's built-in mail() if your host supports it.</p>

    <p class="flash <?= mail_enabled() ? 'flash-success' : 'flash-info' ?>">
        <?= mail_enabled() ? 'Email is switched on.' : 'Email is switched off, so the site doesn\'t send any emails and new members don\'t need to confirm their address.' ?>
    </p>

    <form method="post" class="admin-panel wide-panel" action="admin?tab=email" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_email">

        <label class="check">
            <input type="checkbox" name="smtp_enabled" value="1" <?= $smtp['enabled'] ? 'checked' : '' ?>>
            <span><strong>Send email</strong><br><span class="hint">Tip: fill in the details, save, and send a test email below before switching this on.</span></span>
        </label>

        <h2>How to send email</h2>
        <?php foreach (MAIL_TRANSPORTS as $k => $label): ?>
            <label class="check">
                <input type="radio" name="mail_transport" value="<?= e($k) ?>" <?= $smtp['transport'] === $k ? 'checked' : '' ?>>
                <span><strong><?= e($label) ?></strong><br><span class="hint"><?= $k === 'smtp'
                    ? 'Sends through an email server you log in to. Most reliable, and less likely to land in spam.'
                    : 'No server details needed: the web server sends it. Works on many shared hosts, but emails are more likely to land in spam, and some hosts switch it off.' ?></span></span>
            </label>
        <?php endforeach; ?>
        <?php if (!function_exists('mail')): ?>
            <p class="flash flash-info">This server has PHP's mail() function switched off, so use an SMTP server.</p>
        <?php endif; ?>

        <h2>SMTP server</h2>
        <p class="hint">Only used when sending through an SMTP server.</p>
        <div class="charity-row">
            <div>
                <label for="smtp_host">SMTP server</label>
                <input id="smtp_host" name="smtp_host" maxlength="255" value="<?= e($smtp['host']) ?>" placeholder="e.g. smtp.example.org">
            </div>
            <div>
                <label for="smtp_port">Port</label>
                <input id="smtp_port" name="smtp_port" inputmode="numeric" maxlength="5" value="<?= (int) $smtp['port'] ?>">
            </div>
        </div>
        <label for="smtp_security">Security</label>
        <select id="smtp_security" name="smtp_security">
            <?php foreach (SMTP_SECURITY as $k => $label): ?>
                <option value="<?= e($k) ?>" <?= $smtp['security'] === $k ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <div class="charity-row">
            <div>
                <label for="smtp_username">Username <span class="hint">often your full email address</span></label>
                <input id="smtp_username" name="smtp_username" maxlength="255" value="<?= e($smtp['username']) ?>" autocomplete="off">
            </div>
            <div>
                <label for="smtp_password">Password</label>
                <input id="smtp_password" name="smtp_password" type="password" autocomplete="new-password"
                       placeholder="<?= $smtp['password'] !== '' ? 'Saved. Leave blank to keep it' : '' ?>">
                <?php if ($smtp['password'] !== ''): ?>
                    <label class="check"><input type="checkbox" name="clear_password" value="1"> Remove the saved password</label>
                <?php endif; ?>
            </div>
        </div>

        <h2>Sender</h2>
        <div class="charity-row">
            <div>
                <label for="smtp_from_email">"From" email address</label>
                <input id="smtp_from_email" name="smtp_from_email" type="email" maxlength="254" value="<?= e($smtp['from_email']) ?>" placeholder="e.g. noreply@example.org">
            </div>
            <div>
                <label for="smtp_from_name">"From" name</label>
                <input id="smtp_from_name" name="smtp_from_name" maxlength="100" value="<?= e(setting('smtp_from_name') ?? '') ?>" placeholder="<?= e(site_name()) ?>">
            </div>
        </div>
        <p class="hint">Use an address your email server (or, with PHP mail(), your web host) is allowed to send from, or emails may be rejected or land in spam.</p>

        <h2>Links in emails</h2>
        <label for="site_url">Site address</label>
        <input id="site_url" name="site_url" maxlength="500" value="<?= e(setting('site_url') ?? '') ?>" placeholder="<?= e(site_url()) ?>">
        <p class="hint">The canonical full address of this site, used for email and passkey links. Set it here or in <code>config.php</code>; if neither is set, links use a safe localhost fallback and will not work.</p>

        <h2>New members</h2>
        <label class="check">
            <input type="checkbox" name="require_email_verification" value="1" <?= setting('require_email_verification') !== '0' ? 'checked' : '' ?>>
            <span><strong>New members must confirm their email address</strong><br>
            <span class="hint">They're sent a link when they join and can't take part until they click it. Only applies while email is switched on. Existing members aren't affected.</span></span>
        </label>

        <h2>Email notifications</h2>
        <p class="hint">These notifications are sent only when email above is switched on. They're on by default and can be switched off individually.</p>
        <?php foreach (EMAIL_NOTIFICATION_TYPES as $type => $label): ?>
            <label class="check">
                <input type="checkbox" name="email_notify_<?= e($type) ?>" value="1" <?= email_notification_enabled($type) ? 'checked' : '' ?>>
                <span><strong><?= e($label) ?></strong>
                    <?php if ($type === 'listing_submitted'): ?><br><span class="hint">When admin review is required, the email immediately says the listing is pending and not yet visible.</span><?php endif; ?>
                </span>
            </label>
        <?php endforeach; ?>

        <?= $reauthField('reauth-email') ?>
        <button type="submit" class="button">Save email settings</button>
    </form>

    <form method="post" class="admin-panel wide-panel" action="admin?tab=email">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="test_email">
        <strong>Send a test email</strong>
        <p class="hint">Uses the saved settings, even if sending is switched off, and shows the mail server's reply if it fails.</p>
        <div class="reject-form">
            <label class="sr-only" for="test_to">Send to</label>
            <input id="test_to" name="test_to" type="email" value="<?= e($admin['email']) ?>">
            <button class="button small">Send test</button>
        </div>
    </form>
<?php endif; ?>
</div>
<?php render_footer();
