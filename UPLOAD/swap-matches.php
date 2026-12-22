<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Swap matches: members who have something you're looking for, and are looking for something you
 * have up to swap (see lib/listings/swap_match_lib.php). Only the viewer sees their matches.
 */
$user = require_login();
$me = (int) $user['id'];
if (!swap_matches_enabled() || !is_approved($user)) {
    http_response_code(404);
    render_header('Not available');
    echo '<div class="empty"><h1>Swap matches aren\'t available</h1><p>' . (is_approved($user) ? 'This part of the site is switched off.' : 'You can use swap matches once your account is approved.') . ' <a href="./">Back to browsing</a>.</p></div>';
    render_footer();
    exit;
}

$stmt = db()->prepare("SELECT COUNT(*) FROM listings WHERE user_id = ? AND kind = 'swap' AND status = 'active' AND reserved = 0");
$stmt->execute([$me]);
$mySwaps = (int) $stmt->fetchColumn();
$myWants = $mySwaps ? swap_wants($user, true) : [];
$matches = $myWants ? swap_matches($user) : [];

// The full listings, for the cards.
$ids = [];
foreach ($matches as $m) {
    array_push($ids, ...array_column($m['theirs'], 'id'), ...array_column($m['mine'], 'id'));
}
$full = [];
if ($ids) {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $stmt = db()->prepare('SELECT l.* FROM listings l WHERE l.id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')');
    $stmt->execute($ids);
    foreach ($stmt->fetchAll() as $row) {
        $full[(int) $row['id']] = $row;
    }
}

render_header('Swap matches');
?>
<section class="prose wide swap-matches-page">
    <h1>Swap matches</h1>
    <p class="lede">Members who have something you're looking for, and are looking for something you have up to swap. Only you see your matches.</p>

    <?php if (!$mySwaps): ?>
        <div class="empty">
            <p>You haven't got anything up to swap right now. List something as <strong>To swap</strong>, and we'll look for members who want it and have something you want.</p>
            <p><a class="button" href="listing-form">List something to swap</a></p>
        </div>
    <?php elseif (!$myWants): ?>
        <div class="empty">
            <p>We don't know what you're looking for yet. <a href="./">Save a search</a> on Browse<?= wanted_enabled() ? ', or <a href="wanted-form">post a wanted post</a>,' : '' ?> and your matches will show here.</p>
        </div>
    <?php elseif (!$matches): ?>
        <div class="empty">
            <p>No matches right now. We'll keep looking: new listings and wanted posts can make a match any time.</p>
            <p class="hint">We check your <?= $mySwaps ?> swap <?= $mySwaps === 1 ? 'listing' : 'listings' ?> against what other members are looking for, and their swap listings against your <?= count($myWants) ?> saved <?= count($myWants) === 1 ? 'search or wanted post' : 'searches and wanted posts' ?>.</p>
        </div>
    <?php else: ?>
        <?php foreach ($matches as $m): $member = $m['member']; $memberId = (int) $member['id']; $firstTheirs = (int) $m['theirs'][0]['id']; ?>
            <section class="swap-match" aria-labelledby="swap-with-<?= $memberId ?>">
                <h2 id="swap-with-<?= $memberId ?>">You and <a href="member?id=<?= $memberId ?>"><?= e($member['display_name']) ?></a></h2>
                <div class="swap-match-sides">
                    <div class="swap-match-side">
                        <h3><?= e($member['display_name']) ?> has</h3>
                        <?php foreach ($m['theirs'] as $l): if (!isset($full[(int) $l['id']])) { continue; } ?>
                            <div class="swap-match-item">
                                <?= listing_card($full[(int) $l['id']]) ?>
                                <p class="meta">Matches <?= e(swap_match_reasons($l['why'])) ?></p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="swap-match-arrow" aria-hidden="true">⇄</div>
                    <div class="swap-match-side">
                        <h3>You have</h3>
                        <?php foreach ($m['mine'] as $l): if (!isset($full[(int) $l['id']])) { continue; } ?>
                            <div class="swap-match-item">
                                <?= listing_card($full[(int) $l['id']]) ?>
                                <p class="meta">Matches <?= e(swap_match_reasons($l['why'])) ?></p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <p><a class="button small" href="messages?listing=<?= $firstTheirs ?>&amp;with=<?= $memberId ?>">Message <?= e($member['display_name']) ?> about a swap</a></p>
            </section>
        <?php endforeach; ?>
    <?php endif; ?>

    <p class="hint">Matches come from wanted posts and your own saved searches. Other members' saved searches only count if they've allowed it, and they're never shown to you. Yours work the same way: <a href="<?= e(account_url('privacy', 'privacy-choices')) ?>">Account → Privacy</a>.</p>
</section>
<?php render_footer();
