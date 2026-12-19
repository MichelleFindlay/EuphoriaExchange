<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$viewer = require_login();
$viewerId = (int) $viewer['id'];
$memberId = (int) input($_GET, 'id', 10);
$tab = input($_GET, 'tab', 20);
if (!in_array($tab, ['listings', 'followers', 'following'], true)) {
    $tab = 'listings';
}

$verifiedFollower = email_verification_required() ? ' AND follower.email_verified_at IS NOT NULL' : '';
$verifiedFollowed = email_verification_required() ? ' AND followed.email_verified_at IS NOT NULL' : '';
$enabledCategories = enabled_categories();
$listingVisibilityParts = [];
$listingVisibilityParams = [];
foreach ($enabledCategories as $categorySlug => $category) {
    if (!$category['subs']) {
        continue;
    }
    $listingVisibilityParts[] = 'l.category = ? AND l.subcategory IN ('
        . implode(',', array_fill(0, count($category['subs']), '?')) . ')';
    $listingVisibilityParams[] = $categorySlug;
    array_push($listingVisibilityParams, ...array_keys($category['subs']));
}
$listingVisibilitySql = $listingVisibilityParts ? '(' . implode(' OR ', $listingVisibilityParts) . ')' : '0 = 1';
$stmt = db()->prepare(
    "SELECT u.id, u.username, u.display_name, u.pronouns, u.area, u.profile_area_visible,
            u.profile_text, u.profile_photo, u.show_last_seen, u.last_seen_at, u.created_at,
            u.approval, u.email_verified_at, u.is_banned, u.listings_paused_at, u.away_until,
            u.is_admin, u.is_moderator, u.discord_role_ok, u.hidden_badges, u.manual_badges,
            (SELECT COUNT(*) FROM member_follows f JOIN users follower ON follower.id = f.follower_id
             WHERE f.followed_id = u.id AND follower.approval = 'approved' AND follower.is_banned = 0{$verifiedFollower}) AS follower_count,
            (SELECT COUNT(*) FROM member_follows f JOIN users followed ON followed.id = f.followed_id
             WHERE f.follower_id = u.id AND followed.approval = 'approved' AND followed.is_banned = 0{$verifiedFollowed}) AS following_count
     FROM users u WHERE u.id = ? AND u.is_banned = 0 AND u.is_system = 0" // not the site's own account
);
$stmt->execute([$memberId]);
$member = $stmt->fetch();
if (!$member || !is_approved($member) || member_blocked_between($viewerId, $memberId)) {
    http_response_code(404);
    render_header('Member not found');
    echo '<div class="empty">' . site_cat('page', '{Cat} may have knocked it off the table.', ['peek']) . '<h1>Member not found</h1><p>This profile is unavailable.</p></div>';
    render_footer();
    exit;
}

$isOwnProfile = $viewerId === $memberId;
$isFollowing = false;
if (!$isOwnProfile) {
    $stmt = db()->prepare('SELECT 1 FROM member_follows WHERE follower_id = ? AND followed_id = ?');
    $stmt->execute([$viewerId, $memberId]);
    $isFollowing = (bool) $stmt->fetchColumn();
}

$listings = [];
$bundles = [];
$socialMembers = [];
// A member taking a break has their listings hidden from everyone else.
$memberPaused = listings_paused($member);
$hideListings = $memberPaused && !$isOwnProfile;
// The viewer's muted words and categories (their own profile always shows everything).
[$muteSql, $muteParams] = $isOwnProfile ? ['', []] : muted_listing_filter($viewer);
if ($muteSql !== '') {
    $listingVisibilitySql .= ' AND ' . $muteSql;
    array_push($listingVisibilityParams, ...$muteParams);
}
$listingCount = 0;
if (!$hideListings) {
    $listingCountStmt = db()->prepare(
        "SELECT COUNT(*) FROM listings l WHERE l.user_id = ? AND l.status = 'active' AND {$listingVisibilitySql}"
    );
    $listingCountStmt->execute([$memberId, ...$listingVisibilityParams]);
    $listingCount = (int) $listingCountStmt->fetchColumn();
}
if ($tab === 'listings' && !$hideListings) {
    $stmt = db()->prepare(
        "SELECT * FROM listings l WHERE l.user_id = ? AND l.status = 'active' AND {$listingVisibilitySql}
         ORDER BY created_at DESC, id DESC LIMIT 100"
    );
    $stmt->execute([$memberId, ...$listingVisibilityParams]);
    $listings = $stmt->fetchAll();
    // "Show sold": what they've sold recently, under their live listings. Off by default.
    $soldWhere = "l.user_id = ? AND l.status = 'done' AND l.updated_at > UTC_TIMESTAMP() - INTERVAL " . SOLD_SHOWN_DAYS . " DAY AND {$listingVisibilitySql}";
    $soldCountStmt = db()->prepare("SELECT COUNT(*) FROM listings l WHERE {$soldWhere}");
    $soldCountStmt->execute([$memberId, ...$listingVisibilityParams]);
    $soldCount = (int) $soldCountStmt->fetchColumn();
    $showSold = ($_GET['sold'] ?? '') === '1' && $soldCount > 0;
    $soldListings = [];
    if ($showSold) {
        $stmt = db()->prepare("SELECT * FROM listings l WHERE {$soldWhere} ORDER BY updated_at DESC, id DESC LIMIT 100");
        $stmt->execute([$memberId, ...$listingVisibilityParams]);
        $soldListings = $stmt->fetchAll();
    }
    favourite_counts(array_column([...$listings, ...$soldListings], 'id')); // one query for every card's heart
    $bundles = member_bundles($memberId, $viewer);
} elseif ($tab !== 'listings') {
    $relation = $tab === 'followers' ? 'f.followed_id' : 'f.follower_id';
    $otherSide = $tab === 'followers' ? 'f.follower_id' : 'f.followed_id';
    $verifiedFilter = email_verification_required() ? ' AND u.email_verified_at IS NOT NULL' : '';
    $stmt = db()->prepare(
        "SELECT u.id, u.username, u.display_name, u.profile_photo
         FROM member_follows f JOIN users u ON u.id = {$otherSide}
         WHERE {$relation} = ? AND u.approval = 'approved' AND u.is_banned = 0 {$verifiedFilter}
           AND NOT EXISTS (
               SELECT 1 FROM member_blocks b
               WHERE (b.blocker_id = ? AND b.blocked_id = u.id)
                  OR (b.blocker_id = u.id AND b.blocked_id = ?)
           )
         ORDER BY f.created_at DESC LIMIT 100"
    );
    $stmt->execute([$memberId, $viewerId, $viewerId]);
    $socialMembers = $stmt->fetchAll();
}

render_header($member['display_name']);
?>
<section class="member-profile">
    <div class="member-profile-avatar">
        <?php if ($member['profile_photo']): ?>
            <img src="<?= e(profile_photo_url($memberId, $member['profile_photo'])) ?>" alt="<?= e($member['display_name']) ?>’s profile photo">
        <?php else: ?>
            <span aria-hidden="true"><?= e(mb_strtoupper(mb_substr($member['display_name'], 0, 1))) ?></span>
        <?php endif; ?>
    </div>
    <div class="member-profile-details">
        <p class="my-profile-kicker">Member profile</p>
        <div class="profile-name-row">
            <h1><?= e($member['display_name']) ?><?php if ($member['pronouns'] !== ''): ?> <span class="pronouns">(<?= e($member['pronouns']) ?>)</span><?php endif; ?></h1>
            <?= feature_on('badges') ? render_profile_badges(visible_badges($member)) : '' ?>
        </div>
        <?php // Good swaps under 5 aren't a badge yet, but still count for something. ?>
        <?php if (good_swap_count($memberId) < 5 && ($badge = good_swaps_badge($memberId))): ?><p class="trust-line"><?= $badge ?></p><?php endif; ?>
        <p class="meta">@<?= e($member['username']) ?> · Member since <?= e(date('M Y', strtotime($member['created_at'] . ' UTC'))) ?></p>
        <?php if ($member['profile_area_visible'] && $member['area'] !== ''): ?>
            <p class="member-profile-location"><?= e($member['area']) ?></p>
        <?php endif; ?>
        <?php if ($member['show_last_seen'] && $member['last_seen_at']): ?>
            <p class="meta">Last seen <?= e(nice_date($member['last_seen_at'])) ?></p>
        <?php endif; ?>
        <?php // Only for members who let people see when they're around (the same "last seen" choice). ?>
        <?php if ($member['show_last_seen'] && ($replyTime = reply_time_label($memberId)) !== ''): ?>
            <p class="meta reply-time"><?= e($replyTime) ?></p>
        <?php endif; ?>
    </div>
    <div class="member-profile-actions">
        <?php if ($isOwnProfile): ?>
            <a class="button ghost" href="account#profile">Edit profile</a>
        <?php else: ?>
            <form method="post" action="member-action">
                <?= csrf_field() ?>
                <input type="hidden" name="user_id" value="<?= $memberId ?>">
                <input type="hidden" name="return" value="member?id=<?= $memberId ?>">
                <button class="button <?= $isFollowing ? 'ghost' : '' ?>" name="action" value="<?= $isFollowing ? 'unfollow' : 'follow' ?>"
                        aria-label="<?= $isFollowing ? 'Unfollow ' : 'Follow ' ?><?= e($member['display_name']) ?>">
                    <?= $isFollowing ? 'Following' : 'Follow' ?>
                </button>
            </form>
        <?php endif; ?>
        <?php // Share: copy the link (or the phone's share sheet), or a QR code to show someone at a swap event. ?>
        <?php $profileLink = site_url('member?id=' . $memberId); ?>
        <div class="profile-share">
            <p class="share-row" hidden>
                <button type="button" class="button small ghost share-button" data-share-url="<?= e($profileLink) ?>"
                        data-share-title="<?= e($member['display_name']) ?> on <?= e(site_name()) ?>"><svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.6 13.5 6.8 4M15.4 6.5l-6.8 4"/></svg><?= $isOwnProfile ? 'Share my profile' : 'Share profile' ?></button>
                <span class="share-status" role="status"></span>
            </p>
            <details class="profile-qr">
                <summary class="button small ghost"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM6 6h1v1H6zM17 6h1v1h-1zM6 17h1v1H6zM14 14h3v3h-3zM18 18h3v3h-3zM14 20h2M20 14v2"/></svg>QR code</summary>
                <div class="profile-qr-panel">
                    <div class="qr-box"><?= qr_svg($profileLink, 240, 'QR code that opens ' . $member['display_name'] . '’s profile') ?></div>
                    <p class="meta"><?= $isOwnProfile ? 'Show this to someone at a swap event: they scan it with their phone camera to open your profile and follow you.' : 'Scan with a phone camera to open this profile.' ?> They'll need to be signed in.</p>
                    <label class="profile-link-copy"><span class="sr-only">Profile link</span>
                        <input type="text" readonly value="<?= e($profileLink) ?>"></label>
                    <?php if ($isOwnProfile && is_approved($viewer) && (wallet_apple_ready() || wallet_google_ready())): // keep it on your phone ?>
                        <div class="wallet-buttons">
                            <?php if (wallet_apple_ready()): ?>
                                <a class="button small wallet-button" href="wallet-pass?wallet=apple"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 7h18v12H3zM3 11h18M16 15h2"/></svg>Add to Apple Wallet</a>
                            <?php endif; ?>
                            <?php if (wallet_google_ready()): ?>
                                <a class="button small wallet-button" href="wallet-pass?wallet=google"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 7h18v12H3zM3 11h18M16 15h2"/></svg>Add to Google Wallet</a>
                            <?php endif; ?>
                        </div>
                        <p class="meta">Keeps this QR code in your phone's wallet, ready to show at a swap. The card shows <?= e(site_name()) ?>'s name and your display name<?= !empty($viewer['discreet_mode']) ? ', so anyone who looks through your wallet would see it' : '' ?>.</p>
                    <?php endif; ?>
                </div>
            </details>
        </div>
    </div>
    <?php if ($member['profile_text'] !== ''): ?>
        <p class="member-profile-text"><?= nl2br(e($member['profile_text'])) ?></p>
    <?php endif; ?>
    <?php // Approved organisations they help run, if they chose to be shown on them. ?>
    <?php if ($memberOrganisations = member_shown_organisations($memberId)): ?>
        <p class="member-profile-organisations">Helps run
            <?php foreach ($memberOrganisations as $i => $mo): ?><?= $i ? ', ' : ' ' ?><a href="organisation?id=<?= (int) $mo['id'] ?>"><?= e($mo['name']) ?></a><?php endforeach; ?></p>
    <?php endif; ?>
    <div class="member-profile-stats">
        <a href="member?id=<?= $memberId ?>&amp;tab=listings"><strong><?= $listingCount ?></strong> listings</a>
        <a href="member?id=<?= $memberId ?>&amp;tab=followers"><strong><?= (int) $member['follower_count'] ?></strong> followers</a>
        <a href="member?id=<?= $memberId ?>&amp;tab=following"><strong><?= (int) $member['following_count'] ?></strong> following</a>
    </div>
</section>

<?php if (!$isOwnProfile): ?>
    <div class="member-profile-safety">
        <a href="report?type=member&amp;id=<?= $memberId ?>">Report member</a>
        <form method="post" action="member-action" data-confirm="Block this member? You will no longer see each other’s listings or send messages.">
            <?= csrf_field() ?>
            <input type="hidden" name="user_id" value="<?= $memberId ?>">
            <input type="hidden" name="return" value="my-listings">
            <button class="link-button" name="action" value="block">Block member</button>
        </form>
    </div>
<?php endif; ?>

<nav class="member-profile-tabs" aria-label="Profile sections">
    <?php foreach (['listings' => 'Listings', 'followers' => 'Followers', 'following' => 'Following'] as $key => $label): ?>
        <a href="member?id=<?= $memberId ?>&amp;tab=<?= e($key) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($tab === 'listings'): ?>
    <?php if ($memberPaused): ?>
        <p class="flash flash-info"><?= $isOwnProfile
            ? 'Your listings are paused, so other members can\'t see them. <a href="my-listings#pause">Bring them back</a> when you\'re ready.'
            : e($member['display_name']) . ' is taking a break, so their listings are hidden for now.'
                . (($backLabel = away_until_label($member)) !== '' ? ' <strong>' . e($backLabel) . '.</strong>' : '') ?></p>
    <?php endif; ?>
    <?php if ($bundles): ?>
        <section class="bundle-strip" aria-labelledby="bundles-title">
            <h2 id="bundles-title">Bundle deals</h2>
            <ul class="bundle-list">
                <?php foreach ($bundles as $bundle): ?>
                    <li><?= bundle_summary_link($bundle) ?></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
    <?php if ($hideListings): ?>
    <?php elseif (!$listings): ?>
        <div class="empty"><p>No active listings yet.</p></div>
    <?php else: ?>
        <div class="grid">
            <?php foreach ($listings as $listing): ?>
                <?= listing_card($listing) ?>
            <?php endforeach; ?>
        </div>
        <?php if (count($listings) === 100): ?><p class="hint">Showing the 100 most recent listings.</p><?php endif; ?>
    <?php endif; ?>
    <?php if (!$hideListings && ($soldCount ?? 0) > 0): ?>
        <p class="sold-toggle">
            <?php if ($showSold): ?>
                <a href="member?id=<?= $memberId ?>">Hide sold items</a>
            <?php else: ?>
                <a href="member?id=<?= $memberId ?>&amp;sold=1#sold-heading">Show sold items (<?= $soldCount ?> in the last <?= SOLD_SHOWN_DAYS ?> days)</a>
            <?php endif; ?>
        </p>
        <?php if ($showSold): ?>
            <section class="sold-listings" aria-labelledby="sold-heading">
                <h2 id="sold-heading">Sold recently</h2>
                <div class="grid">
                    <?php foreach ($soldListings as $listing): ?>
                        <?= listing_card($listing) ?>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>
    <?php endif; ?>
<?php else: ?>
    <?php if (!$socialMembers): ?>
        <div class="empty"><p>No <?= e($tab) ?> to show yet.</p></div>
    <?php else: ?>
        <ul class="member-social-list">
            <?php foreach ($socialMembers as $socialMember): ?>
                <li>
                    <a href="member?id=<?= (int) $socialMember['id'] ?>">
                        <?php if ($socialMember['profile_photo']): ?>
                            <img src="<?= e(profile_photo_url((int) $socialMember['id'], $socialMember['profile_photo'])) ?>" alt="" loading="lazy">
                        <?php else: ?>
                            <span class="member-social-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($socialMember['display_name'], 0, 1))) ?></span>
                        <?php endif; ?>
                        <span><strong><?= e($socialMember['display_name']) ?></strong><span class="meta">@<?= e($socialMember['username']) ?></span></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if (count($socialMembers) === 100): ?><p class="hint">Showing up to 100 members.</p><?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
<?php render_footer();
