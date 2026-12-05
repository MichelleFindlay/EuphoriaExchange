<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * A printable flyer for an event or place, with a QR code that opens the items people are
 * bringing (?meetup=). For putting up in community centres, cafés and noticeboards.
 */
$user = current_user();
if (!can_view_meetups()) {
    require_login('Events & places are only available to members. Please log in or join.');
}
$meetup = find_meetup((int) ($_GET['id'] ?? 0));
if (!$meetup || !$meetup['active']) {
    http_response_code(404);
    render_header('Not found');
    echo '<div class="empty"><h1>Event not found</h1><p>It may have finished. <a href="meetups">See events &amp; places</a>.</p></div>';
    render_footer();
    exit;
}
$stmt = db()->prepare(
    "SELECT COUNT(*) FROM listing_meetups lm JOIN listings l ON l.id = lm.listing_id JOIN users u ON u.id = l.user_id
     WHERE lm.meetup_id = ? AND l.status = 'active' AND u.is_banned = 0 AND u.listings_paused_at IS NULL"
);
$stmt->execute([(int) $meetup['id']]);
$itemCount = (int) $stmt->fetchColumn();
$link = site_url('?meetup=' . (int) $meetup['id']);
$when = $meetup['kind'] === 'event' ? meetup_when($meetup) : '';

render_header('Flyer: ' . $meetup['name']);
?>
<div class="flyer-actions">
    <p><a href="meetups">&larr; Events &amp; places</a></p>
    <button type="button" class="button" id="print-flyer" hidden>Print this flyer</button>
    <p class="hint">Use your browser's Print option to print it or save it as a PDF. Only the flyer is printed.</p>
</div>
<article class="flyer">
    <p class="flyer-site"><?= e(site_name()) ?></p>
    <p class="flyer-kind"><?= $meetup['kind'] === 'event' ? 'Swap event' : 'Meeting place' ?></p>
    <h1><?= e($meetup['name']) ?></h1>
    <?php if ($when !== ''): ?><p class="flyer-when"><?= e($when) ?></p><?php endif; ?>
    <?php if ($meetup['location'] !== ''): ?><p class="flyer-where"><?= e($meetup['location']) ?></p><?php endif; ?>
    <?php if ($meetup['description'] !== ''): ?><div class="flyer-description"><?= nl2br(e($meetup['description'])) ?></div><?php endif; ?>
    <div class="flyer-qr">
        <?= qr_svg($link, 240, 'QR code that opens the items people are bringing to ' . $meetup['name']) ?>
        <div>
            <p class="flyer-scan"><strong>Scan to see what people are bringing</strong></p>
            <?php if ($itemCount): ?><p><?= $itemCount ?> <?= $itemCount === 1 ? 'item is' : 'items are' ?> coming so far.</p><?php endif; ?>
            <p class="flyer-link"><?= e($link) ?></p>
            <?php if (members_only()): ?><p class="hint">You'll need to join (it's free) to see the items.</p><?php endif; ?>
        </div>
    </div>
    <p class="flyer-footer">Buy, sell, swap and give away, in person. Everyone is welcome. Be kind, be honest, stay safe.</p>
</article>
<?php render_footer();
